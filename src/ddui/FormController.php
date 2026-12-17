<?php

declare(strict_types=1);

namespace quark\ddui;

use pocketmine\network\mcpe\protocol\ClientboundDataStorePacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ServerboundDataDrivenScreenClosedPacket;
use pocketmine\network\mcpe\protocol\types\ddui\DataStoreUpdate;
use quark\network\mcpe\NetworkSession;
use function in_array;

/**
 * @internal
 */
final class FormController{
	/** @var \WeakReference<NetworkSession> */
	private readonly \WeakReference $network;
	private ?FormSession $active = null;
	private int $nextId = 1;
	private int $context = 0;
	private bool $sending = false;

	public function __construct(NetworkSession $network){
		$this->network = \WeakReference::create($network);
	}

	public function open(CustomForm $form) : ?FormSession{
		$network = $this->network->get();
		if($this->sending || $network === null || !$network->canOpenDataDrivenForm() || $this->nextId > 0xffffffff){
			return null;
		}

		$previous = $this->active;
		$session = $form->createSession($this, $this->nextId++);
		$packets = [...($previous?->closingPackets(true) ?? []), ...$session->openingPackets()];
		if(!$this->send($network, $packets, requirePlayable: true)){
			$session->retire();
			return null;
		}
		$previous?->retire();
		return $this->active = $session;
	}

	public function sendUpdate(FormSession $session, ClientboundDataStorePacket $packet) : bool{
		$network = $this->network->get();
		return $this->active === $session && $network !== null && $this->send($network, [$packet], requirePlayable: true);
	}

	public function handleUpdate(DataStoreUpdate $update) : void{
		$active = $this->active;
		if($active === null || $this->sending){
			return;
		}
		$network = $this->network->get();
		$player = $network?->getPlayer();
		if($player !== null && $network->canOpenDataDrivenForm()){
			$active->handleUpdate($player, $update);
		}
	}

	public function handleClosed(ServerboundDataDrivenScreenClosedPacket $packet) : void{
		$active = $this->active;
		if($active === null || $active->getFormId() !== $packet->getFormId()){
			return;
		}

		$network = $this->network->get();
		$this->active = null;
		++$this->context;
		$reason = $packet->getCloseReason();
		try{
			if($network !== null){
				$this->send($network, $active->closingPackets(false), duringCleanup: true);
			}
		}finally{
			$player = $network?->canOpenDataDrivenForm() === true ? $network->getPlayer() : null;
			$active->retire($player, in_array($reason, ["ClientClosed", "UserBusy", "ServerClosed"], true) ? $reason : null);
		}
	}

	public function close(FormSession $session) : bool{
		$network = $this->network->get();
		if($this->active !== $session || $network === null || !$this->send($network, $session->closingPackets(true))){
			return false;
		}
		$this->reset();
		return true;
	}

	public function reset(bool $notifyClient = false) : void{
		$active = $this->active;
		$this->active = null;
		++$this->context;
		if($active === null){
			return;
		}
		try{
			if($notifyClient && ($network = $this->network->get()) !== null){
				$this->send($network, $active->closingPackets(true), duringCleanup: true);
			}
		}finally{
			$active->retire();
		}
	}

	/** @param list<ClientboundPacket> $packets */
	private function send(NetworkSession $network, array $packets, bool $requirePlayable = false, bool $duringCleanup = false) : bool{
		$wasSending = $this->sending;
		if($wasSending && !$duringCleanup){
			return false;
		}
		$context = $this->context;
		$this->sending = true;
		try{
			return $network->sendDataPacketGroup($packets, fn() => ($duringCleanup || $this->context === $context) &&
				(!$requirePlayable || $network->canOpenDataDrivenForm()));
		}finally{
			$this->sending = $wasSending;
		}
	}
}
