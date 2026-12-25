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
 * All World related classes are here, like Generators, Populators, Noise, ...
 */
namespace quark\world;

use Bedwire\Nbt as NativeNbt;
use pocketmine\nbt\NbtException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\network\mcpe\protocol\types\LevelSoundEvent;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\utils\Limits;
use pocketmine\world\format\LightArray;
use quark\block\Air;
use quark\block\Block;
use quark\block\BlockTypeIds;
use quark\block\Liquid;
use quark\block\RuntimeBlockStateRegistry;
use quark\block\tile\Spawnable;
use quark\block\tile\Tile;
use quark\block\tile\TileFactory;
use quark\block\UnknownBlock;
use quark\block\utils\CropGrowthHelper;
use quark\block\utils\SupportType;
use quark\block\VanillaBlocks;
use quark\CoreConfig;
use quark\data\bedrock\BiomeIds;
use quark\data\bedrock\block\BlockStateData;
use quark\data\bedrock\block\BlockStateDeserializeException;
use quark\data\SavedDataLoadingException;
use quark\entity\Entity;
use quark\entity\EntityFactory;
use quark\entity\Human;
use quark\entity\Living;
use quark\entity\Location;
use quark\entity\NeverSavedWithChunkEntity;
use quark\entity\object\AreaEffectCloud;
use quark\entity\object\ExperienceOrb;
use quark\entity\object\FallingBlock;
use quark\entity\object\FireworkRocket;
use quark\entity\object\ItemEntity;
use quark\entity\object\PrimedTNT;
use quark\entity\projectile\Projectile;
use quark\event\block\BlockBreakEvent;
use quark\event\block\BlockPlaceEvent;
use quark\event\block\BlockUpdateEvent;
use quark\event\entity\EntityDamageEvent;
use quark\event\player\PlayerInteractEvent;
use quark\event\world\ChunkLoadEvent;
use quark\event\world\ChunkPopulateEvent;
use quark\event\world\ChunkUnloadEvent;
use quark\event\world\LightningStrikeEvent;
use quark\event\world\SpawnChangeEvent;
use quark\event\world\WorldDifficultyChangeEvent;
use quark\event\world\WorldDisplayNameChangeEvent;
use quark\event\world\WorldParticleEvent;
use quark\event\world\WorldSaveEvent;
use quark\event\world\WorldSoundEvent;
use quark\event\world\WorldWeatherChangeEvent;
use quark\item\Item;
use quark\item\ItemUseResult;
use quark\item\LegacyStringToItemParser;
use quark\item\StringToItemParser;
use quark\item\VanillaItems;
use quark\lang\KnownTranslationFactory;
use quark\math\AxisAlignedBB;
use quark\math\collision\CollisionRegion;
use quark\math\collision\Spatial;
use quark\math\Facing;
use quark\math\Vector3;
use quark\network\mcpe\convert\BlockTranslator;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\NetworkBroadcastUtils;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\player\Player;
use quark\scheduler\AsyncPool;
use quark\Server;
use quark\utils\AssumptionFailedError;
use quark\utils\ReversePriorityQueue;
use quark\utils\Utils;
use quark\world\biome\Biome;
use quark\world\biome\BiomeRegistry;
use quark\world\format\Chunk;
use quark\world\format\io\ChunkData;
use quark\world\format\io\exception\CorruptedChunkException;
use quark\world\format\io\GlobalBlockStateHandlers;
use quark\world\format\io\leveldb\LevelDB;
use quark\world\format\io\MetadataWorldProvider;
use quark\world\format\io\WritableWorldProvider;
use quark\world\format\io\zigrite\ZigriteDB;
use quark\world\format\SubChunk;
use quark\world\generator\executor\AsyncGeneratorExecutor;
use quark\world\generator\executor\GeneratorExecutor;
use quark\world\generator\executor\GeneratorExecutorSetupParameters;
use quark\world\generator\executor\SyncGeneratorExecutor;
use quark\world\generator\GeneratorManager;
use quark\world\light\BlockLightUpdate;
use quark\world\light\LightPopulationTask;
use quark\world\light\NativeLight;
use quark\world\light\SkyLightUpdate;
use quark\world\metadata\WorldMetadata;
use quark\world\particle\BlockBreakParticle;
use quark\world\particle\Particle;
use quark\world\sound\BlockPlaceSound;
use quark\world\sound\EntityAttackSound;
use quark\world\sound\Sound;
use quark\world\utils\SubChunkExplorer;
use quark\YmlServerProperties;
use Vow\CancelledException;
use Vow\Deferred;
use Vow\Promise;
use function abs;
use function array_filter;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_sum;
use function assert;
use function ceil;
use function chr;
use function cos;
use function count;
use function floor;
use function get_class;
use function hash;
use function implode;
use function in_array;
use function intdiv;
use function is_a;
use function max;
use function microtime;
use function min;
use function morton2d_decode;
use function morton2d_encode;
use function morton3d_decode;
use function morton3d_encode;
use function mt_rand;
use function preg_match;
use function sort;
use function spl_object_id;
use function strtolower;
use function trim;
use const M_PI;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

#include <rules/World.h>

/**
 * @phpstan-type ChunkPosHash int
 * @phpstan-type BlockPosHash int
 * @phpstan-type ChunkBlockPosHash int
 */
class World implements ChunkManager{

	private static int $worldIdCounter = 1;

	public const Y_MAX = 320;
	public const Y_MIN = -64;

	public const TIME_DAY = 1000;
	public const TIME_NOON = 6000;
	public const TIME_SUNSET = 12000;
	public const TIME_NIGHT = 13000;
	public const TIME_MIDNIGHT = 18000;
	public const TIME_SUNRISE = 23000;

	public const TIME_FULL = 24000;

	/** Past this the active chunk set built every tick gets expensive, and nothing that far is near a player anyway. */
	public const MAX_ACTIVATION_RANGE = 256;

	public const DIFFICULTY_PEACEFUL = 0;
	public const DIFFICULTY_EASY = 1;
	public const DIFFICULTY_NORMAL = 2;
	public const DIFFICULTY_HARD = 3;

	public const DEFAULT_TICKED_BLOCKS_PER_SUBCHUNK_PER_TICK = 3;
	private const RANDOM_TICK_RESCAN_TICKS = 16; //power of two, see tickChunks()

	//TODO: this could probably do with being a lot bigger
	private const BLOCK_CACHE_SIZE_CAP = 2048;
	/** Collision sections kept between cache clears, mixed sections cost about 16 KiB each */
	private const COLLISION_SECTION_CAP = 2048;
	/** Room for one more query on top of the soft cap, CollisionRegion refuses queries above 4096 sections */
	private const COLLISION_SECTION_LIMIT = self::COLLISION_SECTION_CAP + 4096;

	private const DEFERRED_SCHEDULED = 1;
	private const DEFERRED_NEIGHBOUR = 2;
	private const MAX_DEFERRED_BLOCK_UPDATES = 65536;
	/** Waits beyond this many ticks no longer move an update further ahead of others due on the same tick */
	private const MAX_SCHEDULED_UPDATE_WAIT = 65536;

	public const CHUNK_UNLOAD_DELAY = 30.0;
	private const UNLOAD_RETRY_DELAY = 5.0;

	/**
	 * @var Player[] entity runtime ID => Player
	 * @phpstan-var array<int, Player>
	 */
	private array $players = [];

	/**
	 * @var Entity[] entity runtime ID => Entity
	 * @phpstan-var array<int, Entity>
	 */
	private array $entities = [];
	/**
	 * @var Vector3[] entity runtime ID => Vector3
	 * @phpstan-var array<int, Vector3>
	 */
	private array $entityLastKnownPositions = [];

	/**
	 * @var Entity[][] chunkHash => [entity runtime ID => Entity]
	 * @phpstan-var array<ChunkPosHash, array<int, Entity>>
	 */
	private array $entitiesByChunk = [];
	/** @phpstan-var array<ChunkPosHash, array<int, Entity>> */
	private array $playerTouchCandidates = [];
	/** @phpstan-var array<ChunkPosHash, int> falling block entities in each chunk of $entitiesByChunk */
	private array $fallingBlockCounts = [];
	/**
	 * Falling blocks added during the running neighbour update pass that haven't moved, by chunk: their IDs, and the
	 * highest start in each column. Null outside the pass.
	 * @phpstan-var array<ChunkPosHash, array{0?: array<int, true>, 1?: array<int, int>}>|null
	 */
	private ?array $fallingStarts = null;

	/**
	 * @var Entity[] entity runtime ID => Entity
	 * @phpstan-var array<int, Entity>
	 */
	public array $updateEntities = [];

	private bool $deferringEntityMovement = false;
	/**
	 * Entities holding movement packets until the end of the entity tick.
	 * @phpstan-var array<int, Entity>
	 */
	private array $entitiesWithPendingMovement = [];

	private bool $inDynamicStateRecalculation = false;
	/**
	 * @var Block[][] chunkHash => [relativeBlockHash => Block]
	 * @phpstan-var array<ChunkPosHash, array<ChunkBlockPosHash, Block>>
	 */
	private array $blockCache = [];
	private int $blockCacheSize = 0;
	private CollisionRegion $collisionRegion;

	private int $sendTimeTicker = 0;

	private int $worldId;

	private int $providerGarbageCollectionTicker = 0;

	private int $minY;
	private int $maxY;
	private Dimension $dimension;
	//cached for the light and weather paths, which also run on worlds built without the constructor in tests
	private bool $hasSkyLight = true;
	private bool $hasWeather = true;

	/**
	 * @var ChunkTicker[][] chunkHash => [spl_object_id => ChunkTicker]
	 * @phpstan-var array<ChunkPosHash, array<int, ChunkTicker>>
	 */
	private array $registeredTickingChunks = [];

	/**
	 * Set of chunks which are definitely ready for ticking.
	 *
	 * @var int[]
	 * @phpstan-var array<ChunkPosHash, ChunkPosHash>
	 */
	private array $validTickingChunks = [];

	/**
	 * Set of chunks which might be ready for ticking. These will be checked at the next tick.
	 * @var int[]
	 * @phpstan-var array<ChunkPosHash, ChunkPosHash>
	 */
	private array $recheckTickingChunks = [];

	/**
	 * @var ChunkLoader[][] chunkHash => [spl_object_id => ChunkLoader]
	 * @phpstan-var array<ChunkPosHash, array<int, ChunkLoader>>
	 */
	private array $chunkLoaders = [];

	/**
	 * @var ChunkListener[][] chunkHash => [spl_object_id => ChunkListener]
	 * @phpstan-var array<ChunkPosHash, array<int, ChunkListener>>
	 */
	private array $chunkListeners = [];
	/**
	 * @var Player[][] chunkHash => [spl_object_id => Player]
	 * @phpstan-var array<ChunkPosHash, array<int, Player>>
	 */
	private array $playerChunkListeners = [];

	/**
	 * @var ClientboundPacket[][]|EncodedPacket[][]
	 * @phpstan-var array<ChunkPosHash, list<ClientboundPacket|EncodedPacket>>
	 */
	private array $packetBuffersByChunk = [];

	/**
	 * @var float[] chunkHash => time the chunk may be unloaded
	 * @phpstan-var array<ChunkPosHash, float>
	 */
	private array $unloadQueue = [];

	private int $time;
	public bool $stopTime = false;

	private Weather $weather = Weather::CLEAR;
	private int $weatherDuration;
	private bool $weatherCycle;
	private int $lightningChance;
	private bool $lightningFire;
	/**
	 * Runtime IDs of client-side lightning bolts mapped to the server tick they are removed at, in strike order.
	 * @phpstan-var array<int, int>
	 */
	private array $lightningBolts = [];

	private float $sunAnglePercentage = 0.0;
	private int $skyLightReduction = 0;

	private string $folderName;
	private string $displayName;

	/**
	 * @var Chunk[]
	 * @phpstan-var array<ChunkPosHash, Chunk>
	 */
	private array $chunks = [];

	/**
	 * Each loaded chunk's populated state, entities and tiles as storage last held them, see chunkSaveState()
	 * @var string[]
	 * @phpstan-var array<ChunkPosHash, string>
	 */
	private array $savedChunkStates = [];

	/** Created on first use, so worlds nobody stores metadata in pay nothing for it. */
	private ?WorldMetadata $metadata = null;
	/**
	 * Chunks that failed to load. Whatever metadata storage holds for them belongs to terrain that is gone, so the
	 * chunk that replaces them deletes it.
	 * @var true[]
	 * @phpstan-var array<ChunkPosHash, true>
	 */
	private array $corruptedChunks = [];

	/**
	 * @var true[]
	 * @phpstan-var array<ChunkPosHash, true>
	 */
	private array $knownUngeneratedChunks = [];

	/** @phpstan-var array<ChunkPosHash, array<ChunkBlockPosHash, bool>> Whether the secondary layer also changed. */
	private array $changedBlocks = [];

	/** @phpstan-var ReversePriorityQueue<int|float, Vector3> */
	private ReversePriorityQueue $scheduledBlockUpdateQueue;
	/**
	 * Due tick of the queue entry that is live for each block. Entries that don't match were superseded and are skipped.
	 *
	 * @var int[]|float[] blockHash => due tick
	 * @phpstan-var array<BlockPosHash, int|float>
	 */
	private array $scheduledBlockUpdateQueueIndex = [];

	/** @phpstan-var \SplQueue<int> */
	private \SplQueue $neighbourBlockUpdateQueue;
	/**
	 * @var true[] blockhash => dummy
	 * @phpstan-var array<BlockPosHash, true>
	 */
	private array $neighbourBlockUpdateQueueIndex = [];

	/** @phpstan-var array<ChunkPosHash, array<BlockPosHash, int>> */
	private array $deferredBlockUpdates = [];
	private int $deferredBlockUpdateCount = 0;

	/**
	 * @var bool[] chunkHash => isValid
	 * @phpstan-var array<ChunkPosHash, bool>
	 */
	private array $activeChunkPopulationTasks = [];
	/**
	 * @var ChunkLockId[]
	 * @phpstan-var array<ChunkPosHash, ChunkLockId>
	 */
	private array $chunkLock = [];
	private int $maxConcurrentChunkPopulationTasks = 2;
	/** @phpstan-var array<ChunkPosHash, Deferred<Chunk>> */
	private array $chunkPopulationRequestMap = [];
	/** @var array<int, Deferred<Chunk>> */
	private array $chunkPopulationKeepAlive = [];
	/**
	 * @var \SplQueue (queue of chunkHashes)
	 * @phpstan-var \SplQueue<ChunkPosHash>
	 */
	private \SplQueue $chunkPopulationRequestQueue;
	/**
	 * @var true[] chunkHash => dummy
	 * @phpstan-var array<ChunkPosHash, true>
	 */
	private array $chunkPopulationRequestQueueIndex = [];
	private bool $drainingChunkPopulationRequests = false;

	/**
	 * @var int[]
	 * @phpstan-var array<int, int>
	 */
	private array $serverSoundHandleIdMap = [];

	private static int $nextSoundHandleId = 0;

	private readonly GeneratorExecutor $generatorExecutor;

	private bool $autoSave = true;

	private int $sleepTicks = 0;

	private int $chunkTickRadius = 0;
	private int $viewDistanceLimit;
	/** Chunks around players where entities tick every tick, 0 to tick everything. */
	private int $activationChunkRadius = 0;
	private int $inactiveTickInterval = 20;
	private int $tickedBlocksPerSubchunkPerTick = self::DEFAULT_TICKED_BLOCKS_PER_SUBCHUNK_PER_TICK;
	private float $cropGrowthMultiplier = 1.0;
	/** @var array<int, float> */
	private array $blockGrowthMultipliers = [];
	/** @var list<int|string> */
	private array $disabledRandomTickBlocks = [];
	/** @phpstan-var array<int, true>|null */
	private ?array $randomTickBlocks = null;
	/**
	 * Subchunks of each ticking chunk that held random-ticked states when last scanned, and the tick to scan it
	 * again at. The rescan only catches layers changed without going through the world.
	 *
	 * @phpstan-var array<ChunkPosHash, array{int, list<int>}>
	 */
	private array $randomTickSubChunks = [];

	public WorldPulse $pulse;

	public float $tickRateTime = 0;

	private bool $doingTick = false;

	private bool $unloaded = false;
	private bool $unloading = false;
	/**
	 * @var \Closure[]
	 * @phpstan-var array<int, \Closure() : void>
	 */
	private array $unloadCallbacks = [];

	private const NATIVE_LIGHT_CHANGE_THRESHOLD = 16;

	private ?BlockLightUpdate $blockLightUpdate = null;
	private ?SkyLightUpdate $skyLightUpdate = null;
	private int $lightChangeCount = 0;
	/**
	 * Block changes waiting for the light engine, as x, y, z, previous state ID and new state ID
	 * @var int[][]
	 * @phpstan-var list<array{int, int, int, int, int}>
	 */
	private array $lightChanges = [];

	private \Logger $logger;

	private RuntimeBlockStateRegistry $blockStateRegistry;

	/**
	 * @phpstan-return ChunkPosHash
	 */
	public static function chunkHash(int $x, int $z) : int{
		return morton2d_encode($x, $z);
	}

	private const MORTON3D_BIT_SIZE = 21;
	private const BLOCKHASH_Y_BITS = 9;
	private const BLOCKHASH_Y_PADDING = 64; //size (in blocks) of padding after both boundaries of the Y axis
	private const BLOCKHASH_Y_OFFSET = self::BLOCKHASH_Y_PADDING - self::Y_MIN;
	private const BLOCKHASH_Y_MASK = (1 << self::BLOCKHASH_Y_BITS) - 1;
	private const BLOCKHASH_XZ_MASK = (1 << self::MORTON3D_BIT_SIZE) - 1;
	private const BLOCKHASH_XZ_EXTRA_BITS = (self::MORTON3D_BIT_SIZE - self::BLOCKHASH_Y_BITS) >> 1;
	private const BLOCKHASH_XZ_EXTRA_MASK = (1 << self::BLOCKHASH_XZ_EXTRA_BITS) - 1;
	private const BLOCKHASH_XZ_SIGN_SHIFT = 64 - self::MORTON3D_BIT_SIZE - self::BLOCKHASH_XZ_EXTRA_BITS;
	private const BLOCKHASH_X_SHIFT = self::BLOCKHASH_Y_BITS;
	private const BLOCKHASH_Z_SHIFT = self::BLOCKHASH_X_SHIFT + self::BLOCKHASH_XZ_EXTRA_BITS;

	/**
	 * @phpstan-return BlockPosHash
	 */
	public static function blockHash(int $x, int $y, int $z) : int{
		$shiftedY = $y + self::BLOCKHASH_Y_OFFSET;
		if(($shiftedY & (~0 << self::BLOCKHASH_Y_BITS)) !== 0){
			throw new \InvalidArgumentException("Y coordinate $y is out of range!");
		}
		//morton3d gives us 21 bits on each axis, but the Y axis only requires 9
		//so we use the extra space on Y (12 bits) and add 6 extra bits from X and Z instead.
		//if we ever need more space for Y (e.g. due to expansion), take bits from X/Z to compensate.
		return morton3d_encode(
			$x & self::BLOCKHASH_XZ_MASK,
			($shiftedY /* & self::BLOCKHASH_Y_MASK */) |
				((($x >> self::MORTON3D_BIT_SIZE) & self::BLOCKHASH_XZ_EXTRA_MASK) << self::BLOCKHASH_X_SHIFT) |
				((($z >> self::MORTON3D_BIT_SIZE) & self::BLOCKHASH_XZ_EXTRA_MASK) << self::BLOCKHASH_Z_SHIFT),
			$z & self::BLOCKHASH_XZ_MASK
		);
	}

	/**
	 * Computes a small index relative to chunk base from the given coordinates.
	 *
	 * @phpstan-return ChunkBlockPosHash
	 */
	public static function chunkBlockHash(int $x, int $y, int $z) : int{
		return ($y << (2 * Chunk::COORD_BIT_SIZE)) | (($z & Chunk::COORD_MASK) << Chunk::COORD_BIT_SIZE) | ($x & Chunk::COORD_MASK);
	}

	/**
	 * @phpstan-param BlockPosHash $hash
	 * @phpstan-param-out int      $x
	 * @phpstan-param-out int      $y
	 * @phpstan-param-out int      $z
	 */
	public static function getBlockXYZ(int $hash, ?int &$x, ?int &$y, ?int &$z) : void{
		[$baseX, $baseY, $baseZ] = morton3d_decode($hash);

		$extraX = ((($baseY >> self::BLOCKHASH_X_SHIFT) & self::BLOCKHASH_XZ_EXTRA_MASK) << self::MORTON3D_BIT_SIZE);
		$extraZ = ((($baseY >> self::BLOCKHASH_Z_SHIFT) & self::BLOCKHASH_XZ_EXTRA_MASK) << self::MORTON3D_BIT_SIZE);

		$x = (($baseX & self::BLOCKHASH_XZ_MASK) | $extraX) << self::BLOCKHASH_XZ_SIGN_SHIFT >> self::BLOCKHASH_XZ_SIGN_SHIFT;
		$y = ($baseY & self::BLOCKHASH_Y_MASK) - self::BLOCKHASH_Y_OFFSET;
		$z = (($baseZ & self::BLOCKHASH_XZ_MASK) | $extraZ) << self::BLOCKHASH_XZ_SIGN_SHIFT >> self::BLOCKHASH_XZ_SIGN_SHIFT;
	}

	/**
	 * @phpstan-param ChunkPosHash $hash
	 * @phpstan-param-out int      $x
	 * @phpstan-param-out int      $z
	 */
	public static function getXZ(int $hash, ?int &$x, ?int &$z) : void{
		[$x, $z] = morton2d_decode($hash);
	}

	public static function getDifficultyFromString(string $str) : int{
		switch(strtolower(trim($str))){
			case "0":
			case "peaceful":
			case "p":
				return World::DIFFICULTY_PEACEFUL;

			case "1":
			case "easy":
			case "e":
				return World::DIFFICULTY_EASY;

			case "2":
			case "normal":
			case "n":
				return World::DIFFICULTY_NORMAL;

			case "3":
			case "hard":
			case "h":
				return World::DIFFICULTY_HARD;
		}

		return -1;
	}

