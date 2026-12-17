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

namespace quark\network\mcpe;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\VarInt;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\network\mcpe\protocol\types\command\raw\CommandRawData;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use quark\command\Command;
use quark\command\CommandArgs;
use quark\command\CommandSender;
use quark\command\SimpleCommandMap;
use quark\command\TestCommandSender;
use quark\entity\Skin;
use quark\lang\Language;
use quark\network\mcpe\handler\InGamePacketHandler;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\network\NetworkSessionManager;
use quark\network\PacketHandlingException;
use quark\permission\DefaultPermissions;
use quark\permission\Permission;
use quark\permission\PermissionManager;
use quark\player\Player;
use quark\player\XboxLivePlayerInfo;
use quark\pulse\internal\PulseZones;
use quark\pulse\Pulse;
use quark\Server;
use quark\ServerConfigGroup;
use quark\utils\ObjectSet;
use quark\YmlServerProperties;
use Ramsey\Uuid\Uuid;
use Vow\CancelledException;
use Vow\Deferred;
use function array_map;
use function chr;
use function hrtime;
use function str_repeat;
use function strlen;

final class NetworkSessionTest extends TestCase{

	protected function setUp() : void{
		Pulse::reset();
		PulseZones::init();
	}

	protected function tearDown() : void{
		Pulse::reset();
	}

	private function set(NetworkSession $session, string $property, mixed $value) : void{
		new \ReflectionProperty(NetworkSession::class, $property)->setValue($session, $value);
	}

	/**
	 * @phpstan-param \Closure(NetworkSession, string, ?int) : void $onSend
	 */
	private function session(\Closure $onSend) : NetworkSession{
		$session = new \ReflectionClass(NetworkSession::class)->newInstanceWithoutConstructor();
		$language = $this->createMock(Language::class);
		$language->method("translate")->willReturn("");
		$server = $this->createMock(Server::class);
		$server->method("getLanguage")->willReturn($language);
		$this->set($session, "server", $server);
		$this->set($session, "logger", new \PrefixedLogger($this->createMock(\Logger::class), "test"));
		$this->set($session, "compressedQueue", new \SplQueue());
		$this->set($session, "disposeHooks", new ObjectSet());
		$this->set($session, "loggedIn", true);
		$this->set($session, "packetBatchLimiter", new PacketRateLimiter("Packet Batches", 2, 100));
		$this->set($session, "gamePacketLimiter", new PacketRateLimiter("Game Packets", 10000, 1));
		$this->set($session, "sender", new class($session, $onSend) implements NativeBatchPacketSender{
			/** @phpstan-param \Closure(NetworkSession, string, ?int) : void $onSend */
			public function __construct(private NetworkSession $session, private \Closure $onSend){}

			public function send(string $payload, bool $immediate, ?int $receiptId) : void{
				$this->sendBatch($payload, 0);
			}

			public function sendBatch(string $batch, int $offset, ?int $receiptId = null) : void{
				($this->onSend)($this->session, $batch, $receiptId);
			}

			public function acceptLogin(string $clientPublicKeyDer) : void{}

			public function close(string $reason = "unknown reason") : void{}
		});
		return $session;
	}

	public function testSinglePacketBatchLengths() : void{
		foreach([0 => "\x00", 127 => "\x7f", 128 => "\x80\x01", 16383 => "\xff\x7f", 16384 => "\x80\x80\x01"] as $length => $prefix){
			$packet = str_repeat("\x00", $length);
			self::assertSame($prefix . $packet, NetworkSession::encodeBatch([$packet]));
			self::assertSame("\xff" . $prefix . $packet, NetworkSession::encodeRawBatch([$packet], true));
		}
	}

