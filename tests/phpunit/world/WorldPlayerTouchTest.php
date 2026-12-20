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

use PHPUnit\Framework\TestCase;
use quark\entity\Location;
use quark\math\AxisAlignedBB;
use quark\player\Player;

final class WorldPlayerTouchTest extends TestCase{
	public function testTouchCandidatesFollowChunkMembershipAndLiveBounds() : void{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$player = new TouchTestPlayer($world, 1);
		$other = new TouchTestPlayer($world, 2);
		$world->addEntity($player);
		$world->addEntity($other);
		$box = $player->boundingBox;
		self::assertSame([$other], $world->getNearbyEntities($box, $player));
		self::assertSame([], $world->getPlayerTouchEntities($box, $player));

		$reactive = new class($world, 3) extends TouchTestPlayer{
			public function onCollideWithPlayer(Player $player) : void{}
		};
		$world->addEntity($reactive);
		self::assertSame([$reactive], $world->getPlayerTouchEntities($box, $player));
		self::assertSame([], $world->getPlayerTouchEntities($box, $reactive));
		$reactive->moveToX(10);
		self::assertSame([], $world->getPlayerTouchEntities($box, $player));
		$reactive->moveToX(40);
		self::assertSame([$reactive], $world->getPlayerTouchEntities($reactive->boundingBox, $player));
		$reactive->moveToX(4);
		self::assertSame([$reactive], $world->getPlayerTouchEntities($box, $player));
		$world->removeEntity($reactive);
		self::assertSame([], $world->getPlayerTouchEntities($box, $player));
	}
}

class TouchTestPlayer extends Player{
	public function __construct(World $world, int $id){ // @phpstan-ignore constructor.missingParentCall (bypass player init)
		$this->id = $id;
		$this->location = new Location(4, 64, 4, $world, 0, 0);
		$this->moveToX(4);
	}

	public function moveToX(int $x) : void{
		$this->location->x = $x;
		$this->boundingBox = new AxisAlignedBB($x, 64, 4, $x + 1, 66, 5);
		$this->getWorld()->onEntityMoved($this);
	}

	public function __destruct(){}
}
