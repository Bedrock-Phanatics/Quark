<?php

declare(strict_types=1);

namespace quark\network\mcpe\iris;

use Iris\Server as Listener;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\snooze\SleeperNotifier;
use quark\lang\KnownTranslationFactory;
use quark\network\BufferedNetworkInterface;
use quark\network\mcpe\compression\NativeCompressor;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\EntityEventBroadcaster;
use quark\network\mcpe\NetworkSession;
use quark\network\mcpe\PacketBroadcaster;
use quark\network\NetworkInterfaceStartException;
use quark\network\PacketHandlingException;
use quark\Server;
use function count;
use function hrtime;
use function random_bytes;
use function strlen;

/**
 * @internal
 */
final class IrisInterface implements BufferedNetworkInterface{
	private const EVENTS_PER_TICK = 4096;
	private const MAX_DEFERRED_BYTES = 64 * 1024 * 1024;
	private const MAX_SESSION_BYTES = 8 * 1024 * 1024;
	private const TIMEOUT_NS = 5_000_000_000;

	private Listener $listener;
	private \OpenSSLAsymmetricKey $key;
	private NativeCompressor $compressor;
	private ?IrisWakeupThread $thread = null;
	private ?int $notifierId = null;
	private bool $running = false;
	private bool $dispatching = false;
	private SleeperNotifier $notifier;
	private bool $flushPending = false;
	private int $eventTick = -1;
	private int $events = 0;

	/** @var array<int, array{string, int}> */
	private array $challenges = [];
	/** @var array<int, NetworkSession> */
	private array $sessions = [];
	/** @var array<int, array<int, int>> receipt IDs by Iris sequence */
	private array $receipts = [];
	/** @var array<int, \SplQueue<array{string, ?int, bool}>> */
	private array $deferred = [];
	/** @var array<int, int> */
	private array $deadlines = [];
	/** @var array<int, int> */
	private array $sessionBytes = [];
	private int $deferredBytes = 0;

	public function __construct(
		private Server $server,
		private PacketBroadcaster $packetBroadcaster,
		private EntityEventBroadcaster $entityEventBroadcaster,
		private TypeConverter $typeConverter
	){
		$this->compressor = new NativeCompressor(CompressionAlgorithm::NONE);
	}

	public function start() : void{
		if($this->running){
			throw new NetworkInterfaceStartException("Iris is already running");
		}
		try{
			[$this->listener, $this->key] = IrisTransport::listen($this->server);
			$this->running = true;
			$entry = $this->server->getTickSleeper()->addNotifier($this->process(...));
			$this->notifierId = $entry->getNotifierId();
			$this->notifier = $entry->createNotifier();
			$this->flushPending = false;
			$thread = new IrisWakeupThread($this->listener->fd(), $entry);
			if(!$thread->start()){
				throw new \RuntimeException("Failed to start Iris wakeup thread");
			}
			$this->thread = $thread;
		}catch(\Throwable $e){
			$this->shutdown();
			throw new NetworkInterfaceStartException("Failed to start Iris: " . $e->getMessage(), 0, $e);
		}
	}

	public function setName(string $name) : void{}

	public function tick() : void{
		if(!$this->running){
			return;
		}
		if($this->thread?->isRunning() !== true){
			throw new \RuntimeException("Iris wakeup thread stopped");
		}
		// With no native deadline or buffered work, the wakeup thread handles the next accept.
		if(
			$this->events === 0 && $this->sessions === [] &&
			$this->challenges === [] && $this->deadlines === [] &&
			$this->listener->timeoutMs() < 0
		){
			return;
		}
		$now = hrtime(true);
		foreach($this->challenges as $id => [, $deadline]){
			if($deadline <= $now){
				unset($this->challenges[$id]);
				$this->listener->close($id, false);
			}
		}
		foreach($this->deadlines as $id => $deadline){
			if($deadline <= $now){
				$this->abort($id);
			}
		}
		$this->process();
	}

	public function processPendingInput() : void{
		if($this->sessions !== []){
			$this->process();
		}
	}

