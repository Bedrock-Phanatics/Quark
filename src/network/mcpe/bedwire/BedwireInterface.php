<?php

/*
 *
 *   ___  _   _   _    ____  _  __
 *  / _ \| | | | / \  |  _ \| |/ /
 * | | | | | | |/ _ \ | |_) | ' /
 * | |_| | |_| / ___ \|  _ <| . \
 *  \__\_|\___/_/   \_\_| \_\_|\_\
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author Quark Team
 * @link https://github.com/Bedrock-Phanatics/Quark
 *
 *
 */

declare(strict_types=1);

namespace quark\network\mcpe\bedwire;

use Bedwire\BackpressureException;
use Bedwire\Exception as BedwireException;
use Bedwire\Server as BedwireServer;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\DataDecodeException;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\types\SCTPRecoveryProfile;
use quark\lang\KnownTranslationFactory;
use quark\lang\Translatable;
use quark\network\AdvancedNetworkInterface;
use quark\network\BufferedNetworkInterface;
use quark\network\mcpe\compression\Compressor;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\EntityEventBroadcaster;
use quark\network\mcpe\NetworkSession;
use quark\network\mcpe\PacketBroadcaster;
use quark\network\Network;
use quark\network\NetworkInterfaceStartException;
use quark\network\PacketHandlingException;
use quark\player\GameMode;
use quark\pulse\internal\PulseZones;
use quark\pulse\Pulse;
use quark\Server;
use quark\thread\ThreadManager;
use quark\utils\TextFormat;
use quark\utils\Utils;
use function array_keys;
use function array_push;
use function array_slice;
use function count;
use function implode;
use function intdiv;
use function mb_strcut;
use function spl_object_id;
use function strlen;
use function strrpos;
use function substr;
use function time;
use function trim;
use const PHP_INT_MAX;

/**
 * Serves players over NetherNet through ext-bedwire. Its network thread does signaling, WebRTC, batching,
 * compression and login verification, so sessions here only see whole, decompressed game packets.
 */
final class BedwireInterface implements AdvancedNetworkInterface, BufferedNetworkInterface{

	private const int EVENTS_PER_TICK = 4096;
	/** The command ring is shared, so a full one only means the network thread is behind, not that a client is slow. */
	private const int MAX_DEFERRED_BYTES = 64 * 1024 * 1024;
	private const int MAX_DEFERRED_TICKS = 100;

	/** Statistics counting each cause of an overload disconnect, and what it means. */
	private const array OVERLOAD_CAUSES = [
		"overload_send_buffer" => "the client stopped reading until its send buffer filled",
		"overload_packet_rate" => "the client sent too many packets",
		"overload_byte_rate" => "the client sent too much data",
		"overload_event_queue" => "the server fell behind reading packets",
	];

	private ?BedwireServer $bedwire = null;
	/** @phpstan-var array<string, int> overload counts by cause, as of the last overload disconnect */
	private array $overloads = [];

	/** @var array<int, NetworkSession> */
	private array $sessions = [];

	/** @phpstan-var array<int, int> session IDs by spl_object_id() of their NetworkSession */
	private array $sessionIds = [];

	/** @phpstan-var array<int, bool> whether to wait for deferred sends before disconnecting */
	private array $pendingDisconnects = [];

	/** @phpstan-var array<int, list<array{int, \Closure() : void}>> sends the command ring had no room for, in order, with their sizes */
	private array $deferred = [];
	/** @phpstan-var array<int, int> tick each session's deferred sends started at */
	private array $deferredSince = [];
	private int $deferredBytes = 0;

	/** @phpstan-var array<string, int> expiry times of blocked addresses */
	private array $blockedAddresses = [];

	/** @phpstan-var (\Closure(NetworkSession, string) : void)|null */
	private ?\Closure $unreliablePacketHandler = null;

	private ?BedwireWakeupThread $wakeupThread = null;
	private ?int $sleeperNotifierId = null;
	//Packet and disconnect callbacks can re-enter the interface through plugins.
	private bool $shuttingDown = false;
	private bool $dispatchingEvents = false;
	private bool $flushingDeferred = false;
	private int $eventTick = -1;
	private int $eventsProcessed = 0;

