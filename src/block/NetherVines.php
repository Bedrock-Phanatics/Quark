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
use quark\block\utils\FortuneDropHelper;
use quark\block\utils\StaticSupportTrait;
use quark\block\utils\SupportType;
use quark\entity\Entity;
use quark\item\Fertilizer;
use quark\item\Item;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;
use quark\world\BlockTransaction;
use function min;
use function mt_rand;

/**
 * This class is used for Weeping & Twisting vines, because they have same behaviour
 */
class NetherVines extends Flowable implements Ageable{
	use AgeableTrait;
	use StaticSupportTrait;

	public const MAX_AGE = 25;

	/** Direction the vine grows towards. */
	private int $growthFace;

	public function __construct(BlockIdentifier $idInfo, string $name, BlockTypeInfo $typeInfo, int $growthFace){
		$this->growthFace = $growthFace;
		parent::__construct($idInfo, $name, $typeInfo);
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	public function canClimb() : bool{
		return true;
	}

	private function canBeSupportedAt(Block $block) : bool{
		$supportBlock = $block->getSide(Facing::opposite($this->growthFace));
		return $supportBlock->getSupportType($this->growthFace)->hasCenterSupport() || $supportBlock->hasSameTypeId($this);
	}

	/**
	 * Returns the block at the end of the vine structure furthest from the supporting block.
	 */
	private function seekToTip() : NetherVines{
		$top = $this;
		while(($next = $top->getSide($this->growthFace)) instanceof NetherVines && $next->hasSameTypeId($this)){
			$top = $next;
		}
		return $top;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->age = mt_rand(0, self::MAX_AGE - 1);
		return parent::place($tx, $item, $blockReplace, $face, $clickVector, $player);
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer){
			if($this->seekToTip()->grow($player, mt_rand(1, 5))){
				$item->pop();
			}
			return true;
		}
		return false;
	}

	public function ticksRandomly() : bool{
		return $this->age < self::MAX_AGE;
	}

	public function onRandomTick() : void{
		if($this->age < self::MAX_AGE && CropGrowthHelper::rollGrowth($this->position->getWorld()->getBlockGrowthMultiplier($this->getTypeId()), 10)){
			$this->grow(null);
		}
	}

	private function grow(?Player $player, int $growthAmount = 1) : bool{
		$age = $this->age;
		$pos = $this->position;
		$world = $pos->getWorld();
		$tx = null;
		for($i = 1; $i <= $growthAmount; $i++){
			$growthPos = $pos->getSide($this->growthFace, $i);
			if(!$world->isInWorld($growthPos->getFloorX(), $growthPos->getFloorY(), $growthPos->getFloorZ()) || !$world->getBlock($growthPos)->canBeReplaced()){
				break;
			}
			$tx ??= new BlockTransaction($world);
			$tx->addBlock($growthPos, (clone $this)->setAge(min(++$age, self::MAX_AGE)));
		}
		return $tx !== null && BlockEventHelper::growStructure($this, $tx, $player);
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		$entity->resetFallDistance();
		return false;
	}

	protected function recalculateCollisionBoxes() : array{
		return [];
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		if(($item->getBlockToolType() & BlockToolType::SHEARS) !== 0 || FortuneDropHelper::bonusChanceFixed($item, 1 / 3, 2 / 9)){
			return [$this->asItem()];
		}
		return [];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}
}
