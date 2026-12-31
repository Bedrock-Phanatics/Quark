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

/**
 * Quark is the Minecraft: PE multiplayer server software
 * Homepage: https://github.com/Bedrock-Phanatics/Quark
 */
namespace quark;

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\snooze\SleeperHandler;
use quark\block\tile\comparator\ComparatorWeightRegistry;
use quark\block\tile\dispenser\DispensableItemManager;
use quark\block\utils\HopperConfig;
use quark\camera\CameraAimAssistRegistry;
use quark\camera\CameraPresetRegistry;
use quark\command\Command;
use quark\command\CommandSender;
use quark\command\SimpleCommandMap;
use quark\console\ConsoleCommandSender;
use quark\console\ConsoleReaderChildProcessDaemon;
use quark\crafting\CraftingManager;
use quark\crafting\CraftingManagerFromDataHelper;
use quark\crash\CrashDump;
use quark\crash\CrashDumpRenderer;
use quark\data\bedrock\BedrockDataFiles;
use quark\entity\EntityDataHelper;
use quark\entity\Location;
use quark\entity\object\ExperienceOrb;
use quark\entity\object\FallingBlock;
use quark\entity\object\ItemEntity;
use quark\event\HandlerListManager;
use quark\event\player\PlayerCreationEvent;
use quark\event\player\PlayerDataSaveEvent;
use quark\event\player\PlayerLoginEvent;
use quark\event\server\CommandEvent;
use quark\event\server\QueryRegenerateEvent;
use quark\event\server\ServerStartupEvent;
use quark\inventory\CreativeInventory;
use quark\lang\KnownTranslationFactory;
use quark\lang\Language;
use quark\lang\LanguageNotFoundException;
use quark\lang\Translatable;
use quark\network\mcpe\auth\AuthKeyProvider;
use quark\network\mcpe\bedwire\BedwireTransport;
use quark\network\mcpe\cache\CraftingDataCache;
use quark\network\mcpe\cache\CreativeInventoryCache;
use quark\network\mcpe\cache\StaticPacketCache;
use quark\network\mcpe\compression\CompressBatchTask;
use quark\network\mcpe\compression\Compressor;
use quark\network\mcpe\compression\SnappyCompressor;
use quark\network\mcpe\compression\ZlibCompressor;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\encryption\EncryptionContext;
use quark\network\mcpe\iris\IrisTransport;
use quark\network\mcpe\JwtException;
use quark\network\mcpe\JwtUtils;
use quark\network\mcpe\NetworkSession;
use quark\network\mcpe\raklib\RakLibTransport;
use quark\network\mcpe\StandardEntityEventBroadcaster;
use quark\network\mcpe\StandardPacketBroadcaster;
use quark\network\Network;
use quark\network\NetworkInterfaceStartException;
use quark\network\query\DedicatedQueryNetworkInterface;
use quark\network\query\QueryHandler;
use quark\network\query\QueryInfo;
use quark\network\TransportIdentityException;
use quark\network\TransportIdentityKey;
use quark\network\upnp\UPnPNetworkInterface;
use quark\permission\AccessStorage;
use quark\permission\BanList;
use quark\permission\DefaultPermissions;
use quark\player\CorruptPlayerDataException;
use quark\player\DatFilePlayerDataProvider;
use quark\player\GameMode;
use quark\player\OfflinePlayer;
use quark\player\Player;
use quark\player\PlayerDataProvider;
use quark\player\PlayerInfo;
use quark\player\QueuedPlayerSave;
use quark\plugin\PharPluginLoader;
use quark\plugin\PluginEnableOrder;
use quark\plugin\PluginGraylist;
use quark\plugin\PluginManager;
use quark\plugin\PluginOwned;
use quark\plugin\ScriptPluginLoader;
use quark\pulse\internal\PulseCapture;
use quark\pulse\internal\PulseRecorder;
use quark\pulse\internal\PulseZones;
use quark\pulse\Pulse;
use quark\pulse\PulseReport;
use quark\pulse\PulseSession;
use quark\pulse\PulseZone;
use quark\resourcepacks\ResourcePackManager;
use quark\scheduler\AsyncPool;
use quark\scheduler\PulseReportWriteTask;
use quark\thread\log\AttachableThreadSafeLogger;
use quark\thread\ThreadCrashException;
use quark\thread\ThreadSafeClassLoader;
use quark\updater\UpdateChecker;
use quark\utils\AssumptionFailedError;
use quark\utils\BroadcastLoggerForwarder;
use quark\utils\Config;
use quark\utils\Filesystem;
use quark\utils\Internet;
use quark\utils\MainLogger;
use quark\utils\NotCloneable;
use quark\utils\NotSerializable;
use quark\utils\Process;
use quark\utils\ServerKiller;
use quark\utils\SignalHandler;
use quark\utils\Terminal;
use quark\utils\TextFormat;
use quark\utils\Utils;
use quark\world\DimensionRegistry;
use quark\world\format\io\WorldMigration;
use quark\world\format\io\WorldProviderManager;
use quark\world\format\io\WritableWorldProviderManagerEntry;
use quark\world\generator\Generator;
use quark\world\generator\GeneratorManager;
use quark\world\generator\GeneratorManagerEntry;
use quark\world\generator\InvalidGeneratorOptionsException;
use quark\world\Position;
use quark\world\redstone\RedstoneConfig;
use quark\world\redstone\RedstoneManager;
use quark\world\tnt\TntConfig;
use quark\world\World;
use quark\world\WorldCreationOptions;
use quark\world\WorldManager;
use quark\YmlServerProperties as Yml;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Filesystem\Path;
use Vow\CancelledException;
use Vow\Deferred;
use Vow\Promise;
use function array_fill;
use function array_find;
use function array_keys;
use function array_slice;
use function array_sum;
use function base64_decode;
use function bin2hex;
use function chr;
use function cli_set_process_title;
use function count;
use function date;
use function explode;
use function extension_loaded;
use function fclose;
use function fflush;
use function file_exists;
use function fopen;
use function function_exists;
use function get_class;
use function get_debug_type;
use function hrtime;
use function implode;
use function in_array;
use function ini_set;
use function is_array;
use function is_int;
use function is_link;
use function is_numeric;
use function is_resource;
use function is_string;
use function ltrim;
use function max;
use function microtime;
use function min;
use function ob_end_flush;
use function preg_replace;
use function random_bytes;
use function register_shutdown_function;
use function rename;
use function round;
use function sleep;
use function spl_object_id;
use function sprintf;
use function str_repeat;
use function strcasecmp;
use function strcspn;
use function strlen;
use function strncasecmp;
use function strtolower;
use function strval;
use function substr;
use function time;
use function trim;
use function unlink;
use function usleep;
use const DIRECTORY_SEPARATOR;
use const PHP_EOL;
use const PHP_INT_MAX;

/**
 * The class that manages everything
 */
class Server{
	use NotCloneable;
	use NotSerializable;

	private ?CameraPresetRegistry $cameraPresets = null;
	private ?CameraAimAssistRegistry $cameraAimAssist = null;

	public const BROADCAST_CHANNEL_ADMINISTRATIVE = "quark.broadcast.admin";
	public const BROADCAST_CHANNEL_USERS = "quark.broadcast.user";

	public const DEFAULT_SERVER_NAME = VersionInfo::NAME . " Server";
	public const DEFAULT_MAX_PLAYERS = 20;
	public const DEFAULT_PORT_IPV4 = 19132;
	public const DEFAULT_PORT_IPV6 = 19133;
	public const DEFAULT_MAX_VIEW_DISTANCE = 16;
	public const MAX_VIEW_DISTANCE = 96; //the client's own render distance limit
	public const MAX_ACTIVE_TRANSPORTS = 8;

	/**
	 * Worlds, network, commands and most other things are polled this many times per second on average.
	 * Between ticks, the server will sleep to ensure that the average tick rate is maintained.
	 * It may wake up between ticks if a Snooze notification source is triggered (e.g. to process network packets).
	 */
	public const TARGET_TICKS_PER_SECOND = 20;
	/**
	 * The average time between ticks, in seconds.
	 */
	public const TARGET_SECONDS_PER_TICK = 1 / self::TARGET_TICKS_PER_SECOND;
	public const TARGET_NANOSECONDS_PER_TICK = 1_000_000_000 / self::TARGET_TICKS_PER_SECOND;
	private const PULSE_AUTO_CAPTURE_NS = 60_000_000_000;
	private const PULSE_AUTO_CAPTURE_COOLDOWN_NS = 600_000_000_000;

	/**
	 * The TPS threshold below which the server will generate log warnings.
	 */
	private const TPS_OVERLOAD_WARNING_THRESHOLD = self::TARGET_TICKS_PER_SECOND * 0.6;

	private const REDACTED_COMMANDS = ["tell" => true, "login" => true, "register" => true, "unregister" => true, "password" => true, "passwd" => true, "changepassword" => true];
	private const TICKS_PER_WORLD_CACHE_CLEAR = 5 * self::TARGET_TICKS_PER_SECOND;
	private const TICKS_PER_TPS_OVERLOAD_WARNING = 5 * self::TARGET_TICKS_PER_SECOND;

	private const DEFAULT_ASYNC_COMPRESSION_THRESHOLD = 10_000;

	private static ?Server $instance = null;

	private TimeTrackingSleeperHandler $tickSleeper;

	private BanList $banByName;

	private BanList $banByIP;
	private AccessStorage $accessStorage;

	private Config $operators;

	private Config $whitelist;

	private bool $isRunning = true;

	private bool $hasStopped = false;

	private PluginManager $pluginManager;

	private PulseRecorder $pulse;
	/** @var Promise<string>|null */
	private ?Promise $pulseReport = null;
	private ?AsyncPool $pulseReportPool = null;
	private int $pulseAutoCaptureNs = 0;
	private int $pulseAutoCaptureReady = 0;
	private ?PulseSession $pulseAutoSession = null;
	private bool $pulseAutoSaved = true;

	private UpdateChecker $updater;

	private AsyncPool $asyncPool;

	/** Counts the ticks since the server start */
	private int $tickCounter = 0;
	private int $spawnChunkBudgetTick = -1;
	private int $spawnChunkBudgetUsed = 0;
	private float $nextTick = 0;
	/** @var float[] */
	private array $tickAverage;
	/** @var float[] */
	private array $useAverage;
	private float $currentTPS = self::TARGET_TICKS_PER_SECOND;
	private float $currentUse = 0;
	private float $startTime;

	private bool $doTitleTick = true;

	private MemoryManager $memoryManager;

	private ?ConsoleReaderChildProcessDaemon $console = null;
	private ?ConsoleCommandSender $consoleSender = null;

	private SimpleCommandMap $commandMap;

	private CraftingManager $craftingManager;

	private ResourcePackManager $resourceManager;

	private WorldManager $worldManager;
	private ?RedstoneManager $redstoneWorldManager = null;

	private int $maxPlayers;

	private bool $onlineMode = true;
	private AuthKeyProvider $authKeyProvider;
	/** @var list<string> DER-encoded public keys */
	private array $trustedProxyKeys = [];
	private bool $proxyOnly = false;

	private Network $network;
	private Compressor $networkCompressor;
	private bool $networkCompressionAsync = true;
	private int $networkCompressionAsyncThreshold = self::DEFAULT_ASYNC_COMPRESSION_THRESHOLD;

	private Language $language;
	private bool $forceLanguage = false;

	private UuidInterface $serverID;

	private string $dataPath;
	private string $pluginPath;
	private FilesystemPaths $paths;

	private PlayerDataProvider $playerDataProvider;
	/** @var array<string, Promise<mixed>> last unfinished provider operation per lowercase player name */
	private array $playerDataTails = [];
	/** @var array<string, QueuedPlayerSave> saves that are still waiting behind earlier operations, by lowercase player name */
	private array $queuedPlayerSaves = [];
	/** Runs player data writes on their own thread so they never wait behind chunk generation. */
	private AsyncPool $playerDataPool;
	private ?AsyncPool $worldFilePool = null;

