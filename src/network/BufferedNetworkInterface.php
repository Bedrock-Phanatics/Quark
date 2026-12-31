<?php

declare(strict_types=1);

namespace quark\network;

/** @internal Transports which can drain input without resetting their tick budget. */
interface BufferedNetworkInterface extends NetworkInterface{
	public function processPendingInput() : void;
}
