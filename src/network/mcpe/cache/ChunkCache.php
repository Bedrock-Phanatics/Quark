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

use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\types\ChunkPosition;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use quark\network\mcpe\compression\Compressor;
use quark\network\mcpe\compression\NativeCompressor;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\NetworkSession;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\network\mcpe\serializer\ChunkSerializer;
use quark\utils\AssumptionFailedError;
use quark\world\ChunkListener;
use quark\world\ChunkListenerNoOpTrait;
use quark\world\format\Chunk;
use quark\world\World;
use Vow\CancelledException;
use Vow\Deferred;
use Vow\Promise;
use function array_keys;
use function is_string;
use function spl_object_id;
use function strlen;

/**
 * This class is used by the current MCPE protocol system to store cached chunk packets for fast resending.
 */
class ChunkCache implements ChunkListener{
	/** @var self[][] */
	private static array $instances = [];

	/**
	 * Fetches the ChunkCache instance for the given world. This lazily creates cache systems as needed.
	 */
	public static function getInstance(World $world, Compressor $compressor) : self{
		$worldId = spl_object_id($world);
		$compressorId = spl_object_id($compressor);
		if(!isset(self::$instances[$worldId])){
			self::$instances[$worldId] = [];
			$world->addOnUnloadCallback(static function() use ($worldId) : void{
				$caches = self::$instances[$worldId];
				unset(self::$instances[$worldId]);
				foreach($caches as $cache){
					foreach(array_keys($cache->caches) as $chunkHash){
						try{
							$cache->drop($chunkHash);
						}catch(\Throwable $error){
							\GlobalLogger::get()->logException($error);
						}
					}
				}
				\GlobalLogger::get()->debug("Destroyed chunk packet caches for world#$worldId");
			});
		}
		if(!isset(self::$instances[$worldId][$compressorId])){
			\GlobalLogger::get()->debug("Created new chunk packet cache (world#$worldId, compressor#$compressorId)");
			self::$instances[$worldId][$compressorId] = new self($world, $compressor, $world->getDimension()->networkId);
		}
		return self::$instances[$worldId][$compressorId];
	}

	public static function pruneCaches() : void{
		foreach(self::$instances as $compressorMap){
			foreach($compressorMap as $chunkCache){
				foreach($chunkCache->caches as $chunkHash => $cache){
					if(is_string($cache)){
						//pending batches have requesters waiting on them
						unset($chunkCache->caches[$chunkHash]);
					}
				}
			}
		}
	}

	/** @phpstan-var array<int, Deferred<string>|string> */
	private array $caches = [];
	/**
	 * Chunks changed while their batch was still being compressed
	 * @var true[]
	 * @phpstan-var array<int, true>
	 */
	private array $stale = [];

	private int $hits = 0;
	private int $misses = 0;

	/** @internal */
	public function hasReadyBatch(int $chunkHash) : bool{
		return is_string($this->caches[$chunkHash] ?? null);
	}

	/**
	 * @phpstan-param DimensionIds::* $dimensionId
	 */
	private function __construct(
		private World $world,
		private Compressor $compressor,
		private int $dimensionId = DimensionIds::OVERWORLD
	){}

	/**
	 * Encoding here costs the main thread less than snapshotting the chunk for a worker, and the batch can't go stale
	 * because later changes are broadcast after it.
	 */
	/** @phpstan-return Promise<string>|string */
	private function prepare(int $chunkX, int $chunkZ, ?bool $sync) : Promise|string{
		$chunk = $this->world->getChunk($chunkX, $chunkZ) ?? throw new \InvalidArgumentException("Cannot request an unloaded chunk");

		$syncChunkSendPrepareScope = $this->world->pulse->syncChunkSendPrepare->start();
		try{
			$subChunkCount = ChunkSerializer::getSubChunkCount($chunk, $this->dimensionId);
			$framed = $this->compressor instanceof NativeCompressor && $this->compressor->getNetworkType() === CompressionAlgorithm::NONE;
			$batch = NetworkSession::encodeRawBatch([EncodedPacket::encode(LevelChunkPacket::create(
				new ChunkPosition($chunkX, $chunkZ),
				$this->dimensionId,
				$subChunkCount,
				null,
				false,
				[],
				ChunkSerializer::serializeFullChunk($chunk, $this->dimensionId, TypeConverter::getInstance()->getBlockTranslator(), null, $subChunkCount),
				false
			))], $framed);
		}finally{
			$this->world->pulse->syncChunkSendPrepare->stop($syncChunkSendPrepareScope);
		}
		return $framed ? $batch : $this->world->getServer()->prepareBatch($batch, $this->compressor, $sync);
	}

