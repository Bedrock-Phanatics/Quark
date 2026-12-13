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

use quark\block\utils\Ageable;
use quark\block\utils\AgeableTrait;
use quark\block\utils\BlockEventHelper;
use quark\block\utils\CropGrowthHelper;
use quark\block\utils\StaticSupportTrait;
use quark\item\Fertilizer;
use quark\item\Item;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;
use quark\world\BlockTransaction;
use quark\world\Position;

class Sugarcane extends Flowable implements Ageable{
	use AgeableTrait;
	use StaticSupportTrait {
		onNearbyBlockChange as onSupportBlockChange;
	}

	public const MAX_AGE = 15;

	private function seekToBottom() : Position{
		$world = $this->position->getWorld();
		$bottom = $this->position;
		while(($next = $world->getBlock($bottom->down()))->hasSameTypeId($this)){
			$bottom = $next->position;
		}
		return $bottom;
	}

	private function grow(Position $pos, ?Player $player = null) : bool{
		$grew = false;
		$world = $pos->getWorld();
		$x = $pos->getFloorX();
		$y = $pos->getFloorY();
		$z = $pos->getFloorZ();
		$source = $world->getBlockStateIdAt($x, $y, $z);
		$base = $pos === $this->position ? $this : $world->getBlockAt($x, $y, $z);
		for($targetY = $y + 1; $targetY <= $y + 2; ++$targetY){
			if(!$world->isInWorld($x, $targetY, $z)){
				break;
			}
			$b = $world->getBlockAt($x, $targetY, $z);
			if($b->getTypeId() === BlockTypeIds::AIR){
				if(BlockEventHelper::grow($b, VanillaBlocks::SUGARCANE(), $player, $base)){
					$grew = true;
				}else{
					break;
				}
				if($world->getBlockStateIdAt($x, $y, $z) !== $source){
					return $grew;
				}
				if(!$world->getBlockAt($x, $targetY, $z)->hasSameTypeId($this)){
					break;
				}
			}elseif(!$b->hasSameTypeId($this)){
				break;
			}
		}
		$this->age = 0;
		if($this->getStateId() !== $source && $world->getBlockStateIdAt($x, $y, $z) === $source){
			$world->setBlockAt($x, $y, $z, $this);
		}
		return $grew;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer){
			if($this->grow($this->seekToBottom(), $player)){
				$item->pop();
			}

			return true;
		}

		return false;
	}

	private function canBeSupportedAt(Block $block) : bool{
		$supportBlock = $block->getSide(Facing::DOWN);
		return $supportBlock->hasSameTypeId($this) ||
			$supportBlock->hasTypeTag(BlockTypeTags::MUD) ||
			$supportBlock->hasTypeTag(BlockTypeTags::DIRT) ||
			$supportBlock->hasTypeTag(BlockTypeTags::SAND);
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$down = $this->getSide(Facing::DOWN);
		if(!$down->hasSameTypeId($this)){
			if(!$this->hasNearbyWater($down)){
				$this->position->getWorld()->useBreakOn($this->position, createParticles: true);
				return;
			}

			$world = $this->position->getWorld();
			$steps = CropGrowthHelper::getGrowthSteps($world->getBlockGrowthMultiplier($this->getTypeId()), 1, self::MAX_AGE + 1 - $this->age);
			if($this->age + $steps > self::MAX_AGE){
				$this->grow($this->position);
			}elseif($steps !== 0){
				$this->age += $steps;
				$world->setBlock($this->position, $this);
			}
		}
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$down = $blockReplace->getSide(Facing::DOWN);
		if($down->hasSameTypeId($this)){
			return parent::place($tx, $item, $blockReplace, $face, $clickVector, $player);
		}

		//support criteria are checked by FixedSupportTrait, but this part applies to placement only
		foreach(Facing::HORIZONTAL as $side){
			$sideBlock = $down->getSide($side);
			if($sideBlock instanceof Water || $sideBlock instanceof FrostedIce){
				return parent::place($tx, $item, $blockReplace, $face, $clickVector, $player);
			}
		}

		return false;
	}

	private function hasNearbyWater(Block $down) : bool{
		foreach($down->getHorizontalSides() as $sideBlock){
			$blockId = $sideBlock->getTypeId();
			if($blockId === BlockTypeIds::WATER || $blockId === BlockTypeIds::FROSTED_ICE){
				return true;
			}
		}
		return false;
	}

	public function onNearbyBlockChange() : void{
		$down = $this->getSide(Facing::DOWN);
		if(!$down->hasSameTypeId($this) && !$this->hasNearbyWater($down)){
			$this->position->getWorld()->useBreakOn($this->position, createParticles: true);
		}else{
			$this->onSupportBlockChange();
		}
	}
}
