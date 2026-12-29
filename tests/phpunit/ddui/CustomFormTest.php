<?php

declare(strict_types=1);

namespace quark\ddui;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\ClientboundDataDrivenUICloseScreenPacket;
use pocketmine\network\mcpe\protocol\ClientboundDataDrivenUIShowScreenPacket;
use pocketmine\network\mcpe\protocol\ClientboundDataStorePacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ServerboundDataDrivenScreenClosedPacket;
use pocketmine\network\mcpe\protocol\ServerboundDataStorePacket;
use pocketmine\network\mcpe\protocol\types\ddui\DataStoreChange;
use pocketmine\network\mcpe\protocol\types\ddui\DataStoreRemoval;
use pocketmine\network\mcpe\protocol\types\ddui\DataStoreUpdate;
use pocketmine\network\mcpe\protocol\types\ddui\update\BoolDataStoreUpdateValue;
use pocketmine\network\mcpe\protocol\types\ddui\update\DoubleDataStoreUpdateValue;
use pocketmine\network\mcpe\protocol\types\ddui\update\StringDataStoreUpdateValue;
use quark\network\mcpe\handler\InGamePacketHandler;
use quark\network\mcpe\InventoryManager;
use quark\network\mcpe\NetworkSession;
use quark\player\Player;
use const NAN;

final class CustomFormTest extends TestCase{
	/** @var list<list<ClientboundPacket>> */
	private array $sent = [];
	private Player $player;
	private NetworkSession $network;
	private InGamePacketHandler $handler;
	private bool $allowSend = true;
	/** @var (\Closure() : void)|null */
	private ?\Closure $duringSend = null;

	protected function setUp() : void{
		$this->network = $this->getMockBuilder(NetworkSession::class)->disableOriginalConstructor()
			->onlyMethods(["canOpenDataDrivenForm", "getPlayer", "sendDataPacketGroup"])->getMock();
		$player = (new \ReflectionClass(DataDrivenFormTestPlayer::class))->newInstanceWithoutConstructor();
		$player->setNetworkSession($this->network);
		$this->player = $player;
		$this->network->method("canOpenDataDrivenForm")->willReturn(true);
		$this->network->method("getPlayer")->willReturn($this->player);
		$this->network->method("sendDataPacketGroup")->willReturnCallback($this->recordSend(...));
		$inventory = (new \ReflectionClass(InventoryManager::class))->newInstanceWithoutConstructor();
		$this->handler = new InGamePacketHandler($this->player, $this->network, $inventory);
	}

	/**
	 * @param list<ClientboundPacket> $packets
	 * @param \Closure() : bool       $condition
	 */
	private function recordSend(array $packets, \Closure $condition) : bool{
		($this->duringSend)?->__invoke();
		if(!$this->allowSend || !$condition()){
			return false;
		}
		$this->sent[] = $packets;
		return true;
	}

	public function testOpenUsesBedrock2259VariablesAndUpdatesOnlyChangedFields() : void{
		$form = (new CustomForm("Settings"))->label("status", "Ready")->dropdown("mode", "Mode", ["One", "Two"], 1);
		$view = $form->show($this->player);
		self::assertNotNull($view);
		[$store, $show] = $this->sent[0];
		self::assertInstanceOf(ClientboundDataStorePacket::class, $store);
		self::assertInstanceOf(ClientboundDataDrivenUIShowScreenPacket::class, $show);
		self::assertSame("minecraft:custom_form", $show->getScreenId());
		self::assertSame(1, $show->getFormId());
		self::assertSame(1, $show->getDataInstanceId());

		$writer = new ByteBufferWriter();
		$store->encode($writer);
		$decoded = new ClientboundDataStorePacket();
		$decoded->decode(new ByteBufferReader($writer->getData()));
		$fields = [];
		foreach($decoded->values as $change){
			self::assertInstanceOf(DataStoreChange::class, $change);
			self::assertSame(1, $change->getUpdateCount());
			$fields[$change->getName()] = $change->getData();
		}
		self::assertEquals(new StringDataStoreUpdateValue("Settings"), $fields["minecraft.custom_form_data_1.title"]);
		self::assertEquals(new DoubleDataStoreUpdateValue(2.0), $fields["minecraft.custom_form_data_1.layout.length"]);
		self::assertEquals(new BoolDataStoreUpdateValue(true), $fields["minecraft.custom_form_data_1.layout[1].items.__is_array"]);
		self::assertEquals(new StringDataStoreUpdateValue('[{"label":"One","value":0,"description":""},{"label":"Two","value":1,"description":""}]'), $fields["minecraft.custom_form_data_1.layout[1].items"]);

		self::assertTrue($view->setValues(["status" => "Ready", "mode" => 0]));
		$update = $this->sent[1][0];
		self::assertInstanceOf(ClientboundDataStorePacket::class, $update);
		self::assertEquals([new DataStoreChange("minecraft.custom_form_data_1.layout[1].value", 2, new DoubleDataStoreUpdateValue(0.0))], $update->values);
		self::assertTrue($view->setValue("mode", 0));
		self::assertCount(2, $this->sent);
	}

