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

namespace quark\network\mcpe\handler;

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\ActorPickRequestPacket;
use pocketmine\network\mcpe\protocol\AnimatePacket;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\BlockPickRequestPacket;
use pocketmine\network\mcpe\protocol\BookEditPacket;
use pocketmine\network\mcpe\protocol\ClientCameraAimAssistPacket;
use pocketmine\network\mcpe\protocol\CommandRequestPacket;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\EmotePacket;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\LecternUpdatePacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\ModalFormResponsePacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\NpcRequestPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\PlayerHotbarPacket;
use pocketmine\network\mcpe\protocol\PlayerSkinPacket;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\ServerboundCursorItemDragPacket;
use pocketmine\network\mcpe\protocol\ServerboundDataDrivenScreenClosedPacket;
use pocketmine\network\mcpe\protocol\ServerboundDataStorePacket;
use pocketmine\network\mcpe\protocol\ServerboundDiagnosticsPacket;
use pocketmine\network\mcpe\protocol\ServerboundLoadingScreenPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\SetPlayerGameTypePacket;
use pocketmine\network\mcpe\protocol\SpawnExperienceOrbPacket;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\hud\LoadingScreenType;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\MismatchTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\NetworkInventoryAction;
use pocketmine\network\mcpe\protocol\types\inventory\NormalTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\PredictedResult;
use pocketmine\network\mcpe\protocol\types\inventory\ReleaseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemTransactionData;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\VirtualContainerClosePacket;
use pocketmine\utils\Limits;
use quark\block\BaseSign;
use quark\block\inventory\window\BlockInventoryWindow;
use quark\block\Lectern;
use quark\block\tile\Sign;
use quark\block\utils\SignText;
use quark\entity\Attribute;
use quark\entity\Human;
use quark\entity\InvalidSkinException;
use quark\event\player\PlayerEditBookEvent;
use quark\inventory\transaction\action\DropItemAction;
use quark\inventory\transaction\InventoryTransaction;
use quark\inventory\transaction\TransactionBuilder;
use quark\inventory\transaction\TransactionCancelledException;
use quark\inventory\transaction\TransactionValidationException;
use quark\item\VanillaItems;
use quark\item\WritableBook;
use quark\item\WritableBookPage;
use quark\item\WrittenBook;
use quark\math\Facing;
use quark\math\Vector3;
use quark\network\FilterNoisyPacketException;
use quark\network\mcpe\convert\ItemTranslator;
use quark\network\mcpe\InventoryManager;
use quark\network\mcpe\NetworkSession;
use quark\network\PacketHandlingException;
use quark\player\Player;
use quark\player\PlayerInventoryType;
use quark\utils\AssumptionFailedError;
use quark\utils\TextFormat;
use quark\utils\Utils;
use quark\world\format\Chunk;
use function array_push;
use function array_values;
use function count;
use function fmod;
use function get_debug_type;
use function hrtime;
use function in_array;
use function is_finite;
use function json_decode;
use function max;
use function mb_strlen;
use function microtime;
use function min;
use function sprintf;
use function str_starts_with;
use function strlen;
use const JSON_THROW_ON_ERROR;

/**
 * This handler handles packets related to general gameplay.
 */
#[SilentDiscard(ActorEventPacket::class, comment: "Not needed")]
#[SilentDiscard(LevelSoundEventPacket::class, comment: "Sounds are always handled server side")]
#[SilentDiscard(MobArmorEquipmentPacket::class, comment: "Not needed")]
#[SilentDiscard(MovePlayerPacket::class, comment: "Not needed, noisy debug when landing on ground")]
#[SilentDiscard(PlayerHotbarPacket::class, comment: "Not needed")]
#[SilentDiscard(SetActorMotionPacket::class, comment: "Not needed, erroneously sent by client when in a vehicle")]
#[SilentDiscard(SpawnExperienceOrbPacket::class, comment: "XP drops should be server-calculated")]
#[SilentDiscard(ServerboundDiagnosticsPacket::class, comment: "Not needed, noisy debug")]
#[SilentDiscard(ServerboundCursorItemDragPacket::class, comment: "Drag state only, the slot changes arrive as item stack requests")]
class InGamePacketHandler extends PacketHandler{
	public const MAX_ITEM_STACK_REQUESTS = 80;
	public const MAX_INVENTORY_TRANSACTION_ACTIONS = 50;
	public const MAX_INVENTORY_SLOT_SYNC_REQUESTS = 10;

	private const MAX_BLOCK_ACTIONS = 100;

	private const MAX_FORM_RESPONSE_SIZE = 10 * 1024; //10 KiB should be more than enough
	private const MAX_FORM_RESPONSE_DEPTH = 2; //modal/simple will be 1, custom forms 2 - they will never contain anything other than string|int|float|bool|null

	//TODO: The client-side per-page character limit is inconsistent for non-ASCII text,
	//allowing input beyond 256 chars. Use a slightly higher bounded soft limit to
	//prevent rejected edits while still mitigating book-bomb attacks
	private const PAGE_LENGTH_SOFT_LIMIT_CHARS = 512;

	//one auth input carries up to 100 block actions, and each failed one resyncs up to 12 blocks
	private const MAX_BLOCK_SYNCS_PER_PACKET = 128;

	private const MIN_SKIN_CHANGE_INTERVAL_NS = 1_000_000_000;

	//each chat message is formatted and sent to every recipient, so a flooding client costs the whole server
	private const CHAT_BURST = 20;
	private const CHAT_PER_SECOND = 10;

	protected float $lastRightClickTime = 0.0;
	protected ?UseItemTransactionData $lastRightClickData = null;

	protected ?Vector3 $lastPlayerAuthInputPosition = null;
	protected ?float $lastPlayerAuthInputYaw = null;
	protected ?float $lastPlayerAuthInputPitch = null;
	protected ?BitSet $lastPlayerAuthInputFlags = null;

	protected ?BlockPosition $lastBlockAttacked = null;

	public bool $forceMoveSync = false;

	/** @phpstan-var array<string, Vector3>|null blocks to resync once the auth input being handled is done */
	private ?array $pendingBlockSyncs = null;

	protected ?string $lastRequestedFullSkinId = null;
	private int $nextSkinChangeNs = 0;
	private ?PlayerSkinPacket $pendingSkin = null;
	private float $chatTokens = self::CHAT_BURST;
	private int $chatRefillNs = 0;

	public function __construct(
		private Player $player,
		private NetworkSession $session,
		private InventoryManager $inventoryManager
	){}

	public function handleNetworkStackLatency(NetworkStackLatencyPacket $packet) : bool{
		$this->session->handleStackPingResponse($packet);
		return true;
	}

	public function handleText(TextPacket $packet) : bool{
		if($packet->type === TextPacket::TYPE_CHAT){
			return !$this->takeChatToken() || $this->player->chat($packet->message);
		}

		return false;
	}

