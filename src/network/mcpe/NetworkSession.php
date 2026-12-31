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

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\DataDecodeException;
use pmmp\encoding\VarInt;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\protocol\ChangeDimensionPacket;
use pocketmine\network\mcpe\protocol\ChunkRadiusUpdatedPacket;
use pocketmine\network\mcpe\protocol\ClientboundCloseFormPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\mcpe\protocol\ModalFormRequestPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NetworkChunkPublisherUpdatePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\OpenSignPacket;
use pocketmine\network\mcpe\protocol\Packet;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\PlayerListPacket;
use pocketmine\network\mcpe\protocol\PlayerStartItemCooldownPacket;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\ServerToClientHandshakePacket;
use pocketmine\network\mcpe\protocol\SetDifficultyPacket;
use pocketmine\network\mcpe\protocol\SetPlayerGameTypePacket;
use pocketmine\network\mcpe\protocol\SetSpawnPositionPacket;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\network\mcpe\protocol\SetTitlePacket;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\network\mcpe\protocol\ToastRequestPacket;
use pocketmine\network\mcpe\protocol\TransferPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesData;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\command\CommandPermissions;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\protocol\types\DisconnectReason;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\PlayerListEntry;
use pocketmine\network\mcpe\protocol\types\PlayerPermissions;
use pocketmine\network\mcpe\protocol\types\SCTPRecoveryProfile;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\network\mcpe\protocol\UpdateAdventureSettingsPacket;
use pocketmine\utils\Limits;
use quark\command\argument\SoftEnum;
use quark\ddui\CustomForm as DataDrivenForm;
use quark\ddui\FormController as DataDrivenFormController;
use quark\ddui\FormSession as DataDrivenFormSession;
use quark\entity\effect\EffectInstance;
use quark\event\player\PlayerDuplicateLoginEvent;
use quark\event\player\PlayerIdentityVerifyEvent;
use quark\event\player\PlayerResourcePackOfferEvent;
use quark\event\server\DataPacketDecodeEvent;
use quark\event\server\DataPacketReceiveEvent;
use quark\event\server\DataPacketSendEvent;
use quark\form\Form;
use quark\item\Item;
use quark\lang\KnownTranslationFactory;
use quark\lang\Translatable;
use quark\math\Vector3;
use quark\network\FilterNoisyPacketException;
use quark\network\mcpe\cache\ChunkCache;
use quark\network\mcpe\command\CommandMetadataAdapter;
use quark\network\mcpe\command\SoftEnumUpdates;
use quark\network\mcpe\compression\Compressor;
use quark\network\mcpe\compression\DecompressionException;
use quark\network\mcpe\compression\NativeCompressor;
use quark\network\mcpe\convert\LegacySkinAdapter;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\encryption\DecryptionException;
use quark\network\mcpe\encryption\EncryptionContext;
use quark\network\mcpe\encryption\PrepareEncryptionTask;
use quark\network\mcpe\handler\DeathPacketHandler;
use quark\network\mcpe\handler\HandshakePacketHandler;
use quark\network\mcpe\handler\InGamePacketHandler;
use quark\network\mcpe\handler\LoginPacketHandler;
use quark\network\mcpe\handler\PacketHandler;
use quark\network\mcpe\handler\PacketHandlerAction;
use quark\network\mcpe\handler\PacketHandlerInspector;
use quark\network\mcpe\handler\PreSpawnPacketHandler;
use quark\network\mcpe\handler\ResourcePacksPacketHandler;
use quark\network\mcpe\handler\SessionStartPacketHandler;
use quark\network\mcpe\handler\SpawnResponsePacketHandler;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\network\NetworkSessionManager;
use quark\network\PacketHandlingException;
use quark\network\TransportIdentityException;
use quark\network\TransportIdentityKey;
use quark\permission\DefaultPermissionNames;
use quark\permission\DefaultPermissions;
use quark\player\GameMode;
use quark\player\Player;
use quark\player\PlayerInfo;
use quark\player\XboxLivePlayerInfo;
use quark\pulse\internal\PulseHitTrace;
use quark\pulse\internal\PulseNetwork;
use quark\pulse\internal\PulseNetworkWork;
use quark\pulse\internal\PulseZones;
use quark\pulse\Pulse;
use quark\Server;
use quark\utils\AssumptionFailedError;
use quark\utils\ObjectSet;
use quark\utils\TextFormat;
use quark\utils\Utils;
use quark\world\format\io\GlobalItemDataHandlers;
use quark\world\Position;
use quark\world\Weather;
use quark\world\World;
use quark\YmlServerProperties;
use Vow\CancelledException;
use Vow\Deferred;
use Vow\Promise;
use function array_chunk;
use function array_push;
use function bin2hex;
use function chr;
use function count;
use function hrtime;
use function implode;
use function intdiv;
use function is_string;
use function json_encode;
use function ord;
use function random_bytes;
use function random_int;
use function str_split;
use function strcasecmp;
use function strlen;
use function substr;
use function time;
use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

class NetworkSession{
	private const int INCOMING_PACKET_BATCH_PER_TICK = 2; //usually max 1 per tick, but transactions arrive separately
	private const int INCOMING_PACKET_BATCH_BUFFER_TICKS = 100; //enough to account for a 5-second lag spike

	private const int INCOMING_GAME_PACKETS_PER_TICK = 2;
	private const int INCOMING_GAME_PACKETS_BUFFER_TICKS = 100;

	private const int INCOMING_PACKET_BATCH_HARD_LIMIT = 300;
	//how long a client may stay on a dimension loading screen after it was told to spawn
	private const int DIMENSION_CHANGE_TIMEOUT_TICKS = 600;
	//how long a player already counted online may take to load spawn terrain and report itself initialized
	private const int SPAWN_TIMEOUT_SECONDS = 120;
	private const int STACK_PING_INTERVAL_TICKS = 100;
	private const int STACK_PING_TIMEOUT_NS = 5_000_000_000;

	private const int PLAYER_LIST_ENTRIES_PER_PACKET = 100;
	/**
	 * Packets that decode into trees or long lists before any handler can check them, capped so a small packet can't
	 * expand into a lot of memory. Sign edits are a few strings in two compounds, the others stay far below their caps.
	 */
	private const array MAX_PACKET_BYTES = [
		ProtocolInfo::CLIENT_CAMERA_AIM_ASSIST_PACKET => 512,
		ProtocolInfo::NPC_REQUEST_PACKET => 2048,
		ProtocolInfo::NETWORK_STACK_LATENCY_PACKET => 14, // up to 5 header bytes, 8 timestamp bytes, 1 flag
		ProtocolInfo::BLOCK_ACTOR_DATA_PACKET => 16 * 1024,
		ProtocolInfo::PLAYER_AUTH_INPUT_PACKET => 128 * 1024,
		ProtocolInfo::ITEM_STACK_REQUEST_PACKET => 256 * 1024,
		ProtocolInfo::VIRTUAL_CONTAINER_CLOSE_PACKET => 17,
		ProtocolInfo::SERVERBOUND_DATA_STORE_PACKET => DataDrivenForm::MAX_TEXT_BYTES + 128,
		ProtocolInfo::SERVERBOUND_DATA_DRIVEN_SCREEN_CLOSED_PACKET => 128,
	];

	private PacketRateLimiter $packetBatchLimiter;
	private PacketRateLimiter $gamePacketLimiter;

	private \PrefixedLogger $logger;
	private ?Player $player = null;
	private ?PlayerInfo $info = null;
	private ?int $ping = null;
	private ?int $nextStackPingTick = null;
	private ?int $stackPingTimestamp = null;
	private int $stackPingSentAt = 0;

	private ?PacketHandler $handler = null;
	/**
	 * @var PacketHandlerAction[]|null
	 * @phpstan-var array<class-string<Packet>, PacketHandlerAction>|null
	 */
	private ?array $handlerActions = null;

	private bool $connected = true;
	private bool $disconnectGuard = false;
	private bool $loggedIn = false;
	private bool $authenticated = false;
	private int $connectTime;
	private int $spawnDeadline = PHP_INT_MAX;
	private ?CompoundTag $cachedOfflinePlayerData = null;

	private ?EncryptionContext $cipher = null;

	/**
	 * Encoded packets waiting for the next flush.
	 *
	 * @phpstan-var list<string>
	 */
	private array $sendBuffer = [];
	/** @phpstan-var list<Deferred<null>> */
	private array $sendBufferAckPromises = [];

	/** @phpstan-var \SplQueue<array{Promise<string>|string, list<Deferred<null>>, bool}> */
	private \SplQueue $compressedQueue;
	private bool $transportBackpressured = false;
	private ?PulseHitTrace $hitTrace = null;
	private bool $latencySensitiveFlushEnabled;
	private bool $attackFeedbackFlushed = false;
	private bool $syncingCombatAttributes = false;
	private bool $victimFeedbackFlushed = false;
	private bool $commandSyncPending = false;
	/** @phpstan-var array<string, int> */
	private array $softEnumVersions = [];
	private bool $forceAsyncCompression = true;
	private bool $enableCompression = false; //disabled until handshake completed

	/** @phpstan-var DimensionIds::* the dimension the client is in or loading into */
	private int $clientDimension = DimensionIds::OVERWORLD;
	/** Loading screen of a dimension change the client hasn't finished */
	private ?int $dimensionChangeId = null;
	private int $lastLoadingScreenId = 0;
	private int $dimensionChangeDeadline = PHP_INT_MAX;
	private bool $dimensionTerrainReady = false;
	private bool $dimensionScreenClosed = false;
	private bool $sendingDimensionChange = false;

	/** @var array<int, array{int, \Closure(): void}> */
	private array $pendingChunkSends = [];
	private int $nextChunkSendId = 0;

	private int $nextAckReceiptId = 0;
	/** @phpstan-var array<int, list<Deferred<null>>> */
	private array $ackPromisesByReceiptId = [];

	private ?InventoryManager $invManager = null;
	private ?NpcDialogueController $npcDialogue = null;
	private ?DataDrivenFormController $dataDrivenForms = null;

	/**
	 * @var \Closure[]|ObjectSet
	 * @phpstan-var ObjectSet<\Closure() : void>
	 */
	private ObjectSet $disposeHooks;

	private string $noisyPacketBuffer = "";
	private int $noisyPacketsDropped = 0;
	private int $pulseGeneration = 0;
	private int $pulseSessionId = 0;
	private ?int $protocolVersion = null;
	private string $connectionPhase = "session_start";
	/** @phpstan-var array{string, string, string, string}|null display name, UUID, XUID and client key DER the transport verified */
	private ?array $transportVerifiedLogin = null;

	private function getPulseNetwork() : ?PulseNetwork{
		$network = Pulse::getNetworkTelemetry();
		if($network !== null && $this->pulseGeneration !== $network->generation){
			$this->pulseGeneration = $network->generation;
			$this->pulseSessionId = $network->session($this->protocolVersion, $this->connectionPhase);
		}
		return $network;
	}

	/** @internal */
	public function recordProtocolVersion(int $version) : void{
		$this->protocolVersion = $version;
		$this->getPulseNetwork()?->updateSession($this->pulseSessionId, $version, $this->connectionPhase);
	}

	/** @internal */
	public function canOpenVirtualInventory() : bool{
		return $this->protocolVersion !== null && $this->protocolVersion >= 2259 && $this->isConnected() &&
			$this->getHandler() instanceof InGamePacketHandler && !$this->isChangingDimension();
	}

	/** @internal */
	public function setVirtualCloseTimeout(bool $pending) : void{
		if($pending){
			$this->manager->startVirtualCloseTimeout($this);
		}else{
			$this->manager->cancelVirtualCloseTimeout($this);
		}
	}

	/** @internal */
	public function recordNetworkSecurityEvent(string $reason, string $action, ?int $packetId = null, ?int $observed = null, ?int $limit = null) : void{
		$this->getPulseNetwork()?->event($this->pulseSessionId, $packetId, $this->connectionPhase, $reason, $action, Pulse::getNetworkTickId(), $observed, $limit);
	}

