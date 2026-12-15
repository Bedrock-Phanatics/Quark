<?php

declare(strict_types=1);

namespace quark\network\mcpe\iris;

use quark\network\mcpe\PacketSender;

/**
 * @internal
 */
final class IrisPacketSender implements PacketSender{
	public function __construct(private IrisInterface $interface, private int $id){}

	public function send(string $payload, bool $immediate, ?int $receiptId) : void{
		$this->interface->send($this->id, $payload, $immediate, $receiptId);
	}

	public function close(string $reason = "unknown reason") : void{
		$this->interface->close($this->id);
	}
}