	private string $name = "";
	private string $publishedStatus = "";
	private int $bytesSent = 0;
	private int $bytesReceived = 0;

	private Network $network;

	/**
	 * @phpstan-param array<string, mixed> $options
	 */
	public function __construct(
		private Server $server,
		private string $ip,
		private int $port,
		private array $options,
		private Compressor $compressor,
		private PacketBroadcaster $packetBroadcaster,
		private EntityEventBroadcaster $entityEventBroadcaster,
		private TypeConverter $typeConverter,
		private SCTPRecoveryProfile $sctpRecoveryProfile = SCTPRecoveryProfile::FAST
	){}

	public function start() : void{
		if($this->bedwire !== null || $this->shuttingDown){
			throw new NetworkInterfaceStartException("Bedwire is already running or shutting down");
		}
		try{
			$bedwire = $this->bedwire = new BedwireServer($this->ip, $this->port, $this->options);
			$this->overloads = [];
		}catch(BedwireException $e){
			throw new NetworkInterfaceStartException("Failed to start Bedwire on $this->ip:$this->port: " . $e->getMessage(), 0, $e);
		}catch(\ValueError|\TypeError $e){
			throw new NetworkInterfaceStartException("Invalid Bedwire settings: " . $e->getMessage(), 0, $e);
		}
		try{
			$this->publishStatus();
			$sleeperEntry = $this->server->getTickSleeper()->addNotifier(function() : void{
				$scope = PulseZones::$connection->start();
				try{
					$this->processPendingInput();
				}finally{
					PulseZones::$connection->stop($scope);
				}
			});
			$this->sleeperNotifierId = $sleeperEntry->getNotifierId();
			$this->wakeupThread = new BedwireWakeupThread($bedwire->eventSignal(), $sleeperEntry);
			if(!$this->wakeupThread->start()){
				throw new \RuntimeException("Failed to start Bedwire wakeup thread");
			}
			$this->server->getLogger()->debug("Bedwire is listening on $this->ip:" . $bedwire->getPort());
		}catch(\Throwable $e){
			unset($bedwire);
			try{
				$this->shutdown();
			}finally{
				throw new NetworkInterfaceStartException("Failed to start Bedwire on $this->ip:$this->port: " . $e->getMessage(), 0, $e);
			}
		}
	}

	public function setNetwork(Network $network) : void{
		$this->network = $network;
	}

	public function setName(string $name) : void{
		$this->name = $name;
		$this->publishStatus();
	}

	/**
	 * The status shown to clients asking about the server: name, world, player limit and game mode.
	 */
	private function publishStatus() : void{
		if($this->bedwire === null){
			return;
		}
		$rawName = $this->name !== "" ? $this->name : $this->server->getMotd();
		$level = $this->server->getName();
		$maxPlayers = $this->server->getMaxPlayers();
		$gameType = match($this->server->getGamemode()){
			GameMode::CREATIVE, GameMode::SPECTATOR => 1,
			GameMode::ADVENTURE => 2,
			default => 0
		};
		$status = "$rawName\0$level\0$maxPlayers\0$gameType";
		if($status !== $this->publishedStatus){
			$name = TextFormat::clean($rawName);
			$this->bedwire->setStatus(mb_strcut($name, 0, 256, "UTF-8"), mb_strcut($level, 0, 256, "UTF-8"), $maxPlayers, $gameType);
			$this->publishedStatus = $status;
		}
	}

	public function tick() : void{
		$bedwire = $this->bedwire;
		if($bedwire === null || $this->shuttingDown || $this->dispatchingEvents || $this->flushingDeferred){
			return;
		}
		if(!$bedwire->isRunning()){
			throw new \RuntimeException("Bedwire stopped unexpectedly");
		}
		$this->processPendingInput();
		if($this->bedwire !== $bedwire){
			return;
		}
		$this->flushDeferred();
		if($this->bedwire !== $bedwire){
			return;
		}
		$this->flushPendingDisconnects($bedwire);

		//bandwidth history rotates once a second, Pulse samples queue peaks every tick while it records
		$telemetry = Pulse::getNetworkTelemetry();
		if($telemetry !== null || $this->server->getTick() % Server::TARGET_TICKS_PER_SECOND === 0){
			$stats = $bedwire->getStatistics();
			$this->network->getBandwidthTracker()->add($stats["bytes_sent"] - $this->bytesSent, $stats["bytes_received"] - $this->bytesReceived);
			$this->bytesSent = $stats["bytes_sent"];
			$this->bytesReceived = $stats["bytes_received"];
			$telemetry?->transportTotals("bedwire", $stats);
		}
	}

