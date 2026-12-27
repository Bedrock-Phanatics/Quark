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

use PHPUnit\Framework\TestCase;
use quark\item\Item;
use quark\item\VanillaItems;

class BaseInventoryTest extends TestCase{

	public function testRemovedListenersDoNotReceiveTheCurrentChange() : void{
		$inventory = new SimpleInventory(1);
		$removed = CallbackInventoryListener::onAnyChange(static function() : void{
			self::fail("Removed listener received an inventory change");
		});
		$inventory->getListeners()->add(CallbackInventoryListener::onAnyChange(static function() use ($inventory, $removed) : void{
			$inventory->getListeners()->remove($removed);
		}));
		$inventory->getListeners()->add($removed);
		$inventory->setItem(0, VanillaItems::DIAMOND());
		$inventory->getListeners()->add($removed);
		$inventory->clearAll();
		self::assertFalse($inventory->getListeners()->contains($removed));
	}

	public function testAddItemDifferentUserData() : void{
		$inv = new SimpleInventory(1);
		$item1 = VanillaItems::ARROW()->setCount(1);
		$item2 = VanillaItems::ARROW()->setCount(1)->setCustomName("TEST");

		$inv->addItem(clone $item1);
		self::assertFalse($inv->canAddItem($item2), "Item WITHOUT userdata should not stack with item WITH userdata");
		self::assertNotEmpty($inv->addItem($item2));

		$inv->clearAll();
		self::assertEmpty($inv->getContents());

		$inv->addItem(clone $item2);
		self::assertFalse($inv->canAddItem($item1), "Item WITH userdata should not stack with item WITHOUT userdata");
		self::assertNotEmpty($inv->addItem($item1));
	}

	/**
	 * @return Item[]
	 */
	private function getTestItems() : array{
		return [
			VanillaItems::APPLE()->setCount(16),
			VanillaItems::APPLE()->setCount(16),
			VanillaItems::APPLE()->setCount(16),
			VanillaItems::APPLE()->setCount(16)
		];
	}

	public function testAddMultipleItemsInOneCall() : void{
		$inventory = new SimpleInventory(1);
		$leftover = $inventory->addItem(...$this->getTestItems());
		self::assertCount(0, $leftover);
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::APPLE()->setCount(64)));
	}

	public function testAddMultipleItemsInOneCallWithLeftover() : void{
		$inventory = new SimpleInventory(1);
		$inventory->setItem(0, VanillaItems::APPLE()->setCount(20));
		$leftover = $inventory->addItem(...$this->getTestItems());
		self::assertCount(2, $leftover); //the leftovers are not currently stacked - if they were given separately, they'll be returned separately
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::APPLE()->setCount(64)));

		$leftoverCount = 0;
		foreach($leftover as $item){
			self::assertTrue($item->equals(VanillaItems::APPLE()));
			$leftoverCount += $item->getCount();
		}
		self::assertSame(20, $leftoverCount);
	}

	public function testAddItemWithOversizedCount() : void{
		$inventory = new SimpleInventory(10);
		$leftover = $inventory->addItem(VanillaItems::APPLE()->setCount(100));
		self::assertCount(0, $leftover);

		$count = 0;
		foreach($inventory->getContents() as $item){
			self::assertTrue($item->equals(VanillaItems::APPLE()));
			$count += $item->getCount();
		}
		self::assertSame(100, $count);
	}

	public function testAddItemPreservesSlotFilledByListener() : void{
		$inventory = new SimpleInventory(2);
		$inventory->setItem(1, VanillaItems::APPLE()->setCount(63));
		$inventory->getListeners()->add(CallbackInventoryListener::onAnyChange(static function() use ($inventory) : void{
			if($inventory->isSlotEmpty(0)){
				$inventory->setItem(0, VanillaItems::DIAMOND());
			}
		}));

		$leftover = $inventory->addItem(VanillaItems::APPLE()->setCount(2));
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::DIAMOND()));
		self::assertTrue($inventory->getItem(1)->equalsExact(VanillaItems::APPLE()->setCount(64)));
		self::assertCount(1, $leftover);
		self::assertTrue($leftover[0]->equalsExact(VanillaItems::APPLE()));
	}

	public function testEmptyItemsHaveNoAddableQuantity() : void{
		$inventory = new SimpleInventory(1);
		foreach([VanillaItems::APPLE()->setCount(-1), VanillaItems::AIR()->setCount(1)] as $item){
			self::assertSame(0, $inventory->getAddableItemQuantity($item));
			self::assertFalse($inventory->canAddItem($item));
		}
	}

	public function testListenerCanStopInsertionByLoweringTheLimit() : void{
		$inventory = new SimpleInventory(2);
		$inventory->setItem(0, VanillaItems::APPLE()->setCount(63));
		$inventory->getListeners()->add(CallbackInventoryListener::onAnyChange(static function() use ($inventory) : void{
			$inventory->setMaxStackSize(0);
		}));

		$leftover = $inventory->addItem(VanillaItems::APPLE()->setCount(2));
		self::assertSame(64, $inventory->getItem(0)->getCount());
		self::assertTrue($inventory->isSlotEmpty(1));
		self::assertTrue($leftover[0]->equalsExact(VanillaItems::APPLE()));
	}

	public function testNegativeStackLimitIsRejected() : void{
		$inventory = new SimpleInventory(1);
		$this->expectException(\InvalidArgumentException::class);
		$inventory->setMaxStackSize(-1);
	}

	public function testZeroStackLimitLeavesItemsUntouched() : void{
		$inventory = new SimpleInventory(2);
		$inventory->setMaxStackSize(0);
		$item = VanillaItems::APPLE();
		self::assertSame(0, $inventory->getAddableItemQuantity($item));
		self::assertTrue($inventory->addItem($item)[0]->equalsExact($item));
		self::assertSame([], $inventory->getContents());
	}

	public function testSingleItemSlotsSkipOccupiedSlots() : void{
		$inventory = new SimpleInventory(3);
		$inventory->setMaxStackSize(1);
		$inventory->setItem(1, VanillaItems::DIAMOND());
		self::assertSame(2, $inventory->getAddableItemQuantity(VanillaItems::APPLE()->setCount(3)));
		$leftover = $inventory->addItem(VanillaItems::APPLE()->setCount(3));
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertTrue($inventory->getItem(1)->equalsExact(VanillaItems::DIAMOND()));
		self::assertTrue($inventory->getItem(2)->equalsExact(VanillaItems::APPLE()));
		self::assertCount(1, $leftover);
		self::assertTrue($leftover[0]->equalsExact(VanillaItems::APPLE()));
	}

	public function testGetAddableItemQuantityStacking() : void{
		$inventory = new SimpleInventory(1);
		$inventory->addItem(VanillaItems::APPLE()->setCount(60));
		self::assertSame(2, $inventory->getAddableItemQuantity(VanillaItems::APPLE()->setCount(2)));
		self::assertSame(4, $inventory->getAddableItemQuantity(VanillaItems::APPLE()->setCount(6)));
	}

	public function testGetAddableItemQuantityEmptyStack() : void{
		$inventory = new SimpleInventory(1);
		$item = VanillaItems::APPLE();
		$item->setCount($item->getMaxStackSize());
		self::assertSame($item->getMaxStackSize(), $inventory->getAddableItemQuantity($item));
	}
}
