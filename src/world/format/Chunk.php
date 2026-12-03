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

/**
 * Implementation of MCPE-style chunks with subchunks with XZY ordering.
 */
declare(strict_types=1);

namespace quark\world\format;

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\world\format\PalettedBlockArray;

use quark\block\Block;
use quark\block\tile\Tile;
use quark\data\bedrock\BiomeIds;
use function array_filter;
use function array_map;
use function array_values;

class Chunk{
	public const DIRTY_FLAG_BLOCKS = 1 << 0;
	public const DIRTY_FLAG_BIOMES = 1 << 3;
	/**
	 * Only passed to providers, chunks track their metadata in {@see \quark\world\metadata\WorldMetadata}. Not part of
	 * DIRTY_FLAGS_ALL, so code that rewrites a chunk's terrain doesn't delete its metadata.
	 */
	public const DIRTY_FLAG_METADATA = 1 << 4;
	/** Provider-only flag to write metadata without rewriting unchanged chunk records. */
	public const DIRTY_FLAG_METADATA_ONLY = 1 << 5;

	public const DIRTY_FLAGS_ALL = ~(self::DIRTY_FLAG_METADATA | self::DIRTY_FLAG_METADATA_ONLY);
	public const DIRTY_FLAGS_NONE = 0;

	public const MIN_SUBCHUNK_INDEX = -4;
	public const MAX_SUBCHUNK_INDEX = 19;
	public const MAX_SUBCHUNKS = self::MAX_SUBCHUNK_INDEX - self::MIN_SUBCHUNK_INDEX + 1;

	public const EDGE_LENGTH = SubChunk::EDGE_LENGTH;
	public const COORD_BIT_SIZE = SubChunk::COORD_BIT_SIZE;
	public const COORD_MASK = SubChunk::COORD_MASK;

	private int $terrainDirtyFlags = self::DIRTY_FLAGS_ALL;

	protected ?bool $lightPopulated = false;
	protected bool $terrainPopulated = false;

	/**
	 * Keyed by subchunk Y, so getSubChunks() can hand out the array as it is
	 * @var SubChunk[]
	 * @phpstan-var array<int, SubChunk>
	 */
	protected array $subChunks = [];

	/**
	 * @var Tile[]
	 * @phpstan-var array<int, Tile>
	 */
	protected array $tiles = [];

	/** @var list<CompoundTag> */
	private array $unloadedTileNBT = [];

	protected HeightArray $heightMap;

	/**
	 * @param SubChunk[] $subChunks
	 */
	public function __construct(array $subChunks, bool $terrainPopulated){
		for($y = self::MIN_SUBCHUNK_INDEX; $y <= self::MAX_SUBCHUNK_INDEX; ++$y){
			//TODO: we should probably require all subchunks to be provided here
			$this->subChunks[$y] = $subChunks[$y] ?? new SubChunk(Block::EMPTY_STATE_ID, null, null, new PalettedBlockArray(BiomeIds::OCEAN));
		}

		$val = (self::MAX_SUBCHUNK_INDEX + 1) * SubChunk::EDGE_LENGTH;
		$this->heightMap = HeightArray::fill($val); //TODO: what about lazily initializing this?

		$this->terrainPopulated = $terrainPopulated;
	}

	/**
	 * Returns the chunk height in count of subchunks.
	 */
	public function getHeight() : int{
		return self::MAX_SUBCHUNKS;
	}

	/**
	 * Returns the internal ID of the blockstate at the given coordinates.
	 *
	 * @param int $x 0-15
	 * @param int $y dependent on the height of the world
	 * @param int $z 0-15
	 *
	 * @return int the blockstate ID of the given block
	 */
	public function getBlockStateId(int $x, int $y, int $z) : int{
		return $this->getSubChunk($y >> SubChunk::COORD_BIT_SIZE)->getBlockStateId($x, $y & SubChunk::COORD_MASK, $z);
	}

	/**
	 * Sets the blockstate at the given coordinate by internal ID.
	 */
	public function setBlockStateId(int $x, int $y, int $z, int $block) : void{
		$this->getSubChunk($y >> SubChunk::COORD_BIT_SIZE)->setBlockStateId($x, $y & SubChunk::COORD_MASK, $z, $block);
		$this->terrainDirtyFlags |= self::DIRTY_FLAG_BLOCKS;
	}

	/**
	 * Returns the Y coordinate of the highest non-air block at the specified X/Z chunk block coordinates
	 *
	 * @param int $x 0-15
	 * @param int $z 0-15
	 *
	 * @return int|null the Y coordinate, or null if there are no blocks in the column
	 */
	public function getHighestBlockAt(int $x, int $z) : ?int{
		for($y = self::MAX_SUBCHUNK_INDEX; $y >= self::MIN_SUBCHUNK_INDEX; --$y){
			$height = $this->getSubChunk($y)->getHighestBlockAt($x, $z);
			if($height !== null){
				return $height | ($y << SubChunk::COORD_BIT_SIZE);
			}
		}

		return null;
	}