	private function flushPendingDisconnects(BedwireServer $bedwire) : void{
		foreach($this->pendingDisconnects as $sessionId => $_){
			if(isset($this->deferred[$sessionId])){
				continue;
			}
			try{
				$bedwire->disconnect($sessionId);
			}catch(BackpressureException){
				break;
			}
			unset($this->pendingDisconnects[$sessionId]);
		}
	}

	public function processPendingInput() : void{
		$bedwire = $this->bedwire;
		if($bedwire === null || $this->shuttingDown || $this->dispatchingEvents || $this->flushingDeferred){
			return;
		}
		$tick = $this->server->getTick();
		if($tick !== $this->eventTick){
			$this->eventTick = $tick;
			$this->eventsProcessed = 0;
		}
		$remaining = self::EVENTS_PER_TICK - $this->eventsProcessed;
		if($remaining <= 0){
			return;
		}
		$events = $bedwire->poll($remaining);
		if($events !== []){
			$this->eventsProcessed += intdiv(count($events), 3);
			$this->dispatchingEvents = true;
			try{
				$this->dispatchEvents($bedwire, $events);
			}finally{
				$this->dispatchingEvents = false;
			}
		}
	}

	/** @param mixed[] $events */
	private function dispatchEvents(BedwireServer $bedwire, array $events) : void{
		$count = count($events);
		//consecutive packets of one session are handled as one batch, keeping their order
		$batchSession = null;
		$batch = [];
		for($i = 0; $i < $count && $this->bedwire === $bedwire; $i += 3){
			/** @var int $kind */
			$kind = $events[$i];
			/** @var int $sessionId */
			$sessionId = $events[$i + 1];
			$data = $events[$i + 2];
			if($kind === BedwireServer::EVENT_PACKET && $sessionId === $batchSession){
				/** @var string $data */
				$batch[] = $data;
				continue;
			}
			if($batchSession !== null){
				$this->handlePackets($batchSession, $batch);
				if($this->bedwire !== $bedwire){
					return;
				}
				$batchSession = null;
				$batch = [];
			}
			switch($kind){
				case BedwireServer::EVENT_PACKET:
					/** @var string $data */
					$batchSession = $sessionId;
					$batch[] = $data;
					break;
				case BedwireServer::EVENT_CONNECT:
					/** @phpstan-var array{string, string, string|null, bool} $data */
					$this->openSession($sessionId, ...$data);
					break;
				case BedwireServer::EVENT_LOGIN:
					/** @phpstan-var array{string, string, string, string} $data */
					($this->sessions[$sessionId] ?? null)?->setTransportVerifiedLogin(...$data);
					break;
				case BedwireServer::EVENT_UNRELIABLE:
					$session = $this->sessions[$sessionId] ?? null;
					if($session !== null && $this->unreliablePacketHandler !== null){
						/** @var string $data */
						($this->unreliablePacketHandler)($session, $data);
					}
					break;
				case BedwireServer::EVENT_DISCONNECT:
					unset($this->pendingDisconnects[$sessionId]);
					$deferredBytes = $this->discardDeferred($sessionId);
					/** @var int $data */
					$cause = $data === BedwireServer::REASON_OVERLOAD ? $this->overloadCause($bedwire) : null;
					$session = $this->sessions[$sessionId] ?? null;
					if($session !== null){
						unset($this->sessions[$sessionId], $this->sessionIds[spl_object_id($session)]);
						if($data === BedwireServer::REASON_OVERLOAD){
							$session->getLogger()->debug("Bedwire overload: " . ($cause ?? "unknown cause") . ", $deferredBytes bytes still waiting in Quark's send queue");
						}
						$session->onClientDisconnect(self::disconnectReason($data, $cause));
					}
					break;
				case BedwireServer::EVENT_RECEIPT:
					/** @var int $data */
					($this->sessions[$sessionId] ?? null)?->handleAckReceiptsUpTo($data);
					break;
			}
		}
		if($batchSession !== null && $this->bedwire === $bedwire){
			$this->handlePackets($batchSession, $batch);
		}
	}

