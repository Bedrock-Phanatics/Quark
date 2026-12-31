<?php

declare(strict_types=1);

namespace quark\item;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\ReleaseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use quark\block\BlockIdentifier;
use quark\block\BlockTypeIds;
use quark\block\custom\UnknownCustomBlock;
use quark\block\tile\dispenser\ArmorDispensableItem;
use quark\data\bedrock\block\BlockStateData;
use quark\entity\animation\Animation;
use quark\entity\animation\HurtAnimation;
use quark\entity\Attribute;
use quark\entity\AttributeMap;
use quark\entity\effect\EffectManager;
use quark\entity\Entity;
use quark\entity\EntitySizeInfo;
use quark\entity\HungerManager;
use quark\entity\Living;
use quark\entity\Location;
use quark\entity\projectile\Arrow;
use quark\event\entity\EntityDamageByEntityEvent;
use quark\event\entity\EntityDamageEvent;
use quark\event\EventPriority;
use quark\event\HandlerListManager;
use quark\event\RegisteredListener;
use quark\inventory\ArmorInventory;
use quark\inventory\CallbackInventoryListener;
use quark\inventory\CreativeInventory;
use quark\inventory\Hotbar;
use quark\inventory\SimpleInventory;
use quark\inventory\transaction\action\CreateItemAction;
use quark\inventory\transaction\action\SlotChangeAction;
use quark\inventory\transaction\TransactionValidationException;
use quark\item\custom\CustomSword;
use quark\item\enchantment\ItemEnchantmentTags;
use quark\item\enchantment\VanillaEnchantments;
use quark\math\AxisAlignedBB;
use quark\math\RayTraceResult;
use quark\math\Vector2;
use quark\math\Vector3;
use quark\network\mcpe\CombatTrace;
use quark\network\mcpe\handler\InGamePacketHandler;
use quark\network\mcpe\InventoryManager;
use quark\network\mcpe\NetworkSession;
use quark\network\mcpe\PacketSender;
use quark\player\GameMode;
use quark\player\Player;
use quark\player\PlayerInventoryType;
use quark\player\PlayerInventoryWindow;
use quark\plugin\Plugin;
use quark\pulse\internal\PulseZones;
use quark\pulse\Pulse;
use quark\Server;
use quark\ServerConfigGroup;
use quark\utils\Config;
use quark\world\Position;
use quark\world\sound\EntityAttackNoDamageSound;
use quark\world\sound\Sound;
use quark\world\World;
use quark\world\WorldManager;
use function array_column;

final class CustomEquipmentTest extends TestCase{
	private EquipmentTestPlayer $attacker;
	private EquipmentTestVictim $victim;
	private ?Arrow $arrow = null;
	private World&MockObject $world;
	private Plugin $plugin;

