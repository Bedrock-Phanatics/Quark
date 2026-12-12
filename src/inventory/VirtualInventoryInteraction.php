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

use quark\inventory\transaction\action\InventoryAction;
use quark\inventory\transaction\action\SlotChangeAction;
use quark\item\Item;
use quark\player\InventoryWindow;
use quark\player\Player;

/**
 * A server-validated proposal available before any items are transferred.
 */
final class VirtualInventoryInteraction{
	/**
	 * @internal
	 * @param list<int>                   $slots
	 * @param array<int, InventoryAction> $actions
	 */
	public function __construct(
		private VirtualInventoryWindow $window,
		private array $slots,
		private array $actions
	){}

	public function getPlayer() : Player{
		return $this->window->getViewer();
	}

	public function getInventory() : VirtualInventory{
		return $this->window->getInventory();
	}

	/** @return list<int> */
	public function getSlots() : array{
		return $this->slots;
	}

	/**
	 * Changes derived from authoritative inventory contents. Each action returns copies of its items.
	 * Includes the player's slots and drops for multi-inventory requests.
	 *
	 * @return list<array{window: ?InventoryWindow, slot: ?int, before: Item, after: Item}>
	 */
	public function getActions() : array{
		$result = [];
		foreach($this->actions as $action){
			$result[] = [
				'window' => $action instanceof SlotChangeAction ? $action->getInventoryWindow() : null,
				'slot' => $action instanceof SlotChangeAction ? $action->getSlot() : null,
				'before' => $action->getSourceItem(),
				'after' => $action->getTargetItem()
			];
		}
		return $result;
	}
}
