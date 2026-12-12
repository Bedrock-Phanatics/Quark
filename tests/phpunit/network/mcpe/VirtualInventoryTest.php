<?php

declare(strict_types=1);

namespace quark\network\mcpe;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\InventorySlotPacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\types\InputMode;
use pocketmine\network\mcpe\protocol\types\InteractionMode;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\DropStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\SwapStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseCause as Cause;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseRequestKind as Kind;
use pocketmine\network\mcpe\protocol\VirtualContainerClosePacket;
use pocketmine\network\mcpe\protocol\VirtualContainerOpenPacket;
use quark\block\inventory\window\BlockInventoryWindow;
use quark\inventory\CallbackInventoryListener;
use quark\inventory\Hotbar;
use quark\inventory\Inventory;
use quark\inventory\SimpleInventory;
use quark\inventory\transaction\action\SlotChangeAction;
use quark\inventory\transaction\action\validator\CallbackSlotValidator;
use quark\inventory\transaction\InventoryTransaction;
use quark\inventory\transaction\TransactionValidationException;
use quark\inventory\VirtualInventory;
use quark\inventory\VirtualInventoryInteraction;
use quark\item\Item;
use quark\item\VanillaItems;
use quark\lang\Translatable;
use quark\math\Vector2;
use quark\math\Vector3;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\handler\DeathPacketHandler;
use quark\network\mcpe\handler\InGamePacketHandler;
use quark\network\NetworkSessionManager;
use quark\player\Player;
use quark\player\PlayerInventoryType;
use quark\player\PlayerInventoryWindow;
use quark\plugin\Plugin;
use quark\world\Position;
use Random\Engine\Mt19937;
use Random\Randomizer;
use function array_pop;
use function is_string;
use const PHP_INT_MAX;

final class VirtualInventoryTest extends TestCase{
	private VirtualTestPlayer $player;
	private InventoryManager $manager;
	private InGamePacketHandler $handler;
	private SimpleInventory $main;
	private SimpleInventory $cursor;
	/** @var list<ClientboundPacket> */
	private array $packets = [];
	/** @var list<Item> */
	private array $drops = [];

	protected function setUp() : void{
		[$this->player, $session, $this->manager, $this->handler] = $this->createViewer();
		$this->packets = &$session->packets;
		$this->drops = &$this->player->drops;
		$this->main = $this->player->main;
		$this->cursor = $this->player->cursor;
	}

	/** @return array{VirtualTestPlayer, VirtualTestSession, InventoryManager, InGamePacketHandler} */
	private function createViewer() : array{
		$converter = $this->createMock(TypeConverter::class);
		$converter->method("coreItemStackToNet")->willReturnCallback(static fn(Item $item) : ItemStack => $item->isNull() ?
			ItemStack::null() : new ItemStack($item->getTypeId(), 0, $item->getCount(), 0, ""));
		$session = new VirtualTestSession($converter, $this->createMock(\Logger::class));
		$player = new VirtualTestPlayer($session);
		$session->manager = $manager = new InventoryManager($player, $session);
		$manager->syncAll();
		$session->packets = [];
		return [$player, $session, $manager, new InGamePacketHandler($player, $session, $manager)];
	}
	private function slot(int $container, int $index, ?int $stackId = null, ?int $dynamicId = null) : ItemStackRequestSlotInfo{
		if($stackId === null){
			$location = $this->manager->locateStackRequestSlot($container, $index);
			$stackId = $location === null ? 0 : ($this->manager->getItemStackInfo($location[0]->getInventory(), $location[1])?->getStackId() ?? 0);
		}
		return new ItemStackRequestSlotInfo(new FullContainerName($container, $dynamicId), $index, $stackId);
	}

	private function open(VirtualInventory $menu, ?string $title = null) : VirtualContainerOpenPacket{
		self::assertTrue($menu->open($this->player, $title));
		self::assertCount(1, $this->packets);
		[$packet] = $this->packets;
		$this->packets = [];
		self::assertInstanceOf(VirtualContainerOpenPacket::class, $packet);
		return $packet;
	}