	protected function setUp() : void{
		$server = $this->createMock(Server::class);
		$config = self::createStub(Config::class);
		$config->method("getNested")->willReturn(true);
		$server->method("getConfigGroup")->willReturn(new ServerConfigGroup($config));
		$this->world = $this->createMock(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("getServer")->willReturn($server);
		$this->attacker = new \ReflectionClass(EquipmentTestPlayer::class)->newInstanceWithoutConstructor();
		$this->attacker->initialize($server, $this->world, $this->createMock(\Logger::class));
		$this->victim = new \ReflectionClass(EquipmentTestVictim::class)->newInstanceWithoutConstructor();
		$this->victim->initialize($this->world);
		$manager = $this->createMock(WorldManager::class);
		$manager->method("findEntity")->willReturnCallback(fn(int $id) : ?Entity => match($id){
			1 => $this->attacker,
			3 => $this->arrow,
			default => null
		});
		$server->method("getWorldManager")->willReturn($manager);
		$this->plugin = $this->createMock(Plugin::class);
	}

	protected function tearDown() : void{
		HandlerListManager::global()->unregisterAll($this->plugin);
	}

	/** @param \Closure(EntityDamageByEntityEvent) : void $callback */
	private function listen(\Closure $callback) : void{
		HandlerListManager::global()->getListFor(EntityDamageByEntityEvent::class)->register(new RegisteredListener($callback, EventPriority::NORMAL, $this->plugin, true, Pulse::zone("custom-items.test")));
	}

	private function sword() : CustomSword{
		return new CustomSword(new ItemIdentifier(ItemTypeIds::newId()), "Ruby Sword", 9, 100);
	}

	private function helmet() : Armor{
		return new Armor(new ItemIdentifier(ItemTypeIds::newId()), "Ruby Helmet", new ArmorTypeInfo(3, 100, ArmorInventory::SLOT_HEAD, material: VanillaArmorMaterials::DIAMOND()), [ItemEnchantmentTags::HELMET]);
	}

	public function testCloseUpwardHitCanReachTheTopOfTheTarget() : void{
		$this->victim->setTestDistance(0.4);
		$this->attacker->aim(0, -50);
		self::assertTrue($this->attacker->attackEntity($this->victim));
	}

	public function testAttackBehindPlayerIsRejected() : void{
		$this->attacker->aim(180, 0);
		self::assertFalse($this->attacker->attackEntity($this->victim));
	}

	public function testHitboxDoesNotExtendInteractionRange() : void{
		$this->victim->setTestDistance(8.1);
		self::assertFalse($this->attacker->attackEntity($this->victim));
	}

	public function testRejectedReleaseEndsItemUse() : void{
		$this->attacker->setUsingItem(true);
		$handler = new InGamePacketHandler($this->attacker, $this->createMock(NetworkSession::class), $this->createMock(InventoryManager::class));
		$data = ReleaseItemTransactionData::new(
			[], ReleaseItemTransactionData::ACTION_RELEASE, 9, ItemStackWrapper::legacy(ItemStack::null()), Vector3::zero(), HandSlot::MAINHAND
		);
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $data)));
		self::assertFalse($this->attacker->isUsingItem());
	}

	public function testRejectedSlotDoesNotAttackWithPreviousWeapon() : void{
		$this->attacker->getInventory()->setItem(0, $this->sword());
		$this->world->method("getEntity")->willReturn($this->victim);
		$manager = $this->createMock(InventoryManager::class);
		$manager->expects(self::once())->method("syncSelectedHotbarSlot");
		$handler = new InGamePacketHandler($this->attacker, $this->createMock(NetworkSession::class), $manager);
		$data = UseItemOnEntityTransactionData::new(
			[], 2, UseItemOnEntityTransactionData::ACTION_ATTACK, 9, HandSlot::MAINHAND,
			ItemStackWrapper::legacy(ItemStack::null()), Vector3::zero(), Vector3::zero()
		);
		$health = $this->victim->getHealth();
		self::assertTrue($handler->handleInventoryTransaction(InventoryTransactionPacket::create(0, null, $data)));
		self::assertSame($health, $this->victim->getHealth());
	}

	public function testAttackRunsOnceAndConsumesDurabilityOnce() : void{
		$this->attacker->setMainHandItem($this->sword());
		$calls = 0;
		$this->listen(static function(EntityDamageByEntityEvent $event) use (&$calls) : void{ ++$calls; });
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertSame(11.0, $this->victim->getHealth());
		self::assertSame(1, $calls);
		$item = $this->attacker->getMainHandItem();
		self::assertInstanceOf(CustomSword::class, $item);
		self::assertSame(1, $item->getDamage());
		self::assertSame(1, $this->victim->knockbacks);
	}

	public function testKnockbackEnchantmentUsesOneImpulseAndRespectsCooldown() : void{
		$this->attacker->setMainHandItem($this->sword()->addEnchantment(VanillaEnchantments::KNOCKBACK(), 2));
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertFalse($this->attacker->attackEntity($this->victim));
		self::assertSame(1, $this->victim->knockbacks);
		self::assertSame(1.2, $this->victim->getMotion()->z);
		self::assertSame(0.4, $this->victim->getMotion()->y);
	}

	public function testPluginCanOverrideTheWholeEnchantedImpulse() : void{
		$this->attacker->setMainHandItem($this->sword()->addEnchantment(VanillaEnchantments::KNOCKBACK(), 1));
		$this->listen(static function(EntityDamageByEntityEvent $event) : void{
			self::assertSame(0.7, $event->getKnockBack());
			$event->setKnockBack(0.25);
		});
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertSame(1, $this->victim->knockbacks);
		self::assertSame(0.25, $this->victim->getMotion()->z);
	}

	public function testDisabledKnockbackPreservesExistingMotion() : void{
		$this->attacker->setMainHandItem($this->sword()->addEnchantment(VanillaEnchantments::KNOCKBACK(), 2));
		$motion = new Vector3(0.2, 0.3, 0);
		$this->victim->setMotion($motion);
		$this->listen(static function(EntityDamageByEntityEvent $event) : void{ $event->setKnockBack(0.0); });
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertTrue($motion->equals($this->victim->getMotion()));

		HandlerListManager::global()->unregisterAll($this->plugin);
		$this->victim->resetAttackState();
		$resistance = $this->victim->getAttributeMap()->get(Attribute::KNOCKBACK_RESISTANCE);
		self::assertNotNull($resistance);
		$resistance->setValue(1.0);
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertSame(1, $this->victim->knockbacks);
		self::assertTrue($motion->equals($this->victim->getMotion()));
	}

	/** @return \Generator<string, array{bool}> */
	public static function arrowOwners() : \Generator{
		yield "dispenser" => [false];
		yield "player" => [true];
	}

	/** @dataProvider arrowOwners */
	public function testPunchUsesDamageEventAndDoesNotPushOnCancellation(bool $hasOwner) : void{
		$arrow = new class($this->world) extends Arrow{
			public function __construct(World $world){ // @phpstan-ignore constructor.missingParentCall (bypass entity init)
				$this->id = 3;
				$this->server = $world->getServer();
				$this->location = new Location(0.2, 64, 0.5, $world, 0, 0);
				$this->motion = new Vector3(0, 0, 1);
				$this->setPunchKnockback(2);
			}

			public function hit(Living $victim) : void{
				$this->onHitEntity($victim, new RayTraceResult(new AxisAlignedBB(0, 0, 0, 1, 1, 1), 0, Vector3::zero()));
			}

			public function flagForDespawn() : void{}
			public function __destruct(){}
		};
		$this->arrow = $arrow;
		if($hasOwner){
			$arrow->setOwningEntity($this->attacker);
		}
		$this->listen(static function(EntityDamageByEntityEvent $event) : void{ $event->cancel(); });
		$arrow->hit($this->victim);
		self::assertSame(0, $this->victim->knockbacks);
		self::assertSame(0.0, $this->victim->getMotion()->lengthSquared());

		HandlerListManager::global()->unregisterAll($this->plugin);
		$arrow->hit($this->victim);
		self::assertSame(1, $this->victim->knockbacks);
		self::assertSame(0.0, $this->victim->getMotion()->x);
		self::assertSame(1.6, $this->victim->getMotion()->z);
		self::assertSame(0.5, $this->victim->getMotion()->y);
	}

	public function testCancelledAttackPreservesBothInventoriesAndHealth() : void{
		$this->world->expects(self::once())->method("addSound")->with(self::anything(), self::isInstanceOf(EntityAttackNoDamageSound::class));
		$sword = $this->sword();
		$armor = $this->helmet();
		$this->attacker->setMainHandItem($sword);
		$this->victim->getArmorInventory()->setHelmet($armor);
		$this->listen(static function(EntityDamageByEntityEvent $event) : void{ $event->cancel(); });
		self::assertFalse($this->attacker->attackEntity($this->victim));
		self::assertSame(20.0, $this->victim->getHealth());
		self::assertTrue($sword->equalsExact($this->attacker->getMainHandItem()));
		self::assertTrue($armor->equalsExact($this->victim->getArmorInventory()->getHelmet()));
		self::assertSame(0, $this->victim->knockbacks);
	}

	public function testEquipmentChangedDuringEventIsNotOverwritten() : void{
		$this->attacker->setMainHandItem($this->sword());
		$replacement = VanillaItems::STICK();
		$this->listen(function(EntityDamageByEntityEvent $event) use ($replacement) : void{ $this->attacker->setMainHandItem($replacement); });
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertSame(11.0, $this->victim->getHealth());
		self::assertTrue($replacement->equalsExact($this->attacker->getMainHandItem()));
	}

	public function testCriticalHitAndSharpnessUseExistingModifiers() : void{
		$sword = $this->sword()->addEnchantment(VanillaEnchantments::SHARPNESS(), 2);
		$this->attacker->setMainHandItem($sword);
		$this->attacker->fallDistance = 1;
		$event = null;
		$this->listen(static function(EntityDamageByEntityEvent $source) use (&$event) : void{ $event = $source; });
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertInstanceOf(EntityDamageByEntityEvent::class, $event);
		self::assertGreaterThan(0.0, $event->getModifier(EntityDamageEvent::MODIFIER_WEAPON_ENCHANTMENTS));
		self::assertSame(($event->getBaseDamage() + $event->getModifier(EntityDamageEvent::MODIFIER_WEAPON_ENCHANTMENTS)) / 2, $event->getModifier(EntityDamageEvent::MODIFIER_CRITICAL));
	}

	public function testReducedBaseDamageDoesNotLetRepeatedCriticalHitsBypassCooldown() : void{
		$first = new EntityDamageByEntityEvent($this->attacker, $this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 7.0);
		$this->listen(static function(EntityDamageByEntityEvent $event) use ($first) : void{
			if($event === $first){
				$event->setBaseDamage(6.9125);
			}
		});
		$this->victim->attack($first);
		self::assertSame(6.9125, $first->getBaseDamage());

		$critical = new EntityDamageByEntityEvent($this->attacker, $this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 7.0, [EntityDamageEvent::MODIFIER_CRITICAL => 3.5]);
		$this->victim->attack($critical);
		self::assertTrue($critical->isCancelled());

		$stronger = new EntityDamageByEntityEvent($this->attacker, $this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 9.0);
		$this->victim->attack($stronger);
		self::assertFalse($stronger->isCancelled());
		self::assertSame(-7.0, $stronger->getModifier(EntityDamageEvent::MODIFIER_PREVIOUS_DAMAGE_COOLDOWN));
		self::assertSame(2.0, $stronger->getFinalDamage());
	}

	#[TestWith([21.0, 3.0, false])]
	#[TestWith([25.0, 1.0, true])]
	public function testTotemOnlyTriggersForLethalDamageAfterAbsorption(float $damage, float $health, bool $consumed) : void{
		$player = $this->attacker;
		$player->setOffHandItem(VanillaItems::TOTEM());
		$player->setAbsorption(4.0);
		$player->attack(new EntityDamageEvent($player, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage));
		self::assertSame($health, $player->getHealth());
		self::assertSame($consumed, $player->getOffHandItem()->isNull());
		if(!$consumed){
			self::assertSame(0.0, $player->getAbsorption());
		}
	}

	#[TestWith([0.0, 6.0, 20.0])]
	#[TestWith([4.0, 2.0, 20.0])]
	#[TestWith([6.0, 0.0, 20.0])]
	#[TestWith([9.0, 0.0, 17.0])]
	#[TestWith([30.0, 0.0, 0.0])]
	public function testAttackConsumesAbsorptionBeforeHealth(float $damage, float $absorption, float $health) : void{
		(new \ReflectionProperty(Entity::class, "justCreated"))->setValue($this->victim, false);
		$this->world->expects($health === 0.0 ? self::once() : self::never())->method("dropExperience");
		$this->victim->setAbsorption(6);
		$this->victim->attack(new EntityDamageEvent($this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage));
		self::assertSame($absorption, $this->victim->getAbsorption());
		self::assertSame($health, $this->victim->getHealth());
		self::assertSame($health > 0, $this->victim->isAlive());
	}

	public function testCombatTraceCapturesOutcomesAndWraps() : void{
		self::assertFalse(CombatTrace::$enabled);
		$this->attacker->aim(180, 0);
		self::assertFalse($this->attacker->attackEntity($this->victim));
		self::assertSame([], CombatTrace::entries());
		CombatTrace::$enabled = true;
		try{
			self::assertFalse($this->attacker->attackEntity($this->victim));
			$this->attacker->aim(0, 0);
			$mode = new \ReflectionProperty(Player::class, "gamemode");
			$mode->setValue($this->attacker, GameMode::SPECTATOR);
			self::assertFalse($this->attacker->attackEntity($this->victim));
			$mode->setValue($this->attacker, GameMode::SURVIVAL);
			self::assertTrue($this->attacker->attackEntity($this->victim));
			self::assertFalse($this->attacker->attackEntity($this->victim));
			$this->victim->resetAttackState();
			$this->listen(static function(EntityDamageByEntityEvent $source) : void{ $source->cancel(); });
			self::assertFalse($this->attacker->attackEntity($this->victim));
			$this->victim->setHealth(0);
			self::assertFalse($this->attacker->attackEntity($this->victim));
			$entries = CombatTrace::entries();
			self::assertSame(["reach", "pvp", "accepted", "cooldown", "plugin", "dead"], array_column($entries, "reason"));
			self::assertFalse($entries[0]->reach);
			self::assertTrue($entries[2]->reach);
			self::assertSame(1, $entries[2]->attackerId);
			self::assertSame(2, $entries[2]->targetId);
			self::assertTrue($entries[2]->knockback);
			self::assertFalse($entries[3]->knockback);
			self::assertSame(1.0, $entries[2]->finalDamage);
			self::assertNull($entries[2]->victimFlushNs);
			for($i = 0; $i < 4093; ++$i){
				$this->attacker->attackEntity($this->victim);
			}
			$wrapped = CombatTrace::entries();
			self::assertCount(4096, $wrapped);
			self::assertSame($entries[3], $wrapped[0]);
			self::assertSame("dead", $wrapped[4095]->reason);
		}finally{
			CombatTrace::$enabled = false;
			CombatTrace::clear();
		}
	}

	public function testZeroDamageHitFlushesAfterMotionAndHurt() : void{
		$target = new \ReflectionClass(EquipmentTestPlayer::class)->newInstanceWithoutConstructor();
		$target->initialize($this->world->getServer(), $this->world, $this->createMock(\Logger::class));
		$attackerSession = $this->createMock(NetworkSession::class);
		$victimSession = $this->createMock(NetworkSession::class);
		$this->attacker->connect($attackerSession);
		$target->connect($victimSession, 2);
		$this->listen(static function(EntityDamageByEntityEvent $source) : void{ $source->setBaseDamage(0); });
		$victimSession->expects(self::once())->method("sendDataPacket")->with(self::isInstanceOf(SetActorMotionPacket::class))->willReturn(true);
		foreach([[$attackerSession, false], [$victimSession, true]] as [$session, $victim]){
			$session->expects(self::once())->method("flushLatencySensitiveOutput")->with($victim)->willReturnCallback(static function() use ($target) : void{
				self::assertSame(1, $target->hurts);
				self::assertGreaterThan(0, $target->getMotion()->z);
			});
		}
		self::assertTrue($this->attacker->attackEntity($target));
		self::assertSame(20.0, $target->getHealth());
	}

	private static function input(Vector3 $position) : PlayerAuthInputPacket{
		return PlayerAuthInputPacket::create(
			$position, 0, 0, 0, 0, 0, new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS),
			InputMode::MOUSE_KEYBOARD, PlayMode::NORMAL, InteractionMode::TOUCH, new Vector2(0, 0), 123, Vector3::zero(),
			null, null, null, null, 0, 0, Vector3::zero(), new Vector2(0, 0)
		);
	}

	public function testStrongerFollowUpTracesMovementAndActualFlushes() : void{
		PulseZones::init();
		$target = new \ReflectionClass(EquipmentTestPlayer::class)->newInstanceWithoutConstructor();
		$target->initialize($this->world->getServer(), $this->world, $this->createMock(\Logger::class));
		$this->attacker->setMainHandItem($this->sword());
		foreach([$this->attacker, $target] as $i => $player){
			$session = new \ReflectionClass(NetworkSession::class)->newInstanceWithoutConstructor();
			$sender = $this->createMock(PacketSender::class);
			$sender->expects(self::once())->method("send");
			foreach(["sender" => $sender, "compressedQueue" => new \SplQueue(), "latencySensitiveFlushEnabled" => true, "sendBuffer" => ["feedback"]] as $key => $value){
				(new \ReflectionProperty(NetworkSession::class, $key))->setValue($session, $value);
			}
			$player->connect($session, $i + 1);
		}
		$target->startHitCooldown();
		$this->world->method("isInLoadedTerrain")->willReturn(true);
		$handler = new InGamePacketHandler($target, $target->getNetworkSession(), $this->createMock(InventoryManager::class));
		CombatTrace::$enabled = true;
		try{
			self::assertTrue($handler->handlePlayerAuthInput(self::input(new Vector3(0, 65.62, 2.5))));
			(new \ReflectionMethod(Entity::class, "broadcastMovement"))->invoke($target);
			self::assertTrue($this->attacker->attackEntity($target));
			$hit = CombatTrace::entries()[0];
			self::assertSame("accepted", $hit->reason);
			self::assertSame(4.0, $hit->finalDamage);
			self::assertFalse($hit->knockback);
			self::assertNotNull($hit->inputAgeNs);
			self::assertNotNull($hit->broadcastAgeNs);
			self::assertGreaterThanOrEqual($hit->broadcastAgeNs, $hit->inputAgeNs);
			self::assertGreaterThanOrEqual($hit->timeNs, $hit->attackerFlushNs);
			self::assertGreaterThanOrEqual($hit->timeNs, $hit->victimFlushNs);
		}finally{
			CombatTrace::$enabled = false;
			CombatTrace::clear();
		}
	}

	public function testIdenticalAuthInputRetriesAfterRateRejection() : void{
		PulseZones::init();
		$this->world->method("isInLoadedTerrain")->willReturn(true);
		$handler = new InGamePacketHandler($this->attacker, $this->createMock(NetworkSession::class), $this->createMock(InventoryManager::class));
		$packet = self::input(new Vector3(1, 65.62, 0));
		$budget = new \ReflectionProperty(Player::class, "moveRateLimit");
		$budget->setValue($this->attacker, 0.0);
		self::assertTrue($handler->handlePlayerAuthInput($packet));
		self::assertSame(0.0, $this->attacker->getPosition()->x);
		$budget->setValue($this->attacker, 3.0);
		self::assertTrue($handler->handlePlayerAuthInput($packet));
		self::assertSame(1.0, $this->attacker->getPosition()->x);
		self::assertTrue($handler->handlePlayerAuthInput($packet));
		self::assertSame(2.0, $budget->getValue($this->attacker));
	}

	public function testArmorModifiersDoNotCloneEquipmentEvenOnCooldown() : void{
		$helmet = new class(new ItemIdentifier(ItemTypeIds::newId()), "Helmet", new ArmorTypeInfo(3, 100, ArmorInventory::SLOT_HEAD), [ItemEnchantmentTags::HELMET]) extends Armor{
			public static int $clones = 0;
			public function __clone(){
				++self::$clones;
				parent::__clone();
			}
		};
		$helmet->addEnchantment(VanillaEnchantments::PROTECTION(), 1);
		$this->victim->getArmorInventory()->setHelmet($helmet);
		$helmet::$clones = 0;
		self::assertSame(3, $this->victim->getArmorPoints());
		self::assertSame(1, $this->victim->getHighestArmorEnchantmentLevel(VanillaEnchantments::PROTECTION()));
		$event = new EntityDamageEvent($this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 10);
		$this->victim->applyDamageModifiers($event);
		self::assertSame(-1.2, $event->getModifier(EntityDamageEvent::MODIFIER_ARMOR));
		self::assertSame(-8.8 * 0.04, $event->getModifier(EntityDamageEvent::MODIFIER_ARMOR_ENCHANTMENTS));
		$this->victim->setLastDamageCause($event);
		(new \ReflectionProperty(Living::class, "attackTime"))->setValue($this->victim, 5);
		$repeat = new EntityDamageEvent($this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 10);
		$this->victim->attack($repeat);
		self::assertTrue($repeat->isCancelled());
		self::assertSame(-10.0, $repeat->getModifier(EntityDamageEvent::MODIFIER_PREVIOUS_DAMAGE_COOLDOWN));
		self::assertTrue($repeat->isApplicable(EntityDamageEvent::MODIFIER_ARMOR_ENCHANTMENTS));
		self::assertSame(0, $helmet::$clones);
	}

	public function testCustomAndVanillaArmorUseSameDamageAndDurabilityRules() : void{
		foreach([$this->helmet(), VanillaItems::DIAMOND_HELMET()] as $helmet){
			$victim = new \ReflectionClass(EquipmentTestVictim::class)->newInstanceWithoutConstructor();
			$victim->initialize($this->world);
			$victim->getArmorInventory()->setHelmet($helmet);
			$event = new EntityDamageEvent($victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
			$victim->attack($event);
			self::assertEqualsWithDelta(12.96, $victim->getHealth(), 0.00001);
			$damaged = $victim->getArmorInventory()->getHelmet();
			self::assertInstanceOf(Armor::class, $damaged);
			self::assertSame(2, $damaged->getDamage());
		}
		$this->victim->getArmorInventory()->setHelmet($this->helmet());
		$this->victim->getArmorInventory()->setChestplate(VanillaItems::DIAMOND_CHESTPLATE());
		$event = new EntityDamageEvent($this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
		$this->victim->attack($event);
		self::assertEqualsWithDelta(15.52, $this->victim->getHealth(), 0.00001);
	}

	public function testArmorPointsAreCappedAtVanillaMaximum() : void{
		$inventory = $this->victim->getArmorInventory();
		foreach([ArmorInventory::SLOT_HEAD, ArmorInventory::SLOT_CHEST, ArmorInventory::SLOT_LEGS, ArmorInventory::SLOT_FEET] as $slot){
			$tag = [ItemEnchantmentTags::HELMET, ItemEnchantmentTags::CHESTPLATE, ItemEnchantmentTags::LEGGINGS, ItemEnchantmentTags::BOOTS][$slot];
			$inventory->setItem($slot, new Armor(new ItemIdentifier(ItemTypeIds::newId()), "Heavy", new ArmorTypeInfo(10, 100, $slot), [$tag]));
		}
		self::assertSame(40, $this->victim->getArmorPoints());
		$event = new EntityDamageEvent($this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 10);
		$this->victim->attack($event);
		self::assertEqualsWithDelta(-8.0, $event->getModifier(EntityDamageEvent::MODIFIER_ARMOR), 0.00001);
		self::assertEqualsWithDelta(18.0, $this->victim->getHealth(), 0.00001);
	}

	public function testProtectionAndBreakageUseNativeArmorPathAndCallbacks() : void{
		$helmet = $this->helmet()->addEnchantment(VanillaEnchantments::PROTECTION(), 4);
		self::assertInstanceOf(Armor::class, $helmet);
		$helmet->setDamage(99);
		$this->victim->getArmorInventory()->setHelmet($helmet);
		$changes = 0;
		$this->victim->getArmorInventory()->getListeners()->add(CallbackInventoryListener::onAnyChange(static function() use (&$changes) : void{ ++$changes; }));
		$event = new EntityDamageEvent($this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
		$this->victim->attack($event);
		self::assertLessThan(0.0, $event->getModifier(EntityDamageEvent::MODIFIER_ARMOR_ENCHANTMENTS));
		self::assertTrue($this->victim->getArmorInventory()->getHelmet()->isNull());
		self::assertSame(1, $changes);
	}

	public function testProtectedModifierOnlyAffectsProtectedDamage() : void{
		$event = new EntityDamageEvent($this->victim, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 10);
		$event->setModifier(-8, EntityDamageEvent::MODIFIER_ARMOR);
		$event->addProtectedDamage(3);
		$event->setModifier(2, EntityDamageEvent::MODIFIER_PROTECTED_DAMAGE);
		self::assertSame(2.0, $event->getFinalDamageWithoutProtected());
		self::assertSame(7.0, $event->getFinalDamage());
		$event->setModifier(-5, EntityDamageEvent::MODIFIER_PROTECTED_DAMAGE);
		self::assertSame(2.0, $event->getFinalDamage());
	}

	public function testPvpCooldownDoesNotPlayAnotherImpact() : void{
		$target = new \ReflectionClass(EquipmentTestPlayer::class)->newInstanceWithoutConstructor();
		$target->initialize($this->world->getServer(), $this->world, $this->createMock(\Logger::class));
		$target->startHitCooldown();
		$this->world->expects(self::never())->method("addSound");
		self::assertFalse($this->attacker->attackEntity($target));
		self::assertSame(20.0, $target->getHealth());
	}

	public function testDamageCooldownRejectsRepeatedHitWithoutDurabilityCost() : void{
		$this->attacker->setMainHandItem($this->sword());
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertFalse($this->attacker->attackEntity($this->victim));
		self::assertSame(11.0, $this->victim->getHealth());
		$held = $this->attacker->getMainHandItem();
		self::assertInstanceOf(CustomSword::class, $held);
		self::assertSame(1, $held->getDamage());
	}

	public function testWrongSlotAndOverstackedArmorFailTransactionValidation() : void{
		$armor = $this->helmet();
		$inventory = $this->victim->getArmorInventory();
		$window = new PlayerInventoryWindow($this->attacker, $inventory, PlayerInventoryType::ARMOR);
		new \ReflectionProperty(Player::class, "permanentWindows")->setValue($this->attacker, [PlayerInventoryType::ARMOR->name => $window]);
		foreach([[ArmorInventory::SLOT_CHEST, $armor], [ArmorInventory::SLOT_HEAD, (clone $armor)->setCount(2)]] as [$slot, $target]){
			try{
				(new SlotChangeAction($window, $slot, VanillaItems::AIR(), $target))->validate($this->attacker);
				self::fail("Invalid armor equip accepted");
			}catch(TransactionValidationException){ }
		}
		(new SlotChangeAction($window, ArmorInventory::SLOT_HEAD, VanillaItems::AIR(), $armor))->validate($this->attacker);
		self::assertTrue($inventory->getHelmet()->isNull());
	}

	public function testDispenserEquipsOneItemAndConsumesOne() : void{
		$this->world->method("getNearbyEntities")->willReturn([$this->victim, $this->attacker]);
		$this->world->expects(self::once())->method("dropItem");
		$inventory = new SimpleInventory(9);
		$inventory->setItem(0, $this->helmet()->setCount(2));
		$dispenser = new ArmorDispensableItem(ArmorInventory::SLOT_HEAD);
		self::assertTrue($dispenser->dispense(new Position(0, 64, 0, $this->world), $inventory, 0, new Vector3(0, 64, 1), 3));
		self::assertSame(1, $inventory->getItem(0)->getCount());
		//mobs that would not save the armor are skipped
		self::assertTrue($this->victim->getArmorInventory()->getHelmet()->isNull());
		self::assertInstanceOf(Armor::class, $this->attacker->getArmorInventory()->getHelmet());
		self::assertSame(1, $this->attacker->getArmorInventory()->getHelmet()->getCount());
		//an occupied slot drops the item instead
		self::assertTrue($dispenser->dispense(new Position(0, 64, 0, $this->world), $inventory, 0, new Vector3(0, 64, 1), 3));
		self::assertTrue($inventory->getItem(0)->isNull());
	}

	public function testArmorEquipsFromHandWithNativeSound() : void{
		$helmet = $this->helmet();
		$this->attacker->setMainHandItem($helmet);
		$returned = [];
		self::assertSame(ItemUseResult::SUCCESS, $helmet->onClickAir($this->attacker, new Vector3(0, 0, 1), $returned));
		self::assertTrue($helmet->equalsExact($this->attacker->getArmorInventory()->getHelmet()));
		self::assertTrue($this->attacker->getMainHandItem()->isNull());
		self::assertSame(1, $this->attacker->sounds);
		self::assertSame([], $returned);
	}

	public function testWeaponBreaksOnceOnSuccessfulHit() : void{
		$weapon = $this->sword();
		$weapon->setDamage(99);
		$this->attacker->setMainHandItem($weapon);
		self::assertTrue($this->attacker->attackEntity($this->victim));
		self::assertTrue($this->attacker->getMainHandItem()->isNull());
		self::assertSame(11.0, $this->victim->getHealth());
	}

	public function testPickingBlockWithoutItemKeepsHeldItemInFullInventory() : void{
		$this->world->method("getBlock")->willReturn(new UnknownCustomBlock(new BlockIdentifier(BlockTypeIds::newId()), BlockStateData::current("removed:block", [])));
		$this->attacker->makeCreative();
		$sword = $this->sword();
		$inventory = $this->attacker->getInventory();
		for($i = 0; $i < $inventory->getSize(); ++$i){
			$inventory->setItem($i, VanillaItems::STICK());
		}
		$this->attacker->setMainHandItem($sword);
		self::assertTrue($this->attacker->pickBlock(new Vector3(0, 64, 2), false));
		self::assertTrue($sword->equalsExact($this->attacker->getMainHandItem()));
	}

	public function testCreativeCannotForgeUnlistedItem() : void{
		$this->attacker->makeCreative();
		$this->expectException(TransactionValidationException::class);
		(new CreateItemAction($this->sword()))->validate($this->attacker);
	}
}

/**
 * Runs the real Player::attackEntity() with no socket or live world.
 */
final class EquipmentTestPlayer extends Player{
	public int $sounds = 0;
	public int $hurts = 0;

	public function connect(NetworkSession $session, int $id = 1) : void{
		$this->networkSession = $session;
		$this->id = $id;
		$this->location->z = $id - 1;
		$this->motion = Vector3::zero();
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		$this->location->x += $dx;
		$this->location->y += $dy;
		$this->location->z += $dz;
	}

	public function initialize(Server $server, World $world, \Logger $logger) : void{
		$this->server = $server;
		$this->logger = $logger;
		$this->id = 1;
		$this->username = "Attacker";
		$this->gamemode = GameMode::SURVIVAL;
		$this->networkSession = null;
		$this->location = new Location(0, 64, 0, $world, 0, 0);
		$this->size = $this->getInitialSizeInfo();
		$this->attributeMap = new AttributeMap();
		$this->addAttributes();
		$this->effectManager = new EffectManager($this);
		$this->inventory = new SimpleInventory(36);
		$this->offHandInventory = new SimpleInventory(1);
		$this->hotbar = new Hotbar();
		$this->armorInventory = new ArmorInventory();
		$this->hungerManager = new HungerManager($this);
		$this->creativeInventory = CreativeInventory::getInstance();
	}

	public function makeCreative() : void{ $this->gamemode = GameMode::CREATIVE; }

	public function startHitCooldown() : void{
		$this->id = 2;
		$this->location->z = 2;
		$this->attackTime = 9;
		$this->setLastDamageCause(new EntityDamageEvent($this, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5));
	}

	public function aim(float $yaw, float $pitch) : void{
		$this->location->yaw = $yaw;
		$this->location->pitch = $pitch;
	}

	public function isUnderwater() : bool{ return false; }

	public function broadcastAnimation(Animation $animation, ?array $targets = null) : void{
		if($animation instanceof HurtAnimation){
			++$this->hurts;
		}
	}

	public function broadcastSound(Sound $sound, ?array $targets = null) : void{ ++$this->sounds; }

	public function __destruct(){}
}

final class EquipmentTestVictim extends Living{
	public int $knockbacks = 0;

	public function initialize(World $world) : void{
		$this->id = 2;
		$this->motion = Vector3::zero();
		$this->location = new Location(0, 64, 1, $world, 0, 0);
		$this->size = new EntitySizeInfo(1.8, 0.6);
		$this->recalculateBoundingBox();
		$this->attributeMap = new AttributeMap();
		$this->addAttributes();
		$this->effectManager = new EffectManager($this);
		$this->armorInventory = new ArmorInventory();
	}

	public function getName() : string{ return "Victim"; }

	public function setTestDistance(float $distance) : void{
		$this->location->z = $distance;
		$this->recalculateBoundingBox();
	}

	public function resetAttackState() : void{
		$this->attackTime = 0;
		$this->lastDamageCause = null;
		$this->setHealth(20);
	}

	public function getNetworkTypeId() : string{ return "minecraft:zombie"; }

	protected function getInitialSizeInfo() : EntitySizeInfo{ return new EntitySizeInfo(1.8, 0.6); }

	public function setMotion(Vector3 $motion) : bool{
		++$this->knockbacks;
		return parent::setMotion($motion);
	}

	protected function doHitAnimation() : void{}

	public function broadcastAnimation(Animation $animation, ?array $targets = null) : void{}

	public function broadcastSound(Sound $sound, ?array $targets = null) : void{}

	public function __destruct(){}
}
