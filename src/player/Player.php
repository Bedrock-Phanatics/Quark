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

namespace quark\player;

use DateTimeImmutable;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\network\mcpe\protocol\AnimatePacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\PlayerMetadataFlags;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseCause;
use pocketmine\utils\Limits;
use quark\block\BaseSign;
use quark\block\Bed;
use quark\block\BlockTypeTags;
use quark\block\RespawnAnchor;
use quark\block\UnknownBlock;
use quark\block\VanillaBlocks;
use quark\camera\CameraController;
use quark\command\CommandSender;
use quark\crafting\CraftingGrid;
use quark\data\java\GameModeIdMap;
use quark\entity\animation\Animation;
use quark\entity\animation\ArmSwingAnimation;
use quark\entity\animation\ConsumingItemAnimation;
use quark\entity\animation\CriticalHitAnimation;
use quark\entity\animation\MagicHitAnimation;
use quark\entity\Attribute;
use quark\entity\effect\VanillaEffects;
use quark\entity\Entity;
use quark\entity\Human;
use quark\entity\Living;
use quark\entity\Location;
use quark\entity\NeverSavedWithChunkEntity;
use quark\entity\object\ItemEntity;
use quark\entity\projectile\Arrow;
use quark\entity\Skin;
use quark\event\entity\EntityDamageByEntityEvent;
use quark\event\entity\EntityDamageEvent;
use quark\event\entity\EntityExhaustEvent;
use quark\event\entity\EntityExtinguishEvent;
use quark\event\inventory\InventoryCloseEvent;
use quark\event\inventory\InventoryOpenEvent;
use quark\event\player\PlayerBedEnterEvent;
use quark\event\player\PlayerBedLeaveEvent;
use quark\event\player\PlayerBlockPickEvent;
use quark\event\player\PlayerChangeSkinEvent;
use quark\event\player\PlayerChatEvent;
use quark\event\player\PlayerDeathEvent;
use quark\event\player\PlayerDisplayNameChangeEvent;
use quark\event\player\PlayerDropItemEvent;
use quark\event\player\PlayerEmoteEvent;
use quark\event\player\PlayerEntityInteractEvent;
use quark\event\player\PlayerEntityPickEvent;
use quark\event\player\PlayerGameModeChangeEvent;
use quark\event\player\PlayerInteractEvent;
use quark\event\player\PlayerItemConsumeEvent;
use quark\event\player\PlayerItemHeldEvent;
use quark\event\player\PlayerItemUseEvent;
use quark\event\player\PlayerJoinEvent;
use quark\event\player\PlayerJumpEvent;
use quark\event\player\PlayerKickEvent;
use quark\event\player\PlayerMissSwingEvent;
use quark\event\player\PlayerMoveEvent;
use quark\event\player\PlayerPostChunkSendEvent;
use quark\event\player\PlayerQuitEvent;
use quark\event\player\PlayerRespawnEvent;
use quark\event\player\PlayerToggleFlightEvent;
use quark\event\player\PlayerToggleGlideEvent;
use quark\event\player\PlayerToggleSneakEvent;
use quark\event\player\PlayerToggleSprintEvent;
use quark\event\player\PlayerToggleSwimEvent;
use quark\event\player\PlayerTransferEvent;
use quark\event\player\PlayerViewDistanceChangeEvent;
use quark\form\Form;
use quark\form\FormValidationException;
use quark\inventory\CallbackInventoryListener;
use quark\inventory\CombinedInventoryProxy;
use quark\inventory\CreativeInventory;
use quark\inventory\Inventory;
use quark\inventory\SimpleInventory;
use quark\inventory\transaction\action\DropItemAction;
use quark\inventory\transaction\InventoryTransaction;
use quark\inventory\transaction\TransactionBuilder;
use quark\inventory\transaction\TransactionCancelledException;
use quark\inventory\transaction\TransactionValidationException;
use quark\inventory\VirtualInventoryWindow;
use quark\item\ConsumableItem;
use quark\item\Durable;
use quark\item\enchantment\EnchantmentInstance;
use quark\item\enchantment\KnockbackEnchantment;
use quark\item\enchantment\MeleeWeaponEnchantment;
use quark\item\Item;
use quark\item\ItemUseResult;
use quark\item\Releasable;
use quark\lang\KnownTranslationFactory;
use quark\lang\Language;
use quark\lang\Translatable;
use quark\math\collision\CollisionDataException;
use quark\math\Vector3;
use quark\network\mcpe\CombatTrace;
use quark\network\mcpe\NetworkSession;
use quark\npcdialogue\NpcDialogueSession;
use quark\permission\DefaultPermissionNames;
use quark\permission\DefaultPermissions;
use quark\permission\PermissibleBase;
use quark\permission\PermissibleDelegateTrait;
use quark\player\chat\StandardChatFormatter;
use quark\pulse\internal\PulseZones;
use quark\scoreboard\Scoreboard;
use quark\Server;
use quark\ServerProperties;
use quark\utils\AssumptionFailedError;
use quark\utils\TextFormat;
use quark\utils\Utils;
use quark\world\ChunkListener;
use quark\world\ChunkListenerNoOpTrait;
use quark\world\ChunkLoader;
use quark\world\ChunkTicker;
use quark\world\format\Chunk;
use quark\world\Position;
use quark\world\sound\EntityAttackNoDamageSound;
use quark\world\sound\EntityAttackSound;
use quark\world\sound\FireExtinguishSound;
use quark\world\sound\ItemBreakSound;
use quark\world\sound\RespawnAnchorDepleteSound;
use quark\world\sound\Sound;
use quark\world\World;
use quark\YmlServerProperties;
use Ramsey\Uuid\UuidInterface;
use Vow\CancelledException;
use Vow\Promise;
use function abs;
use function array_filter;
use function array_intersect_key;
use function array_shift;
use function assert;
use function count;
use function explode;
use function floor;
use function get_class;
use function max;
use function mb_strlen;
use function microtime;
use function min;
use function preg_match;
use function spl_object_id;
use function sqrt;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use const M_PI;
use const M_SQRT3;
use const PHP_INT_MAX;

/**
 * Main class that handles networking, recovery, and packet sending to the server part
 */
class Player extends Human implements CommandSender, ChunkListener, IPlayer, NeverSavedWithChunkEntity{
	use PermissibleDelegateTrait;

	private ?CameraController $camera = null;

	private const MOVES_PER_TICK = 2;
	private const MOVE_BACKLOG_SIZE = 100 * self::MOVES_PER_TICK; //100 ticks backlog (5 seconds)

	/** Max length of a chat message (UTF-8 codepoints, not bytes) */
	private const MAX_CHAT_CHAR_LENGTH = 512;
	/**
	 * Max length of a chat message in bytes. This is a theoretical maximum (if every character was 4 bytes).
	 * Since mb_strlen() is O(n), it gets very slow with large messages. Checking byte length with strlen() is O(1) and
	 * is a useful heuristic to filter out oversized messages.
	 */
	private const MAX_CHAT_BYTE_LENGTH = self::MAX_CHAT_CHAR_LENGTH * 4;
	public const MAX_REACH_DISTANCE_CREATIVE = 13;
	public const MAX_REACH_DISTANCE_SURVIVAL = 7;
	private const MAX_REACH_DISTANCE_ENTITY_INTERACTION = 8;
	private const RELEASED_CHUNK_UNLOAD_DELAY = 5.0;

	public const DEFAULT_FLIGHT_SPEED_MULTIPLIER = 0.05;

	public const TAG_FIRST_PLAYED = "firstPlayed"; //TAG_Long
	public const TAG_LAST_PLAYED = "lastPlayed"; //TAG_Long
	private const TAG_GAME_MODE = "playerGameType"; //TAG_Int
	private const TAG_SPAWN_WORLD = "SpawnLevel"; //TAG_String
	private const TAG_SPAWN_X = "SpawnX"; //TAG_Int
	private const TAG_SPAWN_Y = "SpawnY"; //TAG_Int
	private const TAG_SPAWN_Z = "SpawnZ"; //TAG_Int
	private const TAG_DEATH_WORLD = "DeathLevel"; //TAG_String
	private const TAG_DEATH_X = "DeathPositionX"; //TAG_Int
	private const TAG_DEATH_Y = "DeathPositionY"; //TAG_Int
	private const TAG_DEATH_Z = "DeathPositionZ"; //TAG_Int
	public const TAG_LEVEL = "Level"; //TAG_String
	public const TAG_LAST_KNOWN_XUID = "LastKnownXUID"; //TAG_String

	/**
	 * Validates the given username.
	 */
	public static function isValidUserName(?string $name) : bool{
		if($name === null){
			return false;
		}

		$lname = strtolower($name);
		$len = strlen($name);
		return $lname !== "rcon" && $lname !== "console" && $len >= 1 && $len <= 16 && preg_match("/[^A-Za-z0-9_ ]/", $name) === 0;
	}

	protected ?NetworkSession $networkSession;

	public bool $spawned = false;

	protected string $username;
	protected string $displayName;
	protected string $xuid = "";
	protected bool $authenticated;
	protected PlayerInfo $playerInfo;

	protected ?InventoryWindow $currentWindow = null;
	private bool $evacuatingInventories = false;
	private bool $closingInventoryForTeleport = false;
	private CallbackInventoryListener $itemHeldListener;
	/**
	 * @var PlayerInventoryWindow[]
	 * @phpstan-var array<string, PlayerInventoryWindow>
	 */
	protected array $permanentWindows = [];
	protected Inventory $cursorInventory;
	protected CraftingGrid $craftingGrid;
	protected CreativeInventory $creativeInventory;

	protected int $messageCounter = 2;

	protected int $firstPlayed;
	protected int $lastPlayed;
	protected GameMode $gamemode;

	/**
	 * @var UsedChunkStatus[] chunkHash => status
	 * @phpstan-var array<int, UsedChunkStatus>
	 */
	protected array $usedChunks = [];
	/** @phpstan-var array<int, int> */
	private array $activeChunkRequests = [];
	private int $nextChunkRequestId = 0;
	/**
	 * @var true[] chunkHash => dummy
	 * @phpstan-var array<int, true>
	 */
	protected array $loadQueue = [];
	protected int $nextChunkOrderRun = 5;

	/** @var true[] */
	private array $tickingChunks = [];
	/** @phpstan-var array<int, true> ticking area plus a ring so its edge chunks stay tickable */
	private array $keptChunks = [];
	/** @phpstan-var array<int, true> */
	private array $releasedChunks = [];
	/** @phpstan-var array<int, true> */
	private array $chunkReloadQueue = [];
	private bool $releaseViewOnlyChunks;
	private bool $releasingChunks = false;

	/** The distance the client or a plugin asked for, before the server and world limits are applied. */
	protected int $requestedViewDistance = -1;
	protected int $viewDistance = -1;
	protected int $spawnThreshold;
	protected int $spawnChunkLoadCount = 0;
	/** @var array<int, true> */
	private array $pendingSpawnChunks = [];
	protected int $chunksPerTick;
	protected ChunkSelector $chunkSelector;
	protected ChunkLoader $chunkLoader;
	protected ChunkTicker $chunkTicker;

	/** @var bool[] map: raw UUID (string) => bool */
	protected array $hiddenPlayers = [];

	protected float $moveRateLimit = 10 * self::MOVES_PER_TICK;
	private bool $lastMovementAccepted = true;
	protected ?float $lastMovementProcess = null;

	protected int $inAirTicks = 0;

	protected float $stepHeight = 0.6;

	protected ?Vector3 $sleeping = null;
	private ?Position $spawnPosition = null;

	private bool $respawnLocked = false;

	private ?Position $deathPosition = null;

	//TODO: Abilities
	protected bool $autoJump = true;
	protected bool $allowFlight = false;
	protected bool $blockCollision = true;
	protected bool $flying = false;
	protected bool $sneakPressed = false;

	protected float $flightSpeedMultiplier = self::DEFAULT_FLIGHT_SPEED_MULTIPLIER;

	/** @phpstan-var positive-int|null  */
	protected ?int $lineHeight = null;
	protected string $locale = "en_US";

	protected int $startAction = -1;

	/**
	 * @phpstan-var array<int|string, int>
	 * @var int[] stateId|cooldownTag => ticks map
	 */
	protected array $usedItemsCooldown = [];

	private int $lastEmoteTick = 0;

	protected int $formIdCounter = 0;
	/** @var Form[] */
	protected array $forms = [];
	private ?Scoreboard $scoreboard = null;

	protected \Logger $logger;

	protected ?SurvivalBlockBreakHandler $blockBreakHandler = null;

	public function __construct(Server $server, NetworkSession $session, PlayerInfo $playerInfo, bool $authenticated, Location $spawnLocation, ?CompoundTag $namedtag){
		$username = TextFormat::clean($playerInfo->getUsername());
		$this->logger = new \quark\log\SourceLogger($server->getLogger(), "Player: $username");

		$this->server = $server;
		$this->networkSession = $session;
		$this->playerInfo = $playerInfo;
		$this->authenticated = $authenticated;

		$this->username = $username;
		$this->displayName = $this->username;
		$this->locale = $this->playerInfo->getLocale();

		$this->uuid = $this->playerInfo->getUuid();
		$this->xuid = $this->playerInfo instanceof XboxLivePlayerInfo ? $this->playerInfo->getXuid() : "";

		$this->creativeInventory = CreativeInventory::getInstance();

		$rootPermissions = [DefaultPermissions::ROOT_USER => true];
		if($this->server->isOp($this->username)){
			$rootPermissions[DefaultPermissions::ROOT_OPERATOR] = true;
		}
		$this->perm = new PermissibleBase($rootPermissions);
		$this->chunksPerTick = $this->server->getConfigGroup()->getPropertyInt(YmlServerProperties::CHUNKS_SEND_PER_TICK, 4);
		$this->spawnThreshold = (int) (($this->server->getConfigGroup()->getPropertyInt(YmlServerProperties::CHUNKS_SPAWN_RADIUS, 4) ** 2) * M_PI);
		$this->releaseViewOnlyChunks = $this->server->getConfigGroup()->getPropertyBool(YmlServerProperties::CHUNKS_UNLOAD_VIEW_ONLY_CHUNKS, true);
		$this->chunkSelector = new ChunkSelector();

		$this->chunkLoader = new ChunkLoader();
		$this->chunkTicker = new ChunkTicker();
		$world = $spawnLocation->getWorld();
		//load the spawn chunk so we can see the terrain
		$xSpawnChunk = $spawnLocation->getFloorX() >> Chunk::COORD_BIT_SIZE;
		$zSpawnChunk = $spawnLocation->getFloorZ() >> Chunk::COORD_BIT_SIZE;
		$world->registerChunkLoader($this->chunkLoader, $xSpawnChunk, $zSpawnChunk, true);
		$world->registerChunkListener($this, $xSpawnChunk, $zSpawnChunk);
		$this->usedChunks[World::chunkHash($xSpawnChunk, $zSpawnChunk)] = UsedChunkStatus::NEEDED;

		parent::__construct($spawnLocation, $this->playerInfo->getSkin(), $namedtag);
	}

	protected function initHumanData(CompoundTag $nbt) : void{
		$this->setNameTag($this->username);
	}