	private function closed(int $id, Cause $cause = Cause::USER_CLOSED) : void{
		$this->handler->handleVirtualContainerClose(VirtualContainerClosePacket::create($id, Kind::CLOSED, $cause));
	}

	/** @param list<ItemStackRequestAction> $actions */
	private function request(int $id, array $actions) : int{
		$this->handler->handleItemStackRequest(ItemStackRequestPacket::create([new ItemStackRequest($id, $actions, [], 0)]));
		$response = $this->packets[0] ?? null;
		$this->packets = [];
		self::assertInstanceOf(ItemStackResponsePacket::class, $response);
		return $response->getResponses()[0]->getResult();
	}

	public function testInitialStacksAndDirtyBatchUpdates() : void{
		$menu = VirtualInventory::create(27, "Shared");
		$menu->setItem(26, VanillaItems::DIAMOND());
		$open = $this->open($menu, "Override");
		self::assertSame("Override", $open->getTitle());
		self::assertCount(27, $open->getSlots());
		self::assertGreaterThan(0, $open->getSlots()[26]->getStackId());
		self::assertSame(0, $open->getSlots()[0]->getStackId());
		$menu->setItems([1 => VanillaItems::APPLE(), 2 => VanillaItems::DIAMOND()]);
		$menu->setItem(1, VanillaItems::APPLE()->setCount(2));
		$this->manager->flushPendingUpdates();
		self::assertCount(2, $this->packets);
		self::assertContainsOnlyInstancesOf(InventorySlotPacket::class, $this->packets);
		$this->packets = [];
		$this->closed($open->getSessionId(), Cause::USER_BUSY);
		self::assertInstanceOf(VirtualContainerClosePacket::class, $this->packets[0]);
		self::assertSame(Kind::CONFIRMED, $this->packets[0]->getKind());
		self::assertSame([], $menu->getViewers());
		self::assertCount(0, $menu->getListeners());
	}

	public function testCloseDeadlineDisconnectsWithoutOpeningADeferredWindow() : void{
		$menu = VirtualInventory::create(1, "Old");
		$replacement = VirtualInventory::create(1, "Next");
		$this->open($menu);
		self::assertTrue($replacement->open($this->player));
		$session = $this->player->getNetworkSession();
		[$request] = $session->takePackets();
		self::assertInstanceOf(VirtualContainerClosePacket::class, $request);
		self::assertSame(Kind::REQUEST, $request->getKind());
		self::assertSame($replacement, $this->player->getCurrentWindow()?->getInventory());
		(new \ReflectionMethod(NetworkSessionManager::class, "expireVirtualCloses"))->invoke($session->deadlines, PHP_INT_MAX);
		self::assertNotNull($session->disconnectReason);
		self::assertSame([], $session->takePackets());
		self::assertSame([], $replacement->getViewers());
	}

	public function testLegacyCloseDeadlineIsCancelledOnlyByTheMatchingAcknowledgement() : void{
		$block = new BlockInventoryWindow($this->player, new SimpleInventory(1), new Position(0, 64, 0, null));
		self::assertTrue($this->player->setCurrentWindow($block));
		$windowId = $this->manager->getCurrentWindowId();
		$session = $this->player->getNetworkSession();
		$session->takePackets();
		$menu = VirtualInventory::create(1, "Next");
		self::assertTrue($menu->open($this->player));
		self::assertTrue($this->manager->hasPendingCloseTimeout());
		$this->handler->handleContainerClose(ContainerClosePacket::create(ContainerIds::INVENTORY, WindowTypes::CONTAINER, false));
		self::assertTrue($this->manager->hasPendingCloseTimeout());
		$this->handler->handleContainerClose(ContainerClosePacket::create($windowId, WindowTypes::CONTAINER, false));
		self::assertFalse($this->manager->hasPendingCloseTimeout());
		self::assertInstanceOf(VirtualContainerOpenPacket::class, array_pop($this->packets));
		(new \ReflectionMethod(NetworkSessionManager::class, "expireVirtualCloses"))->invoke($session->deadlines, PHP_INT_MAX);
		self::assertTrue($session->isConnected());
	}