	/**
	 * Returns the heightmap value at the specified X/Z chunk block coordinates
	 *
	 * @param int $x 0-15
	 * @param int $z 0-15
	 */
	public function getHeightMap(int $x, int $z) : int{
		return $this->heightMap->get($x, $z);
	}

	/**
	 * Returns the heightmap value at the specified X/Z chunk block coordinates
	 *
	 * @param int $x 0-15
	 * @param int $z 0-15
	 */
	public function setHeightMap(int $x, int $z, int $value) : void{
		$this->heightMap->set($x, $z, $value);
	}

	/**
	 * Returns the biome ID at the specified X/Z chunk block coordinates
	 *
	 * @param int $x 0-15
	 * @param int $y dependent on the height of the world
	 * @param int $z 0-15
	 *
	 * @see BiomeIds
	 */
	public function getBiomeId(int $x, int $y, int $z) : int{
		return $this->getSubChunk($y >> SubChunk::COORD_BIT_SIZE)->getBiomeArray()->get($x, $y, $z);
	}

	/**
	 * Sets the biome ID at the specified X/Z chunk block coordinates
	 *
	 * @param int $x       0-15
	 * @param int $y       dependent on the height of the world
	 * @param int $z       0-15
	 * @param int $biomeId A valid biome ID
	 *
	 * @see BiomeIds
	 */
	public function setBiomeId(int $x, int $y, int $z, int $biomeId) : void{
		$this->getSubChunk($y >> SubChunk::COORD_BIT_SIZE)->getBiomeArray()->set($x, $y, $z, $biomeId);
		$this->terrainDirtyFlags |= self::DIRTY_FLAG_BIOMES;
	}

	public function isLightPopulated() : ?bool{
		return $this->lightPopulated;
	}

	public function setLightPopulated(?bool $value = true) : void{
		$this->lightPopulated = $value;
	}

	public function isPopulated() : bool{
		return $this->terrainPopulated;
	}

	public function setPopulated(bool $value = true) : void{
		$this->terrainPopulated = $value;
		$this->terrainDirtyFlags |= self::DIRTY_FLAG_BLOCKS;
	}

	public function addTile(Tile $tile) : void{
		if($tile->isClosed()){
			throw new \InvalidArgumentException("Attempted to add a garbage closed Tile to a chunk");
		}

		$pos = $tile->getPosition();
		if(isset($this->tiles[$index = Chunk::blockHash($pos->x, $pos->y, $pos->z)]) && $this->tiles[$index] !== $tile){
			throw new \InvalidArgumentException("Another tile is already at this location");
		}
		$this->tiles[$index] = $tile;
	}

	public function removeTile(Tile $tile) : void{
		$pos = $tile->getPosition();
		unset($this->tiles[Chunk::blockHash($pos->x, $pos->y, $pos->z)]);
	}

	/**
	 * @return Tile[]
	 * @phpstan-return array<int, Tile>
	 */
	public function getTiles() : array{
		return $this->tiles;
	}

	/** @internal */
	public function retainUnloadedTileNBT(CompoundTag $nbt) : void{ $this->unloadedTileNBT[] = $nbt; }

	/**
	 * @internal
	 * @return list<CompoundTag>
	 */
	public function getUnloadedTileNBT() : array{ return $this->unloadedTileNBT; }

	/** @internal */
	public function retainUnloadedTilesFrom(self $previous, int $chunkX, int $chunkZ) : void{
		$tiles = $this->unloadedTileNBT === [] ? $previous->unloadedTileNBT : $this->unloadedTileNBT;
		$this->unloadedTileNBT = [];
		foreach($tiles as $tag){
			$x = $tag->getTag(Tile::TAG_X);
			$y = $tag->getTag(Tile::TAG_Y);
			$z = $tag->getTag(Tile::TAG_Z);
			if($x instanceof IntTag && $y instanceof IntTag && $z instanceof IntTag &&
				($x->getValue() >> self::COORD_BIT_SIZE) === $chunkX &&
				($z->getValue() >> self::COORD_BIT_SIZE) === $chunkZ &&
				($y->getValue() >> self::COORD_BIT_SIZE) >= self::MIN_SUBCHUNK_INDEX &&
				($y->getValue() >> self::COORD_BIT_SIZE) <= self::MAX_SUBCHUNK_INDEX
			){
				$localX = $x->getValue() & self::COORD_MASK;
				$localZ = $z->getValue() & self::COORD_MASK;
				$oldId = $previous->getBlockStateId($localX, $y->getValue(), $localZ);
				$newId = $this->getBlockStateId($localX, $y->getValue(), $localZ);
				if(($oldId >> Block::INTERNAL_STATE_DATA_BITS) !== ($newId >> Block::INTERNAL_STATE_DATA_BITS)){
					continue;
				}
			}
			$this->unloadedTileNBT[] = $tag;
		}
	}