	private function callDummyItemHeldEvent() : void{
		$slot = $this->hotbar->getSelectedIndex();

		$event = new PlayerItemHeldEvent($this, $this->inventory->getItem($slot), $slot);
		$event->call();
		//TODO: this event is actually cancellable, but cancelling it here has no meaningful result, so we
		//just ignore it. We fire this only because the content of the held slot changed, not because the
		//held slot index changed. We can't prevent that from here, and nor would it be sensible to.
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->addDefaultWindows();

		$this->itemHeldListener = new CallbackInventoryListener(
			function(Inventory $unused, int $slot) : void{
				if($slot === $this->hotbar->getSelectedIndex()){
					$this->setUsingItem(false);

					$this->callDummyItemHeldEvent();
				}
			},
			function() : void{
				$this->setUsingItem(false);
				$this->callDummyItemHeldEvent();
			}
		);
		$this->inventory->getListeners()->add($this->itemHeldListener);

		$this->firstPlayed = $nbt->getLong(self::TAG_FIRST_PLAYED, $now = (int) (microtime(true) * 1000));
		$this->lastPlayed = $nbt->getLong(self::TAG_LAST_PLAYED, $now);

		if(!$this->server->getForceGamemode() && ($gameModeTag = $nbt->getTag(self::TAG_GAME_MODE)) instanceof IntTag){
			$this->internalSetGameMode(GameModeIdMap::getInstance()->fromId($gameModeTag->getValue()) ?? GameMode::SURVIVAL); //TODO: bad hack here to avoid crashes on corrupted data
		}else{
			$this->internalSetGameMode($this->server->getGamemode());
		}

		$this->keepMovement = true;

		$this->setNameTagVisible();
		$this->setNameTagAlwaysVisible();
		$this->setCanClimb();

		if(($world = $this->server->getWorldManager()->getWorldByName($nbt->getString(self::TAG_SPAWN_WORLD, ""))) instanceof World){
			$this->spawnPosition = new Position($nbt->getInt(self::TAG_SPAWN_X), $nbt->getInt(self::TAG_SPAWN_Y), $nbt->getInt(self::TAG_SPAWN_Z), $world);
		}
		if(($world = $this->server->getWorldManager()->getWorldByName($nbt->getString(self::TAG_DEATH_WORLD, ""))) instanceof World){
			$this->deathPosition = new Position($nbt->getInt(self::TAG_DEATH_X), $nbt->getInt(self::TAG_DEATH_Y), $nbt->getInt(self::TAG_DEATH_Z), $world);
		}
	}

	public function getLeaveMessage() : Translatable|string{
		if($this->spawned){
			return KnownTranslationFactory::multiplayer_player_left($this->getDisplayName())->prefix(TextFormat::YELLOW);
		}

		return "";
	}

	public function isAuthenticated() : bool{
		return $this->authenticated;
	}

	/**
	 * Returns an object containing information about the player, such as their username, skin, and misc extra
	 * client-specific data.
	 */
	public function getPlayerInfo() : PlayerInfo{ return $this->playerInfo; }

	/**
	 * If the player is logged into Xbox Live, returns their Xbox user ID (XUID) as a string. Returns an empty string if
	 * the player is not logged into Xbox Live.
	 */
	public function getXuid() : string{
		return $this->xuid;
	}

	/**
	 * Returns the player's UUID. This should be the preferred method to identify a player.
	 * It does not change if the player changes their username.
	 *
	 * All players will have a UUID, regardless of whether they are logged into Xbox Live or not. However, note that
	 * non-XBL players can fake their UUIDs.
	 */
	public function getUniqueId() : UuidInterface{
		return parent::getUniqueId();
	}

	public function getFirstPlayed() : DateTimeImmutable{
		return DateTimeImmutable::createFromTimestamp($this->firstPlayed / 1000);
	}

	public function getLastPlayed() : DateTimeImmutable{
		return DateTimeImmutable::createFromTimestamp($this->lastPlayed / 1000);
	}

	public function hasPlayedBefore() : bool{
		return $this->lastPlayed - $this->firstPlayed > 1; // microtime(true) - microtime(true) may have less than one millisecond difference
	}

	/**
	 * Sets whether the player is allowed to toggle flight mode.
	 *
	 * If set to false, the player will be locked in its current flight mode (flying/not flying), and attempts by the
	 * player to enter or exit flight mode will be prevented.
	 *
	 * Note: Setting this to false DOES NOT change whether the player is currently flying. Use
	 * {@link Player::setFlying()} for that purpose.
	 */
	public function setAllowFlight(bool $value) : void{
		if($this->allowFlight !== $value){
			$this->allowFlight = $value;
			$this->getNetworkSession()->syncAbilities($this);
		}
	}

	/**
	 * Returns whether the player is allowed to toggle its flight state.
	 *
	 * If false, the player is locked in its current flight mode (flying/not flying), and attempts by the player to
	 * enter or exit flight mode will be prevented.
	 */
	public function getAllowFlight() : bool{
		return $this->allowFlight;
	}

	/**
	 * Sets whether the player's movement may be obstructed by blocks with collision boxes.
	 * If set to false, the player can move through any block unobstructed.
	 *
	 * Note: Enabling flight mode in conjunction with this is recommended. A non-flying player will simply fall through
	 * the ground into the void.
	 * @see Player::setFlying()
	 */
	public function setHasBlockCollision(bool $value) : void{
		if($this->blockCollision !== $value){
			$this->blockCollision = $value;
			$this->getNetworkSession()->syncAbilities($this);
		}
	}

	/**
	 * Returns whether blocks may obstruct the player's movement.
	 * If false, the player can move through any block unobstructed.
	 */
	public function hasBlockCollision() : bool{
		return $this->blockCollision;
	}

	public function setFlying(bool $value) : void{
		if($this->flying !== $value){
			$this->flying = $value;
			$this->resetFallDistance();
			$this->getNetworkSession()->syncAbilities($this);
		}
	}

	public function isFlying() : bool{
		return $this->flying;
	}

	/**
	 * Sets the player's flight speed multiplier.
	 *
	 * Normal flying speed in blocks-per-tick is (multiplier * 10) blocks per tick.
	 * When sprint-flying, this is doubled to 20.
	 *
	 * If set to zero, the player will not be able to move in the xz plane when flying.
	 * Negative values will invert the controls.
	 *
	 * Note: Movement speed attribute does not influence flight speed.
	 *
	 * @see Player::DEFAULT_FLIGHT_SPEED_MULTIPLIER
	 */
	public function setFlightSpeedMultiplier(float $flightSpeedMultiplier) : void{
		if($this->flightSpeedMultiplier !== $flightSpeedMultiplier){
			$this->flightSpeedMultiplier = $flightSpeedMultiplier;
			$this->getNetworkSession()->syncAbilities($this);
		}
	}

	/**
	 * Returns the player's flight speed multiplier.
	 *
	 * Normal flying speed in blocks-per-tick is (multiplier * 10) blocks per tick.
	 * When sprint-flying, this is doubled to 20.
	 *
	 * If set to zero, the player will not be able to move in the xz plane when flying.
	 * Negative values will invert the controls.
	 *
	 * @see Player::DEFAULT_FLIGHT_SPEED_MULTIPLIER
	 */
	public function getFlightSpeedMultiplier() : float{
		return $this->flightSpeedMultiplier;
	}

	public function setAutoJump(bool $value) : void{
		if($this->autoJump !== $value){
			$this->autoJump = $value;
			$this->getNetworkSession()->syncAdventureSettings();
		}
	}

	public function hasAutoJump() : bool{
		return $this->autoJump;
	}

	public function spawnTo(Player $player) : void{
		if($this->isAlive() && $player->isAlive() && $player->canSee($this) && !$this->isSpectator()){
			parent::spawnTo($player);
		}
	}

	public function getServer() : Server{
		return $this->server;
	}

	public function getScreenLineHeight() : int{
		return $this->lineHeight ?? 7;
	}

	public function setScreenLineHeight(?int $height) : void{
		if($height !== null && $height < 1){
			throw new \InvalidArgumentException("Line height must be at least 1");
		}
		$this->lineHeight = $height;
	}

	public function canSee(Player $player) : bool{
		return !isset($this->hiddenPlayers[$player->getUniqueId()->getBytes()]);
	}

	public function hidePlayer(Player $player) : void{
		if($player === $this){
			return;
		}
		$this->hiddenPlayers[$player->getUniqueId()->getBytes()] = true;
		$player->despawnFrom($this);
	}

	public function showPlayer(Player $player) : void{
		if($player === $this){
			return;
		}
		unset($this->hiddenPlayers[$player->getUniqueId()->getBytes()]);
		if($player->isOnline()){
			$player->spawnTo($this);
		}
	}

	public function canCollideWith(Entity $entity) : bool{
		return false;
	}

	public function canBeCollidedWith() : bool{
		return !$this->isSpectator() && parent::canBeCollidedWith();
	}

	public function resetFallDistance() : void{
		parent::resetFallDistance();
		$this->inAirTicks = 0;
	}

	/**
	 * Returns the view distance in effect for this player, or -1 before the client has requested one. This is the
	 * requested distance reduced by the server, world and memory limits.
	 */
	public function getViewDistance() : int{
		return $this->viewDistance;
	}

	/**
	 * Returns the view distance the client or a plugin last asked for, or -1 if none yet.
	 */
	public function getRequestedViewDistance() : int{
		return $this->requestedViewDistance;
	}

	/**
	 * Sets the view distance the player wants. The effective distance is capped by the server maximum, the maximum of
	 * the world the player is in, and any low-memory limit. The request is remembered, so entering a world with a
	 * higher limit later restores it.
	 */
	public function setViewDistance(int $distance) : void{
		$requested = max(0, $distance);
		$changedRequest = $requested !== $this->requestedViewDistance;
		$this->requestedViewDistance = $requested;
		if($this->updateViewDistance()){
			$this->nextChunkOrderRun = 0;
		}elseif($changedRequest){
			//the client waits for an answer to every new request, even when the effective distance stays the same
			$this->getNetworkSession()->syncViewAreaRadius($this->viewDistance);
		}
	}

	/** Applies player-specific limits without losing the client request when changing worlds. */
	protected function limitViewDistance(int $distance) : int{
		return $distance;
	}

	/**
	 * Recomputes the effective view distance and tells the client when it changed.
	 *
	 * @return bool whether the effective distance changed
	 */
	private function updateViewDistance() : bool{
		if($this->requestedViewDistance === -1){
			return false;
		}
		$newViewDistance = $this->server->getAllowedViewDistance($this->limitViewDistance($this->requestedViewDistance), $this->getWorld());
		if($newViewDistance === $this->viewDistance){
			return false;
		}

		$oldViewDistance = $this->viewDistance;
		$this->viewDistance = $newViewDistance;
		$this->spawnThreshold = (int) (min($newViewDistance, $this->server->getConfigGroup()->getPropertyInt(YmlServerProperties::CHUNKS_SPAWN_RADIUS, 4)) ** 2 * M_PI);
		$this->getNetworkSession()->syncViewAreaRadius($newViewDistance);
		$this->logger->debug("Setting view distance to $newViewDistance (requested $this->requestedViewDistance)");

		//last, so a handler that changes the distance again isn't overwritten by this update
		(new PlayerViewDistanceChangeEvent($this, $oldViewDistance, $newViewDistance))->call();
		return true;
	}

	public function isOnline() : bool{
		return $this->isConnected();
	}

	public function isConnected() : bool{
		return $this->networkSession !== null && $this->networkSession->isConnected();
	}

	public function getNetworkSession() : NetworkSession{
		if($this->networkSession === null){
			throw new \LogicException("Player is not connected");
		}
		return $this->networkSession;
	}

	public function getCamera() : CameraController{
		return $this->camera ??= new CameraController($this, $this->server->getCameraPresets(), $this->server->getCameraAimAssist());
	}

	public function getScoreboard() : Scoreboard{
		return $this->scoreboard ??= new Scoreboard($this);
	}

	/** @internal */
	public function getCameraIfCreated() : ?CameraController{
		return $this->camera;
	}

	/**
	 * Gets the username
	 */
	public function getName() : string{
		return $this->username;
	}

	/**
	 * Returns the "friendly" display name of this player to use in the chat.
	 */
	public function getDisplayName() : string{
		return $this->displayName;
	}

	public function setDisplayName(string $name) : void{
		$ev = new PlayerDisplayNameChangeEvent($this, $this->displayName, $name);
		$ev->call();

		$this->displayName = $ev->getNewName();
	}

	public function canBeRenamed() : bool{
		return false;
	}

	/**
	 * Returns the player's locale, e.g. en_US.
	 */
	public function getLocale() : string{
		return $this->locale;
	}

	public function getLanguage() : Language{
		return $this->server->getLanguage();
	}

