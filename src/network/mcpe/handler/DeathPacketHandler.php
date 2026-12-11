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

namespace quark\network\mcpe\handler;

use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\DeathInfoPacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\RespawnPacket;
use pocketmine\network\mcpe\protocol\ServerboundLoadingScreenPacket;
use pocketmine\network\mcpe\protocol\types\hud\LoadingScreenType;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\VirtualContainerClosePacket;
use quark\lang\Translatable;
use quark\network\mcpe\InventoryManager;
use quark\network\mcpe\NetworkSession;
use quark\network\PacketHandlingException;
use quark\player\Player;
use function count;

#[SilentDiscard(NetworkStackLatencyPacket::class, comment: "A probe reply may arrive after death")]
class DeathPacketHandler extends PacketHandler{
	public function __construct(
		private Player $player,
		private NetworkSession $session,
		private InventoryManager $inventoryManager,
		private Translatable|string $deathMessage
	){}

	public function setUp() : void{
		$this->session->sendDataPacket(RespawnPacket::create(
			$this->player->getOffsetPosition($this->player->getSpawn()),
			RespawnPacket::SEARCHING_FOR_SPAWN,
			$this->player->getId()
		));

		/** @var string[] $parameters */
		$parameters = [];
		if($this->deathMessage instanceof Translatable){
			$language = $this->player->getLanguage();
			if(!$this->player->getServer()->isLanguageForced()){
				[$message, $parameters] = $this->session->prepareClientTranslatableMessage($this->deathMessage);
			}else{
				$message = $language->translate($this->deathMessage);
			}
		}else{
			$message = $this->deathMessage;
		}
		$this->session->sendDataPacket(DeathInfoPacket::create($message, $parameters));
	}

	public function handlePlayerAction(PlayerActionPacket $packet) : bool{
		if($packet->action === PlayerAction::RESPAWN){
			$this->player->respawn();
			return true;
		}

		return false;
	}

	public function handleServerboundLoadingScreen(ServerboundLoadingScreenPacket $packet) : bool{
		if($packet->getLoadingScreenType() === LoadingScreenType::STOP_LOADING_SCREEN){
			$this->session->onLoadingScreenClosed($packet->getLoadingScreenId());
		}
		return true;
	}

	public function handleContainerClose(ContainerClosePacket $packet) : bool{
		if($packet->windowType !== WindowTypes::VIRTUAL_CONTAINER){
			$this->inventoryManager->onClientRemoveWindow($packet->windowId);
		}
		return true;
	}

	public function handleVirtualContainerClose(VirtualContainerClosePacket $packet) : bool{
		$this->inventoryManager->onClientVirtualClose($packet);
		return true;
	}

	public function handleItemStackRequest(ItemStackRequestPacket $packet) : bool{
		if(!$this->inventoryManager->isClosingVirtualWindow()){
			return true;
		}
		$requests = $packet->getRequests();
		if(count($requests) > InGamePacketHandler::MAX_ITEM_STACK_REQUESTS){
			throw PacketHandlingException::limit("Too many requests in ItemStackRequestPacket", count($requests), InGamePacketHandler::MAX_ITEM_STACK_REQUESTS);
		}
		$responses = [];
		foreach($requests as $request){
			$this->inventoryManager->recordStackRequest($request->getRequestId());
			$responses[] = ItemStackResponseBuilder::error($request->getRequestId());
		}
		$this->inventoryManager->sendVirtualStackResponse(ItemStackResponsePacket::create($responses));
		return true;
	}

	public function handlePlayerAuthInput(PlayerAuthInputPacket $packet) : bool{
		$request = $packet->getItemStackRequest();
		if($request !== null && $this->inventoryManager->isClosingVirtualWindow()){
			$this->inventoryManager->recordStackRequest($request->getRequestId());
			$this->inventoryManager->sendVirtualStackResponse(ItemStackResponsePacket::create([ItemStackResponseBuilder::error($request->getRequestId())]));
		}
		return true;
	}

	public function handleRespawn(RespawnPacket $packet) : bool{
		if($packet->respawnState === RespawnPacket::CLIENT_READY_TO_SPAWN){
			$this->session->sendDataPacket(RespawnPacket::create(
				$this->player->getOffsetPosition($this->player->getSpawn()),
				RespawnPacket::READY_TO_SPAWN,
				$this->player->getId()
			));
			return true;
		}
		return false;
	}
}
