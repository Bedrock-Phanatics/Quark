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

namespace quark\network;

use quark\lang\Translatable;
use quark\network\mcpe\NetworkSession;
use function array_key_first;
use function count;
use function hrtime;
use function spl_object_id;

class NetworkSessionManager{
	private const int VIRTUAL_CLOSE_TIMEOUT_NS = 10_000_000_000;

	/** @var array<int, int> Session object ID => monotonic deadline, ordered by insertion. */
	private array $virtualCloseDeadlines = [];

	/**
	 * @var NetworkSession[]
	 * @phpstan-var array<int, NetworkSession>
	 */
	private array $sessions = [];

	/**
	 * @var NetworkSession[]
	 * @phpstan-var array<int, NetworkSession>
	 */
	private array $pendingLoginSessions = [];

	/**
	 * Sessions that have not spawned yet, see flushJoiningSessions()
	 * @var NetworkSession[]
	 * @phpstan-var array<int, NetworkSession>
	 */
	private array $joiningSessions = [];

	/**
	 * Adds a network session to the manager. This should only be called on session creation.
	 */
	public function add(NetworkSession $session) : void{
		$idx = spl_object_id($session);
		$this->sessions[$idx] = $session;
		$this->pendingLoginSessions[$idx] = $session;
		$this->joiningSessions[$idx] = $session;
	}

	/**
	 * Marks the session as spawned, after which its output waits for the next tick like everyone else's.
	 */
	public function markJoined(NetworkSession $session) : void{
		unset($this->joiningSessions[spl_object_id($session)]);
	}

	/**
	 * Sends what joining sessions have queued. The join is a chain of round trips, each of which would otherwise wait
	 * up to a tick for its reply to be flushed.
	 */
	public function flushJoiningSessions() : void{
		foreach($this->joiningSessions as $session){
			$session->flushSendBuffer();
		}
	}

	/**
	 * Marks the session as having sent a login request. After this point, they are counted towards the total player
	 * count.
	 */
	public function markLoginReceived(NetworkSession $session) : void{
		$idx = spl_object_id($session);
		unset($this->pendingLoginSessions[$idx]);
	}

	/**
	 * Removes the given network session, due to disconnect. This should only be called by a network session on
	 * disconnection.
	 */
	public function remove(NetworkSession $session) : void{
		$idx = spl_object_id($session);
		unset($this->sessions[$idx], $this->pendingLoginSessions[$idx], $this->joiningSessions[$idx], $this->virtualCloseDeadlines[$idx]);
	}

	/** @internal */
	public function startVirtualCloseTimeout(NetworkSession $session) : void{
		$this->virtualCloseDeadlines[spl_object_id($session)] ??= (int) (hrtime(true) + self::VIRTUAL_CLOSE_TIMEOUT_NS);
	}

	/** @internal */
	public function cancelVirtualCloseTimeout(NetworkSession $session) : void{
		unset($this->virtualCloseDeadlines[spl_object_id($session)]);
	}

	private function expireVirtualCloses(int $now) : void{
		while(($id = array_key_first($this->virtualCloseDeadlines)) !== null && $this->virtualCloseDeadlines[$id] <= $now){
			unset($this->virtualCloseDeadlines[$id]);
			$session = $this->sessions[$id] ?? null;
			if($session !== null && $session->isConnected()){
				try{
					$session->disconnectWithError("Inventory close timed out");
				}catch(\Throwable $e){
					$session->getLogger()->logException($e);
				}
			}
		}
	}

	/**
	 * Returns the number of known connected sessions, including sessions which have not yet sent a login request.
	 */
	public function getSessionCount() : int{
		return count($this->sessions);
	}

	/**
	 * Returns the number of connected sessions which have either sent a login request, or have already completed the
	 * login sequence.
	 */
	public function getValidSessionCount() : int{
		return count($this->sessions) - count($this->pendingLoginSessions);
	}

	/** @return NetworkSession[] */
	public function getSessions() : array{ return $this->sessions; }

	/**
	 * Updates all sessions which need it.
	 */
	public function tick() : void{
		if($this->virtualCloseDeadlines !== []){
			$this->expireVirtualCloses(hrtime(true));
		}
		foreach($this->sessions as $k => $session){
			//a session that disconnects during its tick is kept for one more, which disposes it
			$disconnected = !$session->isConnected();
			$session->tick();
			if($disconnected){
				unset($this->sessions[$k], $this->pendingLoginSessions[$k], $this->joiningSessions[$k], $this->virtualCloseDeadlines[$k]);
			}
		}
	}

	/**
	 * Terminates all connected sessions with the given reason.
	 *
	 * @param Translatable|string      $reason                  Shown in the server log - this should be a short one-line message
	 * @param Translatable|string|null $disconnectScreenMessage Shown on the player's disconnection screen (null will use the reason)
	 */
	public function close(Translatable|string $reason = "", Translatable|string|null $disconnectScreenMessage = null) : void{
		foreach($this->sessions as $session){
			//one failing quit must not skip saving everyone after it
			try{
				$session->disconnect($reason, $disconnectScreenMessage);
			}catch(\Throwable $e){
				$session->getLogger()->logException($e);
			}
		}
		$this->sessions = [];
		$this->pendingLoginSessions = [];
		$this->joiningSessions = [];
		$this->virtualCloseDeadlines = [];
	}
}
