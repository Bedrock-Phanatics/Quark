<?php

declare(strict_types=1);

namespace quark\network\query;

use PHPUnit\Framework\TestCase;
use quark\network\Network;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_sendto;
use function socket_set_option;
use function str_repeat;
use const AF_INET;
use const SO_RCVBUF;
use const SOCK_DGRAM;
use const SOCKET_EADDRINUSE;
use const SOL_SOCKET;
use const SOL_UDP;

final class DedicatedQueryNetworkInterfaceTest extends TestCase{
	public function testFailedBindLeavesNoPublishedSocketAndCanBeRetried() : void{
		$occupant = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		self::assertInstanceOf(\Socket::class, $occupant);
		$socket = new \ReflectionProperty(DedicatedQueryNetworkInterface::class, "socket");
		try{
			self::assertTrue(socket_bind($occupant, "127.0.0.1", 0));
			$address = "";
			$port = 0;
			self::assertTrue(socket_getsockname($occupant, $address, $port));
			$interface = new DedicatedQueryNetworkInterface($address, $port, false, self::createStub(\Logger::class));
			self::assertNull($socket->getValue($interface));
			try{
				$interface->start();
				self::fail("Query socket bound an occupied port");
			}catch(\RuntimeException $e){
				self::assertSame(SOCKET_EADDRINUSE, $e->getCode());
			}
			self::assertNull($socket->getValue($interface));
		}finally{
			socket_close($occupant);
		}
		try{
			$interface->start();
			self::assertInstanceOf(\Socket::class, $socket->getValue($interface));
		}finally{
			$interface->shutdown();
		}
		self::assertNull($socket->getValue($interface));
	}

	public function testFailedSendIsLoggedWithoutThrowing() : void{
		$logger = $this->createMock(\Logger::class);
		$logger->expects(self::once())->method("debug")->with(self::stringContains("Failed to send to 127.0.0.1"));
		$interface = new DedicatedQueryNetworkInterface("127.0.0.1", 0, false, $logger);
		try{
			$interface->start();
			$interface->sendRawPacket("127.0.0.1", 1, str_repeat("q", 65536));
		}finally{
			$interface->shutdown();
		}
	}

	public function testReceiveBudgetLeavesWorkForTheNextTick() : void{
		$interface = new DedicatedQueryNetworkInterface("127.0.0.1", 0, false, self::createStub(\Logger::class));
		$client = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		self::assertInstanceOf(\Socket::class, $client);
		try{
			$interface->start();
			$interface->addRawPacketFilter('/^q$/');
			$received = 0;
			$network = $this->createMock(Network::class);
			$network->expects(self::exactly(65))->method("processRawPacket")->willReturnCallback(static function() use (&$received, $interface) : void{
				if(++$received === 65){
					$interface->shutdown();
				}
			});
			$interface->setNetwork($network);

			$socket = new \ReflectionProperty(DedicatedQueryNetworkInterface::class, "socket")->getValue($interface);
			self::assertInstanceOf(\Socket::class, $socket);
			self::assertTrue(socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, 262144));
			$address = "";
			$port = 0;
			self::assertTrue(socket_getsockname($socket, $address, $port));
			for($i = 0; $i < 65; ++$i){
				self::assertSame(1, socket_sendto($client, "q", 1, 0, $address, $port));
			}

			$interface->tick();
			self::assertSame(64, $received);
			$interface->tick();
		}finally{
			$interface->shutdown();
			socket_close($client);
		}
	}
}
