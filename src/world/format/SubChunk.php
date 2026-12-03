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

namespace quark\world\format;

use pocketmine\world\format\LightArray;
use pocketmine\world\format\PalettedBlockArray;

class SubChunk{
	public const COORD_BIT_SIZE = 4;
	public const COORD_MASK = ~(~0 << self::COORD_BIT_SIZE);
	public const EDGE_LENGTH = 1 << self::COORD_BIT_SIZE;

	private ?PalettedBlockArray $blockLayer0;
	private ?PalettedBlockArray $blockLayer1;
	/** @var array<int, PersistentBlockPalette> */
	private array $persistentBlockPalettes = [];
	/** @var array{int, string}|null */
	private ?array $extraBlockLayers = null;

	/**
	 * Bedrock only ever uses two block layers, the second one holding waterlogged liquids.
	 * Layer 1 only exists when layer 0 does, so a lone layer 1 is stored as layer 0.
	 */
	public function __construct(
		private int $emptyBlockId,
		?PalettedBlockArray $blockLayer0,
		?PalettedBlockArray $blockLayer1,
		private PalettedBlockArray $biomes,
		private ?LightArray $skyLight = null,
		private ?LightArray $blockLight = null
	){
		$this->blockLayer0 = $blockLayer0 ?? $blockLayer1;
		$this->blockLayer1 = $blockLayer0 === null ? null : $blockLayer1;
	}

	/**
	 * Returns whether this subchunk contains any non-air blocks.
	 * This function will do a slow check, usually by garbage collecting first.
	 * This is typically useful for disk saving.
	 */
	public function isEmptyAuthoritative() : bool{
		$this->collectGarbage();
		return $this->isEmptyFast();
	}

	/**
	 * Returns a non-authoritative bool to indicate whether the chunk contains any blocks.
	 * This may report non-empty erroneously if the chunk has been modified and not garbage-collected.
	 */
	public function isEmptyFast() : bool{
		return $this->blockLayer0 === null;
	}

	/**
	 * Returns the block used as the default. This is assumed to refer to air.
	 * If all the blocks in a subchunk layer are equal to this block, the layer is assumed to be empty.
	 */
	public function getEmptyBlockId() : int{ return $this->emptyBlockId; }

	public function getBlockStateId(int $x, int $y, int $z) : int{
		return $this->blockLayer0?->get($x, $y, $z) ?? $this->emptyBlockId;
	}

	public function setBlockStateId(int $x, int $y, int $z, int $block) : void{
		$layer = $this->blockLayer0 ??= new PalettedBlockArray($this->emptyBlockId);
		if(isset($this->persistentBlockPalettes[0]) && $layer->get($x, $y, $z) !== $block){
			$this->persistentBlockPalettes[0]->clear($x, $y, $z);
		}
		$layer->set($x, $y, $z, $block);
	}

	public function getBlockLayer0() : ?PalettedBlockArray{ return $this->blockLayer0; }

	public function getBlockLayer1() : ?PalettedBlockArray{ return $this->blockLayer1; }

	/** @internal */
	public function clearSecondaryBlock(int $x, int $y, int $z) : void{
		$this->blockLayer1?->set($x, $y, $z, $this->emptyBlockId);
		($this->persistentBlockPalettes[1] ?? null)?->clear($x, $y, $z);
	}

	/** @internal */
	public function getPersistentBlockPalette(int $layer) : ?PersistentBlockPalette{
		return $this->persistentBlockPalettes[$layer] ?? null;
	}

	/** @internal */
	public function setPersistentBlockPalette(int $layer, PersistentBlockPalette $palette) : void{
		$this->persistentBlockPalettes[$layer] = $palette;
	}

	/**
	 * @internal
	 * @return array{int, string}|null
	 */
	public function getExtraBlockLayers() : ?array{ return $this->extraBlockLayers; }

	/** @internal */
	public function setExtraBlockLayers(int $count, string $data) : void{ $this->extraBlockLayers = [$count, $data]; }