	/**
	 * Requests preparation of the chunk at the given coordinates.
	 *
	 * Concurrent requests share one pending batch, which is cancelled if the chunk unloads first.
	 *
	 * @return Promise|string Compressed chunk packet, or a promise for one to be resolved asynchronously.
	 * @phpstan-return Promise<string>|string
	 */
	public function request(int $chunkX, int $chunkZ) : Promise|string{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->caches[$chunkHash])){
			++$this->hits;
			$cache = $this->caches[$chunkHash];
			return is_string($cache) ? $cache : $cache->promise;
		}
		++$this->misses;

		if($this->world->getChunk($chunkX, $chunkZ) === null){
			throw new \InvalidArgumentException("Cannot request an unloaded chunk");
		}
		/** @phpstan-var Deferred<string> $deferred */
		$deferred = new Deferred();
		$this->caches[$chunkHash] = $deferred;
		$this->world->registerChunkListener($this, $chunkX, $chunkZ);
		$settle = function(string|\Throwable $result) use ($chunkX, $chunkZ, $chunkHash, $deferred) : void{
			if(!$deferred->promise->isPending()){
				return;
			}
			try{
				if($result instanceof \Throwable){
					throw $result;
				}
				if(isset($this->stale[$chunkHash])){
					unset($this->stale[$chunkHash]);
					$result = $this->prepare($chunkX, $chunkZ, true);
					if(!is_string($result)){
						throw new AssumptionFailedError("Synchronous batch preparation should never return a promise");
					}
					if(!$deferred->promise->isPending()){
						return;
					}
					if(isset($this->stale[$chunkHash])){
						$this->drop($chunkHash);
						return;
					}
				}
			}catch(\Throwable $error){
				if($deferred->promise->isPending()){
					unset($this->caches[$chunkHash], $this->stale[$chunkHash]);
					$deferred->reject($error);
				}
				return;
			}
			$this->caches[$chunkHash] = $result;
			$deferred->resolve($result);
		};
		try{
			$batch = $this->prepare($chunkX, $chunkZ, null);
		}catch(\Throwable $error){
			$settle($error);
			return $deferred->promise;
		}
		if(is_string($batch)){
			$settle($batch);
			return $deferred->promise->isFulfilled() ? $deferred->promise->value() : $deferred->promise;
		}
		$batch->observe($settle, $settle);
		return $deferred->promise;
	}

	private function invalidate(int $chunkX, int $chunkZ) : void{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		$cache = $this->caches[$chunkHash] ?? null;
		if(is_string($cache)){
			unset($this->caches[$chunkHash]);
		}elseif($cache !== null){
			$this->stale[$chunkHash] = true;
		}
	}

	private function drop(int $chunkHash) : void{
		$cache = $this->caches[$chunkHash] ?? null;
		unset($this->caches[$chunkHash], $this->stale[$chunkHash]);
		if($cache instanceof Deferred){
			//nobody can use the old chunk anymore, and a reloaded one gets a new request
			$cache->cancel(new CancelledException("Chunk was unloaded"));
		}
	}

	use ChunkListenerNoOpTrait {
		//force overriding of these
		onChunkChanged as private;
		onBlockChanged as private;
		onChunkUnloaded as private;
	}

	/**
	 * @see ChunkListener::onChunkChanged()
	 */
	public function onChunkChanged(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$this->invalidate($chunkX, $chunkZ);
	}

	/**
	 * @see ChunkListener::onBlockChanged()
	 */
	public function onBlockChanged(int $x, int $y, int $z) : void{
		$this->invalidate($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
	}

	/**
	 * @see ChunkListener::onChunkUnloaded()
	 */
	public function onChunkUnloaded(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$this->drop(World::chunkHash($chunkX, $chunkZ));
		$this->world->unregisterChunkListener($this, $chunkX, $chunkZ);
	}

	/**
	 * Returns the number of bytes occupied by the cache data in this cache. This does not include the size of any
	 * promises referenced by the cache.
	 */
	public function calculateCacheSize() : int{
		$result = 0;
		foreach($this->caches as $cache){
			if(is_string($cache)){
				$result += strlen($cache);
			}
		}
		return $result;
	}

	/**
	 * Returns the percentage of requests to the cache which resulted in a cache hit.
	 */
	public function getHitPercentage() : float{
		$total = $this->hits + $this->misses;
		return $total > 0 ? $this->hits / $total : 0.0;
	}
}