	/** @internal */
	public function discardUnloadedTileNBTAt(int $x, int $y, int $z) : void{
		if($this->unloadedTileNBT === []){
			return;
		}
		$this->unloadedTileNBT = array_values(array_filter($this->unloadedTileNBT, static function(CompoundTag $tag) use ($x, $y, $z) : bool{
			$xx = $tag->getTag(Tile::TAG_X);
			$yy = $tag->getTag(Tile::TAG_Y);
			$zz = $tag->getTag(Tile::TAG_Z);
			return !($xx instanceof IntTag && $xx->getValue() === $x &&
				$yy instanceof IntTag && $yy->getValue() === $y &&
				$zz instanceof IntTag && $zz->getValue() === $z);
		}));
	}

	/**
	 * Returns the tile at the specified chunk block coordinates, or null if no tile exists.
	 *
	 * @param int $x 0-15
	 * @param int $y dependent on the height of the world
	 * @param int $z 0-15
	 */
	public function getTile(int $x, int $y, int $z) : ?Tile{
		return $this->tiles[Chunk::blockHash($x, $y, $z)] ?? null;
	}

	/**
	 * Called when the chunk is unloaded, closing entities and tiles.
	 */
	public function onUnload() : void{
		foreach($this->getTiles() as $tile){
			$tile->close();
		}
	}

	/**
	 * @return int[]
	 * @phpstan-return non-empty-list<int>
	 */
	public function getHeightMapArray() : array{
		return $this->heightMap->getValues();
	}

	/**
	 * @param int[] $values
	 * @phpstan-param non-empty-list<int> $values
	 */
	public function setHeightMapArray(array $values) : void{
		$this->heightMap = new HeightArray($values);
	}

	public function isTerrainDirty() : bool{
		return $this->terrainDirtyFlags !== self::DIRTY_FLAGS_NONE;
	}

	public function getTerrainDirtyFlag(int $flag) : bool{
		return ($this->terrainDirtyFlags & $flag) !== 0;
	}

	public function getTerrainDirtyFlags() : int{
		return $this->terrainDirtyFlags;
	}

	public function setTerrainDirtyFlag(int $flag, bool $value) : void{
		if($value){
			$this->terrainDirtyFlags |= $flag;
		}else{
			$this->terrainDirtyFlags &= ~$flag;
		}
	}

	public function setTerrainDirty() : void{
		$this->terrainDirtyFlags = self::DIRTY_FLAGS_ALL;
	}

	public function clearTerrainDirtyFlags() : void{
		$this->terrainDirtyFlags = self::DIRTY_FLAGS_NONE;
	}

	public function getSubChunk(int $y) : SubChunk{
		if($y < self::MIN_SUBCHUNK_INDEX || $y > self::MAX_SUBCHUNK_INDEX){
			throw new \InvalidArgumentException("Invalid subchunk Y coordinate $y");
		}
		return $this->subChunks[$y];
	}

	/**
	 * Sets a subchunk in the chunk index
	 */
	public function setSubChunk(int $y, ?SubChunk $subChunk) : void{
		if($y < self::MIN_SUBCHUNK_INDEX || $y > self::MAX_SUBCHUNK_INDEX){
			throw new \InvalidArgumentException("Invalid subchunk Y coordinate $y");
		}

		$this->subChunks[$y] = $subChunk ?? new SubChunk(Block::EMPTY_STATE_ID, null, null, new PalettedBlockArray(BiomeIds::OCEAN));
		$this->terrainDirtyFlags |= self::DIRTY_FLAG_BLOCKS;
	}

	/**
	 * @return SubChunk[]
	 * @phpstan-return array<int, SubChunk>
	 */
	public function getSubChunks() : array{
		return $this->subChunks;
	}

	/**
	 * Disposes of empty subchunks and frees data where possible
	 */
	public function collectGarbage() : void{
		foreach($this->subChunks as $y => $subChunk){
			$subChunk->collectGarbage();
		}
	}

	public function __clone(){
		//we don't bother cloning entities or tiles since it's impractical to do so (too many dependencies)
		$this->subChunks = array_map(fn(SubChunk $subChunk) : SubChunk => clone $subChunk, $this->subChunks);
		$this->heightMap = clone $this->heightMap;
	}

	/** @internal */
	public function cloneTerrain() : self{
		$copy = clone $this;
		$copy->tiles = [];
		return $copy;
	}

	/**
	 * Hashes the given chunk block coordinates into a single integer.
	 *
	 * @param int $x 0-15
	 * @param int $y dependent on the height of the world
	 * @param int $z 0-15
	 */
	public static function blockHash(int $x, int $y, int $z) : int{
		return ($y << (2 * SubChunk::COORD_BIT_SIZE)) |
			(($z & SubChunk::COORD_MASK) << SubChunk::COORD_BIT_SIZE) |
			($x & SubChunk::COORD_MASK);
	}
}