	private function recordRawPacketSecurityEvent(string $buffer, string $reason, ?int $observed = null, ?int $limit = null) : void{
		if($this->getPulseNetwork() === null){ return; }
		try{
			$id = EncodedPacket::idOf($buffer);
		}catch(PacketDecodeException){
			$id = null;
		}
		$this->recordNetworkSecurityEvent($reason, "reject_batch", $id, $observed, $limit);
	}

	public function __construct(
		private Server $server,
		private NetworkSessionManager $manager,
		private PacketSender $sender,
		private PacketBroadcaster $broadcaster,
		private EntityEventBroadcaster $entityEventBroadcaster,
		private Compressor $compressor,
		private TypeConverter $typeConverter,
		private string $ip,
		private int $port,
		private ?TransportIdentityKey $transportIdentityKey = null,
		private bool $transportEncrypted = false,
		bool $measureStackLatency = false,
		SCTPRecoveryProfile $sctpRecoveryProfile = SCTPRecoveryProfile::CONSERVATIVE
	){
		$this->nextStackPingTick = $measureStackLatency ? 0 : null;
		$this->logger = new \quark\log\SourceLogger($this->server->getLogger(), $this->getLogPrefix());

		$this->compressedQueue = new \SplQueue();
		$this->latencySensitiveFlushEnabled = $this->server->isLowLatencyCombatFeedbackEnabled();

		$this->disposeHooks = new ObjectSet();

		$this->connectTime = time();
		$this->packetBatchLimiter = new PacketRateLimiter("Packet Batches", self::INCOMING_PACKET_BATCH_PER_TICK, self::INCOMING_PACKET_BATCH_BUFFER_TICKS);
		$this->gamePacketLimiter = new PacketRateLimiter("Game Packets", self::INCOMING_GAME_PACKETS_PER_TICK, self::INCOMING_GAME_PACKETS_BUFFER_TICKS);

		$this->setHandler(new SessionStartPacketHandler(
			$this,
			$this->onSessionStartSuccess(...),
			$sctpRecoveryProfile
		));

		$this->manager->add($this);
		$this->logger->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_network_session_open()));
	}

	private function getLogPrefix() : string{
		return "NetworkSession: " . $this->getDisplayName();
	}

	public function getLogger() : \Logger{
		return $this->logger;
	}

	private function onSessionStartSuccess() : void{
		$this->flushGamePacketQueue();
		if(!$this->connected){
			return;
		}
		$this->logger->debug("Session start handshake completed, awaiting login packet");
		$this->enableCompression = true;
		$this->setHandler(new LoginPacketHandler(
			$this->server,
			$this,
			function(PlayerInfo $info) : void{
				$this->info = $info;
				$this->logger->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_network_session_playerName(TextFormat::AQUA . $info->getUsername() . TextFormat::RESET)));
				$this->logger->setPrefix($this->getLogPrefix());
				$this->manager->markLoginReceived($this);
			},
			$this->setAuthenticationStatus(...)
		));
	}

	protected function createPlayer() : void{
		$this->server->createPlayer($this, $this->info, $this->authenticated, $this->cachedOfflinePlayerData)->observe(
			$this->onPlayerCreated(...),
			function(\Throwable $e) : void{
				if(!$e instanceof CancelledException){
					$this->logger->logException($e);
					$this->disconnectWithError(
						reason: "Failed to create player: " . $e->getMessage(),
						disconnectScreenMessage: KnownTranslationFactory::quark_disconnect_error_internal()
					);
				}
			}
		);
	}

	private function onPlayerCreated(Player $player) : void{
		if(!$this->isConnected()){
			//the remote player might have disconnected before spawn terrain generation was finished
			return;
		}
		$this->player = $player;
		if(!$this->server->addOnlinePlayer($player)){
			return;
		}

		$this->invManager = new InventoryManager($this->player, $this);

		$effectManager = $this->player->getEffects();
		$effectManager->getEffectAddHooks()->add($effectAddHook = function(EffectInstance $effect, bool $replacesOldEffect) : void{
			$this->entityEventBroadcaster->onEntityEffectAdded([$this], $this->player, $effect, $replacesOldEffect);
		});
		$effectManager->getEffectRemoveHooks()->add($effectRemoveHook = function(EffectInstance $effect) : void{
			$this->entityEventBroadcaster->onEntityEffectRemoved([$this], $this->player, $effect);
		});
		$this->disposeHooks->add(static function() use ($effectManager, $effectAddHook, $effectRemoveHook) : void{
			$effectManager->getEffectAddHooks()->remove($effectAddHook);
			$effectManager->getEffectRemoveHooks()->remove($effectRemoveHook);
		});

		$permissionHooks = $this->player->getPermissionRecalculationCallbacks();
		$permissionHooks->add($permHook = function() : void{
			$this->logger->debug("Syncing abilities/permissions and queueing available commands due to permission recalculation");
			$this->syncAbilities($this->player);
			//several recalculations in a tick need only one command list
			$this->commandSyncPending = true;
		});
		$this->disposeHooks->add(static function() use ($permissionHooks, $permHook) : void{
			$permissionHooks->remove($permHook);
		});
		$this->beginSpawnSequence();
	}

	public function getPlayer() : ?Player{
		return $this->player;
	}

	public function getPlayerInfo() : ?PlayerInfo{
		return $this->info;
	}

	public function isLoggedIn() : bool{
		return $this->loggedIn;
	}

	public function isConnected() : bool{
		return $this->connected && !$this->disconnectGuard;
	}

	public function getIp() : string{
		return $this->ip;
	}

	public function getPort() : int{
		return $this->port;
	}

	/**
	 * Replaces the connection's address with the player's, as reported by a trusted proxy.
	 */
	public function setProxiedAddress(string $ip, int $port) : void{
		$this->ip = $ip;
		$this->port = $port;
	}

	public function getTransportIdentityKey() : ?TransportIdentityKey{
		return $this->transportIdentityKey;
	}

	/**
	 * @internal Called by transports that verify Microsoft-signed logins themselves, before the Login packet arrives.
	 */
	public function setTransportVerifiedLogin(string $displayName, string $uuid, string $xuid, string $clientKeyDer) : void{
		$this->transportVerifiedLogin = [$displayName, $uuid, $xuid, $clientKeyDer];
	}

	/**
	 * Returns the display name, UUID, XUID and client key DER of a login the transport already verified against
	 * Microsoft's keys, or null if the login still has to be verified here.
	 *
	 * @phpstan-return array{string, string, string, string}|null
	 */
	public function getTransportVerifiedLogin() : ?array{
		return $this->transportVerifiedLogin;
	}

	public function getDisplayName() : string{
		return $this->info !== null ? $this->info->getUsername() : $this->ip . " " . $this->port;
	}

	/**
	 * Returns the last recorded ping measurement for this session, in milliseconds, or null if a ping measurement has not yet been recorded.
	 */
	public function getPing() : ?int{
		return $this->ping;
	}

	/**
	 * @internal Called by the network interface to update last recorded ping measurements.
	 */
	public function updatePing(int $ping) : void{
		$this->ping = $ping;
	}

	private function sendStackPingProbe(int $tick) : void{
		$this->nextStackPingTick = $tick + self::STACK_PING_INTERVAL_TICKS;
		// Above uint32 and never divisible by 1000, so no echo scale overlaps Lumos.
		// The even base keeps the million-fold echo aligned to 1024 for binary64 clients.
		$this->stackPingTimestamp = (random_int(0x40000000, 0x7fffffff) * 4 + 2) * 1000;
		$this->stackPingSentAt = hrtime(true);
		if(!$this->sendDataPacket(NetworkStackLatencyPacket::request($this->stackPingTimestamp))){
			$this->stackPingTimestamp = null;
		}
	}

	/** @internal */
	public function handleStackPingResponse(NetworkStackLatencyPacket $packet) : void{
		$timestamp = $this->stackPingTimestamp;
		if($timestamp === null || $packet->senderSubId !== 0 || $packet->recipientSubId !== 0){
			return;
		}
		// Some clients echo needResponse as well as the timestamp.
		if($packet->timestamp !== $timestamp && $packet->timestamp !== intdiv($timestamp, 1000) &&
			$packet->timestamp !== $timestamp * 1000 && $packet->timestamp !== $timestamp * 1_000_000){
			return;
		}

		$this->stackPingTimestamp = null;
		$elapsed = hrtime(true) - $this->stackPingSentAt;
		if($elapsed < self::STACK_PING_TIMEOUT_NS){
			$this->updatePing(intdiv($elapsed, 1_000_000));
		}
	}

	public function getHandler() : ?PacketHandler{
		return $this->handler;
	}

	public function setHandler(?PacketHandler $handler) : void{
		if($this->connected){ //TODO: this is fine since we can't handle anything from a disconnected session, but it might produce surprises in some cases
			if(!$handler instanceof InGamePacketHandler){
				$this->stackPingTimestamp = null;
			}

			$this->connectionPhase = match(true){
				$handler instanceof SessionStartPacketHandler => "session_start",
				$handler instanceof LoginPacketHandler => "login",
				$handler instanceof HandshakePacketHandler => "handshake",
				$handler instanceof ResourcePacksPacketHandler => "resource_packs",
				$handler instanceof PreSpawnPacketHandler => "pre_spawn",
				$handler instanceof SpawnResponsePacketHandler => "spawn_response",
				$handler instanceof InGamePacketHandler => "in_game",
				$handler instanceof DeathPacketHandler => "death",
				$handler === null => "awaiting_async",
				default => "unknown"
			};
			$this->getPulseNetwork()?->updateSession($this->pulseSessionId, $this->protocolVersion, $this->connectionPhase);
			$this->handler = $handler;
			if($this->handler !== null){
				$this->handlerActions = PacketHandlerInspector::getHandlerActions($this->handler);
				$this->handler->setUp();
			}else{
				$this->handlerActions = null;
			}
		}
	}

	private function checkRepeatedPacketFilter(string $buffer) : bool{
		if($buffer === $this->noisyPacketBuffer){
			$this->noisyPacketsDropped++;
			return true;
		}
		//stop filtering once we see a packet with a different buffer
		//this won't be any good for interleaved spammy packets, but we haven't seen any of those so far, and this
		//is the simplest and most conservative filter we can do
		$this->noisyPacketBuffer = "";
		$this->noisyPacketsDropped = 0;

		return false;
	}

	/**
	 * @throws PacketHandlingException
	 */
	public function handleEncoded(#[\SensitiveParameter] string $payload) : void{
		if(!$this->connected){
			return;
		}

		$network = $this->getPulseNetwork();
		$window = $network?->window($this->pulseSessionId);
		if($network !== null && $window !== null){
			$network->count($window, PulseNetwork::BATCHES);
			$network->count($window, PulseNetwork::RECEIVED_BYTES, strlen($payload));
		}
		$playerNetworkReceiveScope = PulseZones::$playerNetworkReceive->start();
		$work = $network?->work;
		$workToken = $work?->enter($this->pulseSessionId, $this->protocolVersion, $this->connectionPhase, null, Pulse::getNetworkTickId(), PulseNetworkWork::BATCH_DECODE) ?? 0;
		try{
			try{
				$this->packetBatchLimiter->decrement();
			}catch(PacketRateLimitException $e){
				$this->recordNetworkSecurityEvent("rate.batch", "reject_batch", observed: $e->requested, limit: $e->available);
				throw $e;
			}

			if($this->cipher !== null){
				$work?->stage($workToken, PulseNetworkWork::DECRYPT);
				$playerNetworkReceiveDecryptScope = PulseZones::$playerNetworkReceiveDecrypt->start();
				try{
					$payload = $this->cipher->decrypt($payload);
				}catch(DecryptionException $e){
					$this->recordNetworkSecurityEvent("encryption.invalid", "reject_batch");
					$this->logger->debug("Encrypted packet: " . $this->packetPreview($payload));
					throw PacketHandlingException::wrap($e, "Packet decryption error");
				}finally{
					PulseZones::$playerNetworkReceiveDecrypt->stop($playerNetworkReceiveDecryptScope);
				}
			}

			if(strlen($payload) < 1){
				$this->recordNetworkSecurityEvent("batch.empty", "reject_batch", observed: 0, limit: 1);
				throw new PacketHandlingException("No bytes in payload");
			}

			$offset = 0;
			if($this->enableCompression){
				$compressionTypeId = ord($payload[0]);
				$compressionType = CompressionAlgorithm::tryFrom($compressionTypeId);
				if($compressionType === CompressionAlgorithm::NONE){
					$decompressed = $payload;
					$offset = 1;
				}elseif($compressionType === $this->compressor->getNetworkType()){
					$compressed = substr($payload, 1);
					$work?->stage($workToken, PulseNetworkWork::DECOMPRESS);
					$playerNetworkReceiveDecompressScope = PulseZones::$playerNetworkReceiveDecompress->start();
					try{
						$decompressed = $this->compressor->decompress($compressed);
					}catch(DecompressionException $e){
						$this->recordNetworkSecurityEvent($e->reason, "reject_batch", observed: $e->observed, limit: $e->limit);
						$this->logger->debug("Failed to decompress packet: " . $this->packetPreview($compressed));
						throw PacketHandlingException::wrap($e, "Compressed packet batch decode error");
					}finally{
						PulseZones::$playerNetworkReceiveDecompress->stop($playerNetworkReceiveDecompressScope);
					}
				}else{
					$this->recordNetworkSecurityEvent("compression.algorithm", "reject_batch", observed: $compressionTypeId, limit: $this->compressor->getNetworkType()->value);
					throw new PacketHandlingException("Packet compressed with unexpected compression type $compressionTypeId");
				}
			}else{
				$decompressed = $payload;
			}
			if($network !== null && $window !== null){ $network->count($window, PulseNetwork::DECOMPRESSED_BYTES, strlen($decompressed) - $offset); }

			$work?->stage($workToken, PulseNetworkWork::BATCH_DECODE);
			$this->handleBatchBuffers(self::splitBatch($decompressed, $offset), $network, $window, self::INCOMING_PACKET_BATCH_HARD_LIMIT);
		}finally{
			$work?->leave($workToken);
			PulseZones::$playerNetworkReceive->stop($playerNetworkReceiveScope);
		}
	}

	/**
	 * Yields the length-prefixed packets of a batch body one at a time, so a batch over the packet limit is rejected
	 * before the rest of it is read.
	 *
	 * @phpstan-return \Generator<int, string, void, void>
	 * @throws DataDecodeException
	 */
	private static function splitBatch(string $batch, int $offset) : \Generator{
		$reader = new ByteBufferReader($batch);
		if($offset !== 0){
			$reader->setOffset($offset);
		}
		while($reader->getUnreadLength() > 0){
			yield $reader->readByteArray(VarInt::readUnsignedInt($reader));
		}
	}

	/**
	 * Handles the packets of one batch in order.
	 *
	 * @param iterable<string> $buffers
	 * @throws PacketHandlingException
	 */
	private function handleBatchBuffers(iterable $buffers, ?PulseNetwork $network, ?int $window, ?int $packetLimit) : void{
		$count = 0;
		$recording = Pulse::isRecording();
		$pool = PacketPool::getInstance();
		try{
			foreach($buffers as $buffer){
				if($packetLimit !== null && ++$count >= $packetLimit){
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::PACKETS); }
					$this->recordRawPacketSecurityEvent($buffer, "batch.packet_limit", $count, $packetLimit);
					throw new PacketHandlingException("Reached hard limit of $packetLimit per batch packet");
				}

				if($this->checkRepeatedPacketFilter($buffer)){
					if($network !== null && $window !== null){
						$network->count($window, PulseNetwork::PACKETS);
						$network->count($window, PulseNetwork::REPEATED_DROPPED);
					}
					continue;
				}

				try{
					$this->gamePacketLimiter->decrement();
				}catch(PacketRateLimitException $e){
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::PACKETS); }
					$this->recordRawPacketSecurityEvent($buffer, "rate.packet", $e->requested, $e->available);
					throw $e;
				}
				try{
					$packetId = EncodedPacket::idOf($buffer);
				}catch(PacketDecodeException $e){
					if($network !== null && $window !== null){
						$network->count($window, PulseNetwork::PACKETS);
						$network->count($window, PulseNetwork::DECODE_FAILED);
					}
					throw $e;
				}
				$packet = $pool->getPacketById($packetId);
				if($packet === null){
					if($network !== null && $window !== null){
						$network->count($window, PulseNetwork::PACKETS);
						$network->count($window, PulseNetwork::DECODE_FAILED);
					}
					$this->recordRawPacketSecurityEvent($buffer, "packet.unknown");
					$this->logger->debug("Unknown packet: " . $this->packetPreview($buffer));
					throw new PacketHandlingException("Unknown packet received");
				}
				try{
					$this->handlePacket($packet, $packetId, $buffer, $network, $window, $recording);
				}catch(PacketHandlingException $e){
					$this->unhandledPacketDebug($packet, $buffer, "Packet processing error");
					throw PacketHandlingException::wrap($e, "Error processing " . $packet->getName());
				}catch(FilterNoisyPacketException){
					$this->noisyPacketBuffer = $buffer;
				}
				if(!$this->isConnected()){
					//handling this packet may have caused a disconnection
					$this->logger->debug("Aborting batch processing due to server-side disconnection");
					break;
				}
			}
		}catch(DataDecodeException|PacketDecodeException $e){
			$this->recordNetworkSecurityEvent("batch.malformed", "reject_batch");
			$this->logger->logException($e);
			throw PacketHandlingException::wrap($e, "Packet batch decode error");
		}
	}

	/**
	 * Handles packets a native transport already decrypted, decompressed and split, in the order received.
	 *
	 * @param string[] $buffers
	 * @phpstan-param list<string> $buffers
	 * @throws PacketHandlingException
	 */
	public function handleDecodedPackets(array $buffers) : void{
		if(!$this->connected){
			return;
		}

		$network = $this->getPulseNetwork();
		$window = $network?->window($this->pulseSessionId);
		if($network !== null && $window !== null){
			$network->count($window, PulseNetwork::BATCHES);
		}
		$playerNetworkReceiveScope = PulseZones::$playerNetworkReceive->start();
		try{
			$this->handleBatchBuffers($buffers, $network, $window, null);
		}finally{
			PulseZones::$playerNetworkReceive->stop($playerNetworkReceiveScope);
		}
	}

	private function unhandledPacketDebug(Packet $packet, string $buffer, string $label) : void{
		$detail = $packet instanceof LoginPacket ? strlen($buffer) . " bytes" : $this->packetPreview($buffer);
		$this->logger->debug($label . ": " . $packet->getName() . " (" . $detail . ")");
	}

	private function packetPreview(string $buffer) : string{
		return $this->loggedIn ? Utils::printablePacketBuffer($buffer) : strlen($buffer) . " bytes";
	}

	/**
	 * Handles one encoded packet outside of a batch.
	 *
	 * @throws PacketHandlingException
	 * @throws FilterNoisyPacketException
	 */
	public function handleDataPacket(#[\SensitiveParameter] string $buffer) : void{
		try{
			$packetId = EncodedPacket::idOf($buffer);
		}catch(PacketDecodeException $e){
			throw PacketHandlingException::wrap($e);
		}
		$packet = PacketPool::getInstance()->getPacketById($packetId) ?? throw new PacketHandlingException("Unknown packet received");
		$network = $this->getPulseNetwork();
		$this->handlePacket($packet, $packetId, $buffer, $network, $network?->window($this->pulseSessionId), Pulse::isRecording());
	}

	/**
	 * @param Packet $packet an undecoded packet of the buffer's type, which is decoded only if it is handled
	 * @throws PacketHandlingException
	 * @throws FilterNoisyPacketException
	 */
	private function handlePacket(Packet $packet, int $packetId, #[\SensitiveParameter] string $buffer, ?PulseNetwork $network, ?int $window, bool $recording) : void{
		if($network !== null && $window !== null){ $network->count($window, PulseNetwork::PACKETS); }
		if(!$packet instanceof ServerboundPacket){
			$this->recordNetworkSecurityEvent("packet.direction", "reject_batch", $packetId);
			throw new PacketHandlingException("Unexpected non-serverbound packet");
		}

		$pulse = $recording ? PulseZones::getReceiveDataPacketZone($packetId) : null;
		$scope = $pulse?->start() ?? 0;
		$work = $network?->work;
		$workToken = 0;
		$hit = null;

		try{
			$handlerAction = $this->handlerActions[$packet::class] ?? PacketHandlerAction::DISCARD_WITH_DEBUG;
			if($packetId === ProtocolInfo::NETWORK_STACK_LATENCY_PACKET &&
				$this->stackPingTimestamp === null &&
				$this->handler !== null &&
				$this->handler::class === InGamePacketHandler::class
			){
				$handlerAction = PacketHandlerAction::DISCARD_SILENT;
			}
			$hasDecodeHandlers = DataPacketDecodeEvent::hasHandlers();
			$workToken = $work?->enter($this->pulseSessionId, $this->protocolVersion, $this->connectionPhase, $packetId, Pulse::getNetworkTickId(), $hasDecodeHandlers ? PulseNetworkWork::DECODE_EVENT : ($handlerAction === PacketHandlerAction::HANDLED ? PulseNetworkWork::DECODE : PulseNetworkWork::PACKET_STATE)) ?? 0;
			if($hasDecodeHandlers){
				$ev = new DataPacketDecodeEvent($this, $packetId, $buffer);
				$cancel = $handlerAction !== PacketHandlerAction::HANDLED;
				if($cancel){
					$ev->cancel();
				}
				$ev->call();
				if($cancel && !$ev->isCancelled()){
					//uncancelled by a plugin, let it through to DataPacketReceiveEvent
					$handlerAction = PacketHandlerAction::HANDLED;
				}elseif(!$cancel && $ev->isCancelled()){
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::PLUGIN_CANCELLED); }
					//explicitly cancelled by plugin, drop it quietly
					$handlerAction = PacketHandlerAction::DISCARD_SILENT;
				}
			}

			$handler = $this->handler;
			if($handlerAction !== PacketHandlerAction::HANDLED || $handler === null){
				if($handlerAction === PacketHandlerAction::DISCARD_WITH_DEBUG){
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::STATE_DROPPED); }
					$this->recordNetworkSecurityEvent("packet.state", "drop_packet", $packetId);
					$this->unhandledPacketDebug($packet, $buffer, "Discarded without decoding");
				}
				return;
			}

			$maxBytes = self::MAX_PACKET_BYTES[$packetId] ?? null;
			if($maxBytes !== null && strlen($buffer) > $maxBytes){
				$this->recordNetworkSecurityEvent("packet.size", "reject_batch", $packetId, strlen($buffer), $maxBytes);
				throw PacketHandlingException::limit($packet->getName() . " is too large", strlen($buffer), $maxBytes);
			}

			$decodeZone = $recording ? PulseZones::getDecodeDataPacketZone($packetId) : null;
			$decodeZoneScope = $decodeZone?->start() ?? 0;
			try{
				$work?->stage($workToken, PulseNetworkWork::DECODE);
				$stream = new ByteBufferReader($buffer);
				try{
					$packet->decode($stream);
				}catch(PacketDecodeException $e){
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::DECODE_FAILED); }
					$this->recordNetworkSecurityEvent("packet.malformed", "reject_batch", $packetId, $e->observed, $e->limit);
					throw PacketHandlingException::wrap($e);
				}catch(\Throwable $e){
					//decoding only reads the buffer, so anything else it throws is a protocol library gap a client found,
					//which must cost that client its session, not crash the server
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::DECODE_FAILED); }
					$this->recordNetworkSecurityEvent("packet.malformed", "reject_batch", $packetId);
					$this->logger->logException($e);
					throw PacketHandlingException::wrap($e);
				}
				if($network !== null && $window !== null){ $network->count($window, PulseNetwork::DECODED); }
				if($stream->getUnreadLength() > 0){
					if($packetId === ProtocolInfo::VIRTUAL_CONTAINER_CLOSE_PACKET){
						throw new PacketHandlingException("Trailing data in virtual container close");
					}
					$this->logger->debug("Still " . $stream->getUnreadLength() . " bytes unread in " . $packet->getName());
				}
			}finally{
				$decodeZone?->stop($decodeZoneScope);
			}

			if($this->hitTrace !== null && $packet instanceof InventoryTransactionPacket && $this->hitTrace->begin($packet, $this->server->getTick())){
				$hit = $this->hitTrace;
			}
			if(DataPacketReceiveEvent::hasHandlers()){
				$work?->stage($workToken, PulseNetworkWork::RECEIVE_EVENT);
				$ev = new DataPacketReceiveEvent($this, $packet);
				$ev->call();
				if($ev->isCancelled()){
					$hit?->result("receive_cancelled");
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::PLUGIN_CANCELLED); }
					return;
				}
			}
			$handlerZone = $recording ? PulseZones::getHandleDataPacketZone($packetId) : null;
			$handlerZoneScope = $handlerZone?->start() ?? 0;
			try{
				$work?->stage($workToken, PulseNetworkWork::HANDLE);
				if(!$packet->handle($handler)){
					if($network !== null && $window !== null){ $network->count($window, PulseNetwork::STATE_DROPPED); }
					$this->recordNetworkSecurityEvent("packet.state", "drop_packet", $packetId);
					$this->unhandledPacketDebug($packet, $buffer, "Handler rejected");
				}
			}catch(PacketHandlingException $e){
				$this->recordNetworkSecurityEvent("packet.handler_validation", "reject_batch", $packetId, $e->observed, $e->limit);
				throw $e;
			}finally{
				$handlerZone?->stop($handlerZoneScope);
			}
		}finally{
			$hit?->finish($this);
			$work?->leave($workToken);
			$pulse?->stop($scope);
		}
	}

	public function handleAckReceipt(int $receiptId) : void{
		if(!$this->connected){
			return;
		}
		if(isset($this->ackPromisesByReceiptId[$receiptId])){
			$deferreds = $this->ackPromisesByReceiptId[$receiptId];
			unset($this->ackPromisesByReceiptId[$receiptId]);
			self::resolveAll($deferreds);
		}
	}

	/**
	 * For transports whose receipts are cumulative and in order, where one receipt answers every earlier one.
	 */
	public function handleAckReceiptsUpTo(int $receiptId) : void{
		if(!$this->connected){
			return;
		}
		$resolved = [];
		//receipt IDs are handed out in increasing order, so the oldest come first
		foreach($this->ackPromisesByReceiptId as $id => $deferreds){
			if($id > $receiptId){
				break;
			}
			unset($this->ackPromisesByReceiptId[$id]);
			array_push($resolved, ...$deferreds);
		}
		self::resolveAll($resolved);
	}

	/**
	 * @phpstan-param list<Deferred<null>> $ackPromises
	 */
	private function trackAckPromises(array $ackPromises) : ?int{
		if(count($ackPromises) === 0){
			return null;
		}
		$receiptId = $this->nextAckReceiptId++;
		$this->ackPromisesByReceiptId[$receiptId] = $ackPromises;
		return $receiptId;
	}

	/** @phpstan-param list<Deferred<null>> $deferreds */
	private static function resolveAll(array $deferreds) : void{
		foreach($deferreds as $deferred){
			$deferred->resolve(null);
		}
	}

	/** @phpstan-param list<Deferred<null>> $deferreds */
	private static function cancelAll(array $deferreds, string $reason) : void{
		$exception = null;
		foreach($deferreds as $deferred){
			$deferred->cancel($exception ??= new CancelledException($reason));
		}
	}

	/**
	 * @phpstan-param Deferred<null>|null $ackReceipt
	 * @param \Closure(): bool|null $condition
	 */
	private function sendDataPacketInternal(ClientboundPacket|EncodedPacket $packet, bool $immediate, ?Deferred $ackReceipt, ?\Closure $condition = null) : bool{
		if(!$this->connected){
			return false;
		}
		$packets = [$packet];
		$this->checkSendable($packets);

		$pulse = PulseZones::getSendDataPacketZone($packet instanceof EncodedPacket ? $packet->getId() : $packet->pid());
		$scope = $pulse->start();
		try{
			if(DataPacketSendEvent::hasHandlers()){
				$ev = new DataPacketSendEvent([$this], $packets);
				$ev->call();
				$packets = $ev->getPackets();
				if($ev->isCancelled() || $packets === []){
					return false;
				}
				if(!$this->connected || ($condition !== null && !$condition())){
					return false;
				}
				//a plugin may have swapped the packets, so check them again
				$this->addToSendBuffer($packets);
			}else{
				if($condition !== null && !$condition()){
					return false;
				}
				$this->sendBuffer[] = $packet instanceof EncodedPacket ? $packet->getBytes() : self::encodePacket($packet);
			}
			if($ackReceipt !== null){
				$this->sendBufferAckPromises[] = $ackReceipt;
			}
			if($immediate){
				$this->flushGamePacketQueue();
			}

			return true;
		}finally{
			$pulse->stop($scope);
		}
	}

	/**
	 * Queues a packet, which is sent with the rest of the session's packets when they are flushed.
	 */
	public function sendDataPacket(ClientboundPacket|EncodedPacket $packet, bool $immediate = false) : bool{
		return $this->sendDataPacketInternal($packet, $immediate, null);
	}

	/**
	 * Rechecks session-dependent packet state after send hooks, immediately before queueing.
	 * @internal
	 * @param \Closure(): bool $condition
	 */
	public function sendDataPacketIf(ClientboundPacket $packet, \Closure $condition) : bool{
		return $this->sendDataPacketInternal($packet, false, null, $condition);
	}

	/**
	 * Queues a packet group as a unit. Send hooks can veto the group.
	 * @internal
	 * @param list<ClientboundPacket> $packets
	 * @param \Closure(): bool        $condition
	 */
	public function sendDataPacketGroup(array $packets, \Closure $condition) : bool{
		if(!$this->isConnected()){
			return false;
		}
		$this->checkSendable($packets);
		$buffers = [];
		if(DataPacketSendEvent::hasHandlers()){
			$encoded = EncodedPacket::ofMany($packets);
			$event = new DataPacketSendEvent([$this], $encoded);
			$event->call();
			if($event->isCancelled() || $event->getPackets() !== $encoded){
				return false;
			}
			foreach($encoded as $packet){
				$buffers[] = $packet->getBytes();
			}
		}else{
			foreach($packets as $packet){
				$buffers[] = self::encodePacket($packet);
			}
		}
		if(!$this->isConnected() || !$condition()){
			return false;
		}
		foreach($buffers as $buffer){
			$this->sendBuffer[] = $buffer;
		}
		return true;
	}

	/**
	 * Resolves once the transport confirms the packet: when the client acknowledges it on RakNet, or when it has left
	 * the send buffer on NetherNet, so waiting on it paces a sender to what the client takes.
	 * Cancelled if the packet is dropped by a plugin or the session closes first.
	 *
	 * @phpstan-return Promise<null>
	 */
	public function sendDataPacketWithReceipt(ClientboundPacket|EncodedPacket $packet, bool $immediate = false) : Promise{
		/** @phpstan-var Deferred<null> $deferred */
		$deferred = new Deferred();
		if(!$this->sendDataPacketInternal($packet, $immediate, $deferred)){
			$deferred->cancel(new CancelledException($this->connected ? "Packet send was cancelled" : "Session is disconnected"));
		}
		return $deferred->promise;
	}

	/**
	 * @internal
	 * @param (ClientboundPacket|EncodedPacket)[] $packets
	 * @throws \InvalidArgumentException
	 */
	public function checkSendable(array $packets) : void{
		foreach($packets as $packet){
			if($packet instanceof EncodedPacket && !EncodedPacket::isClientbound($packet->getId())){
				throw new \InvalidArgumentException("Clients do not accept " . $packet->getName() . " packets");
			}
			if(!$this->loggedIn && !self::canBeSentBeforeLogin($packet)){
				throw new \InvalidArgumentException("Attempted to send " . $packet->getName() . " to " . $this->getDisplayName() . " too early");
			}
		}
	}

	private static function canBeSentBeforeLogin(ClientboundPacket|EncodedPacket $packet) : bool{
		if($packet instanceof ClientboundPacket){
			return $packet->canBeSentBeforeLogin();
		}
		static $allowed = [];
		$id = $packet->getId();
		return $allowed[$id] ??= PacketPool::getInstance()->getPacketById($id)?->canBeSentBeforeLogin() ?? false;
	}

	/**
	 * @internal Queues packets the broadcaster already fired events for.
	 * @param (ClientboundPacket|EncodedPacket)[] $packets
	 * @throws \InvalidArgumentException
	 */
	public function addToSendBuffer(array $packets) : void{
		$this->checkSendable($packets);
		foreach($packets as $packet){
			$this->sendBuffer[] = $packet instanceof EncodedPacket ? $packet->getBytes() : self::encodePacket($packet);
		}
	}

	/**
	 * @internal Queues bytes the broadcaster already encoded and checked are clientbound.
	 * @param EncodedPacket[] $packets
	 * @param string[]        $buffers the bytes of $packets
	 * @throws \InvalidArgumentException
	 */
	public function addEncodedToSendBuffer(array $packets, array $buffers) : void{
		if(!$this->loggedIn){
			$this->checkSendable($packets);
		}
		foreach($buffers as $buffer){
			$this->sendBuffer[] = $buffer;
		}
	}

	private static function encodePacket(ClientboundPacket $packet) : string{
		$scope = PulseZones::$playerNetworkSendEncode->start();
		try{
			return EncodedPacket::encode($packet);
		}finally{
			PulseZones::$playerNetworkSendEncode->stop($scope);
		}
	}

	/**
	 * Joins encoded packets into one batch body, each behind its varint length.
	 *
	 * @param string[] $packets
	 * @phpstan-param list<string> $packets
	 */
	public static function encodeBatch(array $packets) : string{
		return self::encodeRawBatch($packets, false);
	}

	/**
	 * @internal
	 * @param list<string> $packets
	 */
	public static function encodeRawBatch(array $packets, bool $includeHeader) : string{
		$header = $includeHeader ? chr(CompressionAlgorithm::NONE->value) : "";
		if(count($packets) === 1){
			return $header . VarInt::packUnsignedInt(strlen($packets[0])) . $packets[0];
		}
		$out = new ByteBufferWriter($header);
		PacketBatch::encodeRaw($out, $packets);
		return $out->getData();
	}

	/**
	 * @internal Sends queued packets now instead of on the next tick.
	 */
	public function flushSendBuffer() : void{
		if($this->connected){
			$this->flushGamePacketQueue();
		}
	}

	private function flushGamePacketQueue() : void{
		if(count($this->sendBuffer) > 0){
			$playerNetworkSendScope = PulseZones::$playerNetworkSend->start();
			try{
				$syncMode = null; //automatic
				if($this->forceAsyncCompression){
					$syncMode = false;
				}

				$packets = $this->sendBuffer;
				$this->sendBuffer = [];
				$ackPromises = $this->sendBufferAckPromises;
				$this->sendBufferAckPromises = [];
				$uncompressed = $this->enableCompression && $this->compressor->getNetworkType() === CompressionAlgorithm::NONE;
				$framed = $uncompressed && $this->compressor instanceof NativeCompressor && !$this->sender instanceof NativeBatchPacketSender;
				$batch = self::encodeRawBatch($packets, $framed);
				if($uncompressed && (count($packets) > 1024 || strlen($batch) - (int) $framed >= 2 * 1024 * 1024)){
					// Keep the receipt on the final frame so a partial write cannot complete the group.
					unset($batch);
					foreach(self::uncompressedFrames($packets) as [$frame, $last]){
						$this->queueCompressedNoGamePacketFlush($frame, true, $last ? $ackPromises : []);
						if(!$this->connected){
							if(!$last){
								self::cancelAll($ackPromises, "Session closed");
							}
							break;
						}
					}
					return;
				}
				unset($packets);
				if($this->sender instanceof NativeBatchPacketSender && $this->compressedQueue->isEmpty()){
					$this->sender->sendBatch($batch, 0, $this->trackAckPromises($ackPromises));
					return;
				}

				if($this->enableCompression && !$framed){
					$batch = $this->server->prepareBatch($batch, $this->compressor, $syncMode, PulseZones::$playerNetworkSendCompressSessionBuffer);
				}
				//these packets were already potentially buffered for up to 50ms - make sure the transport layer doesn't
				//delay them any longer
				$this->queueCompressedNoGamePacketFlush($batch, networkFlush: true, ackPromises: $ackPromises);
			}finally{
				PulseZones::$playerNetworkSend->stop($playerNetworkSendScope);
			}
		}
	}

	/**
	 * @param list<string> $packets
	 * @return \Generator<int, array{string, bool}, void, void>
	 */
	private static function uncompressedFrames(array $packets) : \Generator{
		$group = [];
		$bytes = 1;
		foreach($packets as $packet){
			$size = strlen($packet) + 5; // maximum varint length
			if($group !== [] && (count($group) === 1024 || $bytes + $size > 2 * 1024 * 1024)){
				yield [self::encodeRawBatch($group, true), false];
				$group = [];
				$bytes = 1;
			}
			$group[] = $packet;
			$bytes += $size;
		}
		yield [self::encodeRawBatch($group, true), true];
	}

	/** @internal */
	public function setHitTrace(?PulseHitTrace $trace) : void{
		$this->hitTrace = $trace;
	}

	/** @internal */
	public function getHitTrace() : ?PulseHitTrace{
		return $this->hitTrace;
	}

	/**
	 * @internal
	 * @return array<string, bool|int|null>
	 */
	public function combatOutputState(bool $victim) : array{
		return [
			"ping_ms" => $this->getPing(),
			"early_enabled" => $this->latencySensitiveFlushEnabled,
			"role_used" => $victim ? $this->victimFeedbackFlushed : $this->attackFeedbackFlushed,
			"buffered_packets" => count($this->sendBuffer),
			"queued_batches" => $this->compressedQueue->count(),
			"backpressured" => $this->transportBackpressured
		];
	}

	/** One early batch per role per tick, in either hit order. */
	public function flushLatencySensitiveOutput(bool $synchronizePlayerAttributes = false) : void{
		if(!$this->latencySensitiveFlushEnabled || !$this->connected || $this->syncingCombatAttributes){
			return;
		}
		if($synchronizePlayerAttributes ? $this->victimFeedbackFlushed : $this->attackFeedbackFlushed){
			return;
		}

		if($synchronizePlayerAttributes){
			// Attribute send hooks can trigger another hit before this batch is queued.
			$this->syncingCombatAttributes = true;
			try{
				$this->synchronizePlayerAttributes();
			}finally{
				$this->syncingCombatAttributes = false;
			}
		}
		if(!$this->connected || $this->sendBuffer === []){
			return;
		}

		if($synchronizePlayerAttributes){
			$this->victimFeedbackFlushed = true;
		}else{
			$this->attackFeedbackFlushed = true;
		}
		$this->flushGamePacketQueue();
	}

	private function synchronizePlayerAttributes() : void{
		if($this->player === null){
			return;
		}

		$dirtyAttributes = $this->player->getAttributeMap()->needSend();
		if($dirtyAttributes === []){
			return;
		}
		// Changes made by send hooks must remain dirty for the next update.
		foreach($dirtyAttributes as $attribute){
			$attribute->markSynchronized();
		}
		try{
			$this->entityEventBroadcaster->syncAttributes([$this], $this->player, $dirtyAttributes);
		}catch(\Throwable $e){
			foreach($dirtyAttributes as $attribute){
				$attribute->markSynchronized(false);
			}
			throw $e;
		}
	}

	public function getBroadcaster() : PacketBroadcaster{ return $this->broadcaster; }

	public function getEntityEventBroadcaster() : EntityEventBroadcaster{ return $this->entityEventBroadcaster; }

	public function getCompressor() : Compressor{
		return $this->compressor;
	}

	public function getTypeConverter() : TypeConverter{ return $this->typeConverter; }

	/**
	 * @phpstan-param Promise<string>|string $payload
	 */
	public function queueCompressed(Promise|string $payload, bool $immediate = false) : void{
		$playerNetworkSendScope = PulseZones::$playerNetworkSend->start();
		try{
			//if the next packet causes a flush, avoid unnecessarily flushing twice
			//however, if the next packet does *not* cause a flush, game packets should be flushed to avoid delays
			$this->flushGamePacketQueue();
			if($this->isConnected()){
				$this->queueCompressedNoGamePacketFlush($payload, $immediate);
			}
		}finally{
			PulseZones::$playerNetworkSend->stop($playerNetworkSendScope);
		}
	}

	/**
	 * @phpstan-param Promise<string>|string $batch
	 * @phpstan-param list<Deferred<null>>   $ackPromises
	 */
	private function queueCompressedNoGamePacketFlush(Promise|string $batch, bool $networkFlush = false, array $ackPromises = []) : void{
		if(is_string($batch) && $this->compressedQueue->isEmpty()){
			$this->sendEncoded($batch, $networkFlush, $ackPromises);
			return;
		}
		$playerNetworkSendScope = PulseZones::$playerNetworkSend->start();
		try{
			$this->compressedQueue->enqueue([$batch, $ackPromises, $networkFlush]);
			if(is_string($batch)){
				$this->flushCompressedQueue();
			}else{
				//one closure for both outcomes, since every session queueing a broadcast batch registers it
				$onSettled = function(string|\Throwable $result) : void{
					if($result instanceof \Throwable){
						//later batches can't skip this one without breaking packet order
						$this->disconnectWithError("Failed to prepare a packet batch: " . $result->getMessage());
					}elseif($this->connected){
						$this->flushCompressedQueue();
					}
				};
				$batch->observe($onSettled, $onSettled);
			}
		}finally{
			PulseZones::$playerNetworkSend->stop($playerNetworkSendScope);
		}
	}

	private function flushCompressedQueue() : void{
		$playerNetworkSendScope = PulseZones::$playerNetworkSend->start();
		try{
			while(!$this->compressedQueue->isEmpty()){
				[$current, $ackPromises, $networkFlush] = $this->compressedQueue->bottom();
				if(!is_string($current)){
					if(!$current->isFulfilled()){
						break;
					}
					$current = $current->value();
				}
				$this->compressedQueue->dequeue();
				$this->sendEncoded($current, $networkFlush, $ackPromises);
			}
		}finally{
			PulseZones::$playerNetworkSend->stop($playerNetworkSendScope);
		}
	}

	/**
	 * @phpstan-param list<Deferred<null>> $ackPromises
	 */
	private function sendEncoded(string $payload, bool $immediate, array $ackPromises) : void{
		if($this->sender instanceof NativeBatchPacketSender){
			//once compression is on, batches carry an algorithm byte, which a NativeCompressor leaves as NONE
			if($this->enableCompression && ($algorithm = ord($payload[0])) !== CompressionAlgorithm::NONE->value){
				//plugins may still compress batches themselves, but the transport compresses on its own
				$compressor = $this->server->getNetworkCompressor();
				try{
					if($algorithm !== $compressor->getNetworkType()->value){
						throw new DecompressionException("Unknown compression algorithm $algorithm");
					}
					$payload = chr(CompressionAlgorithm::NONE->value) . $compressor->decompress(substr($payload, 1));
				}catch(DecompressionException $e){
					$this->logger->error("Dropped a batch the transport can't send: " . $e->getMessage());
					foreach($ackPromises as $deferred){
						$deferred->reject($e);
					}
					return;
				}
			}
			$this->sender->sendBatch($payload, $this->enableCompression ? 1 : 0, $this->trackAckPromises($ackPromises));
			return;
		}
		if($this->cipher !== null){
			$playerNetworkSendEncryptScope = PulseZones::$playerNetworkSendEncrypt->start();
			$payload = $this->cipher->encrypt($payload);
			PulseZones::$playerNetworkSendEncrypt->stop($playerNetworkSendEncryptScope);
		}

		$this->sender->send($payload, $immediate, $this->trackAckPromises($ackPromises));
	}

	/**
	 * @phpstan-param \Closure() : void $func
	 */
	private function tryDisconnect(\Closure $func, Translatable|string $reason) : void{
		if($this->connected && !$this->disconnectGuard){
			//held through teardown so a failing final flush cannot disconnect again
			$this->disconnectGuard = true;
			if($this->invManager?->hasPendingCloseTimeout() === true){
				$this->setVirtualCloseTimeout(false);
			}
			try{
				$this->npcDialogue?->reset();
				$this->dataDrivenForms?->reset();
				$func();
				$this->flushGamePacketQueue();
			}finally{
				$this->sender->close("");
				foreach($this->disposeHooks as $callback){
					$callback();
				}
				$this->disposeHooks->clear();
				$this->setHandler(null);
				$this->connected = false;
				$this->connectionPhase = "closed";
				$this->getPulseNetwork()?->updateSession($this->pulseSessionId, $this->protocolVersion, $this->connectionPhase);

				$pending = $this->sendBufferAckPromises;
				foreach($this->ackPromisesByReceiptId as $deferreds){
					array_push($pending, ...$deferreds);
				}
				foreach($this->compressedQueue as [, $deferreds]){
					array_push($pending, ...$deferreds);
				}
				//queued batches would never be sent, so let go of them and their buffers now
				$this->compressedQueue = new \SplQueue();
				$this->transportBackpressured = false;
				$this->pendingChunkSends = [];
				$this->ackPromisesByReceiptId = [];
				$this->sendBufferAckPromises = [];
				self::cancelAll($pending, "Session closed");

				$this->logger->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_network_session_close($reason)));
			}
		}
	}

	/**
	 * Performs actions after the session has been disconnected. By this point, nothing should be interacting with the
	 * session, so it's safe to destroy any cycles and perform destructive cleanup.
	 */
	private function dispose() : void{
		$this->invManager?->dispose();
		$this->invManager = null;
	}

	private function sendDisconnectPacket(Translatable|string $message) : void{
		if($message instanceof Translatable){
			$translated = $this->server->getLanguage()->translate($message);
		}else{
			$translated = $message;
		}
		$this->sendDataPacket(DisconnectPacket::create(DisconnectReason::UNKNOWN, $translated, ""));
	}

	/**
	 * Disconnects the session, destroying the associated player (if it exists).
	 *
	 * @param Translatable|string      $reason                  Shown in the server log - this should be a short one-line message
	 * @param Translatable|string|null $disconnectScreenMessage Shown on the player's disconnection screen (null will use the reason)
	 */
	public function disconnect(Translatable|string $reason, Translatable|string|null $disconnectScreenMessage = null, bool $notify = true) : void{
		$this->tryDisconnect(function() use ($reason, $disconnectScreenMessage, $notify) : void{
			if($notify){
				$this->sendDisconnectPacket($disconnectScreenMessage ?? $reason);
			}
			if($this->player !== null){
				$this->player->onPostDisconnect($reason, null);
			}
		}, $reason);
	}

	public function disconnectWithError(Translatable|string $reason, Translatable|string|null $disconnectScreenMessage = null) : void{
		$errorId = implode("-", str_split(bin2hex(random_bytes(6)), 4));

		$this->disconnect(
			reason: KnownTranslationFactory::quark_disconnect_error($reason, $errorId)->prefix(TextFormat::RED),
			disconnectScreenMessage: KnownTranslationFactory::quark_disconnect_error($disconnectScreenMessage ?? $reason, $errorId),
		);
	}

	public function disconnectIncompatibleProtocol(int $protocolVersion) : void{
		$this->tryDisconnect(
			function() use ($protocolVersion) : void{
				$this->sendDataPacket(PlayStatusPacket::create($protocolVersion < ProtocolInfo::CURRENT_PROTOCOL ? PlayStatusPacket::LOGIN_FAILED_CLIENT : PlayStatusPacket::LOGIN_FAILED_SERVER), true);
			},
			KnownTranslationFactory::quark_disconnect_incompatibleProtocol((string) $protocolVersion)
		);
	}

	/**
	 * Instructs the remote client to connect to a different server.
	 */
	public function transfer(string $ip, int $port, Translatable|string|null $reason = null) : void{
		$reason ??= KnownTranslationFactory::quark_disconnect_transfer();
		$this->tryDisconnect(function() use ($ip, $port, $reason) : void{
			$this->sendDataPacket(TransferPacket::create($ip, $port, false, null, null), true);
			if($this->player !== null){
				$this->player->onPostDisconnect($reason, null);
			}
		}, $reason);
	}

	/**
	 * Called by the Player when it is closed (for example due to getting kicked).
	 */
	public function onPlayerDestroyed(Translatable|string $reason, Translatable|string $disconnectScreenMessage) : void{
		$this->tryDisconnect(function() use ($disconnectScreenMessage) : void{
			$this->sendDisconnectPacket($disconnectScreenMessage);
		}, $reason);
	}

	/**
	 * Called by the network interface to close the session when the client disconnects without server input, for
	 * example in a timeout condition or voluntary client disconnect.
	 */
	public function onClientDisconnect(Translatable|string $reason) : void{
		$this->tryDisconnect(function() use ($reason) : void{
			if($this->player !== null){
				$this->player->onPostDisconnect($reason, null);
			}
		}, $reason);
	}

	private function setAuthenticationStatus(bool $authenticated, bool $authRequired, Translatable|string|null $error, ?string $clientPubKey) : void{
		if(!$this->isConnected()){
			return;
		}
		if($error === null){
			if($authenticated && !($this->info instanceof XboxLivePlayerInfo)){
				$error = "Expected XUID but none found";
			}elseif($clientPubKey === null){
				$error = "Missing client public key"; //failsafe
			}elseif($authenticated && $this->transportIdentityKey !== null && !$this->server->isTrustedProxy($this->transportIdentityKey)){
				//a trusted proxy already bound the player's login to their own connection
				try{
					$this->transportIdentityKey->verify($clientPubKey);
				}catch(TransportIdentityException $e){
					if($authRequired){
						$error = $e->getMessage();
					}else{
						//an Xbox login that this connection can't prove is its own counts as unauthenticated
						$this->logger->debug("Treating login as unauthenticated: " . $e->getMessage());
						$authenticated = false;
					}
				}
			}
		}

		if($error !== null){
			$this->disconnectWithError(
				reason: KnownTranslationFactory::quark_disconnect_invalidSession($error),
				disconnectScreenMessage: KnownTranslationFactory::quark_disconnect_error_authentication()
			);

			return;
		}
		if($clientPubKey === null){
			throw new AssumptionFailedError("Client public key should have been checked above");
		}

		$this->authenticated = $authenticated;

		if(!$this->authenticated){
			if($authRequired){
				$this->disconnect("Not authenticated", KnownTranslationFactory::disconnectionScreen_notAuthenticated());
				return;
			}
			if($this->info instanceof XboxLivePlayerInfo){
				$this->logger->warning("Discarding unexpected XUID for non-authenticated player");
				$this->info = $this->info->withoutXboxData();
			}
		}
		$this->logger->debug("Xbox Live authenticated: " . ($this->authenticated ? "YES" : "NO"));
		$ev = new PlayerIdentityVerifyEvent(
			$this,
			$this->info ?? throw new AssumptionFailedError("Player info is set before login verification starts"),
			$this->authenticated,
			$authRequired,
			$clientPubKey,
			$this->transportIdentityKey,
			"Plugin reason",
			KnownTranslationFactory::quark_disconnect_error_authentication()
		);
		$ev->call();
		if(!$this->isConnected()){
			return;
		}
		if($ev->isCancelled()){
			$this->disconnect($ev->getDisconnectReason(), $ev->getDisconnectScreenMessage());
			return;
		}

		$checkXUID = $this->server->getConfigGroup()->getPropertyBool(YmlServerProperties::PLAYER_VERIFY_XUID, true);
		$myXUID = $this->info instanceof XboxLivePlayerInfo ? $this->info->getXuid() : "";
		$kickForXUIDMismatch = function(string $xuid) use ($checkXUID, $myXUID) : bool{
			if($checkXUID && $myXUID !== $xuid){
				$this->logger->debug("XUID mismatch: expected '$xuid', but got '$myXUID'");
				//TODO: Longer term, we should be identifying playerdata using something more reliable, like XUID or UUID.
				//However, that would be a very disruptive change, so this will serve as a stopgap for now.
				//Side note: this will also prevent offline players hijacking XBL playerdata on online servers, since their
				//XUID will always be empty.
				$this->disconnect("XUID does not match (possible impersonation attempt)");
				return true;
			}
			return false;
		};

		foreach($this->manager->getSessions() as $existingSession){
			if($existingSession === $this || !$existingSession->isConnected()){
				continue;
			}
			$info = $existingSession->getPlayerInfo();
			if($info !== null && (strcasecmp($info->getUsername(), $this->info->getUsername()) === 0 || $info->getUuid()->equals($this->info->getUuid()))){
				if($kickForXUIDMismatch($info instanceof XboxLivePlayerInfo ? $info->getXuid() : "")){
					return;
				}
				$ev = new PlayerDuplicateLoginEvent($this, $existingSession, KnownTranslationFactory::disconnectionScreen_loggedinOtherLocation(), null);
				$ev->call();
				if(!$this->isConnected()){
					return;
				}
				if($ev->isCancelled()){
					$this->disconnect($ev->getDisconnectReason(), $ev->getDisconnectScreenMessage());
					return;
				}

				$existingSession->disconnect($ev->getDisconnectReason(), $ev->getDisconnectScreenMessage());
				if(!$this->isConnected()){
					return;
				}
			}
		}

		//TODO: we shouldn't be loading player data here at all, but right now we don't have any choice :(
		$this->server->getOfflinePlayerData($this->info->getUsername())->observe(
			fn(?CompoundTag $data) => $this->onOfflinePlayerDataLoaded($data, $checkXUID, $kickForXUIDMismatch, $clientPubKey),
			function(\Throwable $e) : void{
				$this->logger->logException($e);
				$this->disconnectWithError(
					reason: "Failed to load player data: " . $e->getMessage(),
					disconnectScreenMessage: KnownTranslationFactory::quark_disconnect_error_internal()
				);
			}
		);
	}

	/**
	 * @phpstan-param \Closure(string) : bool $kickForXUIDMismatch
	 */
	private function onOfflinePlayerDataLoaded(?CompoundTag $data, bool $checkXUID, \Closure $kickForXUIDMismatch, string $clientPubKey) : void{
		if(!$this->isConnected()){
			return;
		}
		$this->cachedOfflinePlayerData = $data;
		if($checkXUID){
			$recordedXUID = $this->cachedOfflinePlayerData !== null ? $this->cachedOfflinePlayerData->getTag(Player::TAG_LAST_KNOWN_XUID) : null;
			if(!($recordedXUID instanceof StringTag)){
				$this->logger->debug("No previous XUID recorded, no choice but to trust this player");
			}elseif($kickForXUIDMismatch($recordedXUID->getValue())){
				return;
			}else{
				$this->logger->debug("XUID match");
			}
		}

		if($this->sender instanceof NativeBatchPacketSender){
			$this->sender->acceptLogin($clientPubKey);
			if(!$this->connected){
				return;
			}
		}

		if(EncryptionContext::$ENABLED && !($this->transportEncrypted && $this->transportIdentityKey !== null)){
			$this->server->getAsyncPool()->submitTask(new PrepareEncryptionTask($clientPubKey, function(string $encryptionKey, string $handshakeJwt) : void{
				if(!$this->connected){
					return;
				}
				$this->sendDataPacket(ServerToClientHandshakePacket::create($handshakeJwt), true); //make sure this gets sent before encryption is enabled

				$this->cipher = EncryptionContext::fakeGCM($encryptionKey);

				$this->setHandler(new HandshakePacketHandler($this->onServerLoginSuccess(...)));
				$this->logger->debug("Enabled encryption");
			}));
		}else{
			$this->onServerLoginSuccess();
		}
	}

	private function onServerLoginSuccess() : void{
		$this->loggedIn = true;

		$this->sendDataPacket(PlayStatusPacket::create(PlayStatusPacket::LOGIN_SUCCESS));

		$this->logger->debug("Initiating resource packs phase");

		$packManager = $this->server->getResourcePackManager();
		$resourcePacks = $packManager->getResourceStack();
		$keys = [];
		foreach($resourcePacks as $resourcePack){
			$key = $packManager->getPackEncryptionKey($resourcePack->getPackId());
			if($key !== null){
				$keys[$resourcePack->getPackId()] = $key;
			}
		}
		$event = new PlayerResourcePackOfferEvent($this->info, $resourcePacks, $keys, $packManager->resourcePacksRequired());
		$event->call();
		$this->setHandler(new ResourcePacksPacketHandler($this, $event->getResourcePacks(), $event->getEncryptionKeys(), $event->mustAccept(), function() : void{
			$this->createPlayer();
		}));
	}

	private function beginSpawnSequence() : void{
		//StartGame puts the client in this dimension
		$this->clientDimension = ($this->player ?? throw new AssumptionFailedError("Player should exist"))->getWorld()->getDimension()->networkId;
		$this->setHandler(new PreSpawnPacketHandler($this->server, $this->player, $this, $this->invManager));
		$this->player->setNoClientPredictions(); //TODO: HACK: fix client-side falling pre-spawn
		$this->spawnDeadline = time() + self::SPAWN_TIMEOUT_SECONDS;

		$this->logger->debug("Waiting for chunk radius request");
	}

	public function notifyTerrainReady() : void{
		if($this->player !== null && $this->player->spawned){
			$this->finishDimensionTerrain();
			return;
		}
		$this->logger->debug("Sending spawn notification, waiting for spawn response");
		$this->sendDataPacket(PlayStatusPacket::create(PlayStatusPacket::PLAYER_SPAWN));
		$this->setHandler(new SpawnResponsePacketHandler($this->onClientSpawnResponse(...)));
	}

	private function onClientSpawnResponse() : void{
		$this->logger->debug("Received spawn response, entering in-game phase");
		$this->spawnDeadline = PHP_INT_MAX;
		$this->player->setNoClientPredictions(false); //TODO: HACK: we set this during the spawn sequence to prevent the client sending junk movements
		$this->player->doFirstSpawn();
		$this->forceAsyncCompression = false;
		$this->setHandler(new InGamePacketHandler($this->player, $this, $this->invManager));
		$this->manager->markJoined($this);
		if(!$this->isCurrentDimension()){
			$this->onEnterWorld();
			if($this->player !== null){
				$this->syncMovement($this->player->getPosition(), mode: MovePlayerPacket::MODE_TELEPORT);
			}
		}
	}

	public function onServerDeath(Translatable|string $deathMessage) : void{
		$this->npcDialogue?->reset();
		$this->dataDrivenForms?->reset(true);
		if($this->handler instanceof InGamePacketHandler){ //TODO: this is a bad fix for pre-spawn death, this shouldn't be reachable at all at this stage :(
			$this->setHandler(new DeathPacketHandler($this->player, $this, $this->invManager ?? throw new AssumptionFailedError(), $deathMessage));
		}
	}

	public function onServerRespawn() : void{
		$this->entityEventBroadcaster->syncAttributes([$this], $this->player, $this->player->getAttributeMap()->getAll());
		$this->player->sendData(null);

		$this->syncAbilities($this->player);
		$this->invManager->syncAll();
		$this->setHandler(new InGamePacketHandler($this->player, $this, $this->invManager));
	}

	public function syncMovement(Vector3 $pos, ?float $yaw = null, ?float $pitch = null, int $mode = MovePlayerPacket::MODE_NORMAL) : void{
		if($this->player !== null && !$this->sendingDimensionChange && $this->isCurrentDimension()){
			$location = $this->player->getLocation();
			$yaw = $yaw ?? $location->getYaw();
			$pitch = $pitch ?? $location->getPitch();

			$this->sendDataPacket(MovePlayerPacket::simple(
				$this->player->getId(),
				$this->player->getOffsetPosition($pos),
				$pitch,
				$yaw,
				$yaw, //TODO: head yaw
				$mode,
				$this->player->onGround,
				0, //TODO: riding entity ID
				0 //TODO: tick
			));

			if($this->handler instanceof InGamePacketHandler){
				$this->handler->forceMoveSync = true;
			}
		}
	}

	public function syncViewAreaRadius(int $distance) : void{
		$this->sendDataPacket(ChunkRadiusUpdatedPacket::create($distance));
	}

	public function syncViewAreaCenterPoint(Vector3 $newPos, int $viewDistance) : void{
		$this->sendDataPacket(NetworkChunkPublisherUpdatePacket::create(BlockPosition::fromVector3($newPos), $viewDistance * 16, [])); //blocks, not chunks >.>
	}

	public function syncPlayerSpawnPoint(Position $newSpawn) : void{
		$newSpawnBlockPosition = BlockPosition::fromVector3($newSpawn);
		//TODO: respawn causing block position (bed, respawn anchor)
		$this->sendDataPacket(SetSpawnPositionPacket::playerSpawn($newSpawnBlockPosition, $newSpawn->getWorld()->getDimension()->networkId, $newSpawnBlockPosition));
	}

	public function syncWorldSpawnPoint(Position $newSpawn) : void{
		$this->sendDataPacket(SetSpawnPositionPacket::worldSpawn(BlockPosition::fromVector3($newSpawn), $newSpawn->getWorld()->getDimension()->networkId));
	}

	public function syncGameMode(GameMode $mode, bool $isRollback = false) : void{
		$this->sendDataPacket(SetPlayerGameTypePacket::create($this->typeConverter->coreGameModeToProtocol($mode)));
		if($this->player !== null){
			$this->syncAbilities($this->player);
			$this->syncAdventureSettings(); //TODO: we might be able to do this with the abilities packet alone
		}
		if(!$isRollback && $this->invManager !== null){
			$this->invManager->syncCreative();
		}
	}

	public function syncAbilities(Player $for) : void{
		$this->sendDataPacket($this->createAbilitiesPacket($for, $for === $this->player && $this->npcDialogue?->getActive() !== null));
	}

	/**
	 * @internal
	 * @param bool $hideOperator the client never acknowledges a closed NPC dialogue while it holds the operator ability
	 */
	public function createAbilitiesPacket(Player $for, bool $hideOperator) : UpdateAbilitiesPacket{
		$isOp = $for->hasPermission(DefaultPermissions::ROOT_OPERATOR);

		//ALL of these need to be set for the base layer, otherwise the client will cry
		$boolAbilities = [
			AbilitiesLayer::ABILITY_ALLOW_FLIGHT => $for->getAllowFlight(),
			AbilitiesLayer::ABILITY_FLYING => $for->isFlying(),
			AbilitiesLayer::ABILITY_NO_CLIP => !$for->hasBlockCollision(),
			AbilitiesLayer::ABILITY_OPERATOR => $isOp && !$hideOperator,
			AbilitiesLayer::ABILITY_TELEPORT => $for->hasPermission(DefaultPermissionNames::COMMAND_TELEPORT_SELF),
			AbilitiesLayer::ABILITY_INVULNERABLE => $for->isCreative(),
			AbilitiesLayer::ABILITY_MUTED => false,
			AbilitiesLayer::ABILITY_WORLD_BUILDER => false,
			AbilitiesLayer::ABILITY_INFINITE_RESOURCES => !$for->hasFiniteResources(),
			AbilitiesLayer::ABILITY_LIGHTNING => false,
			AbilitiesLayer::ABILITY_BUILD => !$for->isSpectator(),
			AbilitiesLayer::ABILITY_MINE => !$for->isSpectator(),
			AbilitiesLayer::ABILITY_DOORS_AND_SWITCHES => !$for->isSpectator(),
			AbilitiesLayer::ABILITY_OPEN_CONTAINERS => !$for->isSpectator(),
			AbilitiesLayer::ABILITY_ATTACK_PLAYERS => !$for->isSpectator(),
			AbilitiesLayer::ABILITY_ATTACK_MOBS => !$for->isSpectator(),
			AbilitiesLayer::ABILITY_PRIVILEGED_BUILDER => false,
		];

		$layers = [
			new AbilitiesLayer(AbilitiesLayer::LAYER_BASE, $boolAbilities, $for->getFlightSpeedMultiplier(), 1, 0.1),
		];
		if(!$for->hasBlockCollision()){
			//TODO: HACK! In 1.19.80, the client starts falling in our faux spectator mode when it clips into a
			//block. We can't seem to prevent this short of forcing the player to always fly when block collision is
			//disabled. Also, for some reason the client always reads flight state from this layer if present, even
			//though the player isn't in spectator mode.

			$layers[] = new AbilitiesLayer(AbilitiesLayer::LAYER_SPECTATOR, [
				AbilitiesLayer::ABILITY_FLYING => true,
			], null, null, null);
		}

		return UpdateAbilitiesPacket::create(new AbilitiesData(
			$isOp ? CommandPermissions::OPERATOR : CommandPermissions::NORMAL,
			$isOp ? PlayerPermissions::OPERATOR : PlayerPermissions::MEMBER,
			$for->getId(),
			$layers
		));
	}

	public function syncAdventureSettings() : void{
		if($this->player === null){
			throw new \LogicException("Cannot sync adventure settings for a player that is not yet created");
		}
		//everything except auto jump is handled via UpdateAbilitiesPacket
		$this->sendDataPacket(UpdateAdventureSettingsPacket::create(
			noAttackingMobs: false,
			noAttackingPlayers: false,
			worldImmutable: false,
			showNameTags: true,
			autoJump: $this->player->hasAutoJump()
		));
	}

	public function syncAvailableCommands() : void{
		if($this->player === null){
			throw new \LogicException("Cannot sync available commands before the player is created");
		}
		$this->commandSyncPending = false;
		$this->sendDataPacket(CommandMetadataAdapter::createPacket($this->server->getCommandMap()->getCommands(), $this->player, $this->softEnumVersions));
	}

	/**
	 * Sends soft enum changes for the enums this client was given, without resending the command list.
	 *
	 * @internal
	 * @param mixed[][] $changes
	 * @phpstan-param list<array{SoftEnum, list<array{int, list<string>}>, int, int}> $changes
	 */
	public function syncSoftEnums(array $changes) : void{
		foreach(SoftEnumUpdates::createPackets($this->softEnumVersions, $changes) as $packet){
			$this->sendDataPacket($packet);
		}
	}

	/**
	 * @return array{string, list<string>}
	 */
	public function prepareClientTranslatableMessage(Translatable $message) : array{
		[$text, $parameters] = $this->player->getLanguage()->prepareClientTranslation($message);
		return [$text, $parameters];
	}

	public function onChatMessage(Translatable|string $message) : void{
		if($message instanceof Translatable){
			$language = $this->player->getLanguage();
			if(!$this->server->isLanguageForced()){
				[$message, $parameters, $localize] = $language->prepareClientTranslation($message);
				$this->sendDataPacket($localize ? TextPacket::translation($message, $parameters) : TextPacket::raw($message));
				return;
			}
			$message = $language->translate($message);
		}
		$this->sendDataPacket(TextPacket::raw($message));
	}

	public function onJukeboxPopup(Translatable|string $message) : void{
		$parameters = [];
		$localize = true;
		if($message instanceof Translatable){
			$language = $this->player->getLanguage();
			if(!$this->server->isLanguageForced()){
				[$message, $parameters, $localize] = $language->prepareClientTranslation($message);
			}else{
				$message = $language->translate($message);
				$localize = false;
			}
		}
		$packet = TextPacket::jukeboxPopup($message, $parameters);
		$packet->needsTranslation = $localize;
		$this->sendDataPacket($packet);
	}

	public function onPopup(string $message) : void{
		$this->sendDataPacket(TextPacket::popup($message));
	}

	public function onTip(string $message) : void{
		$this->sendDataPacket(TextPacket::tip($message));
	}

	public function onFormSent(int $id, Form $form) : bool{
		return $this->sendDataPacket(ModalFormRequestPacket::create($id, json_encode($form, JSON_THROW_ON_ERROR)));
	}

	public function onCloseAllForms() : void{
		$this->dataDrivenForms?->reset(true);
		$this->sendDataPacket(ClientboundCloseFormPacket::create());
	}

	/** @internal */
	public function canOpenDataDrivenForm() : bool{
		return $this->protocolVersion === 2259 && $this->isConnected() && $this->handler instanceof InGamePacketHandler &&
			$this->player !== null && $this->player->spawned && $this->player->isAlive() && !$this->isChangingDimension();
	}

	/** @internal */
	public function openDataDrivenForm(DataDrivenForm $form) : ?DataDrivenFormSession{
		if(!$this->canOpenDataDrivenForm()){
			return null;
		}
		return ($this->dataDrivenForms ??= new DataDrivenFormController($this))->open($form);
	}

	/** @internal */
	public function getDataDrivenForms() : ?DataDrivenFormController{
		return $this->dataDrivenForms;
	}

	/** @internal */
	public function getNpcDialogueController() : NpcDialogueController{
		return $this->npcDialogue ??= new NpcDialogueController($this);
	}

	/** @internal */
	public function getNpcDialogueControllerIfCreated() : ?NpcDialogueController{
		return $this->npcDialogue;
	}

	private function isPendingChunkSend(int $hash, int $id) : bool{
		return ($this->pendingChunkSends[$hash][0] ?? null) === $id;
	}

	private function finishChunkSend(string|\Throwable $result, World $world, int $hash, int $id) : void{
		if(!$this->isPendingChunkSend($hash, $id)){
			return;
		}
		$player = $this->player;
		if(!$this->isConnected() || $player === null || $player->getWorld() !== $world || !$this->isCurrentDimension()){
			unset($this->pendingChunkSends[$hash]);
			return;
		}
		if($result instanceof \Throwable){
			unset($this->pendingChunkSends[$hash]);
			$player->onChunkRequestFailure($hash, $result);
			return;
		}

		$scope = $world->pulse->syncChunkSend->start();
		try{
			// Native sends can invoke receipt callbacks that make this subscription obsolete.
			$this->flushGamePacketQueue();
			if(!$this->isPendingChunkSend($hash, $id)){
				return;
			}
			if($this->isConnected()){
				$this->queueCompressedNoGamePacketFlush($result);
			}
			$pending = $this->pendingChunkSends[$hash] ?? null;
			if($pending !== null && $pending[0] === $id){
				unset($this->pendingChunkSends[$hash]);
				if($this->isConnected()){
					($pending[1])();
				}
			}
		}finally{
			$world->pulse->syncChunkSend->stop($scope);
		}
	}

	/**
	 * Instructs the networksession to start using the chunk at the given coordinates. This may occur asynchronously.
	 * @phpstan-param \Closure() : void $onCompletion
	 */
	public function startUsingChunk(int $chunkX, int $chunkZ, \Closure $onCompletion) : void{
		$player = $this->player;
		if($player === null || !$this->isConnected() || !$this->isCurrentDimension()){
			return;
		}
		$world = $player->getWorld();
		$hash = World::chunkHash($chunkX, $chunkZ);
		$id = ++$this->nextChunkSendId;
		$this->pendingChunkSends[$hash] = [$id, $onCompletion];
		try{
			$batch = ChunkCache::getInstance($world, $this->compressor)->request($chunkX, $chunkZ);
		}catch(\Throwable $error){
			if($this->isPendingChunkSend($hash, $id)){
				unset($this->pendingChunkSends[$hash]);
			}
			throw $error;
		}
		if(is_string($batch)){
			$this->finishChunkSend($batch, $world, $hash, $id);
			return;
		}

		$sessionRef = \WeakReference::create($this);
		$settle = static function(string|\Throwable $result) use ($sessionRef, $hash, $id, $world) : void{
			$sessionRef->get()?->finishChunkSend($result, $world, $hash, $id);
		};
		$batch->observe($settle, $settle);
	}

	public function stopUsingChunk(int $chunkX, int $chunkZ) : void{
		unset($this->pendingChunkSends[World::chunkHash($chunkX, $chunkZ)]);
	}

	/** @internal */
	public function isCurrentDimension() : bool{
		$player = $this->player;
		return $player !== null && (!$player->spawned || $player->getWorld()->getDimension()->networkId === $this->clientDimension);
	}

	/** @internal */
	public function hasPendingPacketBatches() : bool{
		return $this->transportBackpressured || !$this->compressedQueue->isEmpty();
	}

	/** @internal */
	public function isTransportBackpressured() : bool{
		return $this->transportBackpressured;
	}

	/** @internal */
	public function setTransportBackpressured(bool $backpressured) : void{
		$this->transportBackpressured = $backpressured;
	}

	/** @internal */
	public function hasCachedChunk(World $world, int $chunkHash) : bool{
		return ChunkCache::getInstance($world, $this->compressor)->hasReadyBatch($chunkHash);
	}

	public function onEnterWorld() : void{
		$this->npcDialogue?->reset();
		$this->dataDrivenForms?->reset(true);
		if(!$this->connected || $this->sendingDimensionChange){
			return;
		}
		if($this->dimensionChangeId !== null && !$this->isCurrentDimension()){
			//The previous screen must close before we can send the latest destination to the client.
			$this->finishDimensionTerrain();
			return;
		}
		if($this->player !== null && $this->player->spawned && $this->isCurrentDimension()){
			// Drop the old publisher area before the next chunk order restores the destination radius.
			$this->syncViewAreaCenterPoint($this->player->getPosition(), 0);
		}
		$this->syncDimension();
		$this->syncCurrentWorld();
	}

	private function syncCurrentWorld() : void{
		if($this->player === null || !$this->isCurrentDimension()){
			return;
		}
		$world = $this->player->getWorld();
		$this->syncWorldTime($world->getTime());
		$this->syncWorldDifficulty($world->getDifficulty());
		$this->syncWorldSpawnPoint($world->getSpawnLocation());
		$this->syncWorldWeather($world->getWeather());
	}

	private function syncDimension() : void{
		$player = $this->player;
		if($player === null || !$this->connected || !$player->spawned || $this->dimensionChangeId !== null || $this->isCurrentDimension()){
			return;
		}
		$dimension = $player->getWorld()->getDimension()->networkId;
		$this->clientDimension = $dimension;
		$this->lastLoadingScreenId = ($this->lastLoadingScreenId + 1) & 0xffffffff;
		$this->dimensionChangeId = $this->lastLoadingScreenId;
		$this->dimensionTerrainReady = false;
		$this->dimensionScreenClosed = false;
		$this->onDimensionTerrainProgress();
		$this->logger->debug("Changing client dimension to $dimension");
		$change = ChangeDimensionPacket::create($dimension, $player->getOffsetPosition($player->getPosition()), false, $this->dimensionChangeId);
		$this->sendingDimensionChange = true;
		try{
			$player->onClientDimensionChange();
			$sent = $this->sendDataPacket($change);
		}finally{
			$this->sendingDimensionChange = false;
		}
		if(!$sent){
			$this->disconnectWithError("Failed to send the dimension change");
			return;
		}
		if(!$this->isCurrentDimension()){
			$this->finishDimensionTerrain();
		}
	}

	/** @internal */
	public function onDimensionTerrainProgress() : void{
		if($this->dimensionChangeId !== null && !$this->dimensionTerrainReady){
			$this->dimensionChangeDeadline = $this->server->getTick() + self::DIMENSION_CHANGE_TIMEOUT_TICKS;
		}
	}

	private function finishDimensionTerrain() : void{
		if($this->dimensionChangeId === null || $this->dimensionTerrainReady){
			return;
		}
		$this->onDimensionTerrainProgress();
		$this->dimensionTerrainReady = true;
		if(!$this->sendDataPacket(PlayStatusPacket::create(PlayStatusPacket::PLAYER_SPAWN), true)){
			$this->disconnectWithError("Failed to close the dimension loading screen");
		}elseif($this->dimensionScreenClosed){
			$this->onLoadingScreenClosed($this->dimensionChangeId);
		}
	}

	public function isChangingDimension() : bool{
		return $this->dimensionChangeId !== null;
	}

	/** @internal */
	public function onLoadingScreenClosed(?int $loadingScreenId) : void{
		if($this->dimensionChangeId === null || $this->sendingDimensionChange ||
			($loadingScreenId !== null && $loadingScreenId !== $this->dimensionChangeId)){
			return;
		}
		if(!$this->dimensionTerrainReady){
			if($loadingScreenId !== null){
				$this->dimensionScreenClosed = true;
			}
			return;
		}
		$this->logger->debug("Client finished changing dimension");
		$this->dimensionChangeId = null;
		if(!$this->isCurrentDimension() && $this->player !== null){
			$this->syncDimension();
			$this->syncCurrentWorld();
			if($this->player !== null){
				$this->syncMovement($this->player->getPosition(), mode: MovePlayerPacket::MODE_TELEPORT);
			}
		}
	}

	private function expireDimensionChange() : void{
		if($this->dimensionChangeId === null || $this->server->getTick() < $this->dimensionChangeDeadline){
			return;
		}
		if(!$this->dimensionTerrainReady || !$this->isCurrentDimension()){
			$this->disconnectWithError("Dimension change timed out");
			return;
		}
		$this->logger->debug("Client did not report closing the dimension loading screen");
		$this->onLoadingScreenClosed(null);
	}

	public function syncWorldWeather(Weather $weather) : void{
		//both are always sent so a client switching worlds drops the old weather
		$this->sendDataPacket($weather === Weather::CLEAR ? LevelEventPacket::create(LevelEvent::STOP_RAIN, 0, null) : LevelEventPacket::create(LevelEvent::START_RAIN, 65535, null));
		$this->sendDataPacket($weather === Weather::THUNDER ? LevelEventPacket::create(LevelEvent::START_THUNDER, 65535, null) : LevelEventPacket::create(LevelEvent::STOP_THUNDER, 0, null));
	}

	public static function networkWorldTime(int $worldTime) : int{
		if($worldTime < Limits::INT32_MIN || $worldTime > Limits::INT32_MAX){
			//the client only takes 32 bits, so keep the time of day and moon phase
			return $worldTime % (World::TIME_FULL * 8);
		}
		return $worldTime;
	}

	public function syncWorldTime(int $worldTime) : void{
		$this->sendDataPacket(SetTimePacket::create(self::networkWorldTime($worldTime)));
	}

	public function syncWorldDifficulty(int $worldDifficulty) : void{
		$this->sendDataPacket(SetDifficultyPacket::create($worldDifficulty));
	}

	public function getInvManager() : ?InventoryManager{
		return $this->invManager;
	}

	/**
	 * @param Player[] $players
	 */
	public function syncPlayerList(array $players) : void{
		$entries = [];
		foreach($players as $player){
			$entries[] = $this->playerListEntry($player);
		}
		//the protocol caps a list at 1000 entries, and each carries a whole skin, so big servers send several
		foreach(array_chunk($entries, self::PLAYER_LIST_ENTRIES_PER_PACKET) as $chunk){
			$this->sendDataPacket(PlayerListPacket::create($chunk));
		}
	}

	private function playerListEntry(Player $player) : PlayerListEntry{
		return PlayerListEntry::createAdditionEntry($player->getUniqueId(), $player->getId(), $player->getDisplayName(), $this->typeConverter->getSkinAdapter()->toSkinData($player->getSkin()), $player->getXuid());
	}

	/**
	 * @internal
	 * @param Player[] $recipients
	 */
	public static function broadcastPlayerAdded(array $recipients, Player $player) : void{
		$packet = null;
		foreach($recipients as $recipient){
			$session = $recipient->getNetworkSession();
			if($session::class !== self::class || DataPacketSendEvent::hasHandlers() ||
				$session->typeConverter::class !== TypeConverter::class || $session->typeConverter->getSkinAdapter()::class !== LegacySkinAdapter::class){
				// Custom sends can change the player or skin before the next recipient.
				$packet = null;
				$session->onPlayerAdded($player);
			}else{
				$packet ??= EncodedPacket::of(PlayerListPacket::create([$session->playerListEntry($player)]));
				$session->sendDataPacket($packet);
			}
		}
	}

	public function onPlayerAdded(Player $p) : void{
		$this->sendDataPacket(PlayerListPacket::create([$this->playerListEntry($p)]));
	}

	public function onPlayerRemoved(Player $p) : void{
		if($p !== $this->player){
			$this->sendDataPacket(PlayerListPacket::create([PlayerListEntry::createRemovalEntry($p->getUniqueId())]));
		}
	}

	public function onTitle(string $title) : void{
		$this->sendDataPacket(SetTitlePacket::title($title));
	}

	public function onSubTitle(string $subtitle) : void{
		$this->sendDataPacket(SetTitlePacket::subtitle($subtitle));
	}

	public function onActionBar(string $actionBar) : void{
		$this->sendDataPacket(SetTitlePacket::actionBarMessage($actionBar));
	}

	public function onClearTitle() : void{
		$this->sendDataPacket(SetTitlePacket::clearTitle());
	}

	public function onResetTitleOptions() : void{
		$this->sendDataPacket(SetTitlePacket::resetTitleOptions());
	}

	public function onTitleDuration(int $fadeIn, int $stay, int $fadeOut) : void{
		$this->sendDataPacket(SetTitlePacket::setAnimationTimes($fadeIn, $stay, $fadeOut));
	}

	public function onToastNotification(string $title, string $body) : void{
		$this->sendDataPacket(ToastRequestPacket::create($title, $body));
	}

	public function onOpenSignEditor(Vector3 $signPosition, bool $frontSide) : void{
		$this->sendDataPacket(OpenSignPacket::create(BlockPosition::fromVector3($signPosition), $frontSide));
	}

	public function onItemCooldownChanged(Item $item, int $ticks) : void{
		$this->sendDataPacket(PlayerStartItemCooldownPacket::create(
			GlobalItemDataHandlers::getSerializer()->serializeType($item)->getName(),
			$ticks
		));
	}

	public function tick() : void{
		$this->attackFeedbackFlushed = $this->victimFeedbackFlushed = false;
		if(!$this->isConnected()){
			$this->dispose();
			return;
		}

		$this->getPulseNetwork();
		if($this->info === null){
			if(time() >= $this->connectTime + 10){
				$this->disconnectWithError(KnownTranslationFactory::quark_disconnect_error_loginTimeout());
			}

			return;
		}
		if($this->spawnDeadline !== PHP_INT_MAX && time() >= $this->spawnDeadline){
			$this->disconnectWithError(KnownTranslationFactory::quark_disconnect_error_loginTimeout());
			return;
		}

		if($this->player !== null){
			$this->player->doChunkRequests();
			$this->expireDimensionChange();
			$this->synchronizePlayerAttributes();
			if($this->commandSyncPending){
				$this->syncAvailableCommands();
			}
		}
		if($this->nextStackPingTick !== null && $this->handler instanceof InGamePacketHandler){
			$tick = $this->server->getTick();
			if($tick >= $this->nextStackPingTick){
				$this->sendStackPingProbe($tick);
			}
		}

		$playerNetworkSendInventorySyncScope = PulseZones::$playerNetworkSendInventorySync->start();
		try{
			$this->invManager?->flushPendingUpdates();
		}finally{
			PulseZones::$playerNetworkSendInventorySync->stop($playerNetworkSendInventorySyncScope);
		}

		$this->flushGamePacketQueue();
	}
}
