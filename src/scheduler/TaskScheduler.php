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

/**
 * Task scheduling related classes
 */

namespace quark\scheduler;

use quark\utils\ObjectSet;
use function count;

class TaskScheduler{
	private bool $enabled = true;

	/** @phpstan-var \SplPriorityQueue<int, TaskHandler<covariant Task>> */
	protected \SplPriorityQueue $queue;

	/**
	 * @var ObjectSet|TaskHandler[]
	 * @phpstan-var ObjectSet<TaskHandler<covariant Task>>
	 */
	protected ObjectSet $tasks;

	protected int $currentTick = 0;

	public function __construct(
		private ?string $owner = null
	){
		$this->queue = new \SplPriorityQueue();
		$this->tasks = new ObjectSet();
	}

	/**
	 * @phpstan-template TTask of Task
	 * @phpstan-param TTask $task
	 *
	 * @phpstan-return TaskHandler<TTask>
	 */
	public function scheduleTask(Task $task) : TaskHandler{
		return $this->addTask($task, -1, -1);
	}

	/**
	 * @phpstan-template TTask of Task
	 * @phpstan-param TTask $task
	 *
	 * @phpstan-return TaskHandler<TTask>
	 */
	public function scheduleDelayedTask(Task $task, int $delay) : TaskHandler{
		return $this->addTask($task, $delay, -1);
	}

	/**
	 * @phpstan-template TTask of Task
	 * @phpstan-param TTask $task
	 *
	 * @phpstan-return TaskHandler<TTask>
	 */
	public function scheduleRepeatingTask(Task $task, int $period) : TaskHandler{
		return $this->addTask($task, -1, $period);
	}

	/**
	 * @phpstan-template TTask of Task
	 * @phpstan-param TTask $task
	 *
	 * @phpstan-return TaskHandler<TTask>
	 */
	public function scheduleDelayedRepeatingTask(Task $task, int $delay, int $period) : TaskHandler{
		return $this->addTask($task, $delay, $period);
	}

	public function cancelAllTasks() : void{
		// Cancellation callbacks may schedule new tasks.
		$tasks = $this->tasks->toArray();
		$this->tasks->clear();
		$this->queue = new \SplPriorityQueue();
		$failure = null;
		foreach($tasks as $task){
			try{
				$task->cancel();
			}catch(\Throwable $e){
				$failure ??= $e;
			}
		}
		if($failure !== null){
			throw $failure;
		}
	}

	/** @phpstan-param TaskHandler<covariant Task> $task */
	public function cancelTask(TaskHandler $task) : void{
		if(!$this->tasks->contains($task)){
			return;
		}
		try{
			$task->cancel();
		}finally{
			$this->tasks->remove($task);
			if($this->queue->count() >= 64 && $this->queue->count() > count($this->tasks->toArray()) * 2){
				/** @phpstan-var \SplPriorityQueue<int, TaskHandler<covariant Task>> $queue */
				$queue = new \SplPriorityQueue();
				while(!$this->queue->isEmpty()){
					/** @phpstan-var TaskHandler<covariant Task> $queued */
					$queued = $this->queue->extract();
					if($queued->isCancelled()){
						$this->tasks->remove($queued);
					}else{
						$queue->insert($queued, -$queued->getNextRun());
					}
				}
				$this->queue = $queue;
			}
		}
	}

	/**
	 * @phpstan-param TaskHandler<covariant Task> $task
	 */
	public function isQueued(TaskHandler $task) : bool{
		return $this->tasks->contains($task);
	}

	/**
	 * @phpstan-template TTask of Task
	 * @phpstan-param TTask $task
	 *
	 * @phpstan-return TaskHandler<TTask>
	 */
	private function addTask(Task $task, int $delay, int $period) : TaskHandler{
		if(!$this->enabled){
			throw new \LogicException("Tried to schedule task to disabled scheduler");
		}

		if($delay <= 0){
			$delay = -1;
		}

		if($period <= -1){
			$period = -1;
		}elseif($period < 1){
			$period = 1;
		}

		return $this->handle(new TaskHandler($task, $delay, $period, $this->owner));
	}

	/**
	 * @phpstan-template TTask of Task
	 * @phpstan-param TaskHandler<TTask> $handler
	 * @phpstan-return TaskHandler<TTask>
	 */
	private function handle(TaskHandler $handler) : TaskHandler{
		if($handler->isDelayed()){
			$nextRun = $this->currentTick + $handler->getDelay();
		}else{
			$nextRun = $this->currentTick;
		}

		$handler->setNextRun($nextRun);
		$this->tasks->add($handler);
		$this->queue->insert($handler, -$nextRun);

		return $handler;
	}

	public function shutdown() : void{
		$this->enabled = false;
		$this->cancelAllTasks();
	}

	public function setEnabled(bool $enabled, ?int $currentTick = null) : void{
		$this->enabled = $enabled;
		if($currentTick !== null){
			$this->currentTick = $currentTick;
		}
	}

	public function mainThreadHeartbeat(int $currentTick) : void{
		if(!$this->enabled){
			throw new \LogicException("Cannot run heartbeat on a disabled scheduler");
		}
		$this->currentTick = $currentTick;
		while($this->isReady($this->currentTick)){
			/** @phpstan-var TaskHandler<covariant Task> $task */
			$task = $this->queue->extract();
			if($task->isCancelled()){
				$this->tasks->remove($task);
				continue;
			}
			$rescheduled = false;
			try{
				$task->run();
				if(!$task->isCancelled() && $task->isRepeating()){
					$nextRun = $this->currentTick + $task->getPeriod();
					$task->setNextRun($nextRun);
					$this->queue->insert($task, -$nextRun);
					$rescheduled = true;
				}
			}finally{
				if(!$rescheduled){
					$task->remove();
					$this->tasks->remove($task);
				}
			}
		}
	}

	private function isReady(int $currentTick) : bool{
		return !$this->queue->isEmpty() && $this->queue->current()->getNextRun() <= $currentTick;
	}
}