	/**
	 * Names what tripped the overload disconnect just reported. Every overload is counted before its disconnect event
	 * is published, so each disconnect takes one count from a cause whose counter is ahead of those already reported.
	 */
	private function overloadCause(BedwireServer $bedwire) : ?string{
		$stats = $bedwire->getStatistics();
		foreach(self::OVERLOAD_CAUSES as $key => $description){
			$reported = $this->overloads[$key] ?? 0;
			if(($stats[$key] ?? 0) > $reported){
				$this->overloads[$key] = $reported + 1;
				return $description;
			}
		}
		return null;
	}

	private static function disconnectReason(int $reason, ?string $overloadCause = null) : Translatable|string{
		return match($reason){
			BedwireServer::REASON_REMOTE => KnownTranslationFactory::quark_disconnect_clientDisconnect(),
			BedwireServer::REASON_PROTOCOL => KnownTranslationFactory::quark_disconnect_error_badPacket(),
			BedwireServer::REASON_TIMEOUT => KnownTranslationFactory::quark_disconnect_error_timeout(),
			BedwireServer::REASON_AUTHENTICATION => KnownTranslationFactory::quark_disconnect_error_authentication(),
			BedwireServer::REASON_OVERLOAD => "Too much network traffic" . ($overloadCause !== null ? " ($overloadCause)" : ""),
			BedwireServer::REASON_SHUTDOWN => "Network shutting down",
			default => "Disconnected by the server"
		};
	}

	private function openSession(int $sessionId, string $address, string $networkId, ?string $identityDigest, bool $issuerVerified) : void{
		$identity = new BedwireIdentityKey($identityDigest);
		if($this->server->isProxyOnly() && !$this->server->isTrustedProxy($identity)){
			$this->disconnectNative($sessionId);
			return;
		}
		[$ip, $port] = self::splitAddress($address);
		if(isset($this->blockedAddresses[$ip])){
			if($this->blockedAddresses[$ip] > time()){
				$this->disconnectNative($sessionId);
				return;
			}
			unset($this->blockedAddresses[$ip]);
		}

		$session = new NetworkSession(
			$this->server,
			$this->network->getSessionManager(),
			new BedwirePacketSender($sessionId, $this),
			$this->packetBroadcaster,
			$this->entityEventBroadcaster,
			$this->compressor,
			$this->typeConverter,
			$ip,
			$port,
			//always set, so sessions skip Bedrock encryption, which NetherNet's DTLS already provides
			$identity,
			true,
			measureStackLatency: true,
			sctpRecoveryProfile: $this->sctpRecoveryProfile
		);
		$this->sessions[$sessionId] = $session;
		$this->sessionIds[spl_object_id($session)] = $sessionId;
		$session->getLogger()->debug("NetherNet network ID $networkId" . ($identityDigest !== null ? ($issuerVerified ? ", Microsoft-verified identity" : ", self-signed identity") : ""));
	}

	/**
	 * @return array{string, int}
	 */
	private static function splitAddress(string $address) : array{
		$colon = strrpos($address, ":");
		if($address === "" || $colon === false){
			return ["0.0.0.0", 0];
		}
		return [trim(substr($address, 0, $colon), "[]"), (int) substr($address, $colon + 1)];
	}

	/**
	 * @param string[] $packets
	 * @phpstan-param list<string> $packets
	 */
	private function handlePackets(int $sessionId, array $packets) : void{
		$session = $this->sessions[$sessionId] ?? null;
		if($session === null){
			return;
		}

		try{
			$session->handleDecodedPackets($packets);
		}catch(PacketHandlingException $e){
			$session->disconnectWithError(
				reason: "Bad packet: " . $e->getMessage(),
				disconnectScreenMessage: KnownTranslationFactory::quark_disconnect_error_badPacket()
			);
			$session->getLogger()->debug(implode("\n", Utils::printableExceptionInfo($e)));
		}catch(\Throwable $e){
			$this->server->getLogger()->emergency("Crash occurred while handling a packet from session: " . $session->getDisplayName());
			throw $e;
		}
	}