	public function testStackPingUsesOnlyThePendingResponse() : void{
		$session = $this->getMockBuilder(NetworkSession::class)
			->disableOriginalConstructor()
			->onlyMethods(["sendDataPacket"])
			->getMock();
		$probe = null;
		$session->expects(self::once())->method("sendDataPacket")->willReturnCallback(
			static function(NetworkStackLatencyPacket $packet) use (&$probe) : bool{
				$probe = $packet;
				return true;
			}
		);
		$handler = new \ReflectionClass(InGamePacketHandler::class)->newInstanceWithoutConstructor();
		new \ReflectionProperty(InGamePacketHandler::class, "session")->setValue($handler, $session);
		$session->setHandler($handler);
		$session->handleDataPacket(chr(ProtocolInfo::NETWORK_STACK_LATENCY_PACKET));

		new \ReflectionMethod(NetworkSession::class, "sendStackPingProbe")->invoke($session, 10);
		self::assertInstanceOf(NetworkStackLatencyPacket::class, $probe);
		self::assertTrue($probe->needResponse);
		$this->set($session, "stackPingSentAt", hrtime(true) - 20_000_000);
		$session->handleDataPacket(EncodedPacket::encode(NetworkStackLatencyPacket::request($probe->timestamp + 1)));
		$session->handleDataPacket(EncodedPacket::encode(NetworkStackLatencyPacket::response(0)));
		$subclient = NetworkStackLatencyPacket::response($probe->timestamp);
		$subclient->senderSubId = 1;
		$session->handleDataPacket(EncodedPacket::encode($subclient));
		self::assertNull($session->getPing());

		$response = EncodedPacket::encode(NetworkStackLatencyPacket::request($probe->timestamp * 1_000_000));
		$session->handleDataPacket($response);
		$ping = $session->getPing();
		self::assertNotNull($ping);
		self::assertGreaterThanOrEqual(20, $ping);

		$this->set($session, "stackPingSentAt", hrtime(true) - 1_000_000_000);
		$session->handleDataPacket($response);
		self::assertSame($ping, $session->getPing());

		$this->set($session, "stackPingTimestamp", 43_000);
		$this->set($session, "stackPingSentAt", hrtime(true) - 5_000_000_000);
		$session->handleDataPacket(EncodedPacket::encode(NetworkStackLatencyPacket::response(43_000)));
		self::assertSame($ping, $session->getPing());

		$this->set($session, "stackPingTimestamp", 44_000);
		$this->set($session, "stackPingSentAt", hrtime(true) - 2_000_000_000);
		$session->handleDataPacket(EncodedPacket::encode(NetworkStackLatencyPacket::response(44_000)));
		self::assertGreaterThanOrEqual(2000, $session->getPing());

		$ping = $session->getPing();
		$this->set($session, "stackPingTimestamp", 45_000);
		$this->set($session, "stackPingSentAt", hrtime(true));
		$session->setHandler(null);
		$session->setHandler($handler);
		$session->handleDataPacket(EncodedPacket::encode(NetworkStackLatencyPacket::response(45_000)));
		self::assertSame($ping, $session->getPing());

		$this->set($session, "stackPingTimestamp", 46_000);
		$this->expectException(PacketHandlingException::class);
		$session->handleDataPacket(EncodedPacket::encode(NetworkStackLatencyPacket::response(46_000)) . str_repeat("\0", 8));
	}

	/**
	 * @return \Generator<string, array{\Closure(NetworkSession) : mixed}>
	 */
	public static function flushProvider() : \Generator{
		yield "flush while connected" => [static fn(NetworkSession $session) => $session->sendDataPacket(SetTimePacket::create(1), true)];
		yield "final flush of a disconnect" => [static fn(NetworkSession $session) => $session->disconnect("test")];
	}

	/**
	 * @dataProvider flushProvider
	 * @phpstan-param \Closure(NetworkSession) : mixed $flush
	 */
	public function testSendFailureDuringFlushDisconnectsOnce(\Closure $flush) : void{
		$sends = 0;
		$session = $this->session(static function(NetworkSession $session) use (&$sends) : void{
			$sends++;
			$session->disconnectWithError("Network send queue is full");
		});
		$disposed = 0;
		/** @phpstan-var ObjectSet<\Closure() : void> $hooks */
		$hooks = new \ReflectionProperty(NetworkSession::class, "disposeHooks")->getValue($session);
		$hooks->add(static function() use (&$disposed) : void{
			$disposed++;
		});

		$flush($session);

		self::assertFalse($session->isConnected());
		self::assertLessThanOrEqual(2, $sends);
		self::assertSame(1, $disposed);
	}

	public function testOfflineDataLoadedWhileDisconnectingIsIgnored() : void{
		$session = $this->session(static function() : void{});
		$this->set($session, "disconnectGuard", true);

		new \ReflectionMethod(NetworkSession::class, "onOfflinePlayerDataLoaded")->invoke(
			$session,
			CompoundTag::create(),
			true,
			static fn() : bool => self::fail("The XUID check ran for a closing session"),
			"key"
		);

		self::assertNull(new \ReflectionProperty(NetworkSession::class, "cachedOfflinePlayerData")->getValue($session));
	}

	public function testOfflineDataLoadedAfterDisconnectIsIgnored() : void{
		$sends = 0;
		$session = $this->session(static function() use (&$sends) : void{
			$sends++;
		});
		$session->disconnect("test");
		$sentBefore = $sends;

		new \ReflectionMethod(NetworkSession::class, "onOfflinePlayerDataLoaded")->invoke(
			$session,
			CompoundTag::create(),
			true,
			static fn() : bool => self::fail("The XUID check ran for a closed session"),
			"key"
		);

		self::assertSame($sentBefore, $sends);
		self::assertNull(new \ReflectionProperty(NetworkSession::class, "cachedOfflinePlayerData")->getValue($session));
	}

