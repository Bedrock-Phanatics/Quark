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

namespace quark\entity\projectile;

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use quark\block\Block;
use quark\data\SavedDataLoadingException;
use quark\entity\Entity;
use quark\entity\Living;
use quark\entity\Location;
use quark\entity\object\EndCrystal;
use quark\event\entity\EntityCombustByEntityEvent;
use quark\event\entity\EntityDamageByChildEntityEvent;
use quark\event\entity\EntityDamageByEntityEvent;
use quark\event\entity\EntityDamageEvent;
use quark\event\entity\ProjectileHitBlockEvent;
use quark\event\entity\ProjectileHitEntityEvent;
use quark\event\entity\ProjectileHitEvent;
use quark\math\AxisAlignedBB;
use quark\math\collision\CollisionDataException;
use quark\math\collision\Raycast;
use quark\math\physics\Physics;
use quark\math\RayTraceResult;
use quark\math\Vector3;
use quark\math\VoxelRayTrace;
use quark\player\Player;
use quark\pulse\internal\PulseZones;
use quark\utils\AssumptionFailedError;
use function abs;
use function ceil;
use function count;
use function max;
use function min;

abstract class Projectile extends Entity{
	/** VoxelRayTrace throws past 4194304 voxels, this leaves room for float slack */
	private const MAX_FALLBACK_TRACE = (1 << 22) - 8;

	private const TAG_STUCK_ON_BLOCK_POS = "StuckToBlockPos";
	private const TAG_DAMAGE = "damage"; //TAG_Double
	private const TAG_TILE_X = "tileX"; //TAG_Int
	private const TAG_TILE_Y = "tileY"; //TAG_Int
	private const TAG_TILE_Z = "tileZ"; //TAG_Int

	private ?Player $pendingFeedbackVictim = null;
	private ?Player $pendingFeedbackOwner = null;

	/**
	 * Whether the native raycast can stand in for calculateInterceptWithBlock()
	 * @var bool[]
	 * @phpstan-var array<class-string<Projectile>, bool>
	 */
	private static array $tracesBlockShapes = [];

	protected float $damage = 0.0;
	protected ?Vector3 $blockHit = null;

	public function __construct(Location $location, ?Entity $shootingEntity, ?CompoundTag $nbt = null){
		parent::__construct($location, $nbt);
		if($shootingEntity !== null){
			$this->setOwningEntity($shootingEntity);
		}
	}

	public function attack(EntityDamageEvent $source) : void{
		if($source->getCause() === EntityDamageEvent::CAUSE_VOID){
			parent::attack($source);
		}
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);

		$this->setMaxHealth(1);
		$this->setHealth(1);
		$this->damage = $nbt->getDouble(self::TAG_DAMAGE, $this->damage);