	/**
	 * @internal
	 */
	public function putBatch(int $sessionId, string $batch, int $offset, ?int $receiptId = null) : void{
		$bedwire = $this->bedwire;
		if($bedwire === null || !isset($this->sessions[$sessionId])){
			return;
		}
		try{
			$this->sendRawBatch($bedwire, $sessionId, $batch, $offset);
		}catch(\ValueError $e){
			//a split batch may already have dropped the session when its queue overflowed
			($this->sessions[$sessionId] ?? null)?->disconnectWithError("Failed to send packet: " . $e->getMessage());
			return;
		}
		if($receiptId !== null && isset($this->sessions[$sessionId])){
			$this->sendReceipt($bedwire, $sessionId, $receiptId);
		}
	}

	/**
	 * Queues a receipt behind the session's earlier sends, deferred ones included, so it is answered after them.
	 */
	private function sendReceipt(BedwireServer $bedwire, int $sessionId, int $receiptId) : void{
		if(isset($this->deferred[$sessionId])){
			$this->defer($sessionId, 8, fn() => $this->sendReceipt($bedwire, $sessionId, $receiptId));
			return;
		}
		try{
			$bedwire->sendReceipt($sessionId, $receiptId);
		}catch(BackpressureException){
			$this->defer($sessionId, 8, fn() => $this->sendReceipt($bedwire, $sessionId, $receiptId));
		}
	}

	/**
	 * Queues the batch behind any deferred sends of the session, or defers it when the command ring is full.
	 *
	 * @throws \ValueError
	 */
	private function sendRawBatch(BedwireServer $bedwire, int $sessionId, string $batch, int $offset) : void{
		if(isset($this->deferred[$sessionId])){
			$this->defer($sessionId, strlen($batch), fn() => $this->sendRawBatch($bedwire, $sessionId, $batch, $offset));
			return;
		}
		try{
			$bedwire->sendRawBatch($sessionId, $batch, $offset);
		}catch(BackpressureException){
			$this->defer($sessionId, strlen($batch), fn() => $this->sendRawBatch($bedwire, $sessionId, $batch, $offset));
		}catch(\ValueError $e){
			$ends = [];
			$reader = new ByteBufferReader($batch);
			$reader->setOffset($offset);
			try{
				while($reader->getUnreadLength() > 0){
					$reader->readByteArray(VarInt::readUnsignedInt($reader));
					$ends[] = $reader->getOffset();
				}
			}catch(DataDecodeException){
				throw $e;
			}
			if(count($ends) < 2){
				throw $e;
			}
			$middle = $ends[intdiv(count($ends), 2) - 1];
			$this->sendRawBatch($bedwire, $sessionId, substr($batch, $offset, $middle - $offset), 0);
			if(isset($this->sessions[$sessionId]) || ($this->pendingDisconnects[$sessionId] ?? false)){
				$this->sendRawBatch($bedwire, $sessionId, $batch, $middle);
			}
		}
	}

	/**
	 * @internal
	 */
	public function acceptLogin(int $sessionId, string $clientPublicKeyDer) : void{
		if($this->bedwire === null || !isset($this->sessions[$sessionId])){
			return;
		}
		$this->acceptLoginNow($this->bedwire, $sessionId, $clientPublicKeyDer);
	}

	private function acceptLoginNow(BedwireServer $bedwire, int $sessionId, string $clientPublicKeyDer) : void{
		if(isset($this->deferred[$sessionId])){
			$this->defer($sessionId, strlen($clientPublicKeyDer), fn() => $this->acceptLoginNow($bedwire, $sessionId, $clientPublicKeyDer));
			return;
		}
		try{
			$bedwire->acceptLogin($sessionId, $clientPublicKeyDer);
		}catch(BackpressureException){
			$this->defer($sessionId, strlen($clientPublicKeyDer), fn() => $this->acceptLoginNow($bedwire, $sessionId, $clientPublicKeyDer));
		}catch(\ValueError $e){
			$this->dropSession($sessionId, "Invalid login key: " . $e->getMessage());
		}
	}