	public function testOpenAndDirtySyncProtectTheirSnapshotsAcrossSendHooks() : void{
		$menu = VirtualInventory::create(1, "Hooks");
		$menu->setItem(0, VanillaItems::APPLE());
		$session = $this->player->getNetworkSession();
		$session->beforeSend = function(ClientboundPacket $packet) use ($menu, $session) : bool{
			if($packet instanceof VirtualContainerOpenPacket){
				$session->beforeSend = null;
				$this->manager->syncAll();
				$menu->setItem(0, VanillaItems::APPLE()->setCount(2));
				$this->manager->flushPendingUpdates();
			}
			return true;
		};
		self::assertTrue($menu->open($this->player));
		$open = array_pop($this->packets);
		self::assertInstanceOf(VirtualContainerOpenPacket::class, $open);
		self::assertSame(1, $open->getSlots()[0]->getItemStack()->getCount());
		$session->takePackets();
		$session->beforeSend = function(ClientboundPacket $packet) use ($menu, $session) : bool{
			if($packet instanceof InventorySlotPacket){
				$session->beforeSend = null;
				$menu->setItem(0, VanillaItems::APPLE()->setCount(3));
				$this->manager->flushPendingUpdates();
			}
			return true;
		};
		$this->manager->flushPendingUpdates();
		$packets = $session->takePackets();
		self::assertCount(1, $packets);
		[$slot] = $packets;
		self::assertInstanceOf(InventorySlotPacket::class, $slot);
		self::assertSame(3, $slot->item->getItemStack()->getCount());
	}