	private function takeChatToken() : bool{
		$now = hrtime(true);
		if($this->chatRefillNs !== 0){
			$this->chatTokens = min(self::CHAT_BURST, $this->chatTokens + ($now - $this->chatRefillNs) * (self::CHAT_PER_SECOND / 1_000_000_000));
		}
		$this->chatRefillNs = $now;
		if($this->chatTokens < 1){
			$this->session->getLogger()->debug("Dropped chat message, sent too quickly");
			return false;
		}
		$this->chatTokens -= 1;
		return true;
	}

	private function resolveOnOffInputFlags(BitSet $inputFlags, int $startFlag, int $stopFlag) : ?bool{
		$enabled = $inputFlags->get($startFlag);
		$disabled = $inputFlags->get($stopFlag);
		if($enabled !== $disabled){
			return $enabled;
		}
		//neither flag was set, or both were set
		return null;
	}

	/**
	 * Checks every part of the packet before any of it is applied, so a rejected packet leaves no partial effects.
	 * Limits the decoder already enforces are not repeated here.
	 *
	 * @throws PacketHandlingException
	 */
	private static function validateAuthInput(PlayerAuthInputPacket $packet) : void{
		$useItemTransaction = $packet->getItemInteractionData();
		if($useItemTransaction !== null){
			self::checkTransactionActions($useItemTransaction->getTransactionData()->getActions());
		}
		$blockActions = $packet->getBlockActions();
		if($blockActions !== null && count($blockActions) > self::MAX_BLOCK_ACTIONS){
			throw PacketHandlingException::limit("Too many block actions in PlayerAuthInputPacket", count($blockActions), self::MAX_BLOCK_ACTIONS);
		}
	}

	/**
	 * @param NetworkInventoryAction[] $actions
	 * @throws PacketHandlingException
	 */
	private static function checkTransactionActions(array $actions) : void{
		if(count($actions) > self::MAX_INVENTORY_TRANSACTION_ACTIONS){
			throw PacketHandlingException::limit("Too many actions in inventory transaction", count($actions), self::MAX_INVENTORY_TRANSACTION_ACTIONS);
		}
	}

	public function handlePlayerAuthInput(PlayerAuthInputPacket $packet) : bool{
		if($packet->getItemStackRequest() === null || $this->session->isChangingDimension()){
			return $this->handleAuthInput($packet);
		}
		if($this->inventoryManager->isProcessingStackRequests()){
			return true;
		}
		$this->inventoryManager->beginStackRequestBatch();
		try{
			return $this->handleAuthInput($packet);
		}finally{
			$this->inventoryManager->endStackRequestBatch();
		}
	}

	private function handleAuthInput(PlayerAuthInputPacket $packet) : bool{
		self::validateAuthInput($packet);
		if($this->pendingSkin !== null && hrtime(true) >= $this->nextSkinChangeNs){
			$this->changeSkin($this->pendingSkin);
			if(!$this->player->isConnected()){ //a skin change plugin may have kicked them
				return true;
			}
		}
		if($this->session->isChangingDimension()){
			$this->rejectAuthInputActions($packet);
			return true;
		}
		$rawPos = $packet->getPosition();
		$rawYaw = $packet->getYaw();
		$rawPitch = $packet->getPitch();
		if(!is_finite($rawPos->x) || !is_finite($rawPos->y) || !is_finite($rawPos->z) || !is_finite($rawYaw) || !is_finite($packet->getHeadYaw()) || !is_finite($rawPitch)){
			$this->session->getLogger()->debug("Invalid movement received, contains NAN/INF components");
			return false;
		}

		if($this->forceMoveSync){
			$this->lastPlayerAuthInputPosition = null;
		}
		$hasMoved = $this->lastPlayerAuthInputPosition === null || !$this->lastPlayerAuthInputPosition->equals($rawPos);
		$newPos = $hasMoved ? $rawPos->subtract(0, 1.62, 0)->round(4) : null;

		if($newPos !== null && $this->forceMoveSync){
			$curPos = $this->player->getLocation();

			if($newPos->distanceSquared($curPos) > 1){  //Tolerate up to 1 block to avoid problems with client-sided physics when spawning in blocks
				$this->session->getLogger()->debug("Got outdated pre-teleport movement, received " . $newPos . ", expected " . $curPos);
				$this->rejectAuthInputActions($packet);
				return true;
			}

			// Once we get a movement within a reasonable distance, treat it as a teleport ACK and remove position lock
			$this->forceMoveSync = false;
		}

		if($rawYaw !== $this->lastPlayerAuthInputYaw || $rawPitch !== $this->lastPlayerAuthInputPitch){
			$this->lastPlayerAuthInputYaw = $rawYaw;
			$this->lastPlayerAuthInputPitch = $rawPitch;

			$yaw = fmod($rawYaw, 360);
			$pitch = fmod($rawPitch, 360);
			if($yaw < 0){
				$yaw += 360;
			}

			$this->player->setRotation($yaw, $pitch);
		}

		$inputFlags = $packet->getInputFlags();
		if($this->lastPlayerAuthInputFlags === null || !$inputFlags->equals($this->lastPlayerAuthInputFlags)){
			$this->lastPlayerAuthInputFlags = $inputFlags;

			$sneakPressed = $inputFlags->get(PlayerAuthInputFlags::SNEAKING);

			$sneaking = $this->resolveOnOffInputFlags($inputFlags, PlayerAuthInputFlags::START_SNEAKING, PlayerAuthInputFlags::STOP_SNEAKING);
			$sprinting = $this->resolveOnOffInputFlags($inputFlags, PlayerAuthInputFlags::START_SPRINTING, PlayerAuthInputFlags::STOP_SPRINTING);
			$swimming = $this->resolveOnOffInputFlags($inputFlags, PlayerAuthInputFlags::START_SWIMMING, PlayerAuthInputFlags::STOP_SWIMMING);
			$gliding = $this->resolveOnOffInputFlags($inputFlags, PlayerAuthInputFlags::START_GLIDING, PlayerAuthInputFlags::STOP_GLIDING);
			$flying = $this->resolveOnOffInputFlags($inputFlags, PlayerAuthInputFlags::START_FLYING, PlayerAuthInputFlags::STOP_FLYING);
			$mismatch =
				(!$this->player->toggleSneak($sneaking ?? $this->player->isSneaking(), $sneakPressed)) |
				($sprinting !== null && !$this->player->toggleSprint($sprinting)) |
				($swimming !== null && !$this->player->toggleSwim($swimming)) |
				($gliding !== null && !$this->player->toggleGlide($gliding)) |
				($flying !== null && !$this->player->toggleFlight($flying));
			if((bool) $mismatch){
				$this->player->sendData([$this->player]);
			}

			if($inputFlags->get(PlayerAuthInputFlags::START_JUMPING)){
				$this->player->jump();
			}
			if($inputFlags->get(PlayerAuthInputFlags::MISSED_SWING)){
				$this->player->missSwing();
			}
		}

		if($newPos !== null && $this->player->processAuthMovement($newPos)){
			$this->lastPlayerAuthInputPosition = $rawPos;
		}

		$packetHandled = true;

		$this->pendingBlockSyncs = [];
		try{
			$useItemTransaction = $packet->getItemInteractionData();
			if($useItemTransaction !== null){
				$this->inventoryManager->setCurrentItemStackRequestId($useItemTransaction->getRequestId());
				try{
					$this->inventoryManager->addRawPredictedSlotChanges($useItemTransaction->getTransactionData()->getActions());
					if(!$this->handleUseItemTransaction($useItemTransaction->getTransactionData())){
						$packetHandled = false;
						$this->session->getLogger()->debug("Unhandled transaction in PlayerAuthInputPacket (type " . $useItemTransaction->getTransactionData()->getActionType() . ")");
					}
				}catch(FilterNoisyPacketException){
					//only the spam click is dropped; this packet's item stack request and block actions still need handling
				}finally{
					//predictions must never outlive their packet, however it went, or a later real change to those slots
					//would be taken as already predicted
					$this->inventoryManager->setCurrentItemStackRequestId(null);
					$this->inventoryManager->syncMismatchedPredictedSlotChanges();
				}
			}

			$itemStackRequest = $packet->getItemStackRequest();
			$itemStackResponseBuilder = $itemStackRequest !== null ? $this->handleSingleItemStackRequest($itemStackRequest) : null;

			//itemstack request or transaction may set predictions for the outcome of these actions, so these need to be
			//processed last
			foreach(Utils::promoteKeys($packet->getBlockActions() ?? []) as $k => $blockAction){
				if(!$this->handlePlayerActionFromData($blockAction->getActionType(), $blockAction->getBlockPosition(), $blockAction->getFace())){
					$packetHandled = false;
					$this->session->getLogger()->debug("Unhandled player block action at offset $k in PlayerAuthInputPacket");
				}
			}
			if($itemStackRequest !== null){
				//a request that made no transaction (such as a mine block durability prediction) leaves its
				//predictions to be checked once this packet's block actions have run
				$this->inventoryManager->syncMismatchedPredictedSlotChanges();
			}
			$blockSyncs = $this->pendingBlockSyncs;
		}finally{
			$this->pendingBlockSyncs = null;
		}
		if(count($blockSyncs) > 0){
			$this->sendBlockUpdates(array_values($blockSyncs));
		}

		if($itemStackRequest !== null){
			$itemStackResponse = $itemStackResponseBuilder?->build() ?? new ItemStackResponse(ItemStackResponse::RESULT_ERROR, $itemStackRequest->getRequestId(), null);
			$this->sendStackResponses([$itemStackResponse]);
		}

		return $packetHandled;
	}