	private static function chunkRadius(int $radius) : string{
		return EncodedPacket::encode(RequestChunkRadiusPacket::create($radius, 32));
	}

	public function testDiscardedLoginDiagnosticsHideThePacketContents() : void{
		$session = $this->session(static function() : void{});
		$packet = EncodedPacket::encode(LoginPacket::create(ProtocolInfo::CURRENT_PROTOCOL, "fixture auth", "fixture client data"));
		$logger = $this->createMock(\Logger::class);
		$logger->expects(self::once())->method("log")->with(
			\LogLevel::DEBUG,
			"[test] Discarded without decoding: LoginPacket (" . strlen($packet) . " bytes)"
		);
		$this->set($session, "logger", new \PrefixedLogger($logger, "test"));

		$session->handleDecodedPackets([$packet]);
	}

	public function testReconnectIgnoresSessionsWaitingForDisposal() : void{
		$old = $this->createMock(NetworkSession::class);
		$old->method("isConnected")->willReturn(false);
		$old->expects(self::never())->method("getPlayerInfo");
		$session = $this->session(static function() : void{});
		$manager = new NetworkSessionManager();
		$manager->add($old);
		$manager->add($session);
		$this->set($session, "manager", $manager);
		$this->set($session, "info", new XboxLivePlayerInfo("2535400000000000", "Steve", Uuid::uuid4(), new Skin("test", str_repeat("\0", 8192)), "en_US"));
		$this->set($session, "transportIdentityKey", null);
		$config = new \ReflectionClass(ServerConfigGroup::class)->newInstanceWithoutConstructor();
		new \ReflectionProperty(ServerConfigGroup::class, "propertyCache")->setValue($config, [YmlServerProperties::PLAYER_VERIFY_XUID => true]);
		$server = $this->createMock(Server::class);
		$server->method("getConfigGroup")->willReturn($config);
		/** @var Deferred<CompoundTag|null> $data */
		$data = new Deferred();
		$server->expects(self::once())->method("getOfflinePlayerData")->with("Steve")->willReturn($data->promise);
		$this->set($session, "server", $server);

		new \ReflectionMethod(NetworkSession::class, "setAuthenticationStatus")->invoke($session, true, true, null, "key");
	}

	public function testNativelySplitPacketsSkipBatchLimits() : void{
		$session = $this->session(static function() : void{});
		$packets = [];
		for($i = 0; $i < 400; ++$i){
			$packets[] = self::chunkRadius($i);
		}
		$session->handleDecodedPackets($packets);
		for($i = 0; $i < 250; ++$i){
			$session->handleDecodedPackets([self::chunkRadius($i)]);
		}
		self::assertTrue($session->isConnected());
	}

	public function testBatchesStillHaveAPacketLimit() : void{
		$batch = "";
		for($i = 0; $i < 400; ++$i){
			$packet = self::chunkRadius($i);
			$batch .= VarInt::packUnsignedInt(strlen($packet)) . $packet;
		}
		$this->expectException(PacketHandlingException::class);
		$this->session(static function() : void{})->handleEncoded($batch);
	}

	public function testQueuedBatchesWaitForPendingCompressionInOrder() : void{
		/** @var \ArrayObject<int, string> $sent */
		$sent = new \ArrayObject();
		$session = $this->session(static function(NetworkSession $session, string $batch) use ($sent) : void{ $sent[] = $batch; });
		/** @var Deferred<string> $first */
		$first = new Deferred();
		$session->queueCompressed($first->promise);
		$session->queueCompressed("second");
		self::assertCount(0, $sent);

		$first->resolve("first");
		self::assertSame(["first", "second"], $sent->getArrayCopy());
	}

	public function testRejectedBatchDisconnectsWithoutSkippingAhead() : void{
		$sent = [];
		$session = $this->session(static function(NetworkSession $session, string $batch) use (&$sent) : void{ $sent[] = $batch; });
		/** @var Deferred<string> $first */
		$first = new Deferred();
		$session->queueCompressed($first->promise);
		$session->queueCompressed("second");

		$first->reject(new \RuntimeException("compression failed"));
		self::assertFalse($session->isConnected());
		self::assertNotContains("second", $sent);
	}