	public function testSharedSlotRevisionRejectsReentryBeforeTheViewerIsNotified() : void{
		$menu = VirtualInventory::create(1, "Shared revision");
		$menu->setEditable();
		$menu->setItem(0, VanillaItems::APPLE());
		$oldId = 0;
		$response = new \ArrayObject();
		$menu->getListeners()->add(CallbackInventoryListener::onAnyChange(function(Inventory $inventory) use (&$oldId, $response) : void{
			$response->append($this->request(-1, [new TakeStackRequestAction(
				1, $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0, $oldId), $this->slot(ContainerUIIds::CURSOR, 0)
			)]));
		}));
		$oldId = $this->open($menu)->getSlots()[0]->getStackId();
		$menu->setItem(0, VanillaItems::DIAMOND());
		self::assertSame([ItemStackResponse::RESULT_ERROR], $response->getArrayCopy());
		self::assertTrue($this->cursor->isSlotEmpty(0));
		self::assertTrue($menu->getItem(0)->equalsExact(VanillaItems::DIAMOND()));
	}

	public function testChangedStackLimitDuringValidationRejectsBeforeAnySlotWrite() : void{
		$menu = VirtualInventory::create(1, "Validation");
		$menu->setEditable();
		$validations = 0;
		$menu->getSlotValidators()->add(new CallbackSlotValidator(static function(Inventory $inventory, Item $item, int $slot) use (&$validations) : ?TransactionValidationException{
			if(++$validations === 2){
				$inventory->setMaxStackSize(1);
			}
			return null;
		}));
		$this->main->setItem(0, VanillaItems::APPLE()->setCount(8));
		$this->open($menu);
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-1, [new PlaceStackRequestAction(
			8, $this->slot(ContainerUIIds::HOTBAR, 0), $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0)
		)]));
		self::assertSame(8, $this->main->getItem(0)->getCount());
		self::assertTrue($menu->isSlotEmpty(0));
	}

	public function testDuplicateIdsAreRejectedBeforeEitherRequestCanCommit() : void{
		$menu = VirtualInventory::create(1, "Duplicate request");
		$menu->setEditable();
		$menu->setItem(0, VanillaItems::APPLE());
		$this->open($menu);
		$take = new TakeStackRequestAction(1, $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0), $this->slot(ContainerUIIds::CURSOR, 0));
		$request = new ItemStackRequest(-1, [$take], [], 0);
		$this->handler->handleItemStackRequest(ItemStackRequestPacket::create([$request, $request]));
		[$response] = $this->player->getNetworkSession()->takePackets();
		self::assertInstanceOf(ItemStackResponsePacket::class, $response);
		foreach($response->getResponses() as $result){
			self::assertSame(ItemStackResponse::RESULT_ERROR, $result->getResult());
		}
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-1, [$take]));
		self::assertSame(1, $menu->getItem(0)->getCount());
		self::assertTrue($this->cursor->isSlotEmpty(0));
	}

	public function testTransactionCannotCommitAgainFromItsOwnEvent() : void{
		$menu = VirtualInventory::create(1, "Reentrant transaction");
		$menu->setEditable();
		$apple = VanillaItems::APPLE();
		$menu->setItem(0, $apple);
		$this->open($menu);
		$window = $this->player->getCurrentWindow() ?? throw new \LogicException("Missing virtual window");
		$cursor = $this->player->getPermanentWindow(PlayerInventoryType::CURSOR);
		$transaction = new class($this->player, [
			new SlotChangeAction($window, 0, $apple, VanillaItems::AIR()),
			new SlotChangeAction($cursor, 0, VanillaItems::AIR(), $apple)
		]) extends InventoryTransaction{
			public bool $nestedRejected = false;
			protected function callExecuteEvent() : bool{
				try{
					$this->execute();
				}catch(TransactionValidationException){
					$this->nestedRejected = true;
				}
				return true;
			}
		};
		$transaction->execute();
		self::assertTrue($transaction->nestedRejected);
		self::assertTrue($menu->isSlotEmpty(0));
		self::assertTrue($this->cursor->getItem(0)->equalsExact($apple));
	}

	public function testReadonlyCallbackRunsOnceAndOnlyAfterCompleteValidation() : void{
		$menu = VirtualInventory::create(2, "Shop");
		$menu->setItem(0, VanillaItems::DIAMOND()->setCount(8));
		$calls = new \ArrayObject();
		$menu->setInteractionCallback(static function(VirtualInventoryInteraction $interaction) use ($calls) : bool{
			$calls->append($interaction->getSlots());
			self::assertSame([0], $interaction->getSlots());
			self::assertCount(2, $interaction->getActions());
			return true;
		});
		$this->open($menu);
		$source = $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0);
		$cursor = $this->slot(ContainerUIIds::CURSOR, 0);
		$take = new TakeStackRequestAction(1, $source, $cursor);
		$bad = new PlaceStackRequestAction(1, $this->slot(ContainerUIIds::CURSOR, 0, -1), $this->slot(ContainerUIIds::HOTBAR, 99));
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-1, [$take, $bad]));
		self::assertCount(0, $calls);
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-3, [$take]));
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-3, [$take]));
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-5, [
			new TakeStackRequestAction(1, $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0, -5), $cursor)
		]));
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-7, [
			new TakeStackRequestAction(1, $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0, null, 1), $cursor)
		]));
		self::assertCount(1, $calls);
		self::assertSame(8, $menu->getItem(0)->getCount());
		self::assertTrue($this->cursor->isSlotEmpty(0));

		$menu->setEditable();
		$menu->setSlotLocked(0);
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-9, [$take]));
		self::assertCount(2, $calls);
		$menu->setSlotLocked(0, false);
		self::assertSame(ItemStackResponse::RESULT_OK, $this->request(-11, [$take]));
		self::assertCount(3, $calls);
		self::assertSame(7, $menu->getItem(0)->getCount());
		self::assertSame(1, $this->cursor->getItem(0)->getCount());
	}

	public function testReentrantReplacementDrainsResponsesAndRejectsStaleCloses() : void{
		$menu = VirtualInventory::create(1, "Old");
		$menu->setEditable();
		$next = VirtualInventory::create(1, "Next");
		$menu->setItem(0, VanillaItems::APPLE());
		$menu->setInteractionCallback(static function(VirtualInventoryInteraction $interaction) use ($menu, $next) : bool{
			$player = $interaction->getPlayer();
			$menu->close($player);
			self::assertTrue($next->open($player));
			return true;
		});
		$old = $this->open($menu);
		$request = new ItemStackRequest(-1, [new TakeStackRequestAction(1,
			$this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0), $this->slot(ContainerUIIds::CURSOR, 0))], [], 0);
		$queued = new ItemStackRequest(-3, $request->getActions(), [], 0);
		self::assertTrue($this->handler->handleItemStackRequest(ItemStackRequestPacket::create([$request, $queued])));
		self::assertCount(2, $this->packets);
		[$response, $close] = $this->packets;
		$this->packets = [];
		self::assertInstanceOf(ItemStackResponsePacket::class, $response);
		self::assertSame(ItemStackResponse::RESULT_ERROR, $response->getResponses()[0]->getResult());
		self::assertSame(ItemStackResponse::RESULT_ERROR, $response->getResponses()[1]->getResult());
		self::assertInstanceOf(VirtualContainerClosePacket::class, $close);
		self::assertSame(Kind::REQUEST, $close->getKind());
		self::assertSame(Cause::SERVER_REQUESTED, $close->getCause());
		self::assertSame($old->getSessionId(), $close->getSessionId());
		$this->closed($old->getSessionId() + 2);
		self::assertSame([], $this->packets);
		$this->closed($old->getSessionId(), Cause::SERVER_REQUESTED);
		$opened = array_pop($this->packets);
		$confirm = array_pop($this->packets);
		self::assertContainsOnlyInstancesOf(InventorySlotPacket::class, $this->packets);
		$this->packets = [];
		self::assertInstanceOf(VirtualContainerClosePacket::class, $confirm);
		self::assertSame(Kind::CONFIRMED, $confirm->getKind());
		self::assertSame(Cause::UNKNOWN, $confirm->getCause());
		self::assertInstanceOf(VirtualContainerOpenPacket::class, $opened);
		self::assertGreaterThan($old->getSessionId(), $opened->getSessionId());
		$this->closed($old->getSessionId());
		self::assertSame([], $this->packets);
		self::assertSame($next, $this->player->getCurrentWindow()?->getInventory());
		self::assertSame(1, $menu->getItem(0)->getCount());
		self::assertTrue($this->cursor->isSlotEmpty(0));
	}

	public function testRepeatedOpenCloseReleasesWindowsEvenWithWindowIdReuse() : void{
		$menu = VirtualInventory::create(1, "Repeated");
		$first = null;
		for($i = 0; $i < 340; ++$i){
			$open = $this->open($menu);
			self::assertSame($i + 1, $open->getSessionId());
			$first ??= $open;
			if($i > 0 && $open->getContainerId() === $first->getContainerId()){
				$this->closed($first->getSessionId());
				self::assertSame([], $this->packets);
			}
			$current = $this->player->getCurrentWindow() ?? throw new \LogicException();
			$weak = \WeakReference::create($current);
			unset($current);
			$this->closed($open->getSessionId());
			self::assertInstanceOf(VirtualContainerClosePacket::class, $this->packets[0]);
			self::assertSame(Kind::CONFIRMED, $this->packets[0]->getKind());
			$this->packets = [];
			self::assertNull($weak->get());
			self::assertCount(0, $menu->getListeners());
		}
		self::assertSame([], $menu->getViewers());
	}

	public function testSharedUpdatesChangeStackIdsAndCloseAllDetachesBothViewers() : void{
		[$second, $session, $manager, $handler] = $this->createViewer();
		$menu = VirtualInventory::create(1, "Shared");
		$menu->setEditable();
		$menu->setItem(0, VanillaItems::APPLE()->setCount(8));
		$this->open($menu);
		$session->supportsVirtual = false;
		self::assertFalse($menu->open($second));
		$session->supportsVirtual = true;
		self::assertTrue($menu->open($second, "Second"));
		$session->packets = [];
		self::assertCount(2, $menu->getViewers());
		$oldId = $manager->getItemStackInfo($menu, 0)?->getStackId();
		self::assertSame(ItemStackResponse::RESULT_OK, $this->request(-1, [
			new TakeStackRequestAction(1, $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0), $this->slot(ContainerUIIds::HOTBAR, 0))
		]));
		self::assertNotSame($oldId, $manager->getItemStackInfo($menu, 0)?->getStackId());
		$handler->handleItemStackRequest(ItemStackRequestPacket::create([new ItemStackRequest(-1, [
			new TakeStackRequestAction(1, $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0, $oldId), $this->slot(ContainerUIIds::HOTBAR, 0, 0))
		], [], 0)]));
		$response = $session->takePackets()[0] ?? null;
		self::assertInstanceOf(ItemStackResponsePacket::class, $response);
		self::assertSame(ItemStackResponse::RESULT_ERROR, $response->getResponses()[0]->getResult());
		self::assertSame(7, $menu->getItem(0)->getCount());
		$menu->closeAll();
		self::assertSame([], $menu->getViewers());
		self::assertCount(0, $menu->getListeners());
	}

	public function testEmbeddedDragUsesStagedCursorAndSharesReplayState() : void{
		$menu = VirtualInventory::create(3, "Drag");
		$menu->setEditable();
		$menu->setItem(0, VanillaItems::APPLE()->setCount(8));
		$this->open($menu);
		$request = new ItemStackRequest(-1, [
			new TakeStackRequestAction(5, $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 0), $this->slot(ContainerUIIds::CURSOR, 0)),
			new PlaceStackRequestAction(2, $this->slot(ContainerUIIds::CURSOR, 0, -1), $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 1)),
			new PlaceStackRequestAction(2, $this->slot(ContainerUIIds::CURSOR, 0, -1), $this->slot(ContainerUIIds::VIRTUAL_CONTAINER, 2))
		], [], 0);
		$zero3 = Vector3::zero();
		$zero2 = new Vector2(0, 0);
		foreach([InputMode::TOUCHSCREEN, InputMode::GAME_PAD, InputMode::MOUSE_KEYBOARD] as $i => $mode){
			$this->handler->handlePlayerAuthInput(PlayerAuthInputPacket::create(
				$zero3, 0, 0, 0, 0, 0, new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS), $mode,
				PlayMode::NORMAL, InteractionMode::TOUCH, $zero2, $i, $zero3, null, $request, null, null, 0, 0, $zero3, $zero2
			));
			[$response] = $this->packets;
			$this->packets = [];
			self::assertInstanceOf(ItemStackResponsePacket::class, $response);
			self::assertSame($i === 0 ? ItemStackResponse::RESULT_OK : ItemStackResponse::RESULT_ERROR, $response->getResponses()[0]->getResult());
		}
		self::assertSame(ItemStackResponse::RESULT_ERROR, $this->request(-1, $request->getActions()));
		self::assertSame(3, $menu->getItem(0)->getCount());
		self::assertSame(2, $menu->getItem(1)->getCount());
		self::assertSame(2, $menu->getItem(2)->getCount());
		self::assertSame(1, $this->cursor->getItem(0)->getCount());
		$menu->close($this->player);
		self::assertTrue($this->cursor->isSlotEmpty(0));
		self::assertSame(1, $this->main->getItem(0)->getCount());
	}

	public function testDeathHandlerDrainsRequestsAndAcknowledgesTheClosingSession() : void{
		$menu = VirtualInventory::create(1, "Death");
		$open = $this->open($menu);
		$this->player->removeCurrentWindow();
		$this->packets = [];
		$death = new DeathPacketHandler($this->player, $this->player->getNetworkSession(), $this->manager, "Death");
		$death->handleItemStackRequest(ItemStackRequestPacket::create([new ItemStackRequest(-1, [], [], 0)]));
		$death->handleVirtualContainerClose(VirtualContainerClosePacket::create($open->getSessionId(), Kind::CLOSED, Cause::SERVER_REQUESTED));
		$packets = $this->player->getNetworkSession()->takePackets();
		self::assertCount(2, $packets);
		[$response, $confirmation] = $packets;
		self::assertInstanceOf(ItemStackResponsePacket::class, $response);
		self::assertSame(ItemStackResponse::RESULT_ERROR, $response->getResponses()[0]->getResult());
		self::assertInstanceOf(VirtualContainerClosePacket::class, $confirmation);
		self::assertSame(Kind::CONFIRMED, $confirmation->getKind());
		self::assertFalse($this->manager->isClosingVirtualWindow());
	}

	public function testDisablingOwnerClosesItsViewsAndSuppressesTheirCallbacks() : void{
		$enabled = true;
		$plugin = $this->createMock(Plugin::class);
		$plugin->method("isEnabled")->willReturnCallback(static function() use (&$enabled) : bool{
			return $enabled;
		});
		$menu = VirtualInventory::create(1, "Owned", $plugin);
		$calls = 0;
		$menu->setCloseCallback(static function() use (&$calls) : void{
			++$calls;
		});
		$this->open($menu);
		$enabled = false;
		VirtualInventory::closeOwnedBy($plugin);
		self::assertNull($this->player->getCurrentWindow());
		self::assertCount(0, $menu->getListeners());
		self::assertSame(0, $calls);
		self::assertFalse($menu->open($this->player));
		self::assertInstanceOf(VirtualContainerClosePacket::class, $this->packets[0]);
	}

	public function testRandomizedTransactionsAgainstConservationModel() : void{
		$menu = VirtualInventory::create(6, "Model");
		$menu->setEditable();
		$items = [VanillaItems::AIR(), VanillaItems::APPLE(), VanillaItems::DIAMOND()];
		$model = [[1, 27], [0, 0], [2, 21], [0, 0], [1, 25], [0, 0], [2, 29], [0, 0], [1, 32], [0, 0], [2, 41], [0, 0], [0, 0]];
		$container = static fn(int $slot) : int => $slot < 6 ? ContainerUIIds::VIRTUAL_CONTAINER :
			($slot === 12 ? ContainerUIIds::CURSOR : ContainerUIIds::HOTBAR);
		$slot = static fn(int $slot) : int => $slot % 6;
		$initialTotal = [1 => 84, 2 => 91];
		foreach($model as $i => [$type, $count]){
			if($count > 0){
				($i < 6 ? $menu : $this->main)->setItem($slot($i), (clone $items[$type])->setCount($count));
			}
		}
		$this->open($menu);
		$random = new Randomizer(new Mt19937(2259));
		for($i = 0; $i < 480; ++$i){
			$a = $random->getInt(0, 12);
			$b = ($a + $random->getInt(1, 12)) % 13;
			[$fromType, $fromCount] = $model[$a];
			[$toType, $toCount] = $model[$b];
			$src = $this->slot($container($a), $slot($a));
			$dst = $this->slot($container($b), $slot($b));
			$count = $random->getInt(0, 10);
			$mode = $random->getInt(0, 11);
			if($mode === 0){
				$action = new DropStackRequestAction($count, $src, false);
				$valid = $count > 0 && $count <= $fromCount;
				if($valid){
					$model[$a] = $fromCount === $count ? [0, 0] : [$fromType, $fromCount - $count];
				}
			}elseif($mode <= 3){
				$action = new SwapStackRequestAction($src, $dst);
				$valid = $model[$a] !== $model[$b];
				if($valid){
					[$model[$a], $model[$b]] = [$model[$b], $model[$a]];
				}
			}else{
				$action = new TakeStackRequestAction($count, $src, $dst);
				$valid = $count > 0 && $count <= $fromCount && $toCount + $count <= 64 && ($toType === 0 || $toType === $fromType);
				if($valid){
					$model[$a] = $fromCount === $count ? [0, 0] : [$fromType, $fromCount - $count];
					$model[$b] = [$fromType, $toCount + $count];
				}
			}
			self::assertSame($valid ? ItemStackResponse::RESULT_OK : ItemStackResponse::RESULT_ERROR, $this->request(-1 - 2 * $i, [$action]), "step $i");
			$total = [1 => 0, 2 => 0];
			foreach($model as $j => [$type, $size]){
				$inventory = $j < 6 ? $menu : ($j === 12 ? $this->cursor : $this->main);
				$item = $inventory->getItem($slot($j));
				self::assertSame($size, $item->getCount(), "step $i slot $j");
				if($size > 0){
					self::assertTrue($item->canStackWith($items[$type]), "step $i slot $j item type");
					$total[$type] += $size;
				}
			}
			foreach($this->drops as $drop){
				$total[$drop->canStackWith($items[1]) ? 1 : 2] += $drop->getCount();
			}
			self::assertSame($initialTotal, $total, "step $i conserved all item types");
		}
	}
}

