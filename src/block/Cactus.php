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
use quark\block\utils\SupportType;
use quark\entity\Entity;
use quark\event\entity\EntityDamageByBlockEvent;
use quark\event\entity\EntityDamageEvent;
use quark\math\AxisAlignedBB;
use quark\math\Facing;
use function mt_rand;

class Cactus extends Transparent implements Ageable{
	use AgeableTrait;
	use StaticSupportTrait;

	public const MAX_AGE = 15;
	public const MAX_HEIGHT = 3;

	public function hasEntityCollision() : bool{
		return true;
	}

	protected function recalculateCollisionBoxes() : array{
		$shrinkSize = 1 / 16;
		return [AxisAlignedBB::one()->contract($shrinkSize, 0, $shrinkSize)->trim(Facing::UP, $shrinkSize)];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	public function onEntityInside(Entity $entity) : bool{
		$ev = new EntityDamageByBlockEvent($this, $entity, EntityDamageEvent::CAUSE_CONTACT, 1);
		$entity->attack($ev);
		return true;
	}

	private function canBeSupportedAt(Block $block) : bool{
		$supportBlock = $block->getSide(Facing::DOWN);
		if(!$supportBlock->hasSameTypeId($this) && !$supportBlock->hasTypeTag(BlockTypeTags::SAND)){
			return false;
		}
		foreach(Facing::HORIZONTAL as $side){
			if($block->getSide($side)->isSolid()){
				return false;
			}
		}

		return true;
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$world = $this->position->getWorld();
		$steps = CropGrowthHelper::getGrowthSteps($world->getBlockGrowthMultiplier($this->getTypeId()), 1, self::MAX_AGE + 1 - $this->age);
		if($steps === 0){
			return;
		}
		$up = $this->getSide(Facing::UP);
		if($up->getTypeId() !== BlockTypeIds::AIR){
			return;
		}

		if(!$world->isInWorld($up->position->x, $up->position->y, $up->position->z)){
			return;
		}

		$nextAge = $this->age + $steps;
		$canTryFlower = $this->age <= 9 && $nextAge > 9;
		if(!$canTryFlower && $nextAge <= self::MAX_AGE){
			$world->setBlock($this->position, $this->setAge($nextAge), update: false);
			return;
		}

		$height = 1;
		while($height < self::MAX_HEIGHT && $this->getSide(Facing::DOWN, $height)->hasSameTypeId($this)){
			$height++;
		}

		if($canTryFlower){
			$canGrowFlower = true;
			foreach(Facing::HORIZONTAL as $side){
				if($up->getSide($side)->isSolid()){
					$canGrowFlower = false;
					break;
				}
			}

			if($canGrowFlower){
				$chance = $height >= self::MAX_HEIGHT ? 25 : 10;
				if(mt_rand(1, 100) <= $chance){
					$source = $this->getStateId();
					$grew = BlockEventHelper::grow($up, VanillaBlocks::CACTUS_FLOWER(), null, $this);
					if($world->getBlockStateIdAt($this->position->getFloorX(), $this->position->getFloorY(), $this->position->getFloorZ()) !== $source){
						return;
					}
					if($grew){
						$this->age = 0;
					}else{
						$this->age = 9;
					}
					if($this->getStateId() !== $source){
						$world->setBlock($this->position, $this, update: false);
					}
					return;
				}
			}
		}

		if($nextAge > self::MAX_AGE){
			$source = $this->getStateId();
			if($height < self::MAX_HEIGHT){
				BlockEventHelper::grow($up, VanillaBlocks::CACTUS(), null, $this);
				if($world->getBlockStateIdAt($this->position->getFloorX(), $this->position->getFloorY(), $this->position->getFloorZ()) !== $source){
					return;
				}
			}
			if($this->age === 0){
				return;
			}
			$this->age = 0;
		}else{
			$this->age = $nextAge;
		}
		$world->setBlock($this->position, $this, update: false);
	}
}
