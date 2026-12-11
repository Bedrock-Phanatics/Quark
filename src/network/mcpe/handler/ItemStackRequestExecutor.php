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

use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingConsumeInputStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftingCreateSpecificResultStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeAutoStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CraftRecipeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\CreativeCreateStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\DeprecatedCraftingResultsStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\DestroyStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\DropStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\MineBlockStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\SwapStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\network\mcpe\protocol\types\inventory\UIInventorySlotOffset;
use quark\block\inventory\window\CraftingTableInventoryWindow;
use quark\block\inventory\window\EnchantingTableInventoryWindow;
use quark\crafting\ShapedRecipe;
use quark\crafting\ShapelessRecipe;
use quark\crafting\ShapelessRecipeType;
use quark\inventory\Hotbar;
use quark\inventory\Inventory;
use quark\inventory\transaction\action\CreateItemAction;
use quark\inventory\transaction\action\DestroyItemAction;
use quark\inventory\transaction\action\DropItemAction;
use quark\inventory\transaction\CraftingTransaction;
use quark\inventory\transaction\EnchantingTransaction;
use quark\inventory\transaction\InventoryTransaction;
use quark\inventory\transaction\SlotChangeActionBuilder;
use quark\inventory\transaction\TransactionBuilder;
use quark\inventory\VirtualInventoryInteraction;
use quark\inventory\VirtualInventoryWindow;
use quark\item\Durable;
use quark\item\Item;
use quark\network\mcpe\cache\CraftingDataCache;
use quark\network\mcpe\InventoryManager;
use quark\network\mcpe\ItemStackInfo;
use quark\player\InventoryWindow;
use quark\player\Player;
use quark\player\PlayerInventoryType;
use quark\utils\AssumptionFailedError;
use quark\utils\Utils;
use function array_key_first;
use function array_keys;
use function count;
use function get_class;
use function min;
use function spl_object_id;

class ItemStackRequestExecutor{
	private TransactionBuilder $builder;

	/** @var ItemStackRequestSlotInfo[] */
	private array $requestSlotInfos = [];

	private ?InventoryTransaction $specialTransaction = null;

	/** @var Item[] */
	private array $craftingResults = [];

	private ?Item $nextCreatedItem = null;
	private bool $createdItemFromCreativeInventory = false;
	private int $createdItemsTakenCount = 0;

	/** @var array<int, array<int, array{InventoryWindow, ItemStackInfo}>> */
	private array $observedSlots = [];
	/** @var array<int, array<int, true>> */
	private array $writtenSlots = [];
	private bool $closedVirtualReference = false;

	public function __construct(
		private Player $player,
		private InventoryManager $inventoryManager,
		private ItemStackRequest $request,
		private ?VirtualInventoryWindow $virtualWindow = null
	){
		$this->builder = new TransactionBuilder();
	}