	private function rejectAuthInputActions(PlayerAuthInputPacket $packet) : void{
		$useItemTransaction = $packet->getItemInteractionData();
		if($useItemTransaction !== null){
			$this->inventoryManager->setCurrentItemStackRequestId($useItemTransaction->getRequestId());
			try{
				$this->inventoryManager->addRawPredictedSlotChanges($useItemTransaction->getTransactionData()->getActions());
			}finally{
				$this->inventoryManager->setCurrentItemStackRequestId(null);
				$this->inventoryManager->syncMismatchedPredictedSlotChanges();
			}
		}
		$itemStackRequest = $packet->getItemStackRequest();
		if($itemStackRequest !== null){
			$id = $itemStackRequest->getRequestId();
			$this->inventoryManager->recordStackRequest($id);
			$this->sendStackResponses([ItemStackResponseBuilder::error($id)]);
		}
	}

	public function handleInventoryTransaction(InventoryTransactionPacket $packet) : bool{
		$result = true;

		self::checkTransactionActions($packet->trData->getActions());
		if($packet->requestChangedSlots !== null && count($packet->requestChangedSlots) > self::MAX_INVENTORY_SLOT_SYNC_REQUESTS){
			throw new PacketHandlingException("Too many slot sync requests in inventory transaction");
		}

		$this->inventoryManager->setCurrentItemStackRequestId($packet->requestId);

		try{
			$this->inventoryManager->addRawPredictedSlotChanges($packet->trData->getActions());
			if($this->session->isChangingDimension()){
				$this->session->getHitTrace()?->result("dimension_change");
				$this->inventoryManager->requestSyncAll();
			}elseif($packet->trData instanceof NormalTransactionData){
				$result = $this->handleNormalTransaction($packet->trData, $packet->requestId);
			}elseif($packet->trData instanceof MismatchTransactionData){
				$this->session->getLogger()->debug("Mismatch transaction received");
				$this->inventoryManager->requestSyncAll();
				$result = true;
			}elseif($packet->trData instanceof UseItemTransactionData){
				$result = $this->handleUseItemTransaction($packet->trData);
			}elseif($packet->trData instanceof UseItemOnEntityTransactionData){
				$result = $this->handleUseItemOnEntityTransaction($packet->trData);
			}elseif($packet->trData instanceof ReleaseItemTransactionData){
				$result = $this->handleReleaseItemTransaction($packet->trData);
			}
		}finally{
			$this->inventoryManager->setCurrentItemStackRequestId(null);
			$this->inventoryManager->syncMismatchedPredictedSlotChanges();
		}

		//requestChangedSlots asks the server to always send out the contents of the specified slots, even if they
		//haven't changed. Handling these is necessary to ensure the client inventory stays in sync if the server
		//rejects the transaction. The most common example of this is equipping armor by right-click, which doesn't send
		//a legacy prediction action for the destination armor slot.
		if($packet->requestChangedSlots !== null){
			foreach($packet->requestChangedSlots as $containerInfo){
				foreach($containerInfo->getChangedSlotIndexes() as $netSlot){
					$windowAndSlot = $this->inventoryManager->locateStackRequestSlot($containerInfo->getContainerId(), $netSlot);
					if($windowAndSlot !== null){ //trigger the normal slot sync logic
						$this->inventoryManager->reconcileStackRequestSlot($windowAndSlot[0], $windowAndSlot[1]);
					}
				}
			}
		}

		return $result;
	}

	private function executeInventoryTransaction(InventoryTransaction $transaction, int $requestId, bool $virtual = false) : bool{
		$this->player->setUsingItem(false);

		$this->inventoryManager->setCurrentItemStackRequestId($requestId);
		try{
			$this->inventoryManager->addTransactionPredictedSlotChanges($transaction);
			$transaction->execute();
		}catch(TransactionValidationException $e){
			if(!$virtual){
				$this->inventoryManager->requestSyncAll();
			}
			$logger = $this->session->getLogger();
			$logger->debug("Invalid inventory transaction $requestId: " . $e->getMessage());

			return false;
		}catch(TransactionCancelledException){
			$this->session->getLogger()->debug("Inventory transaction $requestId cancelled by a plugin");

			return false;
		}finally{
			$this->inventoryManager->setCurrentItemStackRequestId(null);
			$this->inventoryManager->syncMismatchedPredictedSlotChanges();
		}

		return true;
	}

