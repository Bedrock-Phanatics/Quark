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

namespace quark\inventory;

use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseCause;
use quark\player\InventoryWindow;
use quark\player\Player;

/**
 * @internal
 */
final class VirtualInventoryWindow extends InventoryWindow{
	private ?VirtualContainerCloseCause $closeCause = null;

	public function __construct(Player $viewer, private VirtualInventory $virtualInventory, private string $title){
		parent::__construct($viewer, $virtualInventory);
	}

	public function getInventory() : VirtualInventory{
		return $this->virtualInventory;
	}

	public function getTitle() : string{
		return $this->title;
	}

	public function isClosing() : bool{
		return $this->closeCause !== null;
	}

	public function beginClose(VirtualContainerCloseCause $cause) : bool{
		if($this->closeCause !== null){
			return false;
		}
		$this->closeCause = $cause;
		return true;
	}

	public function notifyClose() : void{
		$this->virtualInventory->notifyClose($this->viewer, $this->closeCause ?? VirtualContainerCloseCause::SERVER_REQUESTED);
	}
}