	private QueryInfo $queryInfo;

	private ServerConfigGroup $configGroup;
	private int $gcThreshold = GarbageCollectorManager::DEFAULT_THRESHOLD;
	private bool $phpAutomaticGc = true;
	private bool $lowLatencyCombatFeedbackEnabled;

	/** @var Player[] */
	private array $playerList = [];

	private SignalHandler $signalHandler;

	/**
	 * @var CommandSender[][]
	 * @phpstan-var array<string, array<int, CommandSender>>
	 */
	private array $broadcastSubscribers = [];

	public function getName() : string{
		return VersionInfo::NAME;
	}

	public function isRunning() : bool{
		return $this->isRunning;
	}

	public function getQuarkVersion() : string{
		return VersionInfo::VERSION()->getFullVersion(true);
	}

	public function getVersion() : string{
		return ProtocolInfo::MINECRAFT_VERSION;
	}

	public function getApiVersion() : string{
		return VersionInfo::BASE_VERSION;
	}

	public function getFilePath() : string{
		return \quark\PATH;
	}

	public function getResourcePath() : string{
		return \quark\RESOURCE_PATH;
	}

	public function getDataPath() : string{
		return $this->dataPath;
	}

	public function getPluginPath() : string{
		return $this->pluginPath;
	}

	public function getFilesystemPaths() : FilesystemPaths{ return $this->paths; }

	public function getMaxPlayers() : int{
		return $this->maxPlayers;
	}

	/**
	 * Returns whether the server requires that players be authenticated to Xbox Live. If true, connecting players who
	 * are not logged into Xbox Live will be disconnected.
	 */
	public function getOnlineMode() : bool{
		return $this->onlineMode;
	}

	/**
	 * Alias of {@link #getOnlineMode()}.
	 */
	public function requiresAuthentication() : bool{
		return $this->getOnlineMode();
	}