	private function handleNormalTransaction(NormalTransactionData $data, int $itemStackRequestId) : bool{
		//When the ItemStackRequest system is used, this transaction type is used for dropping items by pressing Q.
		//I don't know why they don't just use ItemStackRequest for that too, which already supports dropping items by
		//clicking them outside an open inventory menu, but for now it is what it is.
		//Fortunately, this means we can be much stricter about the validation criteria.

		$actionCount = count($data->getActions());
		if($actionCount > 2){
			if($actionCount > 5){
				throw new PacketHandlingException("Too many actions ($actionCount) in normal inventory transaction");
			}

			//Due to a bug in the game, this transaction type is still sent when a player edits a book. We don't need
			//these transactions for editing books, since we have BookEditPacket, so we can just ignore them.
			$this->session->getLogger()->debug("Ignoring normal inventory transaction with $actionCount actions (drop-item should have exactly 2 actions)");
			return false;
		}

		$sourceSlot = null;
		$clientItemStack = null;
		$droppedCount = null;

		foreach($data->getActions() as $networkInventoryAction){
			if($networkInventoryAction->sourceType === NetworkInventoryAction::SOURCE_WORLD && $networkInventoryAction->inventorySlot === NetworkInventoryAction::ACTION_MAGIC_SLOT_DROP_ITEM){
				$droppedCount = $networkInventoryAction->newItem->getItemStack()->getCount();
				if($droppedCount <= 0){
					throw new PacketHandlingException("Expected positive count for dropped item");
				}
			}elseif($networkInventoryAction->sourceType === NetworkInventoryAction::SOURCE_CONTAINER && $networkInventoryAction->windowId === ContainerIds::INVENTORY){
				//mobile players can drop an item from a non-selected hotbar slot
				$sourceSlot = $networkInventoryAction->inventorySlot;
				$clientItemStack = $networkInventoryAction->oldItem->getItemStack();
			}else{
				$this->session->getLogger()->debug("Unexpected inventory action type $networkInventoryAction->sourceType in drop item transaction");
				return false;
			}
		}
		if($sourceSlot === null || $clientItemStack === null || $droppedCount === null){
			$this->session->getLogger()->debug("Missing information in drop item transaction, need source slot, client item stack and dropped count");
			return false;
		}

		$inventory = $this->player->getInventory();

		if(!$inventory->slotExists($sourceSlot)){
			return false; //TODO: size desync??
		}

		$sourceSlotItem = $inventory->getItem($sourceSlot);
		if($sourceSlotItem->getCount() < $droppedCount){
			return false;
		}
		$serverItemStack = $this->session->getTypeConverter()->coreItemStackToNet($sourceSlotItem);
		//Sadly we don't have itemstack IDs here, so we have to compare the basic item properties to ensure that we're
		//dropping the item the client expects (inventory might be out of sync with the client).
		if(
			$serverItemStack->getId() !== $clientItemStack->getId() ||
			$serverItemStack->getMeta() !== $clientItemStack->getMeta() ||
			$serverItemStack->getCount() !== $clientItemStack->getCount() ||
			$serverItemStack->getBlockRuntimeId() !== $clientItemStack->getBlockRuntimeId()
			//Raw extraData may not match because of TAG_Compound key ordering differences, and decoding it to compare
			//is costly. Assume that we're in sync if id+meta+count+runtimeId match.
			//NB: Make sure $clientItemStack isn't used to create the dropped item, as that would allow the client
			//to change the item NBT since we're not validating it.
		){
			return false;
		}

		//this modifies $sourceSlotItem
		$droppedItem = $sourceSlotItem->pop($droppedCount);

		$builder = new TransactionBuilder();
		$builder->getActionBuilder($this->player->getPermanentWindow(PlayerInventoryType::INVENTORY))->setItem($sourceSlot, $sourceSlotItem);
		$builder->addAction(new DropItemAction($droppedItem));

		$transaction = new InventoryTransaction($this->player, $builder->generateActions());
		return $this->executeInventoryTransaction($transaction, $itemStackRequestId);
	}

	private function handleUseItemTransaction(UseItemTransactionData $data) : bool{
		switch($data->getActionType()){
			case UseItemTransactionData::ACTION_CLICK_BLOCK:
				//TODO: start hack for client spam bug
				$clickPos = $data->getClickPosition();
				$now = microtime(true);
				$spamBug = ($this->lastRightClickData !== null &&
					$now - $this->lastRightClickTime < 0.1 && //100ms
					$this->lastRightClickData->getHotbarSlot() === $data->getHotbarSlot() &&
					$this->lastRightClickData->getFace() === $data->getFace() &&
					$this->lastRightClickData->getPlayerPosition()->distanceSquared($data->getPlayerPosition()) < 0.00001 &&
					$this->lastRightClickData->getBlockPosition()->equals($data->getBlockPosition()) &&
					$this->lastRightClickData->getClickPosition()->distanceSquared($clickPos) < 0.00001 //signature spam bug has 0 distance, but allow some error
				);
				//get rid of continued spam if the player clicks and holds right-click
				if($spamBug){
					$this->lastRightClickTime = $now;
					throw new FilterNoisyPacketException();
				}
				//TODO: end hack for client spam bug

				self::validateFacing($data->getFace());
				self::validateClickPosition($clickPos);

				$blockPos = $data->getBlockPosition();
				$vBlockPos = new Vector3($blockPos->getX(), $blockPos->getY(), $blockPos->getZ());
				if($this->selectHotbarSlot($data->getHotbarSlot())){
					$this->lastRightClickTime = $now;
					$this->lastRightClickData = $data;
					$this->player->interactBlock($vBlockPos, $data->getFace(), $clickPos);
				}
				if($data->getClientInteractPrediction() === PredictedResult::SUCCESS){
					//If the item has an associated blockstate ID, this means it will only place one block.
					//We can avoid syncing the adjacent blocks of the place position in this case, since that's only
					//necessary if there might be multiple blocks around the placement location affected.
					//Adjacents of the clicked block are still always synced, since it's too complicated to figure out
					//if the client might've predicted something in this case. However, since the clicked block is always
					//"behind" the placed block, this shouldn't affect bridging or fast placement.
					//This would be much easier if the client would just tell us which blocks it thinks changed...
					$syncAdjacentFace = null;
					if($data->getItemInHand()->getItemStack()->getBlockRuntimeId() === ItemTranslator::NO_BLOCK_RUNTIME_ID){
						$syncAdjacentFace = $data->getFace();
					}
					$this->syncBlocksNearby($vBlockPos, $syncAdjacentFace);
				}
				return true;
			case UseItemTransactionData::ACTION_CLICK_AIR:
				if(!$this->selectHotbarSlot($data->getHotbarSlot())){
					return true;
				}
				if($this->player->isUsingItem()){
					if(!$this->player->consumeHeldItem()){
						$hungerAttr = $this->player->getAttributeMap()->get(Attribute::HUNGER) ?? throw new AssumptionFailedError();
						$hungerAttr->markSynchronized(false);
					}
					//TODO: workaround goat horns getting stuck in the "using item" state
					//this timed-trigger behaviour is also used for other items apart from food
					//in the future we'll generalise this logic and add proper hooks for it
					$this->player->setUsingItem(false);
					return true;
				}
				$this->player->useHeldItem();
				return true;
		}

		return false;
	}

