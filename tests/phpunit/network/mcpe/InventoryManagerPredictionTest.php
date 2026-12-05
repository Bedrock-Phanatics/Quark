<?php

declare(strict_types=1);

namespace quark\network\mcpe;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use function str_repeat;

final class InventoryManagerPredictionTest extends TestCase{
	public function testPredictionsOfAnotherSizeAreNotDecoded() : void{
		//no session: decoding either side would fail on the uninitialized property
		$manager = new \ReflectionClass(InventoryManager::class)->newInstanceWithoutConstructor();
		$equal = new \ReflectionMethod(InventoryManager::class, "itemStackExtraDataEqual");
		$server = new ItemStack(1, 0, 1, 0, "\xff\xff\x01\x0a\x00\x00\x00");
		$predicted = new ItemStack(1, 0, 1, 0, "\xff\xff\x01\x0a\x00\x00\x09\x00\x00\x0a\x00\x10\x00\x00" . str_repeat("\x00", 1 << 20));
		self::assertFalse($equal->invoke($manager, $server, $predicted));
		self::assertTrue($equal->invoke($manager, $server, clone $server));
	}
}
