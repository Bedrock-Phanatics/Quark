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

namespace quark\network\mcpe\cache;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use quark\block\VanillaBlocks;
use quark\entity\Entity;
use quark\network\mcpe\compression\NativeCompressor;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\NativeBatchPacketSender;
use quark\network\mcpe\NetworkSession;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\network\mcpe\serializer\ChunkSerializerTest;
use quark\player\Player;
use quark\pulse\internal\PulseZones;
use quark\Server;
use quark\world\Dimension;
use quark\world\DimensionRegistry;
use quark\world\format\Chunk;
use quark\world\World;
use quark\world\WorldPulse;
use Vow\CancelledException;
use Vow\Deferred;
use Vow\Promise;
use function chr;
use function ord;
use function substr;

final class ChunkCacheTest extends TestCase{
	private const X = 3;
	private const Z = -7;

	private Chunk $chunk;
	private bool $loaded = true;
	private bool $asyncCompression = false;
	/** @var list<?bool> */
	private array $syncModes = [];
	/** @var list<Deferred<string>> */
	private array $compressing = [];
	/** @phpstan-var (\Closure() : void)|null */
	private ?\Closure $unloadWorld = null;
	private ChunkCache $cache;
	private World $world;
	private NativeCompressor $compressor;
	/** @var (\Closure(): void)|null */
	private ?\Closure $onPrepare = null;

	protected function setUp() : void{
		$this->chunk = new Chunk([], false);
		$this->chunk->setBlockStateId(0, 0, 0, VanillaBlocks::STONE()->getStateId());

		$server = $this->createMock(Server::class);
		$server->method("prepareBatch")->willReturnCallback(function(string $buffer, mixed $compressor, ?bool $sync = null) : Promise|string{
			$this->syncModes[] = $sync;
			$this->onPrepare?->__invoke();
			if($this->asyncCompression && $sync !== true){
				/** @var Deferred<string> $deferred */
				$deferred = new Deferred();
				$this->compressing[] = $deferred;
				return $deferred->promise;
			}
			return chr(CompressionAlgorithm::NONE->value) . $buffer;
		});
		$world = $this->createMock(World::class);
		$world->method("getFolderName")->willReturn("chunk-cache-test");
		$world->method("getDimension")->willReturn(DimensionRegistry::getInstance()->getDefault());
		$world->method("getServer")->willReturn($server);
		$world->method("getChunk")->willReturnCallback(fn() => $this->loaded ? $this->chunk : null);
		$world->method("addOnUnloadCallback")->willReturnCallback(function(\Closure $callback) : void{
			$this->unloadWorld = $callback;
		});
		$world->pulse = new WorldPulse($world);
		$this->world = $world;
		$this->compressor = new NativeCompressor(CompressionAlgorithm::ZLIB);
		$this->cache = ChunkCache::getInstance($world, $this->compressor);
	}

	protected function tearDown() : void{
		if($this->unloadWorld !== null){
			($this->unloadWorld)();
		}
	}

	/**
	 * @return int[] network IDs in the palette of subchunk 0
	 */
	private static function palette(string $batch) : array{
		self::assertSame(CompressionAlgorithm::NONE->value, ord($batch[0]));
		$reader = new ByteBufferReader(substr($batch, 1));
		$packet = $reader->readByteArray(VarInt::readUnsignedInt($reader));
		self::assertSame(0, $reader->getUnreadLength(), "one packet per batch");

		$decoded = EncodedPacket::fromBytes($packet)->getPacket();
		self::assertInstanceOf(LevelChunkPacket::class, $decoded);
		self::assertSame([self::X, self::Z], [$decoded->getChunkPosition()->getX(), $decoded->getChunkPosition()->getZ()]);
		self::assertSame(5, $decoded->getSubChunkCount());
		$payload = $decoded->getExtraPayload();
		[$subChunks] = ChunkSerializerTest::decode($payload, 5, 24);
		return $subChunks[4][0][1];
	}

	private static function networkId(int $stateId) : int{
		return TypeConverter::getInstance()->getBlockTranslator()->internalIdToNetworkId($stateId);
	}

	private function setBlock(int $stateId) : void{
		$this->chunk->setBlockStateId(0, 0, 0, $stateId);
		$this->cache->onBlockChanged(self::X << Chunk::COORD_BIT_SIZE, 0, self::Z << Chunk::COORD_BIT_SIZE);
	}

	public function testNativeBatchIsReadyImmediatelyAndShared() : void{
		$batch = $this->cache->request(self::X, self::Z);
		self::assertIsString($batch);
		self::assertContains(self::networkId(VanillaBlocks::STONE()->getStateId()), self::palette($batch));
		self::assertSame($batch, $this->cache->request(self::X, self::Z));
		self::assertCount(1, $this->syncModes);
		self::assertSame(0.5, $this->cache->getHitPercentage());
	}

