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
 * All the entity classes
 */
namespace quark\entity;

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\types\entity\Attribute as NetworkAttribute;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\MetadataProperty;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\utils\Limits;
use quark\block\Block;
use quark\block\RuntimeBlockStateRegistry;
use quark\block\Water;
use quark\entity\animation\Animation;
use quark\event\entity\EntityDamageEvent;
use quark\event\entity\EntityDespawnEvent;
use quark\event\entity\EntityExtinguishEvent;
use quark\event\entity\EntityMotionEvent;
use quark\event\entity\EntityRegainHealthEvent;
use quark\event\entity\EntitySpawnEvent;
use quark\event\entity\EntityTeleportEvent;
use quark\item\Item;
use quark\math\AxisAlignedBB;
use quark\math\collision\CollisionDataException;
use quark\math\collision\CollisionSolver;
use quark\math\Facing;
use quark\math\physics\Physics;
use quark\math\Vector2;
use quark\math\Vector3;
use quark\math\VectorMath;
use quark\network\mcpe\CombatTrace;
use quark\network\mcpe\EntityEventBroadcaster;
use quark\network\mcpe\NetworkBroadcastUtils;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\player\Player;
use quark\pulse\internal\PulseZones;
use quark\pulse\PulseZone;
use quark\Server;
use quark\utils\Utils;
use quark\VersionInfo;
use quark\world\format\Chunk;
use quark\world\Position;
use quark\world\sound\Sound;
use quark\world\Weather;
use quark\world\World;
use function abs;
use function assert;
use function count;
use function floatval;
use function floor;
use function get_class;
use function max;
use function min;
use function spl_object_id;

abstract class Entity{

	public const MOTION_THRESHOLD = 0.00001;
	protected const STEP_CLIP_MULTIPLIER = 0.4;

	private const TAG_FIRE = "Fire"; //TAG_Short
	private const TAG_ON_GROUND = "OnGround"; //TAG_Byte
	private const TAG_FALL_DISTANCE = "FallDistance"; //TAG_Float
	private const TAG_CUSTOM_NAME = "CustomName"; //TAG_String
	private const TAG_CUSTOM_NAME_VISIBLE = "CustomNameVisible"; //TAG_Byte
	public const TAG_POS = "Pos"; //TAG_List<TAG_Double>|TAG_List<TAG_Float>
	public const TAG_MOTION = "Motion"; //TAG_List<TAG_Double>|TAG_List<TAG_Float>
	public const TAG_ROTATION = "Rotation"; //TAG_List<TAG_Float>

	private static int $entityCount = 1;

	/**
	 * Returns a new runtime entity ID for a new entity.
	 */
	public static function nextRuntimeId() : int{
		return self::$entityCount++;
	}

	/**
	 * @var Player[]
	 * @phpstan-var array<int, Player>
	 */
	protected array $hasSpawned = [];

	/**
	 * Movement and motion packets held until the end of the world's entity tick. They are always meant for exactly
	 * the current viewers, so they are sent before the viewers change or anything about the entity is sent at once.
	 *
	 * @phpstan-var list<MoveActorAbsolutePacket|SetActorMotionPacket>
	 */
	private array $pendingMovement = [];

	protected int $id;

	private EntityMetadataCollection $networkProperties;

	protected ?EntityDamageEvent $lastDamageCause = null;

	/** @var Block[]|null */
	protected ?array $blocksAround = null;

	protected Location $location;
	protected Location $lastLocation;
	protected Vector3 $motion;
	protected Vector3 $lastMotion;
	protected bool $forceMovementUpdate = false;
	private bool $checkBlockIntersectionsNextTick = true;

	public AxisAlignedBB $boundingBox;
	public bool $onGround = false;

	public EntitySizeInfo $size;

	private float $health = 20.0;
	private int $maxHealth = 20;

	protected float $ySize = 0.0;
	protected float $stepHeight = 0.0;
	public bool $keepMovement = false;

	public float $fallDistance = 0.0;
	public int $ticksLived = 0;
	public int $lastUpdate;
	protected int $fireTicks = 0;
	private int $ignitionTick = 0;

	private bool $savedWithChunk = true;

	public bool $isCollided = false;
	public bool $isCollidedHorizontally = false;
	public bool $isCollidedVertically = false;

	public int $noDamageTicks = 0;
	protected bool $justCreated = true;

	protected AttributeMap $attributeMap;

	protected float $gravity;
	protected float $drag;
	protected bool $gravityEnabled = true;

	protected Server $server;

	/**
	 * AddActor packets encoded this tick by entity ID, so an entity spawning to many players at once is built once.
	 *
	 * @phpstan-var array<int, EncodedPacket>
	 */
	private static array $spawnPackets = [];
	private static int $spawnPacketsTick = -1;

	protected bool $closed = false;
	private bool $closeInFlight = false;
	private bool $needsDespawn = false;

	protected PulseZone $pulse;

	protected bool $networkPropertiesDirty = false;

	protected string $nameTag = "";
	protected bool $nameTagVisible = true;
	protected bool $alwaysShowNameTag = false;
	protected string $scoreTag = "";
	protected float $scale = 1.0;

	protected bool $canClimb = false;
	protected bool $canClimbWalls = false;
	protected bool $noClientPredictions = false;
	protected bool $invisible = false;
	protected bool $silent = false;

	protected ?int $ownerId = null;
	protected ?int $targetId = null;

	private bool $constructorCalled = false;

	public function __construct(Location $location, ?CompoundTag $nbt = null){
		if($this->constructorCalled){
			throw new \LogicException("Attempted to call constructor for an Entity multiple times");
		}
		$this->constructorCalled = true;
		Utils::checkLocationNotInfOrNaN($location);

		$this->pulse = PulseZones::getEntityZone($this);

		$this->size = $this->getInitialSizeInfo();
		$this->drag = $this->getInitialDragMultiplier();
		$this->gravity = $this->getInitialGravity();

		$this->id = self::nextRuntimeId();
		$this->server = $location->getWorld()->getServer();

		$this->location = $location->asLocation();

		$this->boundingBox = new AxisAlignedBB(0, 0, 0, 0, 0, 0);
		$this->recalculateBoundingBox();

		if($nbt !== null){
			$this->motion = EntityDataHelper::parseVec3($nbt, self::TAG_MOTION, true);
		}else{
			$this->motion = Vector3::zero();
		}

		$this->resetLastMovements();

		$this->networkProperties = new EntityMetadataCollection();

		$this->attributeMap = new AttributeMap();
		$this->addAttributes();

		$this->initEntity($nbt ?? new CompoundTag());

		$this->getWorld()->addEntity($this);

		$this->lastUpdate = $this->server->getTick();

		$this->scheduleUpdate();
	}

	abstract protected function getInitialSizeInfo() : EntitySizeInfo;

	/**
	 * Returns the percentage by which the entity's velocity is reduced per tick when moving through air.
	 * The entity's velocity is multiplied by 1 minus this value.
	 *
	 * @return float 0-1
	 */
	abstract protected function getInitialDragMultiplier() : float;

	/**
	 * Returns the downwards acceleration of the entity when falling, in blocks/tick².
	 *
	 * @return float minimum 0
	 */
	abstract protected function getInitialGravity() : float;

