<?php

declare(strict_types=1);

namespace quark\network\mcpe;

use quark\entity\Entity;
use quark\event\entity\EntityDamageEvent;
use quark\player\Player;
use function array_merge;
use function array_slice;
use function hrtime;

/**
 * @internal Main-thread melee diagnostics. Times are monotonic nanoseconds.
 * Flush times mean queued for transport, not acknowledged by the client.
 */
final class CombatTrace{
	private const int CAPACITY = 4096;
	public static bool $enabled = false;
	/** @var list<self> */
	private static array $ring = [];
	private static int $next = 0;
	/** @var \WeakMap<Player, int>|null */
	private static ?\WeakMap $inputs = null;
	/** @var \WeakMap<Entity, int>|null */
	private static ?\WeakMap $broadcasts = null;
	/** @var \WeakMap<NetworkSession, int>|null */
	private static ?\WeakMap $flushes = null;
	/** @var \WeakMap<EntityDamageEvent, self>|null */
	private static ?\WeakMap $hits = null;

	public readonly int $timeNs;
	public readonly int $attackerId;
	public readonly int $targetId;
	public readonly ?int $inputAgeNs;
	public readonly ?int $broadcastAgeNs;
	public ?bool $reach = null;
	public string $reason = "plugin";
	public float $finalDamage = 0.0;
	public bool $knockback = false;
	public ?int $attackerFlushNs = null;
	public ?int $victimFlushNs = null;

	public function __construct(Player $attacker, Entity $target){
		$this->timeNs = hrtime(true);
		$this->attackerId = $attacker->getId();
		$this->targetId = $target->getId();
		$input = self::$inputs[$target] ?? null;
		$broadcast = self::$broadcasts[$target] ?? null;
		$this->inputAgeNs = $input === null ? null : $this->timeNs - $input;
		$this->broadcastAgeNs = $broadcast === null ? null : $this->timeNs - $broadcast;
	}

	public static function input(Player $player) : void{
		self::$inputs ??= new \WeakMap();
		self::$inputs[$player] = hrtime(true);
	}

	public static function broadcast(Entity $entity) : void{
		self::$broadcasts ??= new \WeakMap();
		self::$broadcasts[$entity] = hrtime(true);
	}

	public static function flushed(NetworkSession $session) : void{
		self::$flushes ??= new \WeakMap();
		self::$flushes[$session] = hrtime(true);
	}

	public function track(EntityDamageEvent $event, bool $reach) : void{
		$this->reach = $reach;
		if($event->isCancelled()){
			$this->reason = $reach ? "pvp" : "reach";
		}
		self::$hits ??= new \WeakMap();
		self::$hits[$event] = $this;
	}

	public static function hit(EntityDamageEvent $event) : ?self{
		return self::$hits[$event] ?? null;
	}

	public function finish(string $reason, ?EntityDamageEvent $event = null, ?NetworkSession $attacker = null, ?NetworkSession $victim = null) : void{
		$this->reason = $reason;
		if($event !== null){
			$this->finalDamage = $event->getFinalDamage();
			unset(self::$hits[$event]);
		}
		if($attacker !== null && (self::$flushes[$attacker] ?? 0) >= $this->timeNs){
			$this->attackerFlushNs = self::$flushes[$attacker];
		}
		if($victim !== null && (self::$flushes[$victim] ?? 0) >= $this->timeNs){
			$this->victimFlushNs = self::$flushes[$victim];
		}
		self::$ring[self::$next] = $this;
		self::$next = (self::$next + 1) % self::CAPACITY;
	}

	/** @return list<self> Oldest first. */
	public static function entries() : array{
		return array_merge(array_slice(self::$ring, self::$next), array_slice(self::$ring, 0, self::$next));
	}

	public static function clear() : void{
		self::$ring = [];
		self::$next = 0;
		self::$inputs = self::$broadcasts = self::$flushes = self::$hits = null;
	}
}