/**
 * @internal
 */
final class VirtualTestSession extends NetworkSession{
	/** @var list<ClientboundPacket> */
	public array $packets = [];
	public InventoryManager $manager;
	public bool $supportsVirtual = true;
	public ?string $disconnectReason = null;
	public NetworkSessionManager $deadlines;
	public VirtualTestPlayer $viewer;
	/** @var (\Closure(ClientboundPacket) : bool)|null */
	public ?\Closure $beforeSend = null;

	// @phpstan-ignore constructor.missingParentCall (No socket or server is needed by this fixture.)
	public function __construct(private TypeConverter $converter, private \Logger $testLogger){
		$this->deadlines = new NetworkSessionManager();
		$this->deadlines->add($this);
	}
	public function getTypeConverter() : TypeConverter{ return $this->converter; }
	public function getLogger() : \Logger{ return $this->testLogger; }
	public function getInvManager() : InventoryManager{ return $this->manager; }
	public function canOpenVirtualInventory() : bool{ return $this->supportsVirtual && $this->isConnected(); }
	public function isConnected() : bool{ return $this->disconnectReason === null; }

	public function setVirtualCloseTimeout(bool $pending) : void{
		if($pending){
			$this->deadlines->startVirtualCloseTimeout($this);
		}else{
			$this->deadlines->cancelVirtualCloseTimeout($this);
		}
	}

