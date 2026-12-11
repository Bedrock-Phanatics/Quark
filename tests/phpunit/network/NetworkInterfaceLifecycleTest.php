<?php

declare(strict_types=1);

namespace quark\network;

use PHPUnit\Framework\TestCase;
use quark\event\EventPriority;
use quark\event\HandlerListManager;
use quark\event\RegisteredListener;
use quark\event\server\NetworkInterfaceUnregisterEvent;
use quark\plugin\Plugin;
use quark\pulse\internal\PulseZones;
use quark\pulse\Pulse;

final class NetworkInterfaceLifecycleTest extends TestCase{
	public function testReentrantUnregisterShutsDownEvenIfTheListenerFails() : void{
		Pulse::reset();
		PulseZones::init();
		$network = new Network(self::createStub(\Logger::class));
		$network->setName("test");
		$interface = $this->createMock(AdvancedNetworkInterface::class);
		$interface->expects(self::once())->method("shutdown");
		$interface->expects(self::never())->method("sendRawPacket");
		self::assertTrue($network->registerInterface($interface));

		$failure = new \RuntimeException("Listener failed");
		$calls = 0;
		$listener = new RegisteredListener(
			static function(NetworkInterfaceUnregisterEvent $event) use ($network, $interface, $failure, &$calls) : void{
				self::assertSame($interface, $event->getInterface());
				self::assertSame(1, ++$calls);
				$network->unregisterInterface($interface);
				throw $failure;
			},
			EventPriority::NORMAL,
			$this->createMock(Plugin::class),
			false,
			Pulse::zone("test.network_unregister")
		);
		$list = HandlerListManager::global()->getListFor(NetworkInterfaceUnregisterEvent::class);
		$list->register($listener);
		try{
			try{
				$network->unregisterInterface($interface);
				self::fail("Expected unregister listener failure");
			}catch(\RuntimeException $e){
				self::assertSame($failure, $e);
			}
			self::assertSame([], $network->getInterfaces());
			$network->sendPacket("127.0.0.1", 19132, "test");
		}finally{
			$list->unregister($listener);
			Pulse::reset();
		}
	}
}