	/**
	 * @phpstan-param \Closure() : void $send
	 */
	private function defer(int $sessionId, int $bytes, \Closure $send) : void{
		//Each deferred send also retains PHP objects and a queue entry.
		$bytes += 1024;
		if($this->deferredBytes + $bytes > self::MAX_DEFERRED_BYTES){
			$this->dropSession($sessionId, "Network send queue is full");
			return;
		}
		$this->deferred[$sessionId][] = [$bytes, $send];
		$this->deferredSince[$sessionId] ??= $this->server->getTick();
		$this->deferredBytes += $bytes;
	}

	/**
	 * Retries deferred sends in order, until the command ring fills up again.
	 */
	private function flushDeferred() : void{
		if($this->deferred === [] || $this->flushingDeferred){
			return;
		}
		$this->flushingDeferred = true;
		try{
			$this->retryDeferred($this->bedwire);
		}finally{
			$this->flushingDeferred = false;
		}
	}

	private function retryDeferred(?BedwireServer $bedwire) : void{
		$tick = $this->server->getTick();
		foreach($this->deferredSince as $sessionId => $since){
			if($tick - $since > self::MAX_DEFERRED_TICKS){
				$this->dropSession($sessionId, "Network send queue is stuck");
				if($this->bedwire !== $bedwire){
					return;
				}
			}
		}
		//sends can drop or queue for other sessions, so each queue is read fresh
		foreach(array_keys($this->deferred) as $sessionId){
			$queue = $this->deferred[$sessionId] ?? null;
			if($queue === null){
				continue;
			}
			$since = $this->deferredSince[$sessionId];
			unset($this->deferred[$sessionId], $this->deferredSince[$sessionId]);
			$progressed = false;
			foreach($queue as $i => [$bytes, $send]){
				$this->deferredBytes -= $bytes;
				$failure = null;
				try{
					$send();
				}catch(\ValueError $e){
					$failure = $e;
				}
				if($this->bedwire !== $bedwire){
					return;
				}
				if($failure !== null || (!isset($this->sessions[$sessionId]) && !($this->pendingDisconnects[$sessionId] ?? false))){
					foreach(array_slice($queue, $i + 1) as [$unsent]){
						$this->deferredBytes -= $unsent;
					}
					if($failure !== null){
						$this->dropSession($sessionId, "Failed to send packet: " . $failure->getMessage());
						if($this->bedwire !== $bedwire){
							return;
						}
					}else{
						$this->discardDeferred($sessionId);
					}
					continue 2;
				}
				if(isset($this->deferred[$sessionId])){
					//The ring is blocked. Keep the rest queued in order without invoking their callbacks.
					array_push($this->deferred[$sessionId], ...array_slice($queue, $i + 1));
					$this->deferredSince[$sessionId] = $progressed ? $tick : $since;
					return;
				}
				$progressed = true;
			}
		}
	}

	/**
	 * @return int the bytes the session's deferred sends held
	 */
	private function discardDeferred(int $sessionId) : int{
		$discarded = 0;
		foreach($this->deferred[$sessionId] ?? [] as [$bytes]){
			$discarded += $bytes;
		}
		$this->deferredBytes -= $discarded;
		unset($this->deferred[$sessionId], $this->deferredSince[$sessionId]);
		return $discarded;
	}

	/**
	 * Closes the session at once, dropping whatever it still had to send.
	 */
	private function dropSession(int $sessionId, string $reason) : void{
		$this->discardDeferred($sessionId);
		//a closed session waiting on its queue is disconnected here, not again by flushPendingDisconnects
		unset($this->pendingDisconnects[$sessionId]);
		$session = $this->sessions[$sessionId] ?? null;
		if($session !== null){
			$this->close($sessionId);
			$session->disconnectWithError($reason);
		}else{
			$this->disconnectNative($sessionId);
		}
	}