	public function disconnectWithError(Translatable|string $reason, Translatable|string|null $disconnectScreenMessage = null) : void{
		$this->disconnectReason = is_string($reason) ? $reason : $reason->getText();
		$this->viewer->removeCurrentWindow();
		$this->manager->dispose();
	}

	/** @param list<ClientboundPacket> $packets */
	public function sendDataPacketGroup(array $packets, \Closure $condition) : bool{
		foreach($packets as $packet){
			if($this->beforeSend !== null && !($this->beforeSend)($packet)){
				return false;
			}
		}
		if(!$this->isConnected() || !$condition()){
			return false;
		}
		foreach($packets as $packet){
			$this->sendDataPacket($packet);
		}
		return true;
	}

	public function sendDataPacket(ClientboundPacket|protocol\EncodedPacket $packet, bool $immediate = false) : bool{
		if(!$packet instanceof ClientboundPacket){
			throw new \LogicException("Unexpected encoded packet in test");
		}
		$this->packets[] = $packet;
		return true;
	}

	public function sendDataPacketIf(ClientboundPacket $packet, \Closure $condition) : bool{
		return $condition() && $this->sendDataPacket($packet);
	}

	/** @return list<ClientboundPacket> */
	public function takePackets() : array{
		$packets = $this->packets;
		$this->packets = [];
		return $packets;
	}
}

