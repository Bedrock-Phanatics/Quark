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

namespace quark\event;

use PHPUnit\Framework\TestCase;
use quark\entity\AttributeMap;
use quark\entity\Entity;
use quark\entity\Human;
use quark\entity\HungerManager;
use quark\event\entity\EntityDamageByChildEntityEvent;
use quark\event\entity\EntityDamageEvent;
use quark\event\entity\EntityExhaustEvent;
use quark\event\fixtures\TestChildEvent;
use quark\event\fixtures\TestGrandchildEvent;
use quark\event\fixtures\TestParentEvent;
use quark\plugin\Plugin;
use quark\plugin\PluginException;
use quark\plugin\PluginManager;
use quark\Server;
use quark\world\World;
use quark\world\WorldManager;
use function array_reverse;
use function array_unique;
use function array_values;
use function sort;

final class EventTest extends TestCase{

	private Plugin $mockPlugin;
	private PluginManager $pluginManager;

	protected function setUp() : void{
		HandlerListManager::global()->unregisterAll();

		//TODO: this is a really bad hack and could break any time if PluginManager decides to access its Server field
		//we really need to make it possible to register events without a Plugin or Server context
		$mockServer = $this->createMock(Server::class);
		$this->mockPlugin = self::createStub(Plugin::class);
		$this->mockPlugin->method('isEnabled')->willReturn(true);

		$this->pluginManager = new PluginManager($mockServer);
	}

	public function testDamageSourceLookupFollowsWorldChangesAndRemoval() : void{
		$world = $this->createMock(World::class);
		$victim = $this->createMock(Entity::class);
		$other = $this->createMock(World::class);
		$victim->method("getWorld")->willReturn($world, $world, $other, $other, $other);
		$attacker = $this->createMock(Entity::class);
		$attacker->method("getId")->willReturn(1);
		$projectile = $this->createMock(Entity::class);
		$projectile->method("getId")->willReturn(2);
		foreach([$victim, $attacker, $projectile] as $entity){
			(new \ReflectionProperty(Entity::class, "closed"))->setValue($entity, true);
		}
		$world->method("getEntity")->willReturnMap([[1, $attacker], [2, $projectile]]);
		$world->expects(self::never())->method("getServer");
		$hit = new EntityDamageByChildEntityEvent($attacker, $projectile, $victim, EntityDamageEvent::CAUSE_PROJECTILE, 3);
		self::assertSame($attacker, $hit->getDamager());
		self::assertSame($projectile, $hit->getChild());

		$manager = $this->createMock(WorldManager::class);
		$server = $this->createMock(Server::class);
		$other->method("getServer")->willReturn($server);
		$server->method("getWorldManager")->willReturn($manager);
		$manager->expects(self::exactly(3))->method("findEntity")->willReturn($attacker, null, null);
		self::assertSame($attacker, $hit->getDamager());
		self::assertNull($hit->getChild());
		self::assertNull($hit->getDamager());
	}

	public static function tearDownAfterClass() : void{
		HandlerListManager::global()->unregisterAll();
	}

	public function testHandlerInheritance() : void{
		$expectedOrder = [
			TestGrandchildEvent::class,
			TestChildEvent::class,
			TestParentEvent::class
		];
		$actualOrder = [];

		foreach($expectedOrder as $class){
			$this->pluginManager->registerEvent(
				$class,
				function(TestParentEvent $event) use (&$actualOrder, $class) : void{
					$actualOrder[] = $class;
				},
				EventPriority::NORMAL,
				$this->mockPlugin
			);
		}

		$event = new TestGrandchildEvent();
		$event->call();

		self::assertSame($expectedOrder, $actualOrder, "Expected event handlers to be called from most specific to least specific");
	}

	public function testPriorityOrder() : void{
		$priorities = EventPriority::ALL;
		self::assertSame($priorities, array_values(array_unique($priorities)));
		$sorted = $priorities;
		sort($sorted);
		self::assertSame($sorted, $priorities, "Priority constants must increase in call order");

		$shuffled = array_reverse($priorities);
		$called = [];
		foreach($shuffled as $priority){
			$this->pluginManager->registerEvent(
				TestParentEvent::class,
				function(TestParentEvent $event) use (&$called, $priority) : void{
					$called[] = $priority;
				},
				$priority,
				$this->mockPlugin
			);
		}

		new TestParentEvent()->call();

		self::assertSame($priorities, $called);
	}

