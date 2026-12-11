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

use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseCause;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\network\mcpe\convert\TypeConverter;
use quark\player\InventoryWindow;
use quark\player\Player;
use quark\plugin\Plugin;
use function min;
use function spl_object_id;
use function strlen;

final class VirtualInventory extends SimpleInventory{
	/** @var \WeakMap<Plugin, \WeakMap<self, true>>|null */
	private static ?\WeakMap $owned = null;

	/** @var array<int, true> */
	private array $lockedSlots = [];
	/** @var array<int, true> */
	private array $opening = [];
	private bool $editable = false;
	private bool $closingAll = false;
	/** @var array<int, int> */
	private array $slotRevisions = [];
	private int $revision = 0;
	/** @var array<int, ItemStack> */
	private array $networkSlots = [];
	private ?TypeConverter $networkConverter = null;

	/** @phpstan-var (\Closure(VirtualInventoryInteraction) : bool)|null */
	private ?\Closure $interactionCallback = null;
	/** @phpstan-var (\Closure(Player, VirtualContainerCloseCause) : void)|null */
	private ?\Closure $closeCallback = null;

	private function __construct(int $size, private string $title, private ?Plugin $owner){
		if($size < 1 || $size > 54){
			throw new \InvalidArgumentException("Virtual inventory size must be between 1 and 54");
		}
		self::validateTitle($title);
		parent::__construct($size);
		if($owner !== null){
			if(!$owner->isEnabled()){
				throw new \InvalidArgumentException("Virtual inventory owner must be enabled");
			}
			self::$owned ??= new \WeakMap();
			$inventories = self::$owned[$owner] ?? null;
			if($inventories === null){
				/** @var \WeakMap<self, true> $inventories */
				$inventories = new \WeakMap();
				self::$owned[$owner] = $inventories;
			}
			$inventories[$this] = true;
		}
	}

	public static function create(int $size, string $title, ?Plugin $owner = null) : self{
		return new self($size, $title, $owner);
	}

	private static function validateTitle(string $title) : void{
		if(strlen($title) > 256){
			throw new \InvalidArgumentException("Virtual inventory title exceeds 256 bytes");
		}
	}

	public function open(Player $player, ?string $title = null) : bool{
		$title ??= $this->title;
		self::validateTitle($title);
		$id = spl_object_id($player);
		if(isset($this->opening[$id]) || !$this->canOpenWindow() || !$player->isConnected()){
			return false;
		}

		$window = $this->windows[$id] ?? null;
		if($window instanceof VirtualInventoryWindow && !$window->isClosing() && $window->getTitle() === $title){
			return true;
		}
		$this->opening[$id] = true;
		try{
			return $player->setCurrentWindow(new VirtualInventoryWindow($player, $this, $title));
		}finally{
			unset($this->opening[$id]);
		}
	}

	public function close(Player $player) : void{
		$window = $this->windows[spl_object_id($player)] ?? null;
		if($window !== null && $player->getCurrentWindow() === $window){
			$player->removeCurrentWindow();
		}
	}

	public function closeAll() : void{
		if($this->closingAll){
			return;
		}
		$this->closingAll = true;
		try{
			$failure = null;
			foreach($this->windows as $window){
				try{
					$this->close($window->getViewer());
				}catch(\Throwable $e){
					$failure ??= $e;
				}
			}
			if($failure !== null){
				throw $failure;
			}
		}finally{
			$this->closingAll = false;
		}
	}

	public function removeAllWindows() : void{
		$this->closeAll();
	}

	public function onOpen(InventoryWindow $window) : void{
		$this->windows[spl_object_id($window->getViewer())] = $window;
	}

	public function onClose(InventoryWindow $window) : void{
		$id = spl_object_id($window->getViewer());
		if(($this->windows[$id] ?? null) === $window){
			unset($this->windows[$id]);
			if($this->windows === []){
				$this->networkSlots = [];
				$this->networkConverter = null;
			}
		}
	}

	/** @internal */
	public function canOpenWindow() : bool{
		return !$this->closingAll && ($this->owner === null || $this->owner->isEnabled());
	}

	/** @internal */
	public static function closeOwnedBy(Plugin $owner) : void{
		$inventories = self::$owned[$owner] ?? null;
		if($inventories === null){
			return;
		}
		foreach($inventories as $inventory => $_){
			try{
				$inventory->closeAll();
			}catch(\Throwable $e){
				$owner->getLogger()->logException($e);
			}
		}
	}

	public function setEditable(bool $editable = true) : void{
		$this->editable = $editable;
	}

	public function setSlotLocked(int $slot, bool $locked = true) : void{
		$this->checkSlot($slot);
		if($locked){
			$this->lockedSlots[$slot] = true;
		}else{
			unset($this->lockedSlots[$slot]);
		}
	}

	/** @internal */
	public function canEditSlot(Player $player, int $slot) : bool{
		return $this->editable && !isset($this->lockedSlots[$slot]) && !$player->isSpectator() &&
			($this->owner === null || $this->owner->isEnabled());
	}