		if(($stuckOnBlockPosTag = $nbt->getListTag(self::TAG_STUCK_ON_BLOCK_POS, IntTag::class)) !== null){
			if(count($stuckOnBlockPosTag) !== 3){
				throw new SavedDataLoadingException(self::TAG_STUCK_ON_BLOCK_POS . " tag should be a list of 3 TAG_Int");
			}

			$values = $stuckOnBlockPosTag->getValue();

			$this->blockHit = new Vector3($values[0]->getValue(), $values[1]->getValue(), $values[2]->getValue());
		}elseif(($tileXTag = $nbt->getTag(self::TAG_TILE_X)) instanceof IntTag && ($tileYTag = $nbt->getTag(self::TAG_TILE_Y)) instanceof IntTag && ($tileZTag = $nbt->getTag(self::TAG_TILE_Z)) instanceof IntTag){
			$this->blockHit = new Vector3($tileXTag->getValue(), $tileYTag->getValue(), $tileZTag->getValue());
		}
	}

	public function canCollideWith(Entity $entity) : bool{
		return ($entity instanceof Living || $entity instanceof EndCrystal) && !$this->onGround;
	}

	public function canBeCollidedWith() : bool{
		return false;
	}

	/**
	 * Returns the base damage applied on collision. This is multiplied by the projectile's speed to give a result
	 * damage.
	 */
	public function getBaseDamage() : float{
		return $this->damage;
	}

	/**
	 * Sets the base amount of damage applied by the projectile.
	 */
	public function setBaseDamage(float $damage) : void{
		$this->damage = $damage;
	}

	/**
	 * Returns the amount of damage this projectile will deal to the entity it hits.
	 */
	public function getResultDamage() : int{
		return (int) ceil($this->damage);
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();

		$nbt->setDouble(self::TAG_DAMAGE, $this->damage);

		if($this->blockHit !== null){
			$nbt->setTag(self::TAG_STUCK_ON_BLOCK_POS, new ListTag([
				new IntTag($this->blockHit->getFloorX()),
				new IntTag($this->blockHit->getFloorY()),
				new IntTag($this->blockHit->getFloorZ())
			]));
		}

		return $nbt;
	}

	protected function applyDragBeforeGravity() : bool{
		return true;
	}

	public function onNearbyBlockChange() : void{
		if($this->blockHit !== null && $this->getWorld()->isInLoadedTerrain($this->blockHit)){
			$blockHit = $this->getWorld()->getBlock($this->blockHit);
			if(!$blockHit->collidesWithBB($this->getBoundingBox()->expandedCopy(0.001, 0.001, 0.001))){
				$this->blockHit = null;
			}
		}

		parent::onNearbyBlockChange();
	}

	public function hasMovementUpdate() : bool{
		return $this->blockHit === null && parent::hasMovementUpdate();
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		$this->blocksAround = null;

		$projectileMoveScope = PulseZones::$projectileMove->start();
		$projectileMoveRayTraceScope = PulseZones::$projectileMoveRayTrace->start();

		$start = $this->location->asVector3();
		$end = $start->add($dx, $dy, $dz);

		$hitResult = null;

		$world = $this->getWorld();
		$traced = false;
		if(self::$tracesBlockShapes[static::class] ??= (new \ReflectionMethod($this, "calculateInterceptWithBlock"))->getDeclaringClass()->getName() === self::class){
			try{
				$hit = Raycast::blocks($world->getCollisionRegion(new AxisAlignedBB(
					min($start->x, $end->x), min($start->y, $end->y), min($start->z, $end->z),
					max($start->x, $end->x), max($start->y, $end->y), max($start->z, $end->z)
				)), $start, $end);
				$traced = true;
				if($hit !== null){
					$end = $hit->hitVector;
					$hitResult = [$world->getBlockAt($hit->blockX, $hit->blockY, $hit->blockZ), $hit];
				}
			}catch(\ValueError | CollisionDataException){
				//collision data can't cover this ray, the PHP trace below still can
			}
		}
		if(!$traced && abs($dx) + abs($dy) + abs($dz) < self::MAX_FALLBACK_TRACE){
			foreach(VoxelRayTrace::betweenPoints($start, $end) as $vector3){
				$block = $world->getBlockAt($vector3->x, $vector3->y, $vector3->z);

				$blockHitResult = $this->calculateInterceptWithBlock($block, $start, $end);
				if($blockHitResult !== null){
					$end = $blockHitResult->hitVector;
					$hitResult = [$block, $blockHitResult];
					break;
				}
			}
		}

		$newDiff = $end->subtractVector($start);
		$owningEntityId = null;
		$candidates = [];
		$boxes = [];
		foreach($world->getCollidingEntities($this->boundingBox->addCoord($newDiff->x, $newDiff->y, $newDiff->z)->expand(1, 1, 1), $this) as $entity){
			if($this->ticksLived < 5 && $entity->getId() === ($owningEntityId ??= $this->getOwningEntityId())){
				continue;
			}
			$candidates[] = $entity;
			$boxes[] = $entity->boundingBox;
		}
		if(count($boxes) !== 0 && ($entityHit = Raycast::boxes($start, $end, $boxes, 0.3)) !== null){
			[$index, $entityHitResult] = $entityHit;
			$hitResult = [$candidates[$index] ?? throw new AssumptionFailedError("Raycast::boxes() returned a key it was not given"), $entityHitResult];
			$end = $entityHitResult->hitVector;
		}

		PulseZones::$projectileMoveRayTrace->stop($projectileMoveRayTraceScope);

		$this->location = Location::fromObject(
			$end,
			$this->location->world,
			$this->location->yaw,
			$this->location->pitch
		);
		$this->recalculateBoundingBox();

		if($hitResult !== null){
			[$objectHit, $rayTraceResult] = $hitResult;
			$this->processCollision($objectHit, $rayTraceResult);
		}else{
			$this->isCollided = $this->onGround = false;
			$this->blockHit = null;

			[$yaw, $pitch] = Physics::motionRotation($this->motion);
			$this->setRotation($yaw, $pitch);
		}

		$world->onEntityMoved($this);
		$this->checkBlockIntersections();

		PulseZones::$projectileMove->stop($projectileMoveScope);
	}

	private function processCollision(Block|Entity $objectHit, RayTraceResult $hitResult) : void{
		$motionBeforeHit = clone $this->motion;
		$event = $objectHit instanceof Entity
			? new ProjectileHitEntityEvent($this, $hitResult, $objectHit)
			: new ProjectileHitBlockEvent($this, $hitResult, $objectHit);

		$event->call();
		$this->onHit($event);

		$this->pendingFeedbackOwner = null;
		$this->pendingFeedbackVictim = null;
		try{
			if($objectHit instanceof Entity){
				$this->onHitEntity($objectHit, $hitResult);
			}else{
				$this->onHitBlock($objectHit, $hitResult);
			}
		}finally{
			$feedbackOwner = $this->pendingFeedbackOwner;
			$feedbackVictim = $this->pendingFeedbackVictim;
			$this->pendingFeedbackOwner = $this->pendingFeedbackVictim = null;
		}

		if($feedbackOwner?->isConnected() === true){
			$feedbackOwner->getNetworkSession()->flushLatencySensitiveOutput();
		}
		if($feedbackVictim?->isConnected() === true){
			$feedbackVictim->getNetworkSession()->flushLatencySensitiveOutput(true);
		}

		$this->isCollided = $this->onGround = true;
		if($motionBeforeHit->equals($this->motion)){
			$this->motion = Vector3::zero();
		}
	}

	/**
	 * Called by move() when raytracing blocks to discover whether the block should be considered as a point of impact.
	 * This can be overridden by other projectiles to allow altering the blocks which are collided with (for example
	 * some projectiles collide with any non-air block).
	 *
	 * @return RayTraceResult|null the result of the ray trace if successful, or null if no interception is found.
	 */
	protected function calculateInterceptWithBlock(Block $block, Vector3 $start, Vector3 $end) : ?RayTraceResult{
		return $block->calculateIntercept($start, $end);
	}

	/**
	 * Called when the projectile hits something. Override this to perform non-target-specific effects when the
	 * projectile hits something.
	 */
	protected function onHit(ProjectileHitEvent $event) : void{

	}

	/**
	 * Called when the projectile collides with an Entity.
	 */
	protected function onHitEntity(Entity $entityHit, RayTraceResult $hitResult) : void{
		$damage = $this->getResultDamage();

		if($damage >= 0){
			$owner = $this->getOwningEntity();
			if($owner === null){
				$ev = new EntityDamageByEntityEvent($this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, $damage);
			}else{
				$ev = new EntityDamageByChildEntityEvent($owner, $this, $entityHit, EntityDamageEvent::CAUSE_PROJECTILE, $damage);
			}

			if(
				$this instanceof Arrow && ($punch = $this->getPunchKnockback()) > 0 &&
				($this->motion->x !== 0.0 || $this->motion->z !== 0.0)
			){
				$ev->setKnockBack($ev->getKnockBack() + $punch * 0.6);
				$ev->setVerticalKnockBackLimit($ev->getVerticalKnockBackLimit() + 0.1);
			}
			$entityHit->attack($ev);
			if(!$ev->isCancelled() && $ev->getFinalDamage() > 0){
				$this->pendingFeedbackVictim = $entityHit instanceof Player ? $entityHit : null;
				$this->pendingFeedbackOwner = $owner instanceof Player ? $owner : null;
			}

			if($this->isOnFire()){
				$ev = new EntityCombustByEntityEvent($this, $entityHit, 5);
				$ev->call();
				if(!$ev->isCancelled()){
					$entityHit->setOnFire($ev->getDuration());
				}
			}
		}

		if($this->despawnsOnEntityHit()){
			$this->flagForDespawn();
		}
	}

	/**
	 * Called when the projectile collides with a Block.
	 */
	protected function onHitBlock(Block $blockHit, RayTraceResult $hitResult) : void{
		$this->blockHit = $blockHit->getPosition()->asVector3();
		$blockHit->onProjectileHit($this, $hitResult);
	}

	/**
	 * @deprecated This will be dropped in favor of deciding whether to despawn within `onHitEntity()` method.
	 */
	protected function despawnsOnEntityHit() : bool{
		return true;
	}
}
