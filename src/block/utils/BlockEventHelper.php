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
use quark\event\block\BlockDeathEvent;
use quark\event\block\BlockFormEvent;
use quark\event\block\BlockGrowEvent;
use quark\event\block\BlockMeltEvent;
use quark\event\block\BlockSpreadEvent;
use quark\event\block\StructureGrowEvent;
use quark\player\Player;
use quark\world\BlockTransaction;

/**
 * Helper class to call block changing events and apply the results to the world.
 * TODO: try to further reduce the amount of code duplication here - while this is much better than before, it's still
 * very repetitive.
 */
final class BlockEventHelper{

	/** @param ?Block $source The growing block when growth targets a different position in the same world. */
	public static function grow(Block $oldState, Block $newState, ?Player $causingPlayer, ?Block $source = null) : bool{
		$position = $oldState->getPosition();
		$world = $position->getWorld();
		if(!BlockGrowEvent::hasHandlers()){
			$world->setBlock($position, $newState);
			return true;
		}

		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		$previous = $world->getBlockStateIdAt($x, $y, $z);
		$sourcePosition = $source?->getPosition();
		$sourceId = null;
		if($sourcePosition !== null){
			$sx = $sourcePosition->getFloorX();
			$sy = $sourcePosition->getFloorY();
			$sz = $sourcePosition->getFloorZ();
			$sourceId = $world->getBlockStateIdAt($sx, $sy, $sz);
		}

		$ev = new BlockGrowEvent(clone $oldState, $newState, $causingPlayer);
		$ev->call();
		if($ev->isCancelled() || !$world->isLoaded() || $previous === null || $world->getBlockStateIdAt($x, $y, $z) !== $previous ||
			(isset($sx, $sy, $sz) && ($sourceId === null || $world->getBlockStateIdAt($sx, $sy, $sz) !== $sourceId))){
			return false;
		}
		$world->setBlockAt($x, $y, $z, $ev->getNewState());
		return true;
	}

	/** @internal */
	public static function growStructure(Block $source, BlockTransaction $transaction, ?Player $causingPlayer) : bool{
		if(!StructureGrowEvent::hasHandlers()){
			return $transaction->apply();
		}

		$position = $source->getPosition();
		$world = $position->getWorld();
		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		$previous = $world->getBlockStateIdAt($x, $y, $z);
		$targets = [];
		foreach($transaction->getBlocks() as [$targetX, $targetY, $targetZ, $_]){
			$targets[] = [$targetX, $targetY, $targetZ, $world->getBlockStateIdAt($targetX, $targetY, $targetZ)];
		}

		$event = new StructureGrowEvent(clone $source, $transaction, $causingPlayer);
		$event->call();
		if($event->isCancelled() || !$world->isLoaded() || $previous === null || $world->getBlockStateIdAt($x, $y, $z) !== $previous){
			return false;
		}
		foreach($targets as [$targetX, $targetY, $targetZ, $state]){
			if($state === null || $world->getBlockStateIdAt($targetX, $targetY, $targetZ) !== $state){
				return false;
			}
		}
		return $transaction->apply();
	}

	public static function spread(Block $oldState, Block $newState, Block $source) : bool{
		if(BlockSpreadEvent::hasHandlers()){
			$ev = new BlockSpreadEvent($oldState, $source, $newState);
			$ev->call();
			if($ev->isCancelled()){
				return false;
			}
			$newState = $ev->getNewState();
		}

		$position = $oldState->getPosition();
		$position->getWorld()->setBlock($position, $newState);
		return true;
	}

	public static function form(Block $oldState, Block $newState, Block $cause) : bool{
		if(BlockFormEvent::hasHandlers()){
			$ev = new BlockFormEvent($oldState, $newState, $cause);
			$ev->call();
			if($ev->isCancelled()){
				return false;
			}
			$newState = $ev->getNewState();
		}

		$position = $oldState->getPosition();
		$position->getWorld()->setBlock($position, $newState);
		return true;
	}

	public static function melt(Block $oldState, Block $newState) : bool{
		if(BlockMeltEvent::hasHandlers()){
			$ev = new BlockMeltEvent($oldState, $newState);
			$ev->call();
			if($ev->isCancelled()){
				return false;
			}
			$newState = $ev->getNewState();
		}

		$position = $oldState->getPosition();
		$position->getWorld()->setBlock($position, $newState);
		return true;
	}

	public static function die(Block $oldState, Block $newState) : bool{
		if(BlockDeathEvent::hasHandlers()){
			$ev = new BlockDeathEvent($oldState, $newState);
			$ev->call();
			if($ev->isCancelled()){
				return false;
			}
			$newState = $ev->getNewState();
		}

		$position = $oldState->getPosition();
		$position->getWorld()->setBlock($position, $newState);
		return true;
	}
}
