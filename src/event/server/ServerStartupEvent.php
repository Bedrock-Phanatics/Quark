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

namespace quark\event\server;

use Vow\Promise;

/**
 * Called after worlds and POSTWORLD plugins are ready, before the server starts accepting connections.
 */
final class ServerStartupEvent extends ServerEvent{
	/** @var list<Promise<mixed>>|null */
	private ?array $pending = [];

	/**
	 * Register worker-backed work that must complete before the server accepts connections. The work must settle
	 * without a server tick and notify the server when it completes.
	 *
	 * @param Promise<mixed> $completion
	 */
	public function waitFor(Promise $completion) : void{
		if($this->pending === null){
			throw new \LogicException("Startup work must be registered during ServerStartupEvent");
		}
		$this->pending[] = $completion;
	}

	/**
	 * @internal
	 * @return Promise<array<int, mixed>>
	 */
	public function getCompletion() : Promise{
		$pending = $this->pending ?? throw new \LogicException("Startup work has already been collected");
		$this->pending = null;
		return Promise::all($pending);
	}
}
