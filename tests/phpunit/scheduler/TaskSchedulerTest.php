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
use function sort;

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

	public function testOldHandlerCannotDetachRescheduledTask() : void{
		$task = new class($this->scheduler) extends Task{
			public int $runs = 0;
			public function __construct(private TaskScheduler $scheduler){}

			public function onRun() : void{
				if(++$this->runs === 1){
					$this->getHandler()?->cancel();
					$this->scheduler->scheduleDelayedTask($this, 1);
				}
			}
		};
		$old = $this->scheduler->scheduleTask($task);
		$this->scheduler->mainThreadHeartbeat(0);
		$old->cancel();
		self::assertNotNull($task->getHandler());
		$this->scheduler->mainThreadHeartbeat(1);
		self::assertSame(2, $task->runs);
		self::assertNull($task->getHandler());
	}

	public function testFailedTaskIsReleased() : void{
		$task = new ClosureTask(static function() : void{
			throw new \RuntimeException("Failed task");
		});
		$handler = $this->scheduler->scheduleRepeatingTask($task, 1);
		try{
			$this->scheduler->mainThreadHeartbeat(0);
			self::fail("Task failure was swallowed");
		}catch(\RuntimeException $e){
			self::assertSame("Failed task", $e->getMessage());
		}
		self::assertFalse($this->scheduler->isQueued($handler));
		self::assertNull($task->getHandler());
	}

	public function testBulkCancellationFinishesCleanupAndPreservesNewTasks() : void{
		$task = new class($this->scheduler) extends Task{
			public int $cancellations = 0;
			public bool $ran = false;
			public function __construct(private TaskScheduler $scheduler){}

			public function onRun() : void{}

			public function onCancel() : void{
				if(++$this->cancellations === 1){
					$this->getHandler()?->cancel();
				}
				$this->scheduler->scheduleTask(new ClosureTask(function() : void{ $this->ran = true; }));
				throw new \RuntimeException("Cancellation failed");
			}
		};
		$this->scheduler->scheduleTask($task);
		$other = $this->scheduler->scheduleTask(new ClosureTask(static function() : void{ self::fail(); }));
		try{
			$this->scheduler->cancelAllTasks();
			self::fail("Cancellation failure was swallowed");
		}catch(\RuntimeException $e){
			self::assertSame("Cancellation failed", $e->getMessage());
		}
		self::assertSame(1, $task->cancellations);
		self::assertTrue($other->isCancelled());
		$this->scheduler->mainThreadHeartbeat(0);
		self::assertTrue($task->ran);
	}

	public function testCancel() : void{
		$task = $this->scheduler->scheduleTask(new ClosureTask(function() : void{
			throw new CancelTaskException();
		}));
		$this->scheduler->mainThreadHeartbeat(0);
		self::assertTrue($task->isCancelled(), "Task was not cancelled");
	}
}