	public function testBlockChangeInvalidatesBatch() : void{
		$this->cache->request(self::X, self::Z);
		$this->setBlock(VanillaBlocks::DIAMOND()->getStateId());

		$batch = $this->cache->request(self::X, self::Z);
		self::assertIsString($batch);
		self::assertContains(self::networkId(VanillaBlocks::DIAMOND()->getStateId()), self::palette($batch));
	}

	public function testChangesDuringCompressionAreNotSentStale() : void{
		$this->asyncCompression = true;
		$promise = $this->cache->request(self::X, self::Z);
		self::assertInstanceOf(Promise::class, $promise);
		self::assertSame($promise, $this->cache->request(self::X, self::Z), "concurrent requests share one batch");

		$received = [];
		$promise->observe(function(string $batch) use (&$received) : void{
			$received[] = $batch;
		});
		for($i = 0; $i < 100; ++$i){
			$this->setBlock(VanillaBlocks::DIAMOND()->getStateId());
		}
		self::assertCount(1, $this->compressing, "changes don't start more work while compression is running");

		$this->compressing[0]->resolve(chr(CompressionAlgorithm::ZLIB->value) . "stale");
		self::assertSame([null, true], $this->syncModes);
		self::assertCount(1, $received);
		self::assertContains(self::networkId(VanillaBlocks::DIAMOND()->getStateId()), self::palette($received[0]));
		self::assertSame($received[0], $this->cache->request(self::X, self::Z));
	}

	public function testUntouchedAsyncBatchIsCached() : void{
		$this->asyncCompression = true;
		$promise = $this->cache->request(self::X, self::Z);
		self::assertInstanceOf(Promise::class, $promise);
		$this->compressing[0]->resolve("compressed");
		self::assertSame("compressed", $promise->value());
		self::assertSame("compressed", $this->cache->request(self::X, self::Z));
		self::assertSame([null], $this->syncModes);
	}

	public function testCompressionFailureRejectsWaitersAndAllowsRetry() : void{
		$this->asyncCompression = true;
		$promise = $this->cache->request(self::X, self::Z);
		self::assertInstanceOf(Promise::class, $promise);
		$failure = new \RuntimeException("boom");
		$this->compressing[0]->reject($failure);
		self::assertSame($failure, $promise->reason());

		$retry = $this->cache->request(self::X, self::Z);
		self::assertNotSame($promise, $retry);
		self::assertCount(2, $this->compressing);
	}

	public function testUnloadCancelsPendingRequests() : void{
		$this->asyncCompression = true;
		$promise = $this->cache->request(self::X, self::Z);
		self::assertInstanceOf(Promise::class, $promise);
		$called = false;
		$promise->observe(function() use (&$called) : void{
			$called = true;
		});

		$this->cache->onChunkUnloaded(self::X, self::Z, $this->chunk);
		self::assertInstanceOf(CancelledException::class, $promise->reason());

		$this->asyncCompression = false;
		$fresh = $this->cache->request(self::X, self::Z);
		self::assertIsString($fresh);
		$this->compressing[0]->resolve("old");
		self::assertFalse($called);
		self::assertSame($fresh, $this->cache->request(self::X, self::Z), "an old batch can't replace a newer one");
	}

	public function testWorldUnloadCancelsPendingRequests() : void{
		$this->asyncCompression = true;
		$promise = $this->cache->request(self::X, self::Z);
		self::assertInstanceOf(Promise::class, $promise);
		self::assertNotNull($this->unloadWorld);
		($this->unloadWorld)();
		$this->unloadWorld = null;
		self::assertInstanceOf(CancelledException::class, $promise->reason());
		$this->compressing[0]->resolve("old");
		self::assertSame(0, $this->cache->calculateCacheSize());
	}

	public function testPruneKeepsPendingRequests() : void{
		$this->cache->request(self::X, self::Z);
		$this->asyncCompression = true;
		$pending = $this->cache->request(self::X + 1, self::Z);
		ChunkCache::pruneCaches();
		self::assertSame(0, $this->cache->calculateCacheSize());
		self::assertSame($pending, $this->cache->request(self::X + 1, self::Z));
		self::assertCount(2, $this->syncModes);
	}

