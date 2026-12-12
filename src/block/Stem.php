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
use quark\block\utils\FortuneDropHelper;
use quark\data\runtime\RuntimeDataDescriber;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\math\Facing;
use function array_key_first;
use function array_rand;
use function count;

abstract class Stem extends Crops{
	protected int $facing = Facing::UP;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		parent::describeBlockOnlyState($w);
		$w->facingExcept($this->facing, Facing::DOWN);
	}

	public function getFacing() : int{ return $this->facing; }

	/** @return $this */
	public function setFacing(int $facing) : self{
		if($facing === Facing::DOWN){
			throw new \InvalidArgumentException("DOWN is not a valid facing for this block");
		}
		$this->facing = $facing;
		return $this;
	}

	abstract protected function getPlant() : Block;

	public function onNearbyBlockChange() : void{
		if($this->facing !== Facing::UP && !$this->getSide($this->facing)->hasSameTypeId($this->getPlant())){
			$this->position->getWorld()->setBlock($this->position, $this->setFacing(Facing::UP));
		}
		parent::onNearbyBlockChange();
	}

	public function ticksRandomly() : bool{
		return $this->age < self::MAX_AGE || $this->facing === Facing::UP;
	}

	public function onRandomTick() : void{
		if($this->facing !== Facing::UP){
			return;
		}
		if($this->age < self::MAX_AGE){
			CropGrowthHelper::growAges($this, CropGrowthHelper::getFarmlandGrowthSteps($this, self::MAX_AGE - $this->age));
			return;
		}

		$world = $this->position->getWorld();
		$multiplier = $world->getBlockGrowthMultiplier($this->getTypeId());
		if($multiplier <= 1.0 && !CropGrowthHelper::canGrow($this)){
			return;
		}
		$fruit = $this->getPlant();
		$sides = [];
		foreach(Facing::HORIZONTAL as $facing){
			$side = $this->getSide($facing);
			if($side->hasSameTypeId($fruit)){
				return;
			}
			$sides[$facing] = $side;
		}

		if($multiplier <= 1.0){
			$facing = Facing::HORIZONTAL[array_rand(Facing::HORIZONTAL)];
			$side = $sides[$facing];
			if($side->getTypeId() !== BlockTypeIds::AIR || !$side->getSide(Facing::DOWN)->hasTypeTag(BlockTypeTags::DIRT)){
				return;
			}
		}else{
			foreach($sides as $facing => $side){
				if($side->getTypeId() !== BlockTypeIds::AIR || !$side->getSide(Facing::DOWN)->hasTypeTag(BlockTypeTags::DIRT)){
					unset($sides[$facing]);
				}
			}
			if($sides === [] || !CropGrowthHelper::rollGrowth($multiplier, 4 * CropGrowthHelper::farmlandGrowthOdds($this), count($sides)) ||
				!CropGrowthHelper::hasEnoughLight($this)){
				return;
			}
			$facing = count($sides) === 1 ? array_key_first($sides) : array_rand($sides);
			$side = $sides[$facing];
		}
		$stateId = $this->getStateId();
		if(BlockEventHelper::grow($side, $fruit, null) &&
			$world->getBlockStateIdAt($this->position->getFloorX(), $this->position->getFloorY(), $this->position->getFloorZ()) === $stateId &&
			$world->getBlock($side->position)->hasSameTypeId($fruit)){
			$world->setBlock($this->position, $this->setFacing($facing));
		}
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		//TODO: bit annoying we have to pass an Item instance here
		//this should not be affected by Fortune, but still follows a binomial distribution
		return [
			$this->asItem()->setCount(FortuneDropHelper::binomial(VanillaItems::AIR(), 0, chance: ($this->age + 1) / 15))
		];
	}
}