	public function testPriorityFromString() : void{
		self::assertSame(EventPriority::EARLIEST, EventPriority::fromString("earliest"));
		self::assertSame(EventPriority::LATE, EventPriority::fromString("Late"));
		self::assertSame(EventPriority::MONITOR, EventPriority::fromString("MONITOR"));

		$this->expectException(\InvalidArgumentException::class);
		EventPriority::fromString("");
	}

	public function testPriorityBeatsInheritanceOrder() : void{
		$called = [];
		$registrations = [
			[TestChildEvent::class, EventPriority::NORMAL],
			[TestParentEvent::class, EventPriority::EARLIEST],
			[TestChildEvent::class, EventPriority::MONITOR]
		];
		foreach($registrations as [$class, $priority]){
			$this->pluginManager->registerEvent(
				$class,
				function(TestParentEvent $event) use (&$called, $class, $priority) : void{
					$called[] = [$class, $priority];
				},
				$priority,
				$this->mockPlugin
			);
		}

		new TestChildEvent()->call();

		self::assertSame([
			[TestParentEvent::class, EventPriority::EARLIEST],
			[TestChildEvent::class, EventPriority::NORMAL],
			[TestChildEvent::class, EventPriority::MONITOR]
		], $called);
	}

	public function testPriorityTagsOnListener() : void{
		$called = new \ArrayObject();
		$listener = new class($called) implements Listener{
			/** @phpstan-param \ArrayObject<int, string> $called */
			public function __construct(private \ArrayObject $called){}

			/** @priority LATEST */
			public function latest(TestParentEvent $event) : void{
				$this->called[] = "latest";
			}

			public function normal(TestParentEvent $event) : void{
				$this->called[] = "normal";
			}

			/** @priority earliest */
			public function earliest(TestParentEvent $event) : void{
				$this->called[] = "earliest";
			}

			/** @priority MONITOR */
			public function monitor(TestParentEvent $event) : void{
				$this->called[] = "monitor";
			}
		};
		$this->pluginManager->registerEvents($listener, $this->mockPlugin);

		new TestParentEvent()->call();

		self::assertSame(["earliest", "normal", "latest", "monitor"], $called->getArrayCopy());
	}

	public function testUnknownPriorityTagIsRejected() : void{
		$listener = new class implements Listener{
			/** @priority INVALID */
			public function handle(TestParentEvent $event) : void{}
		};

		$this->expectException(PluginException::class);
		$this->pluginManager->registerEvents($listener, $this->mockPlugin);
	}

	public function testHumanExhaustionEvent() : void{
		$human = new \ReflectionClass(ExhaustionTestHuman::class)->newInstanceWithoutConstructor();
		$human->initializeAttributes();
		$hunger = new HungerManager($human);
		self::assertSame(0.5, $hunger->exhaust(0.5));

		$calls = 0;
		$this->pluginManager->registerEvent(
			EntityExhaustEvent::class,
			function(EntityExhaustEvent $event) use ($human, &$calls) : void{
				self::assertSame($human, $event->getEntity());
				self::assertSame(EntityExhaustEvent::CAUSE_CUSTOM, $event->getCause());
				self::assertSame(1.0, $event->getAmount());
				$event->setAmount(4.0);
				if(++$calls === 2){
					$event->cancel();
				}
			},
			EventPriority::NORMAL,
			$this->mockPlugin
		);

		self::assertSame(4.0, $hunger->exhaust(1.0));
		self::assertSame(0.5, $hunger->getExhaustion());
		self::assertSame(19.0, $hunger->getSaturation());
		self::assertSame(0.0, $hunger->exhaust(1.0));
		self::assertSame(0.5, $hunger->getExhaustion());
		self::assertSame(19.0, $hunger->getSaturation());
		self::assertSame(2, $calls);
	}
}

final class ExhaustionTestHuman extends Human{
	public function initializeAttributes() : void{
		$this->attributeMap = new AttributeMap();
	}

	public function __destruct(){}
}