	/**
	 * @throws PacketHandlingException
	 */
	private static function validateFacing(int $facing) : void{
		if(!in_array($facing, Facing::ALL, true)){
			throw new PacketHandlingException("Invalid facing value $facing");
		}
	}

	/**
	 * @throws PacketHandlingException
	 */
	private static function validateClickPosition(Vector3 $clickPos) : void{
		if(!is_finite($clickPos->x) || !is_finite($clickPos->y) || !is_finite($clickPos->z)){
			throw new PacketHandlingException("Click position must be finite");
		}
	}

	/**
	 * Syncs blocks nearby to ensure that the client and server agree on the world's blocks after a block interaction.
	 */
	private function syncBlocksNearby(Vector3 $blockPos, ?int $face) : void{
		if($blockPos->distanceSquared($this->player->getLocation()) < 10000){
			$blocks = $blockPos->sides();
			if($face !== null){
				$sidePos = $blockPos->getSide($face);

				/** @var Vector3[] $blocks */
				array_push($blocks, ...$sidePos->sides()); //getAllSides() on each of these will include $blockPos and $sidePos because they are next to each other
			}else{
				$blocks[] = $blockPos;
			}
			if($this->pendingBlockSyncs === null){
				$this->sendBlockUpdates($blocks);
				return;
			}
			foreach($blocks as $block){
				if(count($this->pendingBlockSyncs) >= self::MAX_BLOCK_SYNCS_PER_PACKET){
					break;
				}
				$this->pendingBlockSyncs["$block->x:$block->y:$block->z"] ??= $block;
			}
		}
	}

	/**
	 * @param Vector3[] $blocks
	 */
	private function sendBlockUpdates(array $blocks) : void{
		foreach($this->player->getWorld()->createBlockUpdatePackets($blocks) as $packet){
			$this->session->sendDataPacket($packet);
		}
	}

	private function handleUseItemOnEntityTransaction(UseItemOnEntityTransactionData $data) : bool{
		$target = $this->player->getWorld()->getEntity($data->getActorRuntimeId());
		//TODO: HACK! We really shouldn't be keeping disconnected players (and generally flagged-for-despawn entities)
		//in the world's entity table, but changing that is too risky for a hotfix. This workaround will do for now.
		if($target === null || $target->isFlaggedForDespawn()){
			$this->session->getHitTrace()?->result("target_unavailable");
			return false;
		}

		self::validateClickPosition($data->getClickPosition());
		if(!$this->selectHotbarSlot($data->getHotbarSlot())){
			$this->session->getHitTrace()?->result("slot_rejected");
			return true;
		}

		switch($data->getActionType()){
			case UseItemOnEntityTransactionData::ACTION_INTERACT:
				$this->player->interactEntity($target, $data->getClickPosition());
				return true;
			case UseItemOnEntityTransactionData::ACTION_ATTACK:
				$this->player->attackEntity($target);
				return true;
		}

		return false;
	}

	private function handleReleaseItemTransaction(ReleaseItemTransactionData $data) : bool{
		if(!$this->selectHotbarSlot($data->getHotbarSlot())){
			return true;
		}

		if($data->getActionType() === ReleaseItemTransactionData::ACTION_RELEASE){
			$this->player->releaseHeldItem();
			return true;
		}

		return false;
	}

	private function handleSingleItemStackRequest(ItemStackRequest $request) : ?ItemStackResponseBuilder{
		if(count($request->getActions()) > 60){
			//recipe book auto crafting can affect all slots of the inventory when consuming inputs or producing outputs
			//this means there could be as many as 50 CraftingConsumeInput actions or Place (taking the result) actions
			//in a single request (there are certain ways items can be arranged which will result in the same stack
			//being taken from multiple times, but this is behaviour with a calculable limit)
			//this means there SHOULD be AT MOST 53 actions in a single request, but 60 is a nice round number.
			//n64Stacks = ?
			//n1Stacks = 45 - n64Stacks
			//nItemsRequiredFor1Craft = 9
			//nResults = floor((n1Stacks + (n64Stacks * 64)) / nItemsRequiredFor1Craft)
			//nTakeActionsTotal = floor(64 / nResults) + max(1, 64 % nResults) + ((nResults * nItemsRequiredFor1Craft) - (n64Stacks * 64))
			throw new PacketHandlingException("Too many actions in ItemStackRequest");
		}
		$virtualWindow = $this->inventoryManager->getVirtualWindow();
		$requestId = $request->getRequestId();
		if(($virtualWindow !== null || ($requestId < 0 && ($requestId & 1) !== 0)) &&
			!$this->inventoryManager->recordStackRequest($requestId)){
			return null;
		}
		if($this->inventoryManager->isClosingVirtualWindow() || $this->session->isChangingDimension()){
			return null;
		}
		$window = $this->player->getCurrentWindow();
		if($window instanceof BlockInventoryWindow && !$window->isUsable()){
			//nothing else closes a window whose block is out of reach or gone, so this request must not reach it
			$this->player->removeCurrentWindow();
		}
		$executor = new ItemStackRequestExecutor($this->player, $this->inventoryManager, $request, $virtualWindow);
		try{
			$transaction = $executor->generateInventoryTransaction();
			if(!$executor->allowVirtualInteraction($transaction)){
				return null;
			}
			$result = $transaction === null || $this->executeInventoryTransaction($transaction, $request->getRequestId(), $virtualWindow !== null);
		}catch(ItemStackRequestProcessException|TransactionValidationException $e){
			$result = false;
			$this->session->getLogger()->debug("ItemStackRequest #" . $request->getRequestId() . " failed: " . $e->getMessage());
			if($virtualWindow === null && !$executor->hasClosedVirtualReference()){
				$this->inventoryManager->requestSyncAll();
			}
		}
		if(!$result && $virtualWindow !== null){
			$executor->reconcileVirtualRequest();
		}

		return $result ? $executor->getItemStackResponseBuilder() : null;
	}

	public function handleItemStackRequest(ItemStackRequestPacket $packet) : bool{
		$requests = $packet->getRequests();
		if(count($requests) > self::MAX_ITEM_STACK_REQUESTS){
			throw PacketHandlingException::limit("Too many requests in ItemStackRequestPacket", count($requests), self::MAX_ITEM_STACK_REQUESTS);
		}
		if($this->inventoryManager->isProcessingStackRequests()){
			return true;
		}
		$this->inventoryManager->beginStackRequestBatch();
		try{
			$duplicates = [];
			if(count($requests) > 1){
				foreach($requests as $request){
					$id = $request->getRequestId();
					$duplicates[$id] = isset($duplicates[$id]);
				}
			}
			$responses = [];
			foreach($requests as $request){
				$id = $request->getRequestId();
				if($duplicates[$id] ?? false){
					$this->inventoryManager->recordStackRequest($id);
					$responses[] = ItemStackResponseBuilder::error($id);
				}else{
					$responses[] = $this->handleSingleItemStackRequest($request)?->build() ?? ItemStackResponseBuilder::error($id);
				}
			}
			$this->sendStackResponses($responses);
		}finally{
			$this->inventoryManager->endStackRequestBatch();
		}

		return true;
	}