	public function getNameTag() : string{
		return $this->nameTag;
	}

	public function isNameTagVisible() : bool{
		return $this->nameTagVisible;
	}

	public function isNameTagAlwaysVisible() : bool{
		return $this->alwaysShowNameTag;
	}

	/**
	 * Returns whether players can rename this entity using a name tag.
	 * Note that plugins can still name entities using setNameTag().
	 */
	public function canBeRenamed() : bool{
		return false;
	}

	public function setNameTag(string $name) : void{
		$this->nameTag = $name;
		$this->networkPropertiesDirty = true;
	}

	public function setNameTagVisible(bool $value = true) : void{
		$this->nameTagVisible = $value;
		$this->networkPropertiesDirty = true;
	}

	public function setNameTagAlwaysVisible(bool $value = true) : void{
		$this->alwaysShowNameTag = $value;
		$this->networkPropertiesDirty = true;
	}

	public function getScoreTag() : ?string{
		return $this->scoreTag; //TODO: maybe this shouldn't be nullable?
	}

	public function setScoreTag(string $score) : void{
		$this->scoreTag = $score;
		$this->networkPropertiesDirty = true;
	}

	public function getScale() : float{
		return $this->scale;
	}

	public function setScale(float $value) : void{
		if($value <= 0){
			throw new \InvalidArgumentException("Scale must be greater than 0");
		}
		$this->scale = $value;
		$this->setSize($this->getInitialSizeInfo()->scale($value));
	}

	public function getBoundingBox() : AxisAlignedBB{
		return $this->boundingBox;
	}

	protected function recalculateBoundingBox() : void{
		$halfWidth = $this->size->getWidth() / 2;

		$this->boundingBox = new AxisAlignedBB(
			$this->location->x - $halfWidth,
			$this->location->y + $this->ySize,
			$this->location->z - $halfWidth,
			$this->location->x + $halfWidth,
			$this->location->y + $this->size->getHeight() + $this->ySize,
			$this->location->z + $halfWidth
		);
	}

	public function getSize() : EntitySizeInfo{
		return $this->size;
	}