	private function process() : void{
		if(!$this->running || $this->dispatching){
			return;
		}
		$tick = $this->server->getTick();
		$resume = $this->events >= self::EVENTS_PER_TICK;
		if($this->eventTick !== $tick){
			$this->eventTick = $tick;
			$this->events = 0;
		}elseif($resume){
			return;
		}
		$this->dispatching = true;
		$this->flushPending = false;
		try{
			// Finish the previous poll before asking Iris for another batch.
			if(!$resume){
				$this->listener->poll();
			}
			while($this->running && $this->events < self::EVENTS_PER_TICK && ($event = $this->listener->next()) !== null){
				++$this->events;
				$id = $event[1];
				switch($event[0]){
					case 1:
						$challenge = random_bytes(32);
						$this->challenges[$id] = [$challenge, (int) hrtime(true) + self::TIMEOUT_NS];
						$this->sendHandshake($id, $challenge);
						break;
					case 2:
						$this->receive($id, $event[2]);
						break;
					case 3:
						$this->forget($id);
						break;
					case 4:
						$this->resume($id);
						break;
				}
				// Group immediate writes from the same input or writable event.
				if($this->flushPending && $this->running){
					$this->flushPending = false;
					$this->listener->flush();
				}
			}
			foreach($this->receipts as $id => $pending){
				if(!isset($this->sessions[$id])){
					continue;
				}
				$ack = $this->listener->acknowledged($id);
				$last = null;
				foreach($pending as $sequence => $receipt){
					if($sequence > $ack){
						break;
					}
					unset($this->receipts[$id][$sequence]);
					$last = $receipt;
				}
				if($this->receipts[$id] === []){
					unset($this->receipts[$id]);
				}
				if($last !== null){
					$this->sessions[$id]->handleAckReceiptsUpTo($last);
				}
			}
		}finally{
			$this->dispatching = false;
			$this->flushPending = false;
			if($this->running){
				$this->listener->flush();
				if($this->events < self::EVENTS_PER_TICK){
					$this->thread?->arm($this->listener->timeoutMs());
				}
			}
		}
	}

	private function sendHandshake(int $id, string $bytes) : bool{
		try{
			$this->listener->send($id, $bytes);
			return true;
		}catch(\Exception){
			$this->abort($id);
			return false;
		}
	}

	private function receive(int $id, string $bytes) : void{
		if(isset($this->challenges[$id])){
			[$challenge, $deadline] = $this->challenges[$id];
			unset($this->challenges[$id]);
			$result = $deadline <= hrtime(true) ? null : IrisIdentityKey::authenticate(
				$challenge, $bytes, $this->server->getTrustedProxyKeys(), $this->key, count($this->server->getOnlinePlayers())
			);
			if($result === null){
				$this->listener->close($id, false);
				return;
			}
			[$identity, $reply] = $result;
			if(!$this->sendHandshake($id, $reply)){
				return;
			}
			if($identity === null){
				$this->listener->close($id, true);
				return;
			}
			$this->sessions[$id] = new NetworkSession(
				$this->server, $this->server->getNetwork()->getSessionManager(),
				new IrisPacketSender($this, $id), $this->packetBroadcaster, $this->entityEventBroadcaster,
				$this->compressor, $this->typeConverter, "0.0.0.0", 0, $identity,
				transportEncrypted: true, measureStackLatency: true
			);
			return;
		}
		$session = $this->sessions[$id] ?? null;
		if($session !== null){
			try{
				$session->handleEncoded($bytes);
			}catch(PacketHandlingException $e){
				$session->recordNetworkSecurityEvent("packet.bad_packet_disconnect", "disconnect");
				$session->disconnectWithError(
					reason: "Bad packet: " . $e->getMessage(),
					disconnectScreenMessage: KnownTranslationFactory::quark_disconnect_error_badPacket()
				);
			}
		}
	}

	public function send(int $id, string $payload, bool $immediate, ?int $receipt) : void{
		if(!isset($this->sessions[$id])){
			return;
		}
		if(!isset($this->deferred[$id]) && $this->write($id, $payload, $receipt, $immediate)){
			if(!$this->dispatching && $this->running){
				if($immediate || $this->events >= self::EVENTS_PER_TICK){
					$this->listener->flush();
				}elseif(!$this->flushPending){
					// Snooze runs notifications before sleeping. poll() flushes queued chunks first.
					$this->flushPending = true;
					$this->notifier->wakeupSleeper();
				}
			}
			return;
		}
		$this->defer($id, $payload, $receipt, $immediate);
	}

