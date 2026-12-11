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

namespace quark\inventory\transaction;

use quark\event\inventory\InventoryTransactionEvent;
use quark\inventory\CombinedInventoryProxy;
use quark\inventory\transaction\action\InventoryAction;
use quark\inventory\transaction\action\SlotChangeAction;
use quark\inventory\VirtualInventory;
use quark\inventory\VirtualInventoryWindow;
use quark\item\Item;
use quark\player\InventoryWindow;
use quark\player\Player;
use quark\utils\Utils;
use function array_values;
use function assert;
use function count;
use function get_class;
use function min;
use function spl_object_hash;
use function spl_object_id;

/**
 * This is the basic type for an inventory transaction. This is used for moving items between inventories, dropping
 * items and more. It allows transactions with multiple inputs and outputs.
 *
 * Validation **does not** depend on ordering. This means that the actions can appear in any order and still be valid.
 * The only validity requirement for this transaction type is that the balance of items must add up to zero. This means:
 * - No new outputs without matching input amounts
 * - No inputs without matching output amounts
 * - No userdata changes (item state, NBT, etc)
 *
 * A transaction is composed of "actions", which are pairs of inputs and outputs which target a specific itemstack in
 * a specific location. There are multiple types of inventory actions which might be involved in a transaction.
 *
 * @see InventoryAction
 */
class InventoryTransaction{
	protected bool $hasExecuted = false;
	private bool $executing = false;

	/**
	 * @var InventoryWindow[]
	 * @phpstan-var array<int, InventoryWindow>
	 */
	protected array $inventoryWindows = [];

	/**
	 * @var InventoryAction[]
	 * @phpstan-var array<int, InventoryAction>
	 */
	protected array $actions = [];

	/**
	 * @param InventoryAction[] $actions
	 */
	public function __construct(
		protected Player $source,
		array $actions = []
	){
		foreach($actions as $action){
			$this->addAction($action);
		}
	}

	public function getSource() : Player{
		return $this->source;
	}

	/**
	 * Returns the windows of every inventory changed by this transaction. Check the window type to find out what kind
	 * of inventory it is, e.g. PlayerInventoryWindow or BlockInventoryWindow.
	 *
	 * @return InventoryWindow[]
	 * @phpstan-return array<int, InventoryWindow>
	 */
	public function getInventoryWindows() : array{
		return $this->inventoryWindows;
	}

	/**
	 * Returns a set of actions involved in this transaction.
	 *
	 * Note: This system is designed to care only about item balances. While you can usually assume that the actions
	 * are provided in the correct order, it will still successfully complete transactions whose actions are provided in
	 * the "wrong" order, as long as the transaction balances.
	 * For example, you may see that an action setting a slot to a particular item may appear before the action that
	 * removes that item from its original slot. While unintuitive, this is still valid.
	 *
	 * @return InventoryAction[]
	 * @phpstan-return array<int, InventoryAction>
	 */
	public function getActions() : array{
		return $this->actions;
	}

	public function addAction(InventoryAction $action) : void{
		if(!isset($this->actions[$hash = spl_object_id($action)])){
			$this->actions[$hash] = $action;
			$action->onAddToTransaction($this);
			if($action instanceof SlotChangeAction){
				$window = $action->getInventoryWindow();
				$this->inventoryWindows[spl_object_id($window)] = $window;
			}
		}else{
			throw new \InvalidArgumentException("Tried to add the same action to a transaction twice");
		}
	}

	/**
	 * @param Item[] $needItems
	 * @param Item[] $haveItems
	 * @phpstan-param-out list<Item> $needItems
	 * @phpstan-param-out list<Item> $haveItems
	 *
	 * @throws TransactionValidationException
	 */
	protected function matchItems(array &$needItems, array &$haveItems) : void{
		$needItems = [];
		$haveItems = [];
		foreach($this->actions as $key => $action){
			$targetItem = $action->getTargetItem();
			if(!$targetItem->isNull()){
				$needItems[] = $targetItem;
			}

			try{
				$action->validate($this->source);
			}catch(TransactionValidationException $e){
				throw new TransactionValidationException(get_class($action) . "#" . spl_object_id($action) . ": " . $e->getMessage(), 0, $e);
			}

			$sourceItem = $action->getSourceItem();
			if(!$sourceItem->isNull()){
				$haveItems[] = $sourceItem;
			}
		}

		foreach($needItems as $i => $needItem){
			foreach($haveItems as $j => $haveItem){
				if($needItem->canStackWith($haveItem)){
					$amount = min($needItem->getCount(), $haveItem->getCount());
					$needItem->setCount($needItem->getCount() - $amount);
					$haveItem->setCount($haveItem->getCount() - $amount);
					if($haveItem->getCount() === 0){
						unset($haveItems[$j]);
					}
					if($needItem->getCount() === 0){
						unset($needItems[$i]);
						break;
					}
				}
			}
		}
		$needItems = array_values($needItems);
		$haveItems = array_values($haveItems);
	}