	public function testUpdatesCheckActivePathRevisionTypeAndControlState() : void{
		$calls = [];
		$view = (new CustomForm("Settings"))->slider("level", "Level", 0, 5, 1, static function(Player $player, FormSession $session) use (&$calls) : void{
			$calls[] = $session->getValue("level");
		})->show($this->player);
		self::assertNotNull($view);
		$path = "minecraft.custom_form_data_1.layout[0].value";
		$this->deliver(new DataStoreUpdate("minecraft.custom_form_data_2.layout[0].value", new DoubleDataStoreUpdateValue(2.0), 2));
		$this->deliver(new DataStoreUpdate($path, new DoubleDataStoreUpdateValue(2.0), 3));
		$this->deliver(new DataStoreUpdate($path, new DoubleDataStoreUpdateValue(2.0), 2));
		$this->deliver(new DataStoreUpdate($path, new DoubleDataStoreUpdateValue(3.0), 2));
		$this->deliver(new DataStoreUpdate($path, new DoubleDataStoreUpdateValue(NAN), 3));
		$this->deliver(new DataStoreUpdate($path, new DoubleDataStoreUpdateValue(8.0), 5));
		$this->deliver(new DataStoreUpdate($path, new StringDataStoreUpdateValue("4"), 7));
		self::assertTrue($view->setDisabled("level", true));
		$this->deliver(new DataStoreUpdate($path, new DoubleDataStoreUpdateValue(4.0), 9));
		self::assertSame(2, $view->getValue("level"));
		self::assertTrue($view->setDisabled("level", false));
		$this->deliver(new DataStoreUpdate($path, new DoubleDataStoreUpdateValue(4.0), 11));
		self::assertSame([2, 4], $calls);
	}

	public function testReplacementAndClientCloseAreSafeDuringCallbacks() : void{
		$reason = null;
		$view = (new CustomForm("Original"))->onClose(static function(Player $player, string $clientReason) : void{
			self::fail("Replacement should retire the original screen before it can report a close");
		})->show($this->player);
		self::assertNotNull($view);
		$this->allowSend = false;
		self::assertFalse($view->setTitle("Vetoed"));
		self::assertNull((new CustomForm("Cancelled"))->show($this->player));
		self::assertTrue($view->isOpen());
		self::assertFalse($view->close());

		$this->allowSend = true;
		$replacement = (new CustomForm("Replacement"))->onClose(static function(Player $player, string $clientReason) use (&$reason) : void{
			$reason = $clientReason;
			self::assertNotNull((new CustomForm("Opened in callback"))->show($player));
		})->show($this->player);
		self::assertNotNull($replacement);
		self::assertFalse($view->isOpen());
		self::assertInstanceOf(ClientboundDataDrivenUICloseScreenPacket::class, $this->sent[1][0]);
		$removal = $this->sent[1][1];
		self::assertInstanceOf(ClientboundDataStorePacket::class, $removal);
		self::assertContainsEquals(new DataStoreRemoval("minecraft.custom_form_data_1.title"), $removal->values);
		$this->handler->handleServerboundDataDrivenScreenClosed(ServerboundDataDrivenScreenClosedPacket::create(1, "ClientClosed"));
		self::assertTrue($replacement->isOpen());

		$open = $this->sent[1][3];
		self::assertInstanceOf(ClientboundDataDrivenUIShowScreenPacket::class, $open);
		$this->handler->handleServerboundDataDrivenScreenClosed(ServerboundDataDrivenScreenClosedPacket::create($open->getFormId(), "UserBusy"));
		self::assertFalse($replacement->isOpen());
		self::assertSame("UserBusy", $reason);
		self::assertCount(4, $this->sent);
	}

	public function testResetDuringOpenVetoesPendingPackets() : void{
		$this->duringSend = function() : void{
			$this->network->getDataDrivenForms()?->reset();
		};
		self::assertNull((new CustomForm("Interrupted"))->show($this->player));
		self::assertSame([], $this->sent);
	}

