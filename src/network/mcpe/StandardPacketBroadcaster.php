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

namespace quark\network\mcpe;

use pocketmine\network\mcpe\protocol\ClientboundPacket;
use quark\event\server\DataPacketSendEvent;
use quark\network\mcpe\compression\NativeCompressor;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\pulse\internal\PulseZones;
use quark\Server;
use function array_values;
use function count;
use function log;
use function spl_object_id;
use function strlen;

final class StandardPacketBroadcaster implements PacketBroadcaster{
	public function __construct(
		private Server $server
	){}

	public function broadcastPackets(array $recipients, array $packets) : void{
		$packets = array_values($packets);
		self::checkClientbound($packets);
		//TODO: this shouldn't really be called here, since the broadcaster might be replaced by an alternative
		//implementation that doesn't fire events
		if(DataPacketSendEvent::hasHandlers()){
			$ev = new DataPacketSendEvent($recipients, $packets);
			$ev->call();
			if($ev->isCancelled()){
				return;
			}
			$packets = $ev->getPackets();
			//recipients skip this check for already encoded packets, so it covers whatever a plugin swapped in
			self::checkClientbound($packets);
		}

		//nothing to share with one recipient
		if(count($recipients) <= 1){
			foreach($recipients as $recipient){
				$recipient->addToSendBuffer($packets);
			}
			return;
		}
		$encodeScope = PulseZones::$playerNetworkSendEncode->start();
		try{
			$encodedPackets = EncodedPacket::ofMany($packets);
		}finally{
			PulseZones::$playerNetworkSendEncode->stop($encodeScope);
		}

		$packetBuffers = [];
		foreach($encodedPackets as $encoded){
			$packetBuffers[] = $encoded->getBytes();
		}
		// Reject the entire broadcast before queuing any part of it.
		$allNative = true;
		foreach($recipients as $recipient){
			if(!$recipient->isLoggedIn()){
				$recipient->checkSendable($encodedPackets);
			}
			$allNative = $allNative && $recipient->getCompressor() instanceof NativeCompressor;
		}
		if($allNative){
			foreach($recipients as $recipient){
				$recipient->addEncodedToSendBuffer($encodedPackets, $packetBuffers);
			}
			return;
		}

		$compressors = [];
		$targetsByCompressor = [];
		foreach($recipients as $recipient){
			//TODO: different compressors might be compatible, it might not be necessary to split them up by object
			$compressor = $recipient->getCompressor();
			$id = spl_object_id($compressor);
			$compressors[$id] = $compressor;
			$targetsByCompressor[$id][] = $recipient;
		}
		$totalLength = 0;
		foreach($packetBuffers as $buffer){
			//varint length prefix + packet buffer
			$length = strlen($buffer);
			$totalLength += ((int) log($length, 128)) + 1 + $length;
		}

		foreach($targetsByCompressor as $compressorId => $compressorTargets){
			$compressor = $compressors[$compressorId];

			$threshold = $compressor->getCompressionThreshold();
			if(count($compressorTargets) > 1 && $threshold !== null){
				if($totalLength >= $threshold){
					foreach($compressorTargets as $target){
						$target->checkSendable($packets);
					}
					//do not prepare shared batch unless we're sure it will be compressed
					$batch = $this->server->prepareBatch(NetworkSession::encodeBatch($packetBuffers), $compressor, pulse: PulseZones::$playerNetworkSendCompressBroadcast);
					foreach($compressorTargets as $target){
						$target->queueCompressed($batch);
					}
					continue;
				}
			}
			foreach($compressorTargets as $target){
				$target->addEncodedToSendBuffer($encodedPackets, $packetBuffers);
			}
		}
	}

	/**
	 * @param (ClientboundPacket|EncodedPacket)[] $packets
	 * @throws \InvalidArgumentException
	 */
	private static function checkClientbound(array $packets) : void{
		foreach($packets as $packet){
			if($packet instanceof EncodedPacket && !EncodedPacket::isClientbound($packet->getId())){
				throw new \InvalidArgumentException("Clients do not accept " . $packet->getName() . " packets");
			}
		}
	}
}