	/**
	 * Returns the DER public keys listed in network.trusted-proxy-keys.
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function getTrustedProxyKeys() : array{
		return $this->trustedProxyKeys;
	}

	public function isProxyOnly() : bool{
		return $this->proxyOnly;
	}

	public function isTrustedProxyKey(string $keyDer) : bool{
		return in_array($keyDer, $this->trustedProxyKeys, true);
	}

	/**
	 * Returns whether the connection was opened by a proxy listed in network.trusted-proxy-keys.
	 */
	public function isTrustedProxy(TransportIdentityKey $transportKey) : bool{
		foreach($this->trustedProxyKeys as $keyDer){
			try{
				$transportKey->verify($keyDer);
				return true;
			}catch(TransportIdentityException){
			}
		}
		return false;
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 * @throws \InvalidArgumentException
	 */
	private static function parseTrustedProxyKeys(mixed $keys) : array{
		if($keys === null){
			return [];
		}
		if(!is_array($keys)){
			throw new \InvalidArgumentException(Yml::NETWORK_TRUSTED_PROXY_KEYS . " must be a list of base64 public keys, got " . get_debug_type($keys));
		}
		$parsed = [];
		foreach(Utils::promoteKeys($keys) as $index => $key){
			$der = is_string($key) ? base64_decode($key, strict: true) : false;
			try{
				if($der === false){
					throw new JwtException("Invalid base64");
				}
				JwtUtils::parseDerPublicKey($der);
			}catch(JwtException $e){
				throw new \InvalidArgumentException(Yml::NETWORK_TRUSTED_PROXY_KEYS . " entry $index is not a base64 DER public key: " . $e->getMessage(), 0, $e);
			}
			$parsed[] = $der;
		}
		return $parsed;
	}

	public function getPort() : int{
		return $this->configGroup->getConfigInt(ServerProperties::SERVER_PORT_IPV4, self::DEFAULT_PORT_IPV4);
	}

	public function getPortV6() : int{
		return $this->configGroup->getConfigInt(ServerProperties::SERVER_PORT_IPV6, self::DEFAULT_PORT_IPV6);
	}

	private function getConfiguredMergeRadius(string $key, float $max) : float{
		$radius = $this->configGroup->getProperty($key, 0.5);
		return is_numeric($radius) ? max(0.0, min($max, (float) $radius)) : 0.5;
	}

	public function getViewDistance() : int{
		return max(2, min($this->configGroup->getConfigInt(ServerProperties::VIEW_DISTANCE, self::DEFAULT_MAX_VIEW_DISTANCE), self::MAX_VIEW_DISTANCE));
	}

	/**
	 * Returns the view distance limit of the world with the given folder name: its `view-distances` entry if it has
	 * one, never above the server-wide maximum.
	 */
	public function getWorldViewDistanceLimit(string $folderName) : int{
		$max = $this->getViewDistance();
		$limits = $this->configGroup->getProperty("view-distances", []);
		$limit = is_array($limits) ? ($limits[$folderName] ?? null) : null;
		if(!is_int($limit)){
			return $max;
		}
		if($limit > $max){
			$this->logger->warning("view-distances.$folderName ($limit) exceeds server.view-distance ($max), using $max");
		}
		return max(2, min($limit, $max));
	}

	/**
	 * Returns a view distance up to the currently-allowed limit, which is the server maximum or the given world's
	 * maximum if that is lower, further reduced under memory pressure.
	 */
	public function getAllowedViewDistance(int $distance, ?World $world = null) : int{
		$limit = $world?->getViewDistanceLimit() ?? $this->getViewDistance();
		return max(2, min($distance, $this->memoryManager->getViewDistance($limit)));
	}

	public function getIp() : string{
		$str = $this->configGroup->getConfigString(ServerProperties::SERVER_IPV4);
		return $str !== "" ? $str : "0.0.0.0";
	}

	public function getIpV6() : string{
		$str = $this->configGroup->getConfigString(ServerProperties::SERVER_IPV6);
		return $str !== "" ? $str : "::";
	}

	public function getServerUniqueId() : UuidInterface{
		return $this->serverID;
	}

	public function getGamemode() : GameMode{
		return GameMode::fromString($this->configGroup->getConfigString(ServerProperties::GAME_MODE)) ?? GameMode::SURVIVAL;
	}

	public function getForceGamemode() : bool{
		return $this->configGroup->getConfigBool(ServerProperties::FORCE_GAME_MODE, false);
	}

	/**
	 * Returns Server global difficulty. Note that this may be overridden in individual worlds.
	 */
	public function getDifficulty() : int{
		return $this->configGroup->getConfigInt(ServerProperties::DIFFICULTY, World::DIFFICULTY_NORMAL);
	}

	public function hasWhitelist() : bool{
		return $this->configGroup->getConfigBool(ServerProperties::WHITELIST, false);
	}

	public function isHardcore() : bool{
		return $this->configGroup->getConfigBool(ServerProperties::HARDCORE, false);
	}

	public function getMotd() : string{
		return $this->configGroup->getConfigString(ServerProperties::MOTD, self::DEFAULT_SERVER_NAME);
	}

	public function getLoader() : ThreadSafeClassLoader{
		return $this->autoloader;
	}

	public function getLogger() : AttachableThreadSafeLogger{
		return $this->logger;
	}

	public function getUpdater() : UpdateChecker{
		return $this->updater;
	}

	public function getPluginManager() : PluginManager{
		return $this->pluginManager;
	}

	public function getCameraPresets() : CameraPresetRegistry{
		return $this->cameraPresets ??= new CameraPresetRegistry();
	}

	public function getCameraAimAssist() : CameraAimAssistRegistry{
		return $this->cameraAimAssist ??= new CameraAimAssistRegistry();
	}

	public function getCraftingManager() : CraftingManager{
		return $this->craftingManager;
	}

	public function getResourcePackManager() : ResourcePackManager{
		return $this->resourceManager;
	}

	public function getWorldManager() : WorldManager{
		return $this->worldManager;
	}

	/** @api */
	public function getRedstoneManager() : RedstoneManager{
		return $this->redstoneWorldManager ?? throw new \LogicException('Redstone manager has not been initialized');
	}

	public function getAsyncPool() : AsyncPool{
		return $this->asyncPool;
	}

	/** @internal */
	public function getWorldFilePool() : AsyncPool{
		return $this->worldFilePool ??= new AsyncPool(1, 256, $this->autoloader, $this->logger, $this->tickSleeper, $this->gcThreshold, $this->phpAutomaticGc);
	}

	public function getTick() : int{
		return $this->tickCounter;
	}

	/** @internal Shares new terrain work across loading sessions. */
	public function takeSpawnChunkBudget(int $limit, bool $cached) : bool{
		if($this->currentUse >= 1.0 || microtime(true) >= $this->nextTick + self::TARGET_SECONDS_PER_TICK){
			return false;
		}
		if($cached){
			return true;
		}
		if($this->spawnChunkBudgetTick !== $this->tickCounter){
			$this->spawnChunkBudgetTick = $this->tickCounter;
			$this->spawnChunkBudgetUsed = 0;
		}
		if($this->spawnChunkBudgetUsed >= $limit){
			return false;
		}
		++$this->spawnChunkBudgetUsed;
		return true;
	}

	/**
	 * Returns the last server TPS measure
	 */
	public function getTicksPerSecond() : float{
		return round($this->currentTPS, 2);
	}

	/**
	 * Returns the last server TPS average measure
	 */
	public function getTicksPerSecondAverage() : float{
		return round(array_sum($this->tickAverage) / count($this->tickAverage), 2);
	}

	/**
	 * Returns the TPS usage/load in %
	 */
	public function getTickUsage() : float{
		return round($this->currentUse * 100, 2);
	}

	/**
	 * Returns the TPS usage/load average in %
	 */
	public function getTickUsageAverage() : float{
		return round((array_sum($this->useAverage) / count($this->useAverage)) * 100, 2);
	}

	public function getStartTime() : float{
		return $this->startTime;
	}

	public function getCommandMap() : SimpleCommandMap{
		return $this->commandMap;
	}

	/** @internal */
	public function getPulse() : PulseRecorder{ return $this->pulse; }

	/** @return Promise<string> */
	public function createPulseReport() : Promise{
		return $this->exportPulseReport();
	}

	/** @return array<string, mixed> */
	private function getPulseReportMetadata() : array{
		$plugins = [];
		if(isset($this->pluginManager)){
			foreach($this->pluginManager->getPlugins() as $plugin){
				$description = $plugin->getDescription();
				$plugins[] = ["name" => $description->getName(), "version" => $description->getVersion()];
			}
		}
		$worlds = [];
		if(isset($this->worldManager)){
			foreach($this->worldManager->getWorlds() as $world){ $worlds[] = $world->getFolderName(); }
		}
		return ["quark_version" => $this->getQuarkVersion(), "plugins" => $plugins, "worlds" => $worlds];
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 * @return Promise<string>
	 */
	private function exportPulseReport(?array $metadata = null) : Promise{
		if($this->pulseReport !== null){ throw new \LogicException("Pulse is already saving a report; wait for it to finish"); }
		$metadata ??= $this->getPulseReportMetadata();
		$maxProfiles = isset($this->configGroup) ? $this->configGroup->getPropertyInt("diagnostics.max-profiles", 0) : 0;
		$report = $this->pulse->collectTransfers()
			->then(fn(array $captures) => $this->writePulseReport($captures, $metadata, $maxProfiles))
			->finally(function() : void{ $this->pulseReport = null; });
		//a report with no workers to wait for settles before we get here
		if($report->isPending()){
			$this->pulseReport = $report;
		}
		return $report;
	}

	/**
	 * @param list<PulseCapture>   $captures
	 * @param array<string, mixed> $metadata
	 * @return Promise<string>|string
	 */
	private function writePulseReport(array $captures, array $metadata, int $maxProfiles) : Promise|string{
		$directory = $this->getFilesystemPaths()->profiles();
		if(isset($this->tickSleeper, $this->autoloader, $this->logger)){ //@phpstan-ignore isset.initializedProperty, isset.initializedProperty, isset.initializedProperty (tests build partial servers)
			// Disk writes must not occupy the networking and generation workers.
			$this->pulseReportPool ??= new AsyncPool(1, 256, $this->autoloader, $this->logger, $this->tickSleeper, $this->gcThreshold, $this->phpAutomaticGc);
			/** @var Deferred<string> $deferred */
			$deferred = new Deferred();
			$this->pulseReportPool->submitTask(new PulseReportWriteTask($captures, $metadata, $directory, $deferred, $maxProfiles));
			return $deferred->promise;
		}
		$data = [];
		foreach($captures as $capture){ $data[] = $capture->decode(); }
		$file = PulseReport::create($data, $metadata)->write($directory);
		if($maxProfiles > 0){
			try{
				Filesystem::retainNewestFiles($directory, "pulse_", ".qpulse", $maxProfiles, $file);
			}catch(\RuntimeException $e){
				$this->logger->warning("Pulse report retention failed: " . $e->getMessage());
			}
		}
		return $file;
	}

	/** @param array<string, mixed> $metadata */
	private function saveShutdownPulseReport(array $metadata) : void{
		try{
			$this->exportPulseReport($metadata)->observe(
				fn(string $file) => $this->logger->info("Pulse report saved to $file"),
				fn(\Throwable $e) => $this->logger->error("Failed to create Pulse report: " . $e->getMessage())
			);
		}catch(\LogicException $e){
			$this->logger->debug($e->getMessage());
		}
	}

	/**
	 * Records the minute after a slow tick and saves it once the recording expires. Manual sessions always win, and the
	 * cooldown keeps a sustained problem from producing a report every minute.
	 */
	private function checkPulseAutoCapture(int $tickNs) : void{
		$session = $this->pulse->getSession();
		$auto = $this->pulseAutoSession;
		if(!$this->pulseAutoSaved && $auto !== null && $session === $auto && !$auto->isRecording()){
			$stats = $auto->getStats();
			// A manual /pulse stop saves its own report.
			if($stats["elapsed_ns"] < $stats["duration_ns"]){
				$this->pulseAutoSaved = true;
			}else{
				try{
					$this->exportPulseReport()->observe(
						fn(string $file) => $this->logger->info("Pulse report saved to $file"),
						fn(\Throwable $e) => $this->logger->error("Failed to create Pulse report: " . $e->getMessage())
					);
					$this->pulseAutoSaved = true;
				}catch(\LogicException){
					//another report or worker collection is in flight; retry next tick
				}
			}
		}
		if($tickNs <= $this->pulseAutoCaptureNs || ($session !== null && ($session !== $auto || $session->isRecording()))){
			return;
		}
		$now = (int) hrtime(true);
		if($now < $this->pulseAutoCaptureReady || $this->pulseReport !== null || $this->pulse->getPendingOperations() > 0){
			return;
		}
		// Failed starts wait out the cooldown too, so a broken watchdog is not retried on every slow tick.
		$this->pulseAutoCaptureReady = $now + self::PULSE_AUTO_CAPTURE_NS + self::PULSE_AUTO_CAPTURE_COOLDOWN_NS;
		try{
			$this->pulse->start(self::PULSE_AUTO_CAPTURE_NS, $this->pulseAutoCaptureNs);
		}catch(\Exception $e){
			$this->logger->warning("Automatic Pulse capture failed to start: " . $e->getMessage());
			return;
		}
		$this->pulseAutoSession = $this->pulse->getSession();
		$this->pulseAutoSaved = false;
		$this->logger->info(sprintf("Tick took %.1f ms; recording Pulse for 60 seconds", $tickNs / 1_000_000));
	}

	private function drainPulseReports() : void{
		while($this->pulseReport !== null){
			if(isset($this->asyncPool)){ $this->asyncPool->collectTasks(); }
			$this->pulseReportPool?->collectTasks();
			$this->pulse->checkDuration();
			usleep(1000);
		}
	}

	/**
	 * @return Player[]
	 */
	public function getOnlinePlayers() : array{
		return $this->playerList;
	}

	public function shouldSavePlayerData() : bool{
		return $this->configGroup->getPropertyBool(Yml::PLAYER_SAVE_DATA, true);
	}

	/**
	 * @phpstan-return Promise<Player|OfflinePlayer>
	 */
	public function getOfflinePlayer(string $name) : Promise{
		$name = strtolower($name);
		$player = $this->getPlayerExact($name);
		if($player !== null){
			return Promise::resolved($player);
		}

		return $this->getOfflinePlayerData($name)->then(fn(?CompoundTag $data) => new OfflinePlayer($name, $data));
	}

	/**
	 * Resolves with whether the server has stored any saved data for this player.
	 *
	 * @phpstan-return Promise<bool>
	 */
	public function hasOfflinePlayerData(string $name) : Promise{
		return $this->queuePlayerData($name, fn() => $this->playerDataProvider->hasData($name));
	}

	/**
	 * Resolves with the saved data for this player, or null if there is none or it couldn't be read.
	 *
	 * @phpstan-return Promise<?CompoundTag>
	 */
	public function getOfflinePlayerData(string $name) : Promise{
		return $this->queuePlayerData($name, fn() => PulseZones::$syncPlayerDataLoad->time(fn() => $this->playerDataProvider->loadData($name)))
			->catch(function(\Throwable $e) use ($name) : ?CompoundTag{
				if(!$e instanceof CorruptPlayerDataException){
					throw $e;
				}
				$this->logger->debug("Failed to load player data for $name: " . $e->getMessage());
				$this->logger->error($this->language->translate(KnownTranslationFactory::quark_data_playerCorrupted($name)));
				return null;
			});
	}

	/**
	 * Resolves once the data has been written or the save has failed or been cancelled. It never rejects.
	 *
	 * @phpstan-return Promise<null>
	 */
	public function saveOfflinePlayerData(string $name, CompoundTag $nbtTag) : Promise{
		$data = $this->callPlayerDataSaveEvent($name, $nbtTag);
		if($data === null){
			return Promise::resolved(null);
		}

		$key = strtolower($name);
		$queued = $this->queuedPlayerSaves[$key] ?? null;
		if($queued !== null && $queued->result !== null && $queued->tail === ($this->playerDataTails[$key] ?? null)){
			//nothing has been queued after it, so only the newest data needs to be written
			$queued->data = $data;
			return $queued->result;
		}

		$queued = $this->queuedPlayerSaves[$key] = new QueuedPlayerSave($data);
		$queued->tail = $this->queuePlayerData($name, function() use ($key, $name, $queued) : Promise{
			if(($this->queuedPlayerSaves[$key] ?? null) === $queued){
				unset($this->queuedPlayerSaves[$key]);
			}
			return PulseZones::$syncPlayerDataSave->time(fn() => $this->playerDataProvider->saveData($name, $queued->data));
		});
		return $queued->result = $queued->tail->catch(function(\Throwable $e) use ($name) : null{
			$this->logger->critical($this->language->translate(KnownTranslationFactory::quark_data_saveError($name, $e->getMessage())));
			$this->logger->logException($e);
			return null;
		});
	}

	/**
	 * Loads the player's saved data, passes it to $update and saves the result as one step, so a login can't read
	 * the data in between and later overwrite the changes.
	 *
	 * Resolves with false without saving if the player is online or connecting, has no saved data, or the save is
	 * cancelled. Nothing is written if $update never reads an inventory. Rejects without saving if the data or one of
	 * its items can't be loaded, or if $update throws, and rejects if the save fails.
	 *
	 * @phpstan-param \Closure(OfflinePlayer) : void $update
	 * @phpstan-return Promise<bool>
	 */
	public function updateOfflinePlayer(string $name, \Closure $update) : Promise{
		$name = strtolower($name);
		if($this->isPlayerConnected($name)){
			return Promise::resolved(false);
		}

		return $this->queuePlayerData($name, fn() => PulseZones::$syncPlayerDataLoad->time(fn() => $this->playerDataProvider->loadData($name))
			->then(function(?CompoundTag $loaded) use ($name, $update) : Promise{
				if($loaded === null){
					return Promise::resolved(false);
				}
				$player = new OfflinePlayer($name, $loaded);
				$update($player);

				$data = $player->getSaveData();
				if($data === null){
					return Promise::resolved(true);
				}
				$data = $this->callPlayerDataSaveEvent($name, $data);
				if($data === null){
					return Promise::resolved(false);
				}
				return PulseZones::$syncPlayerDataSave->time(fn() => $this->playerDataProvider->saveData($name, $data))->then(fn() => true);
			})
		);
	}

	/**
	 * Returns the data to save, or null if saving was cancelled.
	 */
	private function callPlayerDataSaveEvent(string $name, CompoundTag $data) : ?CompoundTag{
		$ev = new PlayerDataSaveEvent($data, $name, $this->getPlayerExact($name));
		if(!$this->shouldSavePlayerData()){
			$ev->cancel();
		}

		$ev->call();

		return $ev->isCancelled() ? null : $ev->getSaveData();
	}

	/**
	 * Returns whether the player is online or has a session that may already have read their saved data.
	 */
	private function isPlayerConnected(string $name) : bool{
		if($this->getPlayerExact($name) !== null){
			return true;
		}
		foreach($this->network->getSessionManager()->getSessions() as $session){
			$info = $session->getPlayerInfo();
			if($info !== null && strcasecmp($info->getUsername(), $name) === 0){
				return true;
			}
		}
		return false;
	}

	/**
	 * Runs the operation once earlier operations on the same player's data have settled, so a quick rejoin always
	 * loads what the previous session saved.
	 *
	 * @phpstan-template T
	 * @phpstan-param \Closure() : Promise<T> $operation
	 * @phpstan-return Promise<T>
	 */
	private function queuePlayerData(string $name, \Closure $operation) : Promise{
		$key = strtolower($name);
		$promise = ($this->playerDataTails[$key] ?? Promise::resolved(null))->then($operation, $operation);
		if($promise->isPending()){
			$this->playerDataTails[$key] = $promise;
			$release = function() use ($key, $promise) : void{
				if($this->playerDataTails[$key] === $promise){
					unset($this->playerDataTails[$key]);
				}
			};
			$promise->observe($release, $release);
		}
		return $promise;
	}

	private function drainPlayerData() : void{
		$deadline = microtime(true) + 30;
		while($this->playerDataTails !== [] && microtime(true) < $deadline){
			if(isset($this->asyncPool)){ $this->asyncPool->collectTasks(); }
			if(isset($this->playerDataPool)){ $this->playerDataPool->collectTasks(); }
			usleep(1000);
		}
		if($this->playerDataTails !== []){
			$this->logger->error("Timed out waiting for player data to be saved");
		}
	}

	/**
	 * @phpstan-return Promise<Player>
	 */
	public function createPlayer(NetworkSession $session, PlayerInfo $playerInfo, bool $authenticated, ?CompoundTag $offlinePlayerData) : Promise{
		$ev = new PlayerCreationEvent($session);
		$ev->call();
		$class = $ev->getPlayerClass();

		if($offlinePlayerData !== null && ($world = $this->worldManager->getWorldByName($offlinePlayerData->getString(Player::TAG_LEVEL, ""))) !== null){
			$playerPos = EntityDataHelper::parseLocation($offlinePlayerData, $world);
		}else{
			$world = $this->worldManager->getDefaultWorld();
			if($world === null){
				throw new AssumptionFailedError("Default world should always be loaded");
			}
			$playerPos = null;
		}
		$createPlayer = function(Location $location) use ($class, $session, $playerInfo, $authenticated, $offlinePlayerData) : Player{
			/** @see Player::__construct() */
			$player = new $class($this, $session, $playerInfo, $authenticated, $location, $offlinePlayerData);
			if(!$player->hasPlayedBefore()){
				$player->onGround = true; //TODO: this hack is needed for new players in-air ticks - they don't get detected as on-ground until they move
			}
			return $player;
		};

		if($playerPos !== null){ //returning player with a valid position - safe spawn not required
			return Promise::resolved($createPlayer($playerPos));
		}
		return $world->requestSafeSpawn()->then(
			function(Position $spawn) use ($createPlayer, $session, $world) : Player{
				if(!$session->isConnected()){
					throw new CancelledException("Session disconnected before its spawn was ready");
				}
				return $createPlayer(Location::fromObject($spawn, $world));
			},
			function(\Throwable $e) use ($session) : never{
				if($session->isConnected()){
					$session->disconnectWithError(KnownTranslationFactory::quark_disconnect_error_respawn());
				}
				throw $e;
			}
		);
	}

	/**
	 * @deprecated This method's results are unpredictable. The string "Steve" will return the player named "SteveJobs",
	 * until another player named "SteveJ" joins the server, at which point it will return that player instead. Prefer
	 * filtering the results of {@link Server::getOnlinePlayers()} yourself.
	 *
	 * Returns an online player whose name begins with or equals the given string (case insensitive).
	 * The closest match will be returned, or null if there are no online matches.
	 *
	 * @see Server::getPlayerExact()
	 */
	public function getPlayerByPrefix(string $name) : ?Player{
		$found = null;
		$nameLen = strlen($name);
		$delta = PHP_INT_MAX;
		foreach($this->getOnlinePlayers() as $player){
			$playerName = $player->getName();
			if(strncasecmp($playerName, $name, $nameLen) === 0){
				$curDelta = strlen($playerName) - $nameLen;
				if($curDelta < $delta){
					$found = $player;
					$delta = $curDelta;
					if($curDelta === 0){
						break;
					}
				}
			}
		}

		return $found;
	}

	/**
	 * Returns an online player with the given name (case insensitive), or null if not found.
	 */
	public function getPlayerExact(string $name) : ?Player{
		$name = strtolower($name);
		return array_find($this->getOnlinePlayers(), fn($player) => strtolower($player->getName()) === $name);
	}

	/**
	 * Returns the player online with the specified raw UUID, or null if not found
	 */
	public function getPlayerByRawUUID(string $rawUUID) : ?Player{
		return $this->playerList[$rawUUID] ?? null;
	}

	/**
	 * Returns the player online with a UUID equivalent to the specified UuidInterface object, or null if not found
	 */
	public function getPlayerByUUID(UuidInterface $uuid) : ?Player{
		return $this->getPlayerByRawUUID($uuid->getBytes());
	}

	public function getConfigGroup() : ServerConfigGroup{
		return $this->configGroup;
	}

	public function isLowLatencyCombatFeedbackEnabled() : bool{
		return $this->lowLatencyCombatFeedbackEnabled;
	}

	/**
	 * @return Command|PluginOwned|null
	 * @phpstan-return (Command&PluginOwned)|null
	 */
	public function getPluginCommand(string $name){
		if(($command = $this->commandMap->getCommand($name)) instanceof PluginOwned){
			return $command;
		}else{
			return null;
		}
	}

	public function getNameBans() : BanList{
		return $this->banByName;
	}

	public function getIPBans() : BanList{
		return $this->banByIP;
	}

	public function addOp(string $name) : void{
		$this->operators->set(strtolower($name), true);

		if(($player = $this->getPlayerExact($name)) !== null){
			$player->setBasePermission(DefaultPermissions::ROOT_OPERATOR, true);
		}
		$this->operators->save();
	}

	public function removeOp(string $name) : void{
		$lowercaseName = strtolower($name);
		foreach(Utils::promoteKeys($this->operators->getAll()) as $operatorName => $_){
			$operatorName = (string) $operatorName;
			if($lowercaseName === strtolower($operatorName)){
				$this->operators->remove($operatorName);
			}
		}

		if(($player = $this->getPlayerExact($name)) !== null){
			$player->unsetBasePermission(DefaultPermissions::ROOT_OPERATOR);
		}
		$this->operators->save();
	}

	public function addWhitelist(string $name) : void{
		$this->whitelist->set(strtolower($name), true);
		$this->whitelist->save();
	}

	public function removeWhitelist(string $name) : void{
		$this->whitelist->remove(strtolower($name));
		$this->whitelist->save();
	}

	public function isWhitelisted(string $name) : bool{
		return !$this->hasWhitelist() || $this->operators->exists($name, true) || $this->whitelist->exists($name, true);
	}

	public function isOp(string $name) : bool{
		return $this->operators->exists($name, true);
	}

	public function getWhitelisted() : Config{
		return $this->whitelist;
	}

	public function getOps() : Config{
		return $this->operators;
	}

	public static function getInstance() : Server{
		if(self::$instance === null){
			throw new \RuntimeException("Attempt to retrieve Server instance outside server thread");
		}
		return self::$instance;
	}

	public function __construct(
		private ThreadSafeClassLoader $autoloader,
		private AttachableThreadSafeLogger $logger,
		FilesystemPaths $paths,
		?ServerConfigGroup $configGroup = null
	){
		if(self::$instance !== null){
			throw new \LogicException("Only one server instance can exist at once");
		}
		self::$instance = $this;
		$this->startTime = microtime(true);
		$this->tickAverage = array_fill(0, self::TARGET_TICKS_PER_SECOND, self::TARGET_TICKS_PER_SECOND);
		$this->useAverage = array_fill(0, self::TARGET_TICKS_PER_SECOND, 0);

		PulseZones::init();
		$this->tickSleeper = new TimeTrackingSleeperHandler(PulseZones::$serverInterrupts, function() : void{
			if(isset($this->network)){
				$this->network->getSessionManager()->flushJoiningSessions();
			}
		});

		$this->signalHandler = new SignalHandler(function() : void{
			$this->logger->info("Received signal interrupt, stopping the server");
			$this->shutdown();
		});
		Promise::setRejectionHandler(function(\Throwable $e) : void{
			$this->logger->error("Unhandled promise rejection");
			$this->logger->logException($e);
		});

		try{
			$this->dataPath = $paths->root;
			$this->pluginPath = $paths->plugins . DIRECTORY_SEPARATOR;
			$this->paths = $paths;

			$this->logger->info("Loading server configuration");
			$this->configGroup = $configGroup ?? ServerConfigGroup::load($this->paths->serverToml());

			$this->lowLatencyCombatFeedbackEnabled = $this->configGroup->getPropertyBool(Yml::GAMEPLAY_COMBAT_LOW_LATENCY_FEEDBACK, true);

			$this->forceLanguage = $this->configGroup->getPropertyBool(Yml::SERVER_FORCE_LANGUAGE, false);
			$selectedLang = $this->configGroup->getConfigString(ServerProperties::LANGUAGE, Language::FALLBACK_LANGUAGE);
			try{
				$this->language = new Language($selectedLang);
			}catch(LanguageNotFoundException $e){
				$this->logger->error($e->getMessage());
				try{
					$this->language = new Language(Language::FALLBACK_LANGUAGE);
				}catch(LanguageNotFoundException $e){
					$this->logger->emergency("Fallback language \"" . Language::FALLBACK_LANGUAGE . "\" not found");
					return;
				}
			}

			$this->logger->info($this->language->translate(KnownTranslationFactory::language_selected($this->language->getName(), $this->language->getLang())));

			if(VersionInfo::IS_DEVELOPMENT_BUILD){
				if(!$this->configGroup->getPropertyBool(Yml::SERVER_ENABLE_DEV_BUILDS, false)){
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_server_devBuild_error1(VersionInfo::NAME)));
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_server_devBuild_error2()));
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_server_devBuild_error3()));
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_server_devBuild_error4(Yml::SERVER_ENABLE_DEV_BUILDS)));
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_server_devBuild_error5(VersionInfo::GITHUB_URL . "/releases")));
					$this->forceShutdownExit();

					return;
				}

				$this->logger->warning(str_repeat("-", 40));
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_devBuild_warning1(VersionInfo::NAME)));
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_devBuild_warning2()));
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_devBuild_warning3()));
				$this->logger->warning(str_repeat("-", 40));
			}

			$this->gcThreshold = $this->configGroup->getPropertyInt(Yml::MEMORY_GARBAGE_COLLECTION_THRESHOLD, GarbageCollectorManager::DEFAULT_THRESHOLD);
			$this->phpAutomaticGc = $this->configGroup->getPropertyBool(Yml::MEMORY_GARBAGE_COLLECTION_PHP_AUTOMATIC, true);
			$this->memoryManager = new MemoryManager($this);

			$this->logger->info($this->language->translate(KnownTranslationFactory::quark_server_start(TextFormat::AQUA . $this->getVersion() . TextFormat::RESET)));

			if(($poolSize = $this->configGroup->getPropertyString(Yml::PERFORMANCE_ASYNC_WORKERS, "auto")) === "auto"){
				$poolSize = 2;
				$processors = Utils::getCoreCount() - 2;

				if($processors > 0){
					$poolSize = max(1, $processors);
				}
			}else{
				$poolSize = max(1, (int) $poolSize);
			}

			$this->asyncPool = new AsyncPool(
				$poolSize,
				max(-1, $this->configGroup->getPropertyInt(Yml::MEMORY_ASYNC_WORKER_HARD_LIMIT, 256)),
				$this->autoloader,
				$this->logger,
				$this->tickSleeper,
				$this->gcThreshold,
				$this->phpAutomaticGc
			);
			$this->pulse = new PulseRecorder($this->asyncPool, $this->logger instanceof MainLogger ? $this->logger->getLogWriterThread() : null, $this->autoloader);
			if($this->configGroup->getPropertyBool(Yml::DIAGNOSTICS_ENABLE_PROFILING, false)){
				$this->pulse->start();
			}
			$this->pulseAutoCaptureNs = $this->configGroup->getPropertyInt(Yml::DIAGNOSTICS_PULSE_AUTO_CAPTURE_MS, 0) * 1_000_000;

			$netCompressionThreshold = $this->configGroup->getPropertyInt(Yml::NETWORK_COMPRESSION_THRESHOLD, 256);
			if($netCompressionThreshold < 0){
				$netCompressionThreshold = null;
			}

			$netCompressionLevel = $this->configGroup->getPropertyInt(Yml::NETWORK_COMPRESSION_LEVEL, 6);
			if($netCompressionLevel < 1 || $netCompressionLevel > 9){
				$this->logger->warning("Invalid network compression level $netCompressionLevel set, setting to default 6");
				$netCompressionLevel = 6;
			}
			ZlibCompressor::setInstance(new ZlibCompressor($netCompressionLevel, $netCompressionThreshold, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE));
			$compressionAlgorithm = strtolower($this->configGroup->getPropertyString(Yml::NETWORK_COMPRESSION_ALGORITHM, "zlib"));
			if($compressionAlgorithm === "snappy" && extension_loaded("snappy") && function_exists('snappy_compress') && function_exists('snappy_uncompress')){
				$this->networkCompressor = new SnappyCompressor($netCompressionThreshold, SnappyCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
			}else{
				if($compressionAlgorithm !== "zlib"){
					$this->logger->warning($compressionAlgorithm === "snappy" ?
						"Snappy network compression requested, but ext-snappy is unavailable; falling back to zlib" :
						"Unknown network compression algorithm '$compressionAlgorithm'; falling back to zlib");
				}
				$this->networkCompressor = ZlibCompressor::getInstance();
			}

			$this->networkCompressionAsync = $this->configGroup->getPropertyBool(Yml::NETWORK_COMPRESSION_ASYNC, false);
			$this->networkCompressionAsyncThreshold = max(
				$this->configGroup->getPropertyInt(Yml::NETWORK_COMPRESSION_ASYNC_THRESHOLD, self::DEFAULT_ASYNC_COMPRESSION_THRESHOLD),
				$netCompressionThreshold ?? self::DEFAULT_ASYNC_COMPRESSION_THRESHOLD
			);

			EncryptionContext::$ENABLED = $this->configGroup->getPropertyBool(Yml::NETWORK_ENABLE_ENCRYPTION, true);

			$this->doTitleTick = $this->configGroup->getPropertyBool(Yml::CONSOLE_TITLE_TICK, true) && Terminal::hasFormattingCodes();

			$this->accessStorage = AccessStorage::open($this->paths->accessDatabase());
			$this->operators = new Config($this->paths->accessDatabase(), Config::ENUM, [], $this->accessStorage, "op");
			$this->whitelist = new Config($this->paths->accessDatabase(), Config::ENUM, [], $this->accessStorage, "allow");
			$this->banByName = new BanList($this->accessStorage, "player");
			$this->banByName->load();
			$this->banByIP = new BanList($this->accessStorage, "ip");
			$this->banByIP->load();

			$this->maxPlayers = $this->configGroup->getConfigInt(ServerProperties::MAX_PLAYERS, self::DEFAULT_MAX_PLAYERS);

			$this->onlineMode = $this->configGroup->getConfigBool(ServerProperties::XBOX_AUTH, true);
			if($this->onlineMode){
				$this->logger->info($this->language->translate(KnownTranslationFactory::quark_server_auth_enabled()));
			}else{
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_auth_disabled()));
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_authWarning()));
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_authProperty_disabled()));
			}

			try{
				$this->trustedProxyKeys = self::parseTrustedProxyKeys($this->configGroup->getProperty(Yml::NETWORK_TRUSTED_PROXY_KEYS));
				$this->proxyOnly = $this->configGroup->getPropertyBool(Yml::NETWORK_PROXY_ONLY, false);
				if($this->proxyOnly && ($this->trustedProxyKeys === [] || !$this->onlineMode)){
					throw new \InvalidArgumentException(Yml::NETWORK_PROXY_ONLY . " requires trusted-proxy-keys and xbox-auth");
				}
			}catch(\InvalidArgumentException $e){
				$this->logger->emergency($e->getMessage());
				$this->forceShutdownExit();
				return;
			}
			if(count($this->trustedProxyKeys) > 0){
				$this->logger->info("Trusting " . count($this->trustedProxyKeys) . " proxy key(s) to vouch for player logins");
			}

			$this->authKeyProvider = new AuthKeyProvider(new log\SourceLogger($this->logger, "Minecraft Auth Key Provider"), $this->asyncPool);

			if($this->configGroup->getConfigBool(ServerProperties::HARDCORE, false) && $this->getDifficulty() < World::DIFFICULTY_HARD){
				$this->configGroup->setConfigInt(ServerProperties::DIFFICULTY, World::DIFFICULTY_HARD);
			}

			@cli_set_process_title($this->getName() . " " . $this->getQuarkVersion());

			$this->serverID = Utils::getMachineUniqueId($this->getIp() . $this->getPort());

			$this->logger->debug("Server unique id: " . $this->getServerUniqueId());
			$this->logger->debug("Machine unique id: " . Utils::getMachineUniqueId());

			$this->network = new Network($this->logger);
			$this->network->setName($this->getMotd());
			$this->network->registerTransport(BedwireTransport::NAME, new BedwireTransport($this));
			$this->network->registerTransport(IrisTransport::NAME, new IrisTransport($this));
			$this->network->registerTransport(RakLibTransport::NAME, new RakLibTransport($this));

			$this->logger->info($this->language->translate(KnownTranslationFactory::quark_server_info(
				$this->getName(),
				(VersionInfo::IS_DEVELOPMENT_BUILD ? TextFormat::YELLOW : "") . $this->getQuarkVersion() . TextFormat::RESET
			)));
			$this->logger->info($this->language->translate(KnownTranslationFactory::quark_server_license($this->getName())));

			DefaultPermissions::registerCorePermissions();

			$this->commandMap = new SimpleCommandMap();
			$redstoneEnabled = $this->configGroup->getPropertyBool(Yml::REDSTONE_ENABLED, true);
			$redstoneWorlds = $this->configGroup->getProperty(Yml::REDSTONE_WORLDS, []);
			RedstoneConfig::configure(
				$this->configGroup->getPropertyInt(Yml::REDSTONE_MAX_WIRE_NETWORK_SIZE, 65536),
				$this->configGroup->getPropertyInt(Yml::REDSTONE_MAX_SCHEDULED_UPDATES, 262144),
				$this->configGroup->getPropertyInt(Yml::REDSTONE_MAX_UPDATES_PER_TICK, 8192),
				$this->configGroup->getPropertyBool(Yml::REDSTONE_PISTONS_ENABLED, true),
				$this->configGroup->getPropertyBool(Yml::REDSTONE_DISPENSERS_ENABLED, true),
				$this->configGroup->getPropertyInt(Yml::REDSTONE_MAX_PISTON_ACTIONS_PER_TICK, 1024),
				$this->configGroup->getPropertyInt(Yml::REDSTONE_MAX_DISPENSER_ACTIONS_PER_TICK, 4096),
				$redstoneEnabled,
				$this->configGroup->getPropertyString(Yml::REDSTONE_WORLD_POLICY, RedstoneConfig::WORLD_POLICY_ALL),
				is_array($redstoneWorlds) ? $redstoneWorlds : []
			);
			TntConfig::configure(
				$this->configGroup->getPropertyBool(Yml::TNT_LIMITS_ENABLED, false),
				$this->configGroup->getPropertyInt(Yml::TNT_LIMITS_MAX_ACTIVE_PER_CHUNK, 64),
				$this->configGroup->getPropertyInt(Yml::TNT_LIMITS_MAX_ACTIVE_NEARBY, 192),
				$this->configGroup->getPropertyInt(Yml::TNT_LIMITS_MAX_IGNITIONS_PER_CHUNK_PER_TICK, 24),
				$this->configGroup->getPropertyInt(Yml::TNT_LIMITS_MAX_DISPENSER_IGNITIONS_PER_SECOND, 20)
			);
			HopperConfig::configure(
				$this->configGroup->getPropertyBool(Yml::HOPPERS_ENABLED, true),
				$this->configGroup->getPropertyInt(Yml::HOPPERS_TRANSFER_COOLDOWN, 8),
				$this->configGroup->getPropertyInt(Yml::HOPPERS_ITEMS_PER_TRANSFER, 1),
				$this->configGroup->getPropertyInt(Yml::HOPPERS_MAX_UPDATES_PER_TICK, 512)
			);
			FallingBlock::setFastFalling($this->configGroup->getPropertyBool(Yml::BLOCK_PHYSICS_FAST_FALLING_BLOCKS, false));
			ItemEntity::setMergeRadius($this->getConfiguredMergeRadius(Yml::ENTITIES_ITEM_MERGE_RADIUS, ItemEntity::MAX_MERGE_RADIUS));
			ExperienceOrb::setMergeRadius($this->getConfiguredMergeRadius(Yml::ENTITIES_XP_ORB_MERGE_RADIUS, ExperienceOrb::MAX_MERGE_RADIUS));
			if($redstoneEnabled){
				DispensableItemManager::init();
				ComparatorWeightRegistry::init();
			}

			$this->craftingManager = CraftingManagerFromDataHelper::make(BedrockDataFiles::RECIPES);

			$this->resourceManager = new ResourcePackManager($this->paths->resourcePacks(), $this->paths->resourcePacksToml(), $this->logger);

			$this->pluginManager = new PluginManager($this, PluginGraylist::fromArray([
				"mode" => $this->configGroup->getProperty("plugins.mode"),
				"names" => $this->configGroup->getProperty("plugins.names")
			]));
			$this->pluginManager->registerInterface(new PharPluginLoader($this->autoloader));
			$this->pluginManager->registerInterface(new ScriptPluginLoader());

			$providerManager = new WorldProviderManager();
			if(
				($format = $providerManager->getProviderByName($formatName = $this->configGroup->getPropertyString(Yml::WORLD_DEFAULT_FORMAT, ""))) !== null &&
				$format instanceof WritableWorldProviderManagerEntry
			){
				$providerManager->setDefault($format);
			}elseif($formatName !== ""){
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_level_badDefaultFormat($formatName)));
			}

			$this->worldManager = new WorldManager($this, $this->paths->worlds(), $providerManager);
			$migrationMode = $this->configGroup->getPropertyString(Yml::WORLD_FORMAT_MIGRATION, WorldMigration::MODE_MANUAL);
			if($migrationMode === WorldMigration::MODE_OFF || $migrationMode === WorldMigration::MODE_MANUAL || $migrationMode === WorldMigration::MODE_AUTOMATIC){
				$this->worldManager->setMigrationMode($migrationMode);
			}else{
				$this->logger->warning("Unknown world.format-migration \"$migrationMode\" in config/server.toml, using \"" . WorldMigration::MODE_MANUAL . "\"");
			}
			$this->worldManager->removeInterruptedWorldFiles();
			$this->redstoneWorldManager = new RedstoneManager($this);
			$this->worldManager->setAutoSave($this->configGroup->getConfigBool(ServerProperties::AUTO_SAVE, $this->worldManager->getAutoSave()));
			$this->worldManager->setAutoSaveInterval($this->configGroup->getPropertyInt(Yml::WORLD_AUTOSAVE_INTERVAL, $this->worldManager->getAutoSaveInterval()));

			$this->updater = new UpdateChecker($this, $this->configGroup->getPropertyString(Yml::AUTO_UPDATER_HOST, ""));

			$this->queryInfo = new QueryInfo($this);

			$this->playerDataPool = new AsyncPool(1, 256, $this->autoloader, $this->logger, $this->tickSleeper, $this->gcThreshold, $this->phpAutomaticGc);
			$this->playerDataProvider = new DatFilePlayerDataProvider($this->paths->players(), $this->playerDataPool);

			register_shutdown_function($this->crashDump(...));

			$loadErrorCount = 0;
			$this->pluginManager->loadPlugins($this->pluginPath, $loadErrorCount);
			if($loadErrorCount > 0){
				$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_plugin_someLoadErrors()));
				$this->forceShutdownExit();
				return;
			}
			if(!$this->enablePlugins(PluginEnableOrder::STARTUP)){
				$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_plugin_someEnableErrors()));
				$this->forceShutdownExit();
				return;
			}

			//worlds decode chunks with the custom block palette, so it must be final before any world loads
			$blockRegistry = block\custom\BlockRegistry::getInstance();
			$blockRegistry->finalize(TypeConverter::getInstance(), CreativeInventory::getInstance(), $this->asyncPool);
			if($blockRegistry->getIdentifiers() !== [] && $this->resourceManager->getResourceStack() === []){
				$this->logger->warning("Custom blocks are registered without a resource pack. Their textures and models require a compatible resource pack");
			}

			if(!$this->startupPrepareWorlds() || !$this->awaitStartupWorldLoads()){
				$this->forceShutdownExit();
				return;
			}

			if(!$this->enablePlugins(PluginEnableOrder::POSTWORLD)){
				$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_plugin_someEnableErrors()));
				$this->forceShutdownExit();
				return;
			}

			item\custom\ItemRegistry::getInstance()->finalize(TypeConverter::getInstance(), CreativeInventory::getInstance(), $blockRegistry->getItemTypeEntries());
			if(item\custom\ItemRegistry::getInstance()->getIdentifiers() !== [] && $this->resourceManager->getResourceStack() === []){
				$this->logger->warning("Custom items are registered without a resource pack. Item icons and equipped armor models require a compatible resource pack");
			}

			//the first player to join would otherwise build these mid-game, stalling the main thread for a few hundred ms
			StaticPacketCache::getInstance();
			CraftingDataCache::getInstance()->getCache($this->craftingManager);
			CreativeInventoryCache::getInstance()->prepare(CreativeInventory::getInstance());

			if(!$this->awaitStartupWorldLoads()){
				$this->forceShutdownExit();
				return;
			}
			$startup = new ServerStartupEvent();
			$startup->call();
			$startupCompletion = $startup->getCompletion();
			$this->awaitStartupPromise($startupCompletion);
			if(($failure = $startupCompletion->reason()) !== null){
				$this->logger->critical("A plugin could not finish starting: " . $failure->getMessage());
				$this->logger->logException($failure);
				$this->forceShutdownExit();
				return;
			}
			unset($startup, $startupCompletion);
			if(!$this->awaitStartupWorldLoads()){
				$this->forceShutdownExit();
				return;
			}

			if(!$this->startupPrepareNetworkInterfaces()){
				$this->forceShutdownExit();
				return;
			}

			$this->configGroup->save();

			$this->logger->info($this->language->translate(KnownTranslationFactory::quark_server_defaultGameMode($this->getGamemode()->getTranslatableName())));
			$highlight = TextFormat::AQUA;
			$reset = TextFormat::RESET;
			$github = VersionInfo::GITHUB_URL;
			$splash = "\n\n";
			foreach([
				KnownTranslationFactory::quark_server_url_discord("{$highlight}https://discord.gg/Yv9qPRQNc3{$reset}"),
				KnownTranslationFactory::quark_server_url_docs("{$highlight}{$github}/blob/main/README.md{$reset}"),
				KnownTranslationFactory::quark_server_url_sourceCode("{$highlight}{$github}{$reset}"),
				KnownTranslationFactory::quark_server_url_bugReporting("{$highlight}{$github}/issues{$reset}")
			] as $link){
				$splash .= "- " . $this->language->translate($link) . "\n";
			}
			$this->logger->info($splash);

			$this->logger->info($this->language->translate(KnownTranslationFactory::quark_server_startFinished(strval(round(microtime(true) - $this->startTime, 3)))));

			$forwarder = new BroadcastLoggerForwarder($this, $this->logger, $this->language);
			$this->subscribeToBroadcastChannel(self::BROADCAST_CHANNEL_ADMINISTRATIVE, $forwarder);
			$this->subscribeToBroadcastChannel(self::BROADCAST_CHANNEL_USERS, $forwarder);

			//TODO: move console parts to a separate component
			if($this->configGroup->getPropertyBool(Yml::CONSOLE_ENABLE_INPUT, true)){
				$this->console = new ConsoleReaderChildProcessDaemon($this->logger);
			}

			$this->tickProcessor();
			$this->forceShutdown();
		}catch(\Throwable $e){
			$this->exceptionHandler($e);
		}
	}

	/** @param Promise<mixed> $promise */
	private function awaitStartupPromise(Promise $promise) : void{
		while($this->isRunning() && $promise->isPending()){
			$this->tickSleeper->sleepUntilNotification();
		}
	}

	private function awaitStartupWorldLoads() : bool{
		while($this->isRunning() && ($pending = $this->worldManager->getPendingWorldLoads()) !== []){
			$this->awaitStartupPromise(Promise::allSettled($pending));
		}
		return $this->isRunning();
	}

	private function startupLoadWorld(string $name) : ?bool{
		$load = $this->worldManager->loadWorldAsync($name, true);
		$this->awaitStartupPromise($load);
		if(!$this->isRunning()){
			return null;
		}
		if(($failure = $load->reason()) !== null){
			$this->logger->error("Unable to load startup world \"$name\": " . $failure->getMessage());
			return null;
		}
		return $load->value();
	}

	private function startupPrepareWorlds() : bool{
		$getGeneratorEntry = function(string $generatorName, string $generatorOptions, string $worldName) : ?GeneratorManagerEntry{
			$generatorEntry = GeneratorManager::getInstance()->getGenerator($generatorName);
			if($generatorEntry === null){
				$this->logger->error($this->language->translate(KnownTranslationFactory::quark_level_generationError(
					$worldName,
					KnownTranslationFactory::quark_level_unknownGenerator($generatorName)
				)));
				return null;
			}
			try{
				$generatorEntry->validateGeneratorOptions($generatorOptions);
			}catch(InvalidGeneratorOptionsException $e){
				$this->logger->error($this->language->translate(KnownTranslationFactory::quark_level_generationError(
					$worldName,
					KnownTranslationFactory::quark_level_invalidGeneratorOptions($generatorOptions, $generatorName, $e->getMessage())
				)));
				return null;
			}
			return $generatorEntry;
		};

		$anyWorldFailedToLoad = false;
		$failedWorlds = [];

		foreach(Utils::promoteKeys((array) $this->configGroup->getProperty(Yml::WORLDS, [])) as $name => $options){
			if(!is_string($name)){
				//TODO: this probably should be an error
				continue;
			}
			if($options === null){
				$options = [];
			}elseif(!is_array($options)){
				//TODO: this probably should be an error
				continue;
			}
			if(!$this->worldManager->isValidWorldName($name)){
				$this->logger->error("Invalid world name \"$name\" in config/server.toml");
				$anyWorldFailedToLoad = true;
				continue;
			}
			if(($loaded = $this->startupLoadWorld($name)) !== true){
				if(!$this->isRunning()){
					return false;
				}
				if($loaded === null || $this->worldManager->isWorldGenerated($name)){
					//allow checking if other worlds are loadable, so the user gets all the errors in one go
					$anyWorldFailedToLoad = true;
					$failedWorlds[$name] = true;
					continue;
				}
				$creationOptions = WorldCreationOptions::create();
				//TODO: error checking

				$generatorName = $options["generator"] ?? "default";
				$generatorOptions = isset($options["preset"]) && is_string($options["preset"]) ? $options["preset"] : "";

				$generatorEntry = $getGeneratorEntry($generatorName, $generatorOptions, $name);
				if($generatorEntry === null){
					$anyWorldFailedToLoad = true;
					continue;
				}
				$creationOptions->setGeneratorClass($generatorEntry->getGeneratorClass());
				$creationOptions->setGeneratorOptions($generatorOptions);

				$creationOptions->setDifficulty($this->getDifficulty());
				if(isset($options["difficulty"]) && is_string($options["difficulty"])){
					$creationOptions->setDifficulty(World::getDifficultyFromString($options["difficulty"]));
				}

				if(isset($options["seed"])){
					$convertedSeed = Generator::convertSeed((string) ($options["seed"] ?? ""));
					if($convertedSeed !== null){
						$creationOptions->setSeed($convertedSeed);
					}
				}

				if(isset($options["dimension"])){
					$dimension = is_string($options["dimension"]) ? DimensionRegistry::getInstance()->get($options["dimension"]) : null;
					if($dimension === null){
						$this->logger->error("Unknown dimension for world \"$name\" in config/server.toml");
						$anyWorldFailedToLoad = true;
						continue;
					}
					$creationOptions->setDimension($dimension);
				}

				$spawnPosition = $generatorEntry->getSpawnPosition($creationOptions->getSeed());
				if($spawnPosition !== null){
					$creationOptions->setSpawnPosition($spawnPosition);
				}

				if(!$this->worldManager->generateWorld($name, $creationOptions)){
					$this->logger->error("Could not generate world \"$name\"");
					$anyWorldFailedToLoad = true;
					$failedWorlds[$name] = true;
				}
			}
		}

		if($this->worldManager->getDefaultWorld() === null){
			$default = $this->configGroup->getConfigString(ServerProperties::DEFAULT_WORLD_NAME, "world");
			if(!$this->worldManager->isValidWorldName($default)){
				$this->logger->warning("world.name \"$default\" is not a valid world name, using default");
				$default = "world";
				$this->configGroup->setConfigString(ServerProperties::DEFAULT_WORLD_NAME, "world");
			}
			if(isset($failedWorlds[$default])){
				$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_level_defaultError()));
				return false;
			}
			if(($loaded = $this->startupLoadWorld($default)) !== true){
				if($loaded === null || $this->worldManager->isWorldGenerated($default)){
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_level_defaultError()));

					return false;
				}
				$generatorName = $this->configGroup->getConfigString(ServerProperties::DEFAULT_WORLD_GENERATOR);
				$generatorOptions = $this->configGroup->getConfigString(ServerProperties::DEFAULT_WORLD_GENERATOR_SETTINGS);
				$generatorEntry = $getGeneratorEntry($generatorName, $generatorOptions, $default);

				if($generatorEntry === null){
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_level_defaultError()));
					return false;
				}
				$creationOptions = WorldCreationOptions::create()
					->setGeneratorClass($generatorEntry->getGeneratorClass())
					->setGeneratorOptions($generatorOptions);
				$convertedSeed = Generator::convertSeed($this->configGroup->getConfigString(ServerProperties::DEFAULT_WORLD_SEED));
				if($convertedSeed !== null){
					$creationOptions->setSeed($convertedSeed);
				}
				$creationOptions->setDifficulty($this->getDifficulty());

				$spawnPosition = $generatorEntry->getSpawnPosition($creationOptions->getSeed());
				if($spawnPosition !== null){
					$creationOptions->setSpawnPosition($spawnPosition);
				}

				if(!$this->worldManager->generateWorld($default, $creationOptions)){
					$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_level_defaultError()));
					return false;
				}
			}

			$world = $this->worldManager->getWorldByName($default);
			if($world === null){
				throw new AssumptionFailedError("We just loaded/generated the default world, so it must exist");
			}
			$this->worldManager->setDefaultWorld($world);
		}

		return !$anyWorldFailedToLoad;
	}

	private function startupPrepareQueryInterface(string $ip, int $port, bool $ipV6) : void{
		if(!RakLibTransport::isListeningOn($this->network, $ip, $port, $ipV6)){
			$this->network->registerInterface(new DedicatedQueryNetworkInterface($ip, $port, $ipV6, new log\SourceLogger($this->logger, "Dedicated Query Interface")));
		}
		$prettyIp = $ipV6 ? "[$ip]" : $ip;
		$this->logger->info($this->language->translate(KnownTranslationFactory::quark_server_query_running($prettyIp, (string) $port)));
	}

	private function startupPrepareNetworkInterfaces() : bool{
		foreach(array_slice(explode(
			",",
			$this->configGroup->getPropertyString(Yml::TRANSPORT_NAME, BedwireTransport::NAME),
			limit: self::MAX_ACTIVE_TRANSPORTS + 1
		), 0, self::MAX_ACTIVE_TRANSPORTS) as $name){
			$name = strtolower(trim($name));
			if($name === ""){
				continue;
			}
			if($this->network->getTransport($name) === null){
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_transport_unknown($name)));
				continue;
			}
			$this->network->activateTransport($name);
		}

		$active = array_keys($this->network->getActiveTransports());
		if($this->proxyOnly && $active !== [BedwireTransport::NAME] && $active !== [IrisTransport::NAME]){
			$this->logger->emergency(Yml::NETWORK_PROXY_ONLY . " requires a single game transport, nethernet or iris");
			return false;
		}

		$typeConverter = TypeConverter::getInstance();
		$packetBroadcaster = new StandardPacketBroadcaster($this);
		try{
			$this->network->startActiveTransports($packetBroadcaster, new StandardEntityEventBroadcaster($packetBroadcaster, $typeConverter), $typeConverter);
		}catch(NetworkInterfaceStartException $e){
			$this->logger->emergency($e->getMessage());
			return false;
		}
		if(count($this->network->getInterfaces()) === 0){
			$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_server_transport_noneConfigured()));
			return false;
		}

		if(!$this->proxyOnly && $this->configGroup->getConfigBool(ServerProperties::ENABLE_QUERY, true)){
			$this->startupPrepareQueryInterface($this->getIp(), $this->getPort(), false);
			if($this->configGroup->getConfigBool(ServerProperties::ENABLE_IPV6, true)){
				$this->startupPrepareQueryInterface($this->getIpV6(), $this->getPortV6(), true);
			}
			$this->network->registerRawPacketHandler(new QueryHandler($this));
		}

		foreach($this->getIPBans()->getEntries() as $entry){
			$this->network->blockAddress($entry->getName(), -1);
		}

		if(!$this->proxyOnly && $this->configGroup->getPropertyBool(Yml::NETWORK_UPNP_FORWARDING, false)){
			$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_upnp_deprecated()));
			$this->network->registerInterface(new UPnPNetworkInterface($this->logger, Internet::getInternalIP(), $this->getPort()));
		}

		return true;
	}

	/**
	 * Subscribes to a particular message broadcast channel.
	 * The channel ID can be any arbitrary string.
	 */
	public function subscribeToBroadcastChannel(string $channelId, CommandSender $subscriber) : void{
		$this->broadcastSubscribers[$channelId][spl_object_id($subscriber)] = $subscriber;
	}

	/**
	 * Unsubscribes from a particular message broadcast channel.
	 */
	public function unsubscribeFromBroadcastChannel(string $channelId, CommandSender $subscriber) : void{
		if(isset($this->broadcastSubscribers[$channelId][spl_object_id($subscriber)])){
			if(count($this->broadcastSubscribers[$channelId]) === 1){
				unset($this->broadcastSubscribers[$channelId]);
			}else{
				unset($this->broadcastSubscribers[$channelId][spl_object_id($subscriber)]);
			}
		}
	}

	/**
	 * Unsubscribes from all broadcast channels.
	 */
	public function unsubscribeFromAllBroadcastChannels(CommandSender $subscriber) : void{
		foreach(Utils::stringifyKeys($this->broadcastSubscribers) as $channelId => $recipients){
			$this->unsubscribeFromBroadcastChannel($channelId, $subscriber);
		}
	}

	/**
	 * Returns a list of all the CommandSenders subscribed to the given broadcast channel.
	 *
	 * @return CommandSender[]
	 * @phpstan-return array<int, CommandSender>
	 */
	public function getBroadcastChannelSubscribers(string $channelId) : array{
		return $this->broadcastSubscribers[$channelId] ?? [];
	}

	/**
	 * @param CommandSender[]|null $recipients
	 */
	public function broadcastMessage(Translatable|string $message, ?array $recipients = null) : int{
		$recipients = $recipients ?? $this->getBroadcastChannelSubscribers(self::BROADCAST_CHANNEL_USERS);

		foreach($recipients as $recipient){
			$recipient->sendMessage($message);
		}

		return count($recipients);
	}

	/**
	 * @return Player[]
	 */
	private function getPlayerBroadcastSubscribers(string $channelId) : array{
		/** @var Player[] $players */
		$players = [];
		foreach($this->broadcastSubscribers[$channelId] as $subscriber){
			if($subscriber instanceof Player){
				$players[spl_object_id($subscriber)] = $subscriber;
			}
		}
		return $players;
	}

	/**
	 * @param Player[]|null $recipients
	 */
	public function broadcastTip(string $tip, ?array $recipients = null) : int{
		$recipients = $recipients ?? $this->getPlayerBroadcastSubscribers(self::BROADCAST_CHANNEL_USERS);

		foreach($recipients as $recipient){
			$recipient->sendTip($tip);
		}

		return count($recipients);
	}

	/**
	 * @param Player[]|null $recipients
	 */
	public function broadcastPopup(string $popup, ?array $recipients = null) : int{
		$recipients = $recipients ?? $this->getPlayerBroadcastSubscribers(self::BROADCAST_CHANNEL_USERS);

		foreach($recipients as $recipient){
			$recipient->sendPopup($popup);
		}

		return count($recipients);
	}

	/**
	 * @param int           $fadeIn     Duration in ticks for fade-in. If -1 is given, client-sided defaults will be used.
	 * @param int           $stay       Duration in ticks to stay on screen for
	 * @param int           $fadeOut    Duration in ticks for fade-out.
	 * @param Player[]|null $recipients
	 */
	public function broadcastTitle(string $title, string $subtitle = "", int $fadeIn = -1, int $stay = -1, int $fadeOut = -1, ?array $recipients = null) : int{
		$recipients = $recipients ?? $this->getPlayerBroadcastSubscribers(self::BROADCAST_CHANNEL_USERS);

		foreach($recipients as $recipient){
			$recipient->sendTitle($title, $subtitle, $fadeIn, $stay, $fadeOut);
		}

		return count($recipients);
	}

	/**
	 * @internal
	 * Promises to compress the given batch buffer using the selected compressor, optionally on a separate thread.
	 *
	 * If the buffer is smaller than the batch-threshold (usually 256), the buffer will be compressed at level 0 if supported
	 * by the compressor. This means that the payload will be wrapped with the appropriate header and footer, but not
	 * actually compressed.
	 *
	 * If the buffer is larger than the async-compression-threshold (usually 10,000), the buffer may be compressed in
	 * a separate thread (if available).
	 *
	 * @param bool|null $sync Compression on the main thread (true) or workers (false). Default is automatic (null).
	 * @return Promise<string>|string
	 */
	public function prepareBatch(string $buffer, Compressor $compressor, ?bool $sync = null, ?PulseZone $pulse = null) : Promise|string{
		$pulse ??= PulseZones::$playerNetworkSendCompress;
		$scope = $pulse->start();
		try{

			$threshold = $compressor->getCompressionThreshold();
			if($threshold === null || strlen($buffer) < $compressor->getCompressionThreshold()){
				$compressionType = CompressionAlgorithm::NONE;
				$compressed = $buffer;

			}else{
				$sync ??= !$this->networkCompressionAsync;

				if(!$sync && strlen($buffer) >= $this->networkCompressionAsyncThreshold){
					/** @var Deferred<string> $deferred */
					$deferred = new Deferred();
					$this->asyncPool->submitTask(new CompressBatchTask($buffer, $deferred, $compressor));
					return $deferred->promise;
				}

				$compressionType = $compressor->getNetworkType();
				$compressed = $compressor->compress($buffer);
			}

			return chr($compressionType->value) . $compressed;
		}finally{
			$pulse->stop($scope);
		}
	}

	public function enablePlugins(PluginEnableOrder $type) : bool{
		$allSuccess = true;
		foreach($this->pluginManager->getPlugins() as $plugin){
			if(!$plugin->isEnabled() && $plugin->getDescription()->getOrder() === $type){
				if(!$this->pluginManager->enablePlugin($plugin)){
					$allSuccess = false;
				}
			}
		}

		return $allSuccess;
	}

	/**
	 * Executes a command from a CommandSender
	 */
	public function dispatchCommand(CommandSender $sender, string $commandLine, bool $internal = false) : bool{
		if(!$internal){
			$ev = new CommandEvent($sender, $commandLine);
			$ev->call();
			if($ev->isCancelled()){
				return false;
			}

			$commandLine = $ev->getCommand();
			$this->logCommand($sender, $commandLine);
		}

		return $this->commandMap->dispatch($sender, $commandLine);
	}

	private function logCommand(CommandSender $sender, string $commandLine) : void{
		if(!$this->logger instanceof MainLogger){
			return;
		}
		$line = ltrim($commandLine);
		$label = substr($line, 0, strcspn($line, " \t\r\n"));
		$command = $this->commandMap->getCommand($label);
		$message = match(true){
			$command === null => "/$label [unknown command]",
			isset(self::REDACTED_COMMANDS[$command->getName()]) => "/$label [redacted]",
			default => "/$line"
		};
		$this->logger->event("info", preg_replace('/[\x00-\x1F\x7F]/', " ", $message) ?? "", $sender instanceof ConsoleCommandSender ? "Console" : $sender->getName(), category: "command");
	}

	/**
	 * Shuts the server down correctly
	 */
	public function shutdown() : void{
		if($this->isRunning){
			$this->isRunning = false;
			$this->signalHandler->unregister();

			if(isset($this->pulse) && $this->pulse->getSession() !== null){
				$this->pulse->stop();
				$metadata = $this->getPulseReportMetadata();
				if($this->pulseReport !== null){
					$save = fn() => $this->saveShutdownPulseReport($metadata);
					$this->pulseReport->observe($save, $save);
				}else{
					$this->saveShutdownPulseReport($metadata);
				}
			}
		}
	}

	private function forceShutdownExit() : void{
		$this->forceShutdown();
		Process::kill(Process::pid());
	}

	public function forceShutdown() : void{
		if($this->hasStopped){
			return;
		}

		if($this->doTitleTick){
			echo "\x1b]0;\x07";
		}

		if($this->isRunning){
			$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_server_forcingShutdown()));
		}
		try{
			$this->hasStopped = true;

			$this->shutdown();

			if(isset($this->pluginManager)){
				$this->logger->debug("Disabling all plugins");
				$this->pluginManager->disablePlugins();
			}

			if(isset($this->network)){
				$this->network->getSessionManager()->close($this->configGroup->getPropertyString(Yml::SERVER_SHUTDOWN_MESSAGE, "Server closed"));
			}
			$this->drainPlayerData();

			if(isset($this->worldManager)){
				$this->logger->debug("Unloading all worlds");
				foreach($this->worldManager->getWorlds() as $world){
					try{
						$this->worldManager->unloadWorld($world, true);
					}catch(\Throwable $e){
						//one world failing to save must not keep the others from being saved and closed
						$this->logger->critical("World \"" . $world->getFolderName() . "\" was not saved completely: " . $e->getMessage());
						$this->logger->logException($e);
					}
				}
			}

			$this->logger->debug("Removing event handlers");
			HandlerListManager::global()->unregisterAll();

			if(isset($this->configGroup)){
				$this->logger->debug("Saving properties");
				$this->configGroup->save();
			}
			if(isset($this->accessStorage)){
				$this->accessStorage->close();
			}
			$killer = null;
			if($this->pulseReport !== null || $this->pulseReportPool !== null || (isset($this->pulse) && $this->pulse->getPendingOperations() > 0)){
				$this->logger->debug("Waiting for Pulse reports (up to 45 seconds)");
				$killer = new ServerKiller(45);
				$killer->setClassLoaders([$this->autoloader]);
				$killer->start();
			}
			try{
				$this->drainPulseReports();
				$this->pulseReportPool?->shutdown();
				$this->pulseReportPool = null;
				if(isset($this->playerDataPool)){
					$this->playerDataPool->shutdown();
				}
				if(isset($this->asyncPool)){
					$this->logger->debug("Shutting down async task worker pool");
					$this->asyncPool->shutdown();
				}
			}finally{
				$killer?->quit();
			}
			$this->worldFilePool?->shutdown();

			if($this->console !== null){
				$this->logger->debug("Closing console");
				$this->console->quit();
			}

			if(isset($this->network)){
				$this->logger->debug("Stopping network interfaces");
				foreach($this->network->getInterfaces() as $interface){
					$this->logger->debug("Stopping network interface " . get_class($interface));
					$this->network->unregisterInterface($interface);
				}
			}
			Promise::setRejectionHandler(null);
		}catch(\Throwable $e){
			$this->logger->logException($e);
			$this->logger->emergency("Crashed while crashing, killing process");
			@Process::kill(Process::pid());
		}

	}

	public function getQueryInformation() : QueryInfo{
		return $this->queryInfo;
	}

	/**
	 * @param mixed[][]|null $trace
	 * @phpstan-param list<array<string, mixed>>|null $trace
	 */
	public function exceptionHandler(\Throwable $e, ?array $trace = null) : void{
		while(@ob_end_flush()){}
		global $lastError;

		if($trace === null){
			$trace = $e->getTrace();
		}

		//If this is a thread crash, this logs where the exception came from on the main thread, as opposed to the
		//crashed thread. This is intentional, and might be useful for debugging
		//Assume that the thread already logged the original exception with the correct stack trace
		$this->logger->logException($e, $trace);

		if($e instanceof ThreadCrashException){
			$info = $e->getCrashInfo();
			$type = $info->getType();
			$errstr = $info->getMessage();
			$errfile = $info->getFile();
			$errline = $info->getLine();
			$printableTrace = $info->getTrace();
			$thread = $info->getThreadName();
		}else{
			$type = get_class($e);
			$errstr = $e->getMessage();
			$errfile = $e->getFile();
			$errline = $e->getLine();
			$printableTrace = Utils::printableTraceWithMetadata($trace);
			$thread = "Main";
		}

		$errstr = preg_replace('/\s+/', ' ', trim($errstr));

		$lastError = [
			"type" => $type,
			"message" => $errstr,
			"fullFile" => $errfile,
			"file" => Filesystem::cleanPath($errfile),
			"line" => $errline,
			"trace" => $printableTrace,
			"thread" => $thread
		];

		global $lastExceptionError, $lastError;
		$lastExceptionError = $lastError;
		$this->crashDump();
	}

	private function writeCrashDumpFile(CrashDump $dump) : string{
		$crashFolder = $this->paths->crashes();
		try{
			Filesystem::ensureDirectory($crashFolder);
		}catch(\RuntimeException){
			throw new \RuntimeException("Unable to create crash report directory: $crashFolder");
		}
		$crashDumpPath = Path::join($crashFolder, "crash_" . date("Y-m-d_H.i.s_T", (int) $dump->getData()->time) . "_" . bin2hex(random_bytes(8)) . ".txt");
		$temporary = $crashDumpPath . ".tmp";

		$fp = @fopen($temporary, "xb");
		if(!is_resource($fp)){
			throw new \RuntimeException("Unable to open new file to generate crashdump");
		}
		try{
			$writer = new CrashDumpRenderer($fp, $dump->getData());
			$writer->renderHumanReadable();
			$dump->encodeData($writer);
			if(!fflush($fp)){
				throw new \RuntimeException("Unable to flush crash report");
			}
		} catch(\Throwable $e){
			fclose($fp);
			@unlink($temporary);
			throw $e;
		}
		if(!fclose($fp) || file_exists($crashDumpPath) || is_link($crashDumpPath) || !@rename($temporary, $crashDumpPath)){
			@unlink($temporary);
			throw new \RuntimeException("Unable to publish crash report: $crashDumpPath");
		}
		$limit = isset($this->configGroup) ? $this->configGroup->getPropertyInt("diagnostics.max-crash-reports", 0) : 0;
		if($limit > 0){
			try{
				Filesystem::retainNewestFiles($crashFolder, "crash_", ".txt", $limit, $crashDumpPath);
			}catch(\RuntimeException $e){
				$this->logger->warning("Crash report retention failed: " . $e->getMessage());
			}
		}
		return $crashDumpPath;
	}

	public function crashDump() : void{
		while(@ob_end_flush()){}
		if(!$this->isRunning){
			return;
		}
		$this->hasStopped = false;

		ini_set("error_reporting", '0');
		ini_set("memory_limit", '-1'); //Fix error dump not dumped on memory problems
		try{
			$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_crash_create()));
			$dump = new CrashDump($this, $this->pluginManager ?? null);
			$error = $dump->getData()->error;
			$this->logger->emergency(sprintf("%s: %s in %s:%s\n%s", $error["type"], $error["message"], $error["file"], $error["line"], implode("\n", $dump->getData()->trace)));

			$crashDumpPath = $this->writeCrashDumpFile($dump);

			$this->logger->emergency($this->language->translate(KnownTranslationFactory::quark_crash_submit($crashDumpPath)));
		}catch(\Throwable $e){
			$this->logger->logException($e);
			try{
				$this->logger->critical($this->language->translate(KnownTranslationFactory::quark_crash_error($e->getMessage())));
			}catch(\Throwable $e){}
		}

		$this->forceShutdown();
		$this->isRunning = false;

		//Force minimum uptime to be >= 120 seconds, to reduce the impact of spammy crash loops
		$uptime = time() - ((int) $this->startTime);
		$minUptime = 120;
		$spacing = $minUptime - $uptime;
		if($spacing > 0){
			echo "--- Uptime {$uptime}s - waiting {$spacing}s to throttle automatic restart (you can kill the process safely now) ---" . PHP_EOL;
			sleep($spacing);
		}
		@Process::kill(Process::pid());
		exit(1);
	}

	/**
	 * @return mixed[]
	 */
	public function __debugInfo() : array{
		return [];
	}

	public function getTickSleeper() : SleeperHandler{
		return $this->tickSleeper;
	}

	private function tickProcessor() : void{
		$this->nextTick = microtime(true);

		while($this->isRunning){
			$this->tick();

			//sleeps are self-correcting - if we undersleep 1ms on this tick, we'll sleep an extra ms on the next tick
			$this->tickSleeper->sleepUntil($this->nextTick);
		}
	}

	public function addOnlinePlayer(Player $player) : bool{
		$ev = new PlayerLoginEvent($player, "Plugin reason");
		$ev->call();
		if($ev->isCancelled() || !$player->isConnected()){
			$player->disconnect($ev->getKickMessage());

			return false;
		}

		$session = $player->getNetworkSession();
		$position = $player->getPosition();
		$this->logger->info($this->language->translate(KnownTranslationFactory::quark_player_logIn(
			TextFormat::AQUA . $player->getName() . TextFormat::RESET,
			$session->getIp(),
			(string) $session->getPort(),
			(string) $player->getId(),
			$position->getWorld()->getDisplayName(),
			(string) round($position->x, 4),
			(string) round($position->y, 4),
			(string) round($position->z, 4)
		)));

		NetworkSession::broadcastPlayerAdded($this->playerList, $player);
		$rawUUID = $player->getUniqueId()->getBytes();
		$this->playerList[$rawUUID] = $player;

		return true;
	}

	public function removeOnlinePlayer(Player $player) : void{
		if(isset($this->playerList[$rawUUID = $player->getUniqueId()->getBytes()])){
			unset($this->playerList[$rawUUID]);
			foreach($this->playerList as $p){
				$p->getNetworkSession()->onPlayerRemoved($player);
			}
		}
	}

	public function getLanguage() : Language{
		return $this->language;
	}

	public function isLanguageForced() : bool{
		return $this->forceLanguage;
	}

	/**
	 * @internal
	 */
	public function getAuthKeyProvider() : AuthKeyProvider{
		return $this->authKeyProvider;
	}

	public function getNetwork() : Network{
		return $this->network;
	}

	public function getNetworkCompressor() : Compressor {
		return $this->networkCompressor;
	}

	public function getMemoryManager() : MemoryManager{
		return $this->memoryManager;
	}

	private function titleTick() : void{
		$titleTickScope = PulseZones::$titleTick->start();

		$u = Process::getAdvancedMemoryUsage();
		$usage = sprintf("%g/%g/%g MB @ %d threads", round(($u[0] / 1024) / 1024, 2), round(($u[1] / 1024) / 1024, 2), round(($u[2] / 1024) / 1024, 2), Process::getThreadCount());

		$online = count($this->playerList);
		$connecting = $this->network->getConnectionCount() - $online;
		$bandwidthStats = $this->network->getBandwidthTracker();

		echo "\x1b]0;" . $this->getName() . " " .
			$this->getQuarkVersion() .
			" | Online $online/" . $this->maxPlayers .
			($connecting > 0 ? " (+$connecting connecting)" : "") .
			" | Memory " . $usage .
			" | U " . round($bandwidthStats->getSend()->getAverageBytes() / 1024, 2) .
			" D " . round($bandwidthStats->getReceive()->getAverageBytes() / 1024, 2) .
			" kB/s | TPS " . $this->getTicksPerSecondAverage() .
			" | Load " . $this->getTickUsageAverage() . "%\x07";

		PulseZones::$titleTick->stop($titleTickScope);
	}

	/**
	 * Tries to execute a server tick
	 */
	private function tick() : void{
		$tickTime = microtime(true);
		if(($tickTime - $this->nextTick) < -0.025){ //Allow half a tick of diff
			return;
		}

		$pulseSession = Pulse::getSession();
		Pulse::beginTick();
		$serverTickScope = PulseZones::$serverTick->start();
		try{
			++$this->tickCounter;

			$schedulerScope = PulseZones::$scheduler->start();
			$this->pluginManager->tickSchedulers($this->tickCounter);
			PulseZones::$scheduler->stop($schedulerScope);

			$schedulerAsyncScope = PulseZones::$schedulerAsync->start();
			$this->asyncPool->collectTasks();
			if($this->playerDataTails !== []){
				$this->playerDataPool->collectTasks();
			}
			PulseZones::$schedulerAsync->stop($schedulerAsyncScope);

			// Include input received during scheduler work in this tick's movement publication.
			$this->network->processPendingInput();
			$this->worldManager->tick($this->tickCounter);
			$this->redstoneWorldManager?->tick();

			//one resync per tick for any number of command map changes
			$softEnumChanges = $this->commandMap->consumeSoftEnumChanges();
			if($this->commandMap->consumeClientMetadataChanges()){
				//the new command list carries the current soft enum values
				foreach($this->getOnlinePlayers() as $player){
					if($player->isConnected()){
						$player->getNetworkSession()->syncAvailableCommands();
					}
				}
			}elseif(count($softEnumChanges) !== 0){
				foreach($this->getOnlinePlayers() as $player){
					if($player->isConnected()){
						$player->getNetworkSession()->syncSoftEnums($softEnumChanges);
					}
				}
			}

			$connectionScope = PulseZones::$connection->start();
			$this->network->tick();
			PulseZones::$connection->stop($connectionScope);

			if(($this->tickCounter % self::TARGET_TICKS_PER_SECOND) === 0){
				if($this->doTitleTick){
					$this->titleTick();
				}
				$this->currentTPS = self::TARGET_TICKS_PER_SECOND;
				$this->currentUse = 0;

				$queryRegenerateEvent = new QueryRegenerateEvent(new QueryInfo($this));
				$queryRegenerateEvent->call();
				$this->queryInfo = $queryRegenerateEvent->getQueryInfo();

				$this->network->updateName();
				$this->network->getBandwidthTracker()->rotateAverageHistory();
			}

			if(($this->tickCounter % self::TICKS_PER_WORLD_CACHE_CLEAR) === 0){
				foreach($this->worldManager->getWorlds() as $world){
					$world->clearCache();
				}
			}

			if(($this->tickCounter % self::TICKS_PER_TPS_OVERLOAD_WARNING) === 0 && $this->getTicksPerSecondAverage() < self::TPS_OVERLOAD_WARNING_THRESHOLD){
				$this->logger->warning($this->language->translate(KnownTranslationFactory::quark_server_tickOverload()));
			}

			$this->memoryManager->check();

			if($this->console !== null){
				$serverCommandScope = PulseZones::$serverCommand->start();
				while(($line = $this->console->readLine()) !== null){
					$this->consoleSender ??= new ConsoleCommandSender($this, $this->language);
					$this->dispatchCommand($this->consoleSender, $line);
				}
				PulseZones::$serverCommand->stop($serverCommandScope);
			}
		}finally{
			PulseZones::$serverTick->stop($serverTickScope);
			if(Pulse::getSession() === $pulseSession){ Pulse::endTick(); }
			$this->pulse->checkDuration();
		}

		$now = microtime(true);
		$totalTickTimeSeconds = $now - $tickTime + ($this->tickSleeper->getNotificationProcessingTime() / 1_000_000_000);
		$this->currentTPS = min(self::TARGET_TICKS_PER_SECOND, 1 / max(0.001, $totalTickTimeSeconds));
		$this->currentUse = min(1, $totalTickTimeSeconds / self::TARGET_SECONDS_PER_TICK);
		if($this->pulseAutoCaptureNs > 0){
			$this->checkPulseAutoCapture((int) ($totalTickTimeSeconds * 1_000_000_000));
		}

		$idx = $this->tickCounter % self::TARGET_TICKS_PER_SECOND;
		$this->tickAverage[$idx] = $this->currentTPS;
		$this->useAverage[$idx] = $this->currentUse;
		$this->tickSleeper->resetNotificationProcessingTime();

		if(($this->nextTick - $tickTime) < -1){
			$this->nextTick = $tickTime;
		}else{
			$this->nextTick += self::TARGET_SECONDS_PER_TICK;
		}
	}
}
