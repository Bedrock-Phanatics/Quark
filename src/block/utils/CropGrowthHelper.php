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

namespace quark\block\utils;

use quark\block\Block;
use quark\block\Farmland;
use quark\block\RuntimeBlockStateRegistry;
use quark\event\block\BlockGrowEvent;
use function floor;
use function is_finite;
use function min;
use function mt_rand;

final class CropGrowthHelper{

	private const ON_HYDRATED_FARMLAND_BONUS = 3;
	private const ON_DRY_FARMLAND_BONUS = 1;
	private const ADJACENT_HYDRATED_FARMLAND_BONUS = 3 / 4;
	private const ADJACENT_DRY_FARMLAND_BONUS = 1 / 4;

	private const IMPROPER_ARRANGEMENT_DIVISOR = 2;

	private const MIN_LIGHT_LEVEL = 9;
	private const RANDOM_SCALE = 1 << 53;

	private function __construct(){
		//NOOP
	}

	/**
	 * Returns the speed at which this crop will grow, depending on its surroundings.
	 * The default is once every 26 random ticks.
	 *
	 * Things which influence this include nearby farmland (bonus for hydrated farmland) and the position of other
	 * nearby crops of the same type (nearby crops of the same type will negatively influence growth speed unless
	 * planted in rows and properly spaced apart).
	 */
	public static function calculateMultiplier(Block $block) : float{
		$result = 1;

		$position = $block->getPosition();

		$world = $position->getWorld();
		$baseX = $position->getFloorX();
		$baseY = $position->getFloorY();
		$baseZ = $position->getFloorZ();

		//state prototypes carry everything checked here, so skip building positioned blocks for every neighbour
		$registry = RuntimeBlockStateRegistry::getInstance();
		$states = $registry->getAllKnownStates();
		$farmland = $states[$world->getBlockStateIdAt($baseX, $baseY - 1, $baseZ) ?? -1] ?? null;

		if($farmland instanceof Farmland){
			$result += $farmland->getWetness() > 0 ? self::ON_HYDRATED_FARMLAND_BONUS : self::ON_DRY_FARMLAND_BONUS;
		}

		$xRow = false;
		$zRow = false;
		$improperArrangement = false;

		for($x = -1; $x <= 1; $x++){
			for($z = -1; $z <= 1; $z++){
				if($x === 0 && $z === 0){
					continue;
				}
				$nextFarmland = $states[$world->getBlockStateIdAt($baseX + $x, $baseY - 1, $baseZ + $z) ?? -1] ?? null;

				if(!$nextFarmland instanceof Farmland){
					continue;
				}

				$result += $nextFarmland->getWetness() > 0 ? self::ADJACENT_HYDRATED_FARMLAND_BONUS : self::ADJACENT_DRY_FARMLAND_BONUS;

				if(!$improperArrangement){
					$nextCropId = $world->getBlockStateIdAt($baseX + $x, $baseY, $baseZ + $z);
					if($nextCropId !== null && ($states[$nextCropId] ?? $registry->fromStateId($nextCropId))->hasSameTypeId($block)){
						match(0){
							$x => $zRow ? $improperArrangement = true : $xRow = true,
							$z => $xRow ? $improperArrangement = true : $zRow = true,
							default => $improperArrangement = true,
						};
					}
				}
			}
		}

		//crops can be arranged in rows, but the rows must not cross and must be spaced apart by at least one block
		if($improperArrangement){
			$result /= self::IMPROPER_ARRANGEMENT_DIVISOR;
		}

		return $result;
	}

	public static function hasEnoughLight(Block $block, int $minLevel = self::MIN_LIGHT_LEVEL) : bool{
		$position = $block->getPosition();
		$world = $position->getWorld();

		//crop growth is not affected by time of day since 1.11 or so
		return $world->getPotentialLightAt($position->x, $position->y, $position->z) >= $minLevel;
	}