	/**
	 * Called when a player changes their skin.
	 * Plugin developers should not use this, use setSkin() and sendSkin() instead.
	 */
	public function changeSkin(Skin $skin, string $newSkinName, string $oldSkinName) : bool{
		$ev = new PlayerChangeSkinEvent($this, $this->getSkin(), $skin);
		$ev->call();

		if($ev->isCancelled()){
			$this->sendSkin([$this]);
			return true;
		}

		$this->setSkin($ev->getNewSkin());
		$this->sendSkin($this->server->getOnlinePlayers());
		return true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * If null is given, will additionally send the skin to the player itself as well as its viewers.
	 */
	public function sendSkin(?array $targets = null) : void{
		parent::sendSkin($targets ?? $this->server->getOnlinePlayers());
	}

	/**
	 * Returns whether the player is currently using an item (right-click and hold).
	 */
	public function isUsingItem() : bool{
		return $this->startAction > -1;
	}

	public function setUsingItem(bool $value) : void{
		$this->startAction = $value ? $this->server->getTick() : -1;
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns how long the player has been using their currently-held item for. Used for determining arrow shoot force
	 * for bows.
	 */
	public function getItemUseDuration() : int{
		return $this->startAction === -1 ? -1 : ($this->server->getTick() - $this->startAction);
	}

	/**
	 * Returns the server tick on which the player's cooldown period expires for the given item.
	 */
	public function getItemCooldownExpiry(Item $item) : int{
		$this->checkItemCooldowns();
		return $this->usedItemsCooldown[$item->getCooldownTag() ?? $item->getStateId()] ?? 0;
	}

	/**
	 * Returns whether the player has a cooldown period left before it can use the given item again.
	 */
	public function hasItemCooldown(Item $item) : bool{
		$this->checkItemCooldowns();
		return isset($this->usedItemsCooldown[$item->getCooldownTag() ?? $item->getStateId()]);
	}

	/**
	 * Resets the player's cooldown time for the given item back to the maximum.
	 */
	public function resetItemCooldown(Item $item, ?int $ticks = null) : void{
		$ticks = $ticks ?? $item->getCooldownTicks();
		if($ticks > 0){
			$this->usedItemsCooldown[$item->getCooldownTag() ?? $item->getStateId()] = $this->server->getTick() + $ticks;
			$this->getNetworkSession()->onItemCooldownChanged($item, min($ticks, Limits::INT32_MAX));
		}
	}

	/**
	 * Removes the player's cooldown time for the given item.
	 */
	public function removeItemCooldown(Item $item) : void{
		if($this->hasItemCooldown($item)){
			unset($this->usedItemsCooldown[$item->getCooldownTag() ?? $item->getStateId()]);
			$this->getNetworkSession()->onItemCooldownChanged($item, 0);
		}
	}

	protected function checkItemCooldowns() : void{
		$serverTick = $this->server->getTick();
		foreach($this->usedItemsCooldown as $itemId => $cooldownUntil){
			if($cooldownUntil <= $serverTick){
				unset($this->usedItemsCooldown[$itemId]);
			}
		}
	}

	protected function setPosition(Vector3 $pos) : bool{
		$oldWorld = $this->location->isValid() ? $this->location->getWorld() : null;
		if(parent::setPosition($pos)){
			$newWorld = $this->getWorld();
			if($oldWorld !== $newWorld){
				$location = $this->location;
				$this->nextChunkOrderRun = 0;
				$this->spawnChunkLoadCount = 0;
				$this->pendingSpawnChunks = [];
				if($oldWorld !== null){
					$this->unloadAllChunks($oldWorld);
				}
				if(!$this->isConnected() || $this->location !== $location){
					return false;
				}
				$this->camera?->resetForContext();
				if($this->location === $location && $this->isConnected()){
					$this->getNetworkSession()->onEnterWorld();
					$this->updateViewDistance();
				}
			}

			return true;
		}

		return false;
	}

	private function unloadAllChunks(World $world) : void{
		$chunks = $this->usedChunks;
		$this->usedChunks = [];
		$this->activeChunkRequests = [];
		$this->loadQueue = [];
		$this->tickingChunks = [];
		$this->keptChunks = [];
		$this->releasedChunks = [];
		$this->chunkReloadQueue = [];
		if($chunks === []){
			return;
		}
		$loader = $this->chunkLoader;
		$this->chunkLoader = new ChunkLoader();
		foreach($chunks as $hash => $_){
			World::getXZ($hash, $x, $z);
			$this->getNetworkSession()->stopUsingChunk($x, $z);
			$world->unregisterChunkListener($this, $x, $z);
			$world->unregisterTickingChunk($this->chunkTicker, $x, $z);
		}
		foreach($chunks as $hash => $_){
			World::getXZ($hash, $x, $z);
			$world->unregisterChunkLoader($loader, $x, $z);
			$this->despawnChunkEntities($world, $x, $z);
		}
	}

	/**
	 * @internal Called by the network session after telling the client to change dimension, which drops every chunk
	 * and entity it had.
	 */
	public function onClientDimensionChange() : void{
		if($this->currentWindow instanceof VirtualInventoryWindow){
			$this->removeCurrentWindow();
		}
		$this->nextChunkOrderRun = 0;
		$this->spawnChunkLoadCount = 0;
		$this->pendingSpawnChunks = [];
		$this->unloadAllChunks($this->getWorld());
	}

	protected function unloadChunk(int $x, int $z, ?World $world = null) : void{
		$world = $world ?? $this->getWorld();
		$index = World::chunkHash($x, $z);
		$wasUsed = isset($this->usedChunks[$index]);
		if($wasUsed){
			$this->getNetworkSession()->stopUsingChunk($x, $z);
			unset($this->usedChunks[$index], $this->activeChunkRequests[$index]);
		}
		$world->unregisterChunkListener($this, $x, $z);
		unset($this->loadQueue[$index]);
		$world->unregisterTickingChunk($this->chunkTicker, $x, $z);
		unset($this->tickingChunks[$index], $this->keptChunks[$index], $this->releasedChunks[$index], $this->chunkReloadQueue[$index]);
		$world->unregisterChunkLoader($this->chunkLoader, $x, $z);
		if($wasUsed){
			$this->despawnChunkEntities($world, $x, $z);
		}
	}

	private function despawnChunkEntities(World $world, int $x, int $z) : void{
		foreach($world->getChunkEntities($x, $z) as $entity){
			if($entity !== $this){
				$entity->despawnFrom($this);
			}
		}
	}

	protected function spawnEntitiesOnAllChunks() : void{
		$world = $this->getWorld();
		foreach($this->usedChunks as $chunkHash => $status){
			if(!$this->isConnected() || $this->getWorld() !== $world){
				break;
			}
			if($status === UsedChunkStatus::SENT){
				World::getXZ($chunkHash, $chunkX, $chunkZ);
				if(isset($this->releasedChunks[$chunkHash])){
					$this->spawnEntitiesOnReleasedChunk($chunkX, $chunkZ);
				}else{
					$this->spawnEntitiesOnChunk($chunkX, $chunkZ);
				}
			}
		}
	}

	private function spawnEntitiesOnReleasedChunk(int $chunkX, int $chunkZ) : void{
		$world = $this->getWorld();
		$all = $world->isChunkInUse($chunkX, $chunkZ);
		foreach($world->getChunkEntities($chunkX, $chunkZ) as $entity){
			if($entity !== $this && !$entity->isFlaggedForDespawn() && ($all || !$entity->canSaveWithChunk())){
				$entity->spawnTo($this);
			}
		}
	}

	protected function spawnEntitiesOnChunk(int $chunkX, int $chunkZ) : void{
		foreach($this->getWorld()->getChunkEntities($chunkX, $chunkZ) as $entity){
			if($entity !== $this && !$entity->isFlaggedForDespawn()){
				$entity->spawnTo($this);
			}
		}
	}

	/**
	 * Requests chunks from the world to be sent, up to a set limit every tick. This operates on the results of the most recent chunk
	 * order.
	 */
	protected function requestChunks() : void{
		if(!$this->isConnected()){
			return;
		}

		$playerChunkSendScope = PulseZones::$playerChunkSend->start();
		try{
			$count = 0;
			$world = $this->getWorld();
			$session = $this->getNetworkSession();
			$limit = $this->chunksPerTick - count($this->activeChunkRequests);
			$bonus = $this->spawnThreshold + 1 - $this->chunksPerTick;
			$playerRef = \WeakReference::create($this);
			foreach($this->loadQueue as $index => $_){
				if($this->spawnChunkLoadCount !== -1 && !isset($this->pendingSpawnChunks[$index])){
					break;
				}
				if($count >= $limit && ($this->spawnChunkLoadCount === -1 ||
					$count >= $limit + $bonus || !$this->server->takeSpawnChunkBudget($bonus, $session->hasCachedChunk($world, $index)))){
					break;
				}
				World::getXZ($index, $chunkX, $chunkZ);
				++$count;
				$this->usedChunks[$index] = UsedChunkStatus::REQUESTED_GENERATION;
				$requestId = $this->activeChunkRequests[$index] = ++$this->nextChunkRequestId;
				unset($this->loadQueue[$index], $this->releasedChunks[$index], $this->chunkReloadQueue[$index]);
				$world->registerChunkLoader($this->chunkLoader, $chunkX, $chunkZ, false);
				if(($this->activeChunkRequests[$index] ?? null) !== $requestId){
					break;
				}
				$world->registerChunkListener($this, $chunkX, $chunkZ);
				if(isset($this->tickingChunks[$index])){
					$world->registerTickingChunk($this->chunkTicker, $chunkX, $chunkZ);
				}

				$world->requestChunkPopulation($chunkX, $chunkZ, $this->chunkLoader)->observe(
					static function() use ($playerRef, $chunkX, $chunkZ, $index, $requestId) : void{
						$player = $playerRef->get();
						if($player === null || !$player->isConnected() || ($player->activeChunkRequests[$index] ?? null) !== $requestId){
							return;
						}
						$player->usedChunks[$index] = UsedChunkStatus::REQUESTED_SENDING;
						$player->getNetworkSession()->startUsingChunk($chunkX, $chunkZ, fn() => $player->onChunkSent($chunkX, $chunkZ));
					},
					static function(\Throwable $error) use ($playerRef, $index, $requestId) : void{
						$player = $playerRef->get();
						if($player !== null && ($player->activeChunkRequests[$index] ?? null) === $requestId){
							$player->onChunkRequestFailure($index, $error);
						}
					}
				);
				if(!$this->isConnected() || $this->nextChunkOrderRun === 0 || $session->isTransportBackpressured()){
					break;
				}
			}
		}finally{
			PulseZones::$playerChunkSend->stop($playerChunkSendScope);
		}
	}

	/** @internal */
	public function onChunkRequestFailure(int $index, \Throwable $error) : void{
		if(!isset($this->activeChunkRequests[$index])){
			return;
		}
		unset($this->activeChunkRequests[$index]);
		if(!$error instanceof CancelledException){
			$this->getNetworkSession()->disconnectWithError("Failed to prepare world terrain");
			return;
		}
		$this->usedChunks[$index] = UsedChunkStatus::NEEDED;
		$this->nextChunkOrderRun = 0;
	}

	private function onChunkSent(int $chunkX, int $chunkZ) : void{
		$index = World::chunkHash($chunkX, $chunkZ);
		unset($this->activeChunkRequests[$index]);
		$this->usedChunks[$index] = UsedChunkStatus::SENT;
		$released = !isset($this->keptChunks[$index]) && $this->canReleaseChunks();
		if($released){
			$this->releaseChunk($index, $chunkX, $chunkZ);
		}
		if($this->spawnChunkLoadCount === -1){
			if($released){
				$this->spawnEntitiesOnReleasedChunk($chunkX, $chunkZ);
			}else{
				$this->spawnEntitiesOnChunk($chunkX, $chunkZ);
			}
		}elseif(isset($this->pendingSpawnChunks[$index])){
			unset($this->pendingSpawnChunks[$index]);
			++$this->spawnChunkLoadCount;
			$this->getNetworkSession()->onDimensionTerrainProgress();
			$this->checkTerrainReady();
		}
		(new PlayerPostChunkSendEvent($this, $chunkX, $chunkZ))->call();
	}

	private function checkTerrainReady() : void{
		if($this->spawnChunkLoadCount !== -1 && $this->pendingSpawnChunks === [] && $this->nextChunkOrderRun !== 0){
			$this->spawnChunkLoadCount = -1;
			$this->spawnEntitiesOnAllChunks();
			if($this->isConnected() && $this->spawnChunkLoadCount === -1){
				$this->getNetworkSession()->notifyTerrainReady();
			}
		}
	}

	private function recheckBroadcastPermissions() : void{
		foreach([
			DefaultPermissionNames::BROADCAST_ADMIN => Server::BROADCAST_CHANNEL_ADMINISTRATIVE,
			DefaultPermissionNames::BROADCAST_USER => Server::BROADCAST_CHANNEL_USERS
		] as $permission => $channel){
			if($this->hasPermission($permission)){
				$this->server->subscribeToBroadcastChannel($channel, $this);
			}else{
				$this->server->unsubscribeFromBroadcastChannel($channel, $this);
			}
		}
	}

	/**
	 * Called by the network system when the pre-spawn sequence is completed (e.g. after sending spawn chunks).
	 * This fires join events and broadcasts join messages to other online players.
	 */
	public function doFirstSpawn() : void{
		if($this->spawned){
			return;
		}
		$this->spawned = true;
		try{
			$this->getCamera()->synchronize();
		}catch(\Throwable $e){
			$this->spawned = false;
			throw $e;
		}
		$this->recheckBroadcastPermissions();
		$this->getPermissionRecalculationCallbacks()->add(function(array $changedPermissionsOldValues) : void{
			if(isset($changedPermissionsOldValues[Server::BROADCAST_CHANNEL_ADMINISTRATIVE]) || isset($changedPermissionsOldValues[Server::BROADCAST_CHANNEL_USERS])){
				$this->recheckBroadcastPermissions();
			}
		});

		$ev = new PlayerJoinEvent($this,
			KnownTranslationFactory::multiplayer_player_joined($this->getDisplayName())->prefix(TextFormat::YELLOW)
		);
		$ev->call();
		if($ev->getJoinMessage() !== ""){
			$this->server->broadcastMessage($ev->getJoinMessage());
		}

		$this->noDamageTicks = 60;

		$this->spawnToAll();

		if($this->getHealth() <= 0){
			$this->logger->debug("Quit while dead, forcing respawn");
			$this->actuallyRespawn();
		}
	}

	/**
	 * @param true[] $oldTickingChunks
	 * @param true[] $newTickingChunks
	 *
	 * @phpstan-param array<int, true> $oldTickingChunks
	 * @phpstan-param array<int, true> $newTickingChunks
	 */
	private function updateTickingChunkRegistrations(array $oldTickingChunks, array $newTickingChunks) : void{
		$world = $this->getWorld();
		foreach($oldTickingChunks as $hash => $_){
			if(!isset($newTickingChunks[$hash])){
				World::getXZ($hash, $tickingChunkX, $tickingChunkZ);
				$world->unregisterTickingChunk($this->chunkTicker, $tickingChunkX, $tickingChunkZ);
			}
		}
		foreach($newTickingChunks as $hash => $_){
			if(!isset($oldTickingChunks[$hash]) && !isset($this->loadQueue[$hash])){
				//we were already using this chunk, but it is now within ticking range
				World::getXZ($hash, $tickingChunkX, $tickingChunkZ);
				$world->registerTickingChunk($this->chunkTicker, $tickingChunkX, $tickingChunkZ);
			}
		}
	}

	//without autosave an unload would lose changes the client still shows
	private function canReleaseChunks() : bool{
		return $this->releaseViewOnlyChunks && $this->getWorld()->getAutoSave();
	}

	/**
	 * @phpstan-param array<int, true> $keptChunks
	 */
	private function updateKeptChunks(array $keptChunks) : void{
		$release = $this->canReleaseChunks();
		if($keptChunks === $this->keptChunks && $release === $this->releasingChunks){
			return;
		}
		$this->keptChunks = $keptChunks;
		$this->releasingChunks = $release;

		$world = $this->getWorld();
		foreach($this->usedChunks as $hash => $status){
			if($status !== UsedChunkStatus::SENT){
				continue;
			}
			$keep = !$release || isset($keptChunks[$hash]);
			if(!isset($this->releasedChunks[$hash])){
				if(!$keep){
					World::getXZ($hash, $chunkX, $chunkZ);
					$this->releaseChunk($hash, $chunkX, $chunkZ);
				}
			}elseif(!$keep){
				unset($this->chunkReloadQueue[$hash]);
			}else{
				World::getXZ($hash, $chunkX, $chunkZ);
				if($world->isChunkLoaded($chunkX, $chunkZ)){
					$this->keepChunk($hash, $chunkX, $chunkZ);
				}else{
					//reloading is a sync disk read so it's paced like chunk sending
					$this->chunkReloadQueue[$hash] = true;
				}
			}
		}
		if($release){
			//kept chunks are ordered nearest first, so the chunks around the player reload before distant ones
			$this->chunkReloadQueue = array_intersect_key($keptChunks, $this->chunkReloadQueue);
		}
	}

	private function keepChunk(int $hash, int $chunkX, int $chunkZ) : void{
		unset($this->releasedChunks[$hash], $this->chunkReloadQueue[$hash]);
		$this->getWorld()->registerChunkLoader($this->chunkLoader, $chunkX, $chunkZ, true);
		if($this->spawnChunkLoadCount === -1){
			$this->spawnEntitiesOnChunk($chunkX, $chunkZ);
		}
	}

	private function reloadKeptChunks() : void{
		$count = 0;
		foreach($this->chunkReloadQueue as $hash => $_){
			if(++$count > $this->chunksPerTick){
				break;
			}
			World::getXZ($hash, $chunkX, $chunkZ);
			$this->keepChunk($hash, $chunkX, $chunkZ);
		}
	}

	private function releaseChunk(int $hash, int $chunkX, int $chunkZ) : void{
		$this->releasedChunks[$hash] = true;
		$world = $this->getWorld();
		$world->unregisterChunkLoader($this->chunkLoader, $chunkX, $chunkZ);
		$world->unloadChunkRequest($chunkX, $chunkZ, true, self::RELEASED_CHUNK_UNLOAD_DELAY);
	}

	/**
	 * Optional terrain footprint for bounded worlds, keyed by World::chunkHash().
	 * @return array<int, true>|null
	 */
	protected function getChunkViewMask() : ?array{
		return null;
	}

	/**
	 * Calculates which new chunks this player needs to use, and which currently-used chunks it needs to stop using.
	 * This is based on factors including the player's current render radius and current position.
	 */
	protected function orderChunks() : void{
		if(!$this->isConnected() || $this->viewDistance === -1){
			return;
		}

		//low memory can change the limit without any other trigger
		$this->updateViewDistance();
		if(!$this->isConnected()){
			return;
		}

		$playerChunkOrderScope = PulseZones::$playerChunkOrder->start();

		$newOrder = [];
		$tickingChunks = [];
		$unloadChunks = $this->usedChunks;

		$keptChunks = [];

		$world = $this->getWorld();
		$viewMask = $this->getChunkViewMask();
		$tickingChunkRadius = $world->getChunkTickRadius();
		$keptChunkRadius = $this->releaseViewOnlyChunks ? max($tickingChunkRadius, 1) : 0;
		$spawnChunksRemaining = $this->spawnChunkLoadCount !== -1 ? $this->spawnThreshold + 1 : 0;
		$pendingSpawnChunks = [];

		foreach($this->chunkSelector->selectChunks(
			$this->viewDistance,
			$this->location->getFloorX() >> Chunk::COORD_BIT_SIZE,
			$this->location->getFloorZ() >> Chunk::COORD_BIT_SIZE
		) as $radius => $hash){
			// Always send the immediate neighbourhood and the full initial terrain handshake.
			if($viewMask !== null && $radius >= 2 && $spawnChunksRemaining === 0 && !isset($viewMask[$hash])){
				continue;
			}
			if($spawnChunksRemaining > 0){
				--$spawnChunksRemaining;
				if(($this->usedChunks[$hash] ?? null) !== UsedChunkStatus::SENT){
					$pendingSpawnChunks[$hash] = true;
				}
			}
			if(!isset($this->usedChunks[$hash]) || $this->usedChunks[$hash] === UsedChunkStatus::NEEDED){
				$newOrder[$hash] = true;
			}
			if($radius < $tickingChunkRadius){
				$tickingChunks[$hash] = true;
			}
			if($radius < $keptChunkRadius){
				World::getXZ($hash, $chunkX, $chunkZ);
				for($x = $chunkX - 1; $x <= $chunkX + 1; ++$x){
					for($z = $chunkZ - 1; $z <= $chunkZ + 1; ++$z){
						$keptChunks[World::chunkHash($x, $z)] = true;
					}
				}
			}
			unset($unloadChunks[$hash]);
		}

		foreach($unloadChunks as $index => $status){
			World::getXZ($index, $X, $Z);
			$this->unloadChunk($X, $Z);
			if(!$this->isConnected() || $this->nextChunkOrderRun === 0){
				PulseZones::$playerChunkOrder->stop($playerChunkOrderScope);
				return;
			}
		}

		$this->loadQueue = $newOrder;
		if($this->spawnChunkLoadCount !== -1){
			$this->pendingSpawnChunks = $pendingSpawnChunks;
			$this->spawnChunkLoadCount = $this->spawnThreshold + 1 - $spawnChunksRemaining - count($pendingSpawnChunks);
		}

		$this->updateTickingChunkRegistrations($this->tickingChunks, $tickingChunks);
		$this->tickingChunks = $tickingChunks;

		$this->updateKeptChunks($keptChunks);

		if(count($this->loadQueue) > 0 || count($unloadChunks) > 0){
			$this->getNetworkSession()->syncViewAreaCenterPoint($this->location, $this->viewDistance);
		}

		$this->checkTerrainReady();
		PulseZones::$playerChunkOrder->stop($playerChunkOrderScope);
	}

	/**
	 * Returns whether the player is using the chunk with the given coordinates, irrespective of whether the chunk has
	 * been sent yet.
	 */
	public function isUsingChunk(int $chunkX, int $chunkZ) : bool{
		return isset($this->usedChunks[World::chunkHash($chunkX, $chunkZ)]);
	}

	/**
	 * @return UsedChunkStatus[] chunkHash => status
	 * @phpstan-return array<int, UsedChunkStatus>
	 */
	public function getUsedChunks() : array{
		return $this->usedChunks;
	}

	/**
	 * Returns a usage status of the given chunk, or null if the player is not using the given chunk.
	 */
	public function getUsedChunkStatus(int $chunkX, int $chunkZ) : ?UsedChunkStatus{
		return $this->usedChunks[World::chunkHash($chunkX, $chunkZ)] ?? null;
	}

	/**
	 * Returns whether the target chunk has been sent to this player.
	 */
	public function hasReceivedChunk(int $chunkX, int $chunkZ) : bool{
		$status = $this->usedChunks[World::chunkHash($chunkX, $chunkZ)] ?? null;
		return $status === UsedChunkStatus::SENT;
	}

	/**
	 * @internal Schedules chunk ordering after a world tick radius change.
	 */
	public function requestChunkReorder() : void{
		$this->nextChunkOrderRun = 0;
	}

	/**
	 * Ticks the chunk-requesting mechanism.
	 */
	public function doChunkRequests() : void{
		$session = $this->getNetworkSession();
		if(!$session->isCurrentDimension()){
			return;
		}
		if($this->nextChunkOrderRun !== PHP_INT_MAX && $this->nextChunkOrderRun-- <= 0){
			$this->nextChunkOrderRun = PHP_INT_MAX;
			$this->orderChunks();
		}

		if($this->loadQueue !== [] && $this->nextChunkOrderRun !== 0 && !$session->hasPendingPacketBatches()){
			$this->requestChunks();
		}
		if(count($this->chunkReloadQueue) > 0){
			$this->reloadKeptChunks();
		}
	}

	public function getDeathPosition() : ?Position{
		if($this->deathPosition !== null && !$this->deathPosition->isValid()){
			$this->deathPosition = null;
		}
		return $this->deathPosition;
	}

	/**
	 * @param Vector3|Position|null $pos
	 */
	public function setDeathPosition(?Vector3 $pos) : void{
		if($pos !== null){
			if($pos instanceof Position && $pos->world !== null){
				$world = $pos->world;
			}else{
				$world = $this->getWorld();
			}
			$this->deathPosition = new Position($pos->x, $pos->y, $pos->z, $world);
		}else{
			$this->deathPosition = null;
		}
		$this->networkPropertiesDirty = true;
	}

	/**
	 * @return Position
	 */
	public function getSpawn(){
		if($this->hasValidCustomSpawn()){
			return $this->spawnPosition;
		}else{
			$world = $this->server->getWorldManager()->getDefaultWorld();

			return $world->getSpawnLocation();
		}
	}

	public function hasValidCustomSpawn() : bool{
		return $this->spawnPosition !== null && $this->spawnPosition->isValid();
	}

	/**
	 * Sets the spawnpoint of the player (and the compass direction) to a Vector3, or set it on another world with a
	 * Position object
	 *
	 * @param Vector3|Position|null $pos
	 */
	public function setSpawn(?Vector3 $pos) : void{
		if($pos !== null){
			Utils::checkBlockPositionFitsInt32($pos);
			if(!($pos instanceof Position)){
				$world = $this->getWorld();
			}else{
				$world = $pos->getWorld();
			}
			$this->spawnPosition = new Position($pos->x, $pos->y, $pos->z, $world);
		}else{
			$this->spawnPosition = null;
		}
		$this->getNetworkSession()->syncPlayerSpawnPoint($this->getSpawn());
	}

	public function isSleeping() : bool{
		return $this->sleeping !== null;
	}

	public function sleepOn(Vector3 $pos) : bool{
		$pos = $pos->floor();
		$b = $this->getWorld()->getBlock($pos);

		$ev = new PlayerBedEnterEvent($this, $b);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}

		if($b instanceof Bed){
			$b->setOccupied();
			$this->getWorld()->setBlock($pos, $b);
		}

		$this->sleeping = $pos;
		$this->networkPropertiesDirty = true;

		$this->setSpawn($pos);

		$this->getWorld()->setSleepTicks(60);

		return true;
	}

	public function stopSleep() : void{
		if($this->sleeping instanceof Vector3){
			$b = $this->getWorld()->getBlock($this->sleeping);
			if($b instanceof Bed){
				$b->setOccupied(false);
				$this->getWorld()->setBlock($this->sleeping, $b);
			}
			(new PlayerBedLeaveEvent($this, $b))->call();

			$this->sleeping = null;
			$this->networkPropertiesDirty = true;

			$this->getWorld()->setSleepTicks(0);

			$this->getNetworkSession()->sendDataPacket(AnimatePacket::create($this->getId(), AnimatePacket::ACTION_STOP_SLEEP));
		}
	}

	public function getGamemode() : GameMode{
		return $this->gamemode;
	}

	protected function internalSetGameMode(GameMode $gameMode) : void{
		$this->gamemode = $gameMode;

		$this->allowFlight = $this->gamemode === GameMode::CREATIVE;
		$this->hungerManager->setEnabled($this->isSurvival());

		if($this->isSpectator()){
			$this->setFlying(true);
			$this->setHasBlockCollision(false);
			$this->setSilent();
			$this->onGround = false;

			//TODO: HACK! this syncs the onground flag with the client so that flying works properly
			//this is a yucky hack but we don't have any other options :(
			$this->sendPosition($this->location, null, null, MovePlayerPacket::MODE_TELEPORT);
		}else{
			if($this->isSurvival()){
				$this->setFlying(false);
			}
			$this->setHasBlockCollision(true);
			$this->setSilent(false);
			$this->checkGroundState(0, 0, 0, 0, 0, 0);
		}
	}

	/**
	 * Sets the provided gamemode.
	 */
	public function setGamemode(GameMode $gm) : bool{
		if($this->gamemode === $gm){
			return false;
		}

		$ev = new PlayerGameModeChangeEvent($this, $gm);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}

		$this->camera?->resetForContext();
		$this->internalSetGameMode($gm);

		if($this->isSpectator()){
			$this->despawnFromAll();
		}else{
			$this->spawnToAll();
		}

		$this->getNetworkSession()->syncGameMode($this->gamemode);
		if($this->isSpectator() && $this->currentWindow instanceof VirtualInventoryWindow){
			$this->removeCurrentWindow();
		}
		return true;
	}