	/** @param list<ItemStackResponse> $responses */
	private function sendStackResponses(array $responses) : void{
		$packet = ItemStackResponsePacket::create($responses);
		if($this->inventoryManager->getVirtualWindow() === null && !$this->inventoryManager->isClosingVirtualWindow()){
			$this->session->sendDataPacket($packet);
		}else{
			$this->inventoryManager->sendVirtualStackResponse($packet);
		}
	}

	private function selectHotbarSlot(int $slot) : bool{
		$this->inventoryManager->onClientSelectHotbarSlot($slot);
		if(!$this->player->selectHotbarSlot($slot)){
			if($this->player->isUsingItem()){
				$this->player->setUsingItem(false);
			}
			$this->inventoryManager->syncSelectedHotbarSlot();
			return false;
		}
		if($this->lastRightClickData !== null && $this->lastRightClickData->getHotbarSlot() !== $slot){
			$this->lastRightClickData = null;
		}
		return true;
	}

	public function handleMobEquipment(MobEquipmentPacket $packet) : bool{
		if($packet->windowId === ContainerIds::OFFHAND){
			return true; //this happens when we put an item into the offhand
		}
		if($packet->windowId === ContainerIds::INVENTORY){
			$this->selectHotbarSlot($packet->hotbarSlot);
			return true;
		}
		return false;
	}

	public function handleInteract(InteractPacket $packet) : bool{
		if($packet->action === InteractPacket::ACTION_MOUSEOVER){
			//TODO HACK: silence useless spam (MCPE 1.8)
			//due to some messy Mojang hacks, it sends this when changing the held item now, which causes us to think
			//the inventory was closed when it wasn't.
			//this is also sent whenever entity metadata updates, which can get really spammy.
			//TODO: implement handling for this where it matters
			return true;
		}
		$target = $this->player->getWorld()->getEntity($packet->targetActorRuntimeId);
		if($target === null){
			return false;
		}
		if($packet->action === InteractPacket::ACTION_OPEN_INVENTORY && $target === $this->player){
			//the client can't have another window open; one left on the player would outlive the manager's tracking
			if($this->player->getCurrentWindow() !== null){
				$this->player->removeCurrentWindow();
				if($this->player->getCurrentWindow() !== null){
					//a plugin reopened a window from the close event; opening ours would cancel it
					return true;
				}
			}
			$this->inventoryManager->onClientOpenMainInventory();
			return true;
		}
		return false; //TODO
	}

	public function handleBlockPickRequest(BlockPickRequestPacket $packet) : bool{
		return $this->session->isChangingDimension() ||
			$this->player->pickBlock(new Vector3($packet->blockPosition->getX(), $packet->blockPosition->getY(), $packet->blockPosition->getZ()), $packet->addUserData);
	}

	public function handleActorPickRequest(ActorPickRequestPacket $packet) : bool{
		return $this->session->isChangingDimension() || $this->player->pickEntity($packet->actorUniqueId);
	}

	public function handleServerboundLoadingScreen(ServerboundLoadingScreenPacket $packet) : bool{
		if($packet->getLoadingScreenType() === LoadingScreenType::STOP_LOADING_SCREEN){
			$this->session->onLoadingScreenClosed($packet->getLoadingScreenId());
		}
		return true;
	}

	public function handlePlayerAction(PlayerActionPacket $packet) : bool{
		return $this->handlePlayerActionFromData($packet->action, $packet->blockPosition, $packet->face);
	}

	private function handlePlayerActionFromData(int $action, BlockPosition $blockPosition, int $face) : bool{
		if($this->session->isChangingDimension()){
			return true;
		}
		$pos = new Vector3($blockPosition->getX(), $blockPosition->getY(), $blockPosition->getZ());

		switch($action){
			case PlayerAction::START_BREAK:
			case PlayerAction::CONTINUE_DESTROY_BLOCK: //destroy the next block while holding down left click
				self::validateFacing($face);
				if($this->lastBlockAttacked !== null && $blockPosition->equals($this->lastBlockAttacked)){
					//the client will send CONTINUE_DESTROY_BLOCK for the currently targeted block directly before it
					//sends PREDICT_DESTROY_BLOCK, but also when it starts to break the block
					//this seems like a bug in the client and would cause spurious left-click events if we allowed it to
					//be delivered to the player
					break;
				}
				if(!$this->player->attackBlock($pos, $face)){
					$this->syncBlocksNearby($pos, $face);
				}
				$this->lastBlockAttacked = $blockPosition;

				break;

			case PlayerAction::ABORT_BREAK:
			case PlayerAction::STOP_BREAK:
				$this->player->stopBreakBlock($pos);
				$this->lastBlockAttacked = null;
				break;
			case PlayerAction::START_SLEEPING:
				//unused
				break;
			case PlayerAction::STOP_SLEEPING:
				$this->player->stopSleep();
				break;
			case PlayerAction::CRACK_BREAK:
				self::validateFacing($face);
				$this->player->continueBreakBlock($pos, $face);
				$this->lastBlockAttacked = $blockPosition;
				break;
			case PlayerAction::INTERACT_BLOCK: //TODO: ignored (for now)
				break;
			case PlayerAction::CREATIVE_PLAYER_DESTROY_BLOCK:
				//in server auth block breaking, we get PREDICT_DESTROY_BLOCK anyway, so this action is redundant
				break;
			case PlayerAction::PREDICT_DESTROY_BLOCK:
				self::validateFacing($face);
				if(!$this->player->breakBlock($pos)){
					$this->syncBlocksNearby($pos, $face);
				}
				$this->lastBlockAttacked = null;
				break;
			case PlayerAction::START_ITEM_USE_ON:
			case PlayerAction::STOP_ITEM_USE_ON:
				//TODO: this has no obvious use and seems only used for analytics in vanilla - ignore it
				break;
			case PlayerAction::DIMENSION_CHANGE_ACK:
				//the closing loading screen is what ends a dimension change
				break;
			default:
				$this->session->getLogger()->debug("Unhandled/unknown player action type " . $action);
				return false;
		}

		$this->player->setUsingItem(false);

		return true;
	}

	public function handleAnimate(AnimatePacket $packet) : bool{
		//this spams harder than a firehose on left click if "Improved Input Response" is enabled, and we don't even
		//use it anyway :<
		throw new FilterNoisyPacketException();
	}

	public function handleContainerClose(ContainerClosePacket $packet) : bool{
		if($packet->windowType !== WindowTypes::VIRTUAL_CONTAINER){
			$this->inventoryManager->onClientRemoveWindow($packet->windowId);
		}
		return true;
	}

	public function handleVirtualContainerClose(VirtualContainerClosePacket $packet) : bool{
		$this->inventoryManager->onClientVirtualClose($packet);
		return true;
	}