	/** @internal */
	public static function farmlandGrowthOdds(Block $block) : int{
		//while it may be tempting to use mt_rand(0, 25) < multiplier, this would make crops grow a bit faster than
		//vanilla in most cases due to the remainder of 25 / multiplier not being discarded
		return 1 + (int) (25 / self::calculateMultiplier($block));
	}

	public static function canGrow(Block $block) : bool{
		return self::getFarmlandGrowthSteps($block, 1) !== 0;
	}

	/** @internal */
	public static function validateMultiplier(float $multiplier, string $path = "growth multiplier") : void{
		if(!is_finite($multiplier) || $multiplier < 0.0){
			throw new \InvalidArgumentException("Invalid $path: expected a finite non-negative number");
		}
	}

	/** @internal */
	public static function getFarmlandGrowthSteps(Block $block, int $limit) : int{
		$multiplier = $block->getPosition()->getWorld()->getBlockGrowthMultiplier($block->getTypeId());
		if($multiplier === 0.0){
			return 0;
		}
		$steps = self::getGrowthSteps($multiplier, self::farmlandGrowthOdds($block), $limit);
		return $steps !== 0 && self::hasEnoughLight($block) ? $steps : 0;
	}

	/** @internal */
	public static function getGrowthSteps(float $multiplier, int $odds, int $limit, int $vanillaWinningRoll = 0) : int{
		if($limit <= 0 || $multiplier === 0.0){
			return 0;
		}
		if($multiplier === 1.0){
			return $odds === 1 || mt_rand(0, $odds - 1) === $vanillaWinningRoll ? 1 : 0;
		}
		if($limit === 1 && $odds > 1){
			return self::rollGrowth($multiplier, $odds) ? 1 : 0;
		}

		//Round the expected age progress with one roll and cap it before converting to an integer.
		$expected = min($limit, $multiplier / $odds);
		$steps = (int) $expected;
		$fraction = $expected - $steps;
		return $steps + ($fraction > 0.0 && mt_rand(1, self::RANDOM_SCALE) <= $fraction * self::RANDOM_SCALE ? 1 : 0);
	}

	/** @internal Rolls for at least one success across whole attempts and one possible fractional attempt. */
	public static function rollGrowth(float $multiplier, int $odds, int $winningOutcomes = 1) : bool{
		if($multiplier === 0.0 || $winningOutcomes === 0){
			return false;
		}
		if($multiplier === 1.0){
			return $odds === $winningOutcomes || mt_rand(0, $odds - 1) < $winningOutcomes;
		}
		$chance = $winningOutcomes / $odds;
		if($multiplier < 1.0){
			$success = $chance * $multiplier;
		}else{
			$whole = floor($multiplier);
			$success = 1.0 - (1.0 - $chance) ** $whole * (1.0 - $chance * ($multiplier - $whole));
		}
		return $success >= 1.0 || ($success > 0.0 && mt_rand(1, self::RANDOM_SCALE) <= $success * self::RANDOM_SCALE);
	}

	/** @internal */
	public static function growAges(Block&Ageable $block, int $steps) : void{
		if($steps === 0){
			return;
		}
		$age = $block->getAge();
		if($steps === 1 || !BlockGrowEvent::hasHandlers()){
			BlockEventHelper::grow($block, (clone $block)->setAge($age + $steps), null);
			return;
		}

		//Listeners still see each age transition and can prevent the rest of this tick's growth.
		$position = $block->getPosition();
		$world = $position->getWorld();
		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		for($i = 0; $i < $steps; ++$i){
			$next = (clone $block)->setAge(++$age);
			$expected = $next->getStateId();
			if(!BlockEventHelper::grow($block, $next, null) || $i + 1 === $steps){
				return;
			}
			$block = $world->getBlockAt($x, $y, $z, cached: false, addToCache: false);
			if(!$block instanceof Ageable || $block->getStateId() !== $expected){
				return;
			}
		}
	}
}
