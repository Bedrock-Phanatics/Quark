<?php

declare(strict_types=1);

namespace quark\network\mcpe\handler;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use quark\entity\Entity;
use quark\network\mcpe\InventoryManager;
use quark\network\mcpe\NetworkSession;
use quark\player\Player;
use quark\Server;

final class PreSpawnPacketHandlerTest extends TestCase{
	public function testOnlyTheFirstRadiusRequestOrdersChunksImmediately() : void{
		$player = $this->createMock(Player::class);
		new \ReflectionProperty(Entity::class, "closed")->setValue($player, true);
		new \ReflectionProperty(Player::class, "logger")->setValue($player, new \PrefixedLogger($this->createMock(\Logger::class), "test"));
		$player->expects(self::exactly(3))->method("setViewDistance");
		$player->expects(self::once())->method("doChunkRequests");
		$handler = new PreSpawnPacketHandler($this->createMock(Server::class), $player, $this->createMock(NetworkSession::class), $this->createMock(InventoryManager::class));
		foreach([2, 32, 2] as $radius){
			self::assertTrue($handler->handleRequestChunkRadius(RequestChunkRadiusPacket::create($radius, 32)));
		}
	}
}
