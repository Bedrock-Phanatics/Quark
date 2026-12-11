<?php

/*
 *
 *   ___  _   _   _    ____  _  __
 *  / _ \| | | | / \  |  _ \| |/ /
 * | | | | | | |/ _ \ | |_) | ' /
 * | |_| | |_| / ___ \|  _ <| . \
 *  \__\_\___/_/   \_\_| \_\_|\_\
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

namespace quark\network\mcpe\protocol;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseCause;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseRequestKind;
use pocketmine\network\mcpe\protocol\VirtualContainerClosePacket;
use pocketmine\network\mcpe\protocol\VirtualContainerOpenPacket;
use function array_fill;
use function chr;
use function str_repeat;
use function strlen;
use function substr;

final class VirtualContainerPacketTest extends TestCase{

	private const OPEN_FIXTURE = "\xee\x02\x0a\xac\x02\x04Menu\x02" .
		"\x00\x00\x00\x00\x00\x00\x00\x00" .
		"\x01\x00\x03\x00\x02\x01\xf6\x01\x96\x01\x00";
	private const CLOSE_FIXTURE = "\xef\x02\xac\x02";

	public function testOpenFixtureCarriesTheInitialStacksAndTheirServerIds() : void{
		$open = PacketPool::getInstance()->getPacket(self::OPEN_FIXTURE);
		self::assertInstanceOf(VirtualContainerOpenPacket::class, $open);
		$open->decode(new ByteBufferReader(self::OPEN_FIXTURE));
		self::assertSame(10, $open->getContainerId());
		self::assertSame(300, $open->getSessionId());
		self::assertSame("Menu", $open->getTitle());
		[$empty, $filled] = $open->getSlots();
		self::assertSame(0, $empty->getStackId());
		self::assertTrue($empty->getItemStack()->isNull());
		self::assertSame(123, $filled->getStackId());
		self::assertTrue($filled->getItemStack()->equals(new ItemStack(1, 2, 3, 150, "")));
		$out = new ByteBufferWriter();
		$open->encode($out);
		self::assertSame(self::OPEN_FIXTURE, $out->getData());
	}

	public function testOpenRoundTripsMaximumTitleSizeAndSlotCount() : void{
		$title = str_repeat("\u{00e9}", 128);
		$sessionId = 0x1_0000_0000;
		$packet = VirtualContainerOpenPacket::create(10, $sessionId, $title, array_fill(0, 54, new ItemStackWrapper(0, ItemStack::null())));
		$out = new ByteBufferWriter();
		$packet->encode($out);
		$decoded = new VirtualContainerOpenPacket();
		$decoded->decode(new ByteBufferReader($out->getData()));
		self::assertSame($sessionId, $decoded->getSessionId());
		self::assertSame($title, $decoded->getTitle());
		self::assertCount(54, $decoded->getSlots());
	}

	public function testCloseHandshakeFixtures() : void{
		foreach([
			[VirtualContainerCloseRequestKind::REQUEST, VirtualContainerCloseCause::SERVER_REQUESTED, "\x00\x02"],
			[VirtualContainerCloseRequestKind::CLOSED, VirtualContainerCloseCause::SERVER_REQUESTED, "\x01\x02"],
			[VirtualContainerCloseRequestKind::CLOSED, VirtualContainerCloseCause::USER_CLOSED, "\x01\x01"],
			[VirtualContainerCloseRequestKind::CLOSED, VirtualContainerCloseCause::CLIENT_NOT_READY, "\x01\x04"],
			[VirtualContainerCloseRequestKind::CONFIRMED, VirtualContainerCloseCause::UNKNOWN, "\x02\x00"],
		] as [$kind, $cause, $suffix]){
			$fixture = self::CLOSE_FIXTURE . $suffix;
			$packet = VirtualContainerClosePacket::create(300, $kind, $cause);
			$out = new ByteBufferWriter();
			$packet->encode($out);
			self::assertSame($fixture, $out->getData());
			$decoded = PacketPool::getInstance()->getPacket($fixture);
			self::assertInstanceOf(VirtualContainerClosePacket::class, $decoded);
			$decoded->decode(new ByteBufferReader($fixture));
			self::assertSame(300, $decoded->getSessionId());
			self::assertSame($kind, $decoded->getKind());
			self::assertSame($cause, $decoded->getCause());
		}
	}

	public function testTruncatedAndOutOfBoundsPacketsAreRejected() : void{
		$open = new VirtualContainerOpenPacket();
		$close = new VirtualContainerClosePacket();
		foreach([[$open, self::OPEN_FIXTURE], [$close, self::CLOSE_FIXTURE . "\x01\x01"]] as [$packet, $fixture]){
			for($length = 0; $length < strlen($fixture); ++$length){
				self::assertMalformed($packet, substr($fixture, 0, $length));
			}
		}
		foreach([
			"\xee\x02\x0a\x00\x00\x01" . str_repeat("\x00", 8), // zero session ID
			"\xee\x02\x0a\x01\x81\x02" . str_repeat("x", 257) . "\x01" . str_repeat("\x00", 8),
			"\xee\x02\x0a\x01\x00\x00", // zero slots
			"\xee\x02\x0a\x01\x00\x37" . str_repeat("\x00", 55 * 8),
			"\xee\x02\x0a\x01\x00\xff\xff\xff\xff\x0f",
			"\xee\x02\x0a" . str_repeat("\x80", 12),
		] as $fixture){
			self::assertMalformed($open, $fixture);
		}
		self::assertMalformed($close, "\xef\x02\x00\x01\x01");
		for($byte = 3; $byte <= 255; ++$byte){
			self::assertMalformed($close, self::CLOSE_FIXTURE . chr($byte) . "\x01");
			if($byte >= 8){
				self::assertMalformed($close, self::CLOSE_FIXTURE . "\x01" . chr($byte));
			}
		}
	}

	private static function assertMalformed(DataPacket $packet, string $fixture) : void{
		try{
			$packet->decode(new ByteBufferReader($fixture));
			self::fail("Malformed virtual container packet was accepted");
		}catch(PacketDecodeException $e){
			self::assertStringContainsString($packet->getName(), $e->getMessage());
		}
	}
}
