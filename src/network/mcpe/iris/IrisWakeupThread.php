<?php

declare(strict_types=1);

namespace quark\network\mcpe\iris;

use Iris\Server as Listener;
use pocketmine\snooze\SleeperHandlerEntry;
use quark\thread\Thread;
use function min;

/**
 * @internal
 */
final class IrisWakeupThread extends Thread{
	private ?int $timeout = -1;

	public function __construct(private int $fd, private SleeperHandlerEntry $entry){}

	public function arm(int $timeout) : void{
		$this->synchronized(function() use ($timeout) : void{
			$this->timeout = $timeout;
			$this->notify();
		});
	}

	protected function onRun() : void{
		$notifier = $this->entry->createNotifier();
		while(true){
			$timeout = $this->synchronized(function() : int{
				while($this->timeout === null && !$this->isKilled){
					$this->wait();
				}
				return $this->timeout ?? -1;
			});
			if($this->isKilled){
				break;
			}
			// The epoll descriptor stays readable until the main thread services it.
			if(Listener::wait($this->fd, $timeout < 0 ? 50 : min(50, $timeout)) || ($timeout >= 0 && $timeout <= 50)){
				$this->timeout = null;
				$notifier->wakeupSleeper();
			}
		}
	}

	public function getThreadName() : string{
		return "Iris wakeup";
	}
}