	/**
	 * Iterates over SlotChangeActions in this transaction and compacts any which refer to the same slot in the same
	 * inventory so they can be correctly handled.
	 *
	 * Under normal circumstances, the same slot would never be changed more than once in a single transaction. However,
	 * due to the way things like the crafting grid are "implemented" in MCPE 1.2 (a.k.a. hacked-in), we may get
	 * multiple slot changes referring to the same slot in a single transaction. These multiples are not even guaranteed
	 * to be in the correct order (slot splitting in the crafting grid for example, causes the actions to be sent in the
	 * wrong order), so this method also tries to chain them into order.
	 */
	protected function squashDuplicateSlotChanges() : void{
		$slotChanges = [];
		$windows = [];
		$slots = [];

		foreach($this->actions as $key => $action){
			if($action instanceof SlotChangeAction){
				//key by the storage, not the window, so two windows on one inventory can't each change the same slot
				$slotChanges[$h = (spl_object_hash($action->getInventory()) . "@" . $action->getSlot())][] = $action;
				$windows[$h] ??= $action->getInventoryWindow();
				$slots[$h] = $action->getSlot();
			}
		}

		foreach(Utils::stringifyKeys($slotChanges) as $hash => $list){
			if(count($list) === 1){ //No need to compact slot changes if there is only one on this slot
				continue;
			}

			$window = $windows[$hash];
			$inventory = $window->getInventory();
			$slot = $slots[$hash];
			if(!$inventory->slotExists($slot)){ //this can get hit for crafting tables because the validation happens after this compaction
				throw new TransactionValidationException("Slot $slot does not exist in inventory " . get_class($inventory));
			}
			$sourceItem = $inventory->getItem($slot);

			$targetItem = $this->findResultItem($sourceItem, $list);
			if($targetItem === null){
				throw new TransactionValidationException("Failed to compact " . count($list) . " duplicate actions");
			}

			foreach($list as $action){
				unset($this->actions[spl_object_id($action)]);
			}

			if(!$targetItem->equalsExact($sourceItem)){
				//sometimes we get actions on the crafting grid whose source and target items are the same, so dump them
				$this->addAction(new SlotChangeAction($window, $slot, $sourceItem, $targetItem));
			}
		}
	}

	/**
	 * @param SlotChangeAction[] $possibleActions
	 * @phpstan-param array<int, SlotChangeAction> $possibleActions
	 */
	protected function findResultItem(Item $needOrigin, array $possibleActions) : ?Item{
		assert(count($possibleActions) > 0);

		$candidate = null;
		$newList = $possibleActions;
		foreach($possibleActions as $i => $action){
			if($action->getSourceItem()->equalsExact($needOrigin)){
				if($candidate !== null){
					/*
					 * we found multiple possible actions that match the origin action
					 * this means that there are multiple ways that this chain could play out
					 * if we cared so much about this, we could build all the possible chains in parallel and see which
					 * variation managed to complete the chain, but this has an extremely high complexity which is not
					 * worth the trouble for this scenario (we don't usually expect to see chains longer than a couple
					 * of actions in here anyway), and might still result in multiple possible results.
					 */
					return null;
				}
				$candidate = $action;
				unset($newList[$i]);
			}
		}
		if($candidate === null){
			//chaining is not possible with this origin, none of the actions are valid
			return null;
		}

		if(count($newList) === 0){
			return $candidate->getTargetItem();
		}
		return $this->findResultItem($candidate->getTargetItem(), $newList);
	}