	protected function setSize(EntitySizeInfo $size) : void{
		$this->size = $size;
		$this->recalculateBoundingBox();
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns whether clients may predict this entity's behaviour and movement. Used for things like water movement,
	 * burning, and movement smoothing (interpolation).
	 */
	public function hasNoClientPredictions() : bool{
		return $this->noClientPredictions;
	}

	/**
	 * Things such as movement in water, burning, etc. may be predicted by the client. This is sometimes not desirable,
	 * since server-side logic may differ from client-side prediction. However, things like movement smoothing
	 * (interpolation) are also controlled by this, so it should be used with care.
	 *
	 * Setting this flag will also disable player movement inputs, but this should not be relied on, as cheat clients
	 * will be able to bypass it.
	 */
	public function setNoClientPredictions(bool $value = true) : void{
		$this->noClientPredictions = $value;
		$this->networkPropertiesDirty = true;
	}

	public function isInvisible() : bool{
		return $this->invisible;
	}

	public function setInvisible(bool $value = true) : void{
		$this->invisible = $value;
		$this->networkPropertiesDirty = true;
	}

	public function isSilent() : bool{
		return $this->silent;
	}

	public function setSilent(bool $value = true) : void{
		$this->silent = $value;
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns whether the entity is able to climb blocks such as ladders or vines.
	 */
	public function canClimb() : bool{
		return $this->canClimb;
	}

	/**
	 * Sets whether the entity is able to climb climbable blocks.
	 */
	public function setCanClimb(bool $value = true) : void{
		$this->canClimb = $value;
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns whether this entity is climbing a block. By default this is only true if the entity is climbing a ladder or vine or similar block.
	 */
	public function canClimbWalls() : bool{
		return $this->canClimbWalls;
	}

	/**
	 * Sets whether the entity is climbing a block. If true, the entity can climb anything.
	 */
	public function setCanClimbWalls(bool $value = true) : void{
		$this->canClimbWalls = $value;
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns the entity ID of the owning entity, or null if the entity doesn't have an owner.
	 */
	public function getOwningEntityId() : ?int{
		return $this->ownerId;
	}

	/**
	 * Returns the owning entity, or null if the entity was not found.
	 */
	public function getOwningEntity() : ?Entity{
		return $this->ownerId !== null ? $this->server->getWorldManager()->findEntity($this->ownerId) : null;
	}

	/**
	 * Sets the owner of the entity. Passing null will remove the current owner.
	 *
	 * @throws \InvalidArgumentException if the supplied entity is not valid
	 */
	public function setOwningEntity(?Entity $owner) : void{
		if($owner === null){
			$this->ownerId = null;
		}elseif($owner->closed){
			throw new \InvalidArgumentException("Supplied owning entity is garbage and cannot be used");
		}else{
			$this->ownerId = $owner->getId();
		}
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns the entity ID of the entity's target, or null if it doesn't have a target.
	 */
	public function getTargetEntityId() : ?int{
		return $this->targetId;
	}

	/**
	 * Returns the entity's target entity, or null if not found.
	 * This is used for things like hostile mobs attacking entities, and for fishing rods reeling hit entities in.
	 */
	public function getTargetEntity() : ?Entity{
		return $this->targetId !== null ? $this->server->getWorldManager()->findEntity($this->targetId) : null;
	}

	/**
	 * Sets the entity's target entity. Passing null will remove the current target.
	 *
	 * @throws \InvalidArgumentException if the target entity is not valid
	 */
	public function setTargetEntity(?Entity $target) : void{
		if($target === null){
			$this->targetId = null;
		}elseif($target->closed){
			throw new \InvalidArgumentException("Supplied target entity is garbage and cannot be used");
		}else{
			$this->targetId = $target->getId();
		}
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns whether this entity will be saved when its chunk is unloaded.
	 */
	public function canSaveWithChunk() : bool{
		return $this->savedWithChunk;
	}

	/**
	 * Sets whether this entity will be saved when its chunk is unloaded. This can be used to prevent the entity being
	 * saved to disk.
	 */
	public function setCanSaveWithChunk(bool $value) : void{
		$this->savedWithChunk = $value;
	}

	public function saveNBT() : CompoundTag{
		$nbt = CompoundTag::create()
			->setTag(self::TAG_POS, new ListTag([
				new DoubleTag($this->location->x),
				new DoubleTag($this->location->y),
				new DoubleTag($this->location->z)
			]))
			->setTag(self::TAG_MOTION, new ListTag([
				new DoubleTag($this->motion->x),
				new DoubleTag($this->motion->y),
				new DoubleTag($this->motion->z)
			]))
			->setTag(self::TAG_ROTATION, new ListTag([
				new FloatTag($this->location->yaw),
				new FloatTag($this->location->pitch)
			]));

		if(!($this instanceof NeverSavedWithChunkEntity)){
			EntityFactory::getInstance()->injectSaveId(get_class($this), $nbt);

			if($this->getNameTag() !== ""){
				$nbt->setString(self::TAG_CUSTOM_NAME, $this->getNameTag());
				$nbt->setByte(self::TAG_CUSTOM_NAME_VISIBLE, $this->isNameTagVisible() ? 1 : 0);
			}
		}

		$nbt->setFloat(self::TAG_FALL_DISTANCE, $this->fallDistance);
		$nbt->setShort(self::TAG_FIRE, $this->fireTicks);
		$nbt->setByte(self::TAG_ON_GROUND, $this->onGround ? 1 : 0);

		$nbt->setLong(VersionInfo::TAG_WORLD_DATA_VERSION, VersionInfo::WORLD_DATA_VERSION);

		return $nbt;
	}

	protected function initEntity(CompoundTag $nbt) : void{
		$this->fireTicks = $nbt->getShort(self::TAG_FIRE, 0);

		$this->onGround = $nbt->getByte(self::TAG_ON_GROUND, 0) !== 0;

		$this->fallDistance = $nbt->getFloat(self::TAG_FALL_DISTANCE, 0.0);

		if(($customNameTag = $nbt->getTag(self::TAG_CUSTOM_NAME)) instanceof StringTag){
			$this->setNameTag($customNameTag->getValue());

			if(($customNameVisibleTag = $nbt->getTag(self::TAG_CUSTOM_NAME_VISIBLE)) instanceof StringTag){
				//Older versions incorrectly saved this as a string (see 890f72dbf23a77f294169b79590770470041adc4)
				$this->setNameTagVisible($customNameVisibleTag->getValue() !== "");
			}else{
				$this->setNameTagVisible($nbt->getByte(self::TAG_CUSTOM_NAME_VISIBLE, 1) !== 0);
			}
		}
	}

	protected function addAttributes() : void{

	}

	public function attack(EntityDamageEvent $source) : void{
		if($this->isFireProof() && (
				$source->getCause() === EntityDamageEvent::CAUSE_FIRE ||
				$source->getCause() === EntityDamageEvent::CAUSE_FIRE_TICK ||
				$source->getCause() === EntityDamageEvent::CAUSE_LAVA
			)
		){
			$source->cancel();
		}
		$source->call();
		if($source->isCancelled()){
			return;
		}

		$this->setLastDamageCause($source);

		$this->applyDamage($source->getFinalDamage());
	}

	/**
	 * Applies the final damage amount to the entity after all modifiers have been resolved.
	 */
	protected function applyDamage(float $damage) : void{
		$this->setHealth($this->getHealth() - $damage);
	}

	public function heal(EntityRegainHealthEvent $source) : void{
		$source->call();
		if($source->isCancelled()){
			return;
		}

		$this->setHealth($this->getHealth() + $source->getAmount());
	}

	public function kill() : void{
		if($this->isAlive()){
			$this->health = 0;
			$this->onDeath();
			$this->scheduleUpdate();
		}
	}

	/**
	 * Override this to do actions on death.
	 */
	protected function onDeath() : void{

	}

	/**
	 * Called to tick entities while dead. Returns whether the entity should be flagged for despawn yet.
	 */
	protected function onDeathUpdate(int $tickDiff) : bool{
		return true;
	}

	public function isAlive() : bool{
		return $this->health > 0;
	}

	public function getHealth() : float{
		return $this->health;
	}

	/**
	 * Sets the health of the Entity. This won't send any update to the players
	 */
	public function setHealth(float $amount) : void{
		if($amount === $this->health){
			return;
		}

		if($amount <= 0){
			if($this->isAlive()){
				if(!$this->justCreated){
					$this->kill();
				}else{
					$this->health = 0;
				}
			}
		}elseif($amount <= $this->getMaxHealth() || $amount < $this->health){
			$this->health = $amount;
		}else{
			$this->health = $this->getMaxHealth();
		}
	}

	public function getMaxHealth() : int{
		return $this->maxHealth;
	}

	public function setMaxHealth(int $amount) : void{
		$this->maxHealth = $amount;
	}

	public function setLastDamageCause(EntityDamageEvent $type) : void{
		$this->lastDamageCause = $type;
	}

	public function getLastDamageCause() : ?EntityDamageEvent{
		return $this->lastDamageCause;
	}

	public function getAttributeMap() : AttributeMap{
		return $this->attributeMap;
	}

	public function getNetworkProperties() : EntityMetadataCollection{
		return $this->networkProperties;
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		//TODO: check vehicles

		if($this->justCreated){
			$this->justCreated = false;
			if(!$this->isAlive()){
				$this->kill();
			}
		}

		$changedProperties = $this->getDirtyNetworkData();
		if($changedProperties !== []){
			$this->sendData(null, $changedProperties);
			$this->networkProperties->clearDirtyProperties();
			unset(self::$spawnPackets[$this->id]);
		}

		$hasUpdate = false;

		if($this->checkBlockIntersectionsNextTick){
			$this->checkBlockIntersections();
		}
		$this->checkBlockIntersectionsNextTick = true;

		if($this->location->y <= $this->getWorld()->getMinY() - 16 && $this->isAlive()){
			$ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_VOID, 10);
			$this->attack($ev);
			$hasUpdate = true;
		}

		if($this->isOnFire() && $this->doOnFireTick($tickDiff)){
			$hasUpdate = true;
		}

		if($this->noDamageTicks > 0){
			$this->noDamageTicks -= $tickDiff;
			if($this->noDamageTicks < 0){
				$this->noDamageTicks = 0;
			}
		}

		$this->ticksLived += $tickDiff;

		return $hasUpdate;
	}

	public function isOnFire() : bool{
		return $this->fireTicks > 0;
	}

	public function setOnFire(int $seconds) : void{
		$ticks = $seconds * 20;
		if($ticks > $this->getFireTicks()){
			$this->setFireTicks($ticks);
		}
		$this->networkPropertiesDirty = true;
	}

	public function getFireTicks() : int{
		return $this->fireTicks;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function setFireTicks(int $fireTicks) : void{
		if($fireTicks < 0){
			throw new \InvalidArgumentException("Fire ticks cannot be negative");
		}

		//Since the max value is not externally obvious or intuitive, many plugins use this without being aware that
		//reasonably large values are not accepted. We even have such usages within PM itself. It doesn't make sense
		//to force all those calls to be aware of this limitation, as it's not a functional limit but a limitation of
		//the Mojang save format. Truncating this to the max acceptable value is the next best thing we can do.
		$fireTicks = min($fireTicks, Limits::INT16_MAX);

		if(!$this->isFireProof()){
			if($this->fireTicks <= 0 && $fireTicks > 0){
				$this->ignitionTick = $this->server->getTick();
			}
			$this->fireTicks = $fireTicks;
			$this->networkPropertiesDirty = true;
		}
	}

	public function extinguish(int $cause = EntityExtinguishEvent::CAUSE_CUSTOM) : void{
		$ev = new EntityExtinguishEvent($this, $cause);
		$ev->call();

		$this->fireTicks = 0;
		$this->networkPropertiesDirty = true;
	}

	public function isFireProof() : bool{
		return false;
	}

	protected function doOnFireTick(int $tickDiff = 1) : bool{
		if($this->isFireProof() && $this->isOnFire()){
			$this->extinguish(EntityExtinguishEvent::CAUSE_FIRE_PROOF);
			return false;
		}
		$world = $this->getWorld();
		if($world->getWeather() !== Weather::CLEAR && $world->isRainingAt((int) floor($this->location->x), (int) floor($this->location->y + $this->size->getHeight()), (int) floor($this->location->z))){
			$this->extinguish(EntityExtinguishEvent::CAUSE_RAIN);
			return false;
		}

		//an entity skipping ticks only burns for the ticks since it caught fire, and still takes damage on every
		//multiple of 20 it passes
		$burnt = min($tickDiff, max(1, $this->server->getTick() - $this->ignitionTick));
		$before = $this->fireTicks;
		$this->fireTicks -= $burnt;

		if(floor(($before - 1) / 20) !== floor(($this->fireTicks - 1) / 20)){
			$this->dealFireDamage();
		}

		if(!$this->isOnFire()){
			$this->extinguish(EntityExtinguishEvent::CAUSE_TICKING);
		}else{
			return true;
		}

		return false;
	}

	/**
	 * Called to deal damage to entities when they are on fire.
	 */
	protected function dealFireDamage() : void{
		$ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_FIRE_TICK, 1);
		$this->attack($ev);
	}

	public function canCollideWith(Entity $entity) : bool{
		return !$this->justCreated && $entity !== $this;
	}

	public function canBeCollidedWith() : bool{
		return $this->isAlive();
	}

	protected function updateMovement(bool $teleport = false) : void{
		$location = $this->location;
		$lastLocation = $this->lastLocation;
		$diffPosition = ($location->x - $lastLocation->x) ** 2 + ($location->y - $lastLocation->y) ** 2 + ($location->z - $lastLocation->z) ** 2;
		$diffRotation = ($location->yaw - $lastLocation->yaw) ** 2 + ($location->pitch - $lastLocation->pitch) ** 2;

		$motion = $this->motion;
		$lastMotion = $this->lastMotion;
		$diffMotion = ($motion->x - $lastMotion->x) ** 2 + ($motion->y - $lastMotion->y) ** 2 + ($motion->z - $lastMotion->z) ** 2;

		$still = $motion->lengthSquared() === 0.0;
		$wasStill = $lastMotion->lengthSquared() === 0.0;
		if($wasStill !== $still){
			//TODO: hack for client-side AI interference: prevent client sided movement when motion is 0
			$this->setNoClientPredictions($still);
		}

		$packets = [];
		if($teleport || $diffPosition > 0.0001 || $diffRotation > 1.0 || (!$wasStill && $still)){
			$this->lastLocation = $location->asLocation();
			$packets[] = $this->movementPacket($teleport);
		}

		if($diffMotion > 0.0025 || $wasStill !== $still){ //0.05 ** 2
			$this->lastMotion = clone $motion;
			$packets[] = $this->motionPacket();
		}

		if(count($packets) > 0){
			$this->sendMovementPackets($packets, $teleport);
		}
	}

	/**
	 * While the world ticks entities, the packets wait so every entity seen by the same players goes out in one
	 * broadcast. Teleports go out at once, after anything still waiting, so each viewer sees the same order.
	 *
	 * @phpstan-param list<MoveActorAbsolutePacket|SetActorMotionPacket> $packets
	 */
	private function sendMovementPackets(array $packets, bool $immediate) : void{
		//players spawning this entity later in the tick would otherwise get a spawn packet from before the move
		unset(self::$spawnPackets[$this->id]);
		if(count($this->hasSpawned) === 0){
			return;
		}
		if(!$immediate && $this->location->isValid() && $this->getWorld()->deferEntityMovement($this)){
			foreach($packets as $packet){
				$this->pendingMovement[] = $packet;
			}
			return;
		}
		$this->flushMovement();
		NetworkBroadcastUtils::broadcastPackets($this->hasSpawned, $packets);
	}

	/**
	 * @internal Hands the world the movement packets waiting for the end of its entity tick.
	 * @phpstan-return list<MoveActorAbsolutePacket|SetActorMotionPacket>
	 */
	public function takePendingMovement() : array{
		$packets = $this->pendingMovement;
		$this->pendingMovement = [];
		return $packets;
	}

	/**
	 * Sends waiting movement packets to the viewers they were meant for.
	 */
	private function flushMovement() : void{
		if(count($this->pendingMovement) > 0){
			$packets = $this->takePendingMovement();
			if(count($this->hasSpawned) > 0){
				NetworkBroadcastUtils::broadcastPackets($this->hasSpawned, $packets);
			}
		}
	}

	public function getOffsetPosition(Vector3 $vector3) : Vector3{
		return $vector3;
	}

	protected function broadcastMovement(bool $teleport = false) : void{
		$this->sendMovementPackets([$this->movementPacket($teleport)], $teleport);
		if(CombatTrace::$enabled){
			CombatTrace::broadcast($this);
		}
	}

	protected function broadcastMotion() : void{
		$this->sendMovementPackets([$this->motionPacket()], false);
	}

	protected function movementPacket(bool $teleport) : MoveActorAbsolutePacket{
		return MoveActorAbsolutePacket::create(
			$this->id,
			$this->getOffsetPosition($this->location),
			$this->location->pitch,
			$this->location->yaw,
			$this->location->yaw,
			(
				//TODO: We should be setting FLAG_TELEPORT here to disable client-side movement interpolation, but it
				//breaks player teleporting (observers see the player rubberband back to the pre-teleport position while
				//the teleported player sees themselves at the correct position), and does nothing whatsoever for
				//non-player entities (movement is still interpolated). Both of these are client bugs.
				//See https://github.com/Bedrock-Phanatics/Quark/issues/4394
				($this->onGround ? MoveActorAbsolutePacket::FLAG_GROUND : 0)
			)
		);
	}

	protected function motionPacket() : SetActorMotionPacket{
		return SetActorMotionPacket::create($this->id, $this->getMotion(), tick: 0);
	}

	public function getGravity() : float{
		return $this->gravity;
	}

	public function setGravity(float $gravity) : void{
		Utils::checkFloatNotInfOrNaN("gravity", $gravity);
		$this->gravity = $gravity;
	}

	public function hasGravity() : bool{
		return $this->gravityEnabled;
	}

	public function setHasGravity(bool $v = true) : void{
		$this->gravityEnabled = $v;
	}

	protected function applyDragBeforeGravity() : bool{
		return false;
	}

	protected function tryChangeMovement() : void{
		try{
			$this->motion = Physics::motionStep(
				$this->motion,
				$this->drag,
				$this->gravity,
				$this->gravityEnabled,
				$this->applyDragBeforeGravity(),
				$this->onGround ? $this->getWorld()->getBlockAt((int) floor($this->location->x), (int) floor($this->location->y - 1), (int) floor($this->location->z))->getFrictionFactor() : 1.0,
				-1.0 //onUpdate() clamps, also for subclasses that replace this
			);
		}catch(\ValueError $e){
			//non-finite motion would spread from here, so drop it
			$this->getWorld()->getLogger()->debug("Motion of " . get_class($this) . " reset: " . $e->getMessage());
			$this->motion = Vector3::zero();
		}
	}

	protected function checkObstruction(float $x, float $y, float $z) : bool{
		$world = $this->getWorld();
		if(!$world->getCollisionRegion($this->boundingBox)->collides($this->boundingBox)){
			return false;
		}

		$floorX = (int) floor($x);
		$floorY = (int) floor($y);
		$floorZ = (int) floor($z);

		$diffX = $x - $floorX;
		$diffY = $y - $floorY;
		$diffZ = $z - $floorZ;

		if($world->getBlockAt($floorX, $floorY, $floorZ)->isSolid()){
			$westNonSolid = !$world->getBlockAt($floorX - 1, $floorY, $floorZ)->isSolid();
			$eastNonSolid = !$world->getBlockAt($floorX + 1, $floorY, $floorZ)->isSolid();
			$downNonSolid = !$world->getBlockAt($floorX, $floorY - 1, $floorZ)->isSolid();
			$upNonSolid = !$world->getBlockAt($floorX, $floorY + 1, $floorZ)->isSolid();
			$northNonSolid = !$world->getBlockAt($floorX, $floorY, $floorZ - 1)->isSolid();
			$southNonSolid = !$world->getBlockAt($floorX, $floorY, $floorZ + 1)->isSolid();

			$direction = -1;
			$limit = 9999;

			if($westNonSolid){
				$limit = $diffX;
				$direction = Facing::WEST;
			}

			if($eastNonSolid && 1 - $diffX < $limit){
				$limit = 1 - $diffX;
				$direction = Facing::EAST;
			}

			if($downNonSolid && $diffY < $limit){
				$limit = $diffY;
				$direction = Facing::DOWN;
			}

			if($upNonSolid && 1 - $diffY < $limit){
				$limit = 1 - $diffY;
				$direction = Facing::UP;
			}

			if($northNonSolid && $diffZ < $limit){
				$limit = $diffZ;
				$direction = Facing::NORTH;
			}

			if($southNonSolid && 1 - $diffZ < $limit){
				$direction = Facing::SOUTH;
			}

			if($direction === -1){
				return false;
			}

			$force = Utils::getRandomFloat() * 0.2 + 0.1;

			$this->motion = match($direction){
				Facing::WEST => $this->motion->withComponents(-$force, null, null),
				Facing::EAST => $this->motion->withComponents($force, null, null),
				Facing::DOWN => $this->motion->withComponents(null, -$force, null),
				Facing::UP => $this->motion->withComponents(null, $force, null),
				Facing::NORTH => $this->motion->withComponents(null, null, -$force),
				Facing::SOUTH => $this->motion->withComponents(null, null, $force),
			};
			return true;
		}

		return false;
	}

	public function getHorizontalFacing() : int{
		return Physics::horizontalFacing($this->location->yaw);
	}

	public function getDirectionVector() : Vector3{
		return VectorMath::getDirection3D($this->location->yaw, $this->location->pitch);
	}

	public function getDirectionPlane() : Vector2{
		return Physics::directionPlane($this->location->yaw);
	}

	/**
	 * Called from onUpdate() on the first tick of a new entity. This is called before any movement processing or
	 * main ticking logic. Use this to fire any events related to spawning the entity.
	 */
	protected function onFirstUpdate(int $currentTick) : void{
		(new EntitySpawnEvent($this))->call();
	}

	public function onUpdate(int $currentTick) : bool{
		if($this->closed){
			return false;
		}

		$tickDiff = $currentTick - $this->lastUpdate;
		if($tickDiff <= 0){
			if(!$this->justCreated){
				$this->server->getLogger()->debug("Expected tick difference of at least 1, got $tickDiff for " . get_class($this));
			}

			return true;
		}

		$this->lastUpdate = $currentTick;

		if($this->justCreated){
			$this->onFirstUpdate($currentTick);
		}

		if(!$this->isAlive()){
			if($this->onDeathUpdate($tickDiff)){
				$this->flagForDespawn();
			}

			return true;
		}

		$scope = $this->pulse->start();

		if($this->hasMovementUpdate()){
			$this->tryChangeMovement();

			$this->motion = $this->motion->withComponents(
				abs($this->motion->x) <= self::MOTION_THRESHOLD ? 0 : null,
				abs($this->motion->y) <= self::MOTION_THRESHOLD ? 0 : null,
				abs($this->motion->z) <= self::MOTION_THRESHOLD ? 0 : null
			);

			if(floatval($this->motion->x) !== 0.0 || floatval($this->motion->y) !== 0.0 || floatval($this->motion->z) !== 0.0){
				$this->move($this->motion->x, $this->motion->y, $this->motion->z);
			}

			$this->forceMovementUpdate = false;
		}

		$this->updateMovement();

		$entityBaseTickScope = PulseZones::$entityBaseTick->start();
		$hasUpdate = $this->entityBaseTick($tickDiff);
		PulseZones::$entityBaseTick->stop($entityBaseTickScope);

		$this->pulse->stop($scope);

		return ($hasUpdate || $this->hasMovementUpdate());
	}

	final public function scheduleUpdate() : void{
		if($this->closed){
			throw new \LogicException("Cannot schedule update on garbage entity " . get_class($this));
		}
		$this->getWorld()->updateEntities[$this->id] = $this;
	}

	public function onNearbyBlockChange() : void{
		$this->setForceMovementUpdate();
		$this->scheduleUpdate();
	}

	/**
	 * Called when a random update is performed on the chunk the entity is in. This happens when the chunk is within the
	 * ticking chunk range of a player (or chunk loader).
	 */
	public function onRandomUpdate() : void{
		$this->scheduleUpdate();
	}

	/**
	 * Flags the entity as needing a movement update on the next tick. Setting this forces a movement update even if the
	 * entity's motion is zero. Used to trigger movement updates when blocks change near entities.
	 */
	final public function setForceMovementUpdate(bool $value = true) : void{
		$this->forceMovementUpdate = $value;

		$this->blocksAround = null;
	}

	/**
	 * Returns whether the entity needs a movement update on the next tick.
	 */
	public function hasMovementUpdate() : bool{
		return (
			$this->forceMovementUpdate ||
			floatval($this->motion->x) !== 0.0 ||
			floatval($this->motion->y) !== 0.0 ||
			floatval($this->motion->z) !== 0.0 ||
			!$this->onGround
		);
	}

	public function getFallDistance() : float{ return $this->fallDistance; }

	public function setFallDistance(float $fallDistance) : void{
		$this->fallDistance = $fallDistance;
	}

	public function resetFallDistance() : void{
		$this->fallDistance = 0.0;
	}

	protected function updateFallState(float $distanceThisTick, bool $onGround) : ?float{
		if($distanceThisTick < $this->fallDistance){
			//we've fallen some distance (distanceThisTick is negative)
			//or we ascended back towards where fall distance was measured from initially (distanceThisTick is positive but less than existing fallDistance)
			$this->fallDistance -= $distanceThisTick;
		}else{
			//we ascended past the apex where fall distance was originally being measured from
			//reset it so it will be measured starting from the new, higher position
			$this->fallDistance = 0;
		}
		if($onGround && $this->fallDistance > 0){
			$newVerticalVelocity = $this->onHitGround();
			$this->resetFallDistance();
			return $newVerticalVelocity;
		}
		return null;
	}

	/**
	 * Called when a falling entity hits the ground.
	 */
	protected function onHitGround() : ?float{
		return null;
	}

	public function getEyeHeight() : float{
		return $this->size->getEyeHeight();
	}

	public function getEyePos() : Vector3{
		return new Vector3($this->location->x, $this->location->y + $this->getEyeHeight(), $this->location->z);
	}

	public function onCollideWithPlayer(Player $player) : void{

	}

	/**
	 * Called when interacted or tapped by a Player. Returns whether something happened as a result of the interaction.
	 */
	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		return false;
	}

	public function isUnderwater() : bool{
		$block = $this->getWorld()->getBlockAt((int) floor($this->location->x), $blockY = (int) floor($y = ($this->location->y + $this->getEyeHeight())), (int) floor($this->location->z));

		if($block instanceof Water){
			$f = ($blockY + 1) - ($block->getFluidHeightPercent() - 0.1111111);
			return $y < $f;
		}

		return false;
	}

	public function isInsideOfSolid() : bool{
		$block = $this->getWorld()->getBlockAt((int) floor($this->location->x), (int) floor($y = ($this->location->y + $this->getEyeHeight())), (int) floor($this->location->z));

		return $block->isSolid() && !$block->isTransparent() && $block->collidesWithBB($this->getBoundingBox());
	}

	/** @internal Quark redstone piston movement fast path. */
	public function moveByPiston(float $dx, float $dy, float $dz) : void{
		$this->move($dx, $dy, $dz);
		$this->updateMovement();
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		$this->blocksAround = null;

		$entityMoveScope = PulseZones::$entityMove->start();
		$entityMoveCollisionScope = PulseZones::$entityMoveCollision->start();

		$wantedX = $dx;
		$wantedY = $dy;
		$wantedZ = $dz;

		if($this->keepMovement){
			$this->boundingBox->offset($dx, $dy, $dz);
		}else{
			assert(abs($dx) <= 20 && abs($dy) <= 20 && abs($dz) <= 20, "Movement distance is excessive: dx=$dx, dy=$dy, dz=$dz");

			$stepHeight = $this->getStepHeight();
			try{
				$region = $this->getWorld()->getCollisionRegion(CollisionSolver::queryBox($this->boundingBox, $dx, $dy, $dz, $stepHeight));
				$result = CollisionSolver::move($region, $this->boundingBox, $dx, $dy, $dz, $stepHeight, $this->onGround);
			}catch(\ValueError | CollisionDataException $e){
				//collision data can't cover this move, so stay put
				$this->getWorld()->getLogger()->debug("Movement of " . get_class($this) . " blocked: " . $e->getMessage());
				$dx = $dy = $dz = 0.0;
				$result = null;
			}

			$this->ySize *= self::STEP_CLIP_MULTIPLIER;
			if($result !== null){
				$dx = $result->dx;
				$dy = $result->dy;
				$dz = $result->dz;
				if($result->stepped){
					$this->ySize += $dy;
				}
				$this->boundingBox = $result->boundingBox;
			}
		}
		PulseZones::$entityMoveCollision->stop($entityMoveCollisionScope);

		$this->location = new Location(
			($this->boundingBox->minX + $this->boundingBox->maxX) / 2,
			$this->boundingBox->minY - $this->ySize,
			($this->boundingBox->minZ + $this->boundingBox->maxZ) / 2,
			$this->location->world,
			$this->location->yaw,
			$this->location->pitch
		);

		$this->getWorld()->onEntityMoved($this);
		$this->checkBlockIntersections();
		$this->checkGroundState($wantedX, $wantedY, $wantedZ, $dx, $dy, $dz);
		$postFallVerticalVelocity = $this->updateFallState($dy, $this->onGround);

		$this->motion = $this->motion->withComponents(
			$wantedX !== $dx ? 0 : null,
			$postFallVerticalVelocity ?? ($wantedY !== $dy ? 0 : null),
			$wantedZ !== $dz ? 0 : null
		);

		//TODO: vehicle collision events (first we need to spawn them!)

		PulseZones::$entityMove->stop($entityMoveScope);
	}

	public function setStepHeight(float $stepHeight) : void{
		$this->stepHeight = $stepHeight;
	}

	public function getStepHeight() : float{
		return $this->stepHeight;
	}

	protected function checkGroundState(float $wantedX, float $wantedY, float $wantedZ, float $dx, float $dy, float $dz) : void{
		$this->isCollidedVertically = $wantedY !== $dy;
		$this->isCollidedHorizontally = ($wantedX !== $dx || $wantedZ !== $dz);
		$this->isCollided = ($this->isCollidedHorizontally || $this->isCollidedVertically);
		$this->onGround = ($wantedY !== $dy && $wantedY < 0);
	}

	/**
	 * Yields all the blocks whose full-cube areas are intersected by the entity's AABB.
	 *
	 * @phpstan-return \Generator<int, Block, void, void>
	 */
	protected function getBlocksIntersected(float $inset) : \Generator{
		$minX = (int) floor($this->boundingBox->minX + $inset);
		$minY = (int) floor($this->boundingBox->minY + $inset);
		$minZ = (int) floor($this->boundingBox->minZ + $inset);
		$maxX = (int) floor($this->boundingBox->maxX - $inset);
		$maxY = (int) floor($this->boundingBox->maxY - $inset);
		$maxZ = (int) floor($this->boundingBox->maxZ - $inset);

		$world = $this->getWorld();

		for($z = $minZ; $z <= $maxZ; ++$z){
			for($x = $minX; $x <= $maxX; ++$x){
				for($y = $minY; $y <= $maxY; ++$y){
					yield $world->getBlockAt($x, $y, $z);
				}
			}
		}
	}

	/**
	 * @return Block[]
	 */
	protected function getBlocksAroundWithEntityInsideActions() : array{
		if($this->blocksAround === null){
			$this->blocksAround = [];

			$inset = 0.001; //Offset against floating-point errors
			$bb = $this->boundingBox;
			$maxX = (int) floor($bb->maxX - $inset);
			$maxY = (int) floor($bb->maxY - $inset);
			$maxZ = (int) floor($bb->maxZ - $inset);
			$world = $this->getWorld();
			//most of the space around an entity is air, so only build blocks whose state has inside actions
			$entityCollision = RuntimeBlockStateRegistry::getInstance()->entityCollision;
			for($z = (int) floor($bb->minZ + $inset); $z <= $maxZ; ++$z){
				for($x = (int) floor($bb->minX + $inset); $x <= $maxX; ++$x){
					for($y = (int) floor($bb->minY + $inset); $y <= $maxY; ++$y){
						$stateId = $world->getBlockStateIdAt($x, $y, $z);
						if($stateId !== null && isset($entityCollision[$stateId]) && ($block = $world->getBlockAt($x, $y, $z))->hasEntityCollision()){
							$this->blocksAround[] = $block;
						}
					}
				}
			}
		}

		return $this->blocksAround;
	}

	/**
	 * Returns whether this entity can be moved by currents in liquids.
	 */
	public function canBeMovedByCurrents() : bool{
		return true;
	}

	protected function checkBlockIntersections() : void{
		$this->checkBlockIntersectionsNextTick = false;
		$vectors = [];

		foreach($this->getBlocksAroundWithEntityInsideActions() as $block){
			if(!$block->onEntityInside($this)){
				$this->blocksAround = null;
			}
			if(($v = $block->addVelocityToEntity($this)) !== null){
				$vectors[] = $v;
			}
		}

		if(count($vectors) > 0){
			$vector = Vector3::sum(...$vectors);
			if($vector->lengthSquared() > 0){
				$d = 0.014;
				$this->motion = $this->motion->addVector($vector->normalize()->multiply($d));
			}
		}
	}

	public function getPosition() : Position{
		return $this->location->asPosition();
	}

	public function getLocation() : Location{
		return $this->location->asLocation();
	}

	public function getWorld() : World{
		return $this->location->getWorld();
	}

	protected function setPosition(Vector3 $pos) : bool{
		if($this->closed){
			return false;
		}

		$oldWorld = $this->getWorld();
		$newWorld = $pos instanceof Position ? $pos->getWorld() : $oldWorld;
		if($oldWorld !== $newWorld){
			$previousLocation = $this->location;
			$this->despawnFromAll();
			if($this->isClosed() || $this->location !== $previousLocation || !$newWorld->isLoaded()){
				return false;
			}
			$oldWorld->removeEntity($this);
		}

		$this->location = Location::fromObject(
			$pos,
			$newWorld,
			$this->location->yaw,
			$this->location->pitch
		);

		$this->recalculateBoundingBox();

		$this->blocksAround = null;

		if($oldWorld !== $newWorld){
			$newWorld->addEntity($this);
		}else{
			$newWorld->onEntityMoved($this);
		}

		return true;
	}

	public function setRotation(float $yaw, float $pitch) : void{
		Utils::checkFloatNotInfOrNaN("yaw", $yaw);
		Utils::checkFloatNotInfOrNaN("pitch", $pitch);
		$this->location->yaw = $yaw;
		$this->location->pitch = $pitch;
		$this->scheduleUpdate();
	}

	protected function setPositionAndRotation(Vector3 $pos, float $yaw, float $pitch) : bool{
		if($this->setPosition($pos)){
			$this->setRotation($yaw, $pitch);

			return true;
		}

		return false;
	}

	protected function resetLastMovements() : void{
		$this->lastLocation = $this->location->asLocation();
		$this->lastMotion = clone $this->motion;
	}

	public function getMotion() : Vector3{
		return clone $this->motion;
	}

	public function setMotion(Vector3 $motion) : bool{
		Utils::checkVector3NotInfOrNaN($motion);
		if(!$this->justCreated){
			$ev = new EntityMotionEvent($this, $motion);
			$ev->call();
			if($ev->isCancelled()){
				return false;
			}
		}

		$this->motion = clone $motion;

		if(!$this->justCreated){
			$this->updateMovement();
		}

		return true;
	}

	/**
	 * Adds the given values to the entity's motion vector.
	 */
	public function addMotion(float $x, float $y, float $z) : void{
		Utils::checkFloatNotInfOrNaN("x", $x);
		Utils::checkFloatNotInfOrNaN("y", $y);
		Utils::checkFloatNotInfOrNaN("z", $z);
		$this->motion = $this->motion->add($x, $y, $z);
	}

	public function isOnGround() : bool{
		return $this->onGround;
	}

	/**
	 * @param Vector3|Position|Location $pos
	 */
	public function teleport(Vector3 $pos, ?float $yaw = null, ?float $pitch = null) : bool{
		Utils::checkVector3NotInfOrNaN($pos);
		if($this->closed || ($pos instanceof Position && !$pos->isValid())){
			return false;
		}
		if($pos instanceof Location){
			$yaw = $yaw ?? $pos->yaw;
			$pitch = $pitch ?? $pos->pitch;
		}
		if($yaw !== null){
			Utils::checkFloatNotInfOrNaN("yaw", $yaw);
		}
		if($pitch !== null){
			Utils::checkFloatNotInfOrNaN("pitch", $pitch);
		}

		$from = $this->location->asPosition();
		$fromWorld = $from->getWorld();
		$to = Position::fromObject($pos, $pos instanceof Position ? $pos->getWorld() : $fromWorld);
		$ev = new EntityTeleportEvent($this, $from, $to);
		$ev->call();
		if($ev->isCancelled()){
			return false;
		}
		$pos = $ev->getTo();
		if($this->isClosed() || !$pos->isValid()){
			return false;
		}
		$this->ySize = 0;

		$previousLocation = $this->location;
		$this->setMotion(new Vector3(0, 0, 0));
		if($this->location !== $previousLocation || !$pos->isValid()){
			return false;
		}
		if($this->setPositionAndRotation($pos, $yaw ?? $this->location->yaw, $pitch ?? $this->location->pitch)){
			$this->resetFallDistance();
			$this->setForceMovementUpdate();

			$this->updateMovement(true);
			if($fromWorld !== $this->getWorld()){
				//the move despawned it from the old world's viewers, and nothing else spawns it to the new one's
				$this->spawnToAll();
			}

			return true;
		}

		return false;
	}

	public function getId() : int{
		return $this->id;
	}

	/**
	 * @return Player[]
	 */
	public function getViewers() : array{
		return $this->hasSpawned;
	}

	abstract public function getNetworkTypeId() : string;

	/**
	 * Called by spawnTo() to send whatever packets needed to spawn the entity to the client.
	 */
	protected function sendSpawnPacket(Player $player) : void{
		$tick = $this->server->getTick();
		if(self::$spawnPacketsTick !== $tick){
			self::$spawnPackets = [];
			self::$spawnPacketsTick = $tick;
		}
		$player->getNetworkSession()->sendDataPacket(self::$spawnPackets[$this->id] ??= EncodedPacket::of($this->spawnPacket()));
	}

	protected function spawnPacket() : AddActorPacket{
		$attributes = [];
		foreach($this->attributeMap->getAll() as $attribute){
			$attributes[] = new NetworkAttribute($attribute->getId(), $attribute->getMinValue(), $attribute->getMaxValue(), $attribute->getValue());
		}
		return AddActorPacket::create(
			$this->getId(), //TODO: actor unique ID
			$this->getId(),
			$this->getNetworkTypeId(),
			$this->getOffsetPosition($this->location->asVector3()),
			$this->getMotion(),
			$this->location->pitch,
			$this->location->yaw,
			$this->location->yaw, //TODO: head yaw
			$this->location->yaw, //TODO: body yaw (wtf mojang?)
			$attributes,
			$this->getAllNetworkData(),
			new PropertySyncData([], []),
			[], //TODO: entity links
			null
		);
	}

	public function spawnTo(Player $player) : void{
		$id = spl_object_id($player);
		//TODO: this will cause some visible lag during chunk resends; if the player uses a spawn egg in a chunk, the
		//created entity won't be visible until after the resend arrives. However, this is better than possibly crashing
		//the player by sending them entities too early.
		if(!isset($this->hasSpawned[$id]) && $player->getWorld() === $this->getWorld() && $player->hasReceivedChunk($this->location->getFloorX() >> Chunk::COORD_BIT_SIZE, $this->location->getFloorZ() >> Chunk::COORD_BIT_SIZE)){
			//moves queued so far were meant for the old viewers only
			$this->flushMovement();
			$this->hasSpawned[$id] = $player;

			$this->sendSpawnPacket($player);
		}
	}

	public function spawnToAll() : void{
		if($this->closed){
			return;
		}
		foreach($this->getWorld()->getViewersForPosition($this->location) as $player){
			$this->spawnTo($player);
		}
	}

	public function respawnToAll() : void{
		$this->flushMovement();
		foreach($this->hasSpawned as $key => $player){
			unset($this->hasSpawned[$key]);
			$this->spawnTo($player);
		}
	}

	/**
	 * @deprecated WARNING: This function DOES NOT permanently hide the entity from the player. As soon as the entity or
	 * player moves, the player will once again be able to see the entity.
	 */
	public function despawnFrom(Player $player, bool $send = true) : void{
		$id = spl_object_id($player);
		if(isset($this->hasSpawned[$id])){
			$this->flushMovement();
			if(!isset($this->hasSpawned[$id])){
				return;
			}
			unset($this->hasSpawned[$id]);
			if($send){
				$player->getNetworkSession()->getEntityEventBroadcaster()->onEntityRemoved([$player->getNetworkSession()], $this);
			}
		}
	}

	/**
	 * @deprecated WARNING: This function DOES NOT permanently hide the entity from viewers. As soon as the entity or
	 * player moves, viewers will once again be able to see the entity.
	 */
	public function despawnFromAll() : void{
		$this->flushMovement();
		$viewers = $this->hasSpawned;
		$this->hasSpawned = [];
		NetworkBroadcastUtils::broadcastEntityEvent(
			$viewers,
			fn(EntityEventBroadcaster $broadcaster, array $recipients) => $broadcaster->onEntityRemoved($recipients, $this)
		);
	}

	/**
	 * Returns the item that players will equip when middle-clicking on this entity.
	 */
	public function getPickedItem() : ?Item{
		return null;
	}

	/**
	 * Flags the entity to be removed from the world on the next tick.
	 */
	public function flagForDespawn() : void{
		$this->needsDespawn = true;
		$this->scheduleUpdate();
	}

	public function isFlaggedForDespawn() : bool{
		return $this->needsDespawn;
	}

	/**
	 * Returns whether the entity has been "closed".
	 */
	public function isClosed() : bool{
		return $this->closed;
	}

	/**
	 * Closes the entity and frees attached references.
	 *
	 * WARNING: Entities are unusable after this has been executed!
	 */
	final public function close() : void{
		if($this->closeInFlight){
			return;
		}

		if(!$this->closed){
			$this->closeInFlight = true;
			try{
				try{
					(new EntityDespawnEvent($this))->call();
				}finally{
					$this->onDispose();
					$this->closed = true;
					$this->destroyCycles();
				}
			}finally{
				$this->closeInFlight = false;
			}
		}
	}

	/**
	 * Called when the entity is disposed to clean up things like viewers. This SHOULD NOT destroy internal state,
	 * because it may be needed by descendent classes.
	 */
	protected function onDispose() : void{
		$this->despawnFromAll();
		if($this->location->isValid()){
			$this->getWorld()->removeEntity($this);
		}
	}

	/**
	 * Called when the entity is disposed, after all events have been fired. This should be used to perform destructive
	 * circular object references and things which could impact memory usage.
	 *
	 * It is expected that the object is unusable after this is called.
	 */
	protected function destroyCycles() : void{
		$this->lastDamageCause = null;
	}

	/**
	 * @param Player[]|null           $targets
	 * @param MetadataProperty[]|null $data    Properly formatted entity data, defaults to everything
	 *
	 * @phpstan-param array<int, MetadataProperty>|null $data
	 */
	public function sendData(?array $targets, ?array $data = null) : void{
		$targets = $targets ?? $this->hasSpawned;
		$data = $data ?? $this->getAllNetworkData();

		NetworkBroadcastUtils::broadcastEntityEvent($targets, fn(EntityEventBroadcaster $broadcaster, array $recipients) => $broadcaster->syncActorData($recipients, $this, $data));
	}

	/**
	 * @return MetadataProperty[]
	 * @phpstan-return array<int, MetadataProperty>
	 */
	final protected function getDirtyNetworkData() : array{
		if($this->networkPropertiesDirty){
			$this->syncNetworkData($this->networkProperties);
			$this->networkPropertiesDirty = false;
		}
		return $this->networkProperties->getDirty();
	}

	/**
	 * @return MetadataProperty[]
	 * @phpstan-return array<int, MetadataProperty>
	 */
	final protected function getAllNetworkData() : array{
		if($this->networkPropertiesDirty){
			$this->syncNetworkData($this->networkProperties);
			$this->networkPropertiesDirty = false;
		}
		return $this->networkProperties->getAll();
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		$properties->setByte(EntityMetadataProperties::ALWAYS_SHOW_NAMETAG, $this->alwaysShowNameTag ? 1 : 0);
		$properties->setFloat(EntityMetadataProperties::BOUNDING_BOX_HEIGHT, $this->size->getHeight() / $this->scale);
		$properties->setFloat(EntityMetadataProperties::BOUNDING_BOX_WIDTH, $this->size->getWidth() / $this->scale);
		$properties->setFloat(EntityMetadataProperties::SCALE, $this->scale);
		$properties->setLong(EntityMetadataProperties::LEAD_HOLDER_EID, -1);
		$properties->setLong(EntityMetadataProperties::OWNER_EID, $this->ownerId ?? -1);
		$properties->setLong(EntityMetadataProperties::TARGET_EID, $this->targetId ?? 0);
		$properties->setString(EntityMetadataProperties::NAMETAG, $this->nameTag);
		$properties->setString(EntityMetadataProperties::SCORE_TAG, $this->scoreTag);
		$properties->setByte(EntityMetadataProperties::COLOR, 0);

		$properties->setGenericFlag(EntityMetadataFlags::AFFECTED_BY_GRAVITY, $this->gravityEnabled);
		$properties->setGenericFlag(EntityMetadataFlags::CAN_CLIMB, $this->canClimb);
		$properties->setGenericFlag(EntityMetadataFlags::CAN_SHOW_NAMETAG, $this->nameTagVisible);
		$properties->setGenericFlag(EntityMetadataFlags::HAS_COLLISION, true);
		$properties->setGenericFlag(EntityMetadataFlags::NO_AI, $this->noClientPredictions);
		$properties->setGenericFlag(EntityMetadataFlags::INVISIBLE, $this->invisible);
		$properties->setGenericFlag(EntityMetadataFlags::SILENT, $this->silent);
		$properties->setGenericFlag(EntityMetadataFlags::ONFIRE, $this->isOnFire());
		$properties->setGenericFlag(EntityMetadataFlags::WALLCLIMBING, $this->canClimbWalls);
	}

	/**
	 * @param Player[]|null $targets
	 */
	public function broadcastAnimation(Animation $animation, ?array $targets = null) : void{
		NetworkBroadcastUtils::broadcastPackets($targets ?? $this->getViewers(), $animation->encode());
	}

	/**
	 * Broadcasts a sound caused by the entity. If the entity is considered "silent", the sound will be dropped.
	 * @param Player[]|null $targets
	 */
	public function broadcastSound(Sound $sound, ?array $targets = null) : void{
		if(!$this->silent){
			$this->getWorld()->addSound($this->location->asVector3(), $sound, $targets ?? $this->getViewers());
		}
	}

	public function __destruct(){
		$this->close();
	}

	public function __toString(){
		return (new \ReflectionClass($this))->getShortName() . "(" . $this->getId() . ")";
	}
}