/**
 * @internal
 */
final class VirtualTestPlayer extends Player{
	public readonly SimpleInventory $main;
	public readonly SimpleInventory $cursor;
	/** @var list<Item> */
	public array $drops = [];

	// @phpstan-ignore constructor.missingParentCall (No world or server is needed by this fixture.)
	public function __construct(private VirtualTestSession $testSession){
		$testSession->viewer = $this;
		$this->logger = $testSession->getLogger();
		$this->hotbar = new Hotbar();
		$this->spawned = true;
		$this->main = new SimpleInventory(36);
		$this->cursor = new SimpleInventory(1);
		$this->addPermanentWindows([
			new PlayerInventoryWindow($this, $this->main, PlayerInventoryType::INVENTORY),
			new PlayerInventoryWindow($this, $this->cursor, PlayerInventoryType::CURSOR)
		]);
	}

	public function __destruct(){}
	public function getNetworkSession() : VirtualTestSession{ return $this->testSession; }
	public function isConnected() : bool{ return $this->testSession->isConnected(); }
	public function isAlive() : bool{ return true; }
	public function isSpectator() : bool{ return false; }
	public function setUsingItem(bool $value) : void{}
	public function setRotation(float $yaw, float $pitch) : void{}
	public function handleMovement(Vector3 $newPos) : void{}
	public function dropItem(Item $item) : void{ $this->drops[] = clone $item; }
}
