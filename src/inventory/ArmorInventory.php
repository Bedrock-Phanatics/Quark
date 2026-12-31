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

use quark\block\BlockTypeIds;
use quark\event\entity\EntityDamageEvent;
use quark\inventory\transaction\action\validator\CallbackSlotValidator;
use quark\inventory\transaction\TransactionValidationException;
use quark\item\Armor;
use quark\item\enchantment\Enchantment;
use quark\item\Item;
use quark\item\ItemBlock;
use function max;

class ArmorInventory extends SimpleInventory{
	public const SLOT_HEAD = 0;
	public const SLOT_CHEST = 1;
	public const SLOT_LEGS = 2;
	public const SLOT_FEET = 3;

	public function __construct(){
		parent::__construct(4);

		$this->validators->add(new CallbackSlotValidator(self::validate(...)));
	}

	// Return only scalar totals. Public item access must still return defensive copies.
	public function getDefensePoints() : int{
		$total = 0;
		foreach($this->slots as $item){
			$total += $item?->getDefensePoints() ?? 0;
		}
		return $total;
	}

	public function getHighestEnchantmentLevel(Enchantment $enchantment) : int{
		$highest = 0;
		foreach($this->slots as $item){
			$highest = max($highest, $item?->getEnchantmentLevel($enchantment) ?? 0);
		}
		return $highest;
	}

	public function getEnchantmentProtectionFactor(EntityDamageEvent $source) : int{
		$total = 0;
		foreach($this->slots as $item){
			if($item instanceof Armor){
				$total += $item->getEnchantmentProtectionFactor($source);
			}
		}
		return $total;
	}

	public function getHelmet() : Item{
		return $this->getItem(self::SLOT_HEAD);
	}

	public function getChestplate() : Item{
		return $this->getItem(self::SLOT_CHEST);
	}

	public function getLeggings() : Item{
		return $this->getItem(self::SLOT_LEGS);
	}

	public function getBoots() : Item{
		return $this->getItem(self::SLOT_FEET);
	}

	public function setHelmet(Item $helmet) : void{
		$this->setItem(self::SLOT_HEAD, $helmet);
	}

	public function setChestplate(Item $chestplate) : void{
		$this->setItem(self::SLOT_CHEST, $chestplate);
	}

	public function setLeggings(Item $leggings) : void{
		$this->setItem(self::SLOT_LEGS, $leggings);
	}

	public function setBoots(Item $boots) : void{
		$this->setItem(self::SLOT_FEET, $boots);
	}

	private static function validate(Inventory $inventory, Item $item, int $slot) : ?TransactionValidationException{
		if($item instanceof Armor){
			if($item->getArmorSlot() !== $slot){
				return new TransactionValidationException("Armor item is in wrong slot");
			}
		}else{
			if(!($slot === ArmorInventory::SLOT_HEAD && $item instanceof ItemBlock && (
					$item->getBlock()->getTypeId() === BlockTypeIds::CARVED_PUMPKIN ||
					$item->getBlock()->getTypeId() === BlockTypeIds::MOB_HEAD
				))){
				return new TransactionValidationException("Item is not accepted in an armor slot");
			}
		}
		return null;
	}
}