	/**
	 * @throws PacketHandlingException
	 */
	private function updateSignText(CompoundTag $nbt, string $tagName, bool $frontFace, BaseSign $block, Vector3 $pos) : bool{
		$textTag = $nbt->getTag($tagName);
		if(!$textTag instanceof CompoundTag){
			throw new PacketHandlingException("Invalid tag type " . get_debug_type($textTag) . " for tag \"$tagName\" in sign update data");
		}
		$textBlobTag = $textTag->getTag(Sign::TAG_TEXT_BLOB);
		if(!$textBlobTag instanceof StringTag){
			throw new PacketHandlingException("Invalid tag type " . get_debug_type($textBlobTag) . " for tag \"" . Sign::TAG_TEXT_BLOB . "\" in sign update data");
		}

		try{
			$text = SignText::fromBlob($textBlobTag->getValue());
		}catch(\InvalidArgumentException $e){
			throw PacketHandlingException::wrap($e, "Invalid sign text update");
		}

		$oldText = $block->getFaceText($frontFace);
		if($text->getLines() === $oldText->getLines()){
			return false;
		}

		try{
			if(!$block->updateFaceText($this->player, $frontFace, $text)){
				foreach($this->player->getWorld()->createBlockUpdatePackets([$pos]) as $updatePacket){
					$this->session->sendDataPacket($updatePacket);
				}
				return false;
			}
			return true;
		}catch(\UnexpectedValueException $e){
			throw PacketHandlingException::wrap($e);
		}
	}

	public function handleBlockActorData(BlockActorDataPacket $packet) : bool{
		if($this->session->isChangingDimension()){
			return true;
		}
		$pos = new Vector3($packet->blockPosition->getX(), $packet->blockPosition->getY(), $packet->blockPosition->getZ());
		if($pos->distanceSquared($this->player->getLocation()) > 10000){
			return false;
		}

		$block = $this->player->getLocation()->getWorld()->getBlock($pos);
		$nbt = $packet->nbt->getRoot();
		if(!($nbt instanceof CompoundTag)) throw new AssumptionFailedError("PHPStan should ensure this is a CompoundTag"); //for phpstorm's benefit

		if($block instanceof BaseSign){
			if(!$this->updateSignText($nbt, Sign::TAG_FRONT_TEXT, true, $block, $pos)){
				//only one side can be updated at a time
				$this->updateSignText($nbt, Sign::TAG_BACK_TEXT, false, $block, $pos);
			}

			return true;
		}

		return false;
	}

	public function handleSetPlayerGameType(SetPlayerGameTypePacket $packet) : bool{
		$gameMode = $this->session->getTypeConverter()->protocolGameModeToCore($packet->gamemode);
		if($gameMode !== $this->player->getGamemode()){
			//Set this back to default. TODO: handle this properly
			$this->session->syncGameMode($this->player->getGamemode(), true);
		}
		return true;
	}

	public function handleRequestChunkRadius(RequestChunkRadiusPacket $packet) : bool{
		$this->player->setViewDistance($packet->radius);

		return true;
	}

	public function handleCommandRequest(CommandRequestPacket $packet) : bool{
		if(str_starts_with($packet->command, '/')){
			if($this->takeChatToken()){
				$this->player->chat($packet->command);
			}
			return true;
		}
		return false;
	}

	public function handlePlayerSkin(PlayerSkinPacket $packet) : bool{
		if($packet->skin->getFullSkinId() === $this->lastRequestedFullSkinId){
			//TODO: HACK! In 1.19.60, the client sends its skin back to us if we sent it a skin different from the one
			//it's using. We need to prevent this from causing a feedback loop.
			$this->session->getLogger()->debug("Refused duplicate skin change request");
			$this->pendingSkin = null;
			return true;
		}
		if(hrtime(true) < $this->nextSkinChangeNs){
			//skins are costly to validate and are sent to every viewer, so only the latest one waits out the interval
			$this->session->getLogger()->debug("Deferred skin change request, too soon after the previous one");
			$this->pendingSkin = $packet;
			return true;
		}
		return $this->changeSkin($packet);
	}

	/**
	 * @throws PacketHandlingException
	 */
	private function changeSkin(PlayerSkinPacket $packet) : bool{
		$this->pendingSkin = null;
		$this->nextSkinChangeNs = hrtime(true) + self::MIN_SKIN_CHANGE_INTERVAL_NS;
		$this->lastRequestedFullSkinId = $packet->skin->getFullSkinId();

		$this->session->getLogger()->debug("Processing skin change request");
		try{
			$skin = $this->session->getTypeConverter()->getSkinAdapter()->fromSkinData($packet->skin);
		}catch(InvalidSkinException $e){
			throw PacketHandlingException::wrap($e, "Invalid skin in PlayerSkinPacket");
		}
		return $this->player->changeSkin($skin, $packet->newSkinName, $packet->oldSkinName);
	}

	/**
	 * @throws PacketHandlingException
	 */
	private function checkBookText(string $string, string $fieldName, int $softLimit, int $hardLimit, bool &$cancel) : string{
		if(strlen($string) > $hardLimit){
			throw new PacketHandlingException(sprintf("Book %s must be at most %d bytes, but have %d bytes", $fieldName, $hardLimit, strlen($string)));
		}

		$result = TextFormat::clean($string, false);
		//strlen() is O(1), mb_strlen() is O(n)
		if(strlen($result) > $softLimit * 4 || mb_strlen($result, 'UTF-8') > $softLimit){
			$cancel = true;
			$this->session->getLogger()->debug("Cancelled book edit due to $fieldName exceeded soft limit of $softLimit chars");
		}

		return $result;
	}