	/**
	 * Returns the layers that exist, in order.
	 *
	 * @return PalettedBlockArray[]
	 * @phpstan-return array{}|array{PalettedBlockArray}|array{PalettedBlockArray, PalettedBlockArray}
	 */
	public function getBlockLayers() : array{
		if($this->blockLayer0 === null){
			return [];
		}
		return $this->blockLayer1 === null ? [$this->blockLayer0] : [$this->blockLayer0, $this->blockLayer1];
	}

	public function getHighestBlockAt(int $x, int $z) : ?int{
		if($this->blockLayer0 === null){
			return null;
		}
		for($y = self::EDGE_LENGTH - 1; $y >= 0; --$y){
			if($this->blockLayer0->get($x, $y, $z) !== $this->emptyBlockId){
				return $y;
			}
		}

		return null; //highest block not in this subchunk
	}

	public function getBiomeArray() : PalettedBlockArray{ return $this->biomes; }

	public function getBlockSkyLightArray() : LightArray{
		return $this->skyLight ??= LightArray::fill(0);
	}

	public function setBlockSkyLightArray(LightArray $data) : void{
		$this->skyLight = $data;
	}

	public function getBlockLightArray() : LightArray{
		return $this->blockLight ??= LightArray::fill(0);
	}

	public function setBlockLightArray(LightArray $data) : void{
		$this->blockLight = $data;
	}

	/**
	 * @return mixed[]
	 */
	public function __debugInfo() : array{
		return [];
	}

	private function collectLayerGarbage(?PalettedBlockArray $layer) : ?PalettedBlockArray{
		if($layer === null){
			return null;
		}
		$layer->collectGarbage();
		return $layer->getBitsPerBlock() === 0 && $layer->get(0, 0, 0) === $this->emptyBlockId ? null : $layer;
	}

	public function collectGarbage() : void{
		foreach($this->persistentBlockPalettes as $layer => $palette){
			$indices = $palette->getIndices();
			$indices->collectGarbage();
			if($indices->getBitsPerBlock() === 0 && $indices->get(0, 0, 0) === 0){
				unset($this->persistentBlockPalettes[$layer]);
			}
		}
		$layer0 = isset($this->persistentBlockPalettes[0]) ? $this->blockLayer0 : $this->collectLayerGarbage($this->blockLayer0);
		$layer1 = isset($this->persistentBlockPalettes[1]) ? $this->blockLayer1 : $this->collectLayerGarbage($this->blockLayer1);
		if($this->extraBlockLayers !== null){
			$layer0 ??= new PalettedBlockArray($this->emptyBlockId);
			$layer1 ??= new PalettedBlockArray($this->emptyBlockId);
		}elseif($layer0 === null && isset($this->persistentBlockPalettes[1])){
			//Keep the saved layer index even if the primary layer is now empty.
			$layer0 = new PalettedBlockArray($this->emptyBlockId);
		}
		//a surviving layer always moves down so that layer 0 is only null when the subchunk is empty
		$this->blockLayer0 = $layer0 ?? $layer1;
		$this->blockLayer1 = $layer0 === null ? null : $layer1;
		$this->biomes->collectGarbage();

		if($this->skyLight !== null && $this->skyLight->isUniform(0)){
			$this->skyLight = null;
		}
		if($this->blockLight !== null && $this->blockLight->isUniform(0)){
			$this->blockLight = null;
		}
	}

	public function __clone(){
		foreach($this->persistentBlockPalettes as $layer => $palette){
			$this->persistentBlockPalettes[$layer] = clone $palette;
		}
		if($this->blockLayer0 !== null){
			$this->blockLayer0 = clone $this->blockLayer0;
		}
		if($this->blockLayer1 !== null){
			$this->blockLayer1 = clone $this->blockLayer1;
		}
		$this->biomes = clone $this->biomes;

		if($this->skyLight !== null){
			$this->skyLight = clone $this->skyLight;
		}
		if($this->blockLight !== null){
			$this->blockLight = clone $this->blockLight;
		}
	}
}