	private function defer(int $id, string $payload, ?int $receipt, bool $immediate) : void{
		$size = strlen($payload) + 256;
		$total = ($this->sessionBytes[$id] ?? 0) + $size;
		if($total > self::MAX_SESSION_BYTES || $this->deferredBytes + $size > self::MAX_DEFERRED_BYTES ||
			(isset($this->deferred[$id]) && $this->deferred[$id]->count() >= 256)){
			$this->abort($id);
			return;
		}
		if(!isset($this->deferred[$id])){
			$this->deferred[$id] = new \SplQueue();
			$this->deadlines[$id] = (int) hrtime(true) + self::TIMEOUT_NS;
			$this->sessions[$id]->setTransportBackpressured(true);
		}
		$this->deferred[$id]->enqueue([$payload, $receipt, $immediate]);
		$this->sessionBytes[$id] = $total;
		$this->deferredBytes += $size;
	}

	/** Only WOULD_BLOCK leaves a batch eligible for retry. */
	private function write(int $id, string $payload, ?int $receipt, bool $immediate) : bool{
		try{
			$sequence = $this->listener->send($id, $payload);
		}catch(\Exception $e){
			if($e->getCode() === -4){
				return false;
			}
			$this->abort($id);
			return true;
		}
		if($immediate && $this->dispatching){
			$this->flushPending = true;
		}
		if($receipt !== null && isset($this->sessions[$id])){
			$this->receipts[$id][$sequence] = $receipt;
			if(count($this->receipts[$id]) > 4096){
				$this->abort($id);
			}
		}
		return true;
	}

	private function resume(int $id) : void{
		$queue = $this->deferred[$id] ?? null;
		if($queue === null){
			return;
		}
		while(!$queue->isEmpty()){
			[$payload, $receipt, $immediate] = $queue->bottom();
			if(!$this->write($id, $payload, $receipt, $immediate) || !isset($this->deferred[$id])){
				return;
			}
			$queue->dequeue();
			$size = strlen($payload) + 256;
			$this->sessionBytes[$id] -= $size;
			$this->deferredBytes -= $size;
		}
		unset($this->deferred[$id], $this->deadlines[$id], $this->sessionBytes[$id]);
		if(isset($this->sessions[$id])){
			$this->sessions[$id]->setTransportBackpressured(false);
		}else{
			$this->listener->close($id, true);
		}
	}

	public function close(int $id) : void{
		if(!isset($this->sessions[$id])){
			return;
		}
		unset($this->sessions[$id], $this->receipts[$id]);
		if(!isset($this->deferred[$id])){
			$this->listener->close($id, true);
			if(!$this->dispatching){
				$this->listener->flush();
			}
		}
	}

	private function abort(int $id) : void{
		$this->listener->close($id, false);
		$this->forget($id);
	}

	private function forget(int $id) : void{
		$session = $this->sessions[$id] ?? null;
		$this->deferredBytes -= $this->sessionBytes[$id] ?? 0;
		unset($this->challenges[$id], $this->sessions[$id], $this->receipts[$id], $this->deferred[$id], $this->deadlines[$id], $this->sessionBytes[$id]);
		$session?->onClientDisconnect("Iris connection closed");
	}

	public function shutdown() : void{
		if(!$this->running){
			return;
		}
		$this->running = false;
		if($this->notifierId !== null){
			$this->server->getTickSleeper()->removeNotifier($this->notifierId);
			$this->notifierId = null;
		}
		$this->thread?->quit();
		$this->thread = null;
		try{
			foreach($this->sessions as $id => $_){
				$this->forget($id);
			}
			$this->listener->flush();
		}finally{
			$this->listener->shutdown();
			$this->challenges = $this->deferred = $this->deadlines = $this->sessionBytes = [];
			$this->deferredBytes = 0;
		}
	}
}