	protected function prettyInventoryAndSlot(Inventory|InventoryWindow $inventory, int $slot) : string{
		if($inventory instanceof SlotChangeActionBuilder){
			$inventory = $inventory->getInventoryWindow();
		}
		if($inventory instanceof InventoryWindow){
			$inventory = $inventory->getInventory();
		}
		return get_class($inventory) . "#" . spl_object_id($inventory) . ", slot: $slot";
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	private function matchItemStack(Inventory $inventory, int $slotId, int $clientItemStackId, ?ItemStackInfo $info = null) : void{
		$info ??= $this->inventoryManager->getItemStackInfo($inventory, $slotId);
		if($info === null){
			throw new AssumptionFailedError("The inventory is tracked and the slot is valid, so this should not be null");
		}

		if(!($clientItemStackId < 0 ? $info->getRequestId() === $clientItemStackId : $info->getStackId() === $clientItemStackId)){
			throw new ItemStackRequestProcessException(
				$this->prettyInventoryAndSlot($inventory, $slotId) . ": " .
				"Mismatched expected itemstack, " .
				"client expected: $clientItemStackId, server actual: " . $info->getStackId() . ", last modified by request: " . ($info->getRequestId() ?? "none")
			);
		}
	}

	/**
	 * @phpstan-return array{SlotChangeActionBuilder, int}
	 *
	 * @throws ItemStackRequestProcessException
	 */
	protected function getBuilderInventoryAndSlot(ItemStackRequestSlotInfo $info) : array{
		$container = $info->getContainerName();
		$containerId = $container->getContainerId();
		$slotId = $info->getSlotId();
		if($containerId === ContainerUIIds::VIRTUAL_CONTAINER && $this->virtualWindow === null){
			$this->closedVirtualReference = true;
			throw new ItemStackRequestProcessException("Virtual inventory session is closed");
		}
		if($this->virtualWindow !== null && ($container->getDynamicId() !== null || !match($containerId){
			ContainerUIIds::VIRTUAL_CONTAINER, ContainerUIIds::INVENTORY, ContainerUIIds::COMBINED_HOTBAR_AND_INVENTORY => true,
			ContainerUIIds::HOTBAR => $slotId < Hotbar::SIZE,
			ContainerUIIds::CURSOR => $slotId === UIInventorySlotOffset::CURSOR,
			default => false
		})){
			throw new ItemStackRequestProcessException("Invalid inventory container or slot for a virtual window");
		}
		$windowAndSlot = $this->inventoryManager->locateStackRequestSlot($containerId, $slotId);
		if($windowAndSlot === null){
			throw new ItemStackRequestProcessException("No open inventory matches container UI ID: " . $info->getContainerName()->getContainerId() . ", slot ID: " . $info->getSlotId());
		}
		[$window, $slot] = $windowAndSlot;
		$inventory = $window->getInventory();

		if($this->virtualWindow !== null){
			$windowKey = spl_object_id($window);
			$stack = $this->inventoryManager->getItemStackInfo($inventory, $slot);
			if($stack === null){
				$this->inventoryManager->reconcileStackRequestSlot($window, $slot);
				throw new ItemStackRequestProcessException("Slot has no current authoritative stack ID");
			}
			$this->observedSlots[$windowKey][$slot] ??= [$window, $stack];
			$written = isset($this->writtenSlots[$windowKey][$slot]);
			if($info->getStackId() === $this->request->getRequestId()){
				if(!$written){
					throw new ItemStackRequestProcessException("Current request ID refers to an untouched slot");
				}
			}elseif($written){
				$builder = $this->builder->getActionBuilder($window);
				$current = $builder->getItem($slot);
				if(!$current->isNull() || $info->getStackId() !== 0){
					if(!$current->canStackWith($inventory->getItem($slot))){
						throw new ItemStackRequestProcessException("Original stack ID refers to a replaced stack");
					}
					$this->matchItemStack($inventory, $slot, $info->getStackId(), $stack);
				}
			}else{
				$this->matchItemStack($inventory, $slot, $info->getStackId(), $stack);
			}
		}elseif($info->getStackId() !== $this->request->getRequestId()){ //the itemstack may have been modified by the current request
			$this->matchItemStack($inventory, $slot, $info->getStackId());
		}

		return [$builder ?? $this->builder->getActionBuilder($window), $slot];
	}

	private function writeSlot(SlotChangeActionBuilder $builder, int $slot, Item $item) : void{
		if($this->virtualWindow !== null){
			$window = $builder->getInventoryWindow();
			if($item->getCount() > min($item->getMaxStackSize(), $window->getInventory()->getMaxStackSize())){
				throw new ItemStackRequestProcessException("Intermediate stack exceeds the slot's stack limit");
			}
			$this->writtenSlots[spl_object_id($window)][$slot] = true;
		}
		$builder->setItem($slot, $item);
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	protected function transferItems(ItemStackRequestSlotInfo $source, ItemStackRequestSlotInfo $destination, int $count) : void{
		$removed = $this->removeItemFromSlot($source, $count);
		$this->addItemToSlot($destination, $removed, $count);
	}

	/**
	 * Deducts items from an inventory slot, returning a stack containing the removed items.
	 * @throws ItemStackRequestProcessException
	 */
	protected function removeItemFromSlot(ItemStackRequestSlotInfo $slotInfo, int $count) : Item{
		if($this->virtualWindow === null && $slotInfo->getContainerName()->getContainerId() === ContainerUIIds::CREATED_OUTPUT && $slotInfo->getSlotId() === UIInventorySlotOffset::CREATED_ITEM_OUTPUT){
			//special case for the "created item" output slot
			//TODO: do we need to send a response for this slot info?
			return $this->takeCreatedItem($count);
		}
		$this->requestSlotInfos[] = $slotInfo;
		[$inventory, $slot] = $this->getBuilderInventoryAndSlot($slotInfo);
		if($count < 1){
			//this should be impossible at the protocol level, but in case of buggy core code this will prevent exploits
			throw new ItemStackRequestProcessException($this->prettyInventoryAndSlot($inventory, $slot) . ": Cannot take less than 1 items from a stack");
		}

		$existingItem = $inventory->getItem($slot);
		if($existingItem->getCount() < $count){
			throw new ItemStackRequestProcessException($this->prettyInventoryAndSlot($inventory, $slot) . ": Cannot take $count items from a stack of " . $existingItem->getCount());
		}

		$removed = $existingItem->pop($count);
		$this->writeSlot($inventory, $slot, $existingItem);

		return $removed;
	}

	/**
	 * Adds items to the target slot, if they are stackable.
	 * @throws ItemStackRequestProcessException
	 */
	protected function addItemToSlot(ItemStackRequestSlotInfo $slotInfo, Item $item, int $count) : void{
		$this->requestSlotInfos[] = $slotInfo;
		[$inventory, $slot] = $this->getBuilderInventoryAndSlot($slotInfo);
		if($count < 1){
			//this should be impossible at the protocol level, but in case of buggy core code this will prevent exploits
			throw new ItemStackRequestProcessException($this->prettyInventoryAndSlot($inventory, $slot) . ": Cannot take less than 1 items from a stack");
		}

		$existingItem = $inventory->getItem($slot);
		if(!$existingItem->isNull() && !$existingItem->canStackWith($item)){
			throw new ItemStackRequestProcessException($this->prettyInventoryAndSlot($inventory, $slot) . ": Can only add items to an empty slot, or a slot containing the same item");
		}

		//we can't use the existing item here; it may be an empty stack
		$newItem = clone $item;
		$newItem->setCount($existingItem->getCount() + $count);
		$this->writeSlot($inventory, $slot, $newItem);
	}

	protected function dropItem(Item $item, int $count) : void{
		if($count < 1){
			throw new ItemStackRequestProcessException("Cannot drop less than 1 of an item");
		}
		$this->builder->addAction(new DropItemAction((clone $item)->setCount($count)));
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	protected function setNextCreatedItem(?Item $item, bool $creative = false) : void{
		if($item !== null && $item->isNull()){
			$item = null;
		}
		if($this->nextCreatedItem !== null){
			//while this is more complicated than simply adding the action when the item is taken, this ensures that
			//plugins can tell the difference between 1 item that got split into 2 slots, vs 2 separate items.
			if($this->createdItemFromCreativeInventory && $this->createdItemsTakenCount > 0){
				$this->nextCreatedItem->setCount($this->createdItemsTakenCount);
				$this->builder->addAction(new CreateItemAction($this->nextCreatedItem));
			}elseif($this->createdItemsTakenCount < $this->nextCreatedItem->getCount()){
				throw new ItemStackRequestProcessException("Not all of the previous created item was taken");
			}
		}
		$this->nextCreatedItem = $item;
		$this->createdItemFromCreativeInventory = $creative;
		$this->createdItemsTakenCount = 0;
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	protected function beginCrafting(int $recipeId, int $repetitions) : void{
		if($this->specialTransaction !== null){
			throw new ItemStackRequestProcessException("Another special transaction is already in progress");
		}
		if($repetitions < 1){
			throw new ItemStackRequestProcessException("Cannot craft a recipe less than 1 time");
		}
		if($repetitions > 256){
			//TODO: we can probably lower this limit to 64, but I'm unsure if there are cases where the client may
			//request more than 64 repetitions of a recipe.
			//It's already hard-limited to 256 repetitions in the protocol, so this is just a sanity check.
			throw new ItemStackRequestProcessException("Cannot craft a recipe more than 256 times");
		}
		$currentWindow = $this->player->getCurrentWindow();
		if($currentWindow !== null && !$currentWindow instanceof CraftingTableInventoryWindow){
			throw new ItemStackRequestProcessException("Crafting recipes cannot be used while another workstation is open");
		}
		$craftingGrid = $currentWindow?->getCraftingGrid() ?? $this->player->getCraftingGrid();

		$craftingManager = $this->player->getServer()->getCraftingManager();
		$recipeIndex = $recipeId - CraftingDataCache::RECIPE_ID_OFFSET;
		$recipe = $craftingManager->getCraftingRecipeFromIndex($recipeIndex);
		if($recipe === null){
			throw new ItemStackRequestProcessException("No such crafting recipe index: $recipeIndex");
		}
		//stonecutter and cartography recipes share the index but must not be crafted in a crafting grid
		if($recipe instanceof ShapelessRecipe && $recipe->getType() !== ShapelessRecipeType::CRAFTING){
			throw new ItemStackRequestProcessException("Recipe index $recipeIndex is not a crafting grid recipe");
		}
		$gridWidth = $craftingGrid->getGridWidth();
		if(
			count($recipe->getIngredientList()) > $gridWidth ** 2 ||
			($recipe instanceof ShapedRecipe && ($recipe->getWidth() > $gridWidth || $recipe->getHeight() > $gridWidth))
		){
			throw new ItemStackRequestProcessException("Recipe does not fit in the active {$gridWidth}x{$gridWidth} crafting grid");
		}

		$this->specialTransaction = new CraftingTransaction($this->player, $craftingManager, [], $recipe, $repetitions, $craftingGrid);

		$craftingResults = $recipe->getResultsFor($craftingGrid);
		foreach($craftingResults as $k => $craftingResult){
			$craftingResult->setCount($craftingResult->getCount() * $repetitions);
			$this->craftingResults[$k] = $craftingResult;
		}
		if(count($this->craftingResults) === 1){
			//for multi-output recipes, later actions will tell us which result to create and when
			$this->setNextCreatedItem($this->craftingResults[array_key_first($this->craftingResults)]);
		}
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	protected function takeCreatedItem(int $count) : Item{
		if($count < 1){
			//this should be impossible at the protocol level, but in case of buggy core code this will prevent exploits
			throw new ItemStackRequestProcessException("Cannot take less than 1 created item");
		}
		$createdItem = $this->nextCreatedItem;
		if($createdItem === null){
			throw new ItemStackRequestProcessException("No created item is waiting to be taken");
		}

		if(!$this->createdItemFromCreativeInventory){
			$availableCount = $createdItem->getCount() - $this->createdItemsTakenCount;
			if($count > $availableCount){
				throw new ItemStackRequestProcessException("Not enough created items available to be taken (have $availableCount, tried to take $count)");
			}
		}

		$this->createdItemsTakenCount += $count;
		$takenItem = clone $createdItem;
		$takenItem->setCount($count);
		if(!$this->createdItemFromCreativeInventory && $this->createdItemsTakenCount >= $createdItem->getCount()){
			$this->setNextCreatedItem(null);
		}
		return $takenItem;
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	private function assertDoingCrafting() : void{
		if(!$this->specialTransaction instanceof CraftingTransaction && !$this->specialTransaction instanceof EnchantingTransaction){
			if($this->specialTransaction === null){
				throw new ItemStackRequestProcessException("Expected CraftRecipe or CraftRecipeAuto action to precede this action");
			}else{
				throw new ItemStackRequestProcessException("A different special transaction is already in progress");
			}
		}
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	protected function processItemStackRequestAction(ItemStackRequestAction $action) : void{
		if($this->virtualWindow !== null &&
			!($action instanceof TakeStackRequestAction || $action instanceof PlaceStackRequestAction ||
				$action instanceof SwapStackRequestAction || $action instanceof DropStackRequestAction)){
			throw new ItemStackRequestProcessException("Action is unavailable in a virtual inventory");
		}
		if(
			$action instanceof TakeStackRequestAction ||
			$action instanceof PlaceStackRequestAction
		){
			$this->transferItems($action->getSource(), $action->getDestination(), $action->getCount());
		}elseif($action instanceof SwapStackRequestAction){
			$this->requestSlotInfos[] = $action->getSlot1();
			$this->requestSlotInfos[] = $action->getSlot2();

			[$inventory1, $slot1] = $this->getBuilderInventoryAndSlot($action->getSlot1());
			[$inventory2, $slot2] = $this->getBuilderInventoryAndSlot($action->getSlot2());

			$item1 = $inventory1->getItem($slot1);
			$item2 = $inventory2->getItem($slot2);
			$this->writeSlot($inventory1, $slot1, $item2);
			$this->writeSlot($inventory2, $slot2, $item1);
		}elseif($action instanceof DropStackRequestAction){
			//TODO: this action has a "randomly" field, I have no idea what it's used for
			$dropped = $this->removeItemFromSlot($action->getSource(), $action->getCount());
			$this->builder->addAction(new DropItemAction($dropped));

		}elseif($action instanceof DestroyStackRequestAction){
			$destroyed = $this->removeItemFromSlot($action->getSource(), $action->getCount());
			$this->builder->addAction(new DestroyItemAction($destroyed));

		}elseif($action instanceof CreativeCreateStackRequestAction){
			$item = $this->player->getCreativeInventory()->getItem($action->getCreativeItemId() - 1);
			if($item === null){
				throw new ItemStackRequestProcessException("No such creative item index: " . $action->getCreativeItemId());
			}

			$this->setNextCreatedItem($item, true);
		}elseif($action instanceof CraftRecipeStackRequestAction){
			$window = $this->player->getCurrentWindow();
			if($window instanceof EnchantingTableInventoryWindow){
				if($this->specialTransaction !== null){
					throw new ItemStackRequestProcessException("Another special transaction is already in progress");
				}
				if($action->getRepetitions() !== 1){
					throw new ItemStackRequestProcessException("Enchanting operations must have exactly 1 repetition");
				}
				$optionId = $this->inventoryManager->getEnchantingTableOptionIndex($action->getRecipeId());
				if($optionId === null || ($option = $window->getOption($optionId)) === null || ($output = $window->getOutput($optionId)) === null){
					throw new ItemStackRequestProcessException("No such enchanting option");
				}
				$this->specialTransaction = new EnchantingTransaction($this->player, $option, $optionId + 1, $window);
				$this->setNextCreatedItem($output);
			}else{
				$this->beginCrafting($action->getRecipeId(), $action->getRepetitions());
			}
		}elseif($action instanceof CraftRecipeAutoStackRequestAction){
			$this->beginCrafting($action->getRecipeId(), $action->getRepetitions());
		}elseif($action instanceof CraftingConsumeInputStackRequestAction){
			$this->assertDoingCrafting();
			$this->removeItemFromSlot($action->getSource(), $action->getCount()); //output discarded - we allow CraftingTransaction to verify the balance

		}elseif($action instanceof CraftingCreateSpecificResultStackRequestAction){
			$this->assertDoingCrafting();

			$nextResultItem = $this->craftingResults[$action->getResultIndex()] ?? null;
			if($nextResultItem === null){
				throw new ItemStackRequestProcessException("No such crafting result index: " . $action->getResultIndex());
			}
			$this->setNextCreatedItem($nextResultItem);
		}elseif($action instanceof DeprecatedCraftingResultsStackRequestAction){
			//no obvious use
		}elseif($action instanceof MineBlockStackRequestAction){
			$slot = $action->getHotbarSlot();
			$this->requestSlotInfos[] = new ItemStackRequestSlotInfo(new FullContainerName(ContainerUIIds::HOTBAR), $slot, $action->getStackId());
			$usedItem = $this->player->getHotbar()->isHotbarSlot($slot) ? $this->player->getInventory()->getItem($slot) : null;
			$predictedDamage = $action->getPredictedDurability();
			if($usedItem instanceof Durable && $predictedDamage >= 0 && $predictedDamage <= $usedItem->getMaxDurability()){
				$usedItem->setDamage($predictedDamage);
				$this->inventoryManager->addPredictedSlotChange($this->player->getPermanentWindow(PlayerInventoryType::INVENTORY), $slot, $usedItem);
			}
		}else{
			throw new ItemStackRequestProcessException("Unhandled item stack request action");
		}
	}

	/**
	 * @throws ItemStackRequestProcessException
	 */
	public function generateInventoryTransaction() : ?InventoryTransaction{
		foreach(Utils::promoteKeys($this->request->getActions()) as $k => $action){
			try{
				$this->processItemStackRequestAction($action);
			}catch(ItemStackRequestProcessException $e){
				throw new ItemStackRequestProcessException("Error processing action $k (" . get_class($action) . "): " . $e->getMessage(), 0, $e);
			}
		}
		$this->setNextCreatedItem(null);
		$inventoryActions = $this->builder->generateActions();
		if(count($inventoryActions) === 0){
			return null;
		}

		$transaction = $this->specialTransaction ?? new InventoryTransaction($this->player);
		foreach($inventoryActions as $action){
			$transaction->addAction($action);
		}

		return $transaction;
	}

	public function allowVirtualInteraction(?InventoryTransaction $transaction) : bool{
		$window = $this->virtualWindow;
		if($window === null){
			return true;
		}
		$slots = array_keys($this->writtenSlots[spl_object_id($window)] ?? []);
		if($slots === []){
			return $transaction !== null;
		}
		if($transaction === null || !isset($transaction->getInventoryWindows()[spl_object_id($window)])){
			return false;
		}

		$inventory = $window->getInventory();
		$allowed = true;
		foreach($slots as $slot){
			$allowed = $inventory->canEditSlot($this->player, $slot) && $allowed;
		}
		if(!$inventory->hasInteractionCallback()){
			return $allowed;
		}
		$transaction->validate();
		if(!$this->virtualObservationIsCurrent()){
			return false;
		}
		return $inventory->handleInteraction(new VirtualInventoryInteraction($window, $slots, $transaction->getActions())) &&
			$allowed && $this->virtualObservationIsCurrent();
	}

	private function virtualObservationIsCurrent() : bool{
		if($this->inventoryManager->getVirtualWindow() !== $this->virtualWindow){
			return false;
		}
		foreach($this->observedSlots as $slots){
			foreach($slots as $slot => [$window, $stack]){
				if($this->inventoryManager->getItemStackInfo($window->getInventory(), $slot) !== $stack){
					return false;
				}
			}
		}
		return true;
	}

	public function reconcileVirtualRequest() : void{
		foreach($this->observedSlots as $slots){
			foreach($slots as $slot => [$window]){
				$this->inventoryManager->reconcileStackRequestSlot($window, $slot);
			}
		}
	}

	public function hasClosedVirtualReference() : bool{
		return $this->closedVirtualReference;
	}

	public function getItemStackResponseBuilder() : ItemStackResponseBuilder{
		$builder = new ItemStackResponseBuilder($this->request->getRequestId(), $this->inventoryManager);
		foreach($this->requestSlotInfos as $requestInfo){
			$builder->addSlot($requestInfo->getContainerName()->getContainerId(), $requestInfo->getSlotId());
		}

		return $builder;
	}

	public function buildItemStackResponse() : ItemStackResponse{
		return $this->getItemStackResponseBuilder()->build();
	}
}
