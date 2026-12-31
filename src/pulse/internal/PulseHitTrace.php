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

namespace quark\pulse\internal;

use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use quark\entity\Entity;
use quark\event\entity\EntityDamageByEntityEvent;
use quark\event\entity\EntityDamageEvent;
use quark\network\mcpe\NetworkSession;
use quark\player\Player;
use quark\utils\Filesystem;
use quark\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function count;
use function hrtime;
use function implode;
use function intdiv;
use function json_encode;
use function microtime;
use function random_bytes;
use function round;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

/** @internal One bounded capture. Only scalar observations survive packet dispatch. */
final class PulseHitTrace{
	/** @var \WeakReference<NetworkSession> */
	private \WeakReference $session;
	private int $start;
	private float $startedAt;
	private string $outcome = "incomplete";
	/** @var array<string, int> */
	private array $counts = [];
	private int $arrival = 0;
	/** @var list<array<string, mixed>> */
	private array $rows = [];
	/** @var array<string, mixed> */
	private array $row = [];
	private ?Entity $target = null;

	public function __construct(NetworkSession $session){
		$this->session = \WeakReference::create($session);
		$this->startedAt = microtime(true);
		$this->start = hrtime(true);
	}

	public function begin(InventoryTransactionPacket $packet, int $tick) : bool{
		$data = $packet->trData;
		if($this->row !== [] || !$data instanceof UseItemOnEntityTransactionData || $data->getActionType() !== UseItemOnEntityTransactionData::ACTION_ATTACK){
			return false;
		}
		$this->arrival = hrtime(true);
		if($this->arrival - $this->start >= 60_000_000_000 || count($this->rows) >= 600){
			$this->session->get()?->setHitTrace(null);
			return false;
		}
		$this->outcome = "incomplete";
		$this->row = [
			"at_us" => intdiv($this->arrival - $this->start, 1000),
			"tick" => $tick,
			"target" => $data->getActorRuntimeId(),
			"slot" => $data->getHotbarSlot()
		];
		return true;
	}

	public function result(string $reason) : void{
		if($this->row !== []){
			$this->outcome = $reason;
		}
	}

	public function target(Player $attacker, Entity $target, int $cooldownTicks) : bool{
		if($this->target !== null || ($this->row["target"] ?? null) !== $target->getId()){
			return false;
		}
		$this->target = $target;
		$this->row["cooldown_ticks"] = $cooldownTicks;
		$this->row["no_damage_ticks"] = $target->noDamageTicks;
		$this->row["tps"] = $attacker->getServer()->getTicksPerSecond();
		$this->row["eye_to_feet"] = round($attacker->getEyePos()->distance($target->getPosition()), 3);
		$this->row["hp_before"] = $target->getHealth();
		$motion = $target->getMotion();
		$this->row["motion_before"] = [$motion->x, $motion->y, $motion->z];
		$this->row["attacker_before"] = $this->session->get()?->combatOutputState(false);
		if($target instanceof Player && $target->isConnected()){
			$this->row["victim_before"] = $target->getNetworkSession()->combatOutputState(true);
		}
		return true;
	}

	public function damage(Entity $target, EntityDamageByEntityEvent $event) : void{
		if($target !== $this->target){
			return;
		}
		$this->row["decision_us"] = intdiv(hrtime(true) - $this->arrival, 1000);
		$cooldown = $event->getModifier(EntityDamageEvent::MODIFIER_PREVIOUS_DAMAGE_COOLDOWN);
		if(!$event->isCancelled()){
			$this->result("accepted");
		}elseif($this->outcome === "incomplete"){
			$this->result($cooldown < 0 ? "cancelled_with_cooldown" : "damage_cancelled");
		}
		$this->row["cooldown_modifier"] = $cooldown;
		$this->row["damage"] = $event->getFinalDamage();
		$this->row["hp_after"] = $target->getHealth();
		$this->row["knockback"] = $event->getKnockBack();
		$motion = $target->getMotion();
		$this->row["motion_after"] = [$motion->x, $motion->y, $motion->z];
	}

	public function finish(NetworkSession $session) : void{
		$this->row["result"] = $this->outcome;
		$this->counts[$this->outcome] = ($this->counts[$this->outcome] ?? 0) + 1;
		$this->row["handler_us"] = intdiv(hrtime(true) - $this->arrival, 1000);
		$this->row["attacker_after"] = $session->combatOutputState(false);
		if($this->target instanceof Player && $this->target->isConnected()){
			$this->row["victim_after"] = $this->target->getNetworkSession()->combatOutputState(true);
		}
		$this->rows[] = $this->row;
		$this->row = [];
		$this->target = null;
	}

	public function summary() : string{
		$parts = [];
		foreach(Utils::stringifyKeys($this->counts) as $reason => $count){
			$parts[] = "$reason=$count";
		}
		return count($this->rows) . " attempts " . implode(" ", $parts);
	}

	public function save(string $directory) : string{
		$this->session->get()?->setHitTrace(null);
		$file = Path::join($directory, "hits_" . bin2hex(random_bytes(8)) . ".json");
		Filesystem::ensureDirectory($directory);
		Filesystem::safeFilePutContents($file, json_encode([
			"started_unix" => $this->startedAt,
			"counts" => $this->counts,
			"attempts" => $this->rows
		], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
		return $file;
	}
}