	public function handleBookEdit(BookEditPacket $packet) : bool{
		$inventory = $this->player->getInventory();
		if(!$inventory->slotExists($packet->inventorySlot)){
			return false;
		}
		//TODO: break this up into book API things
		$oldBook = $inventory->getItem($packet->inventorySlot);
		if(!($oldBook instanceof WritableBook)){
			return false;
		}

		$newBook = clone $oldBook;
		$modifiedPages = [];
		$cancel = false;
		//clients make at most 50 pages, so anything further would only fill the book with empty pages
		$maxPageNumber = max(49, count($oldBook->getPages()));
		switch($packet->type){
			case BookEditPacket::TYPE_REPLACE_PAGE:
				$text = self::checkBookText($packet->text, "page text", self::PAGE_LENGTH_SOFT_LIMIT_CHARS, WritableBookPage::PAGE_LENGTH_HARD_LIMIT_BYTES, $cancel);
				if($packet->pageNumber < 0){
					throw new PacketHandlingException("Page number cannot be negative");
				}
				if($packet->pageNumber > $maxPageNumber){
					throw PacketHandlingException::limit("Book page number too large", $packet->pageNumber, $maxPageNumber);
				}
				$newBook->setPageText($packet->pageNumber, $text);
				$modifiedPages[] = $packet->pageNumber;
				break;
			case BookEditPacket::TYPE_ADD_PAGE:
				if(!$newBook->pageExists($packet->pageNumber)){
					//this may only come before a page which already exists
					//TODO: the client can send insert-before actions on trailing client-side pages which cause odd behaviour on the server
					return false;
				}
				$text = self::checkBookText($packet->text, "page text", self::PAGE_LENGTH_SOFT_LIMIT_CHARS, WritableBookPage::PAGE_LENGTH_HARD_LIMIT_BYTES, $cancel);
				$newBook->insertPage($packet->pageNumber, $text);
				$modifiedPages[] = $packet->pageNumber;
				break;
			case BookEditPacket::TYPE_DELETE_PAGE:
				if(!$newBook->pageExists($packet->pageNumber)){
					return false;
				}
				$newBook->deletePage($packet->pageNumber);
				$modifiedPages[] = $packet->pageNumber;
				break;
			case BookEditPacket::TYPE_SWAP_PAGES:
				if($packet->pageNumber < 0 || $packet->secondaryPageNumber < 0){
					throw new PacketHandlingException("Page numbers cannot be negative");
				}
				if(max($packet->pageNumber, $packet->secondaryPageNumber) > $maxPageNumber){
					throw PacketHandlingException::limit("Book page number too large", max($packet->pageNumber, $packet->secondaryPageNumber), $maxPageNumber);
				}
				if(!$newBook->pageExists($packet->pageNumber) || !$newBook->pageExists($packet->secondaryPageNumber)){
					//the client will create pages on its own without telling us until it tries to switch them
					$newBook->addPage(max($packet->pageNumber, $packet->secondaryPageNumber));
				}
				$newBook->swapPages($packet->pageNumber, $packet->secondaryPageNumber);
				$modifiedPages = [$packet->pageNumber, $packet->secondaryPageNumber];
				break;
			case BookEditPacket::TYPE_SIGN_BOOK:
				$title = self::checkBookText($packet->title, "title", 16, Limits::INT16_MAX, $cancel);
				//this one doesn't have a limit in vanilla, so we have to improvise
				$author = self::checkBookText($packet->author, "author", 256, Limits::INT16_MAX, $cancel);

				$newBook = VanillaItems::WRITTEN_BOOK()
					->setPages($oldBook->getPages())
					->setAuthor($author)
					->setTitle($title)
					->setGeneration(WrittenBook::GENERATION_ORIGINAL);
				break;
			default:
				return false;
		}

		//for redundancy, in case of protocol changes, we don't want to pass these directly
		$action = match($packet->type){
			BookEditPacket::TYPE_REPLACE_PAGE => PlayerEditBookEvent::ACTION_REPLACE_PAGE,
			BookEditPacket::TYPE_ADD_PAGE => PlayerEditBookEvent::ACTION_ADD_PAGE,
			BookEditPacket::TYPE_DELETE_PAGE => PlayerEditBookEvent::ACTION_DELETE_PAGE,
			BookEditPacket::TYPE_SWAP_PAGES => PlayerEditBookEvent::ACTION_SWAP_PAGES,
			BookEditPacket::TYPE_SIGN_BOOK => PlayerEditBookEvent::ACTION_SIGN_BOOK,
			default => throw new AssumptionFailedError("We already filtered unknown types in the switch above")
		};

		/*
		 * Plugins may have created books with more than 50 pages; we allow plugins to do this, but not players.
		 * Don't allow the page count to grow past 50, but allow deleting, swapping or altering text of existing pages.
		 */
		$oldPageCount = count($oldBook->getPages());
		$newPageCount = count($newBook->getPages());
		if(($newPageCount > $oldPageCount && $newPageCount > 50)){
			$this->session->getLogger()->debug("Cancelled book edit due to adding too many pages (new page count would be $newPageCount)");
			$cancel = true;
		}

		$event = new PlayerEditBookEvent($this->player, $oldBook, $newBook, $action, $modifiedPages);
		if($cancel){
			$event->cancel();
		}

		$event->call();
		if($event->isCancelled()){
			return true;
		}

		$this->player->getInventory()->setItem($packet->inventorySlot, $event->getNewBook());

		return true;
	}

	public function handleNpcRequest(NpcRequestPacket $packet) : bool{
		$this->session->getNpcDialogueControllerIfCreated()?->handleResponse($packet);
		return true;
	}

	public function handleServerboundDataStore(ServerboundDataStorePacket $packet) : bool{
		$this->session->getDataDrivenForms()?->handleUpdate($packet->getUpdate());
		return true;
	}

	public function handleServerboundDataDrivenScreenClosed(ServerboundDataDrivenScreenClosedPacket $packet) : bool{
		$this->session->getDataDrivenForms()?->handleClosed($packet);
		return true;
	}

	public function handleModalFormResponse(ModalFormResponsePacket $packet) : bool{
		if($packet->cancelReason !== null){
			//TODO: make APIs for this to allow plugins to use this information
			return $this->player->onFormSubmit($packet->formId, null);
		}elseif($packet->formData !== null){
			if(strlen($packet->formData) > self::MAX_FORM_RESPONSE_SIZE){
				throw new PacketHandlingException("Form response data too large, refusing to decode (received" . strlen($packet->formData) . " bytes, max " . self::MAX_FORM_RESPONSE_SIZE . " bytes)");
			}
			if(!$this->player->hasPendingForm($packet->formId)){
				$this->session->getLogger()->debug("Got unexpected response for form $packet->formId");
				return false;
			}
			try{
				$responseData = json_decode($packet->formData, true, self::MAX_FORM_RESPONSE_DEPTH, JSON_THROW_ON_ERROR);
			}catch(\JsonException $e){
				throw PacketHandlingException::wrap($e, "Failed to decode form response data");
			}
			return $this->player->onFormSubmit($packet->formId, $responseData);
		}else{
			throw new PacketHandlingException("Expected either formData or cancelReason to be set in ModalFormResponsePacket");
		}
	}

	public function handleClientCameraAimAssist(ClientCameraAimAssistPacket $packet) : bool{
		$this->player->getCameraIfCreated()?->onClientAimAssist($packet->getAllowAimAssist());
		return true;
	}

	public function handleLecternUpdate(LecternUpdatePacket $packet) : bool{
		if($this->session->isChangingDimension()){
			return true;
		}
		$pos = $packet->blockPosition;
		$chunkX = $pos->getX() >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $pos->getZ() >> Chunk::COORD_BIT_SIZE;
		$world = $this->player->getWorld();
		if(!$world->isChunkLoaded($chunkX, $chunkZ) || $world->isChunkLocked($chunkX, $chunkZ)){
			return false;
		}

		$lectern = $world->getBlockAt($pos->getX(), $pos->getY(), $pos->getZ());
		if($lectern instanceof Lectern && $this->player->canInteract($lectern->getPosition(), 15)){
			if(!$lectern->onPageTurn($packet->page)){
				$this->syncBlocksNearby($lectern->getPosition(), null);
			}
			return true;
		}

		return false;
	}

	public function handleEmote(EmotePacket $packet) : bool{
		$emoteId = $packet->getEmoteId();
		if(strlen($emoteId) > Human::MAX_EMOTE_ID_BYTES){
			throw PacketHandlingException::limit("Emote ID too long", strlen($emoteId), Human::MAX_EMOTE_ID_BYTES);
		}
		$this->player->emote($emoteId);
		return true;
	}
}
