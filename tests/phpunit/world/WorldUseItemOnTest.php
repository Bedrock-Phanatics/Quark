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

namespace quark\world;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use quark\block\Block;
use quark\block\VanillaBlocks;
use quark\item\Item;
use quark\item\ItemIdentifier;
use quark\item\ItemTypeIds;
use quark\math\Facing;
use quark\math\Vector3;
use quark\player\Player;
use quark\world\redstone\RedstoneHarness;
use const INF;
use const NAN;

final class WorldUseItemOnTest extends TestCase{

	/**
	 * @return \Generator<string, array{Vector3, Vector3}>
	 */
	public static function clickVectorProvider() : \Generator{
		yield "inside" => [new Vector3(0.25, 0.5, 0.75), new Vector3(0.25, 0.5, 0.75)];
		yield "out of range" => [new Vector3(-3.0, 7.0, 1.5), new Vector3(0.0, 1.0, 1.0)];
		yield "NaN" => [new Vector3(NAN, NAN, NAN), new Vector3(0.0, 0.0, 0.0)];
		yield "infinite" => [new Vector3(INF, -INF, NAN), new Vector3(1.0, 0.0, 0.0)];
	}

	#[DataProvider("clickVectorProvider")]
	public function testClickVectorIsClampedIntoTheBlock(Vector3 $click, Vector3 $expected) : void{
		$world = (new RedstoneHarness(1))->world;
		$world->setBlockAt(0, 64, 0, VanillaBlocks::STONE(), false);
		$item = new class(new ItemIdentifier(ItemTypeIds::newId()), "Probe") extends Item{
			public ?Vector3 $clickVector = null;

			public function getBlock(?int $clickedFace = null) : Block{
				return VanillaBlocks::STONE();
			}

			public function getPlacementTransaction(Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : ?BlockTransaction{
				$this->clickVector = $clickVector;
				return null;
			}
		};

		$used = $item;
		self::assertFalse($world->useItemOn(new Vector3(0, 64, 0), $used, Facing::UP, $click));
		self::assertNotNull($item->clickVector);
		self::assertSame([$expected->x, $expected->y, $expected->z], [$item->clickVector->x, $item->clickVector->y, $item->clickVector->z]);
	}
}
