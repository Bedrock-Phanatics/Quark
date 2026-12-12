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

use quark\block\utils\AgeableTrait;
use quark\block\utils\CropGrowthHelper;
use quark\block\utils\Crop;
use quark\block\utils\FortuneDropHelper;
use quark\block\utils\StaticSupportTrait;
use quark\item\Item;
use quark\math\Facing;

class NetherWartPlant extends Flowable implements Crop{
	use AgeableTrait;
	use StaticSupportTrait;

	public const MAX_AGE = 3;

	public function isMature() : bool{
		return $this->getAge() >= $this->getMaxAge();
	}

	private function canBeSupportedAt(Block $block) : bool{
		return $block->getSide(Facing::DOWN)->getTypeId() === BlockTypeIds::SOUL_SAND;
	}

	public function ticksRandomly() : bool{
		return $this->age < self::MAX_AGE;
	}

	public function onRandomTick() : void{
		if($this->age < self::MAX_AGE){
			$multiplier = $this->position->getWorld()->getBlockGrowthMultiplier($this->getTypeId());
			CropGrowthHelper::growAges($this, CropGrowthHelper::getGrowthSteps($multiplier, 11, self::MAX_AGE - $this->age));
		}
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [
			$this->asItem()->setCount($this->age === self::MAX_AGE ? FortuneDropHelper::discrete($item, 2, 4) : 1)
		];
	}
}