	private function session(NativeBatchPacketSender $sender) : NetworkSession{
		PulseZones::init();
		$player = $this->createMock(Player::class);
		(new \ReflectionProperty(Entity::class, "closed"))->setValue($player, true);
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, $this->createMock(\Logger::class));
		$player->method("getWorld")->willReturn($this->world);

		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(NetworkSession::class, "player"))->setValue($session, $player);
		(new \ReflectionProperty(NetworkSession::class, "compressor"))->setValue($session, $this->compressor);
		(new \ReflectionProperty(NetworkSession::class, "sender"))->setValue($session, $sender);
		(new \ReflectionProperty(NetworkSession::class, "compressedQueue"))->setValue($session, new \SplQueue());
		return $session;
	}

	public function testCancelledSendDoesNotCompleteWhenTheSameChunkIsRequestedAgain() : void{
		$this->asyncCompression = true;
		$sender = $this->createMock(NativeBatchPacketSender::class);
		$sender->expects(self::once())->method("sendBatch")->with("chunk batch", 0);
		$session = $this->session($sender);
		$owner = new \stdClass();
		$ownerRef = \WeakReference::create($owner);
		$session->startUsingChunk(self::X, self::Z, static function() use ($owner) : void{ self::fail("Cancelled send still holds " . $owner::class); });
		unset($owner);
		$session->stopUsingChunk(self::X, self::Z);
		self::assertNull($ownerRef->get());
		$completed = false;
		$session->startUsingChunk(self::X, self::Z, static function() use (&$completed) : void{ $completed = true; });
		self::assertCount(1, $this->compressing);
		$this->compressing[0]->resolve("chunk batch");
		self::assertTrue($completed);
	}

	public function testReceiptCallbackCanCancelAReadyChunkBeforeEnqueue() : void{
		$sender = $this->createMock(NativeBatchPacketSender::class);
		$session = $this->session($sender);
		//a transport may answer the receipt while the batch is still being handed over
		$sender->expects(self::once())->method("sendBatch")->with(NetworkSession::encodeBatch(["earlier packet"]), 0, 0)
			->willReturnCallback(static fn(string $batch, int $offset, ?int $receiptId) => $session->handleAckReceiptsUpTo($receiptId ?? -1));
		$receipt = new Deferred();
		$receipt->promise->observe(static fn() => $session->stopUsingChunk(self::X, self::Z));
		(new \ReflectionProperty(NetworkSession::class, "sendBuffer"))->setValue($session, ["earlier packet"]);
		(new \ReflectionProperty(NetworkSession::class, "sendBufferAckPromises"))->setValue($session, [$receipt]);

		$session->startUsingChunk(self::X, self::Z, static function() : void{ self::fail("Cancelled chunk completed"); });
		self::assertTrue($receipt->promise->isFulfilled());
	}

	public function testUnloadDuringSynchronousPreparationCannotPublishAStaleBatch() : void{
		$this->onPrepare = function() : void{
			$this->onPrepare = null;
			$this->cache->onChunkUnloaded(self::X, self::Z, $this->chunk);
		};
		$result = $this->cache->request(self::X, self::Z);
		self::assertInstanceOf(Promise::class, $result);
		self::assertInstanceOf(CancelledException::class, $result->reason());
		self::assertIsString($this->cache->request(self::X, self::Z));
		self::assertCount(2, $this->syncModes);
	}

	public function testIdenticalCoordinatesInDifferentWorldsUseTheCorrectDimension() : void{
		$nether = DimensionRegistry::getInstance()->get(Dimension::NETHER) ?? self::fail();
		$world = $this->createMock(World::class);
		$world->method("getDimension")->willReturn($nether);
		$world->method("getChunk")->willReturn($this->chunk);
		$world->method("getServer")->willReturn($this->world->getServer());
		$world->pulse = new WorldPulse($world);
		$unload = null;
		$world->method("addOnUnloadCallback")->willReturnCallback(static function(\Closure $callback) use (&$unload) : void{
			$unload = $callback;
		});
		$cache = ChunkCache::getInstance($world, $this->compressor);
		try{
			self::assertNotSame($this->cache, $cache);
			$overworldBatch = $this->cache->request(self::X, self::Z);
			$netherBatch = $cache->request(self::X, self::Z);
			self::assertIsString($netherBatch);
			self::assertNotSame($overworldBatch, $netherBatch);
			$reader = new ByteBufferReader(substr($netherBatch, 1));
			$packet = EncodedPacket::fromBytes($reader->readByteArray(VarInt::readUnsignedInt($reader)))->getPacket();
			self::assertInstanceOf(LevelChunkPacket::class, $packet);
			self::assertSame($nether->networkId, $packet->getDimensionId());
		}finally{
			/** @var (\Closure(): void)|null $unload */
			$unload?->__invoke();
		}
	}

	public function testRequestingAnUnloadedChunkFails() : void{
		$this->loaded = false;
		$this->expectException(\InvalidArgumentException::class);
		$this->cache->request(self::X, self::Z);
	}
}
