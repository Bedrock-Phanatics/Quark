<?php

declare(strict_types=1);

namespace quark\network\mcpe;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\NetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\snooze\SleeperHandler;
use quark\entity\Attribute;
use quark\entity\AttributeMap;
use quark\entity\Entity;
use quark\lang\KnownTranslationFactory;
use quark\network\mcpe\compression\NativeCompressor;
use quark\network\mcpe\handler\SessionStartPacketHandler;
use quark\network\mcpe\iris\IrisIdentityKey;
use quark\network\mcpe\iris\IrisInterface;
use quark\network\mcpe\iris\IrisWakeupThread;
use quark\network\Network;
use quark\network\PacketHandlingException;
use quark\network\TransportIdentityException;
use quark\player\Player;
use quark\plugin\PluginManager;
use quark\pulse\internal\PulseRecorder;
use quark\pulse\internal\PulseZones;
use quark\scheduler\AsyncPool;
use quark\Server;
use quark\world\WorldManager;
use Vow\Deferred;
use function array_fill;
use function array_map;
use function array_slice;
use function base64_decode;
use function bin2hex;
use function explode;
use function extension_loaded;
use function fclose;
use function fwrite;
use function implode;
use function intdiv;
use function is_resource;
use function iterator_to_array;
use function mkdir;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function openssl_sign;
use function openssl_verify;
use function pack;
use function random_bytes;
use function str_repeat;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_client;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function time;
use const OPENSSL_ALGO_SHA384;
use const OPENSSL_KEYTYPE_EC;
use const PHP_OS_FAMILY;

final class IrisTransportTest extends TestCase{
	public function testMutualAuthenticationAndProbeSeparation() : void{
		$options = ["private_key_type" => OPENSSL_KEYTYPE_EC, "curve_name" => JwtUtils::BEDROCK_SIGNING_KEY_CURVE_NAME];
		$proxy = openssl_pkey_new($options);
		$backend = openssl_pkey_new($options);
		self::assertNotFalse($proxy);
		self::assertNotFalse($backend);
		$details = openssl_pkey_get_details($proxy);
		$server = openssl_pkey_get_details($backend);
		self::assertNotFalse($details);
		self::assertNotFalse($server);
		$der = base64_decode(implode("", array_slice(explode("\n", $details["key"], 64), 1, -2)), true);
		self::assertNotFalse($der);
		$sec1 = substr($der, -97);
		$q = random_bytes(32);
		$b = random_bytes(32);
		self::assertTrue(openssl_sign("Bifrost-Iris-v1" . $q . $b, $sig, $proxy, OPENSSL_ALGO_SHA384));
		$proof = $b . $sec1 . $sig;
		$result = IrisIdentityKey::authenticate($q, $proof, [$der], $backend, 42);
		self::assertNotNull($result);
		[$identity, $reply] = $result;
		self::assertNotNull($identity);
		$identity->verify($der);
		self::assertSame(1, openssl_verify("Quark-Iris-v1" . $q . $b, $reply, $server["key"], OPENSSL_ALGO_SHA384));
		foreach(["", substr($proof, 0, -1), $proof . "\0", $b . "\0" . $sec1 . $sig] as $bad){
			self::assertNull(IrisIdentityKey::authenticate($q, $bad, [$der], $backend, 42));
		}
		self::assertNull(IrisIdentityKey::authenticate(random_bytes(32), $proof, [$der], $backend, 42));
		self::assertNull(IrisIdentityKey::authenticate($q, $proof, [], $backend, 42));
		self::assertTrue(openssl_sign("Bifrost-Probe-v1" . $q . $b, $sig, $proxy, OPENSSL_ALGO_SHA384));
		$probe = IrisIdentityKey::authenticate($q, $b . "\0" . $sec1 . $sig, [$der], $backend, 42);
		self::assertNotNull($probe);
		self::assertNull($probe[0]);
		self::assertSame("\0\0\0\x2a", substr($probe[1], 0, 4));
		self::assertSame(1, openssl_verify("Quark-Probe-v1" . $q . $b . "\0\0\0\x2a", substr($probe[1], 4), $server["key"], OPENSSL_ALGO_SHA384));
		$this->expectException(TransportIdentityException::class);
		$identity->verify($server["key"]);
	}

