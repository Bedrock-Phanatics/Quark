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

namespace quark\scheduler;

use PHPUnit\Framework\TestCase;

class TaskSchedulerTest extends TestCase{

	/** @var TaskScheduler */
	private $scheduler;

	public function setUp() : void{
		$this->scheduler = new TaskScheduler();
	}

	public function tearDown() : void{
		$this->scheduler->shutdown();
	}

	public function testRepeatingTasksKeepTheirDeadlinesAfterQueueCompaction() : void{
		$runs = [];
		$tasks = [];
		for($delay = 1; $delay <= 64; ++$delay){
			$tasks[] = $this->scheduler->scheduleDelayedRepeatingTask(new ClosureTask(static function() use (&$runs, $delay) : void{
				$runs[] = $delay;
			}), $delay, 3);
		}
		for($i = 31; $i < 64; ++$i){
			$this->scheduler->cancelTask($tasks[$i]);
		}
		foreach([[], [1], [2], [3], [1, 4], [2, 5]] as $tick => $expected){
			$runs = [];
			$this->scheduler->mainThreadHeartbeat($tick);
			sort($runs);
			self::assertSame($expected, $runs);
		}
	}

	public function testCancel() : void{
		$task = $this->scheduler->scheduleTask(new ClosureTask(function() : void{
			throw new CancelTaskException();
		}));
		$this->scheduler->mainThreadHeartbeat(0);
		self::assertTrue($task->isCancelled(), "Task was not cancelled");
	}
}
