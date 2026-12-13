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

namespace quark\block;

use quark\block\utils\BlockEventHelper;
use quark\block\utils\CropGrowthHelper;
use quark\block\utils\StaticSupportTrait;
use quark\data\runtime\RuntimeDataDescriber;
use quark\item\Bamboo as ItemBamboo;
use quark\item\Fertilizer;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;
use quark\world\BlockTransaction;

final class BambooSapling extends Flowable{
	use StaticSupportTrait;

	private bool $ready = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->ready);
	}

	public function isReady() : bool{ return $this->ready; }

	/** @return $this */
	public function setReady(bool $ready) : self{
		$this->ready = $ready;
		return $this;
	}

	private function canBeSupportedAt(Block $block) : bool{
		$supportBlock = $block->getSide(Facing::DOWN);
		return
			$supportBlock->getTypeId() === BlockTypeIds::GRAVEL ||
			$supportBlock->hasTypeTag(BlockTypeTags::DIRT) ||
			$supportBlock->hasTypeTag(BlockTypeTags::MUD) ||
			$supportBlock->hasTypeTag(BlockTypeTags::SAND);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer || $item instanceof ItemBamboo){
			if($this->grow($player)){
				$item->pop();
				return true;
			}
		}
		return false;
	}

	private function grow(?Player $player) : bool{
		$world = $this->position->getWorld();
		$up = $this->position->up();
		if($up->getFloorY() >= $world->getMaxY() || !$world->getBlock($up)->canBeReplaced()){
			return false;
		}

		$tx = new BlockTransaction($world);
		$bamboo = VanillaBlocks::BAMBOO();
		$tx->addBlock($this->position, $bamboo)
			->addBlock($up, (clone $bamboo)->setLeafSize(Bamboo::SMALL_LEAVES));

		return BlockEventHelper::growStructure($this, $tx, $player);
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$world = $this->position->getWorld();
		$steps = CropGrowthHelper::getGrowthSteps($world->getBlockGrowthMultiplier($this->getTypeId()), 1, 2);
		if($steps === 0 || $this->position->getFloorY() + 1 >= $world->getMaxY()){
			return;
		}
		$wasReady = $this->ready;
		if($wasReady || $steps === 2){
			$stateId = $this->getStateId();
			if($world->getFullLight($this->position) < 9 || !$this->grow(null)){
				if($wasReady && $world->getBlockStateIdAt($this->position->getFloorX(), $this->position->getFloorY(), $this->position->getFloorZ()) === $stateId){
					$world->setBlock($this->position, $this->setReady(false));
				}
			}
		}elseif($world->getBlock($this->position->up())->canBeReplaced()){
			$this->ready = true;
			$world->setBlock($this->position, $this);
		}
	}

	public function asItem() : Item{
		return VanillaItems::BAMBOO();
	}
}