	public function testStackPingEchoScalesRemainSeparateFromProxyMarkers() : void{
		$probe = new \ReflectionMethod(NetworkSession::class, "sendStackPingProbe");
		$timestamp = new \ReflectionProperty(NetworkSession::class, "stackPingTimestamp");
		foreach([0, 1, 1000, 1_000_000] as $scale){
			$session = $this->getMockBuilder(NetworkSession::class)->disableOriginalConstructor()->onlyMethods(["sendDataPacket"])->getMock();
			$session->expects(self::once())->method("sendDataPacket")->willReturn(true);
			$probe->invoke($session, 1);
			$request = $timestamp->getValue($session);
			self::assertIsInt($request);
			self::assertGreaterThan(0xffffffff, intdiv($request, 1000));
			self::assertSame(2, intdiv($request, 1000) % 4);
			self::assertSame($request * 1_000_000, (int) ($request * 1_000_000.0));
			self::assertLessThanOrEqual(8_589_934_591_000, $request);
			$session->handleStackPingResponse(NetworkStackLatencyPacket::response($request + 1));
			self::assertNull($session->getPing());
			$writer = new ByteBufferWriter();
			NetworkStackLatencyPacket::response($scale === 0 ? intdiv($request, 1000) : $request * $scale)->encode($writer);
			$echo = NetworkStackLatencyPacket::response(0);
			$echo->decode(new ByteBufferReader($writer->getData()));
			$session->handleStackPingResponse($echo);
			self::assertNotNull($session->getPing());
		}
	}

	public function testUncompressedFramesSkipOnlyTheAlgorithmByte() : void{
		$packets = ["\xff", str_repeat("x", 65536), "last"];
		$body = NetworkSession::encodeBatch($packets);
		$framed = NetworkSession::encodeRawBatch($packets, true);
		self::assertSame("\xff" . $body, $framed);
		$split = new \ReflectionMethod(NetworkSession::class, "splitBatch");
		foreach([$body, $framed] as $offset => $batch){
			$decoded = $split->invoke(null, $batch, $offset);
			self::assertInstanceOf(\Generator::class, $decoded);
			self::assertSame($packets, iterator_to_array($decoded));
		}
	}

	public function testBadPacketDetailsStayOnTheServer() : void{
		$interface = (new \ReflectionClass(IrisInterface::class))->newInstanceWithoutConstructor();
		$session = $this->createMock(NetworkSession::class);
		$session->method("handleEncoded")->willThrowException(new PacketHandlingException("internal detail"));
		$session->expects(self::once())->method("disconnectWithError")->with(
			"Bad packet: internal detail", KnownTranslationFactory::quark_disconnect_error_badPacket()
		);
		(new \ReflectionProperty(IrisInterface::class, "sessions"))->setValue($interface, [5 => $session]);
		(new \ReflectionMethod(IrisInterface::class, "receive"))->invoke($interface, 5, "invalid");
	}

