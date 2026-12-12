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

namespace quark\inventory\transaction\action;

use quark\inventory\CombinedInventoryProxy;
use quark\inventory\Inventory;
use quark\inventory\SlotValidatedInventory;
use quark\inventory\transaction\TransactionValidationException;
use quark\inventory\VirtualInventory;
use quark\item\Item;
use quark\player\InventoryWindow;
use quark\player\Player;
use quark\player\PlayerInventoryWindow;

/**
 * Represents an action causing a change in an inventory slot.
 */
class SlotChangeAction extends InventoryAction{
	private ?int $virtualSlotRevision;

	public function __construct(
		protected InventoryWindow $inventoryWindow,
		private int $inventorySlot,
		Item $sourceItem,
		Item $targetItem
	){
		parent::__construct($sourceItem, $targetItem);
		$inventory = $inventoryWindow->getInventory();
		$this->virtualSlotRevision = $inventory instanceof VirtualInventory ? $inventory->getSlotRevision($inventorySlot) : null;
	}

	/**
	 * Returns the window the change was made through, which says whose inventory it is and where it was opened from.
	 */
	public function getInventoryWindow() : InventoryWindow{
		return $this->inventoryWindow;
	}

	/**
	 * Returns the inventory involved in this action.
	 */
	public function getInventory() : Inventory{
		return $this->inventoryWindow->getInventory();
	}

	/**
	 * Returns the slot in the inventory which this action modified.
	 */
	public function getSlot() : int{
		return $this->inventorySlot;
	}

	/**
	 * Checks if the item in the inventory at the specified slot is the same as this action's source item.
	 *
	 * @throws TransactionValidationException
	 */
	public function validate(Player $source) : void{
		$this->validateSource($source);
		$this->validateStackLimits();
		$inventory = $this->inventoryWindow->getInventory();
		$this->validateTarget($inventory, $this->inventorySlot);
		if($inventory instanceof CombinedInventoryProxy){
			$backing = $inventory->getBackingInventory($this->inventorySlot, $localSlot);
			$this->validateTarget($backing, $localSlot);
		}
	}

	/** @internal */
	public function validateSource(Player $source) : void{
		if($this->inventoryWindow->getViewer() !== $source){
			throw new TransactionValidationException("Window belongs to another player");
		}
		if($this->inventoryWindow instanceof PlayerInventoryWindow){
			$isOpen = ($source->getPermanentWindows()[$this->inventoryWindow->getType()->name] ?? null) === $this->inventoryWindow;
		}else{
			$isOpen = $source->getCurrentWindow() === $this->inventoryWindow;
		}
		if(!$isOpen){
			throw new TransactionValidationException("Window is no longer open");
		}
		$inventory = $this->inventoryWindow->getInventory();
		if(!$inventory->slotExists($this->inventorySlot)){
			throw new TransactionValidationException("Slot does not exist");
		}
		if($inventory instanceof VirtualInventory && $inventory->getSlotRevision($this->inventorySlot) !== $this->virtualSlotRevision){
			throw new TransactionValidationException("Virtual slot changed after the transaction was assembled");
		}
		if(!$inventory->getItem($this->inventorySlot)->equalsExact($this->sourceItem)){
			throw new TransactionValidationException("Slot does not contain expected original item");
		}
	}

	/** @internal */
	public function validateStackLimits() : void{
		$count = $this->targetItem->getCount();
		if($count > $this->targetItem->getMaxStackSize()){
			throw new TransactionValidationException("Target item exceeds item type max stack size");
		}
		$inventory = $this->getInventory();
		if($count > $inventory->getMaxStackSize() ||
			($inventory instanceof CombinedInventoryProxy && $count > $inventory->getBackingInventory($this->inventorySlot, $localSlot)->getMaxStackSize())){
			throw new TransactionValidationException("Target item exceeds inventory max stack size");
		}
	}

	private function validateTarget(Inventory $inventory, int $slot) : void{
		if($inventory instanceof SlotValidatedInventory && !$this->targetItem->isNull()){
			foreach($inventory->getSlotValidators() as $validator){
				$ret = $validator->validate($inventory, clone $this->targetItem, $slot);
				if($ret !== null){
					throw new TransactionValidationException("Target item is not accepted by the inventory at slot #" . $this->inventorySlot . ": " . $ret->getMessage(), 0, $ret);
				}
			}
		}
	}

	/**
	 * Sets the item into the target inventory.
	 */
	public function execute(Player $source) : void{
		$this->inventoryWindow->getInventory()->setItem($this->inventorySlot, $this->targetItem);
	}
}
