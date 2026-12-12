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
use quark\block\utils\CropGrowthHelper;
use quark\data\runtime\RuntimeDataDescriber;
use quark\event\block\StructureGrowEvent;
use quark\item\Fertilizer;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\math\Axis;
use quark\math\AxisAlignedBB;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;
use quark\world\BlockTransaction;

final class DoublePitcherCrop extends DoublePlant implements Ageable{
	use AgeableTrait {
		describeBlockOnlyState as describeAge;
	}

	public const MAX_AGE = 1;

	public function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		parent::describeBlockOnlyState($w);
		$this->describeAge($w);
	}

	protected function recalculateCollisionBoxes() : array{
		if($this->top){
			return [];
		}

		//the pod exists only in the bottom half of the plant
		return [
			AxisAlignedBB::one()
			->trim(Facing::UP, 11 / 16)
			->squash(Axis::X, 3 / 16)
			->squash(Axis::Z, 3 / 16)
			->extend(Facing::DOWN, 1 / 16) //presumably this is to correct for farmland being 15/16 of a block tall
		];
	}

	private function grow(?Player $player) : bool{
		if($this->age >= self::MAX_AGE){
			return false;
		}

		$bottom = $this->top ? $this->getSide(Facing::DOWN) : $this;
		$top = $this->top ? $this : $this->getSide(Facing::UP);
		if($top->getTypeId() !== BlockTypeIds::AIR && !$top->hasSameTypeId($this)){
			return false;
		}

		$newState = (clone $this)->setAge($this->age + 1);

		$tx = new BlockTransaction($this->position->getWorld());
		$tx->addBlock($bottom->position, (clone $newState)->setTop(false));
		$tx->addBlock($top->position, (clone $newState)->setTop(true));

		$ev = new StructureGrowEvent($bottom, $tx, $player);
		$ev->call();

		return !$ev->isCancelled() && $tx->apply();

	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer && $this->grow($player)){
			$item->pop();
			return true;
		}

		return false;
	}

	public function ticksRandomly() : bool{
		return $this->age < self::MAX_AGE && !$this->top;
	}

	public function onRandomTick() : void{
		//only the bottom half of the plant can grow randomly
		if(!$this->top && $this->age < self::MAX_AGE && CropGrowthHelper::canGrow($this)){
			$this->grow(null);
		}
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [
			$this->age >= self::MAX_AGE ? VanillaBlocks::PITCHER_PLANT()->asItem() : VanillaItems::PITCHER_POD()
		];
	}

	public function asItem() : Item{
		return VanillaItems::PITCHER_POD();
	}
}
