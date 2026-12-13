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
use quark\event\block\BlockGrowEvent;
use quark\item\Fertilizer;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;

final class TorchflowerCrop extends Flowable{
	use StaticSupportTrait;

	private bool $ready = false;

	public function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->ready);
	}

	public function isReady() : bool{ return $this->ready; }

	public function setReady(bool $ready) : self{
		$this->ready = $ready;
		return $this;
	}

	private function canBeSupportedAt(Block $block) : bool{
		return $block->getSide(Facing::DOWN)->getTypeId() === BlockTypeIds::FARMLAND;
	}

	private function getNextState() : Block{
		if($this->ready){
			return VanillaBlocks::TORCHFLOWER();
		}else{
			return VanillaBlocks::TORCHFLOWER_CROP()->setReady(true);
		}
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer){
			if(BlockEventHelper::grow($this, $this->getNextState(), $player)){
				$item->pop();
			}

			return true;
		}

		return false;
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$steps = CropGrowthHelper::getFarmlandGrowthSteps($this, $this->ready ? 1 : 2);
		if($steps === 1){
			BlockEventHelper::grow($this, $this->getNextState(), null);
		}elseif($steps === 2){
			if(!BlockGrowEvent::hasHandlers()){
				BlockEventHelper::grow($this, VanillaBlocks::TORCHFLOWER(), null);
				return;
			}
			$next = (clone $this)->setReady(true);
			$expected = $next->getStateId();
			$pos = $this->position;
			$x = $pos->getFloorX();
			$y = $pos->getFloorY();
			$z = $pos->getFloorZ();
			$world = $pos->getWorld();
			if(BlockEventHelper::grow($this, $next, null)){
				$grown = $world->getBlockAt($x, $y, $z, cached: false, addToCache: false);
				if($grown->getStateId() === $expected){
					BlockEventHelper::grow($grown, VanillaBlocks::TORCHFLOWER(), null);
				}
			}
		}
	}

	public function asItem() : Item{
		return VanillaItems::TORCHFLOWER_SEEDS();
	}
}