	/**
	 * NOTE: Because Survival and Adventure Mode share some similar behaviour, this method will also return true if the player is
	 * in Adventure Mode. Supply the $literal parameter as true to force a literal Survival Mode check.
	 *
	 * @param bool $literal whether a literal check should be performed
	 */
	public function isSurvival(bool $literal = false) : bool{
		return $this->gamemode === GameMode::SURVIVAL || (!$literal && $this->gamemode === GameMode::ADVENTURE);
	}

	/**
	 * NOTE: Because Creative and Spectator Mode share some similar behaviour, this method will also return true if the player is
	 * in Spectator Mode. Supply the $literal parameter as true to force a literal Creative Mode check.
	 *
	 * @param bool $literal whether a literal check should be performed
	 */
	public function isCreative(bool $literal = false) : bool{
		return $this->gamemode === GameMode::CREATIVE || (!$literal && $this->gamemode === GameMode::SPECTATOR);
	}

	/**
	 * NOTE: Because Adventure and Spectator Mode share some similar behaviour, this method will also return true if the player is
	 * in Spectator Mode. Supply the $literal parameter as true to force a literal Adventure Mode check.
	 *
	 * @param bool $literal whether a literal check should be performed
	 */
	public function isAdventure(bool $literal = false) : bool{
		return $this->gamemode === GameMode::ADVENTURE || (!$literal && $this->gamemode === GameMode::SPECTATOR);
	}

	public function isSpectator() : bool{
		return $this->gamemode === GameMode::SPECTATOR;
	}

	public function setSneakPressed(bool $sneakPressed) : void{
		$this->sneakPressed = $sneakPressed;
	}

	/**
	 * Returns whether the player is pressing the sneak key.
	 * The player may still be sneaking even if this is false due to gameplay mechanics (e.g. releasing sneak while in a 1.5 block high space).
	 */
	public function isSneakPressed() : bool{
		return $this->sneakPressed;
	}

	/**
	 * TODO: make this a dynamic ability instead of being hardcoded
	 */
	public function hasFiniteResources() : bool{
		return $this->gamemode !== GameMode::CREATIVE;
	}

	public function getDrops() : array{
		if($this->hasFiniteResources()){
			return parent::getDrops();
		}

		return [];
	}

	public function getXpDropAmount() : int{
		if($this->hasFiniteResources()){
			return parent::getXpDropAmount();
		}

		return 0;
	}

	protected function checkGroundState(float $wantedX, float $wantedY, float $wantedZ, float $dx, float $dy, float $dz) : void{
		if(!$this->blockCollision){
			$this->onGround = false;
		}else{
			$bb = clone $this->boundingBox;
			$bb->minY = $this->location->y - 0.2;
			$bb->maxY = $this->location->y + 0.2;

			//we're already at the new position at this point; check if there are blocks we might have landed on between
			//the old and new positions (running down stairs necessitates this)
			$bb = $bb->addCoord(-$dx, -$dy, -$dz);

			$world = $this->getWorld();
			try{
				$collided = $world->getCollisionRegion($bb)->collides($bb);
			}catch(\ValueError | CollisionDataException){
				//collision data can't cover this box, the block scan can
				$collided = count($world->getCollisionBlocks($bb, true)) > 0;
			}
			$this->onGround = $this->isCollided = $collided;
		}
	}

	public function canBeMovedByCurrents() : bool{
		return false; //currently has no server-side movement
	}

	protected function checkNearEntities() : void{
		foreach($this->getWorld()->getPlayerTouchEntities($this->boundingBox->expandedCopy(1, 0.5, 1), $this) as $entity){
			$entity->scheduleUpdate();

			if(!$entity->isAlive() || $entity->isFlaggedForDespawn()){
				continue;
			}

			$entity->onCollideWithPlayer($this);
		}
	}

	public function getInAirTicks() : int{
		return $this->inAirTicks;
	}

	/** @internal */
	final public function processAuthMovement(Vector3 $newPos) : bool{
		// Overrides that skip parent::handleMovement() historically accepted the input.
		$this->lastMovementAccepted = true;
		$this->handleMovement($newPos);
		return $this->lastMovementAccepted;
	}

	/**
	 * Attempts to move the player to the given coordinates. Unless you have some particularly specialized logic, you
	 * probably want to use teleport() instead of this.
	 *
	 * This is used for processing movements sent by the player over network.
	 *
	 * @param Vector3 $newPos Coordinates of the player's feet, centered horizontally at the base of their bounding box.
	 */
	public function handleMovement(Vector3 $newPos) : void{
		$playerMoveScope = PulseZones::$playerMove->start();
		try{
			$this->lastMovementAccepted = $this->actuallyHandleMovement($newPos);
		}finally{
			PulseZones::$playerMove->stop($playerMoveScope);
		}
	}

	private function actuallyHandleMovement(Vector3 $newPos) : bool{
		$this->moveRateLimit--;
		if($this->moveRateLimit < 0){
			return false;
		}

		$oldPos = $this->location;
		$distanceSquared = $newPos->distanceSquared($oldPos);

		$revert = false;

		if($distanceSquared > 225){ //15 blocks
			//TODO: this is probably too big if we process every movement
			/* !!! BEWARE YE WHO ENTER HERE !!!
			 *
			 * This is NOT an anti-cheat check. It is a safety check.
			 * Without it hackers can teleport with freedom on their own and cause lots of undesirable behaviour, like
			 * freezes, lag spikes and memory exhaustion due to sync chunk loading and collision checks across large distances.
			 * Not only that, but high-latency players can trigger such behaviour innocently.
			 *
			 * If you must tamper with this code, be aware that this can cause very nasty results. Do not waste our time
			 * asking for help if you suffer the consequences of messing with this.
			 */
			$this->logger->debug("Moved too fast (" . sqrt($distanceSquared) . " blocks in 1 movement), reverting movement");
			$this->logger->debug("Old position: " . $oldPos->asVector3() . ", new position: " . $newPos);
			$revert = true;
		}elseif(!$this->getWorld()->isInLoadedTerrain($newPos)){
			$this->nextChunkOrderRun = 0;
			//fast travel can outrun chunk ordering into a released chunk the client already has
			$chunkX = $newPos->getFloorX() >> Chunk::COORD_BIT_SIZE;
			$chunkZ = $newPos->getFloorZ() >> Chunk::COORD_BIT_SIZE;
			$hash = World::chunkHash($chunkX, $chunkZ);
			if(isset($this->releasedChunks[$hash]) && ($this->usedChunks[$hash] ?? null) === UsedChunkStatus::SENT){
				$this->keepChunk($hash, $chunkX, $chunkZ);
			}
			$revert = !$this->getWorld()->isInLoadedTerrain($newPos);
		}

		if(!$revert && $distanceSquared !== 0.0){
			$dx = $newPos->x - $oldPos->x;
			$dy = $newPos->y - $oldPos->y;
			$dz = $newPos->z - $oldPos->z;

			$this->move($dx, $dy, $dz);
		}

		if($revert){
			$this->revertMovement($oldPos);
		}
		return !$revert;
	}