	public function testDescriptionsTooltipsDividersAndCloseControls() : void{
		$form = (new CustomForm("Preferences"))
			->closeButton(false)
			->topCloseButton(false)
			->toggle("alerts", "Alerts", true, description: "Play alert sounds")
			->dropdown("layout", "Layout", [
				["label" => "Default", "description" => "Economy and faction stats"],
				["label" => "Combat", "description" => "Armor durability and cooldowns"],
			], description: "Choose a sidebar")
			->divider("sep")
			->spacer("gap", false)
			->button("reset", "Reset", static function() : void{}, tooltip: "Restore defaults");

		$view = $form->show($this->player);
		self::assertNotNull($view);
		[$store] = $this->sent[0];
		self::assertInstanceOf(ClientboundDataStorePacket::class, $store);
		$fields = [];
		foreach($store->values as $change){
			self::assertInstanceOf(DataStoreChange::class, $change);
			$fields[$change->getName()] = $change->getData();
		}

		self::assertEquals(new BoolDataStoreUpdateValue(false), $fields["minecraft.custom_form_data_1.closeButton.visible"]);
		self::assertEquals(new BoolDataStoreUpdateValue(false), $fields["minecraft.custom_form_data_1.top_close_button_visible"]);
		self::assertEquals(new StringDataStoreUpdateValue("Play alert sounds"), $fields["minecraft.custom_form_data_1.layout[0].description"]);
		self::assertEquals(
			new StringDataStoreUpdateValue('[{"label":"Default","value":0,"description":"Economy and faction stats"},{"label":"Combat","value":1,"description":"Armor durability and cooldowns"}]'),
			$fields["minecraft.custom_form_data_1.layout[1].items"]
		);
		self::assertEquals(new StringDataStoreUpdateValue("Choose a sidebar"), $fields["minecraft.custom_form_data_1.layout[1].description"]);
		self::assertEquals(new BoolDataStoreUpdateValue(true), $fields["minecraft.custom_form_data_1.layout[2].divider_visible"]);
		self::assertEquals(new BoolDataStoreUpdateValue(true), $fields["minecraft.custom_form_data_1.layout[3].spacer_visible"]);
		self::assertEquals(new BoolDataStoreUpdateValue(false), $fields["minecraft.custom_form_data_1.layout[3].visible"]);
		self::assertEquals(new StringDataStoreUpdateValue("Restore defaults"), $fields["minecraft.custom_form_data_1.layout[4].tooltip"]);

		self::assertTrue($view->setDescription("layout", "Showing Combat sidebar"));
		self::assertTrue($view->setLabel("reset", "Confirm reset"));
		self::assertTrue($view->setTooltip("reset", "Click again to confirm"));
		self::assertTrue($view->setVisible("sep", false));
		self::assertTrue($view->close());

		$removal = $this->sent[5][1];
		self::assertInstanceOf(ClientboundDataStorePacket::class, $removal);
		self::assertContainsEquals(new DataStoreRemoval("minecraft.custom_form_data_1.layout[1].description"), $removal->values);
		self::assertContainsEquals(new DataStoreRemoval("minecraft.custom_form_data_1.layout[4].tooltip"), $removal->values);
	}

	public function testBatchCoalescesUpdatesAndRejectsValuelessControls() : void{
		$view = (new CustomForm("Preferences"))
			->toggle("alerts", "Alerts", true, description: "Play alert sounds")
			->divider("sep")
			->spacer("gap")
			->button("reset", "Reset", static function() : void{})
			->show($this->player);
		self::assertNotNull($view);

		try{
			$view->getValue("sep");
			self::fail("Expected divider getValue() to fail");
		}catch(\InvalidArgumentException){
		}
		try{
			$view->setValue("gap", "invalid");
			self::fail("Expected spacer setValue() to fail");
		}catch(\InvalidArgumentException){
		}

		self::assertTrue($view->batch(static function(FormSession $form) : void{
			$form->setValue("alerts", false);
			self::assertFalse($form->getValue("alerts"));
			$form->setDescription("alerts", "Temporary");
			$form->setDescription("alerts", "Alerts muted");
			$form->setVisible("sep", false);
			$form->setDisabled("reset", true);
			$form->setTooltip("reset", "Nothing to reset");
		}));
		self::assertCount(2, $this->sent);
		$update = $this->sent[1][0];
		self::assertInstanceOf(ClientboundDataStorePacket::class, $update);
		self::assertCount(5, $update->values);

		$this->allowSend = false;
		self::assertFalse($view->batch(static function(FormSession $form) : void{
			$form->setValue("alerts", true);
			$form->setDescription("alerts", "Vetoed");
		}));
		self::assertFalse($view->getValue("alerts"));
	}

	private function deliver(DataStoreUpdate $update) : void{
		self::assertTrue($this->handler->handleServerboundDataStore(ServerboundDataStorePacket::create($update)));
	}
}

final class DataDrivenFormTestPlayer extends Player{
	private NetworkSession $testSession;

	public function setNetworkSession(NetworkSession $session) : void{ $this->testSession = $session; }

	public function getNetworkSession() : NetworkSession{ return $this->testSession; }

	public function __destruct(){}
}