	/**
	 * Init the default world data
	 */
	public function __construct(
		private Server $server,
		string $name, //TODO: this should be folderName (named arguments BC break)
		private WritableWorldProvider $provider,
		private AsyncPool $workerPool
	){
		$this->folderName = $name;
		$this->worldId = self::$worldIdCounter++;

		$this->displayName = $this->provider->getWorldData()->getName();
		$this->logger = new \quark\log\SourceLogger($server->getLogger(), "World: $this->displayName");

		$this->blockStateRegistry = RuntimeBlockStateRegistry::getInstance();
		$dimensionId = $this->provider->getWorldData()->getDimension();
		$this->dimension = DimensionRegistry::getInstance()->get($dimensionId) ?? throw new WorldException("Unknown dimension \"$dimensionId\"");
		if($this->dimension->minY < $this->provider->getWorldMinY() || $this->dimension->maxY > $this->provider->getWorldMaxY()){
			throw new WorldException("Dimension \"$dimensionId\" does not fit in the world format's height range");
		}
		$this->minY = $this->dimension->minY;
		$this->maxY = $this->dimension->maxY;
		$this->hasSkyLight = $this->dimension->skyLight;
		$this->hasWeather = $this->dimension->weather;
		$this->collisionRegion = new CollisionRegion(self::COLLISION_SECTION_LIMIT);
		if($this->provider instanceof MetadataWorldProvider && ($metadataRecord = $this->provider->loadWorldMetadata()) !== null){
			$this->metadata = new WorldMetadata($this, $this->provider, $metadataRecord);
		}

		$this->server->getLogger()->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_preparing($this->displayName)));
		$generator = GeneratorManager::getInstance()->getGenerator($this->provider->getWorldData()->getGenerator()) ??
			throw new AssumptionFailedError("WorldManager should already have checked that the generator exists");
		$generator->validateGeneratorOptions($this->provider->getWorldData()->getGeneratorOptions());

		$this->chunkPopulationRequestQueue = new \SplQueue();
		$this->addOnUnloadCallback(function() : void{
			$this->logger->debug("Cancelling unfulfilled generation requests");

			$requests = $this->chunkPopulationRequestMap;
			$this->chunkPopulationRequestMap = [];
			$reason = new CancelledException("World was unloaded");
			foreach($requests as $deferred){
				try{
					$deferred->cancel($reason);
				}catch(\Throwable $error){
					$this->logger->logException($error);
				}
			}
			if(count($this->chunkPopulationRequestMap) !== 0){
				//TODO: this might actually get hit because generation rejection callbacks might try to schedule new
				//requests, and we can't prevent that right now because there's no way to detect "unloading" state
				throw new AssumptionFailedError("New generation requests scheduled during unload");
			}
		});

		$this->scheduledBlockUpdateQueue = new ReversePriorityQueue();
		$this->scheduledBlockUpdateQueue->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);

		$this->neighbourBlockUpdateQueue = new \SplQueue();

		$worldData = $this->provider->getWorldData();
		$this->time = $worldData->getTime();
		if($this->hasWeather && $worldData->getRainLevel() > 0){
			$this->weather = $worldData->getLightningLevel() > 0 ? Weather::THUNDER : Weather::RAIN;
		}
		$this->weatherDuration = $this->weather === Weather::THUNDER ? $worldData->getLightningTime() : $worldData->getRainTime();
		if($this->weatherDuration <= 0){
			$this->weatherDuration = $this->weather->randomDuration();
		}

		$cfg = $this->server->getConfigGroup();
		$this->weatherCycle = $this->hasWeather && $cfg->getPropertyBool(YmlServerProperties::WEATHER_CYCLE, true);
		$this->lightningChance = max(0, $cfg->getPropertyInt(YmlServerProperties::WEATHER_LIGHTNING_CHANCE, 100000));
		$this->lightningFire = $cfg->getPropertyBool(YmlServerProperties::WEATHER_LIGHTNING_FIRE, true);
		/** @var array<string, array{tick-radius?: int, random-ticks-per-subchunk?: int, crop-growth-multiplier?: float|int, block-growth-multipliers?: array<string, float|int>}> $worlds */
		$worlds = $cfg->getProperty(YmlServerProperties::WORLDS, []);
		$worldSettings = $worlds[$name] ?? [];
		$this->chunkTickRadius = min($this->server->getViewDistance(), $worldSettings["tick-radius"] ?? $cfg->getPropertyInt(YmlServerProperties::CHUNKS_TICK_RADIUS, 3));
		$this->viewDistanceLimit = $this->server->getWorldViewDistanceLimit($this->folderName);
		$this->tickedBlocksPerSubchunkPerTick = $worldSettings["random-ticks-per-subchunk"] ?? $cfg->getPropertyInt(YmlServerProperties::CHUNKS_RANDOM_TICKS_PER_SUBCHUNK, self::DEFAULT_TICKED_BLOCKS_PER_SUBCHUNK_PER_TICK);
		$this->setCropGrowthMultiplier($worldSettings["crop-growth-multiplier"] ?? 1.0);
		foreach(Utils::promoteKeys($worldSettings["block-growth-multipliers"] ?? []) as $blockName => $multiplier){
			$this->setBlockGrowthMultiplier(CoreConfig::getCropGrowthBlockTypeId($blockName), $multiplier);
		}
		/** @var list<int|string> $disabledRandomTickBlocks */
		$disabledRandomTickBlocks = $cfg->getProperty(YmlServerProperties::CHUNKS_DISABLED_RANDOM_TICK_BLOCKS, []);
		$this->disabledRandomTickBlocks = $disabledRandomTickBlocks;
		$this->maxConcurrentChunkPopulationTasks = max(1, $cfg->getPropertyInt(YmlServerProperties::CHUNKS_POPULATION_QUEUE_SIZE, 32));
		$activationRange = max(0, min(self::MAX_ACTIVATION_RANGE, $cfg->getPropertyInt(YmlServerProperties::ENTITIES_ACTIVATION_RANGE, 0)));
		$this->activationChunkRadius = intdiv($activationRange + Chunk::EDGE_LENGTH - 1, Chunk::EDGE_LENGTH);
		$this->inactiveTickInterval = max(1, $cfg->getPropertyInt(YmlServerProperties::ENTITIES_INACTIVE_TICK_INTERVAL, 20));

		if($this->chunkTickRadius > 0 && $this->tickedBlocksPerSubchunkPerTick > 0){
			$this->randomTickBlocks = $this->initRandomTickBlocksFromConfig();
		}

		$this->pulse = new WorldPulse($this);

		$executorSetupParameters = new GeneratorExecutorSetupParameters(
			worldMinY: $this->minY,
			worldMaxY: $this->maxY,
			generatorSeed: $this->getSeed(),
			generatorClass: $generator->getGeneratorClass(),
			generatorSettings: $worldData->getGeneratorOptions()
		);
		$this->generatorExecutor = $generator->isFast() ?
			new SyncGeneratorExecutor($executorSetupParameters) :
			new AsyncGeneratorExecutor($this->logger, $this->workerPool, $executorSetupParameters, $this->worldId);
	}

	/** @return array<int, true> */
	private function initRandomTickBlocksFromConfig() : array{
		$dontTickBlocks = [];
		foreach($this->disabledRandomTickBlocks as $name){
			$name = (string) $name;
			$item = StringToItemParser::getInstance()->parse($name);
			if($item !== null){
				$block = $item->getBlock();
			}elseif(preg_match("/^-?\d+$/", $name) === 1){
				//TODO: this is a really sketchy hack - remove this as soon as possible
				try{
					$blockStateData = GlobalBlockStateHandlers::getUpgrader()->upgradeIntIdMeta((int) $name, 0);
				}catch(BlockStateDeserializeException){
					continue;
				}
				$block = $this->blockStateRegistry->fromStateId(GlobalBlockStateHandlers::getDeserializer()->deserialize($blockStateData));
			}else{
				//TODO: we probably ought to log an error here
				continue;
			}

			if($block->getTypeId() !== BlockTypeIds::AIR){
				$dontTickBlocks[$block->getTypeId()] = $name;
			}
		}

		$randomTickBlocks = [];
		foreach($this->blockStateRegistry->getAllKnownStates() as $state){
			$dontTickName = $dontTickBlocks[$state->getTypeId()] ?? null;
			if($dontTickName === null && $state->ticksRandomly()){
				$randomTickBlocks[$state->getStateId()] = true;
			}
		}
		return $randomTickBlocks;
	}

	public function getTickRateTime() : float{
		return $this->tickRateTime;
	}

	public function getServer() : Server{
		return $this->server;
	}

	public function getLogger() : \Logger{
		return $this->logger;
	}

	final public function getProvider() : WritableWorldProvider{
		return $this->provider;
	}

	/**
	 * Persistent plugin data for this world's blocks and chunks, see {@see WorldMetadata}.
	 *
	 * @throws WorldException if the world's format can't store metadata
	 */
	public function getMetadata() : WorldMetadata{
		if($this->metadata === null){
			if(!$this->provider instanceof MetadataWorldProvider){
				throw new WorldException("World $this->folderName is stored in a format that can't store metadata");
			}
			$this->metadata = new WorldMetadata($this, $this->provider, null);
		}
		return $this->metadata;
	}

	/**
	 * Returns the metadata only if something already uses it, for engine code that moves blocks.
	 *
	 * @internal
	 */
	public function getMetadataIfUsed() : ?WorldMetadata{
		return $this->metadata;
	}

	/**
	 * Returns the unique world identifier
	 */
	final public function getId() : int{
		return $this->worldId;
	}

	public function isLoaded() : bool{
		return !$this->unloaded;
	}

	/**
	 * @internal
	 */
	public function onUnload() : void{
		if($this->unloaded || $this->unloading){
			throw new \LogicException("Tried to close a world which is already closing or closed");
		}
		$this->unloading = true;

		//a failing callback or chunk must not cost the rest of the world its save, or leave the provider open.
		//Callbacks belong to plugins and don't touch the save, so their failures are only logged.
		foreach($this->unloadCallbacks as $callback){
			try{
				$callback();
			}catch(\Throwable $e){
				$this->logger->logException($e);
			}
		}
		$failure = null;
		$this->unloadCallbacks = [];

		$populationRequests = $this->chunkPopulationRequestMap;
		$this->chunkPopulationRequestMap = [];
		foreach($populationRequests as $deferred){
			try{
				$deferred->cancel(new CancelledException("World was unloaded"));
			}catch(\Throwable $error){
				$this->logger->logException($error);
			}
		}
		unset($populationRequests, $deferred);
		$this->chunkPopulationRequestQueue = new \SplQueue();
		$this->chunkPopulationRequestQueueIndex = [];
		$this->activeChunkPopulationTasks = [];

		foreach($this->chunks as $chunkHash => $chunk){
			self::getXZ($chunkHash, $chunkX, $chunkZ);
			try{
				$this->unloadChunk($chunkX, $chunkZ, false);
			}catch(\Throwable $e){
				if($failure === null){
					$this->logger->critical("Failed to unload chunk x=$chunkX z=$chunkZ: " . $e->getMessage());
				}
				$failure ??= $e;
				try{
					$this->unloadChunk($chunkX, $chunkZ, false, false);
				}catch(\Throwable){
					//a listener threw rather than the save, so the chunk stays loaded for the world save below
				}
			}
		}

		//saved before leftover entities are closed, so a chunk that failed to unload keeps its entities
		try{
			$this->save();
		}catch(\Throwable $e){
			$this->logger->critical("Failed to save the world while unloading: " . $e->getMessage());
			$failure ??= $e;
		}

		$this->knownUngeneratedChunks = [];
		$this->corruptedChunks = [];
		foreach($this->entitiesByChunk as $chunkHash => $entities){
			self::getXZ($chunkHash, $chunkX, $chunkZ);

			$leakedEntities = 0;
			foreach($entities as $entity){
				if(!$entity->isFlaggedForDespawn()){
					$leakedEntities++;
				}
				try{
					$entity->close();
				}catch(\Throwable $error){
					$this->logger->logException($error);
					$failure ??= $error;
				}
			}
			if($leakedEntities !== 0 && !isset($this->chunks[$chunkHash])){
				$this->logger->warning("$leakedEntities leaked entities found in ungenerated chunk $chunkX $chunkZ during unload, they won't be saved!");
			}
		}

		try{
			$this->generatorExecutor->shutdown();
		}catch(\Throwable $e){
			$this->logger->logException($e);
			$failure ??= $e;
		}

		try{
			$this->provider->close();
		}catch(\Throwable $e){
			$this->logger->critical("Failed to close the world's storage: " . $e->getMessage());
			$failure ??= $e;
		}
		$this->metadata?->close();
		$this->chunkLoaders = [];
		$this->chunkLock = [];
		$this->registeredTickingChunks = [];
		$this->recheckTickingChunks = [];
		$this->validTickingChunks = [];
		$this->randomTickSubChunks = [];
		$this->blockCache = [];
		$this->blockCacheSize = 0;
		$this->collisionRegion->invalidateAll();

		$this->unloaded = true;
		if($failure !== null){
			throw $failure;
		}
	}

	/** @phpstan-param \Closure() : void $callback */
	public function addOnUnloadCallback(\Closure $callback) : void{
		$this->unloadCallbacks[spl_object_id($callback)] = $callback;
	}

	/** @phpstan-param \Closure() : void $callback */
	public function removeOnUnloadCallback(\Closure $callback) : void{
		unset($this->unloadCallbacks[spl_object_id($callback)]);
	}

	/**
	 * Returns a list of players who are in the given filter and also using the chunk containing the target position.
	 * Used for broadcasting sounds and particles with specific targets.
	 *
	 * @param Player[] $allowed
	 *
	 * @return array<int, Player>
	 */
	private function filterViewersForPosition(Vector3 $pos, array $allowed) : array{
		$candidates = $this->getViewersForPosition($pos);
		$filtered = [];
		foreach($allowed as $player){
			$k = spl_object_id($player);
			if(isset($candidates[$k])){
				$filtered[$k] = $candidates[$k];
			}
		}

		return $filtered;
	}

	/**
	 * @param Player[]|null $players
	 */
	public function addSound(Vector3 $pos, Sound $sound, ?array $players = null) : void{
		$players ??= $this->getViewersForPosition($pos);

		if(WorldSoundEvent::hasHandlers()){
			$ev = new WorldSoundEvent($this, $sound, $pos, $players);
			$ev->call();
			if($ev->isCancelled()){
				return;
			}

			$sound = $ev->getSound();
			$players = $ev->getRecipients();
		}

		$pk = $sound->encode($pos);
		if(count($pk) > 0){
			if($players !== $this->getViewersForPosition($pos)){
				NetworkBroadcastUtils::broadcastPackets($this->filterViewersForPosition($pos, $players), $pk);
			}elseif($sound instanceof EntityAttackSound && $this->server->isLowLatencyCombatFeedbackEnabled()){
				// Queue the sound before attackEntity() flushes the combatants' sessions.
				NetworkBroadcastUtils::broadcastPackets($players, $pk);
			}else{
				foreach($pk as $e){
					$this->broadcastPacketToViewers($pos, $e);
				}
			}
		}
	}

	/**
	 * @internal This methoud should belong to NetworkSession, but we can't make it because it would be a BC break. So we keep it here for now.
	 */
	public function getNextSoundHandleId(Vector3 $pos) : int{
		$key = self::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		$selectedId = self::$nextSoundHandleId++;
		$this->serverSoundHandleIdMap[$key] = $selectedId;
		return $selectedId;
	}

	/**
	 * @internal
	 */
	public function getSoundHandleId(Vector3 $pos) : ?int{
		$key = self::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		return $this->serverSoundHandleIdMap[$key] ?? null;
	}

	/**
	 * @internal
	 */
	public function removeSoundHandleId(Vector3 $pos) : void{
		$key = self::blockHash($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		unset($this->serverSoundHandleIdMap[$key]);
	}

	/**
	 * @param Player[]|null $players
	 */
	public function addParticle(Vector3 $pos, Particle $particle, ?array $players = null) : void{
		$players ??= $this->getViewersForPosition($pos);

		if(WorldParticleEvent::hasHandlers()){
			$ev = new WorldParticleEvent($this, $particle, $pos, $players);
			$ev->call();
			if($ev->isCancelled()){
				return;
			}

			$particle = $ev->getParticle();
			$players = $ev->getRecipients();
		}

		$pk = $particle->encode($pos);
		if(count($pk) > 0){
			if($players === $this->getViewersForPosition($pos)){
				foreach($pk as $e){
					$this->broadcastPacketToViewers($pos, $e);
				}
			}else{
				NetworkBroadcastUtils::broadcastPackets($this->filterViewersForPosition($pos, $players), $pk);
			}
		}
	}

	public function getAutoSave() : bool{
		return $this->autoSave;
	}

	public function setAutoSave(bool $value) : void{
		$this->autoSave = $value;
	}

	/**
	 * @deprecated WARNING: This function has a misleading name. Contrary to what the name might imply, this function
	 * DOES NOT return players who are IN a chunk, rather, it returns players who can SEE the chunk.
	 *
	 * Returns a list of players who have the target chunk within their view distance.
	 *
	 * @return Player[] spl_object_id => Player
	 * @phpstan-return array<int, Player>
	 */
	public function getChunkPlayers(int $chunkX, int $chunkZ) : array{
		return $this->playerChunkListeners[World::chunkHash($chunkX, $chunkZ)] ?? [];
	}

	/**
	 * Gets the chunk loaders being used in a specific chunk
	 *
	 * @return ChunkLoader[]
	 * @phpstan-return array<int, ChunkLoader>
	 */
	public function getChunkLoaders(int $chunkX, int $chunkZ) : array{
		return $this->chunkLoaders[World::chunkHash($chunkX, $chunkZ)] ?? [];
	}

	/**
	 * Returns an array of players who have the target position within their view distance.
	 *
	 * @return Player[] spl_object_id => Player
	 * @phpstan-return array<int, Player>
	 */
	public function getViewersForPosition(Vector3 $pos) : array{
		return $this->getChunkPlayers($pos->getFloorX() >> Chunk::COORD_BIT_SIZE, $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE);
	}

	/**
	 * Broadcasts a packet to every player who has the target position within their view distance.
	 */
	public function broadcastPacketToViewers(Vector3 $pos, ClientboundPacket|EncodedPacket $packet) : void{
		$this->broadcastPacketToPlayersUsingChunk($pos->getFloorX() >> Chunk::COORD_BIT_SIZE, $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE, $packet);
	}

	private function broadcastPacketToPlayersUsingChunk(int $chunkX, int $chunkZ, ClientboundPacket|EncodedPacket $packet) : void{
		if(!isset($this->packetBuffersByChunk[$index = World::chunkHash($chunkX, $chunkZ)])){
			$this->packetBuffersByChunk[$index] = [$packet];
		}else{
			$this->packetBuffersByChunk[$index][] = $packet;
		}
	}

	public function registerChunkLoader(ChunkLoader $loader, int $chunkX, int $chunkZ, bool $autoLoad = true) : void{
		$loaderId = spl_object_id($loader);

		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->chunkLoaders[$chunkHash][$loaderId])){
			return;
		}
		$firstLoader = !isset($this->chunkLoaders[$chunkHash]);

		$this->chunkLoaders[$chunkHash][$loaderId] = $loader;

		$this->cancelUnloadChunkRequest($chunkX, $chunkZ);

		if($firstLoader && isset($this->chunks[$chunkHash])){
			foreach($this->playerChunkListeners[$chunkHash] ?? [] as $player){
				$player->onChunkInUse($chunkX, $chunkZ);
			}
		}

		if($autoLoad){
			$this->loadChunk($chunkX, $chunkZ);
		}
	}

	public function unregisterChunkLoader(ChunkLoader $loader, int $chunkX, int $chunkZ) : void{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		$loaderId = spl_object_id($loader);
		if(isset($this->chunkLoaders[$chunkHash][$loaderId])){
			if(count($this->chunkLoaders[$chunkHash]) === 1){
				unset($this->chunkLoaders[$chunkHash]);
				$this->unloadChunkRequest($chunkX, $chunkZ, true);
				if(isset($this->chunkPopulationRequestMap[$chunkHash]) && !isset($this->activeChunkPopulationTasks[$chunkHash])){
					$this->cancelPopulationRequest($chunkHash, "No chunk loaders are left");
				}
			}else{
				unset($this->chunkLoaders[$chunkHash][$loaderId]);
			}
		}
	}

	/**
	 * Registers a listener to receive events on a chunk.
	 */
	public function registerChunkListener(ChunkListener $listener, int $chunkX, int $chunkZ) : void{
		$hash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->chunkListeners[$hash])){
			$this->chunkListeners[$hash][spl_object_id($listener)] = $listener;
		}else{
			$this->chunkListeners[$hash] = [spl_object_id($listener) => $listener];
		}
		if($listener instanceof Player){
			$this->playerChunkListeners[$hash][spl_object_id($listener)] = $listener;
		}
	}

	/**
	 * Unregisters a chunk listener previously registered.
	 *
	 * @see World::registerChunkListener()
	 */
	public function unregisterChunkListener(ChunkListener $listener, int $chunkX, int $chunkZ) : void{
		$hash = World::chunkHash($chunkX, $chunkZ);
		$id = spl_object_id($listener);
		if(isset($this->chunkListeners[$hash][$id])){
			if(count($this->chunkListeners[$hash]) === 1){
				unset($this->chunkListeners[$hash]);
				unset($this->playerChunkListeners[$hash]);
			}else{
				unset($this->chunkListeners[$hash][$id]);
				unset($this->playerChunkListeners[$hash][$id]);
			}
		}
	}

	/**
	 * Unregisters a chunk listener from all chunks it is listening on in this World.
	 */
	public function unregisterChunkListenerFromAll(ChunkListener $listener) : void{
		foreach($this->chunkListeners as $hash => $listeners){
			World::getXZ($hash, $chunkX, $chunkZ);
			$this->unregisterChunkListener($listener, $chunkX, $chunkZ);
		}
	}

	/**
	 * Returns all the listeners attached to this chunk.
	 *
	 * @return ChunkListener[]
	 * @phpstan-return array<int, ChunkListener>
	 */
	public function getChunkListeners(int $chunkX, int $chunkZ) : array{
		return $this->chunkListeners[World::chunkHash($chunkX, $chunkZ)] ?? [];
	}

	/**
	 * @internal
	 */
	public function sendTime(Player ...$targets) : void{
		if(count($targets) === 0){
			$targets = $this->players;
		}
		foreach($targets as $player){
			$player->getNetworkSession()->syncWorldTime($this->time);
		}
	}

	public function isDoingTick() : bool{
		return $this->doingTick;
	}

	/**
	 * @internal
	 */
	public function doTick(int $currentTick) : void{
		if($this->unloaded){
			throw new \LogicException("Attempted to tick a world which has been closed");
		}

		$doTickScope = $this->pulse->doTick->start();
		$this->doingTick = true;
		try{
			$this->actuallyDoTick($currentTick);
		}finally{
			$this->doingTick = false;
			$this->pulse->doTick->stop($doTickScope);
		}
	}

	protected function actuallyDoTick(int $currentTick) : void{
		if(!$this->stopTime){
			//this simulates an overflow, as would happen in any language which doesn't do stupid things to var types
			if($this->time === PHP_INT_MAX){
				$this->time = PHP_INT_MIN;
			}else{
				$this->time++;
			}
		}

		if($this->weatherCycle && --$this->weatherDuration <= 0){
			$next = $this->weather !== Weather::CLEAR ? Weather::CLEAR : (mt_rand(0, 3) === 0 ? Weather::THUNDER : Weather::RAIN);
			//a cancelling listener may have set the weather itself, so only reroll if nothing did
			if(!$this->setWeather($next) && $this->getWeatherDuration() <= 0){
				$this->weatherDuration = $this->weather->randomDuration();
			}
		}
		if(count($this->lightningBolts) > 0){
			$this->despawnLightning($currentTick);
		}

		$this->sunAnglePercentage = $this->computeSunAnglePercentage(); //Sun angle depends on the current time
		$this->skyLightReduction = $this->computeSkyLightReduction(); //Sky light reduction depends on the sun angle

		if(++$this->sendTimeTicker === 200){
			$this->sendTime();
			$this->sendTimeTicker = 0;
		}

		$this->unloadChunks();
		if(++$this->providerGarbageCollectionTicker >= 6000){
			$this->provider->doGarbageCollection();
			$this->providerGarbageCollectionTicker = 0;
		}

		if(!$this->scheduledBlockUpdateQueue->isEmpty()){
			$scheduledBlockUpdatesScope = $this->pulse->scheduledBlockUpdates->start();
			$this->runScheduledBlockUpdates($currentTick);
			$this->pulse->scheduledBlockUpdates->stop($scheduledBlockUpdatesScope);
		}

		if(!$this->neighbourBlockUpdateQueue->isEmpty()){
			$neighbourBlockUpdatesScope = $this->pulse->neighbourBlockUpdates->start();
			$this->runNeighbourBlockUpdates();
			$this->pulse->neighbourBlockUpdates->stop($neighbourBlockUpdatesScope);
		}

		$entityTickScope = $this->pulse->entityTick->start();
		//Update entities that need update
		$activeChunks = $this->activationChunkRadius > 0 ? $this->getEntityActivationChunks() : null;
		$this->deferringEntityMovement = true;
		try{
			foreach($this->updateEntities as $id => $entity){
				if(
					$activeChunks !== null &&
					($currentTick + $id) % $this->inactiveTickInterval !== 0 &&
					!$entity->isClosed() &&
					!$entity->isFlaggedForDespawn() &&
					!self::isAlwaysActive($entity) &&
					($pos = $this->entityLastKnownPositions[$id] ?? null) !== null &&
					!isset($activeChunks[World::chunkHash($pos->getFloorX() >> Chunk::COORD_BIT_SIZE, $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE)])
				){
					//skipped ticks are made up for by the tick difference the entity gets next time
					continue;
				}
				if($entity->isClosed() || $entity->isFlaggedForDespawn() || !$entity->onUpdate($currentTick)){
					unset($this->updateEntities[$id]);
				}
				if($entity->isFlaggedForDespawn()){
					$entity->close();
				}
			}
		}finally{
			$this->deferringEntityMovement = false;
		}
		$this->flushEntityMovement();
		$this->pulse->entityTick->stop($entityTickScope);

		$this->tickChunks();

		$this->executeQueuedLightUpdates();

		if(count($this->changedBlocks) > 0){
			$this->sendChangedBlocks();
		}

		if($this->sleepTicks > 0 && --$this->sleepTicks <= 0){
			$this->checkSleep();
		}

		foreach($this->packetBuffersByChunk as $index => $entries){
			World::getXZ($index, $chunkX, $chunkZ);
			$chunkPlayers = $this->getChunkPlayers($chunkX, $chunkZ);
			if(count($chunkPlayers) > 0){
				NetworkBroadcastUtils::broadcastPackets($chunkPlayers, $entries);
			}
		}

		$this->packetBuffersByChunk = [];
	}

	/**
	 * Chunks near enough to a player for entities in them to tick every tick.
	 *
	 * @phpstan-return array<ChunkPosHash, true>
	 */
	private function getEntityActivationChunks() : array{
		$radius = $this->activationChunkRadius;
		$chunks = [];
		foreach($this->players as $player){
			$pos = $this->entityLastKnownPositions[$player->getId()] ?? null;
			if($pos === null){
				continue;
			}
			$playerChunkX = $pos->getFloorX() >> Chunk::COORD_BIT_SIZE;
			$playerChunkZ = $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE;
			for($x = $playerChunkX - $radius; $x <= $playerChunkX + $radius; ++$x){
				for($z = $playerChunkZ - $radius; $z <= $playerChunkZ + $radius; ++$z){
					$chunks[World::chunkHash($x, $z)] = true;
				}
			}
		}
		return $chunks;
	}

	/**
	 * Fire, effects and clouds work on every-N-tick timers that skipped ticks would knock out of step, and a first
	 * tick or death shouldn't wait.
	 */
	private static function isAlwaysActive(Entity $entity) : bool{
		return
			$entity instanceof Human ||
			$entity instanceof Projectile ||
			$entity instanceof PrimedTNT ||
			$entity instanceof FallingBlock ||
			$entity instanceof FireworkRocket ||
			$entity instanceof AreaEffectCloud ||
			$entity->ticksLived === 0 ||
			!$entity->isAlive() ||
			$entity->isOnFire() ||
			($entity instanceof Living && count($entity->getEffects()->all()) > 0);
	}

	/**
	 * @internal Holds the entity's movement packets until the end of the entity tick, if it is running.
	 */
	public function deferEntityMovement(Entity $entity) : bool{
		if(!$this->deferringEntityMovement){
			return false;
		}
		$this->entitiesWithPendingMovement[$entity->getId()] = $entity;
		return true;
	}

	/**
	 * Sends the movement held during the entity tick, one broadcast for each set of viewers.
	 */
	private function flushEntityMovement() : void{
		if(count($this->entitiesWithPendingMovement) === 0){
			return;
		}
		$groups = [];
		foreach($this->entitiesWithPendingMovement as $entity){
			$packets = $entity->takePendingMovement();
			$viewers = $entity->getViewers();
			if(count($packets) === 0 || count($viewers) === 0){
				continue;
			}
			$viewerIds = array_keys($viewers);
			sort($viewerIds);
			$key = implode(",", $viewerIds);
			if(!isset($groups[$key])){
				$groups[$key] = [$viewers, $packets];
			}else{
				foreach($packets as $packet){
					$groups[$key][1][] = $packet;
				}
			}
		}
		$this->entitiesWithPendingMovement = [];
		foreach($groups as [$viewers, $packets]){
			NetworkBroadcastUtils::broadcastPackets($viewers, $packets);
		}
	}

	public function checkSleep() : void{
		if(count($this->players) === 0){
			return;
		}

		$resetTime = true;
		foreach($this->getPlayers() as $p){
			if(!$p->isSleeping()){
				$resetTime = false;
				break;
			}
		}

		if($resetTime){
			$time = $this->getTimeOfDay();

			if($time >= World::TIME_NIGHT && $time < World::TIME_SUNRISE){
				$this->setTime($this->getTime() + World::TIME_FULL - $time);

				foreach($this->getPlayers() as $p){
					$p->stopSleep();
				}
			}
		}
	}

	public function setSleepTicks(int $ticks) : void{
		$this->sleepTicks = $ticks;
	}

	private function sendChangedBlocks() : void{
		//taken up front so blocks changed while sending wait for the next tick instead of being dropped
		$changedBlocks = $this->changedBlocks;
		$this->changedBlocks = [];
		foreach($changedBlocks as $index => $blocks){
			//a previous chunk may have caused this one to be unloaded by a ChunkListener
			$chunk = $this->chunks[$index] ?? null;
			if($chunk === null || !isset($this->playerChunkListeners[$index])){
				continue;
			}
			World::getXZ($index, $chunkX, $chunkZ);
			if(count($blocks) > 512){
				foreach($this->playerChunkListeners[$index] as $p){
					$p->onChunkChanged($chunkX, $chunkZ, $chunk);
				}
			}else{
				foreach($this->createChunkBlockUpdatePackets($chunkX, $chunkZ, $chunk, $blocks) as $packet){
					$this->packetBuffersByChunk[$index][] = $packet;
				}
			}
		}
	}

	/**
	 * @param Vector3[] $blocks
	 *
	 * @return ClientboundPacket[]
	 * @phpstan-return list<ClientboundPacket>
	 */
	public function createBlockUpdatePackets(array $blocks) : array{
		$packets = [];
		$blockTranslator = TypeConverter::getInstance()->getBlockTranslator();
		foreach($blocks as $b){
			$x = $b->getFloorX();
			$y = $b->getFloorY();
			$z = $b->getFloorZ();
			//an unloaded chunk reads as air, which would punch holes into a released chunk the client still shows
			$chunkHash = World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
			$chunk = $this->chunks[$chunkHash] ?? null;
			if($chunk !== null){
				$secondaryChanged = $this->changedBlocks[$chunkHash][World::chunkBlockHash($x, $y, $z)] ?? false;
				$this->addBlockUpdatePackets($packets, $blockTranslator, $chunk, $x, $y, $z, $secondaryChanged);
			}
		}
		return $packets;
	}

	/**
	 * @phpstan-param array<ChunkBlockPosHash, bool> $blocks
	 * @phpstan-return list<ClientboundPacket>
	 */
	private function createChunkBlockUpdatePackets(int $chunkX, int $chunkZ, Chunk $chunk, array $blocks) : array{
		$packets = [];
		$blockTranslator = TypeConverter::getInstance()->getBlockTranslator();
		$baseX = $chunkX << Chunk::COORD_BIT_SIZE;
		$baseZ = $chunkZ << Chunk::COORD_BIT_SIZE;
		foreach($blocks as $hash => $secondaryChanged){
			$this->addBlockUpdatePackets(
				$packets,
				$blockTranslator,
				$chunk,
				$baseX | ($hash & Chunk::COORD_MASK),
				$hash >> (2 * Chunk::COORD_BIT_SIZE),
				$baseZ | (($hash >> Chunk::COORD_BIT_SIZE) & Chunk::COORD_MASK),
				$secondaryChanged
			);
		}
		return $packets;
	}

	/**
	 * @phpstan-param list<ClientboundPacket> $packets
	 * @phpstan-param-out list<ClientboundPacket> $packets
	 */
	private function addBlockUpdatePackets(array &$packets, BlockTranslator $blockTranslator, Chunk $chunk, int $x, int $y, int $z, bool $secondaryChanged) : void{
		$fullBlock = $this->getBlockAt($x, $y, $z);
		$blockPosition = new BlockPosition($x, $y, $z);

		$tile = $chunk->getTile($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK);
		if($tile instanceof Spawnable){
			$expectedClass = $fullBlock->getIdInfo()->getTileClass();
			if($expectedClass !== null && $tile instanceof $expectedClass && count($fakeStateProperties = $tile->getRenderUpdateBugWorkaroundStateProperties($fullBlock)) > 0){
				$originalStateData = $blockTranslator->internalIdToNetworkStateData($fullBlock->getStateId());
				$fakeStateData = new BlockStateData(
					$originalStateData->getName(),
					array_merge($originalStateData->getStates(), $fakeStateProperties),
					$originalStateData->getVersion()
				);
				$packets[] = UpdateBlockPacket::create(
					$blockPosition,
					$blockTranslator->getBlockStateDictionary()->lookupStateIdFromData($fakeStateData) ?? throw new AssumptionFailedError("Unmapped fake blockstate data: " . $fakeStateData->toNbt()),
					UpdateBlockPacket::FLAG_NETWORK,
					UpdateBlockPacket::DATA_LAYER_NORMAL
				);
			}
		}
		$packets[] = UpdateBlockPacket::create(
			$blockPosition,
			$blockTranslator->internalIdToNetworkId($fullBlock->getStateId()),
			UpdateBlockPacket::FLAG_NETWORK,
			UpdateBlockPacket::DATA_LAYER_NORMAL
		);
		$sub = $chunk->getSubChunks()[$y >> Chunk::COORD_BIT_SIZE] ?? null;
		$secondary = $sub?->getBlockLayer1()?->get($x & Chunk::COORD_MASK, $y & Chunk::COORD_MASK, $z & Chunk::COORD_MASK) ?? Block::EMPTY_STATE_ID;
		if($secondaryChanged || $secondary !== Block::EMPTY_STATE_ID){
			$packets[] = UpdateBlockPacket::create(
				$blockPosition,
				$blockTranslator->internalIdToNetworkId($secondary),
				UpdateBlockPacket::FLAG_NETWORK,
				UpdateBlockPacket::DATA_LAYER_LIQUID
			);
		}

		if($tile instanceof Spawnable){
			$packets[] = BlockActorDataPacket::create($blockPosition, $tile->getSerializedSpawnCompound());
		}
	}

	public function clearCache(bool $force = false) : void{
		if($force){
			$this->blockCache = [];
			$this->blockCacheSize = 0;
			$this->collisionRegion->invalidateAll();
		}else{
			//Recalculate this when we're asked - blockCacheSize may be higher than the real size
			$this->blockCacheSize = 0;
			foreach($this->blockCache as $list){
				$this->blockCacheSize += count($list);
				if($this->blockCacheSize > self::BLOCK_CACHE_SIZE_CAP){
					$this->blockCache = [];
					$this->blockCacheSize = 0;
					break;
				}
			}

			if($this->collisionRegion->getSectionCount() > self::COLLISION_SECTION_CAP){
				$this->collisionRegion->invalidateAll();
			}
		}
	}

	private function trimBlockCache() : void{
		$before = $this->blockCacheSize;
		//Since PHP maintains key order, earliest in foreach should be the oldest entries
		//Older entries are less likely to be hot, so destroying these should usually have the lowest impact on performance
		foreach($this->blockCache as $chunkHash => $blocks){
			unset($this->blockCache[$chunkHash]);
			$this->blockCacheSize -= count($blocks);
			if($this->blockCacheSize < self::BLOCK_CACHE_SIZE_CAP){
				break;
			}
		}
	}

	/**
	 * @return true[] fullID => dummy
	 * @phpstan-return array<int, true>
	 */
	public function getRandomTickedBlocks() : array{
		return $this->randomTickBlocks ??= $this->initRandomTickBlocksFromConfig();
	}

	public function addRandomTickedBlock(Block $block) : void{
		if($block instanceof UnknownBlock){
			throw new \InvalidArgumentException("Cannot do random-tick on unknown block");
		}
		$this->randomTickBlocks ??= $this->initRandomTickBlocksFromConfig();
		$this->randomTickBlocks[$block->getStateId()] = true;
		$this->randomTickSubChunks = [];
	}

	public function removeRandomTickedBlock(Block $block) : void{
		$this->randomTickBlocks ??= $this->initRandomTickBlocksFromConfig();
		unset($this->randomTickBlocks[$block->getStateId()]);
		$this->randomTickSubChunks = [];
	}

	/**
	 * Returns the largest view distance, in chunks, players may have in this world: the `view-distances` override for
	 * this world if one is configured, capped by the server-wide maximum.
	 */
	public function getViewDistanceLimit() : int{
		return $this->viewDistanceLimit;
	}

	/**
	 * Returns the radius of chunks to be ticked around each player. This is referred to as "simulation distance" in the
	 * Minecraft: Bedrock world options screen.
	 */
	public function getChunkTickRadius() : int{
		return $this->chunkTickRadius;
	}

	/**
	 * Sets the radius of chunks ticked around each player. Zero stops chunk ticking immediately.
	 * Players recalculate their ticking chunks on their next chunk order.
	 */
	public function setChunkTickRadius(int $radius) : void{
		$previous = $this->chunkTickRadius;
		if($previous === $radius){
			return;
		}
		$this->chunkTickRadius = $radius;
		if($radius <= 0){
			$this->validTickingChunks = [];
			$this->recheckTickingChunks = [];
			$this->randomTickSubChunks = [];
		}elseif($previous <= 0){
			foreach($this->registeredTickingChunks as $hash => $_){
				$this->recheckTickingChunks[$hash] = $hash;
			}
		}
		foreach($this->players as $player){
			$player->requestChunkReorder();
		}
	}

	public function getCropGrowthMultiplier() : float{
		return $this->cropGrowthMultiplier;
	}

	public function setCropGrowthMultiplier(float $multiplier) : void{
		CropGrowthHelper::validateMultiplier($multiplier);
		$this->cropGrowthMultiplier = $multiplier;
	}

	/** Returns the effective multiplier, including the world default if no block override is set. */
	public function getBlockGrowthMultiplier(int $blockTypeId) : float{
		return $this->blockGrowthMultipliers[$blockTypeId] ?? $this->cropGrowthMultiplier;
	}

	/** Sets a block override. Pass null to inherit the world multiplier again. */
	public function setBlockGrowthMultiplier(int $blockTypeId, ?float $multiplier) : void{
		if($multiplier === null){
			unset($this->blockGrowthMultipliers[$blockTypeId]);
		}else{
			CropGrowthHelper::validateMultiplier($multiplier);
			$this->blockGrowthMultipliers[$blockTypeId] = $multiplier;
		}
	}

	public function getRandomTicksPerSubchunk() : int{
		return $this->tickedBlocksPerSubchunkPerTick;
	}

	/**
	 * Sets the random block samples per eligible subchunk. Zero stops random block ticking immediately.
	 */
	public function setRandomTicksPerSubchunk(int $count) : void{
		if($count < 0){
			throw new \InvalidArgumentException("Random ticks per subchunk must be non-negative");
		}
		$this->tickedBlocksPerSubchunkPerTick = $count;
		if($count === 0){
			$this->randomTickSubChunks = [];
		}
	}

	/**
	 * Returns a list of chunk position hashes (as returned by World::chunkHash()) which are currently valid for
	 * ticking.
	 *
	 * @return int[]
	 * @phpstan-return list<ChunkPosHash>
	 */
	public function getTickingChunks() : array{
		return array_keys($this->validTickingChunks);
	}

	/**
	 * Instructs the World to tick the specified chunk, for as long as this chunk ticker (or any other chunk ticker) is
	 * registered to it.
	 */
	public function registerTickingChunk(ChunkTicker $ticker, int $chunkX, int $chunkZ) : void{
		$chunkPosHash = World::chunkHash($chunkX, $chunkZ);
		$this->registeredTickingChunks[$chunkPosHash][spl_object_id($ticker)] = $ticker;
		if($this->chunkTickRadius > 0){
			$this->recheckTickingChunks[$chunkPosHash] = $chunkPosHash;
		}
	}

	/**
	 * Unregisters the given chunk ticker from the specified chunk. If there are other tickers still registered to the
	 * chunk, it will continue to be ticked.
	 */
	public function unregisterTickingChunk(ChunkTicker $ticker, int $chunkX, int $chunkZ) : void{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		$tickerId = spl_object_id($ticker);
		if(isset($this->registeredTickingChunks[$chunkHash][$tickerId])){
			if(count($this->registeredTickingChunks[$chunkHash]) === 1){
				unset(
					$this->registeredTickingChunks[$chunkHash],
					$this->recheckTickingChunks[$chunkHash],
					$this->validTickingChunks[$chunkHash],
					$this->randomTickSubChunks[$chunkHash]
				);
			}else{
				unset($this->registeredTickingChunks[$chunkHash][$tickerId]);
			}
		}
	}

	private function tickChunks() : void{
		if($this->chunkTickRadius <= 0 || count($this->registeredTickingChunks) === 0){
			return;
		}
		$randomChunkUpdatesScope = $this->pulse->randomChunkUpdates->start();

		if(count($this->recheckTickingChunks) > 0){
			$randomChunkUpdatesChunkSelectionScope = $this->pulse->randomChunkUpdatesChunkSelection->start();

			$chunkTickableCache = [];
			$pending = $this->recheckTickingChunks;
			$this->recheckTickingChunks = [];
			foreach($pending as $hash){
				if($this->chunkTickRadius <= 0){
					break;
				}
				if(!isset($this->registeredTickingChunks[$hash])){
					continue;
				}
				World::getXZ($hash, $chunkX, $chunkZ);
				if($this->isChunkTickable($chunkX, $chunkZ, $chunkTickableCache)){
					$this->validTickingChunks[$hash] = $hash;
				}
			}
			$this->pulse->randomChunkUpdatesChunkSelection->stop($randomChunkUpdatesChunkSelectionScope);
		}

		$lightningChance = $this->weather === Weather::THUNDER ? $this->lightningChance : 0;
		$currentTick = $this->server->getTick();
		foreach($this->validTickingChunks as $index){
			if(!isset($this->validTickingChunks[$index])){
				if($this->chunkTickRadius <= 0){
					break;
				}
				continue;
			}
			if($lightningChance > 0 && mt_rand(1, $lightningChance) === 1){
				World::getXZ($index, $chunkX, $chunkZ);
				$this->strikeNaturalLightning($chunkX, $chunkZ);
				if(!isset($this->validTickingChunks[$index])){
					continue;
				}
			}
			foreach($this->entitiesByChunk[$index] ?? [] as $entity){
				$entity->onRandomUpdate();
				if(!isset($this->validTickingChunks[$index])){
					continue 2;
				}
			}

			$scan = $this->randomTickSubChunks[$index] ?? null;
			if($scan === null || $scan[0] <= $currentTick){
				if($this->tickedBlocksPerSubchunkPerTick === 0){
					continue;
				}
				//rescans land on a phase taken from the chunk position, so neighbouring chunks don't all rescan on one tick
				$next = $currentTick + self::RANDOM_TICK_RESCAN_TICKS - (($currentTick - $index) & (self::RANDOM_TICK_RESCAN_TICKS - 1));
				$scan = $this->randomTickSubChunks[$index] = [$next, $this->findRandomTickSubChunks($this->chunks[$index])];
			}
			if(isset($scan[1][0])){
				$this->tickRandomBlocks($index, $scan[1]);
			}
		}
		$this->pulse->randomChunkUpdates->stop($randomChunkUpdatesScope);
	}

	/**
	 * @param bool[] &$cache
	 *
	 * @phpstan-param array<int, bool> $cache
	 * @phpstan-param-out array<int, bool> $cache
	 */
	private function isChunkTickable(int $chunkX, int $chunkZ, array &$cache) : bool{
		for($cx = -1; $cx <= 1; ++$cx){
			for($cz = -1; $cz <= 1; ++$cz){
				$chunkHash = World::chunkHash($chunkX + $cx, $chunkZ + $cz);
				if(isset($cache[$chunkHash])){
					if(!$cache[$chunkHash]){
						return false;
					}
					continue;
				}
				if($this->isChunkLocked($chunkX + $cx, $chunkZ + $cz)){
					$cache[$chunkHash] = false;
					return false;
				}
				$adjacentChunk = $this->getChunk($chunkX + $cx, $chunkZ + $cz);
				if($adjacentChunk === null || !$adjacentChunk->isPopulated()){
					$cache[$chunkHash] = false;
					return false;
				}
				$lightPopulatedState = $adjacentChunk->isLightPopulated();
				if($lightPopulatedState !== true){
					if($lightPopulatedState === false){
						$this->orderLightPopulation($chunkX + $cx, $chunkZ + $cz);
						// Starting a worker can run hooks that change chunk eligibility.
						$cache = [];
					}
					$cache[$chunkHash] = false;
					return false;
				}

				$cache[$chunkHash] = true;
			}
		}

		return true;
	}

	/**
	 * Marks the 3x3 square of chunks centered on the specified chunk for chunk ticking eligibility recheck.
	 *
	 * This should be used whenever the chunk's eligibility to be ticked is changed. This includes:
	 * - Loading/unloading the chunk (the chunk may be registered for ticking before it is loaded)
	 * - Locking/unlocking the chunk (e.g. world population)
	 * - Light populated state change (i.e. scheduled for light population, or light population completed)
	 * - Arbitrary chunk replacement (i.e. setChunk() or similar)
	 */
	private function markTickingChunkForRecheck(int $chunkX, int $chunkZ) : void{
		if($this->chunkTickRadius <= 0){
			return;
		}
		if($this->randomTickSubChunks !== []){
			unset($this->randomTickSubChunks[World::chunkHash($chunkX, $chunkZ)]);
		}
		for($cx = -1; $cx <= 1; ++$cx){
			for($cz = -1; $cz <= 1; ++$cz){
				$chunkHash = World::chunkHash($chunkX + $cx, $chunkZ + $cz);
				unset($this->validTickingChunks[$chunkHash]);
				if(isset($this->registeredTickingChunks[$chunkHash])){
					$this->recheckTickingChunks[$chunkHash] = $chunkHash;
				}else{
					unset($this->recheckTickingChunks[$chunkHash]);
				}
			}
		}
	}

	private function orderLightPopulation(int $chunkX, int $chunkZ) : void{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		$chunk = $this->chunks[$chunkHash];
		if($chunk->isLightPopulated() === false){
			$source = \WeakReference::create($chunk);
			$worldRef = \WeakReference::create($this);
			$chunk->setLightPopulated(null);
			$this->markTickingChunkForRecheck($chunkX, $chunkZ);

			$this->workerPool->submitTask(new LightPopulationTask(
				$chunk,
				static function(array $blockLight, array $skyLight, array $heightMap) use ($chunkHash, $chunkX, $chunkZ, $source, $worldRef) : void{
					/**
					 * TODO: phpstan can't infer these types yet :(
					 * @phpstan-var array<int, LightArray> $blockLight
					 * @phpstan-var array<int, LightArray> $skyLight
					 * @phpstan-var non-empty-list<int>    $heightMap
					 */
					$chunk = $source->get();
					$world = $worldRef->get();
					if($world === null || $world->unloaded || $chunk === null || ($world->chunks[$chunkHash] ?? null) !== $chunk || $chunk->isLightPopulated() !== null){
						return;
					}
					//TODO: calculated light information might not be valid if the terrain changed during light calculation

					$chunk->setHeightMapArray($heightMap);
					foreach($blockLight as $y => $lightArray){
						$chunk->getSubChunk($y)->setBlockLightArray($lightArray);
					}
					foreach($skyLight as $y => $lightArray){
						$chunk->getSubChunk($y)->setBlockSkyLightArray($lightArray);
					}
					$chunk->setLightPopulated(true);
					$world->markTickingChunkForRecheck($chunkX, $chunkZ);
				}
			));
		}
	}

	/** @param list<int> $subChunks */
	private function tickRandomBlocks(int $chunkHash, array $subChunks) : void{
		World::getXZ($chunkHash, $chunkX, $chunkZ);
		$baseX = $chunkX * Chunk::EDGE_LENGTH;
		$baseZ = $chunkZ * Chunk::EDGE_LENGTH;
		$chunk = $this->chunks[$chunkHash];
		$blockFactory = $this->blockStateRegistry;
		$randomTickBlocks = $this->randomTickBlocks;
		$samples = $this->tickedBlocksPerSubchunkPerTick;
		foreach($subChunks as $Y){
			$blocks = $chunk->getSubChunk($Y)->getBlockLayer0();
			if($blocks === null){
				continue;
			}
			$baseY = $Y << SubChunk::COORD_BIT_SIZE;
			$k = 0;
			for($i = 0; $i < $samples; ++$i){
				if(($i % 5) === 0){
					//60 bits will be used by 5 blocks (12 bits each)
					$k = mt_rand(0, (1 << 60) - 1);
				}
				$x = $k & SubChunk::COORD_MASK;
				$y = ($k >> SubChunk::COORD_BIT_SIZE) & SubChunk::COORD_MASK;
				$z = ($k >> (SubChunk::COORD_BIT_SIZE * 2)) & SubChunk::COORD_MASK;
				$k >>= (SubChunk::COORD_BIT_SIZE * 3);

				$state = $blocks->get($x, $y, $z);

				if(isset($randomTickBlocks[$state])){
					$block = $blockFactory->fromStateId($state);
					$block->position($this, $baseX + $x, $baseY + $y, $baseZ + $z);
					$block->onRandomTick();
					if(!isset($this->validTickingChunks[$chunkHash], $this->randomTickSubChunks[$chunkHash])){
						return;
					}
				}
			}
		}
	}

	/**
	 * Most subchunks hold nothing that ticks randomly, which their palette tells without sampling.
	 *
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	private function findRandomTickSubChunks(Chunk $chunk) : array{
		$randomTickBlocks = $this->randomTickBlocks ??= $this->initRandomTickBlocksFromConfig();
		$found = [];
		foreach($chunk->getSubChunks() as $Y => $subChunk){
			$blocks = $subChunk->getBlockLayer0();
			if($blocks === null){
				continue;
			}
			foreach($blocks->getPalette() as $state){
				if(isset($randomTickBlocks[$state])){
					$found[] = $Y;
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * @return mixed[]
	 */
	public function __debugInfo() : array{
		return [];
	}

	public function save(bool $force = false) : bool{

		if(!$this->getAutoSave() && !$force){
			return false;
		}

		(new WorldSaveEvent($this))->call();

		$pulse = $this->pulse->syncDataSave;
		$scope = $pulse->start();

		$worldData = $this->provider->getWorldData();
		$worldData->setTime($this->time);
		$worldData->setRainLevel($this->weather === Weather::CLEAR ? 0.0 : 1.0);
		$worldData->setLightningLevel($this->weather === Weather::THUNDER ? 1.0 : 0.0);
		$worldData->setRainTime($this->weatherDuration);
		$worldData->setLightningTime($this->weatherDuration);
		try{
			$this->saveChunks();
		}finally{
			//whatever did get written is still worth keeping
			try{
				try{
					$this->metadata?->save();
				}finally{
					$this->provider->getWorldData()->save();
				}
			}finally{
				try{
					$this->provider->flush();
				}finally{
					$pulse->stop($scope);
				}
			}
		}

		return true;
	}

	/**
	 * @param Entity[] $entities
	 * @return CompoundTag[]
	 * @phpstan-return list<CompoundTag>
	 */
	private static function saveChunkEntities(array $entities) : array{
		$saved = [];
		foreach($entities as $entity){
			//anything flagged is gone next tick, and saving it too would duplicate whatever it merged into
			if($entity->canSaveWithChunk() && !$entity->isFlaggedForDespawn()){
				$saved[] = $entity->saveNBT();
			}
		}
		return $saved;
	}

	/**
	 * Identifies what storage holds for a chunk besides its terrain. With clean terrain, this is all a save would write
	 * differently, so a chunk whose state matches what was last stored needs no save.
	 *
	 * @param CompoundTag[] $entities
	 * @param CompoundTag[] $tiles
	 */
	private static function chunkSaveState(bool $populated, array $entities, array $tiles) : string{
		$state = $populated ? "populated" : "unpopulated";
		if(count($entities) === 0 && count($tiles) === 0){
			return $state;
		}
		//entity and tile data can come from players, so the hash has to resist crafted collisions
		$tags = array_map(fn(CompoundTag $tag) => new TreeRoot($tag), [...$entities, ...$tiles]);
		return $state . ":" . count($entities) . ":" . hash("sha256", NativeNbt::writeMultiple($tags, NativeNbt::BEDROCK), true);
	}

	private function saveChunk(int $chunkX, int $chunkZ, int $chunkHash, Chunk $chunk) : void{
		$entities = self::saveChunkEntities($this->getChunkEntities($chunkX, $chunkZ));
		$tiles = [];
		$updatedTiles = [];
		$discardOriginal = false;
		foreach($chunk->getTiles() as $tile){
			$pos = $tile->getPosition();
			$tiles[] = $tile->saveNBTForDisk($discardOriginal)
				->setInt(Tile::TAG_X, $pos->getFloorX())
				->setInt(Tile::TAG_Y, $pos->getFloorY())
				->setInt(Tile::TAG_Z, $pos->getFloorZ());
			if($discardOriginal){
				$updatedTiles[] = $tile;
			}
		}
		array_push($tiles, ...$chunk->getUnloadedTileNBT());
		$state = self::chunkSaveState($chunk->isPopulated(), $entities, $tiles);
		//the metadata record is only written when it changed: rewriting an absent one would leave a deletion behind
		//in LevelDB for every chunk, slowing every later load
		$flags = $chunk->getTerrainDirtyFlags();
		$metadataMark = $this->metadata?->getChunkSaveMark($chunkHash);
		$writeMetadata = $metadataMark !== null || ($this->provider instanceof MetadataWorldProvider && isset($this->corruptedChunks[$chunkHash]));
		$metadataOnly = $flags === Chunk::DIRTY_FLAGS_NONE && ($this->savedChunkStates[$chunkHash] ?? null) === $state;
		if($writeMetadata){
			$flags = $metadataOnly ? Chunk::DIRTY_FLAG_METADATA_ONLY : $flags | Chunk::DIRTY_FLAG_METADATA;
		}elseif($metadataOnly){
			return;
		}
		$metadata = $writeMetadata ? $this->metadata?->encodeChunk($chunkHash) : null;
		$this->provider->saveChunk($chunkX, $chunkZ, new ChunkData($chunk->getSubChunks(), $chunk->isPopulated(), $entities, $tiles, $metadata), $flags);
		foreach($updatedTiles as $tile){
			$tile->discardOriginalNBT();
		}
		$this->savedChunkStates[$chunkHash] = $state;
		unset($this->corruptedChunks[$chunkHash]);
		if($metadataMark !== null){
			$this->metadata?->markChunkSaved($chunkHash, $metadataMark);
		}
	}

	/** @param list<int>|null $chunkHashes Chunk hashes to save, or null to save all loaded chunks. */
	public function saveChunks(?array $chunkHashes = null) : void{
		if($chunkHashes === null){
			$chunks = $this->chunks;
		}else{
			$chunks = [];
			foreach($chunkHashes as $hash){
				$chunks[$hash] = $this->chunks[$hash] ?? throw new \InvalidArgumentException("Cannot save an unloaded chunk");
			}
		}
		$syncChunkSaveScope = $this->pulse->syncChunkSave->start();
		try{
			//every chunk gets its attempt before a failure is reported, and a failed one stays dirty for the next save
			$failure = null;
			$failed = 0;
			foreach($chunks as $chunkHash => $chunk){
				self::getXZ($chunkHash, $chunkX, $chunkZ);
				try{
					$this->saveChunk($chunkX, $chunkZ, $chunkHash, $chunk);
					$chunk->clearTerrainDirtyFlags();
				}catch(\Throwable $e){
					if($failure === null){
						$this->logger->critical("Failed to save chunk x=$chunkX z=$chunkZ: " . $e->getMessage());
					}
					$failure ??= $e;
					++$failed;
				}
			}
			if($failure !== null){
				$this->logger->critical("Chunks that could not be saved: $failed");
				throw $failure;
			}
		}finally{
			$this->pulse->syncChunkSave->stop($syncChunkSaveScope);
		}
	}

	/**
	 * Schedules a block update to be executed after the specified number of ticks.
	 * Blocks will be updated with the scheduled update type. A block has at most one pending update, at the earliest
	 * tick requested.
	 *
	 * @param int $waited how many ticks this update has already been held back, which puts it ahead of others due on the same tick
	 */
	public function scheduleDelayedBlockUpdate(Vector3 $pos, int $delay, int $waited = 0) : void{
		$x = (int) $pos->x;
		$y = (int) $pos->y;
		$z = (int) $pos->z;
		if(!$this->isInWorld($x, $y, $z)){
			return;
		}
		$due = $this->server->getTick() + $delay;
		if($waited > 0){
			//updates due on the same tick run longest-waiting first, so one held back by a budget can't be starved
			$due -= min($waited, self::MAX_SCHEDULED_UPDATE_WAIT) / (self::MAX_SCHEDULED_UPDATE_WAIT + 1);
		}
		$index = World::blockHash($x, $y, $z);
		if(isset($this->scheduledBlockUpdateQueueIndex[$index]) && $this->scheduledBlockUpdateQueueIndex[$index] <= $due){
			return;
		}
		$this->scheduledBlockUpdateQueueIndex[$index] = $due;
		$this->scheduledBlockUpdateQueue->insert(new Vector3($x, $y, $z), $due);
	}

	private function runScheduledBlockUpdates(int $currentTick) : void{
		while($this->scheduledBlockUpdateQueue->count() > 0){
			/** @var array{priority: int|float, data: Vector3} $entry */
			$entry = $this->scheduledBlockUpdateQueue->current();
			if($entry["priority"] > $currentTick){
				break;
			}
			$this->scheduledBlockUpdateQueue->extract();
			$vec = $entry["data"];
			$x = (int) $vec->x;
			$y = (int) $vec->y;
			$z = (int) $vec->z;
			$index = World::blockHash($x, $y, $z);
			if(($this->scheduledBlockUpdateQueueIndex[$index] ?? null) !== $entry["priority"]){
				continue;
			}
			unset($this->scheduledBlockUpdateQueueIndex[$index]);
			if($this->deferIfUnloaded($x, $y, $z, 1, self::DEFERRED_SCHEDULED)){
				continue;
			}
			$this->getBlockAt($x, $y, $z)->onScheduledUpdate();
		}
	}

	private function runNeighbourBlockUpdates() : void{
		$this->fallingStarts = [];
		try{
			$this->processNeighbourBlockUpdates();
		}finally{
			$this->fallingStarts = null;
		}
	}

	private function processNeighbourBlockUpdates() : void{
		while($this->neighbourBlockUpdateQueue->count() > 0){
			/** @var array<int, true> $cells */
			$cells = [];
			/** @var array<ChunkPosHash, true> $entityChunks */
			$entityChunks = [];
			$minX = $minY = $minZ = PHP_INT_MAX;
			$maxX = $maxY = $maxZ = PHP_INT_MIN;
			while($this->neighbourBlockUpdateQueue->count() > 0){
				$index = $this->neighbourBlockUpdateQueue->dequeue();
				unset($this->neighbourBlockUpdateQueueIndex[$index]);
				World::getBlockXYZ($index, $x, $y, $z);
				if($this->deferIfUnloaded($x, $y, $z, 1, self::DEFERRED_NEIGHBOUR)){
					continue;
				}

				$block = $this->getBlockAt($x, $y, $z);

				if(BlockUpdateEvent::hasHandlers()){
					$ev = new BlockUpdateEvent($block);
					$ev->call();
					if($ev->isCancelled()){
						continue;
					}
				}
				if(count($this->entitiesByChunk) > 0){
					//same chunk reach as getNearbyEntities() for this cell
					$maxChunkX = ($x + 3) >> Chunk::COORD_BIT_SIZE;
					$maxChunkZ = ($z + 3) >> Chunk::COORD_BIT_SIZE;
					for($chunkX = ($x - 2) >> Chunk::COORD_BIT_SIZE; $chunkX <= $maxChunkX; ++$chunkX){
						for($chunkZ = ($z - 2) >> Chunk::COORD_BIT_SIZE; $chunkZ <= $maxChunkZ; ++$chunkZ){
							if(isset($this->entitiesByChunk[$chunkHash = World::chunkHash($chunkX, $chunkZ)])){
								$entityChunks[$chunkHash] = true;
								$cells[$index] = true;
							}
						}
					}
					if(isset($cells[$index])){
						$minX = min($minX, $x);
						$minY = min($minY, $y);
						$minZ = min($minZ, $z);
						$maxX = max($maxX, $x);
						$maxY = max($maxY, $y);
						$maxZ = max($maxZ, $z);
					}
				}
				$block->onNearbyBlockChange();
			}
			if(count($cells) > 0){
				$this->notifyEntitiesInUpdatedCells($cells, $entityChunks, new AxisAlignedBB($minX, $minY, $minZ, $maxX + 1, $maxY + 1, $maxZ + 1));
			}
		}
	}

	private function forgetFallingBlock(int $chunkHash, FallingBlock $entity) : void{
		if(--$this->fallingBlockCounts[$chunkHash] === 0){
			unset($this->fallingBlockCounts[$chunkHash]);
		}
		unset($this->fallingStarts[$chunkHash][0][$entity->getId()]);
	}

	/**
	 * @internal Returns the Y a block leaving x,y,z should start falling from.
	 *
	 * With fast falling blocks on, a block that would drop through open air starts right above where it lands, or above
	 * the highest falling block started below it in this column. That is only safe while every falling block in the
	 * chunk was added in this pass and hasn't moved, so none can be overtaken; otherwise it starts at $y.
	 */
	public function startFallingBlock(int $x, int $y, int $z, bool $mayFallFast) : int{
		if($this->fallingStarts === null || !FallingBlock::isFastFalling()){
			return $y;
		}
		$chunkHash = World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
		$localX = $x & Chunk::COORD_MASK;
		$localZ = $z & Chunk::COORD_MASK;
		$column = ($localX << Chunk::COORD_BIT_SIZE) | $localZ;
		$below = $this->fallingStarts[$chunkHash][1][$column] ?? $this->minY - 1;
		if(
			!$mayFallFast ||
			$below >= $y ||
			count($this->fallingStarts[$chunkHash][0] ?? []) !== ($this->fallingBlockCounts[$chunkHash] ?? 0) ||
			($chunk = $this->chunks[$chunkHash] ?? null) === null
		){
			return $y;
		}
		$air = VanillaBlocks::AIR()->getStateId();
		$cursor = $y - 1;
		while($cursor > $below && $cursor >= $this->minY && $chunk->getBlockStateId($localX, $cursor, $localZ) === $air){
			--$cursor;
		}
		//falling out of the world isn't shortened
		return $cursor >= $this->minY ? $cursor + 1 : $y;
	}

	/**
	 * Entity notifications are only hints to recheck physics, so they're batched per pass. Querying entities for each
	 * updated block was quadratic once a tower of falling blocks or a pile of drops shared a chunk.
	 *
	 * @param array<int, true>          $cells        block hashes of updated cells
	 * @param array<ChunkPosHash, true> $entityChunks chunks whose entities may overlap them
	 * @param AxisAlignedBB             $bounds       box around every cell, for a native first pass over the entities
	 */
	private function notifyEntitiesInUpdatedCells(array $cells, array $entityChunks, AxisAlignedBB $bounds) : void{
		//matches the epsilon AxisAlignedBB::intersectsWith() uses against a full block
		$epsilon = 0.00001;
		$minY = $this->minY;
		$maxY = $this->maxY - 1;
		foreach($entityChunks as $chunkHash => $_){
			$chunkEntities = $this->entitiesByChunk[$chunkHash] ?? [];
			if(count($chunkEntities) === 0){
				continue;
			}
			foreach(Spatial::overlapping($chunkEntities, $bounds) as $entity){
				if($entity->isClosed()){
					continue;
				}
				$bb = $entity->getBoundingBox();
				$x0 = (int) floor($bb->minX);
				if(($x0 + 1) - $bb->minX <= $epsilon){
					++$x0;
				}
				$x1 = (int) floor($bb->maxX);
				if($bb->maxX - $x1 <= $epsilon){
					--$x1;
				}
				$y0 = (int) floor($bb->minY);
				if(($y0 + 1) - $bb->minY <= $epsilon){
					++$y0;
				}
				$y1 = (int) floor($bb->maxY);
				if($bb->maxY - $y1 <= $epsilon){
					--$y1;
				}
				$z0 = (int) floor($bb->minZ);
				if(($z0 + 1) - $bb->minZ <= $epsilon){
					++$z0;
				}
				$z1 = (int) floor($bb->maxZ);
				if($bb->maxZ - $z1 <= $epsilon){
					--$z1;
				}
				$y0 = max($y0, $minY);
				$y1 = min($y1, $maxY);
				if(($x1 - $x0 + 1) * ($y1 - $y0 + 1) * ($z1 - $z0 + 1) > count($cells)){
					//a huge box has more cells than were updated
					foreach($cells as $hash => $unused){
						World::getBlockXYZ($hash, $x, $y, $z);
						if($x >= $x0 && $x <= $x1 && $y >= $y0 && $y <= $y1 && $z >= $z0 && $z <= $z1){
							$entity->onNearbyBlockChange();
							break;
						}
					}
					continue;
				}
				for($x = $x0; $x <= $x1; ++$x){
					for($z = $z0; $z <= $z1; ++$z){
						for($y = $y0; $y <= $y1; ++$y){
							if(isset($cells[World::blockHash($x, $y, $z)])){
								$entity->onNearbyBlockChange();
								continue 4;
							}
						}
					}
				}
			}
		}
	}

	/**
	 * Unloaded terrain reads as air, so this holds the block's update until every chunk within $radius blocks is loaded.
	 */
	public function deferUpdateUntilLoaded(int $x, int $y, int $z, int $radius) : bool{
		return $this->deferIfUnloaded($x, $y, $z, $radius, self::DEFERRED_SCHEDULED);
	}

	public function getUnloadedChunkNear(int $x, int $z, int $radius) : ?int{
		$maxChunkX = ($x + $radius) >> Chunk::COORD_BIT_SIZE;
		$maxChunkZ = ($z + $radius) >> Chunk::COORD_BIT_SIZE;
		for($chunkX = ($x - $radius) >> Chunk::COORD_BIT_SIZE; $chunkX <= $maxChunkX; ++$chunkX){
			for($chunkZ = ($z - $radius) >> Chunk::COORD_BIT_SIZE; $chunkZ <= $maxChunkZ; ++$chunkZ){
				if(!isset($this->chunks[$chunkHash = World::chunkHash($chunkX, $chunkZ)])){
					return $chunkHash;
				}
			}
		}
		return null;
	}

	private function deferIfUnloaded(int $x, int $y, int $z, int $radius, int $flag) : bool{
		$chunkHash = $this->getUnloadedChunkNear($x, $z, $radius);
		if($chunkHash === null){
			return false;
		}
		$blockHash = World::blockHash($x, $y, $z);
		$flags = $this->deferredBlockUpdates[$chunkHash][$blockHash] ?? 0;
		if($flags === 0){
			if($this->deferredBlockUpdateCount >= self::MAX_DEFERRED_BLOCK_UPDATES){
				//drop the stalest bucket, it's usually waiting on terrain nobody is near anymore
				foreach($this->deferredBlockUpdates as $stale => $updates){
					$this->deferredBlockUpdateCount -= count($updates);
					unset($this->deferredBlockUpdates[$stale]);
					break;
				}
			}
			++$this->deferredBlockUpdateCount;
		}
		$this->deferredBlockUpdates[$chunkHash][$blockHash] = $flags | $flag;
		return true;
	}

	private function releaseDeferredBlockUpdates(int $chunkHash) : void{
		$updates = $this->deferredBlockUpdates[$chunkHash] ?? null;
		if($updates === null){
			return;
		}
		unset($this->deferredBlockUpdates[$chunkHash]);
		$this->deferredBlockUpdateCount -= count($updates);
		foreach($updates as $blockHash => $flags){
			World::getBlockXYZ($blockHash, $x, $y, $z);
			if(($flags & self::DEFERRED_SCHEDULED) !== 0){
				$this->scheduleDelayedBlockUpdate(new Vector3($x, $y, $z), 1);
			}
			if(($flags & self::DEFERRED_NEIGHBOUR) !== 0){
				$this->tryAddToNeighbourUpdateQueue($x, $y, $z);
			}
		}
	}

	private function tryAddToNeighbourUpdateQueue(int $x, int $y, int $z) : void{
		if($this->isInWorld($x, $y, $z)){
			$hash = World::blockHash($x, $y, $z);
			if(!isset($this->neighbourBlockUpdateQueueIndex[$hash])){
				$this->neighbourBlockUpdateQueue->enqueue($hash);
				$this->neighbourBlockUpdateQueueIndex[$hash] = true;
			}
		}
	}

	/**
	 * Identical to {@link World::notifyNeighbourBlockUpdate()}, but without the Vector3 requirement. We don't want or
	 * need Vector3 in the places where this is called.
	 *
	 * TODO: make this the primary method in PM6
	 */
	private function internalNotifyNeighbourBlockUpdate(int $x, int $y, int $z) : void{
		$this->tryAddToNeighbourUpdateQueue($x, $y, $z);
		foreach(Facing::OFFSET as [$dx, $dy, $dz]){
			$this->tryAddToNeighbourUpdateQueue($x + $dx, $y + $dy, $z + $dz);
		}
	}

	/**
	 * Notify the blocks at and around the position that the block at the position may have changed.
	 * This will cause onNearbyBlockChange() to be called for these blocks.
	 * TODO: Accept plain integers in PM6 - the Vector3 requirement is an unnecessary inconvenience
	 *
	 * @see Block::onNearbyBlockChange()
	 */
	public function notifyNeighbourBlockUpdate(Vector3 $pos) : void{
		$this->internalNotifyNeighbourBlockUpdate($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
	}

	/**
	 * @return Block[]
	 * @phpstan-return list<Block>
	 */
	public function getCollisionBlocks(AxisAlignedBB $bb, bool $targetFirst = false) : array{
		$minX = (int) floor($bb->minX - 1);
		$minY = (int) floor($bb->minY - 1);
		$minZ = (int) floor($bb->minZ - 1);
		$maxX = (int) floor($bb->maxX + 1);
		$maxY = (int) floor($bb->maxY + 1);
		$maxZ = (int) floor($bb->maxZ + 1);

		$collides = [];

		$collisionInfo = $this->blockStateRegistry->collisionInfo;
		if($targetFirst){
			for($z = $minZ; $z <= $maxZ; ++$z){
				$zOverflow = $z === $minZ || $z === $maxZ;
				for($x = $minX; $x <= $maxX; ++$x){
					$zxOverflow = $zOverflow || $x === $minX || $x === $maxX;
					for($y = $minY; $y <= $maxY; ++$y){
						$overflow = $zxOverflow || $y === $minY || $y === $maxY;

						$stateCollisionInfo = $this->getBlockCollisionInfo($x, $y, $z, $collisionInfo);
						if($overflow ?
							$stateCollisionInfo === RuntimeBlockStateRegistry::COLLISION_MAY_OVERFLOW && $this->getBlockAt($x, $y, $z)->collidesWithBB($bb) :
							match ($stateCollisionInfo) {
								RuntimeBlockStateRegistry::COLLISION_CUBE => true,
								RuntimeBlockStateRegistry::COLLISION_NONE => false,
								default => $this->getBlockAt($x, $y, $z)->collidesWithBB($bb)
							}
						){
							return [$this->getBlockAt($x, $y, $z)];
						}
					}
				}
			}
		}else{
			//TODO: duplicated code :( this way is better for performance though
			for($z = $minZ; $z <= $maxZ; ++$z){
				$zOverflow = $z === $minZ || $z === $maxZ;
				for($x = $minX; $x <= $maxX; ++$x){
					$zxOverflow = $zOverflow || $x === $minX || $x === $maxX;
					for($y = $minY; $y <= $maxY; ++$y){
						$overflow = $zxOverflow || $y === $minY || $y === $maxY;

						$stateCollisionInfo = $this->getBlockCollisionInfo($x, $y, $z, $collisionInfo);
						if($overflow ?
							$stateCollisionInfo === RuntimeBlockStateRegistry::COLLISION_MAY_OVERFLOW && $this->getBlockAt($x, $y, $z)->collidesWithBB($bb) :
							match ($stateCollisionInfo) {
								RuntimeBlockStateRegistry::COLLISION_CUBE => true,
								RuntimeBlockStateRegistry::COLLISION_NONE => false,
								default => $this->getBlockAt($x, $y, $z)->collidesWithBB($bb)
							}
						){
							$collides[] = $this->getBlockAt($x, $y, $z);
						}
					}
				}
			}
		}

		return $collides;
	}

	/**
	 * @param int[] $collisionInfo
	 * @phpstan-param array<int, int> $collisionInfo
	 */
	private function getBlockCollisionInfo(int $x, int $y, int $z, array $collisionInfo) : int{
		$stateId = $this->getBlockStateIdAt($x, $y, $z);
		return $stateId === null ? RuntimeBlockStateRegistry::COLLISION_NONE : $collisionInfo[$stateId];
	}

	/**
	 * Returns the stored state ID at the given coordinates without building a block, so without dynamic state such
	 * as connections. Null outside the world or in an unloaded chunk.
	 */
	public function getBlockStateIdAt(int $x, int $y, int $z) : ?int{
		if(!$this->isInWorld($x, $y, $z)){
			return null;
		}
		return ($this->chunks[World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)] ?? null)?->getBlockStateId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK);
	}

	/**
	 * Returns the world's own collision cache with every section the box can touch loaded. Only query it, and do it
	 * straight away since any block change can drop the data again.
	 *
	 * @throws \ValueError if the box is not finite or lies outside the coordinates CollisionRegion supports
	 */
	public function getCollisionRegion(AxisAlignedBB $bb) : CollisionRegion{
		$region = $this->collisionRegion;
		//a plugin block can change the world while its shape is read, so check again
		for($attempt = 0; count($missing = $region->missingSections($bb)) !== 0; ++$attempt){
			if($attempt === 2){
				throw new AssumptionFailedError("Collision data keeps changing while it is being loaded");
			}
			if($region->getSectionCount() + intdiv(count($missing), 3) > self::COLLISION_SECTION_LIMIT){
				$region->invalidateAll();
				$missing = $region->missingSections($bb);
			}
			$collisionInfo = $this->blockStateRegistry->collisionInfo;
			for($i = 0, $count = count($missing); $i < $count; $i += 3){
				$this->loadCollisionSection($missing[$i], $missing[$i + 1], $missing[$i + 2], $collisionInfo);
			}
		}
		return $region;
	}

	/**
	 * @param int[] $collisionInfo
	 * @phpstan-param array<int, int> $collisionInfo
	 */
	private function loadCollisionSection(int $sectionX, int $sectionY, int $sectionZ, array $collisionInfo) : void{
		$region = $this->collisionRegion;
		//after a few block changes only those cells are unknown, past that the palette is cheaper than cell by cell
		$cells = $region->unknownCells($sectionX, $sectionY, $sectionZ);
		if($cells === null || count($cells) > 256){
			$cells = $this->setCollisionSection($sectionX, $sectionY, $sectionZ, $collisionInfo);
		}

		$baseX = $sectionX << SubChunk::COORD_BIT_SIZE;
		$baseY = $sectionY << SubChunk::COORD_BIT_SIZE;
		$baseZ = $sectionZ << SubChunk::COORD_BIT_SIZE;
		foreach($cells as $index){
			$x = $baseX | ($index >> 8);
			$y = $baseY | ($index & SubChunk::COORD_MASK);
			$z = $baseZ | (($index >> 4) & SubChunk::COORD_MASK);
			$info = $this->getBlockCollisionInfo($x, $y, $z, $collisionInfo);
			$region->setCell($x, $y, $z, $info, $info === RuntimeBlockStateRegistry::COLLISION_CUSTOM || $info === RuntimeBlockStateRegistry::COLLISION_MAY_OVERFLOW ?
				$this->getBlockAt($x, $y, $z)->getCollisionBoxes() :
				[]
			);
		}
	}

	/**
	 * @param int[] $collisionInfo
	 * @phpstan-param array<int, int> $collisionInfo
	 *
	 * @return int[] indexes of the cells whose boxes still have to be set
	 * @phpstan-return list<int>
	 */
	private function setCollisionSection(int $sectionX, int $sectionY, int $sectionZ, array $collisionInfo) : array{
		$region = $this->collisionRegion;
		$minY = $sectionY << SubChunk::COORD_BIT_SIZE;
		$maxY = $minY + SubChunk::EDGE_LENGTH - 1;
		$chunk = $this->getChunk($sectionX, $sectionZ);
		if($chunk === null || $maxY < $this->minY || $minY >= $this->maxY){
			return $region->setSectionPalette($sectionX, $sectionY, $sectionZ, 0, "", chr(RuntimeBlockStateRegistry::COLLISION_NONE));
		}
		if($minY < $this->minY || $maxY >= $this->maxY){
			//world bounds that don't line up with sections, every cell is looked up on its own
			return $region->setSectionPalette($sectionX, $sectionY, $sectionZ, 0, "", chr(RuntimeBlockStateRegistry::COLLISION_CUSTOM));
		}

		$subChunk = $chunk->getSubChunk($sectionY);
		$layer = $subChunk->getBlockLayer0();
		if($layer === null){
			return $region->setSectionPalette($sectionX, $sectionY, $sectionZ, 0, "", chr($collisionInfo[$subChunk->getEmptyBlockId()]));
		}
		$infos = "";
		foreach($layer->getPalette() as $stateId){
			$infos .= chr($collisionInfo[$stateId]);
		}
		return $region->setSectionPalette($sectionX, $sectionY, $sectionZ, $layer->getBitsPerBlock(), $layer->getWordArray(), $infos);
	}

	/**
	 * @return AxisAlignedBB[]
	 * @phpstan-return list<AxisAlignedBB>
	 */
	public function getBlockCollisionBoxes(AxisAlignedBB $bb) : array{
		return $this->getCollisionRegion($bb)->getCollisionBoxes($bb);
	}

	/**
	 * @deprecated Use {@link World::getBlockCollisionBoxes()} instead (alongside {@link World::getCollidingEntities()}
	 * if entity collision boxes are also required).
	 *
	 * @return AxisAlignedBB[]
	 * @phpstan-return list<AxisAlignedBB>
	 */
	public function getCollisionBoxes(Entity $entity, AxisAlignedBB $bb, bool $entities = true) : array{
		$collides = $this->getBlockCollisionBoxes($bb);

		if($entities){
			foreach($this->getCollidingEntities($bb->expandedCopy(0.25, 0.25, 0.25), $entity) as $ent){
				$collides[] = clone $ent->boundingBox;
			}
		}

		return $collides;
	}

	/**
	 * Computes the percentage of a circle away from noon the sun is currently at. This can be multiplied by 2 * M_PI to
	 * get an angle in radians, or by 360 to get an angle in degrees.
	 */
	public function computeSunAnglePercentage() : float{
		$timeProgress = ($this->time % self::TIME_FULL) / self::TIME_FULL;

		//0.0 needs to be high noon, not dusk
		$sunProgress = $timeProgress + ($timeProgress < 0.25 ? 0.75 : -0.25);

		//Offset the sun progress to be above the horizon longer at dusk and dawn
		//this is roughly an inverted sine curve, which pushes the sun progress back at dusk and forwards at dawn
		$diff = (((1 - ((cos($sunProgress * M_PI) + 1) / 2)) - $sunProgress) / 3);

		return $sunProgress + $diff;
	}

	/**
	 * Returns the percentage of a circle away from noon the sun is currently at.
	 */
	public function getSunAnglePercentage() : float{
		return $this->sunAnglePercentage;
	}

	/**
	 * Returns the current sun angle in radians.
	 */
	public function getSunAngleRadians() : float{
		return $this->sunAnglePercentage * 2 * M_PI;
	}

	/**
	 * Returns the current sun angle in degrees.
	 */
	public function getSunAngleDegrees() : float{
		return $this->sunAnglePercentage * 360.0;
	}

	/**
	 * Computes how many points of sky light is subtracted based on the current time. Used to offset raw chunk sky light
	 * to get a real light value.
	 */
	public function computeSkyLightReduction() : int{
		$percentage = max(0, min(1, -(cos($this->getSunAngleRadians()) * 2 - 0.5)));
		if($this->weather !== Weather::CLEAR){
			//rain and thunder each dim the remaining daylight by 5/16
			$percentage = 1 - (1 - $percentage) * ($this->weather === Weather::THUNDER ? 121 / 256 : 11 / 16);
		}

		return (int) ($percentage * 11);
	}

	/**
	 * Returns how many points of sky light is subtracted based on the current time.
	 */
	public function getSkyLightReduction() : int{
		return $this->skyLightReduction;
	}

	/**
	 * Returns the highest level of any type of light at the given coordinates, adjusted for the current weather and
	 * time of day.
	 */
	public function getFullLight(Vector3 $pos) : int{
		$floorX = $pos->getFloorX();
		$floorY = $pos->getFloorY();
		$floorZ = $pos->getFloorZ();
		return $this->getFullLightAt($floorX, $floorY, $floorZ);
	}

	/**
	 * Returns the highest level of any type of light at the given coordinates, adjusted for the current weather and
	 * time of day.
	 */
	public function getFullLightAt(int $x, int $y, int $z) : int{
		//same result as max(getRealBlockSkyLightAt(), getBlockLightAt()), with one chunk lookup for random ticks
		if(!$this->isInWorld($x, $y, $z)){
			return $this->hasSkyLight && $y >= $this->maxY ? max(15 - $this->skyLightReduction, 0) : 0;
		}
		$chunk = $this->chunks[World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)] ?? null;
		if($chunk === null || $chunk->isLightPopulated() !== true){
			return 0;
		}
		$subChunk = $chunk->getSubChunk($y >> Chunk::COORD_BIT_SIZE);
		$x &= SubChunk::COORD_MASK;
		$y &= SubChunk::COORD_MASK;
		$z &= SubChunk::COORD_MASK;
		$skyLight = $this->hasSkyLight ? max($subChunk->getBlockSkyLightArray()->get($x, $y, $z) - $this->skyLightReduction, 0) : 0;
		return $skyLight < 15 ? max($skyLight, $subChunk->getBlockLightArray()->get($x, $y, $z)) : $skyLight;
	}

	/**
	 * Returns the highest level of any type of light at, or adjacent to, the given coordinates, adjusted for the
	 * current weather and time of day.
	 */
	public function getHighestAdjacentFullLightAt(int $x, int $y, int $z) : int{
		return $this->getHighestAdjacentLight($x, $y, $z, $this->getFullLightAt(...));
	}

	/**
	 * Returns the highest potential level of any type of light at the target coordinates.
	 * This is not affected by weather or time of day.
	 */
	public function getPotentialLight(Vector3 $pos) : int{
		$floorX = $pos->getFloorX();
		$floorY = $pos->getFloorY();
		$floorZ = $pos->getFloorZ();
		return $this->getPotentialLightAt($floorX, $floorY, $floorZ);
	}

	/**
	 * Returns the highest potential level of any type of light at the target coordinates.
	 * This is not affected by weather or time of day.
	 */
	public function getPotentialLightAt(int $x, int $y, int $z) : int{
		return max($this->getPotentialBlockSkyLightAt($x, $y, $z), $this->getBlockLightAt($x, $y, $z));
	}

	/**
	 * Returns the highest potential level of any type of light at, or adjacent to, the given coordinates.
	 * This is not affected by weather or time of day.
	 */
	public function getHighestAdjacentPotentialLightAt(int $x, int $y, int $z) : int{
		return $this->getHighestAdjacentLight($x, $y, $z, $this->getPotentialLightAt(...));
	}

	/**
	 * Returns the highest potential level of sky light at the target coordinates, regardless of the time of day or
	 * weather conditions.
	 *
	 * @return int 0-15
	 */
	public function getPotentialBlockSkyLightAt(int $x, int $y, int $z) : int{
		if(!$this->hasSkyLight){
			return 0;
		}
		if(!$this->isInWorld($x, $y, $z)){
			return $y >= $this->maxY ? 15 : 0;
		}
		if(($chunk = $this->getChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)) !== null && $chunk->isLightPopulated() === true){
			return $chunk->getSubChunk($y >> Chunk::COORD_BIT_SIZE)->getBlockSkyLightArray()->get($x & SubChunk::COORD_MASK, $y & SubChunk::COORD_MASK, $z & SubChunk::COORD_MASK);
		}
		return 0; //TODO: this should probably throw instead (light not calculated yet)
	}

	/**
	 * Returns the sky light level at the specified coordinates, offset by the current time and weather.
	 *
	 * @return int 0-15
	 */
	public function getRealBlockSkyLightAt(int $x, int $y, int $z) : int{
		$light = $this->getPotentialBlockSkyLightAt($x, $y, $z) - $this->skyLightReduction;
		return $light < 0 ? 0 : $light;
	}

	/**
	 * Gets the raw block light level
	 *
	 * @return int 0-15
	 */
	public function getBlockLightAt(int $x, int $y, int $z) : int{
		if(!$this->isInWorld($x, $y, $z)){
			return 0;
		}
		if(($chunk = $this->getChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)) !== null && $chunk->isLightPopulated() === true){
			return $chunk->getSubChunk($y >> Chunk::COORD_BIT_SIZE)->getBlockLightArray()->get($x & SubChunk::COORD_MASK, $y & SubChunk::COORD_MASK, $z & SubChunk::COORD_MASK);
		}
		return 0; //TODO: this should probably throw instead (light not calculated yet)
	}

	public function updateAllLight(int $x, int $y, int $z) : void{
		if(($chunk = $this->getChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)) !== null && $y >= $this->minY && $y < $this->maxY){
			$stateId = $chunk->getBlockStateId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK);
			$this->queueLightChange($chunk, $x, $y, $z, $stateId, $stateId);
		}
	}

	/**
	 * The first changes of a tick are recalculated right away like PocketMine does. Lending chunks to the light engine
	 * costs more than that, so it only takes over once a tick makes enough changes, replaying the rest at the end of
	 * the tick as if each had been recalculated right after it was made.
	 */
	private function queueLightChange(Chunk $chunk, int $x, int $y, int $z, int $previousStateId, int $stateId) : void{
		if($chunk->isLightPopulated() !== true){
			return;
		}
		if(++$this->lightChangeCount <= self::NATIVE_LIGHT_CHANGE_THRESHOLD){
			$blockFactory = $this->blockStateRegistry;
			$doBlockSkyLightUpdatesScope = $this->pulse->doBlockSkyLightUpdates->start();
			$this->skyLightUpdate ??= new SkyLightUpdate(new SubChunkExplorer($this), $blockFactory->lightFilter, $blockFactory->blocksDirectSkyLight);
			$this->skyLightUpdate->recalculateNode($x, $y, $z);
			$this->pulse->doBlockSkyLightUpdates->stop($doBlockSkyLightUpdatesScope);

			$doBlockLightUpdatesScope = $this->pulse->doBlockLightUpdates->start();
			$this->blockLightUpdate ??= new BlockLightUpdate(new SubChunkExplorer($this), $blockFactory->lightFilter, $blockFactory->light);
			$this->blockLightUpdate->recalculateNode($x, $y, $z);
			$this->pulse->doBlockLightUpdates->stop($doBlockLightUpdatesScope);
			return;
		}
		if(count($this->lightChanges) === 0){
			//the replayed changes have to see the light the earlier ones left behind
			$this->executeLightUpdates();
		}
		$this->lightChanges[] = [$x, $y, $z, $previousStateId, $stateId];
	}

	/**
	 * @phpstan-param \Closure(int $x, int $y, int $z) : int $lightGetter
	 */
	private function getHighestAdjacentLight(int $x, int $y, int $z, \Closure $lightGetter) : int{
		$max = 0;
		foreach(Facing::OFFSET as [$offsetX, $offsetY, $offsetZ]){
			$x1 = $x + $offsetX;
			$y1 = $y + $offsetY;
			$z1 = $z + $offsetZ;
			if(
				!$this->isInWorld($x1, $y1, $z1) ||
				($chunk = $this->getChunk($x1 >> Chunk::COORD_BIT_SIZE, $z1 >> Chunk::COORD_BIT_SIZE)) === null ||
				$chunk->isLightPopulated() !== true
			){
				continue;
			}
			$max = max($max, $lightGetter($x1, $y1, $z1));
		}
		return $max;
	}

	/**
	 * Returns the highest potential level of sky light in the positions adjacent to the specified block coordinates.
	 */
	public function getHighestAdjacentPotentialBlockSkyLight(int $x, int $y, int $z) : int{
		return $this->getHighestAdjacentLight($x, $y, $z, $this->getPotentialBlockSkyLightAt(...));
	}

	/**
	 * Returns the highest block sky light available in the positions adjacent to the given coordinates, adjusted for
	 * the world's current time of day and weather conditions.
	 */
	public function getHighestAdjacentRealBlockSkyLight(int $x, int $y, int $z) : int{
		return $this->getHighestAdjacentPotentialBlockSkyLight($x, $y, $z) - $this->skyLightReduction;
	}

	/**
	 * Returns the highest block light level available in the positions adjacent to the specified block coordinates.
	 */
	public function getHighestAdjacentBlockLight(int $x, int $y, int $z) : int{
		return $this->getHighestAdjacentLight($x, $y, $z, $this->getBlockLightAt(...));
	}

	private function executeQueuedLightUpdates() : void{
		$this->lightChangeCount = 0;
		$this->executeLightUpdates();
		if(count($this->lightChanges) > 0){
			$this->replayLightChanges();
		}
	}

	private function executeLightUpdates() : void{
		if($this->blockLightUpdate !== null){
			$doBlockLightUpdatesScope = $this->pulse->doBlockLightUpdates->start();
			$this->blockLightUpdate->execute();
			$this->blockLightUpdate = null;
			$this->pulse->doBlockLightUpdates->stop($doBlockLightUpdatesScope);
		}

		if($this->skyLightUpdate !== null){
			$doBlockSkyLightUpdatesScope = $this->pulse->doBlockSkyLightUpdates->start();
			$this->skyLightUpdate->execute();
			$this->skyLightUpdate = null;
			$this->pulse->doBlockSkyLightUpdates->stop($doBlockSkyLightUpdatesScope);
		}
	}

	private function replayLightChanges() : void{
		$changes = $this->lightChanges;
		$this->lightChanges = [];

		$doBlockLightUpdatesScope = $this->pulse->doBlockLightUpdates->start();
		$engine = NativeLight::getEngine();
		try{
			$changedChunks = [];
			foreach($changes as [$x, , $z]){
				$changedChunks[World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)] = true;
			}
			//light rarely spreads past the neighbouring chunks, and beyond them it stops like it does at unloaded ones
			$registered = [];
			foreach($changedChunks as $chunkHash => $_){
				World::getXZ($chunkHash, $chunkX, $chunkZ);
				for($x = $chunkX - 1; $x <= $chunkX + 1; ++$x){
					for($z = $chunkZ - 1; $z <= $chunkZ + 1; ++$z){
						if(!isset($registered[$hash = World::chunkHash($x, $z)])){
							$registered[$hash] = true;
							if(($chunk = $this->chunks[$hash] ?? null) !== null){
								NativeLight::setChunk($engine, $x, $z, $chunk);
							}
						}
					}
				}
			}

			$engine->applyChanges($changes);
			$engine->executeBlock();
			$this->pulse->doBlockLightUpdates->stop($doBlockLightUpdatesScope);

			$doBlockSkyLightUpdatesScope = $this->pulse->doBlockSkyLightUpdates->start();
			$engine->executeSky();
			foreach($changedChunks as $chunkHash => $_){
				if(($chunk = $this->chunks[$chunkHash] ?? null) !== null){
					World::getXZ($chunkHash, $chunkX, $chunkZ);
					$chunk->setHeightMapArray($engine->getHeightMap($chunkX, $chunkZ));
				}
			}
			$this->pulse->doBlockSkyLightUpdates->stop($doBlockSkyLightUpdatesScope);
		}finally{
			$engine->clear();
		}
	}

	public function isInWorld(int $x, int $y, int $z) : bool{
		return (
			$x <= Limits::INT32_MAX && $x >= Limits::INT32_MIN &&
			$y < $this->maxY && $y >= $this->minY &&
			$z <= Limits::INT32_MAX && $z >= Limits::INT32_MIN
		);
	}

	/**
	 * Gets the Block object at the Vector3 location. This method wraps around {@link getBlockAt}, converting the
	 * vector components to integers.
	 *
	 * Note: If you're using this for performance-sensitive code, and you're guaranteed to be supplying ints in the
	 * specified vector, consider using {@link getBlockAt} instead for better performance.
	 *
	 * @param bool $cached     Whether to use the block cache for getting the block (faster, but may be inaccurate)
	 * @param bool $addToCache Whether to cache the block object created by this method call.
	 */
	public function getBlock(Vector3 $pos, bool $cached = true, bool $addToCache = true) : Block{
		return $this->getBlockAt((int) floor($pos->x), (int) floor($pos->y), (int) floor($pos->z), $cached, $addToCache);
	}

	/**
	 * Gets the Block object at the specified coordinates.
	 *
	 * Note for plugin developers: If you are using this method a lot (thousands of times for many positions for
	 * example), you may want to set addToCache to false to avoid using excessive amounts of memory.
	 *
	 * @param bool $cached     Whether to use the block cache for getting the block (faster, but may be inaccurate)
	 * @param bool $addToCache Whether to cache the block object created by this method call.
	 */
	public function getBlockAt(int $x, int $y, int $z, bool $cached = true, bool $addToCache = true) : Block{
		$relativeBlockHash = null;
		$chunkHash = World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);

		if($this->isInWorld($x, $y, $z)){
			$relativeBlockHash = World::chunkBlockHash($x, $y, $z);

			if($cached && isset($this->blockCache[$chunkHash][$relativeBlockHash])){
				return $this->blockCache[$chunkHash][$relativeBlockHash];
			}

			$chunk = $this->chunks[$chunkHash] ?? null;
			if($chunk !== null){
				$block = $this->blockStateRegistry->fromStateId($chunk->getBlockStateId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK));
			}else{
				$addToCache = false;
				$block = VanillaBlocks::AIR();
			}
		}else{
			$block = VanillaBlocks::AIR();
		}

		$block->position($this, $x, $y, $z);

		if($this->inDynamicStateRecalculation){
			//this call was generated by a parent getBlock() call calculating dynamic stateinfo
			//don't calculate dynamic state and don't add to block cache (since it won't have dynamic state calculated).
			//this ensures that it's impossible for dynamic state properties to recursively depend on each other.
			$addToCache = false;
		}else{
			$this->inDynamicStateRecalculation = true;
			$replacement = $block->readStateFromWorld();
			if($replacement !== $block){
				$replacement->position($this, $x, $y, $z);
				$block = $replacement;
			}
			$this->inDynamicStateRecalculation = false;
		}

		if($addToCache && $relativeBlockHash !== null){
			$replaced = !$cached && isset($this->blockCache[$chunkHash][$relativeBlockHash]);
			$this->blockCache[$chunkHash][$relativeBlockHash] = $block;

			if(!$replaced && ++$this->blockCacheSize >= self::BLOCK_CACHE_SIZE_CAP){
				$this->trimBlockCache();
			}
		}

		return $block;
	}

	/**
	 * Sets the block at the given Vector3 coordinates.
	 *
	 * @throws \InvalidArgumentException if the position is out of the world bounds
	 */
	public function setBlock(Vector3 $pos, Block $block, bool $update = true) : void{
		$this->setBlockAt((int) floor($pos->x), (int) floor($pos->y), (int) floor($pos->z), $block, $update);
	}

	/**
	 * Sets the block at the given coordinates.
	 *
	 * If $update is true, it'll get the neighbour blocks (6 sides) and update them, and also update local lighting.
	 * If you are doing big changes, you might want to set this to false, then update manually.
	 *
	 * @throws \InvalidArgumentException if the position is out of the world bounds
	 */
	public function setBlockAt(int $x, int $y, int $z, Block $block, bool $update = true) : void{
		if(!$this->isInWorld($x, $y, $z)){
			throw new \InvalidArgumentException("Pos x=$x,y=$y,z=$z is outside of the world bounds");
		}
		$chunkX = $x >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $z >> Chunk::COORD_BIT_SIZE;
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		//current expected behaviour is to try to load the terrain synchronously
		if(($chunk = $this->chunks[$chunkHash] ?? $this->loadChunk($chunkX, $chunkZ)) === null){
			throw new WorldException("Cannot set a block in un-generated terrain");
		}

		$stateId = $block->getStateId();
		if(!$this->blockStateRegistry->hasStateId($stateId)){
			throw new \LogicException("Block state ID not known to RuntimeBlockStateRegistry (probably not registered)");
		}
		if(!GlobalBlockStateHandlers::getSerializer()->isRegistered($block)){
			throw new \LogicException("Block not registered with GlobalBlockStateHandlers serializer");
		}

		$setBlockScope = $this->pulse->setBlock->start();

		if(isset($this->chunkLock[$chunkHash])){
			$this->unlockChunk($chunkX, $chunkZ, null);
		}

		$block = clone $block;
		$block->position($this, $x, $y, $z);
		$localX = $x & Chunk::COORD_MASK;
		$localY = $y & Chunk::COORD_MASK;
		$localZ = $z & Chunk::COORD_MASK;
		$sub = $chunk->getSubChunk($y >> Chunk::COORD_BIT_SIZE);
		$previousStateId = $sub->getBlockStateId($localX, $localY, $localZ);
		$secondaryChanged = false;
		if(($previousStateId >> Block::INTERNAL_STATE_DATA_BITS) !== $block->getTypeId()){
			$chunk->discardUnloadedTileNBTAt($x, $y, $z);
			$secondary = $sub->getBlockLayer1()?->get($localX, $localY, $localZ) ?? Block::EMPTY_STATE_ID;
			if($secondary !== Block::EMPTY_STATE_ID && ($liquid = $this->blockStateRegistry->fromStateId($secondary)) instanceof Liquid){
				$sub->clearSecondaryBlock($localX, $localY, $localZ);
				$secondaryChanged = true;
				if($stateId === Block::EMPTY_STATE_ID){
					$block = $liquid;
					$block->position($this, $x, $y, $z);
					$stateId = $secondary;
				}
			}
		}
		$chunk->setBlockStateId($localX, $y, $localZ, $stateId);
		$this->metadata?->onBlockChanged($chunkHash, $x, $y, $z, $previousStateId, $stateId);
		if(isset($this->randomTickSubChunks[$chunkHash], $this->randomTickBlocks[$stateId])){
			//growth and spread keep writing ticked states into subchunks already listed, so only add new ones
			$scan = $this->randomTickSubChunks[$chunkHash];
			$subChunkY = $y >> Chunk::COORD_BIT_SIZE;
			if(!in_array($subChunkY, $scan[1], true)){
				$scan[1][] = $subChunkY;
				sort($scan[1]);
				$this->randomTickSubChunks[$chunkHash] = $scan;
			}
		}
		$block->writeStateToWorld();

		$relativeBlockHash = World::chunkBlockHash($x, $y, $z);
		if(isset($this->blockCache[$chunkHash][$relativeBlockHash])){
			unset($this->blockCache[$chunkHash][$relativeBlockHash]);
			$this->blockCacheSize--;
		}
		//neighbours too, since their shapes may connect to this block
		$this->collisionRegion->invalidateBlock($x, $y, $z);

		$this->changedBlocks[$chunkHash][$relativeBlockHash] = $secondaryChanged || ($this->changedBlocks[$chunkHash][$relativeBlockHash] ?? false);

		foreach($this->chunkListeners[$chunkHash] ?? [] as $listener){
			$listener->onBlockChanged($x, $y, $z);
		}

		if($update){
			$this->queueLightChange($chunk, $x, $y, $z, $previousStateId, $stateId);
			$this->internalNotifyNeighbourBlockUpdate($x, $y, $z);
		}

		$this->pulse->setBlock->stop($setBlockScope);
	}

	public function dropItem(Vector3 $source, Item $item, ?Vector3 $motion = null, int $delay = 10) : ?ItemEntity{
		if($item->isNull()){
			return null;
		}

		$itemEntity = new ItemEntity(Location::fromObject($source, $this, Utils::getRandomFloat() * 360, 0), $item);

		$itemEntity->setPickupDelay($delay);
		$itemEntity->setMotion($motion ?? new Vector3(Utils::getRandomFloat() * 0.2 - 0.1, 0.2, Utils::getRandomFloat() * 0.2 - 0.1));
		$itemEntity->spawnToAll();

		return $itemEntity;
	}

	/**
	 * Drops XP orbs into the world for the specified amount, splitting the amount into several orbs if necessary.
	 *
	 * @return ExperienceOrb[] new orbs only, drops that merged into an existing orb aren't included
	 * @phpstan-return list<ExperienceOrb>
	 */
	public function dropExperience(Vector3 $pos, int $amount) : array{
		$orbs = [];

		foreach(ExperienceOrb::splitIntoOrbSizes($amount) as $split){
			$existing = $this->findOrbToMergeInto($pos, $split);
			if($existing !== null){
				$existing->absorbNewOrb();
				continue;
			}
			$orb = new ExperienceOrb(Location::fromObject($pos, $this, Utils::getRandomFloat() * 360, 0), $split);

			$orb->setMotion(new Vector3((Utils::getRandomFloat() * 0.2 - 0.1) * 2, Utils::getRandomFloat() * 0.4, (Utils::getRandomFloat() * 0.2 - 0.1) * 2));
			$orb->spawnToAll();

			$orbs[] = $orb;
		}

		return $orbs;
	}

	private function findOrbToMergeInto(Vector3 $pos, int $value) : ?ExperienceOrb{
		$group = mt_rand(0, ExperienceOrb::MERGE_GROUPS - 1);
		$radius = ExperienceOrb::getMergeRadius();
		foreach($this->getNearbyEntities(new AxisAlignedBB($pos->x - $radius, $pos->y - 0.5, $pos->z - $radius, $pos->x + $radius, $pos->y + 0.5, $pos->z + $radius)) as $entity){
			if(
				$entity instanceof ExperienceOrb &&
				!$entity->isFlaggedForDespawn() &&
				$entity->getXpValue() === $value &&
				$entity->getCount() < Limits::INT32_MAX &&
				$entity->getId() % ExperienceOrb::MERGE_GROUPS === $group
			){
				return $entity;
			}
		}
		return null;
	}

	/**
	 * Tries to break a block using a item, including Player time checks if available
	 * It'll try to lower the durability if Item is a tool, and set it to Air if broken.
	 *
	 * @param Item   &$item          reference parameter (if null, can break anything)
	 * @param Item[] &$returnedItems Items to be added to the target's inventory (or dropped, if the inventory is full)
	 * @phpstan-param-out Item $item
	 */
	public function useBreakOn(Vector3 $vector, ?Item &$item = null, ?Player $player = null, bool $createParticles = false, array &$returnedItems = []) : bool{
		$vector = $vector->floor();

		$chunkX = $vector->getFloorX() >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $vector->getFloorZ() >> Chunk::COORD_BIT_SIZE;
		if(!$this->isChunkLoaded($chunkX, $chunkZ) || $this->isChunkLocked($chunkX, $chunkZ)){
			return false;
		}

		$target = $this->getBlock($vector);
		$affectedBlocks = $target->getAffectedBlocks();

		if($item === null){
			$item = VanillaItems::AIR();
		}

		$drops = [];
		if($player === null || $player->hasFiniteResources()){
			$drops = array_merge(...array_map(fn(Block $block) => $block->getDrops($item), $affectedBlocks));
		}

		$xpDrop = 0;
		if($player !== null && $player->hasFiniteResources()){
			$xpDrop = array_sum(array_map(fn(Block $block) => $block->getXpDropForTool($item), $affectedBlocks));
		}

		if($player !== null){
			$ev = new BlockBreakEvent($player, $target, $item, $player->isCreative(), $drops, $xpDrop);

			if($target instanceof Air || ($player->isSurvival() && !$target->getBreakInfo()->isBreakable()) || $player->isSpectator()){
				$ev->cancel();
			}

			if($player->isAdventure(true) && !$ev->isCancelled()){
				$canBreak = false;
				$itemParser = LegacyStringToItemParser::getInstance();
				foreach($item->getCanDestroy() as $v){
					$entry = $itemParser->parse($v);
					if($entry->getBlock()->hasSameTypeId($target)){
						$canBreak = true;
						break;
					}
				}

				if(!$canBreak){
					$ev->cancel();
				}
			}

			$ev->call();
			if($ev->isCancelled()){
				return false;
			}

			$drops = $ev->getDrops();
			$xpDrop = $ev->getXpDropAmount();

		}elseif(!$target->getBreakInfo()->isBreakable()){
			return false;
		}

		$broken = false;
		foreach($affectedBlocks as $t){
			$broken = $this->destroyBlockInternal($t, $item, $player, $createParticles, $returnedItems) || $broken;
		}
		if(!$broken){
			//e.g. a piston arm whose base refused to break; the caller resyncs the client's prediction
			return false;
		}

		$item->onDestroyBlock($target, $returnedItems);

		if(count($drops) > 0){
			$dropPos = $vector->add(0.5, 0.5, 0.5);
			foreach($drops as $drop){
				if(!$drop->isNull()){
					$this->dropItem($dropPos, $drop);
				}
			}
		}

		if($xpDrop > 0){
			$this->dropExperience($vector->add(0.5, 0.5, 0.5), $xpDrop);
		}

		return true;
	}

	/**
	 * @param Item[] &$returnedItems
	 */
	private function destroyBlockInternal(Block $target, Item $item, ?Player $player, bool $createParticles, array &$returnedItems) : bool{
		if($createParticles){
			$this->addParticle($target->getPosition()->add(0.5, 0.5, 0.5), new BlockBreakParticle($target));
		}

		if(!$target->onBreak($item, $player, $returnedItems)){
			return false;
		}

		$tile = $this->getTile($target->getPosition());
		if($tile !== null){
			$tile->onBlockDestroyed();
		}
		return true;
	}

	/**
	 * Uses a item on a position and face, placing it or activating the block
	 *
	 * @param Player|null $player         default null
	 * @param bool        $playSound      Whether to play a block-place sound if the block was placed successfully.
	 * @param Item[]      &$returnedItems Items to be added to the target's inventory (or dropped if the inventory is full)
	 */
	public function useItemOn(Vector3 $vector, Item &$item, int $face, ?Vector3 $clickVector = null, ?Player $player = null, bool $playSound = false, array &$returnedItems = []) : bool{
		$blockClicked = $this->getBlock($vector);
		$blockReplace = $blockClicked->getSide($face);

		if($clickVector === null){
			$clickVector = new Vector3(0.0, 0.0, 0.0);
		}else{
			//comparisons send NaN to 0, which min() and max() would pass through
			$clickVector = new Vector3(
				min(1.0, $clickVector->x > 0.0 ? $clickVector->x : 0.0),
				min(1.0, $clickVector->y > 0.0 ? $clickVector->y : 0.0),
				min(1.0, $clickVector->z > 0.0 ? $clickVector->z : 0.0)
			);
		}

		if(!$this->isInWorld($blockReplace->getPosition()->x, $blockReplace->getPosition()->y, $blockReplace->getPosition()->z)){
			//TODO: build height limit messages for custom world heights and mcregion cap
			return false;
		}
		$chunkX = $blockReplace->getPosition()->getFloorX() >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $blockReplace->getPosition()->getFloorZ() >> Chunk::COORD_BIT_SIZE;
		if(!$this->isChunkLoaded($chunkX, $chunkZ) || $this->isChunkLocked($chunkX, $chunkZ)){
			return false;
		}

		if($blockClicked->getTypeId() === BlockTypeIds::AIR){
			return false;
		}

		if($player !== null){
			$ev = new PlayerInteractEvent($player, $item, $blockClicked, $clickVector, $face, PlayerInteractEvent::RIGHT_CLICK_BLOCK);
			if($player->isSneakPressed()){
				$ev->setUseItem(false);
				$ev->setUseBlock($item->isNull()); //opening doors is still possible when sneaking if using an empty hand
			}
			if($player->isSpectator()){
				$ev->cancel(); //set it to cancelled so plugins can bypass this
			}

			$ev->call();
			if(!$ev->isCancelled()){
				if($ev->useBlock() && $blockClicked->onInteract($item, $face, $clickVector, $player, $returnedItems)){
					return true;
				}

				if($ev->useItem()){
					$result = $item->onInteractBlock($player, $blockReplace, $blockClicked, $face, $clickVector, $returnedItems);
					if($result !== ItemUseResult::NONE){
						return $result === ItemUseResult::SUCCESS;
					}
				}
			}else{
				return false;
			}
		}elseif($blockClicked->onInteract($item, $face, $clickVector, $player, $returnedItems)){
			return true;
		}

		if($item->isNull() || !$item->canBePlaced()){
			return false;
		}

		//TODO: while passing Facing::UP mimics the vanilla behaviour with replaceable blocks, we should really pass
		//some other value like NULL and let place() deal with it. This will look like a bug to anyone who doesn't know
		//about the vanilla behaviour.
		$tx =
			$item->getPlacementTransaction($blockClicked, $blockClicked, Facing::UP, $clickVector, $player) ??
			$item->getPlacementTransaction($blockReplace, $blockClicked, $face, $clickVector, $player);
		if($tx === null){
			//no placement options available
			return false;
		}

		foreach($tx->getBlocks() as [$x, $y, $z, $block]){
			$block->position($this, $x, $y, $z);
			foreach($block->getCollisionBoxes() as $collisionBox){
				if(count($this->getCollidingEntities($collisionBox)) > 0){
					return false;  //Entity in block
				}
			}
		}

		if($player !== null){
			$ev = new BlockPlaceEvent($player, $tx, $blockClicked, $item);
			if($player->isSpectator()){
				$ev->cancel();
			}

			if($player->isAdventure(true) && !$ev->isCancelled()){
				$canPlace = false;
				$itemParser = LegacyStringToItemParser::getInstance();
				foreach($item->getCanPlaceOn() as $v){
					$entry = $itemParser->parse($v);
					if($entry->getBlock()->hasSameTypeId($blockClicked)){
						$canPlace = true;
						break;
					}
				}

				if(!$canPlace){
					$ev->cancel();
				}
			}

			$ev->call();
			if($ev->isCancelled()){
				return false;
			}
		}

		if(!$tx->apply()){
			return false;
		}
		$first = true;
		foreach($tx->getBlocks() as [$x, $y, $z, $_]){
			$tile = $this->getTileAt($x, $y, $z);
			if($tile !== null){
				//TODO: seal this up inside block placement
				$tile->copyDataFromItem($item);
			}

			$placed = $this->getBlockAt($x, $y, $z);
			$placed->onPostPlace();
			if($first && $playSound){
				$this->addSound($placed->getPosition(), new BlockPlaceSound($placed));
			}
			$first = false;
		}

		$item->pop();

		return true;
	}

	public function getEntity(int $entityId) : ?Entity{
		return $this->entities[$entityId] ?? null;
	}

	/**
	 * Returns a list of all the entities in this world, indexed by their entity runtime IDs
	 *
	 * @return Entity[]
	 * @phpstan-return array<int, Entity>
	 */
	public function getEntities() : array{
		return $this->entities;
	}

	/**
	 * Returns all collidable entities whose bounding boxes intersect the given bounding box.
	 * If an entity is given, it will be excluded from the result.
	 * If a non-collidable entity is given, the result will be empty.
	 *
	 * This function is the same as {@link World::getNearbyEntities()}, but with additional collidability filters.
	 *
	 * @return Entity[]
	 * @phpstan-return array<int, Entity>
	 */
	public function getCollidingEntities(AxisAlignedBB $bb, ?Entity $entity = null) : array{
		$nearby = [];

		foreach($this->getNearbyEntities($bb, $entity) as $ent){
			if($ent->canBeCollidedWith() && ($entity === null || $entity->canCollideWith($ent))){
				$nearby[] = $ent;
			}
		}

		return $nearby;
	}

	/**
	 * Returns all entities whose bounding boxes intersect the given bounding box, excluding the given entity.
	 *
	 * @return Entity[]
	 * @phpstan-return array<int, Entity>
	 */
	public function getNearbyEntities(AxisAlignedBB $bb, ?Entity $entity = null) : array{
		return $this->findNearbyEntities($bb, $entity, false);
	}

	/**
	 * @internal
	 * @return Entity[]
	 */
	public function getPlayerTouchEntities(AxisAlignedBB $bb, Player $player) : array{
		return $this->findNearbyEntities($bb, $player, true);
	}

	private static function needsPlayerTouch(Entity $entity) : bool{
		// Players already tick and only subclasses overriding the empty callback react to touch.
		static $overrides = [];
		return !$entity instanceof Player || ($overrides[$entity::class] ??= (new \ReflectionMethod($entity, "onCollideWithPlayer"))->getDeclaringClass()->getName() !== Entity::class);
	}

	/** @return Entity[] */
	private function findNearbyEntities(AxisAlignedBB $bb, ?Entity $entity, bool $playerTouch) : array{
		$nearby = [];

		$minX = ((int) floor($bb->minX - 2)) >> Chunk::COORD_BIT_SIZE;
		$maxX = ((int) floor($bb->maxX + 2)) >> Chunk::COORD_BIT_SIZE;
		$minZ = ((int) floor($bb->minZ - 2)) >> Chunk::COORD_BIT_SIZE;
		$maxZ = ((int) floor($bb->maxZ + 2)) >> Chunk::COORD_BIT_SIZE;

		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				$chunkEntities = $this->getChunkEntities($x, $z);
				if($playerTouch && $chunkEntities !== []){
					// Cache membership only. Spatial reads the current boxes on every query.
					$chunkEntities = $this->playerTouchCandidates[self::chunkHash($x, $z)] ??= array_filter($chunkEntities, self::needsPlayerTouch(...));
				}
				if(count($chunkEntities) !== 0){
					array_push($nearby, ...Spatial::overlapping($chunkEntities, $bb, $entity));
				}
			}
		}

		return $nearby;
	}

	/**
	 * Returns the closest Entity to the specified position, within the given radius.
	 *
	 * @param string $entityType  Class of entity to use for instanceof
	 * @param bool   $includeDead Whether to include entitites which are dead
	 * @phpstan-template TEntity of Entity
	 * @phpstan-param class-string<TEntity> $entityType
	 *
	 * @return Entity|null an entity of type $entityType, or null if not found
	 * @phpstan-return TEntity
	 */
	public function getNearestEntity(Vector3 $pos, float $maxDistance, string $entityType = Entity::class, bool $includeDead = false) : ?Entity{
		assert(is_a($entityType, Entity::class, true));

		$minX = ((int) floor($pos->x - $maxDistance)) >> Chunk::COORD_BIT_SIZE;
		$maxX = ((int) floor($pos->x + $maxDistance)) >> Chunk::COORD_BIT_SIZE;
		$minZ = ((int) floor($pos->z - $maxDistance)) >> Chunk::COORD_BIT_SIZE;
		$maxZ = ((int) floor($pos->z + $maxDistance)) >> Chunk::COORD_BIT_SIZE;

		$currentTargetDistSq = $maxDistance ** 2;

		/**
		 * @var Entity|null $currentTarget
		 * @phpstan-var TEntity|null $currentTarget
		 */
		$currentTarget = null;

		for($x = $minX; $x <= $maxX; ++$x){
			for($z = $minZ; $z <= $maxZ; ++$z){
				foreach($this->getChunkEntities($x, $z) as $entity){
					if(!($entity instanceof $entityType) || $entity->isFlaggedForDespawn() || (!$includeDead && !$entity->isAlive())){
						continue;
					}
					$distSq = $entity->getPosition()->distanceSquared($pos);
					if($distSq < $currentTargetDistSq){
						$currentTargetDistSq = $distSq;
						$currentTarget = $entity;
					}
				}
			}
		}

		return $currentTarget;
	}

	/**
	 * Returns a list of the players in this world
	 *
	 * @return Player[] entity runtime ID => Player
	 * @phpstan-return array<int, Player>
	 */
	public function getPlayers() : array{
		return $this->players;
	}

	/**
	 * Returns the Tile in a position, or null if not found.
	 *
	 * Note: This method wraps getTileAt(). If you're guaranteed to be passing integers, and you're using this method
	 * in performance-sensitive code, consider using getTileAt() instead of this method for better performance.
	 */
	public function getTile(Vector3 $pos) : ?Tile{
		return $this->getTileAt((int) floor($pos->x), (int) floor($pos->y), (int) floor($pos->z));
	}

	/**
	 * Returns the tile at the specified x,y,z coordinates, or null if it does not exist.
	 */
	public function getTileAt(int $x, int $y, int $z) : ?Tile{
		return ($chunk = $this->loadChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)) !== null ? $chunk->getTile($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK) : null;
	}

	public function getBiomeId(int $x, int $y, int $z) : int{
		if(($chunk = $this->loadChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)) !== null){
			return $chunk->getBiomeId($x & Chunk::COORD_MASK, max($this->minY, min($y, $this->maxY - 1)), $z & Chunk::COORD_MASK);
		}
		return BiomeIds::OCEAN; //TODO: this should probably throw instead (terrain not generated yet)
	}

	public function getBiome(int $x, int $y, int $z) : Biome{
		return BiomeRegistry::getInstance()->getBiome($this->getBiomeId($x, $y, $z));
	}

	public function setBiomeId(int $x, int $y, int $z, int $biomeId) : void{
		if($y < $this->minY || $y >= $this->maxY){
			throw new \InvalidArgumentException("Y coordinate $y is outside of the world bounds");
		}
		$chunkX = $x >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $z >> Chunk::COORD_BIT_SIZE;
		$this->unlockChunk($chunkX, $chunkZ, null);
		if(($chunk = $this->loadChunk($chunkX, $chunkZ)) !== null){
			$chunk->setBiomeId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK, $biomeId);
		}else{
			//if we allowed this, the modifications would be lost when the chunk is created
			throw new WorldException("Cannot set biome in a non-generated chunk");
		}
	}

	/**
	 * @return Chunk[] chunkHash => Chunk
	 * @phpstan-return array<ChunkPosHash, Chunk>
	 */
	public function getLoadedChunks() : array{
		return $this->chunks;
	}

	public function getChunk(int $chunkX, int $chunkZ) : ?Chunk{
		return $this->chunks[World::chunkHash($chunkX, $chunkZ)] ?? null;
	}

	/**
	 * @return Entity[] entity runtime ID => Entity
	 * @phpstan-return array<int, Entity>
	 */
	public function getChunkEntities(int $chunkX, int $chunkZ) : array{
		return $this->entitiesByChunk[World::chunkHash($chunkX, $chunkZ)] ?? [];
	}

	/**
	 * Returns the chunk containing the given Vector3 position.
	 */
	public function getOrLoadChunkAtPosition(Vector3 $pos) : ?Chunk{
		return $this->loadChunk($pos->getFloorX() >> Chunk::COORD_BIT_SIZE, $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE);
	}

	/**
	 * Returns the chunks adjacent to the specified chunk.
	 *
	 * @return Chunk[]|null[] chunkHash => Chunk|null
	 * @phpstan-return array<ChunkPosHash, Chunk|null>
	 */
	public function getAdjacentChunks(int $x, int $z) : array{
		$result = [];
		for($xx = -1; $xx <= 1; ++$xx){
			for($zz = -1; $zz <= 1; ++$zz){
				if($xx === 0 && $zz === 0){
					continue; //center chunk
				}
				$result[World::chunkHash($xx, $zz)] = $this->loadChunk($x + $xx, $z + $zz);
			}
		}

		return $result;
	}

	/**
	 * Flags a chunk as locked, usually for async modification.
	 *
	 * This is an **advisory lock**. This means that the lock does **not** prevent the chunk from being modified on the
	 * main thread, such as by setBlock() or setBiomeId(). However, you can use it to detect when such modifications
	 * have taken place - unlockChunk() with the same lockID will fail and return false if this happens.
	 *
	 * This is used internally by the generation system to ensure that two PopulationTasks don't try to modify the same
	 * chunk at the same time. Generation will respect these locks and won't try to do generation of chunks over which
	 * a lock is held.
	 *
	 * WARNING: Be sure to release all locks once you're done with them, or you WILL have problems with terrain not
	 * being generated.
	 */
	public function lockChunk(int $chunkX, int $chunkZ, ChunkLockId $lockId) : void{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->chunkLock[$chunkHash])){
			throw new \InvalidArgumentException("Chunk $chunkX $chunkZ is already locked");
		}
		$this->chunkLock[$chunkHash] = $lockId;
		$this->markTickingChunkForRecheck($chunkX, $chunkZ);
	}

	/**
	 * Unlocks a chunk previously locked by lockChunk().
	 *
	 * You must provide the same lockID as provided to lockChunk().
	 * If a null lockID is given, any existing lock will be removed from the chunk, regardless of who owns it.
	 *
	 * Returns true if unlocking was successful, false otherwise.
	 */
	public function unlockChunk(int $chunkX, int $chunkZ, ?ChunkLockId $lockId) : bool{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->chunkLock[$chunkHash]) && ($lockId === null || $this->chunkLock[$chunkHash] === $lockId)){
			unset($this->chunkLock[$chunkHash]);
			$this->markTickingChunkForRecheck($chunkX, $chunkZ);
			return true;
		}
		return false;
	}

	/**
	 * Returns whether anyone currently has a lock on the chunk at the given coordinates.
	 * You should check this to make sure that population tasks aren't currently modifying chunks that you want to use
	 * in async tasks.
	 */
	public function isChunkLocked(int $chunkX, int $chunkZ) : bool{
		return isset($this->chunkLock[World::chunkHash($chunkX, $chunkZ)]);
	}

	public function setChunk(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		foreach($chunk->getSubChunks() as $subChunk){
			foreach($subChunk->getBlockLayers() as $blockLayer){
				foreach($blockLayer->getPalette() as $blockStateId){
					if(!$this->blockStateRegistry->hasStateId($blockStateId)){
						throw new \InvalidArgumentException("Provided chunk contains unknown/unregistered blocks (found unknown state ID $blockStateId)");
					}
				}
			}
		}

		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		$oldChunk = $this->loadChunk($chunkX, $chunkZ);
		$this->unlockChunk($chunkX, $chunkZ, null);
		if($oldChunk !== null && $oldChunk !== $chunk){
			$chunk->retainUnloadedTilesFrom($oldChunk, $chunkX, $chunkZ);
			$deletedTiles = 0;
			$transferredTiles = 0;
			foreach($oldChunk->getTiles() as $oldTile){
				$tilePosition = $oldTile->getPosition();
				$localX = $tilePosition->getFloorX() & Chunk::COORD_MASK;
				$localY = $tilePosition->getFloorY();
				$localZ = $tilePosition->getFloorZ() & Chunk::COORD_MASK;

				$newBlock = $this->blockStateRegistry->fromStateId($chunk->getBlockStateId($localX, $localY, $localZ));
				$expectedTileClass = $newBlock->getIdInfo()->getTileClass();
				if(
					$expectedTileClass === null || //new block doesn't expect a tile
					!($oldTile instanceof $expectedTileClass) || //new block expects a different tile
					(($newTile = $chunk->getTile($localX, $localY, $localZ)) !== null && $newTile !== $oldTile) //new chunk already has a different tile
				){
					$oldTile->close();
					$deletedTiles++;
				}else{
					$transferredTiles++;
					$chunk->addTile($oldTile);
					$oldChunk->removeTile($oldTile);
				}
			}
			if($deletedTiles > 0 || $transferredTiles > 0){
				$this->logger->debug("Replacement of chunk $chunkX $chunkZ caused deletion of $deletedTiles obsolete/conflicted tiles, and transfer of $transferredTiles");
			}
			$this->metadata?->onChunkReplaced($chunkHash, $oldChunk, $chunk);
		}

		$this->chunks[$chunkHash] = $chunk;
		unset($this->knownUngeneratedChunks[$chunkHash], $this->savedChunkStates[$chunkHash]);

		$this->blockCacheSize -= count($this->blockCache[$chunkHash] ?? []);
		unset($this->blockCache[$chunkHash]);
		$this->collisionRegion->invalidateChunk($chunkX, $chunkZ);
		unset($this->changedBlocks[$chunkHash]);
		$chunk->setTerrainDirty();
		$this->markTickingChunkForRecheck($chunkX, $chunkZ); //this replacement chunk may not meet the conditions for ticking

		if(!$this->isChunkInUse($chunkX, $chunkZ)){
			$this->unloadChunkRequest($chunkX, $chunkZ);
		}

		if($oldChunk === null){
			if(ChunkLoadEvent::hasHandlers()){
				(new ChunkLoadEvent($this, $chunkX, $chunkZ, $chunk, true))->call();
			}

			foreach($this->getChunkListeners($chunkX, $chunkZ) as $listener){
				$listener->onChunkLoaded($chunkX, $chunkZ, $chunk);
			}
			$this->releaseDeferredBlockUpdates($chunkHash);
		}else{
			foreach($this->getChunkListeners($chunkX, $chunkZ) as $listener){
				$listener->onChunkChanged($chunkX, $chunkZ, $chunk);
			}
		}

		for($cX = -1; $cX <= 1; ++$cX){
			for($cZ = -1; $cZ <= 1; ++$cZ){
				foreach($this->getChunkEntities($chunkX + $cX, $chunkZ + $cZ) as $entity){
					$entity->onNearbyBlockChange();
				}
			}
		}
	}

	/**
	 * Gets the highest block Y value at a specific $x and $z
	 *
	 * @return int|null 0-255, or null if the column is empty
	 * @throws WorldException if the terrain is not generated
	 */
	public function getHighestBlockAt(int $x, int $z) : ?int{
		if(($chunk = $this->loadChunk($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)) !== null){
			return $chunk->getHighestBlockAt($x & Chunk::COORD_MASK, $z & Chunk::COORD_MASK);
		}
		throw new WorldException("Cannot get highest block in an ungenerated chunk");
	}

	/**
	 * Returns whether the given position is in a loaded area of terrain.
	 */
	public function isInLoadedTerrain(Vector3 $pos) : bool{
		return $this->isChunkLoaded($pos->getFloorX() >> Chunk::COORD_BIT_SIZE, $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE);
	}

	public function isChunkLoaded(int $x, int $z) : bool{
		return isset($this->chunks[World::chunkHash($x, $z)]);
	}

	public function isChunkGenerated(int $x, int $z) : bool{
		return $this->loadChunk($x, $z) !== null;
	}

	public function isChunkPopulated(int $x, int $z) : bool{
		$chunk = $this->loadChunk($x, $z);
		return $chunk !== null && $chunk->isPopulated();
	}

	/**
	 * Returns a Position pointing to the spawn
	 */
	public function getSpawnLocation() : Position{
		return Position::fromObject($this->provider->getWorldData()->getSpawn(), $this);
	}

	/**
	 * Sets the world spawn location
	 */
	public function setSpawnLocation(Vector3 $pos) : void{
		Utils::checkBlockPositionFitsInt32($pos);
		$previousSpawn = $this->getSpawnLocation();
		$this->provider->getWorldData()->setSpawn($pos);
		(new SpawnChangeEvent($this, $previousSpawn))->call();

		$location = Position::fromObject($pos, $this);
		foreach($this->players as $player){
			$player->getNetworkSession()->syncWorldSpawnPoint($location);
		}
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function addEntity(Entity $entity) : void{
		if($entity->isClosed()){
			throw new \InvalidArgumentException("Attempted to add a garbage closed Entity to world");
		}
		if($entity->getWorld() !== $this){
			throw new \InvalidArgumentException("Invalid Entity world");
		}
		if(array_key_exists($entity->getId(), $this->entities)){
			if($this->entities[$entity->getId()] === $entity){
				throw new \InvalidArgumentException("Entity " . $entity->getId() . " has already been added to this world");
			}else{
				throw new AssumptionFailedError("Found two different entities sharing entity ID " . $entity->getId());
			}
		}
		if(!EntityFactory::getInstance()->isRegistered($entity::class) && !$entity instanceof NeverSavedWithChunkEntity){
			//canSaveWithChunk is mutable, so that means it could be toggled after adding the entity and cause a crash
			//later on. Better we just force all entities to have a save ID, even if it might not be needed.
			throw new \LogicException("Entity " . $entity::class . " is not registered for a save ID in EntityFactory");
		}
		$pos = $entity->getPosition()->asVector3();
		$chunkHash = World::chunkHash($pos->getFloorX() >> Chunk::COORD_BIT_SIZE, $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE);
		$this->entitiesByChunk[$chunkHash][$entity->getId()] = $entity;
		unset($this->playerTouchCandidates[$chunkHash]);
		if($entity instanceof FallingBlock){
			$this->fallingBlockCounts[$chunkHash] = ($this->fallingBlockCounts[$chunkHash] ?? 0) + 1;
			if($this->fallingStarts !== null){
				$column = (($pos->getFloorX() & Chunk::COORD_MASK) << Chunk::COORD_BIT_SIZE) | ($pos->getFloorZ() & Chunk::COORD_MASK);
				$this->fallingStarts[$chunkHash][0][$entity->getId()] = true;
				//rounded up, so a block stacked above one loaded mid-fall can't overlap it
				$this->fallingStarts[$chunkHash][1][$column] = max($this->fallingStarts[$chunkHash][1][$column] ?? $this->minY - 1, (int) ceil($pos->y));
			}
		}
		$this->entityLastKnownPositions[$entity->getId()] = $pos;

		if($entity instanceof Player){
			$this->players[$entity->getId()] = $entity;
		}
		$this->entities[$entity->getId()] = $entity;
	}

	/**
	 * Removes the entity from the world index
	 *
	 * @throws \InvalidArgumentException
	 */
	public function removeEntity(Entity $entity) : void{
		if($entity->getWorld() !== $this){
			throw new \InvalidArgumentException("Invalid Entity world");
		}
		if(!array_key_exists($entity->getId(), $this->entities)){
			throw new \InvalidArgumentException("Entity is not tracked by this world (possibly already removed?)");
		}
		$pos = $this->entityLastKnownPositions[$entity->getId()];
		$chunkHash = World::chunkHash($pos->getFloorX() >> Chunk::COORD_BIT_SIZE, $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE);
		if(isset($this->entitiesByChunk[$chunkHash][$entity->getId()])){
			unset($this->playerTouchCandidates[$chunkHash]);
			if(count($this->entitiesByChunk[$chunkHash]) === 1){
				unset($this->entitiesByChunk[$chunkHash]);
			}else{
				unset($this->entitiesByChunk[$chunkHash][$entity->getId()]);
			}
			if($entity instanceof FallingBlock){
				$this->forgetFallingBlock($chunkHash, $entity);
			}
		}
		unset($this->entityLastKnownPositions[$entity->getId()]);

		if($entity instanceof Player){
			unset($this->players[$entity->getId()]);
			$this->checkSleep();
		}

		unset($this->entities[$entity->getId()]);
		unset($this->updateEntities[$entity->getId()]);
	}

	/**
	 * @internal
	 */
	public function onEntityMoved(Entity $entity) : void{
		if(!array_key_exists($entity->getId(), $this->entityLastKnownPositions)){
			//this can happen if the entity was teleported before addEntity() was called
			return;
		}
		$oldPosition = $this->entityLastKnownPositions[$entity->getId()];
		$newPosition = $entity->getPosition();
		if($this->fallingStarts !== null && $entity instanceof FallingBlock){
			//its recorded start no longer says where it is
			unset($this->fallingStarts[World::chunkHash($oldPosition->getFloorX() >> Chunk::COORD_BIT_SIZE, $oldPosition->getFloorZ() >> Chunk::COORD_BIT_SIZE)][0][$entity->getId()]);
		}

		$oldChunkX = $oldPosition->getFloorX() >> Chunk::COORD_BIT_SIZE;
		$oldChunkZ = $oldPosition->getFloorZ() >> Chunk::COORD_BIT_SIZE;
		$newChunkX = $newPosition->getFloorX() >> Chunk::COORD_BIT_SIZE;
		$newChunkZ = $newPosition->getFloorZ() >> Chunk::COORD_BIT_SIZE;

		if($oldChunkX !== $newChunkX || $oldChunkZ !== $newChunkZ){
			if(!($entity instanceof Player) && !isset($this->chunks[World::chunkHash($newChunkX, $newChunkZ)])){
				//otherwise it falls through unloaded terrain
				if($this->loadChunk($newChunkX, $newChunkZ) !== null){
					$this->unloadChunkRequest($newChunkX, $newChunkZ);
				}
			}
			$oldChunkHash = World::chunkHash($oldChunkX, $oldChunkZ);
			$fallingBlock = $entity instanceof FallingBlock;
			if(isset($this->entitiesByChunk[$oldChunkHash][$entity->getId()])){
				unset($this->playerTouchCandidates[$oldChunkHash]);
				if(count($this->entitiesByChunk[$oldChunkHash]) === 1){
					unset($this->entitiesByChunk[$oldChunkHash]);
				}else{
					unset($this->entitiesByChunk[$oldChunkHash][$entity->getId()]);
				}
				if($fallingBlock){
					$this->forgetFallingBlock($oldChunkHash, $entity);
				}
			}

			$newViewers = $this->getViewersForPosition($newPosition);
			foreach($entity->getViewers() as $player){
				if(!isset($newViewers[spl_object_id($player)])){
					$entity->despawnFrom($player);
				}else{
					unset($newViewers[spl_object_id($player)]);
				}
			}
			foreach($newViewers as $player){
				$entity->spawnTo($player);
			}

			$newChunkHash = World::chunkHash($newChunkX, $newChunkZ);
			$this->entitiesByChunk[$newChunkHash][$entity->getId()] = $entity;
			unset($this->playerTouchCandidates[$newChunkHash]);
			if($fallingBlock){
				$this->fallingBlockCounts[$newChunkHash] = ($this->fallingBlockCounts[$newChunkHash] ?? 0) + 1;
			}
		}
		$this->entityLastKnownPositions[$entity->getId()] = $newPosition->asVector3();
	}

	/**
	 * Places a tile that isn't in a world yet at the given position.
	 *
	 * @internal Tiles are bound with blocks, and their creation is automatic. They should not be directly added.
	 * @throws \InvalidArgumentException
	 */
	public function addTile(Tile $tile, Vector3 $pos) : void{
		if($tile->isClosed()){
			throw new \InvalidArgumentException("Attempted to add a garbage closed Tile to world");
		}
		if($tile->isAttached()){
			throw new \InvalidArgumentException("Tile is already in a world");
		}
		$x = $pos->getFloorX();
		$y = $pos->getFloorY();
		$z = $pos->getFloorZ();
		if(!$this->isInWorld($x, $y, $z)){
			throw new \InvalidArgumentException("Tile position is outside the world bounds");
		}
		if(!TileFactory::getInstance()->isRegistered($tile::class)){
			throw new \LogicException("Tile " . $tile::class . " is not registered for a save ID in TileFactory");
		}

		$chunkX = $x >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $z >> Chunk::COORD_BIT_SIZE;
		$chunk = $this->chunks[World::chunkHash($chunkX, $chunkZ)] ?? throw new \InvalidArgumentException("Attempted to create tile " . get_class($tile) . " in unloaded chunk $chunkX $chunkZ");

		$tile->attach(new Position($x, $y, $z, $this));
		try{
			$chunk->addTile($tile);
		}catch(\InvalidArgumentException $e){
			$tile->detach();
			throw $e;
		}

		//delegate tile ticking to the corresponding block
		$this->scheduleDelayedBlockUpdate(new Vector3($x, $y, $z), 1);
	}

	/**
	 * Takes a tile out of the world without closing it, so it can be added again elsewhere.
	 *
	 * @internal Tiles are bound with blocks, and their removal is automatic. They should not be directly removed.
	 * @throws \InvalidArgumentException
	 */
	public function removeTile(Tile $tile) : void{
		$pos = $tile->getPosition();
		if(!$pos->isValid() || $pos->getWorld() !== $this){
			throw new \InvalidArgumentException("Invalid Tile world");
		}

		$chunkX = $pos->getFloorX() >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $pos->getFloorZ() >> Chunk::COORD_BIT_SIZE;

		if(isset($this->chunks[$hash = World::chunkHash($chunkX, $chunkZ)])){
			$this->chunks[$hash]->removeTile($tile);
		}
		$tile->detach();
		foreach($this->getChunkListeners($chunkX, $chunkZ) as $listener){
			$listener->onBlockChanged($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ());
		}
	}

	private function isChunkPinnedByViewers(int $chunkHash) : bool{
		if(!isset($this->playerChunkListeners[$chunkHash])){
			return false;
		}
		//viewers keep released chunks, so block changes must be broadcast before the chunk goes
		if(!$this->autoSave || isset($this->changedBlocks[$chunkHash])){
			return true;
		}
		foreach($this->entitiesByChunk[$chunkHash] ?? [] as $entity){
			if(!($entity instanceof Player) && !$entity->canSaveWithChunk() && !$entity->isFlaggedForDespawn()){
				return true;
			}
		}
		return false;
	}

	public function isChunkInUse(int $x, int $z) : bool{
		return isset($this->chunkLoaders[$index = World::chunkHash($x, $z)]) && count($this->chunkLoaders[$index]) > 0;
	}

	/**
	 * Attempts to load a chunk from the world provider (if not already loaded). If the chunk is already loaded, it is
	 * returned directly.
	 *
	 * @return Chunk|null the requested chunk, or null on failure.
	 */
	public function loadChunk(int $x, int $z) : ?Chunk{
		if(isset($this->chunks[$chunkHash = World::chunkHash($x, $z)])){
			return $this->chunks[$chunkHash];
		}
		if(isset($this->knownUngeneratedChunks[$chunkHash])){
			return null;
		}

		$syncChunkLoadScope = $this->pulse->syncChunkLoad->start();

		$this->cancelUnloadChunkRequest($x, $z);

		$syncChunkLoadDataScope = $this->pulse->syncChunkLoadData->start();

		$loadedChunkData = null;

		try{
			$provider = $this->provider;
			$loadedChunkData = $provider::class === LevelDB::class || $provider instanceof ZigriteDB ?
				$provider->loadChunkWithNeighbors($x, $z, $this->getChunk(...)) :
				$provider->loadChunk($x, $z);
		}catch(CorruptedChunkException $e){
			$this->logger->critical("Failed to load chunk x=$x z=$z: " . $e->getMessage());
			if($this->provider instanceof MetadataWorldProvider){
				$this->corruptedChunks[$chunkHash] = true;
			}
		}

		$this->pulse->syncChunkLoadData->stop($syncChunkLoadDataScope);

		if($loadedChunkData === null){
			$this->pulse->syncChunkLoad->stop($syncChunkLoadScope);
			$this->knownUngeneratedChunks[$chunkHash] = true;
			return null;
		}

		$chunkData = $loadedChunkData->getData();
		$chunk = new Chunk($chunkData->getSubChunks(), $chunkData->isPopulated());
		if(!$loadedChunkData->isUpgraded()){
			$chunk->clearTerrainDirtyFlags();
			$this->savedChunkStates[$chunkHash] = self::chunkSaveState($chunkData->isPopulated(), $chunkData->getEntityNBT(), $chunkData->getTileNBT());
		}else{
			$this->logger->debug("Chunk $x $z has been upgraded, will be saved at the next autosave opportunity");
		}
		$this->chunks[$chunkHash] = $chunk;
		if(($metadataRecord = $chunkData->getMetadata()) !== null && $this->provider instanceof MetadataWorldProvider){
			$this->getMetadata()->onChunkLoaded($chunkHash, $metadataRecord);
		}

		$this->blockCacheSize -= count($this->blockCache[$chunkHash] ?? []);
		unset($this->blockCache[$chunkHash]);
		$this->collisionRegion->invalidateChunk($x, $z);

		try{
			$this->initChunk($x, $z, $chunkData, $chunk);
			if(($this->chunks[$chunkHash] ?? null) === $chunk && ChunkLoadEvent::hasHandlers()){
				(new ChunkLoadEvent($this, $x, $z, $chunk, false))->call();
			}
			if(($this->chunks[$chunkHash] ?? null) !== $chunk){
				return $this->chunks[$chunkHash] ?? null;
			}
			if(!$this->isChunkInUse($x, $z)){
				$this->logger->debug("Newly loaded chunk $x $z has no loaders registered, will be unloaded at next available opportunity");
				$this->unloadChunkRequest($x, $z);
			}
			foreach($this->getChunkListeners($x, $z) as $listener){
				$listener->onChunkLoaded($x, $z, $chunk);
				if(($this->chunks[$chunkHash] ?? null) !== $chunk){
					return $this->chunks[$chunkHash] ?? null;
				}
			}
			$this->markTickingChunkForRecheck($x, $z);
			$this->releaseDeferredBlockUpdates($chunkHash);
			return $this->chunks[$chunkHash] ?? null;
		}finally{
			$this->pulse->syncChunkLoad->stop($syncChunkLoadScope);
		}
	}

	private function initChunk(int $chunkX, int $chunkZ, ChunkData $chunkData, Chunk $chunk) : void{
		$logger = new \quark\log\SourceLogger($this->logger, "Loading chunk $chunkX $chunkZ");

		if(count($chunkData->getEntityNBT()) !== 0){
			$syncChunkLoadEntitiesScope = $this->pulse->syncChunkLoadEntities->start();
			$entityFactory = EntityFactory::getInstance();

			$deletedEntities = [];
			foreach($chunkData->getEntityNBT() as $k => $nbt){
				try{
					$entity = $entityFactory->createFromData($this, $nbt);
				}catch(SavedDataLoadingException $e){
					$logger->error("Bad entity data at list position $k: " . $e->getMessage());
					$logger->logException($e);
					continue;
				}
				if($entity === null){
					$saveIdTag = $nbt->getTag("identifier") ?? $nbt->getTag("id");
					$saveId = "<unknown>";
					if($saveIdTag instanceof StringTag){
						$saveId = $saveIdTag->getValue();
					}elseif($saveIdTag instanceof IntTag){ //legacy MCPE format
						$saveId = "legacy(" . $saveIdTag->getValue() . ")";
					}
					$deletedEntities[$saveId] = ($deletedEntities[$saveId] ?? 0) + 1;
				}
				//TODO: we can't prevent entities getting added to unloaded chunks if they were saved in the wrong place
				//here, because entities currently add themselves to the world
			}

			foreach(Utils::promoteKeys($deletedEntities) as $saveId => $count){
				$logger->warning("Deleted unknown entity type $saveId x$count");
			}
			$this->pulse->syncChunkLoadEntities->stop($syncChunkLoadEntitiesScope);
		}

		if(count($chunkData->getTileNBT()) !== 0){
			$syncChunkLoadTileEntitiesScope = $this->pulse->syncChunkLoadTileEntities->start();
			$tileFactory = TileFactory::getInstance();

			$unloadedTiles = [];
			foreach($chunkData->getTileNBT() as $k => $nbt){
				try{
					$tilePosition = new Vector3($nbt->getInt(Tile::TAG_X), $nbt->getInt(Tile::TAG_Y), $nbt->getInt(Tile::TAG_Z));
					$x = $tilePosition->getFloorX();
					$y = $tilePosition->getFloorY();
					$z = $tilePosition->getFloorZ();
					if(($x >> Chunk::COORD_BIT_SIZE) !== $chunkX || ($z >> Chunk::COORD_BIT_SIZE) !== $chunkZ || !$this->isInWorld($x, $y, $z)){
						$logger->error("Ignoring tile outside its saved chunk or world bounds at x=$x,y=$y,z=$z");
						$chunk->retainUnloadedTileNBT($nbt);
						continue;
					}
					if($chunk->getTile($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK) !== null){
						$logger->error("Cannot add tile at x=$x,y=$y,z=$z: Another tile is already at that position");
						continue;
					}
					$tile = $tileFactory->createFromData($nbt);
				}catch(SavedDataLoadingException|NbtException $e){
					$logger->error("Bad tile entity data at list position $k: " . $e->getMessage());
					$logger->logException($e);
					$chunk->retainUnloadedTileNBT($nbt);
					continue;
				}
				if($tile === null){
					$saveId = $nbt->getString("id", "<unknown>");
					$unloadedTiles[$saveId] = ($unloadedTiles[$saveId] ?? 0) + 1;
					$chunk->retainUnloadedTileNBT($nbt);
					continue;
				}

				$expectedStateId = $chunk->getBlockStateId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK);
				$tileClass = $this->blockStateRegistry->fromStateId($expectedStateId)->getIdInfo()->getTileClass();
				if($tileClass === null || !$tile instanceof $tileClass){
					$logger->error("Ignoring mismatched tile at x=$x,y=$y,z=$z");
					$chunk->retainUnloadedTileNBT($nbt);
					continue;
				}

				$tile->retainOriginalNBT($nbt);
				$this->addTile($tile, $tilePosition);
				$actualStateId = $this->getBlockAt($x, $y, $z, false)->getStateId();
				if($expectedStateId !== $actualStateId){
					//state ID was updated by readStateFromWorld - typically because the block pulled some data from the tile
					//make sure this is synced to the chunk
					//TODO: in the future we should pull tile reading logic out of readStateFromWorld() and do it only
					//when the tile is loaded - this would be cleaner and faster
					$chunk->setBlockStateId($x & Chunk::COORD_MASK, $y, $z & Chunk::COORD_MASK, $actualStateId);
					$this->collisionRegion->invalidateBlock($x, $y, $z);
					$this->logger->debug("Tile " . $tile::class . " at x=$tilePosition->x,y=$tilePosition->y,z=$tilePosition->z updated block state ID from $expectedStateId to $actualStateId");
				}
			}

			foreach(Utils::promoteKeys($unloadedTiles) as $saveId => $count){
				$logger->warning("Retained unknown tile entity type $saveId x$count on disk");
			}

			$this->pulse->syncChunkLoadTileEntities->stop($syncChunkLoadTileEntitiesScope);
		}
	}

	private function queueUnloadChunk(int $x, int $z, float $delay) : void{
		$this->unloadQueue[World::chunkHash($x, $z)] = microtime(true) + $delay;
	}

	public function unloadChunkRequest(int $x, int $z, bool $safe = true, float $delay = self::CHUNK_UNLOAD_DELAY) : bool{
		if(($safe && $this->isChunkInUse($x, $z)) || $this->isSpawnChunk($x, $z)){
			return false;
		}

		$this->queueUnloadChunk($x, $z, $delay);

		return true;
	}

	public function cancelUnloadChunkRequest(int $x, int $z) : void{
		unset($this->unloadQueue[World::chunkHash($x, $z)]);
	}

	public function unloadChunk(int $x, int $z, bool $safe = true, bool $trySave = true) : bool{
		if($safe && ($this->isChunkInUse($x, $z) || $this->isChunkPinnedByViewers(World::chunkHash($x, $z)))){
			return false;
		}

		if(!$this->isChunkLoaded($x, $z)){
			return true;
		}

		$doChunkUnloadScope = $this->pulse->doChunkUnload->start();

		$chunkHash = World::chunkHash($x, $z);

		$chunk = $this->chunks[$chunkHash] ?? null;

		if($chunk !== null){
			if(ChunkUnloadEvent::hasHandlers()){
				$ev = new ChunkUnloadEvent($this, $x, $z, $chunk);
				$ev->call();
				if($ev->isCancelled()){
					$this->pulse->doChunkUnload->stop($doChunkUnloadScope);

					return false;
				}
			}

			if($trySave && $this->getAutoSave()){
				$syncChunkSaveScope = $this->pulse->syncChunkSave->start();
				try{
					$this->saveChunk($x, $z, $chunkHash, $chunk);
				}finally{
					$this->pulse->syncChunkSave->stop($syncChunkSaveScope);
				}
			}

			$this->unlockChunk($x, $z, null);
			foreach($this->getChunkListeners($x, $z) as $listener){
				$listener->onChunkUnloaded($x, $z, $chunk);
			}

			foreach($this->getChunkEntities($x, $z) as $entity){
				if($entity instanceof Player){
					continue;
				}
				$entity->close();
			}

			$chunk->onUnload();
		}

		unset($this->chunks[$chunkHash], $this->savedChunkStates[$chunkHash]);
		$this->metadata?->onChunkUnloaded($chunkHash);
		$this->blockCacheSize -= count($this->blockCache[$chunkHash] ?? []);
		unset($this->blockCache[$chunkHash]);
		$this->collisionRegion->invalidateChunk($x, $z);
		unset($this->changedBlocks[$chunkHash]);
		unset($this->registeredTickingChunks[$chunkHash]);
		$this->markTickingChunkForRecheck($x, $z);

		if(isset($this->chunkPopulationRequestMap[$chunkHash])){
			$this->logger->debug("Cancelling population request for chunk $x $z");
			if(isset($this->activeChunkPopulationTasks[$chunkHash])){
				$this->logger->debug("Marking population task for chunk $x $z as orphaned");
				$this->activeChunkPopulationTasks[$chunkHash] = false;
			}
			$this->cancelPopulationRequest($chunkHash, "Chunk was unloaded");
		}

		$this->pulse->doChunkUnload->stop($doChunkUnloadScope);

		return true;
	}

	/**
	 * Returns whether the chunk at the specified coordinates is a spawn chunk
	 */
	public function isSpawnChunk(int $X, int $Z) : bool{
		$spawn = $this->getSpawnLocation();
		$spawnX = $spawn->x >> Chunk::COORD_BIT_SIZE;
		$spawnZ = $spawn->z >> Chunk::COORD_BIT_SIZE;

		return abs($X - $spawnX) <= 1 && abs($Z - $spawnZ) <= 1;
	}

	/**
	 * Requests a safe spawn position near the given position, or near the world's spawn position if not provided.
	 * Terrain near the position will be loaded or generated as needed.
	 *
	 * @return Promise Resolves to the spawn position, rejects on generation failure, or cancels on unload.
	 * @phpstan-return Promise<Position>
	 */
	public function requestSafeSpawn(?Vector3 $spawn = null) : Promise{
		$spawn ??= $this->getSpawnLocation();
		/*
		 * TODO: this relies on the assumption that getSafeSpawn() will only alter the Y coordinate of the provided
		 * position, which is currently OK, but might be a problem in the future.
		 */
		return $this->requestChunkPopulation($spawn->getFloorX() >> Chunk::COORD_BIT_SIZE, $spawn->getFloorZ() >> Chunk::COORD_BIT_SIZE, null)
			->then(fn() => $this->getSafeSpawn($spawn));
	}

	/**
	 * Returns a safe spawn position near the given position, or near the world's spawn position if not provided.
	 * This function will throw an exception if the terrain is not already generated in advance.
	 *
	 * @throws WorldException if the terrain is not generated
	 */
	public function getSafeSpawn(?Vector3 $spawn = null) : Position{
		if(!($spawn instanceof Vector3) || $spawn->y <= $this->minY){
			$spawn = $this->getSpawnLocation();
		}

		$max = $this->maxY;
		$v = $spawn->floor();
		$chunk = $this->getOrLoadChunkAtPosition($v);
		if($chunk === null){
			throw new WorldException("Cannot find a safe spawn point in non-generated terrain");
		}
		$x = (int) $v->x;
		$z = (int) $v->z;
		$y = (int) min($max - 2, $v->y);
		$wasAir = $this->getBlockAt($x, $y - 1, $z)->getTypeId() === BlockTypeIds::AIR; //TODO: bad hack, clean up
		for(; $y > $this->minY; --$y){
			if($this->getBlockAt($x, $y, $z)->isFullCube()){
				if($wasAir){
					$y++;
				}
				break;
			}else{
				$wasAir = true;
			}
		}

		for(; $y >= $this->minY && $y < $max; ++$y){
			if(!$this->getBlockAt($x, $y + 1, $z)->isFullCube()){
				if(!$this->getBlockAt($x, $y, $z)->isFullCube()){
					return new Position($spawn->x, $y === (int) $spawn->y ? $spawn->y : $y, $spawn->z, $this);
				}
			}else{
				++$y;
			}
		}

		return new Position($spawn->x, $y, $spawn->z, $this);
	}

	/**
	 * Gets the current time
	 */
	public function getTime() : int{
		return $this->time;
	}

	/**
	 * Returns the current time of day
	 */
	public function getTimeOfDay() : int{
		return $this->time % self::TIME_FULL;
	}

	/**
	 * Returns the World display name.
	 * WARNING: This is NOT guaranteed to be unique. Multiple worlds at runtime may share the same display name.
	 */
	public function getDisplayName() : string{
		return $this->displayName;
	}

	/**
	 * Sets the World display name.
	 */
	public function setDisplayName(string $name) : void{
		(new WorldDisplayNameChangeEvent($this, $this->displayName, $name))->call();

		$this->displayName = $name;
		$this->provider->getWorldData()->setName($name);
	}

	/**
	 * Returns the World folder name. This will not change at runtime and will be unique to a world per runtime.
	 */
	public function getFolderName() : string{
		return $this->folderName;
	}

	/**
	 * Sets the current time on the world
	 */
	public function setTime(int $time) : void{
		$this->time = $time;
		$this->sendTime();
	}

	/**
	 * Stops the time for the world, will not save the lock state to disk
	 */
	public function stopTime() : void{
		$this->stopTime = true;
		$this->sendTime();
	}

	/**
	 * Start the time again, if it was stopped
	 */
	public function startTime() : void{
		$this->stopTime = false;
		$this->sendTime();
	}

	/**
	 * Gets the world seed
	 */
	public function getSeed() : int{
		return $this->provider->getWorldData()->getSeed();
	}

	public function getDimension() : Dimension{
		return $this->dimension;
	}

	public function getMinY() : int{
		return $this->minY;
	}

	public function getMaxY() : int{
		return $this->maxY;
	}

	public function getDifficulty() : int{
		return $this->provider->getWorldData()->getDifficulty();
	}

	public function setDifficulty(int $difficulty) : void{
		if($difficulty < 0 || $difficulty > 3){
			throw new \InvalidArgumentException("Invalid difficulty level $difficulty");
		}
		(new WorldDifficultyChangeEvent($this, $this->getDifficulty(), $difficulty))->call();
		$this->provider->getWorldData()->setDifficulty($difficulty);

		foreach($this->players as $player){
			$player->getNetworkSession()->syncWorldDifficulty($this->getDifficulty());
		}
	}

	public function getWeather() : Weather{
		return $this->weather;
	}

	/**
	 * Returns how many ticks are left until the weather changes naturally.
	 */
	public function getWeatherDuration() : int{
		return $this->weatherDuration;
	}

	/**
	 * Changes the weather for the given number of ticks, or a random vanilla-like duration if null.
	 * Returns false if a plugin cancelled the change, or if the world's dimension has no weather.
	 */
	public function setWeather(Weather $weather, ?int $duration = null) : bool{
		if($duration !== null && ($duration < 1 || $duration > Limits::INT32_MAX)){
			throw new \InvalidArgumentException("Weather duration must be between 1 and " . Limits::INT32_MAX . " ticks, got $duration");
		}
		if(!$this->hasWeather && $weather !== Weather::CLEAR){
			return false;
		}
		$duration ??= $weather->randomDuration();
		$ev = new WorldWeatherChangeEvent($this, $this->weather, $weather, $duration);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}

		$changed = $this->weather !== $weather;
		$this->weather = $weather;
		$this->weatherDuration = $duration;
		if($changed){
			$this->skyLightReduction = $this->computeSkyLightReduction();
			if(count($this->players) > 0){
				//both are always sent so a client switching worlds drops the old weather
				NetworkBroadcastUtils::broadcastPackets($this->players, [
					$weather === Weather::CLEAR ? LevelEventPacket::create(LevelEvent::STOP_RAIN, 0, null) : LevelEventPacket::create(LevelEvent::START_RAIN, 65535, null),
					$weather === Weather::THUNDER ? LevelEventPacket::create(LevelEvent::START_THUNDER, 65535, null) : LevelEventPacket::create(LevelEvent::STOP_THUNDER, 0, null),
				]);
			}
		}
		return true;
	}

	/**
	 * Whether the weather changes on its own. When disabled the current weather stays until it is set again.
	 */
	public function isWeatherCycleEnabled() : bool{
		return $this->weatherCycle;
	}

	public function setWeatherCycleEnabled(bool $enabled) : void{
		$this->weatherCycle = $enabled;
	}

	/**
	 * Strikes lightning at the position. A harmful strike damages and ignites nearby entities, and sets fire to
	 * blocks around it on normal or hard difficulty when lightning fire is enabled. Returns false if a plugin
	 * cancelled the strike.
	 */
	public function strikeLightning(Vector3 $pos, bool $harmful = true) : bool{
		$ev = new LightningStrikeEvent($this, $pos, $harmful, $harmful && $this->lightningFire && $this->getDifficulty() >= self::DIFFICULTY_NORMAL);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}

		if(count($this->players) > 0){
			$this->showLightning($pos);
		}
		if(!$ev->isHarmful()){
			return true;
		}

		foreach($this->getNearbyEntities(new AxisAlignedBB($pos->x - 3, $pos->y - 3, $pos->z - 3, $pos->x + 3, $pos->y + 9, $pos->z + 3)) as $entity){
			if(!$entity->isAlive() || $entity->isFlaggedForDespawn()){
				continue;
			}
			$damage = new EntityDamageEvent($entity, EntityDamageEvent::CAUSE_LIGHTNING, 5);
			$entity->attack($damage);
			if(!$damage->isCancelled() && $entity->isAlive()){
				$entity->setOnFire(8);
			}
		}

		if($ev->isFire()){
			$x = (int) floor($pos->x);
			$y = (int) floor($pos->y);
			$z = (int) floor($pos->z);
			$this->igniteLightningFire($x, $y, $z);
			for($i = 0; $i < 4; ++$i){
				$this->igniteLightningFire($x + mt_rand(-1, 1), $y + mt_rand(-1, 1), $z + mt_rand(-1, 1));
			}
		}
		return true;
	}

	private function igniteLightningFire(int $x, int $y, int $z) : void{
		if(
			!$this->isInWorld($x, $y, $z) ||
			!$this->isChunkLoaded($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE) ||
			$this->getBlockAt($x, $y, $z)->getTypeId() !== BlockTypeIds::AIR ||
			$this->getBlockAt($x, $y - 1, $z)->getSupportType(Facing::UP) !== SupportType::FULL
		){
			return;
		}
		$this->setBlockAt($x, $y, $z, VanillaBlocks::FIRE());
	}

	/**
	 * Whether rain falls on the position, which needs a storm, open sky above and a biome where it rains.
	 */
	public function isRainingAt(int $x, int $y, int $z) : bool{
		if($this->weather === Weather::CLEAR || ($chunk = $this->chunks[World::chunkHash($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)] ?? null) === null){
			return false;
		}
		$x &= Chunk::COORD_MASK;
		$z &= Chunk::COORD_MASK;
		$highest = $chunk->getHighestBlockAt($x, $z);
		if($highest !== null && $highest > $y){
			return false;
		}
		$biomeId = $chunk->getBiomeId($x, max($this->minY, min($y, $this->maxY - 1)), $z);
		if($biomeId < 0 || $biomeId >= Biome::MAX_BIOMES){
			return false;
		}
		$biome = BiomeRegistry::getInstance()->getBiome($biomeId);
		//dry and snowy biomes get no rain
		return $biome->getRainfall() > 0 && $biome->getTemperature() >= 0.15;
	}

	private function showLightning(Vector3 $pos) : void{
		$id = Entity::nextRuntimeId();
		$this->broadcastPacketToViewers($pos, AddActorPacket::create($id, $id, EntityIds::LIGHTNING_BOLT, $pos, null, 0.0, 0.0, 0.0, 0.0, [], [], new PropertySyncData([], []), [], null));
		$this->broadcastPacketToViewers($pos, LevelSoundEventPacket::create(LevelSoundEvent::THUNDER, $pos, -1, EntityIds::LIGHTNING_BOLT, false, false, -1, null));
		$this->lightningBolts[$id] = $this->server->getTick() + 20;
	}

	private function strikeNaturalLightning(int $chunkX, int $chunkZ) : void{
		$chunk = $this->chunks[World::chunkHash($chunkX, $chunkZ)] ?? null;
		$x = ($chunkX << Chunk::COORD_BIT_SIZE) + mt_rand(0, Chunk::COORD_MASK);
		$z = ($chunkZ << Chunk::COORD_BIT_SIZE) + mt_rand(0, Chunk::COORD_MASK);
		if($chunk === null || ($y = $chunk->getHighestBlockAt($x & Chunk::COORD_MASK, $z & Chunk::COORD_MASK)) === null || !$this->isRainingAt($x, ++$y, $z)){
			return;
		}
		$this->strikeLightning(new Vector3($x + 0.5, $y, $z + 0.5));
	}

	private function despawnLightning(int $currentTick) : void{
		$packets = [];
		foreach($this->lightningBolts as $id => $removeTick){
			if($removeTick > $currentTick){
				break;
			}
			$packets[] = RemoveActorPacket::create($id);
			unset($this->lightningBolts[$id]);
		}
		if(count($packets) > 0 && count($this->players) > 0){
			NetworkBroadcastUtils::broadcastPackets($this->players, $packets);
		}
	}

	private function addChunkHashToPopulationRequestQueue(int $chunkHash) : void{
		if(!isset($this->chunkPopulationRequestQueueIndex[$chunkHash])){
			$this->chunkPopulationRequestQueue->enqueue($chunkHash);
			$this->chunkPopulationRequestQueueIndex[$chunkHash] = true;
		}
	}

	/**
	 * Returns the pending request for the chunk, queueing a new one if there is none.
	 * @phpstan-return Promise<Chunk>
	 */
	private function queuePopulationRequest(int $chunkX, int $chunkZ, int $chunkHash, ?ChunkLoader $associatedChunkLoader) : Promise{
		$deferred = $this->chunkPopulationRequestMap[$chunkHash] ?? null;
		if($deferred === null){
			$this->addChunkHashToPopulationRequestQueue($chunkHash);
			$deferred = $this->chunkPopulationRequestMap[$chunkHash] = new Deferred();
		}
		if($associatedChunkLoader === null && ($this->chunkPopulationKeepAlive[$chunkHash] ?? null) !== $deferred){
			$this->chunkPopulationKeepAlive[$chunkHash] = $deferred;
			$temporaryLoader = new ChunkLoader();
			$this->registerChunkLoader($temporaryLoader, $chunkX, $chunkZ, false);
			$unregister = function() use ($temporaryLoader, $chunkHash, $chunkX, $chunkZ, $deferred) : void{
				if(($this->chunkPopulationKeepAlive[$chunkHash] ?? null) === $deferred){
					unset($this->chunkPopulationKeepAlive[$chunkHash]);
				}
				$this->unregisterChunkLoader($temporaryLoader, $chunkX, $chunkZ);
			};
			$deferred->promise->observe($unregister, $unregister);
		}
		return $deferred->promise;
	}

	private function cancelPopulationRequest(int $chunkHash, string $reason) : void{
		$deferred = $this->chunkPopulationRequestMap[$chunkHash];
		//removed first so callbacks that request the chunk again get a fresh request
		unset($this->chunkPopulationRequestMap[$chunkHash]);
		$deferred->cancel(new CancelledException($reason));
	}

	private function drainPopulationRequestQueue() : void{
		if($this->drainingChunkPopulationRequests){
			return;
		}
		$this->drainingChunkPopulationRequests = true;
		$failed = [];
		try{
			while($this->isLoaded() && count($this->activeChunkPopulationTasks) < $this->maxConcurrentChunkPopulationTasks && !$this->chunkPopulationRequestQueue->isEmpty()){
				$nextChunkHash = $this->chunkPopulationRequestQueue->dequeue();
				unset($this->chunkPopulationRequestQueueIndex[$nextChunkHash]);
				if(!isset($this->chunkPopulationRequestMap[$nextChunkHash]) || ($this->activeChunkPopulationTasks[$nextChunkHash] ?? false)){
					continue;
				}
				if(isset($this->activeChunkPopulationTasks[$nextChunkHash])){
					$failed[] = $nextChunkHash;
					continue;
				}
				World::getXZ($nextChunkHash, $nextChunkX, $nextChunkZ);
				$loaders = $this->chunkLoaders[$nextChunkHash] ?? [];
				if(
					$this->orderChunkPopulation($nextChunkX, $nextChunkZ, $loaders[array_key_first($loaders)] ?? null)->isPending() &&
					!isset($this->activeChunkPopulationTasks[$nextChunkHash])
				){
					$failed[] = $nextChunkHash;
				}
			}
		}finally{
			$this->drainingChunkPopulationRequests = false;
			// Retry blocked entries on the next completion, after neighboring locks have been released.
			foreach($failed as $hash){
				if(isset($this->chunkPopulationRequestMap[$hash])){
					$this->addChunkHashToPopulationRequestQueue($hash);
				}
			}
		}
	}

	/**
	 * Returns the promise for a population that is already running or done, or null if it still needs to be started.
	 * @phpstan-return Promise<Chunk>|null
	 */
	private function checkChunkPopulationPreconditions(int $chunkX, int $chunkZ, int $chunkHash) : ?Promise{
		if($this->unloading || !$this->isLoaded()){
			return Promise::rejected(new CancelledException("World was unloaded"));
		}
		$deferred = $this->chunkPopulationRequestMap[$chunkHash] ?? null;
		if($deferred !== null && isset($this->activeChunkPopulationTasks[$chunkHash])){
			return $deferred->promise;
		}

		$chunk = $this->chunks[$chunkHash] ?? null;
		if($chunk === null && !isset($this->knownUngeneratedChunks[$chunkHash])){
			$temporaryChunkLoader = new ChunkLoader();
			$this->registerChunkLoader($temporaryChunkLoader, $chunkX, $chunkZ, false);
			try{
				$chunk = $this->loadChunk($chunkX, $chunkZ);
			}finally{
				$this->unregisterChunkLoader($temporaryChunkLoader, $chunkX, $chunkZ);
			}
			if($this->unloading || !$this->isLoaded()){
				return Promise::rejected(new CancelledException("World was unloaded"));
			}
			$deferred = $this->chunkPopulationRequestMap[$chunkHash] ?? null;
			if($deferred !== null && isset($this->activeChunkPopulationTasks[$chunkHash])){
				return $deferred->promise;
			}
		}
		if($chunk === null || !$chunk->isPopulated()){
			return null;
		}
		if($deferred === null){
			return Promise::resolved($chunk);
		}
		unset($this->chunkPopulationRequestMap[$chunkHash]);
		$deferred->resolve($chunk);
		return $deferred->promise;
	}

	/**
	 * Attempts to initiate asynchronous generation/population of the target chunk, if it's currently reasonable to do
	 * so (and if it isn't already generated/populated).
	 * If the generator is busy, the request will be put into a queue and delayed until a better time.
	 *
	 * A ChunkLoader can be associated with the generation request to ensure that the generation request is cancelled if
	 * no loaders are attached to the target chunk. If no loader is provided, one will be assigned (and automatically
	 * removed when the generation request completes).
	 *
	 * @phpstan-return Promise<Chunk>
	 */
	public function requestChunkPopulation(int $chunkX, int $chunkZ, ?ChunkLoader $associatedChunkLoader) : Promise{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		$promise = $this->checkChunkPopulationPreconditions($chunkX, $chunkZ, $chunkHash);
		if($promise !== null){
			return $promise;
		}
		if(count($this->activeChunkPopulationTasks) >= $this->maxConcurrentChunkPopulationTasks){
			//too many chunks are already generating; delay resolution of the request until later
			return $this->queuePopulationRequest($chunkX, $chunkZ, $chunkHash, $associatedChunkLoader);
		}
		return $this->internalOrderChunkPopulation($chunkX, $chunkZ, $chunkHash, $associatedChunkLoader);
	}

	/**
	 * Initiates asynchronous generation/population of the target chunk, if it's not already generated/populated.
	 * If generation has already been requested for the target chunk, the promise for the already active request will be
	 * returned directly.
	 *
	 * If the chunk is currently locked (for example due to another chunk using it for async generation), the request
	 * will be queued and executed at the earliest opportunity.
	 *
	 * @phpstan-return Promise<Chunk>
	 */
	public function orderChunkPopulation(int $chunkX, int $chunkZ, ?ChunkLoader $associatedChunkLoader) : Promise{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		return $this->checkChunkPopulationPreconditions($chunkX, $chunkZ, $chunkHash) ??
			$this->internalOrderChunkPopulation($chunkX, $chunkZ, $chunkHash, $associatedChunkLoader);
	}

	/**
	 * @phpstan-return Promise<Chunk>
	 */
	private function internalOrderChunkPopulation(int $chunkX, int $chunkZ, int $chunkHash, ?ChunkLoader $associatedChunkLoader) : Promise{
		$pulse = $this->pulse->chunkPopulationOrder;
		$scope = $pulse->start();

		try{
			for($xx = -1; $xx <= 1; ++$xx){
				for($zz = -1; $zz <= 1; ++$zz){
					if($this->isChunkLocked($chunkX + $xx, $chunkZ + $zz)){
						//chunk is already in use by another generation request; queue the request for later
						return $this->queuePopulationRequest($chunkX, $chunkZ, $chunkHash, $associatedChunkLoader);
					}
				}
			}

			$this->activeChunkPopulationTasks[$chunkHash] = true;
			/** @phpstan-var Deferred<Chunk> $deferred */
			$deferred = $this->chunkPopulationRequestMap[$chunkHash] ??= new Deferred();

			$chunkPopulationLockId = new ChunkLockId();

			$temporaryChunkLoader = new ChunkLoader();
			try{
				for($xx = -1; $xx <= 1; ++$xx){
					for($zz = -1; $zz <= 1; ++$zz){
						$this->lockChunk($chunkX + $xx, $chunkZ + $zz, $chunkPopulationLockId);
						$this->registerChunkLoader($temporaryChunkLoader, $chunkX + $xx, $chunkZ + $zz);
						if(!$this->isLoaded()){
							return $deferred->promise;
						}
					}
				}

				$centerChunk = $this->loadChunk($chunkX, $chunkZ);
				$adjacentChunks = $this->getAdjacentChunks($chunkX, $chunkZ);

				$this->generatorExecutor->populate(
					$chunkX,
					$chunkZ,
					$centerChunk,
					$adjacentChunks,
					function(Chunk|\Throwable $centerChunk, array $adjacentChunks) use ($chunkPopulationLockId, $chunkX, $chunkZ, $temporaryChunkLoader) : void{
						if(!$this->isLoaded()){
							return;
						}

						$this->generateChunkCallback($chunkPopulationLockId, $chunkX, $chunkZ, $centerChunk, $adjacentChunks, $temporaryChunkLoader);
					}
				);

			}catch(\Throwable $e){
				if(!$this->isLoaded() || !isset($this->activeChunkPopulationTasks[$chunkHash])){
					throw $e;
				}
				$this->generateChunkCallback($chunkPopulationLockId, $chunkX, $chunkZ, $e, [], $temporaryChunkLoader);
			}
			return $deferred->promise;
		}finally{
			$pulse->stop($scope);
		}
	}

	/**
	 * @param Chunk[] $adjacentChunks chunkHash => chunk
	 * @phpstan-param array<int, Chunk> $adjacentChunks
	 */
	private function generateChunkCallback(ChunkLockId $chunkLockId, int $x, int $z, Chunk|\Throwable $chunk, array $adjacentChunks, ChunkLoader $temporaryChunkLoader) : void{
		$pulse = $this->pulse->chunkPopulationCompletion;
		$scope = $pulse->start();

		$index = World::chunkHash($x, $z);
		$active = $this->activeChunkPopulationTasks[$index] ?? throw new AssumptionFailedError("Missing active population task for chunk x=$x,z=$z");
		$deferred = $this->chunkPopulationRequestMap[$index] ?? null;
		$dirty = false;
		try{
			if($active && $chunk instanceof Chunk){
				for($xx = -1; $xx <= 1; ++$xx){
					for($zz = -1; $zz <= 1; ++$zz){
						if(($this->chunkLock[World::chunkHash($x + $xx, $z + $zz)] ?? null) !== $chunkLockId){
							$dirty = true;
							break 2;
						}
					}
				}
				if(!$dirty){
					$oldChunk = $this->chunks[$index] ?? null;
					$this->setChunk($x, $z, $chunk);
					foreach($adjacentChunks as $relativeChunkHash => $adjacentChunk){
						if(!$this->isLoaded()){
							break;
						}
						World::getXZ($relativeChunkHash, $relativeX, $relativeZ);
						if($relativeX < -1 || $relativeX > 1 || $relativeZ < -1 || $relativeZ > 1){
							throw new AssumptionFailedError("Adjacent chunks should be in range -1 ... +1 coordinates");
						}
						$targetX = $x + $relativeX;
						$targetZ = $z + $relativeZ;
						// A listener invoked by an earlier publication may have changed this neighbor.
						if(($this->chunkLock[World::chunkHash($targetX, $targetZ)] ?? null) === $chunkLockId){
							$this->setChunk($targetX, $targetZ, $adjacentChunk);
						}
					}
					if(($this->chunks[$index] ?? null) === $chunk && ($oldChunk === null || !$oldChunk->isPopulated()) && $chunk->isPopulated()){
						if(ChunkPopulateEvent::hasHandlers()){
							(new ChunkPopulateEvent($this, $x, $z, $chunk))->call();
						}
						foreach($this->getChunkListeners($x, $z) as $listener){
							if(($this->chunks[$index] ?? null) !== $chunk){
								break;
							}
							$listener->onChunkPopulated($x, $z, $chunk);
						}
					}
				}
			}
		}catch(\Throwable $error){
			$chunk = $error;
			$dirty = false;
		}finally{
			// Keep the task registered through publication because listeners can request the same chunk.
			for($xx = -1; $xx <= 1; ++$xx){
				for($zz = -1; $zz <= 1; ++$zz){
					$this->unlockChunk($x + $xx, $z + $zz, $chunkLockId);
					try{
						$this->unregisterChunkLoader($temporaryChunkLoader, $x + $xx, $z + $zz);
					}catch(\Throwable $error){
						$this->logger->logException($error);
					}
				}
			}
			unset($this->activeChunkPopulationTasks[$index]);
			$pulse->stop($scope);
		}

		if(!$this->isLoaded()){
			return;
		}
		try{
			if($active && $deferred !== null && ($this->chunkPopulationRequestMap[$index] ?? null) === $deferred){
				if($dirty){
					$this->addChunkHashToPopulationRequestQueue($index);
				}else{
					unset($this->chunkPopulationRequestMap[$index]);
					if($chunk instanceof \Throwable){
						$this->logger->error("Failed to populate chunk x=$x,z=$z: " . $chunk->getMessage());
						$deferred->reject($chunk);
					}elseif(($this->chunks[$index] ?? null) === $chunk){
						$deferred->resolve($chunk);
					}else{
						$deferred->cancel(new CancelledException("Chunk changed during population"));
					}
				}
			}
		}catch(\Throwable $error){
			$this->logger->logException($error);
		}
		$this->drainPopulationRequestQueue();
	}

	public function doChunkGarbageCollection() : void{
		$doChunkGCScope = $this->pulse->doChunkGC->start();

		foreach($this->chunks as $index => $chunk){
			if(!isset($this->unloadQueue[$index])){
				World::getXZ($index, $X, $Z);
				if(!$this->isSpawnChunk($X, $Z)){
					$this->unloadChunkRequest($X, $Z, true);
				}
			}
			$chunk->collectGarbage();
		}

		$this->provider->doGarbageCollection();

		$this->pulse->doChunkGC->stop($doChunkGCScope);
	}

	public function unloadChunks(bool $force = false) : void{
		if(count($this->unloadQueue) > 0){
			$maxUnload = 96;
			$now = microtime(true);
			foreach($this->unloadQueue as $index => $time){
				World::getXZ($index, $X, $Z);

				if(!$force){
					if($maxUnload <= 0){
						break;
					}elseif($time > $now){
						continue;
					}
				}

				//If the chunk can't be unloaded, it stays on the queue
				if($this->unloadChunk($X, $Z, true)){
					unset($this->unloadQueue[$index]);
					--$maxUnload;
				}elseif(!$force){
					$this->unloadQueue[$index] = $now + self::UNLOAD_RETRY_DELAY;
				}
			}
		}
	}
}