	/**
	 * Fires movement events and synchronizes player movement, every tick.
	 */
	protected function processMostRecentMovements() : void{
		$now = microtime(true);
		$multiplier = $this->lastMovementProcess !== null ? ($now - $this->lastMovementProcess) * 20 : 1;
		$exceededRateLimit = $this->moveRateLimit < 0;
		$this->moveRateLimit = min(self::MOVE_BACKLOG_SIZE, max(0, $this->moveRateLimit) + self::MOVES_PER_TICK * $multiplier);
		$this->lastMovementProcess = $now;

		$last = $this->lastLocation;
		$location = $this->location;
		$delta = ($location->x - $last->x) ** 2 + ($location->y - $last->y) ** 2 + ($location->z - $last->z) ** 2;
		$deltaAngle = abs($last->yaw - $location->yaw) + abs($last->pitch - $location->pitch);

		if($delta > 0.0001 || $deltaAngle > 1.0){
			$from = clone $last;
			$to = clone $location;
			if(PlayerMoveEvent::hasHandlers()){
				$ev = new PlayerMoveEvent($this, $from, $to);

				$ev->call();

				if($ev->isCancelled()){
					$this->revertMovement($from);
					return;
				}

				if($to->distanceSquared($ev->getTo()) > 0.01){ //If plugins modify the destination
					$this->teleport($ev->getTo());
					return;
				}
			}

			$this->lastLocation = $to;
			$this->broadcastMovement();

			$horizontalDistanceTravelled = sqrt((($from->x - $to->x) ** 2) + (($from->z - $to->z) ** 2));
			if($horizontalDistanceTravelled > 0){
				//TODO: check for swimming
				if($this->isSprinting()){
					$this->hungerManager->exhaust(0.01 * $horizontalDistanceTravelled, EntityExhaustEvent::CAUSE_SPRINTING);
				}else{
					$this->hungerManager->exhaust(0.0, EntityExhaustEvent::CAUSE_WALKING);
				}

				if($this->nextChunkOrderRun > 20){
					$this->nextChunkOrderRun = 20;
				}
			}
		}

		if($exceededRateLimit){ //client and server positions will be out of sync if this happens
			$this->logger->debug("Exceeded movement rate limit, forcing to last accepted position");
			$this->sendPosition($this->location, $this->location->getYaw(), $this->location->getPitch(), MovePlayerPacket::MODE_RESET);
		}
	}

	protected function revertMovement(Location $from) : void{
		//the client falls from $from again, so the undone drop must not count twice
		$this->fallDistance = max(0.0, $this->fallDistance - max(0.0, $from->y - $this->location->y));
		$this->setPosition($from);
		$this->sendPosition($from, $from->yaw, $from->pitch, MovePlayerPacket::MODE_RESET);
	}

	protected function calculateFallDamage(float $fallDistance) : float{
		return $this->flying ? 0 : parent::calculateFallDamage($fallDistance);
	}

	public function jump() : void{
		(new PlayerJumpEvent($this))->call();
		parent::jump();
	}

	public function setMotion(Vector3 $motion) : bool{
		if(parent::setMotion($motion)){
			$this->broadcastMotion();
			$this->getNetworkSession()->sendDataPacket(SetActorMotionPacket::create($this->id, $motion, tick: 0));

			return true;
		}
		return false;
	}

	protected function updateMovement(bool $teleport = false) : void{

	}

	protected function tryChangeMovement() : void{

	}

	public function onUpdate(int $currentTick) : bool{
		$tickDiff = $currentTick - $this->lastUpdate;

		if($tickDiff <= 0){
			return true;
		}

		$this->messageCounter = 2;

		$this->lastUpdate = $currentTick;

		if($this->justCreated){
			$this->onFirstUpdate($currentTick);
		}

		if(!$this->isAlive() && $this->spawned){
			$this->onDeathUpdate($tickDiff);
			return true;
		}

		$scope = $this->pulse->start();

		if($this->spawned){
			$playerMoveScope = PulseZones::$playerMove->start();
			$this->processMostRecentMovements();
			$this->motion = Vector3::zero(); //TODO: HACK! (Fixes player knockback being messed up)
			if($this->onGround){
				$this->inAirTicks = 0;
			}else{
				$this->inAirTicks += $tickDiff;
			}
			PulseZones::$playerMove->stop($playerMoveScope);

			$entityBaseTickScope = PulseZones::$entityBaseTick->start();
			$this->entityBaseTick($tickDiff);
			PulseZones::$entityBaseTick->stop($entityBaseTickScope);

			if($this->isCreative() && $this->fireTicks > 1){
				$this->fireTicks = 1;
			}

			if(!$this->isSpectator() && $this->isAlive()){
				$playerCheckNearEntitiesScope = PulseZones::$playerCheckNearEntities->start();
				$this->checkNearEntities();
				PulseZones::$playerCheckNearEntities->stop($playerCheckNearEntitiesScope);
			}

			if($this->blockBreakHandler !== null && !$this->blockBreakHandler->update()){
				$this->blockBreakHandler = null;
			}

			if($this->isUsingItem() && $this->getItemUseDuration() % 4 === 0 && ($item = $this->getMainHandItem()) instanceof ConsumableItem){
				$this->broadcastAnimation(new ConsumingItemAnimation($this, $item));
			}
		}

		$this->pulse->stop($scope);

		return true;
	}

	public function canEat() : bool{
		return $this->isCreative() || parent::canEat();
	}

	public function canBreathe() : bool{
		return $this->isCreative() || parent::canBreathe();
	}

	/**
	 * Returns whether the player can interact with the specified position. This checks distance and direction.
	 *
	 * @param float $maxDiff defaults to half of the 3D diagonal width of a block
	 */
	public function canInteract(Vector3 $pos, float $maxDistance, float $maxDiff = M_SQRT3 / 2) : bool{
		$eyePos = $this->getEyePos();
		if($eyePos->distanceSquared($pos) > $maxDistance ** 2){
			return false;
		}

		$dV = $this->getDirectionVector();
		$eyeDot = $dV->dot($eyePos);
		$targetDot = $dV->dot($pos);
		return ($targetDot - $eyeDot) >= -$maxDiff;
	}

	/**
	 * Sends a chat message as this player. If the message begins with a / (forward-slash) it will be treated
	 * as a command.
	 */
	public function chat(string $message) : bool{
		$this->removeCurrentWindow();

		if($this->messageCounter <= 0){
			//the check below would take care of this (0 * (maxlen + 1) = 0), but it's better be explicit
			return false;
		}

		//Fast length check, to make sure we don't get hung trying to explode MBs of string ...
		$maxTotalLength = $this->messageCounter * (self::MAX_CHAT_BYTE_LENGTH + 1);
		if(strlen($message) > $maxTotalLength){
			return false;
		}

		$message = TextFormat::clean($message, false);
		foreach(explode("\n", $message, $this->messageCounter + 1) as $messagePart){
			if(trim($messagePart) !== "" && strlen($messagePart) <= self::MAX_CHAT_BYTE_LENGTH && mb_strlen($messagePart, 'UTF-8') <= self::MAX_CHAT_CHAR_LENGTH && $this->messageCounter-- > 0){
				if(str_starts_with($messagePart, './')){
					$messagePart = substr($messagePart, 1);
				}

				if(str_starts_with($messagePart, "/")){
					$playerCommandScope = PulseZones::$playerCommand->start();
					$this->server->dispatchCommand($this, substr($messagePart, 1));
					PulseZones::$playerCommand->stop($playerCommandScope);
				}else{
					$ev = new PlayerChatEvent($this, $messagePart, $this->server->getBroadcastChannelSubscribers(Server::BROADCAST_CHANNEL_USERS), new StandardChatFormatter());
					$ev->call();
					if(!$ev->isCancelled()){
						$this->server->broadcastMessage($ev->getFormatter()->format($ev->getPlayer()->getDisplayName(), $ev->getMessage()), $ev->getRecipients());
					}
				}
			}
		}

		return true;
	}

	public function selectHotbarSlot(int $hotbarSlot) : bool{
		if(!$this->hotbar->isHotbarSlot($hotbarSlot)){ //TODO: exception here?
			return false;
		}
		if($hotbarSlot === $this->hotbar->getSelectedIndex()){
			return true;
		}

		$ev = new PlayerItemHeldEvent($this, $this->inventory->getItem($hotbarSlot), $hotbarSlot);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}

		$this->hotbar->setSelectedIndex($hotbarSlot);
		$this->setUsingItem(false);