	/**
	 * @internal
	 */
	public function close(int $sessionId) : void{
		if(isset($this->sessions[$sessionId])){
			unset($this->sessionIds[spl_object_id($this->sessions[$sessionId])], $this->sessions[$sessionId]);
			if(isset($this->deferred[$sessionId])){
				//the disconnect waits for what the session still had to send, such as its kick message
				$this->pendingDisconnects[$sessionId] = true;
			}else{
				$this->disconnectNative($sessionId);
			}
		}
	}

	private function disconnectNative(int $sessionId) : void{
		try{
			$this->bedwire?->disconnect($sessionId);
		}catch(BackpressureException){
			$this->pendingDisconnects[$sessionId] = false;
		}
	}

	/**
	 * Sends a payload to the session's client on the unreliable channel, as it is given: it is not batched,
	 * compressed or encrypted, and it may arrive out of order or not at all. Does nothing if the session is not
	 * connected through this interface.
	 */
	public function sendUnreliablePacket(NetworkSession $session, string $payload) : void{
		$sessionId = $this->sessionIds[spl_object_id($session)] ?? null;
		if($sessionId !== null){
			try{
				$this->bedwire?->sendUnreliable($sessionId, $payload);
			}catch(BackpressureException){
				//unreliable payloads may be lost anyway, so a full queue just drops this one
			}
		}
	}

	/**
	 * Sets what receives the payloads clients send on the unreliable channel. They arrive in no particular order,
	 * so they are kept out of the session's packet stream; without a handler they are dropped. They are only
	 * delivered when transport.nethernet.unreliable-events is enabled.
	 *
	 * @phpstan-param (\Closure(NetworkSession $session, string $payload) : void)|null $handler
	 */
	public function setUnreliablePacketHandler(?\Closure $handler) : void{
		$this->unreliablePacketHandler = $handler;
	}

	public function shutdown() : void{
		$bedwire = $this->bedwire;
		if($bedwire === null || $this->shuttingDown){
			return;
		}
		$this->shuttingDown = true;
		$error = null;
		$notifierId = $this->sleeperNotifierId;
		$this->sleeperNotifierId = null;
		try{
			if($notifierId !== null){
				$this->server->getTickSleeper()->removeNotifier($notifierId);
			}
			//Give queued kick messages and disconnects a last chance to reach the command ring.
			$this->flushDeferred();
			$this->flushPendingDisconnects($bedwire);
		}catch(\Throwable $e){
			$error = $e;
		}
		try{
			$bedwire->stop(2000);
		}catch(\Throwable $e){
			$error ??= $e;
		}
		//Release references in queued sends so the native signal closes before we join the wakeup thread.
		$this->deferred = [];
		$this->deferredSince = [];
		$this->deferredBytes = 0;
		$this->pendingDisconnects = [];
		$this->publishedStatus = "";
		$this->bytesSent = $this->bytesReceived = 0;
		$this->eventTick = -1;
		$this->bedwire = null;
		unset($bedwire);
		$thread = $this->wakeupThread;
		$this->wakeupThread = null;
		if($thread !== null){
			try{
				if($thread->isStarted()){
					$thread->quit();
				}else{
					ThreadManager::getInstance()->remove($thread);
				}
			}catch(\Throwable $e){
				$error ??= $e;
			}
		}
		$sessions = $this->sessions;
		$this->sessions = [];
		$this->sessionIds = [];
		foreach($sessions as $session){
			try{
				$session->onClientDisconnect("Network shutting down");
			}catch(\Throwable $e){
				$error ??= $e;
			}
		}
		$this->shuttingDown = false;
		if($error !== null){
			throw $error;
		}
	}

	/**
	 * NetherNet has no raw socket to filter, so blocked addresses are disconnected as soon as they connect.
	 */
	public function blockAddress(string $address, int $timeout = 300) : void{
		$this->blockedAddresses[$address] = $timeout < 0 ? PHP_INT_MAX : time() + $timeout;
	}

	public function unblockAddress(string $address) : void{
		unset($this->blockedAddresses[$address]);
	}

	public function sendRawPacket(string $address, int $port, string $payload) : void{}

	public function addRawPacketFilter(string $regex) : void{}
}
