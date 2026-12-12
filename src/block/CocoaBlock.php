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
use quark\block\utils\HorizontalFacing;
use quark\block\utils\HorizontalFacingTrait;
use quark\block\utils\WoodType;
use quark\data\runtime\RuntimeDataDescriber;
use quark\item\Fertilizer;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\math\Axis;
use quark\math\AxisAlignedBB;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;
use quark\world\BlockTransaction;
use function mt_rand;

class CocoaBlock extends Flowable implements Ageable, HorizontalFacing{
	use HorizontalFacingTrait;
	use AgeableTrait;

	public const MAX_AGE = 2;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacing($this->facing);
		$w->boundedIntAuto(0, self::MAX_AGE, $this->age);
	}

	protected function recalculateCollisionBoxes() : array{
		return [
			AxisAlignedBB::one()
				->squash(Facing::axis(Facing::rotateY($this->facing, true)), (6 - $this->age) / 16) //sides
				->trim(Facing::DOWN, (7 - $this->age * 2) / 16)
				->trim(Facing::UP, 0.25)
				->trim(Facing::opposite($this->facing), 1 / 16) //gap between log and pod
				->trim($this->facing, (11 - $this->age * 2) / 16) //outward face
		];
	}

	private function canAttachTo(Block $block) : bool{
		return $block instanceof Wood && $block->getWoodType() === WoodType::JUNGLE;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if(Facing::axis($face) !== Axis::Y && $this->canAttachTo($blockReplace->getSide(Facing::opposite($face)))){
			$this->facing = $face;
			return parent::place($tx, $item, $blockReplace, $face, $clickVector, $player);
		}

		return false;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer && $this->grow($player)){
			$item->pop();

			return true;
		}

		return false;
	}

	public function onNearbyBlockChange() : void{
		if(!$this->canAttachTo($this->getSide(Facing::opposite($this->facing)))){
			$this->position->getWorld()->useBreakOn($this->position);
		}
	}

	public function ticksRandomly() : bool{
		return $this->age < self::MAX_AGE;
	}

	public function onRandomTick() : void{
		if($this->age < self::MAX_AGE){
			$multiplier = $this->position->getWorld()->getBlockGrowthMultiplier($this->getTypeId());
			CropGrowthHelper::growAges($this, CropGrowthHelper::getGrowthSteps($multiplier, 5, self::MAX_AGE - $this->age));
		}
	}

	private function grow(?Player $player) : bool{
		if($this->age < self::MAX_AGE){
			$block = clone $this;
			$block->age++;
			return BlockEventHelper::grow($this, $block, $player);
		}
		return false;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [
			VanillaItems::COCOA_BEANS()->setCount($this->age === self::MAX_AGE ? mt_rand(2, 3) : 1)
		];
	}

	public function asItem() : Item{
		return VanillaItems::COCOA_BEANS();
	}
}