		return true;
	}

	/** Creative ignores wear and consumption, but still applies other item changes. */
	private static function onlyDamageOrCountChanged(Item $before, Item $after) : bool{
		$replica = clone $before;
		$replica->setCount($after->getCount());
		if($replica instanceof Durable && $after instanceof Durable){
			$damage = $after->getDamage();
			if($damage >= 0 && $damage <= $replica->getMaxDurability()){
				$replica->setDamage($damage);
			}
		}
		return $replica->equalsExact($after);
	}

	/**
	 * @param Item[] $extraReturnedItems
	 */
	private function returnItemsFromAction(Item $oldHeldItem, Item $newHeldItem, array $extraReturnedItems) : void{
		$heldItemChanged = false;

		if(!$newHeldItem->equalsExact($oldHeldItem) && $oldHeldItem->equalsExact($this->getMainHandItem()) &&
			($this->hasFiniteResources() || !self::onlyDamageOrCountChanged($oldHeldItem, $newHeldItem))){
			if($newHeldItem instanceof Durable && $newHeldItem->isBroken()){
				$this->broadcastSound(new ItemBreakSound());
			}
			$this->setMainHandItem($newHeldItem);
			$heldItemChanged = true;
		}

		if($heldItemChanged && count($extraReturnedItems) > 0 && $newHeldItem->isNull()){
			$this->setMainHandItem(array_shift($extraReturnedItems));
		}
		foreach($this->inventory->addItem(...$extraReturnedItems) as $drop){
			//TODO: we can't generate a transaction for this since the items aren't coming from an inventory :(
			$ev = new PlayerDropItemEvent($this, $drop);
			if($this->isSpectator()){
				$ev->cancel();
			}
			$ev->call();
			if(!$ev->isCancelled()){
				$this->dropItem($drop);
			}
		}
	}

	/**
	 * Activates the item in hand, for example throwing a projectile.
	 *
	 * @return bool if it did something
	 */
	public function useHeldItem() : bool{
		$directionVector = $this->getDirectionVector();
		$item = $this->getMainHandItem();
		$oldItem = clone $item;

		$ev = new PlayerItemUseEvent($this, $item, $directionVector);
		if($this->hasItemCooldown($item) || $this->isSpectator()){
			$ev->cancel();
		}

		$ev->call();

		if($ev->isCancelled()){
			return false;
		}

		$returnedItems = [];
		$result = $item->onClickAir($this, $directionVector, $returnedItems);
		if($result === ItemUseResult::FAIL){
			return false;
		}

		$this->resetItemCooldown($oldItem);
		$this->returnItemsFromAction($oldItem, $item, $returnedItems);

		$this->setUsingItem($item instanceof Releasable && $item->canStartUsingItem($this));

		return true;
	}

	/**
	 * Consumes the currently-held item.
	 *
	 * @return bool if the consumption succeeded.
	 */
	public function consumeHeldItem() : bool{
		$slot = $this->getMainHandItem();
		if($slot instanceof ConsumableItem){
			$oldItem = clone $slot;

			$residue = $slot->getResidue();
			$ev = new PlayerItemConsumeEvent($this, $slot, $residue->isNull() ? [] : [$residue]);
			if($this->hasItemCooldown($slot)){
				$ev->cancel();
			}
			$ev->call();

			if($ev->isCancelled() || !$this->consumeObject($slot)){
				return false;
			}

			$this->setUsingItem(false);
			$this->resetItemCooldown($oldItem);

			$slot->pop();
			$this->returnItemsFromAction($oldItem, $slot, $ev->getResidue());

			return true;
		}

		return false;
	}

	/**
	 * Releases the held item, for example to fire a bow. This should be preceded by a call to useHeldItem().
	 *
	 * @return bool if it did something.
	 */
	public function releaseHeldItem() : bool{
		try{
			$item = $this->getMainHandItem();
			if(!$this->isUsingItem() || $this->hasItemCooldown($item)){
				return false;
			}

			$oldItem = clone $item;

			$returnedItems = [];
			$result = $item->onReleaseUsing($this, $returnedItems);
			if($result === ItemUseResult::SUCCESS){
				$this->resetItemCooldown($oldItem);
				$this->returnItemsFromAction($oldItem, $item, $returnedItems);
				return true;
			}

			return false;
		}finally{
			$this->setUsingItem(false);
		}
	}

	public function pickBlock(Vector3 $pos, bool $addTileNBT) : bool{
		//picking reads the block's tile, which would load its chunk wherever the client pointed
		if(!$this->canInteract($pos->add(0.5, 0.5, 0.5), $this->isCreative() ? self::MAX_REACH_DISTANCE_CREATIVE : self::MAX_REACH_DISTANCE_SURVIVAL)){
			return true;
		}
		$block = $this->getWorld()->getBlock($pos);
		if($block instanceof UnknownBlock){
			return true;
		}

		$item = $block->getPickedItem($addTileNBT);
		if($item->isNull()){
			//equipping nothing would overwrite the held item when the inventory is full
			return true;
		}

		$ev = new PlayerBlockPickEvent($this, $block, $item);
		$existingSlot = $this->inventory->first($item);
		if($existingSlot === -1 && $this->hasFiniteResources()){
			$ev->cancel();
		}
		$ev->call();

		if(!$ev->isCancelled()){
			$this->equipOrAddPickedItem($existingSlot, $item);
		}

		return true;
	}

	public function pickEntity(int $entityId) : bool{
		$entity = $this->getWorld()->getEntity($entityId);
		//TODO: HACK! We really shouldn't be keeping disconnected players (and generally flagged-for-despawn entities)
		//in the world's entity table, but changing that is too risky for a hotfix. This workaround will do for now.
		if($entity === null || $entity->isFlaggedForDespawn()){
			return true;
		}

		$item = $entity->getPickedItem();
		if($item === null){
			return true;
		}

		$ev = new PlayerEntityPickEvent($this, $entity, $item);
		$existingSlot = $this->inventory->first($item);
		if($existingSlot === -1 && ($this->hasFiniteResources() || $this->isSpectator())){
			$ev->cancel();
		}
		$ev->call();

		if(!$ev->isCancelled()){
			$this->equipOrAddPickedItem($existingSlot, $item);
		}

		return true;
	}

	private function equipOrAddPickedItem(int $existingSlot, Item $item) : void{
		if($existingSlot !== -1){
			if($existingSlot < $this->hotbar->getSize()){
				$this->hotbar->setSelectedIndex($existingSlot);
			}else{
				$this->inventory->swap($this->hotbar->getSelectedIndex(), $existingSlot);
			}
		}else{
			$firstEmpty = $this->inventory->firstEmpty();
			if($firstEmpty === -1){ //full inventory
				$this->setMainHandItem($item);
			}elseif($firstEmpty < $this->hotbar->getSize()){
				$this->inventory->setItem($firstEmpty, $item);
				$this->hotbar->setSelectedIndex($firstEmpty);
			}else{
				$this->inventory->swap($this->hotbar->getSelectedIndex(), $firstEmpty);
				$this->setMainHandItem($item);
			}
		}
	}

	/**
	 * Performs a left-click (attack) action on the block.
	 *
	 * @return bool if an action took place successfully
	 */
	public function attackBlock(Vector3 $pos, int $face) : bool{
		if(!$this->canInteract($pos->add(0.5, 0.5, 0.5), $this->isCreative() ? self::MAX_REACH_DISTANCE_CREATIVE : self::MAX_REACH_DISTANCE_SURVIVAL)){
			return false;
		}

		$target = $this->getWorld()->getBlock($pos);

		$ev = new PlayerInteractEvent($this, $this->getMainHandItem(), $target, null, $face, PlayerInteractEvent::LEFT_CLICK_BLOCK);
		if($this->isSpectator()){
			$ev->cancel();
		}
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		$this->broadcastAnimation(new ArmSwingAnimation($this), $this->getViewers());
		if($target->onAttack($this->getMainHandItem(), $face, $this)){
			return true;
		}

		$block = $target->getSide($face);
		if($block->hasTypeTag(BlockTypeTags::FIRE)){
			$this->getWorld()->setBlock($block->getPosition(), VanillaBlocks::AIR());
			$this->getWorld()->addSound($block->getPosition()->add(0.5, 0.5, 0.5), new FireExtinguishSound());
			return true;
		}

		if(!$this->isCreative() && !$target->getBreakInfo()->breaksInstantly()){
			$this->blockBreakHandler = new SurvivalBlockBreakHandler($this, $pos, $target, $face, 16);
		}

		return true;
	}

	public function continueBreakBlock(Vector3 $pos, int $face) : void{
		if($this->blockBreakHandler !== null && $this->blockBreakHandler->getBlockPos()->distanceSquared($pos) < 0.0001){
			$this->blockBreakHandler->setTargetedFace($face);
		}
	}

	public function stopBreakBlock(Vector3 $pos) : void{
		if($this->blockBreakHandler !== null && $this->blockBreakHandler->getBlockPos()->distanceSquared($pos) < 0.0001){
			$this->blockBreakHandler = null;
		}
	}

	/**
	 * Breaks the block at the given position using the currently-held item.
	 *
	 * @return bool if the block was successfully broken, false if a rollback needs to take place.
	 */
	public function breakBlock(Vector3 $pos) : bool{
		$this->removeCurrentWindow();

		if($this->canInteract($pos->add(0.5, 0.5, 0.5), $this->isCreative() ? self::MAX_REACH_DISTANCE_CREATIVE : self::MAX_REACH_DISTANCE_SURVIVAL)){
			$this->broadcastAnimation(new ArmSwingAnimation($this), $this->getViewers());
			$this->stopBreakBlock($pos);
			$item = $this->getMainHandItem();
			$oldItem = clone $item;
			$returnedItems = [];
			if($this->getWorld()->useBreakOn($pos, $item, $this, true, $returnedItems)){
				$this->returnItemsFromAction($oldItem, $item, $returnedItems);
				$this->hungerManager->exhaust(0.005, EntityExhaustEvent::CAUSE_MINING);
				return true;
			}
		}else{
			$this->logger->debug("Cancelled block break at $pos due to not currently being interactable");
		}

		return false;
	}

	/**
	 * Touches the block at the given position with the currently-held item.
	 *
	 * @return bool if it did something
	 */
	public function interactBlock(Vector3 $pos, int $face, Vector3 $clickOffset) : bool{
		$this->setUsingItem(false);

		if($this->canInteract($pos->add(0.5, 0.5, 0.5), $this->isCreative() ? self::MAX_REACH_DISTANCE_CREATIVE : self::MAX_REACH_DISTANCE_SURVIVAL)){
			$this->broadcastAnimation(new ArmSwingAnimation($this), $this->getViewers());
			$item = $this->getMainHandItem(); //this is a copy of the real item
			$oldItem = clone $item;
			$returnedItems = [];
			if($this->getWorld()->useItemOn($pos, $item, $face, $clickOffset, $this, true, $returnedItems)){
				$this->returnItemsFromAction($oldItem, $item, $returnedItems);
				return true;
			}
		}else{
			$this->logger->debug("Cancelled interaction of block at $pos due to not currently being interactable");
		}

		return false;
	}

	private function canInteractWithEntity(Entity $entity) : bool{
		$feet = $entity->getLocation();
		$reach = self::MAX_REACH_DISTANCE_ENTITY_INTERACTION;
		if($this->canInteract($feet, $reach)){
			return true;
		}

		// At close range the feet can be behind the eye plane even when looking straight at the hitbox.
		$eye = $this->getEyePos();
		if($eye->distanceSquared($feet) > $reach ** 2){
			return false;
		}
		$end = $eye->addVector($this->getDirectionVector()->multiply($reach));
		$hit = $entity->getBoundingBox()->calculateIntercept($eye, $end);
		return $hit !== null && $this->canInteract($hit->hitVector, $reach);
	}

	/**
	 * Attacks the given entity with the currently-held item.
	 * TODO: move this up the class hierarchy
	 *
	 * @return bool whether the hit was accepted, even if its final damage was zero
	 */
	public function attackEntity(Entity $entity) : bool{
		$trace = CombatTrace::$enabled ? new CombatTrace($this, $entity) : null;
		if(!$entity->isAlive()){
			$trace?->finish("dead");
			return false;
		}
		if($entity instanceof ItemEntity || $entity instanceof Arrow){
			$trace?->finish("invalid");
			$this->logger->debug("Attempted to attack non-attackable entity " . get_class($entity));
			return false;
		}

		$heldItem = $this->getMainHandItem();
		$oldItem = clone $heldItem;

		$ev = new EntityDamageByEntityEvent($this, $entity, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $heldItem->getAttackPoints());
		$reach = $this->canInteractWithEntity($entity);
		if(!$reach){
			$this->logger->debug("Cancelled attack of entity " . $entity->getId() . " due to not currently being interactable");
			$ev->cancel();
		}elseif($this->isSpectator() || ($entity instanceof Player && !$this->server->getConfigGroup()->getConfigBool(ServerProperties::PVP))){
			$ev->cancel();
		}

		$meleeEnchantmentDamage = 0;
		/** @var EnchantmentInstance[] $meleeEnchantments */
		$meleeEnchantments = [];
		foreach($heldItem->getEnchantments() as $enchantment){
			$type = $enchantment->getType();
			if($type instanceof MeleeWeaponEnchantment && $type->isApplicableTo($entity)){
				if($type::class === KnockbackEnchantment::class){
					// The old second impulse halved the base impulse before adding the enchantment.
					$ev->setKnockBack(($ev->getKnockBack() + $enchantment->getLevel()) * 0.5);
					continue;
				}
				$meleeEnchantmentDamage += $type->getDamageBonus($enchantment->getLevel());
				$meleeEnchantments[] = $enchantment;
			}
		}
		$ev->setModifier($meleeEnchantmentDamage, EntityDamageEvent::MODIFIER_WEAPON_ENCHANTMENTS);

		if(!$this->isSprinting() && !$this->isFlying() && $this->fallDistance > 0 && !$this->effectManager->has(VanillaEffects::BLINDNESS()) && !$this->isUnderwater()){
			$ev->setModifier($ev->getFinalDamage() / 2, EntityDamageEvent::MODIFIER_CRITICAL);
		}

		$trace?->track($ev, $reach);
		$entity->attack($ev);
		$this->broadcastAnimation(new ArmSwingAnimation($this), $this->getViewers());

		if($trace !== null && $ev->isCancelled()){
			$trace->finish($trace->reason, $ev);
		}
		if($ev->isCancelled() && $entity instanceof Player && $ev->getModifier(EntityDamageEvent::MODIFIER_PREVIOUS_DAMAGE_COOLDOWN) < 0){
			return false;
		}
		$soundPos = $entity->getPosition()->add(0, $entity->size->getHeight() / 2, 0);
		if($ev->isCancelled()){
			$this->getWorld()->addSound($soundPos, new EntityAttackNoDamageSound());
			return false;
		}
		$this->getWorld()->addSound($soundPos, new EntityAttackSound());

		if($ev->getModifier(EntityDamageEvent::MODIFIER_CRITICAL) > 0 && $entity instanceof Living){
			$entity->broadcastAnimation(new CriticalHitAnimation($entity));
		}
		if($ev->getModifier(EntityDamageEvent::MODIFIER_WEAPON_ENCHANTMENTS) > 0 && $entity instanceof Living){
			$entity->broadcastAnimation(new MagicHitAnimation($entity));
		}

		foreach($meleeEnchantments as $enchantment){
			$type = $enchantment->getType();
			assert($type instanceof MeleeWeaponEnchantment);
			$type->onPostAttack($this, $entity, $enchantment->getLevel());
		}

		if($this->isAlive()){
			//An attack event handler might kill us while attacking another mob, which would mean we'd
			//already have dropped the inventory by the time we reached here.
			$returnedItems = [];
			$heldItem->onAttackEntity($entity, $returnedItems);
			$this->returnItemsFromAction($oldItem, $heldItem, $returnedItems);

			$this->hungerManager->exhaust(0.1, EntityExhaustEvent::CAUSE_ATTACK);
		}

		// An accepted hit can apply knockback and hurt animation even at zero damage.
		$this->networkSession?->flushLatencySensitiveOutput();
		if($entity instanceof Player && $entity !== $this){
			$entity->networkSession?->flushLatencySensitiveOutput(true);
		}
		$trace?->finish("accepted", $ev, $this->networkSession, $entity instanceof Player && $entity !== $this ? $entity->networkSession : null);

		return true;
	}

	/**
	 * Performs actions associated with the attack action (left-click) without a target entity.
	 * Under normal circumstances, this will just play the no-damage attack sound and the arm-swing animation.
	 */
	public function missSwing() : void{
		$ev = new PlayerMissSwingEvent($this);
		$ev->call();
		if(!$ev->isCancelled()){
			$this->broadcastSound(new EntityAttackNoDamageSound());
			$this->broadcastAnimation(new ArmSwingAnimation($this), $this->getViewers());
		}
	}

	/**
	 * Interacts with the given entity using the currently-held item.
	 */
	public function interactEntity(Entity $entity, Vector3 $clickPos) : bool{
		$ev = new PlayerEntityInteractEvent($this, $entity, $clickPos);

		if(!$this->canInteractWithEntity($entity)){
			$this->logger->debug("Cancelled interaction with entity " . $entity->getId() . " due to not currently being interactable");
			$ev->cancel();
		}

		$ev->call();

		$item = $this->getMainHandItem();
		$oldItem = clone $item;
		if(!$ev->isCancelled()){
			if($item->onInteractEntity($this, $entity, $clickPos)){
				if($this->hasFiniteResources() && !$item->equalsExact($oldItem) && $oldItem->equalsExact($this->getMainHandItem())){
					if($item instanceof Durable && $item->isBroken()){
						$this->broadcastSound(new ItemBreakSound());
					}
					$this->setMainHandItem($item);
				}
			}
			return $entity->onInteract($this, $clickPos);
		}
		return false;
	}

	public function toggleSprint(bool $sprint) : bool{
		if($sprint === $this->sprinting){
			return true;
		}
		$ev = new PlayerToggleSprintEvent($this, $sprint);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		$this->setSprinting($sprint);
		return true;
	}

	public function toggleSneak(bool $sneak, bool $sneakPressed = true) : bool{
		if($sneak === $this->sneaking && $sneakPressed === $this->sneakPressed){
			return true;
		}
		$this->setSneakPressed($sneakPressed);

		$ev = new PlayerToggleSneakEvent($this, $sneak, $sneakPressed);
		if($sneak === $this->sneaking){
			$ev->cancel();
		}
		$ev->call();

		if($ev->isCancelled()){
			return false;
		}
		$this->setSneaking($sneak);
		return true;
	}

	public function toggleFlight(bool $fly) : bool{
		if($fly === $this->flying){
			return true;
		}
		$ev = new PlayerToggleFlightEvent($this, $fly);
		if(!$this->allowFlight){
			$ev->cancel();
		}
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		$this->setFlying($fly);
		return true;
	}

	public function toggleGlide(bool $glide) : bool{
		if($glide === $this->gliding){
			return true;
		}
		$ev = new PlayerToggleGlideEvent($this, $glide);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		$this->setGliding($glide);
		return true;
	}

	public function toggleSwim(bool $swim) : bool{
		if($swim === $this->swimming){
			return true;
		}
		$ev = new PlayerToggleSwimEvent($this, $swim);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		$this->setSwimming($swim);
		return true;
	}

	public function emote(string $emoteId) : void{
		$currentTick = $this->server->getTick();
		if($currentTick - $this->lastEmoteTick > 5){
			$this->lastEmoteTick = $currentTick;
			$event = new PlayerEmoteEvent($this, $emoteId);
			$event->call();
			if(!$event->isCancelled()){
				$emoteId = $event->getEmoteId();
				parent::emote($emoteId);
			}
		}
	}

	/**
	 * Drops an item on the ground in front of the player.
	 */
	public function dropItem(Item $item) : void{
		$this->getWorld()->dropItem($this->location->add(0, 1.3, 0), $item, $this->getDirectionVector()->multiply(0.4), 40);
		$this->broadcastAnimation(new ArmSwingAnimation($this), $this->getViewers());
	}

	/**
	 * Adds a title text to the user's screen, with an optional subtitle.
	 *
	 * @param int $fadeIn  Duration in ticks for fade-in. If -1 is given, client-sided defaults will be used.
	 * @param int $stay    Duration in ticks to stay on screen for
	 * @param int $fadeOut Duration in ticks for fade-out.
	 */
	public function sendTitle(string $title, string $subtitle = "", int $fadeIn = -1, int $stay = -1, int $fadeOut = -1) : void{
		$this->setTitleDuration($fadeIn, $stay, $fadeOut);
		if($subtitle !== ""){
			$this->sendSubTitle($subtitle);
		}
		$this->getNetworkSession()->onTitle($title);
	}

	/**
	 * Sets the subtitle message, without sending a title.
	 */
	public function sendSubTitle(string $subtitle) : void{
		$this->getNetworkSession()->onSubTitle($subtitle);
	}

	/**
	 * Adds small text to the user's screen.
	 */
	public function sendActionBarMessage(string $message) : void{
		$this->getNetworkSession()->onActionBar($message);
	}

	/**
	 * Removes the title from the client's screen.
	 */
	public function removeTitles() : void{
		$this->getNetworkSession()->onClearTitle();
	}

	/**
	 * Resets the title duration settings to defaults and removes any existing titles.
	 */
	public function resetTitles() : void{
		$this->getNetworkSession()->onResetTitleOptions();
	}

	/**
	 * Sets the title duration.
	 *
	 * @param int $fadeIn  Title fade-in time in ticks.
	 * @param int $stay    Title stay time in ticks.
	 * @param int $fadeOut Title fade-out time in ticks.
	 */
	public function setTitleDuration(int $fadeIn, int $stay, int $fadeOut) : void{
		if($fadeIn >= 0 && $stay >= 0 && $fadeOut >= 0){
			$this->getNetworkSession()->onTitleDuration(min($fadeIn, Limits::INT32_MAX), min($stay, Limits::INT32_MAX), min($fadeOut, Limits::INT32_MAX));
		}
	}

	/**
	 * Sends a direct chat message to a player
	 */
	public function sendMessage(Translatable|string $message) : void{
		$this->getNetworkSession()->onChatMessage($message);
	}

	public function sendJukeboxPopup(Translatable|string $message) : void{
		$this->getNetworkSession()->onJukeboxPopup($message);
	}

	/**
	 * Sends a popup message to the player
	 *
	 * TODO: add translation type popups
	 */
	public function sendPopup(string $message) : void{
		$this->getNetworkSession()->onPopup($message);
	}

	public function sendTip(string $message) : void{
		$this->getNetworkSession()->onTip($message);
	}

	/**
	 * Sends a toast message to the player, or queue to send it if a toast message is already shown.
	 */
	public function sendToastNotification(string $title, string $body) : void{
		$this->getNetworkSession()->onToastNotification($title, $body);
	}

	/**
	 * Sends a Form to the player, or queue to send it if a form is already open.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function sendForm(Form $form) : void{
		$id = $this->formIdCounter++;
		if($this->getNetworkSession()->onFormSent($id, $form)){
			$this->forms[$id] = $form;
		}
	}

	public function onFormSubmit(int $formId, mixed $responseData) : bool{
		if(!isset($this->forms[$formId])){
			$this->logger->debug("Got unexpected response for form $formId");
			return false;
		}

		$form = $this->forms[$formId];
		unset($this->forms[$formId]);
		try{
			$form->handleResponse($this, $responseData);
		}catch(FormValidationException $e){
			$this->logger->critical("Failed to validate form " . get_class($form) . ": " . $e->getMessage());
			$this->logger->logException($e);
		}

		return true;
	}

	/**
	 * @internal
	 * Returns whether the server is waiting for a response for a form with the given ID.
	 */
	public function hasPendingForm(int $formId) : bool{
		return isset($this->forms[$formId]);
	}

	/**
	 * Closes the current viewing form and forms in queue.
	 */
	public function closeAllForms() : void{
		$this->forms = [];
		$this->getNetworkSession()->onCloseAllForms();
	}

	public function getNpcDialogue() : ?NpcDialogueSession{
		return $this->networkSession?->getNpcDialogueControllerIfCreated()?->getActive();
	}

	/**
	 * Transfers a player to another server.
	 *
	 * @param string                   $address The IP address or hostname of the destination server
	 * @param int                      $port    The destination port, defaults to 19132
	 * @param Translatable|string|null $message Message to show in the console when closing the player, null will use the default message
	 *
	 * @return bool if transfer was successful.
	 */
	public function transfer(string $address, int $port = 19132, Translatable|string|null $message = null) : bool{
		$ev = new PlayerTransferEvent($this, $address, $port, $message ?? KnownTranslationFactory::quark_disconnect_transfer());
		$ev->call();
		if(!$ev->isCancelled()){
			$this->getNetworkSession()->transfer($ev->getAddress(), $ev->getPort(), $ev->getMessage());
			return true;
		}

		return false;
	}

	/**
	 * Kicks a player from the server
	 *
	 * @param Translatable|string      $reason                  Shown in the server log - this should be a short one-line message
	 * @param Translatable|string|null $quitMessage             Message to broadcast to online players (null will use default)
	 * @param Translatable|string|null $disconnectScreenMessage Shown on the player's disconnection screen (null will use the reason)
	 */
	public function kick(Translatable|string $reason = "", Translatable|string|null $quitMessage = null, Translatable|string|null $disconnectScreenMessage = null) : bool{
		$ev = new PlayerKickEvent($this, $reason, $quitMessage ?? $this->getLeaveMessage(), $disconnectScreenMessage);
		$ev->call();
		if(!$ev->isCancelled()){
			$reason = $ev->getDisconnectReason();
			if($reason === ""){
				$reason = KnownTranslationFactory::disconnectionScreen_noReason();
			}
			$disconnectScreenMessage = $ev->getDisconnectScreenMessage() ?? $reason;
			if($disconnectScreenMessage === ""){
				$disconnectScreenMessage = KnownTranslationFactory::disconnectionScreen_noReason();
			}
			$this->disconnect($reason, $ev->getQuitMessage(), $disconnectScreenMessage);

			return true;
		}

		return false;
	}

	/**
	 * Removes the player from the server. This cannot be cancelled.
	 * This is used for remote disconnects and for uninterruptible disconnects (for example, when the server shuts down).
	 *
	 * Note for plugin developers: Prefer kick() instead of this method.
	 * That way other plugins can have a say in whether the player is removed or not.
	 *
	 * Note for internals developers: Do not call this from network sessions. It will cause a feedback loop.
	 *
	 * @param Translatable|string      $reason                  Shown in the server log - this should be a short one-line message
	 * @param Translatable|string|null $quitMessage             Message to broadcast to online players (null will use default)
	 * @param Translatable|string|null $disconnectScreenMessage Shown on the player's disconnection screen (null will use the reason)
	 */
	public function disconnect(Translatable|string $reason, Translatable|string|null $quitMessage = null, Translatable|string|null $disconnectScreenMessage = null) : void{
		$this->camera?->resetForContext(disconnect: true);
		if(!$this->isConnected()){
			return;
		}

		$this->getNetworkSession()->onPlayerDestroyed($reason, $disconnectScreenMessage ?? $reason);
		$this->onPostDisconnect($reason, $quitMessage);
	}

	/**
	 * @internal
	 * This method executes post-disconnect actions and cleanups.
	 *
	 * @param Translatable|string      $reason      Shown in the server log - this should be a short one-line message
	 * @param Translatable|string|null $quitMessage Message to broadcast to online players (null will use default)
	 */
	public function onPostDisconnect(Translatable|string $reason, Translatable|string|null $quitMessage) : void{
		$this->camera?->resetForContext(disconnect: true);
		if($this->isConnected()){
			throw new \LogicException("Player is still connected");
		}
		$this->scoreboard?->close();

		//prevent the player receiving their own disconnect message
		$this->server->unsubscribeFromAllBroadcastChannels($this);

		$this->removeCurrentWindow();

		$ev = new PlayerQuitEvent($this, $quitMessage ?? $this->getLeaveMessage(), $reason);
		$ev->call();
		if(($quitMessage = $ev->getQuitMessage()) !== ""){
			$this->server->broadcastMessage($quitMessage);
		}
		$this->save();

		$this->spawned = false;

		$this->stopSleep();
		$this->blockBreakHandler = null;
		$this->despawnFromAll();

		$this->server->removeOnlinePlayer($this);

		foreach($this->server->getOnlinePlayers() as $player){
			if(!$player->canSee($this)){
				$player->showPlayer($this);
			}
		}
		$this->hiddenPlayers = [];

		if($this->location->isValid()){
			foreach($this->usedChunks as $index => $status){
				World::getXZ($index, $chunkX, $chunkZ);
				$this->unloadChunk($chunkX, $chunkZ);
			}
		}
		if(count($this->usedChunks) !== 0){
			throw new AssumptionFailedError("Previous loop should have cleared this array");
		}
		$this->loadQueue = [];

		$this->removeCurrentWindow();
		$this->removePermanentWindows();

		$this->perm->getPermissionRecalculationCallbacks()->clear();

		$this->flagForDespawn();
	}

	protected function onDispose() : void{
		$this->disconnect("Player destroyed");
		$this->inventory->getListeners()->remove($this->itemHeldListener);
		$this->cursorInventory->removeAllWindows();
		$this->craftingGrid->removeAllWindows();
		parent::onDispose();
	}

	protected function destroyCycles() : void{
		$this->scoreboard?->close();
		$this->scoreboard = null;
		$this->camera?->resetForContext(disconnect: true);
		$this->camera = null;
		unset($this->itemHeldListener);
		$this->forms = [];
		$this->networkSession = null;
		unset($this->cursorInventory);
		unset($this->craftingGrid);
		$this->spawnPosition = null;
		$this->deathPosition = null;
		$this->blockBreakHandler = null;
		parent::destroyCycles();
	}

	/**
	 * @return mixed[]
	 */
	public function __debugInfo() : array{
		return [];
	}

	public function __destruct(){
		parent::__destruct();
		$this->logger->debug("Destroyed by garbage collector");
	}

	public function canSaveWithChunk() : bool{
		return false;
	}

	public function setCanSaveWithChunk(bool $value) : void{
		throw new \BadMethodCallException("Players can't be saved with chunks");
	}

	public function getSaveData() : CompoundTag{
		$nbt = $this->saveNBT();

		$nbt->setString(self::TAG_LAST_KNOWN_XUID, $this->xuid);

		if($this->location->isValid()){
			$nbt->setString(self::TAG_LEVEL, $this->getWorld()->getFolderName());
		}

		if($this->hasValidCustomSpawn()){
			$spawn = $this->getSpawn();
			$nbt->setString(self::TAG_SPAWN_WORLD, $spawn->getWorld()->getFolderName());
			$nbt->setInt(self::TAG_SPAWN_X, $spawn->getFloorX());
			$nbt->setInt(self::TAG_SPAWN_Y, $spawn->getFloorY());
			$nbt->setInt(self::TAG_SPAWN_Z, $spawn->getFloorZ());
		}

		if($this->deathPosition !== null && $this->deathPosition->isValid()){
			$nbt->setString(self::TAG_DEATH_WORLD, $this->deathPosition->getWorld()->getFolderName());
			$nbt->setInt(self::TAG_DEATH_X, $this->deathPosition->getFloorX());
			$nbt->setInt(self::TAG_DEATH_Y, $this->deathPosition->getFloorY());
			$nbt->setInt(self::TAG_DEATH_Z, $this->deathPosition->getFloorZ());
		}

		$nbt->setInt(self::TAG_GAME_MODE, GameModeIdMap::getInstance()->toId($this->gamemode));
		$nbt->setLong(self::TAG_FIRST_PLAYED, $this->firstPlayed);
		$nbt->setLong(self::TAG_LAST_PLAYED, (int) floor(microtime(true) * 1000));

		return $nbt;
	}

	/**
	 * Handles player data saving. The promise resolves once the data has been written or the save has failed.
	 *
	 * @phpstan-return Promise<null>
	 */
	public function save() : Promise{
		return $this->server->saveOfflinePlayerData($this->username, $this->getSaveData());
	}

	protected function onDeath() : void{
		$this->camera?->resetForContext();
		//Crafting grid must always be evacuated even if keep-inventory is true. This dumps the contents into the
		//main inventory and drops the rest on the ground.
		$this->removeCurrentWindow();

		$this->setDeathPosition($this->getPosition());

		$ev = new PlayerDeathEvent($this, $this->getDrops(), $this->getXpDropAmount(), null);
		$ev->call();

		if(!$ev->getKeepInventory()){
			foreach($ev->getDrops() as $item){
				$this->getWorld()->dropItem($this->location, $item);
			}

			$clearInventory = fn(Inventory $inventory) => $inventory->setContents(array_filter($inventory->getContents(), fn(Item $item) => $item->keepOnDeath()));
			$this->hotbar->setSelectedIndex(0);
			$clearInventory($this->inventory);
			$clearInventory($this->armorInventory);
			$clearInventory($this->offHandInventory);
		}

		if(!$ev->getKeepXp()){
			$this->getWorld()->dropExperience($this->location, $ev->getXpDropAmount());
			$this->xpManager->setXpAndProgress(0, 0.0);
		}

		if($ev->getDeathMessage() !== ""){
			$this->server->broadcastMessage($ev->getDeathMessage());
		}

		$this->startDeathAnimation();

		$this->getNetworkSession()->onServerDeath($ev->getDeathScreenMessage());
	}

	protected function onDeathUpdate(int $tickDiff) : bool{
		parent::onDeathUpdate($tickDiff);
		return false; //never flag players for despawn
	}

	public function respawn() : void{
		if($this->server->isHardcore()){
			if($this->kick(KnownTranslationFactory::quark_disconnect_ban(KnownTranslationFactory::quark_disconnect_ban_hardcore()))){ //this allows plugins to prevent the ban by cancelling PlayerKickEvent
				$this->server->getNameBans()->addBan($this->getName(), "Died in hardcore mode");
			}
			return;
		}

		$this->actuallyRespawn();
	}

	protected function actuallyRespawn() : void{
		$this->camera?->resetForContext();
		if($this->respawnLocked){
			return;
		}
		$this->respawnLocked = true;

		$this->logger->debug("Waiting for safe respawn position to be located");
		$spawn = $this->getSpawn();
		$spawn->getWorld()->requestSafeSpawn($spawn)->observe(
			function(Position $safeSpawn) : void{
				if(!$this->isConnected()){
					return;
				}
				$this->logger->debug("Respawn position located, completing respawn");
				$ev = new PlayerRespawnEvent($this, $safeSpawn);
				$spawnPosition = $ev->getRespawnPosition();
				$spawnBlock = $spawnPosition->getWorld()->getBlock($spawnPosition);
				if($spawnBlock instanceof RespawnAnchor){
					if($spawnBlock->getCharges() > 0){
						$spawnPosition->getWorld()->setBlock($spawnPosition, $spawnBlock->setCharges($spawnBlock->getCharges() - 1));
						$spawnPosition->getWorld()->addSound($spawnPosition, new RespawnAnchorDepleteSound());
					}else{
						$defaultSpawn = $this->server->getWorldManager()->getDefaultWorld()?->getSpawnLocation();
						if($defaultSpawn !== null){
							$this->setSpawn($defaultSpawn);
							$ev->setRespawnPosition($defaultSpawn);
							$this->sendMessage(KnownTranslationFactory::tile_respawn_anchor_notValid()->prefix(TextFormat::GRAY));
						}
					}
				}
				$ev->call();

				$respawnPosition = $ev->getRespawnPosition();
				if(!$respawnPosition->isValid()){
					if(!$safeSpawn->isValid()){
						$this->getNetworkSession()->disconnectWithError(KnownTranslationFactory::quark_disconnect_error_respawn());
						return;
					}
					$respawnPosition = $safeSpawn;
				}
				$realSpawn = Position::fromObject($respawnPosition->add(0.5, 0, 0.5), $respawnPosition->getWorld());
				$this->teleport($realSpawn);

				$this->setSprinting(false);
				$this->setSneaking(false);
				$this->setFlying(false);

				$this->extinguish(EntityExtinguishEvent::CAUSE_RESPAWN);
				$this->setAirSupplyTicks($this->getMaxAirSupplyTicks());
				$this->deadTicks = 0;
				$this->noDamageTicks = 60;

				$this->effectManager->clear();
				$this->setHealth($this->getMaxHealth());

				foreach($this->attributeMap->getAll() as $attr){
					if($attr->getId() === Attribute::EXPERIENCE || $attr->getId() === Attribute::EXPERIENCE_LEVEL){ //we have already reset both of those if needed when the player died
						continue;
					}
					$attr->resetToDefault();
				}

				$this->spawnToAll();
				$this->scheduleUpdate();

				$this->getNetworkSession()->onServerRespawn();
				$this->respawnLocked = false;
			},
			function(\Throwable $e) : void{
				if(!$e instanceof CancelledException){
					$this->logger->logException($e);
				}
				if($this->isConnected()){
					$this->getNetworkSession()->disconnectWithError(KnownTranslationFactory::quark_disconnect_error_respawn());
				}
			}
		);
	}

	protected function applyPostDamageEffects(EntityDamageEvent $source) : void{
		parent::applyPostDamageEffects($source);

		$this->hungerManager->exhaust(0.1, EntityExhaustEvent::CAUSE_DAMAGE);
	}

	public function kill() : void{
		// A quit player lingers in the world until its despawn, but its inventory is already saved, so death drops would duplicate it.
		if(!$this->spawned && !$this->isConnected()){
			return;
		}
		parent::kill();
	}

	public function attack(EntityDamageEvent $source) : void{
		if(!$this->isAlive()){
			return;
		}

		if($this->isCreative()
			&& $source->getCause() !== EntityDamageEvent::CAUSE_SUICIDE
		){
			$source->cancel();
		}elseif($this->allowFlight && $source->getCause() === EntityDamageEvent::CAUSE_FALL){
			$source->cancel();
		}

		parent::attack($source);
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);

		$properties->setGenericFlag(EntityMetadataFlags::ACTION, $this->startAction > -1);
		$properties->setGenericFlag(EntityMetadataFlags::HAS_COLLISION, $this->hasBlockCollision());

		$properties->setPlayerFlag(PlayerMetadataFlags::SLEEP, $this->sleeping !== null);
		if($this->sleeping !== null){
			//this should only be sent when the player enters the bed, as of 1.26.??
			//previously we were setting this to 0,0,0 if the player wasn't sleeping, but that now causes the player to
			//teleport to that position temporarily when leaving the bed. Bugrock moment...
			$properties->setBlockPos(EntityMetadataProperties::PLAYER_BED_POSITION, BlockPosition::fromVector3($this->sleeping));
		}

		if($this->deathPosition !== null && $this->deathPosition->world === $this->location->world){
			$properties->setBlockPos(EntityMetadataProperties::PLAYER_DEATH_POSITION, BlockPosition::fromVector3($this->deathPosition));
			$properties->setInt(EntityMetadataProperties::PLAYER_DEATH_DIMENSION, $this->getWorld()->getDimension()->networkId);
			$properties->setByte(EntityMetadataProperties::PLAYER_HAS_DIED, 1);
		}else{
			$properties->setBlockPos(EntityMetadataProperties::PLAYER_DEATH_POSITION, new BlockPosition(0, 0, 0));
			$properties->setInt(EntityMetadataProperties::PLAYER_DEATH_DIMENSION, DimensionIds::OVERWORLD);
			$properties->setByte(EntityMetadataProperties::PLAYER_HAS_DIED, 0);
		}
	}

	public function sendData(?array $targets, ?array $data = null) : void{
		if($targets === null){
			$targets = $this->getViewers();
			$targets[] = $this;
		}
		parent::sendData($targets, $data);
	}

	public function broadcastAnimation(Animation $animation, ?array $targets = null) : void{
		if($this->spawned && $targets === null){
			$targets = $this->getViewers();
			$targets[] = $this;
		}
		parent::broadcastAnimation($animation, $targets);
	}

	public function broadcastSound(Sound $sound, ?array $targets = null) : void{
		if($this->spawned && $targets === null){
			$targets = $this->getViewers();
			$targets[] = $this;
		}
		parent::broadcastSound($sound, $targets);
	}

	/**
	 * TODO: remove this
	 */
	protected function sendPosition(Vector3 $pos, ?float $yaw = null, ?float $pitch = null, int $mode = MovePlayerPacket::MODE_NORMAL) : void{
		$this->getNetworkSession()->syncMovement($pos, $yaw, $pitch, $mode);

		$this->ySize = 0;
	}

	public function teleport(Vector3 $pos, ?float $yaw = null, ?float $pitch = null) : bool{
		if(parent::teleport($pos, $yaw, $pitch)){

			$wasClosing = $this->closingInventoryForTeleport;
			$this->closingInventoryForTeleport = true;
			try{
				$this->removeCurrentWindow();
			}finally{
				$this->closingInventoryForTeleport = $wasClosing;
			}
			$this->stopSleep();

			$this->sendPosition($this->location, $this->location->yaw, $this->location->pitch, MovePlayerPacket::MODE_TELEPORT);
			$this->broadcastMovement(true);

			$this->spawnToAll();

			$this->resetFallDistance();
			$this->nextChunkOrderRun = 0;
			if($this->spawnChunkLoadCount !== -1 || $this->getNetworkSession()->isChangingDimension()){
				$this->spawnChunkLoadCount = 0;
				$this->pendingSpawnChunks = [];
			}
			$this->blockBreakHandler = null;

			//TODO: workaround for player last pos not getting updated
			//Entity::updateMovement() normally handles this, but it's overridden with an empty function in Player
			$this->resetLastMovements();

			return true;
		}

		return false;
	}

	protected function addDefaultWindows() : void{
		$this->cursorInventory = new SimpleInventory(1);
		$this->craftingGrid = new CraftingGrid(CraftingGrid::SIZE_SMALL);

		$this->addPermanentWindows([
			new PlayerInventoryWindow($this, $this->inventory, PlayerInventoryType::INVENTORY),
			new PlayerInventoryWindow($this, $this->armorInventory, PlayerInventoryType::ARMOR),
			new PlayerInventoryWindow($this, $this->cursorInventory, PlayerInventoryType::CURSOR),
			new PlayerInventoryWindow($this, $this->offHandInventory, PlayerInventoryType::OFFHAND),
			new PlayerInventoryWindow($this, $this->craftingGrid, PlayerInventoryType::CRAFTING),
		]);
	}

	public function getCursorInventory() : Inventory{
		return $this->cursorInventory;
	}

	public function getCraftingGrid() : CraftingGrid{
		return $this->craftingGrid;
	}

	/**
	 * Returns the creative inventory shown to the player.
	 * Unless changed by a plugin, this is usually the same for all players.
	 */
	public function getCreativeInventory() : CreativeInventory{
		return $this->creativeInventory;
	}

	/**
	 * To set a custom creative inventory, you need to make a clone of a CreativeInventory instance.
	 */
	public function setCreativeInventory(CreativeInventory $inventory) : void{
		$this->creativeInventory = $inventory;
		if($this->spawned && $this->isConnected()){
			$this->getNetworkSession()->getInvManager()?->syncCreative();
		}
	}

	/**
	 * Moves everything out of the crafting grid, cursor and any temporary window back into the inventory, dropping
	 * what doesn't fit. Called whenever the player's inventory screen closes.
	 */
	private function doCloseInventory(?InventoryWindow $currentWindow) : void{
		if($this->evacuatingInventories){
			return;
		}
		$this->evacuatingInventories = true;
		try{
			$mainWindow = $this->permanentWindows[PlayerInventoryType::INVENTORY->name] ?? null;
			if($mainWindow === null){
				return;
			}
			$windows = [];
			foreach([PlayerInventoryType::CRAFTING, PlayerInventoryType::CURSOR] as $type){
				if(isset($this->permanentWindows[$type->name])){
					$windows[] = $this->permanentWindows[$type->name];
				}
			}
			if($currentWindow instanceof TemporaryInventoryWindow){
				$windows[] = $currentWindow;
			}

			$virtual = $currentWindow instanceof VirtualInventoryWindow;
			$builder = new TransactionBuilder();
			$dropActions = [];
			foreach($windows as $window){
				$contents = $window->getInventory()->getContents();

				if(count($contents) > 0){
					$drops = $builder->getActionBuilder($mainWindow)->addItem(...$contents);
					foreach($drops as $drop){
						$builder->addAction($dropActions[] = self::cleanupDropAction($drop, $virtual));
					}

					$builder->getActionBuilder($window)->clearAll();
				}
			}

			$actions = $builder->generateActions();
			if(count($actions) !== 0){
				$transaction = new class($this, $actions, $virtual) extends InventoryTransaction{
					public bool $eventCancelled = false;

					/** @param array<int, \quark\inventory\transaction\action\InventoryAction> $actions */
					public function __construct(Player $player, array $actions, private bool $virtual){
						parent::__construct($player, $actions);
					}

					protected function callExecuteEvent() : bool{
						$this->eventCancelled = !$this->virtual && !parent::callExecuteEvent();
						return !$this->eventCancelled;
					}
				};
				try{
					$transaction->execute();
					$this->logger->debug("Successfully evacuated items from temporary inventories");
				}catch(TransactionCancelledException|TransactionValidationException $e){
					if($transaction->eventCancelled){
						//menus rely on this to keep their display items from reaching the player
						$this->logger->debug("Plugin cancelled transaction evacuating items from temporary inventories; items will be destroyed");
						foreach($windows as $window){
							$window->getInventory()->clearAll();
						}
						return;
					}
					//a refused overflow drop must not cost the items that fit
					$this->logger->debug("Rebuilding inventory cleanup after a refused drop or a plugin changed its inputs: " . $e->getMessage());
					foreach($windows as $window){
						$inventory = $window->getInventory();
						$contents = $inventory->getContents();
						$inventory->clearAll();
						foreach($mainWindow->getInventory()->addItem(...$contents) as $drop){
							$action = null;
							foreach($dropActions as $k => $dropAction){
								if($dropAction->getTargetItem()->equalsExact($drop)){
									$action = $dropAction;
									unset($dropActions[$k]);
									break;
								}
							}
							$action ??= self::cleanupDropAction($drop, $virtual);
							if($action->onPreExecute($this)){
								$action->execute($this);
							}
						}
					}
				}
			}
		}finally{
			$this->evacuatingInventories = false;
		}
	}

	/**
	 * A drop that asks its plugins only once, so a cleanup rebuilt after a refused drop can't offer the same items
	 * again: a plugin that keeps the items of drops it cancels would get them twice.
	 */
	private static function cleanupDropAction(Item $item, bool $virtual) : DropItemAction{
		if($virtual){
			// Returning items already owned by the player must not be vetoed by a drop listener.
			return new class($item) extends DropItemAction{
				public function onPreExecute(Player $source) : bool{
					return true;
				}
			};
		}
		return new class($item) extends DropItemAction{
			private ?bool $allowed = null;

			public function onPreExecute(Player $source) : bool{
				return $this->allowed ??= parent::onPreExecute($source);
			}
		};
	}

	/**
	 * Returns the window the player is currently viewing, like a chest or furnace, or null if none is open. The player's
	 * own inventories are always open and never returned here, see getPermanentWindow() for those.
	 */
	public function getCurrentWindow() : ?InventoryWindow{
		return $this->currentWindow;
	}

	/**
	 * Opens a window to the player, closing the current one. Returns false if it couldn't be opened, e.g. the open event
	 * was cancelled or an event handler opened another window first.
	 *
	 * Windows can't be reused, create a new one each time.
	 *
	 * @throws \InvalidArgumentException if the window belongs to someone else, or its inventory is already open
	 */
	public function setCurrentWindow(InventoryWindow $window) : bool{
		if($window === $this->currentWindow){
			return true;
		}
		if($window->getViewer() !== $this){
			throw new \InvalidArgumentException("Cannot reuse InventoryWindow instances, please create a new one for each player");
		}
		if($window instanceof PlayerInventoryWindow){
			throw new \InvalidArgumentException("Player inventory windows are always open");
		}
		if($window instanceof VirtualInventoryWindow && (!$window->getInventory()->canOpenWindow() || !$this->canOpenVirtualInventory())){
			return false;
		}
		$inventoryManager = $this->getNetworkSession()->getInvManager() ?? throw new \InvalidArgumentException("Player cannot open inventories in this state");
		$inventory = $window->getInventory();
		$inventories = $inventory instanceof CombinedInventoryProxy ? [$inventory, ...$inventory->getBackingInventories()] : [$inventory];
		foreach($inventories as $backing){
			$openWindow = $inventoryManager->getInventoryWindow($backing);
			if($openWindow !== null && $openWindow !== $this->currentWindow){
				//one inventory can only be tracked once per player, a second window would desync its slots
				throw new \InvalidArgumentException("This inventory is already open in another of the player's windows");
			}
		}

		$previousWindow = $this->currentWindow;
		$ev = new InventoryOpenEvent($window);
		$ev->call();
		if($ev->isCancelled() || $this->currentWindow !== $previousWindow || !$this->isConnected()){
			return false;
		}

		$this->removeCurrentWindow();
		if($this->currentWindow !== null || !$this->isConnected() ||
			($window instanceof VirtualInventoryWindow && (!$window->getInventory()->canOpenWindow() || !$this->canOpenVirtualInventory()))){
			//a close event handler opened something else or kicked the player, opening ours now would leak that window
			return false;
		}
		$inventoryManager = $this->getNetworkSession()->getInvManager();
		if($inventoryManager === null){
			return false;
		}

		$this->logger->debug("Opening inventory window " . get_class($window) . "#" . spl_object_id($window));
		$this->currentWindow = $window;
		$window->onOpen();
		if($this->currentWindow !== $window || !$this->isConnected()){
			return false;
		}
		$inventoryManager->onCurrentWindowChange($window);
		return $this->currentWindow === $window && $this->isConnected();
	}

	public function removeCurrentWindow() : void{
		$this->closeCurrentWindow(null);
	}

	/** @internal */
	public function closeVirtualInventoryWindow(VirtualInventoryWindow $window, VirtualContainerCloseCause $cause) : void{
		if($this->currentWindow === $window){
			$this->closeCurrentWindow($cause);
		}
	}

	private function canOpenVirtualInventory() : bool{
		return !$this->evacuatingInventories && !$this->closingInventoryForTeleport &&
			$this->spawned && $this->isAlive() && $this->isConnected() && !$this->isSpectator() &&
			$this->getNetworkSession()->canOpenVirtualInventory();
	}

	private function closeCurrentWindow(?VirtualContainerCloseCause $cause) : void{
		$window = $this->currentWindow;
		if($window instanceof VirtualInventoryWindow && !$window->beginClose($cause ?? VirtualContainerCloseCause::SERVER_REQUESTED)){
			return;
		}
		try{
			$this->doCloseInventory($window);
		}catch(\Throwable $e){
			if(!$window instanceof VirtualInventoryWindow){
				throw $e;
			}
			$this->logger->logException($e);
		}
		if($window === null || $this->currentWindow !== $window){
			//nothing to close, or an event handler during the clean-up already closed or replaced it
			return;
		}
		$this->logger->debug("Closing inventory window " . get_class($window) . "#" . spl_object_id($window));
		$this->currentWindow = null;
		$window->onClose();
		try{
			$this->getNetworkSession()->getInvManager()?->onCurrentWindowRemove();
		}finally{
			try{
				(new InventoryCloseEvent($window))->call();
			}finally{
				if($window instanceof VirtualInventoryWindow){
					$window->notifyClose();
				}
			}
		}
	}

	/**
	 * @param PlayerInventoryWindow[] $windows
	 */
	protected function addPermanentWindows(array $windows) : void{
		foreach($windows as $window){
			$type = $window->getType()->name;
			if(isset($this->permanentWindows[$type])){
				throw new \InvalidArgumentException("A permanent window of type $type is already open");
			}
			$window->onOpen();
			$this->permanentWindows[$type] = $window;
		}
	}

	protected function removePermanentWindows() : void{
		foreach($this->permanentWindows as $window){
			$window->onClose();
		}
		$this->permanentWindows = [];
	}

	/**
	 * Returns the windows of the player's own inventories, which stay open while the player is online.
	 *
	 * @return PlayerInventoryWindow[]
	 * @phpstan-return array<string, PlayerInventoryWindow>
	 */
	public function getPermanentWindows() : array{
		return $this->permanentWindows;
	}

	/**
	 * Returns the window of one of the player's own inventories. Use it to build transactions on those inventories.
	 */
	public function getPermanentWindow(PlayerInventoryType $type) : PlayerInventoryWindow{
		return $this->permanentWindows[$type->name] ?? throw new \LogicException("The player's inventory windows have been closed");
	}

	/**
	 * Opens the player's sign editor GUI for the sign at the given position.
	 */
	public function openSignEditor(Vector3 $position, bool $frontFace = true) : void{
		$block = $this->getWorld()->getBlock($position);
		if($block instanceof BaseSign){
			$this->getWorld()->setBlock($position, $block->setEditorEntityRuntimeId($this->getId()));
			$this->getNetworkSession()->onOpenSignEditor($position, $frontFace);
		}else{
			throw new \InvalidArgumentException("Block at this position is not a sign");
		}
	}

	use ChunkListenerNoOpTrait {
		onChunkChanged as private;
		onChunkLoaded as private;
		onChunkUnloaded as private;
		onBlockChanged as private;
	}

	public function onChunkLoaded(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$this->onChunkInUse($chunkX, $chunkZ);
	}

	/**
	 * @internal Called by World when a loaded chunk gets its first loader.
	 */
	public function onChunkInUse(int $chunkX, int $chunkZ) : void{
		if($this->spawnChunkLoadCount === -1 && isset($this->releasedChunks[World::chunkHash($chunkX, $chunkZ)])){
			$this->spawnEntitiesOnReleasedChunk($chunkX, $chunkZ);
		}
	}

	public function onChunkChanged(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$status = $this->usedChunks[$hash = World::chunkHash($chunkX, $chunkZ)] ?? null;
		if($status === UsedChunkStatus::SENT){
			$this->usedChunks[$hash] = UsedChunkStatus::NEEDED;
			$this->nextChunkOrderRun = 0;
		}
	}

	public function onChunkUnloaded(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$hash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->usedChunks[$hash]) && !isset($this->releasedChunks[$hash])){
			$this->logger->debug("Detected forced unload of chunk " . $chunkX . " " . $chunkZ);
			$this->unloadChunk($chunkX, $chunkZ);
			$this->nextChunkOrderRun = 0;
		}
	}

	public function onBlockChanged(int $x, int $y, int $z) : void{
		if($this->sleeping !== null && $this->sleeping->getFloorX() === $x && $this->sleeping->getFloorY() === $y && $this->sleeping->getFloorZ() === $z && !($this->getWorld()->getBlockAt($x, $y, $z) instanceof Bed)){
			$this->logger->debug("Bed was changed or deleted, aborting sleep");
			$this->stopSleep();
		}
	}
}