	/**
	 * Run once for a validated stack request that changes this inventory. Return true to permit edits in editable
	 * mode. Read-only or locked slots reject the request regardless of the callback result.
	 *
	 * @phpstan-param (\Closure(VirtualInventoryInteraction) : bool)|null $callback
	 */
	public function setInteractionCallback(?\Closure $callback) : void{
		$this->interactionCallback = $callback;
	}

	/** @internal */
	public function hasInteractionCallback() : bool{
		return $this->interactionCallback !== null;
	}

	/** @phpstan-param (\Closure(Player, VirtualContainerCloseCause) : void)|null $callback */
	public function setCloseCallback(?\Closure $callback) : void{
		$this->closeCallback = $callback;
	}

	/** @internal */
	public function handleInteraction(VirtualInventoryInteraction $interaction) : bool{
		if($this->owner !== null && !$this->owner->isEnabled()){
			return false;
		}
		try{
			return $this->interactionCallback === null || ($this->interactionCallback)($interaction);
		}catch(\Throwable $e){
			$interaction->getPlayer()->getNetworkSession()->getLogger()->logException($e);
			return false;
		}
	}

	/** @internal */
	public function notifyClose(Player $player, VirtualContainerCloseCause $cause) : void{
		if($this->closeCallback !== null && ($this->owner === null || $this->owner->isEnabled())){
			try{
				($this->closeCallback)($player, $cause);
			}catch(\Throwable $e){
				$player->getNetworkSession()->getLogger()->logException($e);
			}
		}
	}

	private function checkSlot(int $slot) : void{
		if(!$this->slotExists($slot)){
			throw new \OutOfBoundsException("Virtual inventory slot $slot does not exist");
		}
	}

	public function setItem(int $index, Item $item) : void{
		$this->checkSlot($index);
		$this->checkStack($item);
		$old = $this->slots[$index];
		if($old === null ? !$item->isNull() : !$old->equalsExact($item)){
			parent::setItem($index, $item);
		}
	}

	protected function internalSetItem(int $index, Item $item) : void{
		$this->writeSlot($index, $item->isNull() ? null : $item);
	}

	private function writeSlot(int $slot, ?Item $item) : void{
		$this->slots[$slot] = $item;
		$this->slotRevisions[$slot] = ++$this->revision;
		unset($this->networkSlots[$slot]);
	}

	/** @internal */
	public function getSlotRevision(int $slot) : int{
		return $this->slotRevisions[$slot] ?? 0;
	}

	/** @internal */
	public function getRevision() : int{
		return $this->revision;
	}

	/** @internal */
	public function getNetworkStack(int $slot, TypeConverter $converter) : ItemStack{
		$item = $this->slots[$slot];
		if($item === null){
			static $empty = null;
			return $empty ??= ItemStack::null();
		}
		$this->networkConverter ??= $converter;
		if($this->networkConverter !== $converter){
			return $converter->coreItemStackToNet(clone $item);
		}
		return $this->networkSlots[$slot] ??= $converter->coreItemStackToNet(clone $item);
	}

	/** @param array<int, Item> $items */
	public function setContents(array $items) : void{
		for($slot = 0, $size = $this->getSize(); $slot < $size; ++$slot){
			if(!isset($items[$slot]) && $this->slots[$slot] !== null){
				$items[$slot] = VanillaItems::AIR();
			}
		}
		$this->setItems($items);
	}

	/**
	 * Changes only the supplied slots. All slots are updated before listeners run.
	 *
	 * @param array<int, Item> $items
	 */
	public function setItems(array $items) : void{
		$changes = [];
		foreach($items as $slot => $item){
			$this->checkSlot($slot);
			$this->checkStack($item);
			$old = $this->slots[$slot];
			if($old === null ? !$item->isNull() : !$old->equalsExact($item)){
				$changes[$slot] = [$old, $item->isNull() ? null : clone $item];
			}
		}

		foreach($changes as $slot => [, $item]){
			$this->writeSlot($slot, $item);
		}
		$failure = null;
		foreach($changes as $slot => [$old]){
			$this->notifySlotListeners($slot, $old ?? VanillaItems::AIR(), $failure);
		}
		if($failure !== null){
			throw $failure;
		}
	}

	protected function onSlotChange(int $index, Item $before) : void{
		$failure = null;
		$this->notifySlotListeners($index, $before, $failure);
		if($failure !== null){
			throw $failure;
		}
	}

	private function notifySlotListeners(int $slot, Item $old, ?\Throwable &$failure) : void{
		foreach($this->listeners as $listener){
			if($this->listeners->contains($listener)){
				try{
					$listener->onSlotChange($this, $slot, $old);
				}catch(\Throwable $e){
					$failure ??= $e;
				}
			}
		}
	}

	private function checkStack(Item $item) : void{
		if($item->getCount() > min($item->getMaxStackSize(), $this->getMaxStackSize())){
			throw new \InvalidArgumentException("Item exceeds the virtual inventory's stack limit");
		}
	}
}