	public function testDeferredTrafficPausesOnlyTheAffectedChunkStream() : void{
		$interface = (new \ReflectionClass(IrisInterface::class))->newInstanceWithoutConstructor();
		$sessions = [];
		foreach([1, 2] as $id){
			$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
			(new \ReflectionProperty(NetworkSession::class, "compressedQueue"))->setValue($session, new \SplQueue());
			$sessions[$id] = $session;
		}
		(new \ReflectionProperty(IrisInterface::class, "sessions"))->setValue($interface, $sessions);
		(new \ReflectionMethod(IrisInterface::class, "defer"))->invoke($interface, 1, "chunk", 4, false);
		$interface->send(1, "update", true, 5);
		self::assertTrue($sessions[1]->hasPendingPacketBatches());
		self::assertFalse($sessions[2]->hasPendingPacketBatches());

		// Simulate the last two successful writes before the writable event finishes.
		/** @var array<int, \SplQueue<array{string, ?int, bool}>> $queues */
		$queues = (new \ReflectionProperty(IrisInterface::class, "deferred"))->getValue($interface);
		self::assertSame(["chunk", 4, false], $queues[1]->dequeue());
		self::assertSame(["update", 5, true], $queues[1]->dequeue());
		(new \ReflectionMethod(IrisInterface::class, "resume"))->invoke($interface, 1);
		self::assertFalse($sessions[1]->hasPendingPacketBatches());
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testHitTradeFlushesUpToFourTimesPerRole(bool $attackFirst) : void{
		PulseZones::init();
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		$sender = $this->createMock(PacketSender::class);
		$sent = [];
		$sender->expects(self::exactly(10))->method("send")->willReturnCallback(static function(string $batch) use (&$sent) : void{
			$sent[] = $batch;
		});
		(new \ReflectionProperty(NetworkSession::class, "sender"))->setValue($session, $sender);
		(new \ReflectionProperty(NetworkSession::class, "compressedQueue"))->setValue($session, new \SplQueue());
		$enabled = new \ReflectionProperty(NetworkSession::class, "latencySensitiveFlushEnabled");
		$enabled->setValue($session, false);
		$buffer = new \ReflectionProperty(NetworkSession::class, "sendBuffer");
		$buffer->setValue($session, ["attack"]);
		$session->flushLatencySensitiveOutput(true);
		self::assertSame(["attack"], $buffer->getValue($session));
		$enabled->setValue($session, true);
		if($attackFirst){
			$session->flushLatencySensitiveOutput();
		}
		$player = $this->createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, new \PrefixedLogger($this->createMock(\Logger::class), "test"));
		$attributes = new AttributeMap();
		$health = new Attribute(Attribute::HEALTH, 0, 20, 20);
		$health->setValue(18);
		$attributes->add($health);
		$player->method("getAttributeMap")->willReturn($attributes);
		(new \ReflectionProperty(NetworkSession::class, "player"))->setValue($session, $player);
		$broadcaster = $this->createMock(EntityEventBroadcaster::class);
		$broadcaster->expects(self::once())->method("syncAttributes")->willReturnCallback(static function() use ($session, $health) : void{
			$health->setValue(16);
			$session->flushLatencySensitiveOutput(true);
			$session->flushLatencySensitiveOutput();
		});
		(new \ReflectionProperty(NetworkSession::class, "entityEventBroadcaster"))->setValue($session, $broadcaster);
		$buffer->setValue($session, ["motion"]);
		$session->flushLatencySensitiveOutput(true);
		self::assertTrue($health->isDesynchronized());
		self::assertSame([], $buffer->getValue($session));
		if(!$attackFirst){
			$buffer->setValue($session, ["counterattack"]);
			$session->flushLatencySensitiveOutput();
			self::assertSame([], $buffer->getValue($session));
		}
		$health->markSynchronized();
		$expected = $attackFirst ? ["attack", "motion"] : ["motion", "counterattack"];
		for($i = 2; $i <= 4; ++$i){
			foreach([false, true] as $victim){
				$packet = ($victim ? "motion" : "attack") . $i;
				$expected[] = $packet;
				$buffer->setValue($session, [$packet]);
				$session->flushLatencySensitiveOutput($victim);
				self::assertSame([], $buffer->getValue($session));
			}
		}
		self::assertSame(array_map(static fn(string $packet) => NetworkSession::encodeBatch([$packet]), $expected), $sent);
		$buffer->setValue($session, ["later"]);
		$session->flushLatencySensitiveOutput(true);
		$session->flushLatencySensitiveOutput();
		self::assertSame(["later"], $buffer->getValue($session));
		(new \ReflectionProperty(NetworkSession::class, "connectTime"))->setValue($session, time());
		$session->tick();
		$session->flushLatencySensitiveOutput();
		$buffer->setValue($session, ["next"]);
		$session->flushLatencySensitiveOutput(true);
		self::assertSame([], $buffer->getValue($session));
		self::assertSame([NetworkSession::encodeBatch(["later"]), NetworkSession::encodeBatch(["next"])], array_slice($sent, 8));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testImmediateFeedbackLeavesBeforeTheNextIrisEvent(bool $deferred) : void{
		if(!extension_loaded("iris") || PHP_OS_FAMILY !== "Linux"){
			self::markTestSkipped("Requires ext-iris");
		}
		$dir = sys_get_temp_dir() . "/quark-" . bin2hex(random_bytes(8));
		self::assertTrue(mkdir($dir, 0700));
		try{
			$path = $dir . "/socket";
			$listener = new \Iris\Server($path, 0, 1);
			$peer = stream_socket_client("unix://" . $path);
			self::assertIsResource($peer);
			$preface = "IRIS\x01\x01\x00\x00" . pack("N", 2 << 20);
			fwrite($peer, $preface);
			$listener->poll();
			$open = $listener->next();
			self::assertNotNull($open);
			self::assertSame(1, $open[0]);
			$id = $open[1];
			fwrite($peer, pack("N", 1) . "a" . pack("N", 1) . "b");
			stream_set_blocking($peer, false);
			$interface = (new \ReflectionClass(IrisInterface::class))->newInstanceWithoutConstructor();
			$session = $this->createMock(NetworkSession::class);
			$session->expects(self::exactly(2))->method("handleEncoded")->willReturnCallback(static function(string $input) use ($interface, $id, $peer, $preface, $deferred) : void{
				if($input === "a"){
					if($deferred){
						(new \ReflectionMethod(IrisInterface::class, "defer"))->invoke($interface, $id, "chunk", null, false);
					}else{
						$interface->send($id, "chunk", false, null);
					}
					$interface->send($id, "attack", true, null);
					$interface->send($id, "motion", true, null);
					if($deferred){
						(new \ReflectionMethod(IrisInterface::class, "resume"))->invoke($interface, $id);
					}
				}else{
					$expected = $preface . pack("N", 5) . "chunk" . pack("N", 6) . "attack" . pack("N", 6) . "motion";
					self::assertSame($expected, stream_get_contents($peer, strlen($expected)));
				}
			});
			(new \ReflectionProperty(IrisInterface::class, "server"))->setValue($interface, self::createStub(Server::class));
			(new \ReflectionProperty(IrisInterface::class, "listener"))->setValue($interface, $listener);
			(new \ReflectionProperty(IrisInterface::class, "running"))->setValue($interface, true);
			(new \ReflectionProperty(IrisInterface::class, "sessions"))->setValue($interface, [$id => $session]);
			$interface->processPendingInput();
		}finally{
			if(isset($peer) && is_resource($peer)){
				fclose($peer);
			}
			if(isset($listener)){
				$listener->shutdown();
			}
			\quark\utils\Filesystem::recursiveUnlink($dir);
		}
	}

	public function testPreWorldInputAndTickShareEventBudget() : void{
		if(!extension_loaded("iris") || PHP_OS_FAMILY !== "Linux"){
			self::markTestSkipped("Requires ext-iris");
		}
		$dir = sys_get_temp_dir() . "/quark-" . bin2hex(random_bytes(8));
		self::assertTrue(mkdir($dir, 0700));
		try{
			$path = $dir . "/socket";
			$listener = new \Iris\Server($path, 0, 1);
			$peer = stream_socket_client("unix://" . $path);
			self::assertIsResource($peer);
			fwrite($peer, "IRIS\x01\x01\x00\x00" . pack("N", 2 << 20));
			$listener->poll();
			$open = $listener->next();
			self::assertNotNull($open);
			$server = new \ReflectionClass(Server::class)->newInstanceWithoutConstructor();
			$interface = new \ReflectionClass(IrisInterface::class)->newInstanceWithoutConstructor();
			$thread = new IrisWakeupThread($listener->fd(), new SleeperHandler()->addNotifier(static function() : void{}));
			$thread->setClassLoaders([]);
			self::assertTrue($thread->start());
			$session = $this->createMock(NetworkSession::class);
			$counter = new class{
				public int $received = 0;
			};
			$session->method("handleEncoded")->willReturnCallback(static function() use ($counter) : void{
				++$counter->received;
			});
			foreach(["server" => $server, "listener" => $listener, "running" => true, "thread" => $thread, "sessions" => [$open[1] => $session]] as $name => $value){
				new \ReflectionProperty(IrisInterface::class, $name)->setValue($interface, $value);
			}

			$frame = pack("N", 1) . "x";
			fwrite($peer, str_repeat($frame, 4095));
			// Native polls return at most 256 frames per connection.
			for($i = 0; $i < 16; ++$i){
				$interface->processPendingInput();
			}
			self::assertSame(4095, $counter->received);
			fwrite($peer, $frame . $frame);
			$interface->tick();
			self::assertSame(4096, $counter->received);
			new \ReflectionProperty(Server::class, "tickCounter")->setValue($server, 1);
			$interface->processPendingInput();
			self::assertSame(4097, $counter->received);
		}finally{
			if(isset($thread)){
				$thread->quit();
			}
			if(isset($peer) && is_resource($peer)){
				fclose($peer);
			}
			if(isset($listener)){
				$listener->shutdown();
			}
			\quark\utils\Filesystem::recursiveUnlink($dir);
		}
	}

	public function testSchedulerInputIsProcessedBeforeWorldTick() : void{
		if(!extension_loaded("iris") || PHP_OS_FAMILY !== "Linux"){
			self::markTestSkipped("Requires ext-iris");
		}
		PulseZones::init();
		$dir = sys_get_temp_dir() . "/quark-" . bin2hex(random_bytes(8));
		self::assertTrue(mkdir($dir, 0700));
		try{
			$path = $dir . "/socket";
			$listener = new \Iris\Server($path, 0, 1);
			$peer = stream_socket_client("unix://" . $path);
			self::assertIsResource($peer);
			fwrite($peer, "IRIS\x01\x01\x00\x00" . pack("N", 2 << 20));
			$listener->poll();
			$open = $listener->next();
			self::assertNotNull($open);
			$server = new \ReflectionClass(Server::class)->newInstanceWithoutConstructor();
			$network = new Network($this->createMock(\Logger::class));
			$interface = new \ReflectionClass(IrisInterface::class)->newInstanceWithoutConstructor();
			$session = $this->createMock(NetworkSession::class);
			$received = [];
			$session->expects(self::once())->method("handleEncoded")->willReturnCallback(static function(string $input) use (&$received) : void{
				$received[] = $input;
			});
			(new \ReflectionProperty(IrisInterface::class, "server"))->setValue($interface, $server);
			(new \ReflectionProperty(IrisInterface::class, "listener"))->setValue($interface, $listener);
			(new \ReflectionProperty(IrisInterface::class, "running"))->setValue($interface, true);
			(new \ReflectionProperty(IrisInterface::class, "sessions"))->setValue($interface, [$open[1] => $session]);
			(new \ReflectionProperty(Network::class, "interfaces"))->setValue($network, [$interface]);
			$plugins = $this->createMock(PluginManager::class);
			$plugins->expects(self::once())->method("tickSchedulers")->willReturnCallback(static function() use ($peer) : void{
				fwrite($peer, pack("N", 4) . "move");
			});
			$pool = $this->createMock(AsyncPool::class);
			$worlds = $this->createMock(WorldManager::class);
			$worlds->expects(self::once())->method("tick")->with(1)->willReturnCallback(static function() use (&$received) : void{
				self::assertSame(["move"], $received);
				throw new \RuntimeException("world tick reached");
			});
			foreach(["network" => $network, "pluginManager" => $plugins, "asyncPool" => $pool, "worldManager" => $worlds, "pulse" => new PulseRecorder($pool)] as $name => $value){
				(new \ReflectionProperty(Server::class, $name))->setValue($server, $value);
			}
			$this->expectExceptionMessage("world tick reached");
			(new \ReflectionMethod(Server::class, "tick"))->invoke($server);
		}finally{
			if(isset($peer) && is_resource($peer)){
				fclose($peer);
			}
			if(isset($listener)){
				$listener->shutdown();
			}
			\quark\utils\Filesystem::recursiveUnlink($dir);
		}
	}

	public function testImmediateBatchesCannotOvertakePendingCompression() : void{
		PulseZones::init();
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		/** @var \ArrayObject<int, array{string, bool, ?int}> $sent */
		$sent = new \ArrayObject();
		$sender = $this->createMock(PacketSender::class);
		$sender->method("send")->willReturnCallback(static function(string $batch, bool $immediate, ?int $receipt) use ($sent) : void{
			$sent[] = [$batch, $immediate, $receipt];
		});
		(new \ReflectionProperty(NetworkSession::class, "sender"))->setValue($session, $sender);
		(new \ReflectionProperty(NetworkSession::class, "compressedQueue"))->setValue($session, new \SplQueue());
		/** @var Deferred<string> $pending */
		$pending = new Deferred();
		$session->queueCompressed("first");
		$session->queueCompressed($pending->promise);
		$session->queueCompressed("last", true);
		self::assertSame([["first", false, null]], $sent->getArrayCopy());
		$pending->resolve("middle");
		self::assertSame([["first", false, null], ["middle", false, null], ["last", true, null]], $sent->getArrayCopy());
	}

	public function testLargeBatchesSplitOnPacketBoundaries() : void{
		$split = new \ReflectionMethod(NetworkSession::class, "uncompressedFrames");
		$first = array_fill(0, 1024, "a");
		$second = [str_repeat("b", 1024 * 1024)];
		$third = [str_repeat("c", 1024 * 1024), "d"];
		$frames = $split->invoke(null, [...$first, ...$second, ...$third]);
		self::assertInstanceOf(\Generator::class, $frames);
		self::assertSame([
			["\xff" . NetworkSession::encodeBatch($first), false],
			["\xff" . NetworkSession::encodeBatch($second), false],
			["\xff" . NetworkSession::encodeBatch($third), true],
		], iterator_to_array($frames));
	}

	public function testUncompressedNetworkSettings() : void{
		$session = $this->createMock(NetworkSession::class);
		$session->method("getCompressor")->willReturn(new NativeCompressor(CompressionAlgorithm::NONE));
		$session->expects(self::once())->method("sendDataPacketGroup")->with(self::callback(
			static fn(array $packets) : bool => $packets[0] instanceof NetworkSettingsPacket &&
				$packets[0]->getCompressionAlgorithm() === CompressionAlgorithm::NONE &&
				$packets[0]->getCompressionThreshold() === NetworkSettingsPacket::COMPRESS_NOTHING
		))->willReturn(true);
		$handler = new SessionStartPacketHandler($session, static function() : void{});
		self::assertTrue($handler->handleRequestNetworkSettings(RequestNetworkSettingsPacket::create(ProtocolInfo::CURRENT_PROTOCOL)));
	}
}
