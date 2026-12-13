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

use quark\block\utils\RandomOffsetGenerator;
use quark\block\utils\BlockEventHelper;
use quark\block\utils\CropGrowthHelper;
use quark\block\utils\StaticSupportTrait;
use quark\block\utils\SupportType;
use quark\data\runtime\RuntimeDataDescriber;
use quark\item\Bamboo as ItemBamboo;
use quark\item\Fertilizer;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\math\AxisAlignedBB;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;
use quark\world\BlockTransaction;
use function gmp_add;
use function gmp_and;
use function gmp_intval;
use function gmp_mul;
use function gmp_xor;
use function intdiv;
use function min;
use function mt_rand;
use const PHP_INT_MAX;

class Bamboo extends Transparent{
	use StaticSupportTrait;

	public const NO_LEAVES = 0;
	public const SMALL_LEAVES = 1;
	public const LARGE_LEAVES = 2;

	private const MIN_NATURAL_HEIGHT = 12;
	private const MAX_NATURAL_HEIGHT = 16;
	private const OFFSET_MIN = -4 / 16;
	private const OFFSET_MAX = 4 / 16;
	private const OFFSET_STEPS = 16;

	protected bool $thick = false; //age in PC, but this is 0/1
	protected bool $ready = false;
	protected int $leafSize = self::NO_LEAVES;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(self::NO_LEAVES, self::LARGE_LEAVES, $this->leafSize);
		$w->bool($this->thick);
		$w->bool($this->ready);
	}

	public function isThick() : bool{ return $this->thick; }

	/** @return $this */
	public function setThick(bool $thick) : self{
		$this->thick = $thick;
		return $this;
	}

	public function isReady() : bool{ return $this->ready; }

	/** @return $this */
	public function setReady(bool $ready) : self{
		$this->ready = $ready;
		return $this;
	}

	public function getLeafSize() : int{ return $this->leafSize; }

	/** @return $this */
	public function setLeafSize(int $leafSize) : self{
		$this->leafSize = $leafSize;
		return $this;
	}

	protected function recalculateCollisionBoxes() : array{
		//the stalk starts at the block center and extends towards +X/+Z; the random offset then moves it around.
		$width = ($this->thick ? 3 : 2) / 16;
		return [
			AxisAlignedBB::one()
				->trim(Facing::WEST, 0.5)
				->trim(Facing::EAST, 0.5 - $width)
				->trim(Facing::NORTH, 0.5)
				->trim(Facing::SOUTH, 0.5 - $width)
		];
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}

	private static function getOffsetSeed(int $x, int $y, int $z) : int{
		$p1 = gmp_mul($z, 0x6ebfff5);
		$p2 = gmp_mul($x, 0x2fc20f);
		$p3 = $y;

		$xord = gmp_xor(gmp_xor($p1, $p2), $p3);

		$fullResult = gmp_mul(gmp_add(gmp_mul($xord, 0x285b825), 0xb), $xord);
		return gmp_intval(gmp_and($fullResult, 0xffffffff));
	}

	private static function getMaxHeight(int $x, int $z) : int{
		return self::MIN_NATURAL_HEIGHT + self::getOffsetSeed($x, 0, $z) % (self::MAX_NATURAL_HEIGHT - self::MIN_NATURAL_HEIGHT + 1);
	}

	public function getModelPositionOffset() : ?Vector3{
		[$offsetX, $offsetZ] = RandomOffsetGenerator::horizontal(
			$this->position->getFloorX(),
			$this->position->getFloorZ(),
			self::OFFSET_MIN,
			self::OFFSET_MAX,
			self::OFFSET_STEPS
		);
		return new Vector3($offsetX, 0, $offsetZ);
	}

	private function canBeSupportedAt(Block $block) : bool{
		$supportBlock = $block->getSide(Facing::DOWN);
		return
			$supportBlock->hasSameTypeId($this) ||
			$supportBlock->getTypeId() === BlockTypeIds::GRAVEL ||
			$supportBlock->hasTypeTag(BlockTypeTags::DIRT) ||
			$supportBlock->hasTypeTag(BlockTypeTags::MUD) ||
			$supportBlock->hasTypeTag(BlockTypeTags::SAND);
	}

	private function seekToTop() : Bamboo{
		$world = $this->position->getWorld();
		$top = $this;
		while(($next = $world->getBlock($top->position->up())) instanceof Bamboo && $next->hasSameTypeId($this)){
			$top = $next;
		}
		return $top;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer){
			$top = $this->seekToTop();
			if($top->grow(null, mt_rand(1, 2), $player)){
				$item->pop();
				return true;
			}
		}elseif($item instanceof ItemBamboo){
			if($this->seekToTop()->grow(PHP_INT_MAX, 1, $player)){
				$item->pop();
				return true;
			}
		}
		return false;
	}

	private function grow(?int $maxHeight, int $growAmount, ?Player $player, bool $natural = false, bool $readyTip = false) : bool{
		$world = $this->position->getWorld();
		$x = $this->position->getFloorX();
		$y = $this->position->getFloorY();
		$z = $this->position->getFloorZ();
		if(!$world->isInWorld($x, $y + 1, $z) || !$world->getBlockAt($x, $y + 1, $z)->canBeReplaced()){
			return false;
		}
		$maxHeight ??= self::getMaxHeight($x, $z);

		$height = 1;
		while($world->getBlockAt($x, $y - $height, $z)->hasSameTypeId($this)){
			if(++$height >= $maxHeight){
				return false;
			}
		}

		$growAmount = min($growAmount, $maxHeight - $height);
		for($i = 2; $i <= $growAmount; ++$i){
			if(!$world->isInWorld($x, $y + $i, $z) ||
				($natural && $world->getFullLightAt($x, $y + $i - 1, $z) < 9) ||
				!$world->getBlockAt($x, $y + $i, $z)->canBeReplaced()){
				$growAmount = $i - 1;
				$readyTip = false;
				break;
			}
		}
		$newHeight = $height + $growAmount;
		$readyTip = $readyTip && $newHeight < $maxHeight && $y + $growAmount + 1 < $world->getMaxY() &&
			$world->getBlockAt($x, $y + $growAmount + 1, $z)->canBeReplaced();

		$stemBlock = (clone $this)->setReady(false)->setLeafSize(self::NO_LEAVES);
		if($newHeight >= 4 && !$stemBlock->thick){ //don't change it to false if height is less, because it might have been chopped
			$stemBlock = $stemBlock->setThick(true);
		}
		$smallLeavesBlock = (clone $stemBlock)->setLeafSize(self::SMALL_LEAVES);
		$bigLeavesBlock = (clone $stemBlock)->setLeafSize(self::LARGE_LEAVES);

		$newBlocks = [];
		if($newHeight === 2){
			$newBlocks[] = $smallLeavesBlock;
		}elseif($newHeight === 3){
			$newBlocks[] = $smallLeavesBlock;
			$newBlocks[] = $smallLeavesBlock;
		}elseif($newHeight === 4){
			$newBlocks[] = $bigLeavesBlock;
			$newBlocks[] = $smallLeavesBlock;
			$newBlocks[] = $stemBlock;
			$newBlocks[] = $stemBlock;
		}elseif($newHeight > 4){
			$newBlocks[] = $bigLeavesBlock;
			$newBlocks[] = $bigLeavesBlock;
			$newBlocks[] = $smallLeavesBlock;
			for($i = 0, $max = ($height < 4 ? $newHeight - 3 : $growAmount); $i < $max; ++$i){
				$newBlocks[] = $stemBlock; //to replace the bottom blocks that currently have leaves
			}
		}

		$tx = new BlockTransaction($world);
		foreach($newBlocks as $idx => $newBlock){
			if($idx === 0 && $readyTip){
				$newBlock = (clone $newBlock)->setReady(true);
			}
			$tx->addBlockAt($x, $y + $growAmount - $idx, $z, $newBlock);
		}

		return BlockEventHelper::growStructure($this, $tx, $player);
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		$world = $this->position->getWorld();
		//Each new segment takes two growth steps, including the ready state.
		$steps = CropGrowthHelper::getGrowthSteps($world->getBlockGrowthMultiplier($this->getTypeId()), 1, 2 * self::MAX_NATURAL_HEIGHT);
		if($steps === 0 || $this->position->getFloorY() + 1 >= $world->getMaxY()){
			return;
		}
		$wasReady = $this->ready;
		$steps += (int) $wasReady;
		$segments = intdiv($steps, 2);
		if($segments > 0){
			$stateId = $this->getStateId();
			if($world->getFullLight($this->position) < 9 || !$this->grow(
				null,
				$segments,
				null,
				natural: true,
				readyTip: ($steps % 2) !== 0
			)){
				if($wasReady && $world->getBlockStateIdAt($this->position->getFloorX(), $this->position->getFloorY(), $this->position->getFloorZ()) === $stateId){
					$world->setBlock($this->position, $this->setReady(false));
				}
			}
		}elseif($this->getSide(Facing::UP)->canBeReplaced()){
			$this->ready = true;
			$world->setBlock($this->position, $this);
		}
	}

	public function asItem() : Item{
		return VanillaItems::BAMBOO();
	}
}