	/**
	 * Verifies that the transaction can execute.
	 *
	 * @throws TransactionValidationException
	 */
	public function validate() : void{
		$this->squashDuplicateSlotChanges();

		$haveItems = [];
		$needItems = [];
		$this->matchItems($needItems, $haveItems);
		if(count($this->actions) === 0){
			throw new TransactionValidationException("Inventory transaction must have at least one action to be executable");
		}

		if(count($haveItems) > 0){
			throw new TransactionValidationException("Transaction does not balance (tried to destroy some items)");
		}
		if(count($needItems) > 0){
			throw new TransactionValidationException("Transaction does not balance (tried to create some items)");
		}
	}

	protected function callExecuteEvent() : bool{
		$ev = new InventoryTransactionEvent($this);
		$ev->call();
		return !$ev->isCancelled();
	}

	/**
	 * Executes the group of actions, returning whether the transaction executed successfully or not.
	 *
	 * @throws TransactionException
	 */
	public function execute() : void{
		if($this->hasExecuted() || $this->executing){
			throw new TransactionValidationException("Transaction is already executing or has been executed");
		}

		$this->executing = true;
		try{
			$this->executeOnce();
		}finally{
			$this->executing = false;
		}
	}

	private function executeOnce() : void{
		$this->validate();

		if(!$this->callExecuteEvent()){
			throw new TransactionCancelledException("Transaction event cancelled");
		}

		$this->squashDuplicateSlotChanges();
		$preparedActions = $this->actions;
		foreach($preparedActions as $action){
			if(!$action->onPreExecute($this->source)){
				throw new TransactionCancelledException("One of the actions in this transaction was cancelled");
			}
		}

		$this->validate();
		if($preparedActions !== $this->actions){
			throw new TransactionValidationException("Actions changed during transaction preparation");
		}

		$inventories = [];
		$virtual = false;
		foreach($this->actions as $action){
			if($action instanceof SlotChangeAction){
				$inventory = $action->getInventory();
				if($inventory instanceof CombinedInventoryProxy){
					$inventory = $inventory->getBackingInventory($action->getSlot(), $localSlot);
				}
				if($inventory instanceof VirtualInventory){
					$virtual = true;
					$window = $action->getInventoryWindow();
					if(!$window instanceof VirtualInventoryWindow || $window->isClosing() ||
						!$inventory->canEditSlot($this->source, $action->getSlot())){
						throw new TransactionValidationException("The virtual inventory slot cannot be edited");
					}
				}
				$id = spl_object_id($inventory);
				$inventories[$id] ??= [$inventory, $inventory->getListeners()->toArray()];
			}
		}
		if($virtual){
			// A slot validator can call plugin code. Recheck original items after the last validator returns.
			foreach($this->actions as $action){
				if($action instanceof SlotChangeAction){
					$action->validateSource($this->source);
					$action->validateStackLimits();
				}
			}
		}
		foreach($inventories as [$inventory, $listeners]){
			$inventory->getListeners()->clear();
		}
		try{
			foreach($this->actions as $action){
				if($action instanceof SlotChangeAction){
					$action->execute($this->source);
				}
			}
		}finally{
			foreach($inventories as [$inventory, $listeners]){
				$inventory->getListeners()->add(...$listeners);
			}
		}

		$this->hasExecuted = true;
		$failure = null;
		try{
			$this->onExecuteSuccess();
		}catch(\Throwable $e){
			$failure = $e;
		}
		foreach($this->actions as $action){
			if(!$action instanceof SlotChangeAction){
				try{
					$action->execute($this->source);
				}catch(\Throwable $e){
					$failure ??= $e;
				}
			}
		}
		$this->notifySlotChanges($failure);
	}

	private function notifySlotChanges(?\Throwable $failure) : void{
		foreach($this->actions as $action){
			if($action instanceof SlotChangeAction){
				$inventory = $action->getInventory();
				$slot = $action->getSlot();
				if($inventory instanceof CombinedInventoryProxy){
					$inventory = $inventory->getBackingInventory($slot, $slot);
				}
				$oldItem = $action->getSourceItem();
				foreach($inventory->getListeners() as $listener){
					if($inventory->getListeners()->contains($listener)){
						try{
							$listener->onSlotChange($inventory, $slot, $oldItem);
						}catch(\Throwable $e){
							$failure ??= $e;
						}
					}
				}
			}
		}
		if($failure !== null){
			throw $failure;
		}
	}

	protected function onExecuteSuccess() : void{

	}

	public function hasExecuted() : bool{
		return $this->hasExecuted;
	}
}
