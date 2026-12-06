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

namespace quark\network\mcpe;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use quark\lang\KnownTranslationFactory;
use quark\lang\Translatable;
use quark\player\PlayerInfo;
use quark\pulse\internal\PulseZones;
use function time;
use const PHP_INT_MAX;

final class NetworkSessionSpawnDeadlineTest extends TestCase{

	public static function setUpBeforeClass() : void{
		PulseZones::init();
	}

	private function session(int $spawnDeadline) : NetworkSession&MockObject{
		$session = $this->getMockBuilder(NetworkSession::class)->disableOriginalConstructor()->onlyMethods(["disconnectWithError"])->getMock();
		(new \ReflectionProperty(NetworkSession::class, "info"))->setValue($session, $this->createMock(PlayerInfo::class));
		(new \ReflectionProperty(NetworkSession::class, "sendBuffer"))->setValue($session, []);
		(new \ReflectionProperty(NetworkSession::class, "spawnDeadline"))->setValue($session, $spawnDeadline);
		return $session;
	}

	public function testSessionThatNeverSpawnsIsDisconnected() : void{
		$session = $this->session(time() - 1);
		$session->expects(self::once())->method("disconnectWithError")->with(self::callback(
			fn(Translatable|string $reason) : bool => $reason instanceof Translatable && $reason->getText() === KnownTranslationFactory::quark_disconnect_error_loginTimeout()->getText()
		));
		$session->tick();
	}

	public function testSessionWithinTheDeadlineIsKept() : void{
		foreach([time() + 60, PHP_INT_MAX] as $deadline){
			$session = $this->session($deadline);
			$session->expects(self::never())->method("disconnectWithError");
			$session->tick();
		}
	}
}