	public function testDisconnectCancelsReceiptsAndDropsLateBatches() : void{
		$sent = [];
		$session = $this->session(static function(NetworkSession $session, string $batch) use (&$sent) : void{ $sent[] = $batch; });
		/** @var Deferred<string> $pending */
		$pending = new Deferred();
		$session->queueCompressed($pending->promise);
		$receipt = $session->sendDataPacketWithReceipt(SetTimePacket::create(1), true);
		self::assertTrue($receipt->isPending());

		$session->disconnect("test");
		self::assertInstanceOf(CancelledException::class, $receipt->reason());
		self::assertInstanceOf(CancelledException::class, $session->sendDataPacketWithReceipt(SetTimePacket::create(2))->reason());

		$pending->resolve("late");
		self::assertSame([], $sent);
	}

	public function testFailedFlushCannotQueueMoreBatchesAfterDisconnect() : void{
		$sent = [];
		$session = $this->session(static function(NetworkSession $session, string $batch) use (&$sent) : void{
			$sent[] = $batch;
			$session->onClientDisconnect("send failed");
		});
		$receipt = $session->sendDataPacketWithReceipt(SetTimePacket::create(1));
		$session->queueCompressed("later");
		self::assertInstanceOf(CancelledException::class, $receipt->reason());
		self::assertCount(1, $sent);
		/** @var Deferred<string> $pending */
		$pending = new Deferred();
		$session->queueCompressed($pending->promise);
		self::assertFalse($session->hasPendingPacketBatches());
	}

	public function testReceiptsWaitForTheTransportAndResolveCumulatively() : void{
		$receiptIds = [];
		$session = $this->session(static function(NetworkSession $session, string $batch, ?int $receiptId) use (&$receiptIds) : void{
			$receiptIds[] = $receiptId;
		});
		$first = $session->sendDataPacketWithReceipt(SetTimePacket::create(1), true);
		$session->sendDataPacket(SetTimePacket::create(2), true);
		$second = $session->sendDataPacketWithReceipt(SetTimePacket::create(3), true);
		$third = $session->sendDataPacketWithReceipt(SetTimePacket::create(4), true);
		self::assertSame([0, null, 1, 2], $receiptIds);
		self::assertTrue($first->isPending());

		$session->handleAckReceiptsUpTo(1);
		self::assertTrue($first->isFulfilled());
		self::assertTrue($second->isFulfilled());
		self::assertTrue($third->isPending());

		$session->handleAckReceiptsUpTo(2);
		self::assertTrue($third->isFulfilled());
	}

	public function testSyncAvailableCommandsSendsTheCurrentMapForThisPlayer() : void{
		DefaultPermissions::registerCorePermissions();
		if(PermissionManager::getInstance()->getPermission("test.root") === null){
			PermissionManager::getInstance()->addPermission(new Permission("test.root"));
		}
		$server = self::createStub(Server::class);
		$map = new SimpleCommandMap();
		$server->method("getCommandMap")->willReturn($map);
		$command = new class("eco") extends Command{
			protected function run(CommandSender $sender, CommandArgs $args) : void{}
		};
		$command->setPermission("test.root");
		$command->syntax("balance");
		$map->register("test", $command);

		$session = $this->session(static function() : void{});
		$this->set($session, "server", $server);
		try{
			$session->syncAvailableCommands();
			self::fail("syncing without a player should fail");
		}catch(\LogicException){
			$this->addToAssertionCount(1);
		}

		$player = TestCommandSender::closedPlayer(self::createStub(Player::class));
		$player->method("getLanguage")->willReturn(TestCommandSender::language());
		$player->method("hasPermission")->willReturnCallback(fn(Permission|string $name) : bool => $name === "test.root");
		$this->set($session, "player", $player);
		$session->syncAvailableCommands();

		/** @phpstan-var list<string> $buffer */
		$buffer = new \ReflectionProperty(NetworkSession::class, "sendBuffer")->getValue($session);
		$packet = new AvailableCommandsPacket();
		$packet->decode(new ByteBufferReader($buffer[0]));
		self::assertSame(["eco"], array_map(fn(CommandRawData $data) => $data->getName(), $packet->commandData));
		self::assertSame(["balance"], $packet->enumValues);
	}

	public function testNegativeWindowTypesEncode() : void{
		$batch = NetworkSession::encodeBatch([
			EncodedPacket::encode(ContainerOpenPacket::entityInv(1, WindowTypes::INVENTORY, 1)),
			EncodedPacket::encode(ContainerClosePacket::create(ContainerIds::NONE, WindowTypes::NONE, true)),
		]);
		self::assertStringContainsString("\x01\xff", $batch);
		self::assertStringContainsString("\xff\xf7", $batch);
	}
}
