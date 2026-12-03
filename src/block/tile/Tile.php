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

/**
 * All the Tile classes and related classes
 */

namespace quark\block\tile;

use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\tag\CompoundTag;
use quark\block\Block;
use quark\item\Item;
use quark\pulse\internal\PulseZones;
use quark\pulse\PulseZone;
use quark\VersionInfo;
use quark\world\Position;
use function get_class;

/**
 * Tiles are created without a position and get one when added to a world with World->addTile().
 */
abstract class Tile{

	public const TAG_ID = "id";
	public const TAG_X = "x";
	public const TAG_Y = "y";
	public const TAG_Z = "z";

	private ?Position $position = null;
	private ?CompoundTag $originalNBT = null;
	private ?CompoundTag $loadedSaveNBT = null;
	public bool $closed = false;
	protected PulseZone $pulse;

	public function __construct(){
		$this->pulse = PulseZones::getTileEntityZone($this);
	}

	/**
	 * @internal
	 * @throws NbtDataException
	 * Reads additional data from the CompoundTag on tile creation.
	 */
	abstract public function readSaveData(CompoundTag $nbt) : void;

	/**
	 * Writes additional save data to a CompoundTag, not including generic things like ID and coordinates.
	 */
	abstract protected function writeSaveData(CompoundTag $nbt) : void;

	/**
	 * Returns the tile's ID and data without coordinates, so it can be loaded anywhere with TileFactory->createFromData().
	 */
	public function saveNBT() : CompoundTag{
		$nbt = CompoundTag::create()
			->setString(self::TAG_ID, TileFactory::getInstance()->getSaveId(get_class($this)))
			->setLong(VersionInfo::TAG_WORLD_DATA_VERSION, VersionInfo::WORLD_DATA_VERSION);
		$this->writeSaveData($nbt);

		return $nbt;
	}

	/** @internal */
	public function retainOriginalNBT(CompoundTag $source) : void{
		$original = clone $source;
		$original->removeTag(self::TAG_X, self::TAG_Y, self::TAG_Z);
		$serialized = $this->saveNBT();
		if(!$original->equals($serialized)){
			$this->originalNBT = $original;
			$this->loadedSaveNBT = clone $serialized;
		}
	}

	/** @internal */
	public function saveNBTForDisk(bool &$discardOriginal = false) : CompoundTag{
		$serialized = $this->saveNBT();
		$discardOriginal = false;
		if($this->originalNBT !== null){
			if($this->loadedSaveNBT?->equals($serialized) === true){
				return clone $this->originalNBT;
			}
			$discardOriginal = true;
		}
		return $serialized;
	}

	/** @internal */
	public function discardOriginalNBT() : void{
		$this->originalNBT = $this->loadedSaveNBT = null;
	}

	public function getCleanedNBT() : ?CompoundTag{
		$this->writeSaveData($tag = new CompoundTag());
		return $tag->getCount() > 0 ? $tag : null;
	}

	/**
	 * @internal
	 *
	 * @throws \RuntimeException
	 */
	public function copyDataFromItem(Item $item) : void{
		if(($blockNbt = $item->getCustomBlockData()) !== null){ //TODO: check item root tag (MCPE doesn't use BlockEntityTag)
			$this->readSaveData($blockNbt);
		}
	}

	public function getBlock() : Block{
		$position = $this->getPosition();
		return $position->getWorld()->getBlock($position);
	}

	public function isAttached() : bool{
		return $this->position !== null;
	}

	/**
	 * @throws \LogicException if the tile isn't in a world
	 */
	public function getPosition() : Position{
		return $this->position ?? throw new \LogicException("Tile is not in a world");
	}

	/**
	 * @internal Use World->addTile()
	 */
	public function attach(Position $position) : void{
		$this->position = $position;
	}

	/**
	 * @internal Use World->removeTile()
	 */
	public function detach() : void{
		$this->position = null;
	}

	public function isClosed() : bool{
		return $this->closed;
	}

	public function __destruct(){
		$this->close();
	}

	/**
	 * Called when the tile's block is destroyed.
	 */
	final public function onBlockDestroyed() : void{
		$this->onBlockDestroyedHook();
		$this->close();
	}

	/**
	 * Override this method to do actions you need to do when this tile is destroyed due to block being broken.
	 */
	protected function onBlockDestroyedHook() : void{

	}

	public function close() : void{
		if(!$this->closed){
			$this->closed = true;

			$position = $this->position;
			if($position !== null && $position->isValid()){
				$position->getWorld()->removeTile($this);
			}
		}
	}
}
