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

namespace quark\network\query;

use quark\network\AdvancedNetworkInterface;
use quark\network\Network;
use function preg_match;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_last_error;
use function socket_recvfrom;
use function socket_select;
use function socket_sendto;
use function socket_set_nonblock;
use function socket_set_option;
use function socket_strerror;
use function strlen;
use function time;
use function trim;
use const AF_INET;
use const AF_INET6;
use const IPPROTO_IPV6;
use const IPV6_V6ONLY;
use const PHP_INT_MAX;
use const SOCK_DGRAM;
use const SOCKET_EADDRINUSE;
use const SOCKET_ECONNRESET;
use const SOCKET_EWOULDBLOCK;
use const SOL_UDP;

/**
 * This is a supplementary network interface to maintain Query functionality when the RakLibInterface is not registered.
 *
 * Normally, Query runs on the same port as RakLib does, so Query handles packets coming in on RakLib's socket instead
 * of using its own interface.
 *
 * However, it's necessary to have a separate interface for the cases where the RakLib interface is either not registered
 * or running on a different port than Query.
 */
final class DedicatedQueryNetworkInterface implements AdvancedNetworkInterface{
	private const int MAX_RECEIVE_ATTEMPTS_PER_TICK = 64;

	private ?\Socket $socket = null;
	private Network $network;
	/**
	 * @var int[] address => timeout time
	 * @phpstan-var array<string, int>
	 */
	private array $blockedIps = [];
	/** @var string[] */
	private array $rawPacketPatterns = [];

	public function __construct(
		private string $ip,
		private int $port,
		private bool $ipV6,
		private \Logger $logger
	){}

	public function start() : void{
		if($this->socket !== null){
			throw new \LogicException("Query socket is already running");
		}
		$socket = @socket_create($this->ipV6 ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
		if($socket === false){
			throw new \RuntimeException("Failed to create socket");
		}
		try{
			if($this->ipV6 && !@socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 1)){
				$error = socket_last_error($socket);
				throw new \RuntimeException("Failed to restrict query socket to IPv6: " . trim(socket_strerror($error)), $error);
			}
			if(!@socket_set_nonblock($socket)){
				$error = socket_last_error($socket);
				throw new \RuntimeException("Failed to make query socket nonblocking: " . trim(socket_strerror($error)), $error);
			}
			if(!@socket_bind($socket, $this->ip, $this->port)){
				$error = socket_last_error($socket);
				if($error === SOCKET_EADDRINUSE){ //platform error messages aren't consistent
					throw new \RuntimeException("Failed to bind socket: Something else is already running on $this->ip $this->port", $error);
				}
				throw new \RuntimeException("Failed to bind to $this->ip $this->port: " . trim(socket_strerror($error)), $error);
			}
			$this->logger->info("Running on $this->ip $this->port");
		}catch(\Throwable $e){
			socket_close($socket);
			throw $e;
		}
		$this->socket = $socket;
	}

	public function setName(string $name) : void{
		//NOOP
	}

	public function tick() : void{
		if($this->socket === null){
			return;
		}
		$read = [$this->socket];
		$write = null;
		$except = null;
		if(@socket_select($read, $write, $except, 0, 0) !== 1){
			return;
		}

		$address = "";
		$port = 0;
		$buffer = "";
		for($attempt = 0; $attempt < self::MAX_RECEIVE_ATTEMPTS_PER_TICK && $this->socket !== null; ++$attempt){
			if(@socket_recvfrom($this->socket, $buffer, 65535, 0, $address, $port) === false){
				$errno = socket_last_error($this->socket);
				if($errno === SOCKET_ECONNRESET){
					continue;
				}
				if($errno !== SOCKET_EWOULDBLOCK){
					$this->logger->debug("Failed to recv (errno $errno): " . trim(socket_strerror($errno)));
				}
				break;
			}
			if(isset($this->blockedIps[$address]) && $this->blockedIps[$address] > time()){
				$this->logger->debug("Dropped packet from banned address $address");
				continue;
			}
			foreach($this->rawPacketPatterns as $pattern){
				if(preg_match($pattern, $buffer) === 1){
					$this->network->processRawPacket($this, $address, $port, $buffer);
					break;
				}
			}
		}
	}

	public function blockAddress(string $address, int $timeout = 300) : void{
		$this->blockedIps[$address] = $timeout > 0 ? time() + $timeout : PHP_INT_MAX;
	}

	public function unblockAddress(string $address) : void{
		unset($this->blockedIps[$address]);
	}

	public function setNetwork(Network $network) : void{
		$this->network = $network;
	}

	public function sendRawPacket(string $address, int $port, string $payload) : void{
		if($this->socket === null){
			return;
		}
		if(@socket_sendto($this->socket, $payload, strlen($payload), 0, $address, $port) === false){
			$errno = socket_last_error($this->socket);
			$this->logger->debug("Failed to send to $address $port (errno $errno): " . trim(socket_strerror($errno)));
		}
	}

	public function addRawPacketFilter(string $regex) : void{
		$this->rawPacketPatterns[] = $regex;
	}

	public function shutdown() : void{
		if($this->socket !== null){
			socket_close($this->socket);
			$this->socket = null;
		}
	}
}
