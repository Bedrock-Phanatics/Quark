<?php

declare(strict_types=1);

namespace quark\block;

use PHPUnit\Framework\TestCase;
use pocketmine\world\format\LightArray;
use quark\block\utils\Ageable;
use quark\block\utils\CropGrowthHelper;
use quark\event\block\BlockGrowEvent;
use quark\event\block\StructureGrowEvent;
use quark\event\EventPriority;
use quark\event\HandlerListManager;
use quark\event\RegisteredListener;
use quark\item\VanillaItems;
use quark\math\Facing;
use quark\math\Vector3;
use quark\plugin\Plugin;
use quark\pulse\Pulse;
use quark\world\redstone\RedstoneHarness;
use quark\world\World;
use function min;
use function mt_rand;
use function mt_srand;
use const INF;
use const NAN;
use const PHP_FLOAT_MAX;

final class CropGrowthTest extends TestCase{
	private const Y = 65;
	private World $world;
	private Plugin $plugin;

	protected function setUp() : void{
		$this->world = (new RedstoneHarness())->world;
		$chunk = $this->world->getChunk(0, 0) ?? throw new \LogicException("Missing test chunk");
		$chunk->setLightPopulated(true);
		$chunk->getSubChunk(4)->setBlockSkyLightArray(LightArray::fill(15));
		$chunk->getSubChunk(5)->setBlockSkyLightArray(LightArray::fill(15));
		$this->plugin = $this->createMock(Plugin::class);
	}

	protected function tearDown() : void{
		HandlerListManager::global()->unregisterAll($this->plugin);
	}

	private function plant(Block $block, int $x = 1) : void{
		$this->world->setBlockAt($x, self::Y, 1, $block, false);
	}

	private function tick(int $x = 1, int $y = self::Y) : void{
		$this->world->getBlockAt($x, $y, 1, cached: false, addToCache: false)->onRandomTick();
	}

	private function age(int $x = 1) : int{
		$block = $this->world->getBlockAt($x, self::Y, 1);
		self::assertInstanceOf(Ageable::class, $block);
		return $block->getAge();
	}

	public function testRuntimeOverridesAreLocalAndTakePrecedence() : void{
		$other = (new RedstoneHarness())->world;
		$world = $this->world;
		$samples = $world->getRandomTicksPerSubchunk();
		self::assertSame(1.0, $world->getCropGrowthMultiplier());
		self::assertSame(1.0, $world->getBlockGrowthMultiplier(BlockTypeIds::SUGARCANE));
		$world->setCropGrowthMultiplier(5.5);
		$world->setBlockGrowthMultiplier(BlockTypeIds::SUGARCANE, 1.0);
		$world->setBlockGrowthMultiplier(BlockTypeIds::NETHER_WART, 0.0);
		self::assertSame(5.5, $world->getBlockGrowthMultiplier(BlockTypeIds::WHEAT));
		self::assertSame(1.0, $world->getBlockGrowthMultiplier(BlockTypeIds::SUGARCANE));
		$world->setCropGrowthMultiplier(10.0);
		self::assertSame(0.0, $world->getBlockGrowthMultiplier(BlockTypeIds::NETHER_WART));
		$world->setBlockGrowthMultiplier(BlockTypeIds::NETHER_WART, null);
		self::assertSame(10.0, $world->getBlockGrowthMultiplier(BlockTypeIds::NETHER_WART));
		self::assertSame(1.0, $other->getCropGrowthMultiplier());
		self::assertSame($samples, $world->getRandomTicksPerSubchunk());
	}

	public function testInvalidChangesKeepTheCurrentMultipliers() : void{
		$this->world->setCropGrowthMultiplier(2.5);
		$this->world->setBlockGrowthMultiplier(BlockTypeIds::WHEAT, 4.0);
		foreach([-0.1, INF, -INF, NAN] as $value){
			foreach([$this->world->setCropGrowthMultiplier(...), fn(float $m) => $this->world->setBlockGrowthMultiplier(BlockTypeIds::WHEAT, $m)] as $set){
				try{
					$set($value);
					self::fail("Invalid multiplier was accepted");
				}catch(\InvalidArgumentException){
					self::assertSame(2.5, $this->world->getCropGrowthMultiplier());
					self::assertSame(4.0, $this->world->getBlockGrowthMultiplier(BlockTypeIds::WHEAT));
				}
			}
		}
	}

	public function testMeasuredAgeRatesIncludeVanillaAndFractionalMultipliers() : void{
		$trials = 8000;
		mt_srand(12601);
		$vanilla = 0;
		for($i = 0; $i < $trials; ++$i){
			$vanilla += (int) (mt_rand(0, 10) === 0);
		}
		foreach([0.0, 0.5, 1.0, 5.5, 16.5, PHP_FLOAT_MAX] as $multiplier){
			mt_srand(12601);
			$progress = 0;
			for($i = 0; $i < $trials; ++$i){
				$progress += CropGrowthHelper::getGrowthSteps($multiplier, 11, NetherWartPlant::MAX_AGE);
			}
			if($multiplier === 1.0){
				self::assertSame($vanilla, $progress);
			}else{
				self::assertEqualsWithDelta(min(3, $multiplier / 11) * $trials, $progress, $multiplier === 0.0 || $multiplier === PHP_FLOAT_MAX ? 0.0 : 150.0);
			}
		}
		$this->world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		$this->plant(VanillaBlocks::NETHER_WART());
		$this->tick();
		self::assertSame(NetherWartPlant::MAX_AGE, $this->age());
	}

	public function testFarmlandCropsStillRequireLightAndRespondToHydration() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(15.0);
		$dry = VanillaBlocks::FARMLAND();
		$wet = VanillaBlocks::FARMLAND()->setWetness(7);
		$world->setBlockAt(1, self::Y - 1, 1, $dry, false);
		$world->setBlockAt(5, self::Y - 1, 1, $wet, false);
		mt_srand(327);
		$dryProgress = $wetProgress = 0;
		for($i = 0; $i < 400; ++$i){
			$this->plant(VanillaBlocks::WHEAT());
			$this->plant(VanillaBlocks::WHEAT(), 5);
			$this->tick();
			$this->tick(5);
			$dryProgress += $this->age();
			$wetProgress += $this->age(5);
		}
		self::assertGreaterThan($dryProgress * 1.6, $wetProgress);

		$world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		foreach([VanillaBlocks::WHEAT(), VanillaBlocks::CARROTS(), VanillaBlocks::POTATOES(), VanillaBlocks::BEETROOTS()] as $crop){
			$this->plant($crop);
			$world->getChunk(0, 0)?->setLightPopulated(false);
			$this->tick();
			self::assertSame(0, $this->age());
			$world->getChunk(0, 0)?->setLightPopulated(true);
			$this->tick();
			self::assertSame($crop->getMaxAge(), $this->age());
			$this->tick();
			self::assertSame($crop->getMaxAge(), $this->age());
		}
	}

	public function testAgeEventsStopOnCancellationOrModifiedState() : void{
		$this->world->setCropGrowthMultiplier(100.0);
		$list = HandlerListManager::global()->getListFor(BlockGrowEvent::class);
		$proposed = [];
		$listener = new RegisteredListener(static function(BlockGrowEvent $event) use (&$proposed) : void{
			$current = $event->getBlock();
			$next = $event->getNewState();
			self::assertInstanceOf(NetherWartPlant::class, $current);
			self::assertInstanceOf(NetherWartPlant::class, $next);
			$proposed[] = [$current->getAge(), $next->getAge()];
			if($next->getAge() === 2){
				$event->cancel();
			}
		}, EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth"));
		$list->register($listener);
		$this->plant(VanillaBlocks::NETHER_WART());
		$this->tick();
		self::assertSame([[0, 1], [1, 2]], $proposed);
		self::assertSame(1, $this->age());
		$list->unregister($listener);

		$list->register(new RegisteredListener(static function(BlockGrowEvent $event) : void{
			$state = $event->getNewState();
			self::assertInstanceOf(NetherWartPlant::class, $state);
			$state->setAge(0);
		}, EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth")));
		$this->tick();
		self::assertSame(0, $this->age());
	}

	public function testStemGrowsOnlyOneFruitInAnEligibleDirection() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		foreach([[VanillaBlocks::MELON_STEM(), BlockTypeIds::MELON], [VanillaBlocks::PUMPKIN_STEM(), BlockTypeIds::PUMPKIN]] as [$stem, $fruitId]){
			$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::FARMLAND(), false);
			$world->setBlockAt(2, self::Y - 1, 1, VanillaBlocks::DIRT(), false);
			$world->setBlockAt(2, self::Y, 1, VanillaBlocks::AIR(), false);
			$this->plant($stem);
			$this->tick();
			self::assertSame($stem->getMaxAge(), $this->age());
			self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(2, self::Y, 1)->getTypeId());
			$this->tick();
			self::assertSame($fruitId, $world->getBlockAt(2, self::Y, 1)->getTypeId());
			$grown = $world->getBlockAt(1, self::Y, 1);
			self::assertInstanceOf(Stem::class, $grown);
			self::assertSame(Facing::EAST, $grown->getFacing());
			$world->setBlockAt(0, self::Y - 1, 1, VanillaBlocks::DIRT(), false);
			$this->tick();
			self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(0, self::Y, 1)->getTypeId());
			$world->setBlockAt(0, self::Y - 1, 1, VanillaBlocks::AIR(), false);
		}
	}

	public function testGrowthEventCannotOverwriteAChangedBlockOrRedirectTheNextStage() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(100.0);
		$this->plant(VanillaBlocks::NETHER_WART());
		$list = HandlerListManager::global()->getListFor(BlockGrowEvent::class);
		$list->register(new RegisteredListener(
			static function(BlockGrowEvent $event) use ($world) : void{
				$next = $event->getNewState();
				self::assertInstanceOf(NetherWartPlant::class, $next);
				if($next->getAge() === 1){
					$event->getBlock()->position($world, 3, self::Y, 1);
					$next->position($world, 2, self::Y, 1);
				}else{
					$world->setBlockAt(1, self::Y, 1, VanillaBlocks::STONE(), false);
				}
			},
			EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth")
		));
		$this->tick();
		self::assertSame(BlockTypeIds::STONE, $world->getBlockAt(1, self::Y, 1)->getTypeId());
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(2, self::Y, 1)->getTypeId());
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(3, self::Y, 1)->getTypeId());
	}

	public function testSugarcaneDoesNotGrowAboveASourceRemovedByAListener() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(100.0);
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::SAND(), false);
		$world->setBlockAt(2, self::Y - 1, 1, VanillaBlocks::WATER(), false);
		$this->plant(VanillaBlocks::SUGARCANE());
		HandlerListManager::global()->getListFor(BlockGrowEvent::class)->register(new RegisteredListener(
			static function(BlockGrowEvent $event) use ($world) : void{
				$world->setBlockAt(1, self::Y, 1, VanillaBlocks::AIR(), false);
			},
			EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth")
		));
		$this->tick();
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 1, 1)->getTypeId());
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 2, 1)->getTypeId());
	}

	public function testBambooGrowthAbortsIfAListenerOccupiesPartOfTheColumn() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(20.0);
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::DIRT(), false);
		$this->plant(VanillaBlocks::BAMBOO());
		$list = HandlerListManager::global()->getListFor(StructureGrowEvent::class);
		$listener = new RegisteredListener(
			static function(StructureGrowEvent $event) use ($world) : void{
				$world->setBlockAt(1, self::Y + 2, 1, VanillaBlocks::STONE(), false);
			},
			EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth")
		);
		$list->register($listener);
		$this->tick();
		self::assertSame(BlockTypeIds::BAMBOO, $world->getBlockAt(1, self::Y, 1)->getTypeId());
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 1, 1)->getTypeId());
		self::assertSame(BlockTypeIds::STONE, $world->getBlockAt(1, self::Y + 2, 1)->getTypeId());
		$list->unregister($listener);

		$list->register(new RegisteredListener(
			static function(StructureGrowEvent $event) : void{
				$event->getTransaction()->addBlockAt(1, self::Y + 1, 1, VanillaBlocks::BAMBOO()->setLeafSize(Bamboo::LARGE_LEAVES));
			},
			EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth")
		));
		$this->tick();
		$tip = $world->getBlockAt(1, self::Y + 1, 1);
		self::assertInstanceOf(Bamboo::class, $tip);
		self::assertSame(Bamboo::LARGE_LEAVES, $tip->getLeafSize());
	}

	public function testBambooSkipsTheReadyStageAtTheBuildLimit() : void{
		$y = $this->world->getMaxY() - 1;
		foreach([VanillaBlocks::BAMBOO(), VanillaBlocks::BAMBOO_SAPLING()] as $bamboo){
			$this->world->setBlockAt(1, $y, 1, $bamboo, false);
			$this->tick(y: $y);
			self::assertSame($bamboo->getStateId(), $this->world->getBlockStateIdAt(1, $y, 1));
		}
	}

	public function testIncompletePitcherCropsCannotReplaceTheirMissingHalf() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(100.0);
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::FARMLAND(), false);
		$this->plant(VanillaBlocks::DOUBLE_PITCHER_CROP()->setTop(false));
		$this->tick();
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 1, 1)->getTypeId());
		self::assertSame(0, $this->age());

		$this->plant(VanillaBlocks::STONE());
		$world->setBlockAt(1, self::Y + 1, 1, VanillaBlocks::DOUBLE_PITCHER_CROP()->setTop(true), false);
		$top = $world->getBlockAt(1, self::Y + 1, 1);
		$item = VanillaItems::BONE_MEAL();
		self::assertFalse($top->onInteract($item, Facing::UP, Vector3::zero()));
		self::assertSame(1, $item->getCount());
		self::assertSame(BlockTypeIds::STONE, $world->getBlockAt(1, self::Y, 1)->getTypeId());
	}

	public function testSugarcaneCapsHeightAndHonorsBlockCancellation() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(1000.0);
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::SAND(), false);
		$world->setBlockAt(2, self::Y - 1, 1, VanillaBlocks::WATER(), false);
		$this->plant(VanillaBlocks::SUGARCANE());
		$list = HandlerListManager::global()->getListFor(BlockGrowEvent::class);
		$listener = new RegisteredListener(static function(BlockGrowEvent $event) : void{
			$event->cancel();
		}, EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth"));
		$list->register($listener);
		$this->tick();
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 1, 1)->getTypeId());
		$list->unregister($listener);
		$this->tick();
		$this->tick();
		self::assertInstanceOf(Sugarcane::class, $world->getBlockAt(1, self::Y + 1, 1));
		self::assertInstanceOf(Sugarcane::class, $world->getBlockAt(1, self::Y + 2, 1));
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 3, 1)->getTypeId());
	}

	public function testVanillaColumnGrowthStillUsesOneAgeOrReadyStep() : void{
		$world = $this->world;
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::SAND(), false);
		$world->setBlockAt(2, self::Y - 1, 1, VanillaBlocks::WATER(), false);
		$this->plant(VanillaBlocks::SUGARCANE()->setAge(Sugarcane::MAX_AGE - 1));
		$this->tick();
		self::assertSame(Sugarcane::MAX_AGE, $this->age());
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 1, 1)->getTypeId());
		$this->tick();
		self::assertSame(0, $this->age());
		self::assertInstanceOf(Sugarcane::class, $world->getBlockAt(1, self::Y + 1, 1));

		$world->setBlockAt(4, self::Y - 1, 1, VanillaBlocks::DIRT(), false);
		$this->plant(VanillaBlocks::BAMBOO_SAPLING(), 4);
		$this->tick(4);
		$sapling = $world->getBlockAt(4, self::Y, 1);
		self::assertInstanceOf(BambooSapling::class, $sapling);
		self::assertTrue($sapling->isReady());
		$this->tick(4);
		self::assertInstanceOf(Bamboo::class, $world->getBlockAt(4, self::Y + 1, 1));
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(4, self::Y + 2, 1)->getTypeId());
	}

	public function testBambooHonorsObstructionsLightAndStructureCancellation() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::DIRT(), false);
		$this->plant(VanillaBlocks::BAMBOO_SAPLING());
		$list = HandlerListManager::global()->getListFor(StructureGrowEvent::class);
		$listener = new RegisteredListener(static function(StructureGrowEvent $event) : void{
			$event->cancel();
		}, EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth"));
		$list->register($listener);
		$this->tick();
		self::assertInstanceOf(BambooSapling::class, $world->getBlockAt(1, self::Y, 1));
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 1, 1)->getTypeId());
		$list->unregister($listener);

		$this->tick();
		$world->setCropGrowthMultiplier(5.0);
		$world->setBlockAt(1, self::Y + 4, 1, VanillaBlocks::STONE(), false);
		$world->getChunk(0, 0)?->setLightPopulated(false);
		$this->tick(y: self::Y + 1);
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + 2, 1)->getTypeId());
		$world->getChunk(0, 0)?->setLightPopulated(true);
		$this->tick(y: self::Y + 1);
		$tip = $world->getBlockAt(1, self::Y + 3, 1);
		self::assertInstanceOf(Bamboo::class, $tip);
		self::assertFalse($tip->isReady());
		self::assertSame(BlockTypeIds::STONE, $world->getBlockAt(1, self::Y + 4, 1)->getTypeId());
		$world->setBlockAt(1, self::Y + 4, 1, VanillaBlocks::AIR(), false);
		$world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		$this->tick(y: self::Y + 3);
		$height = 0;
		while($world->getBlockAt(1, self::Y + $height, 1) instanceof Bamboo){
			++$height;
		}
		self::assertGreaterThanOrEqual(12, $height);
		self::assertLessThanOrEqual(16, $height);
		$this->tick(y: self::Y + $height - 1);
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + $height, 1)->getTypeId());
	}

	public function testCactusChecksFlowerStageAndHeightEvenWhenAgeIsBatched() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::SAND(), false);
		$this->plant(VanillaBlocks::CACTUS());
		mt_srand(18); //The first flower roll succeeds.
		$this->tick();
		self::assertSame(BlockTypeIds::CACTUS_FLOWER, $world->getBlockAt(1, self::Y + 1, 1)->getTypeId());
		self::assertSame(0, $this->age());

		for($y = self::Y; $y < self::Y + Cactus::MAX_HEIGHT; ++$y){
			$world->setBlockAt(1, $y, 1, VanillaBlocks::CACTUS()->setAge(Cactus::MAX_AGE), false);
		}
		$this->tick(y: self::Y + Cactus::MAX_HEIGHT - 1);
		self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(1, self::Y + Cactus::MAX_HEIGHT, 1)->getTypeId());
	}

	public function testAdditionalFarmablePlantsUseTheirOwnGrowthPaths() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		$world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::FARMLAND(), false);
		$this->plant(VanillaBlocks::TORCHFLOWER_CROP());
		$this->tick();
		self::assertSame(BlockTypeIds::TORCHFLOWER, $world->getBlockAt(1, self::Y, 1)->getTypeId());
		$this->plant(VanillaBlocks::PITCHER_CROP());
		$this->tick();
		self::assertSame(PitcherCrop::MAX_AGE, $this->age());
		$this->tick();
		$this->tick();
		self::assertSame(DoublePitcherCrop::MAX_AGE, $this->age());
		$top = $world->getBlockAt(1, self::Y + 1, 1);
		self::assertInstanceOf(DoublePitcherCrop::class, $top);
		self::assertSame(DoublePitcherCrop::MAX_AGE, $top->getAge());
		foreach([VanillaBlocks::SWEET_BERRY_BUSH(), VanillaBlocks::COCOA_POD()] as $crop){
			$this->plant($crop);
			$this->tick();
			self::assertSame($crop->getMaxAge(), $this->age());
		}
		$this->plant(VanillaBlocks::CAVE_VINES(), 4);
		$world->setBlockAt(4, self::Y + 1, 1, VanillaBlocks::STONE(), false);
		$this->tick(4);
		self::assertSame(BlockTypeIds::CAVE_VINES, $world->getBlockAt(4, self::Y - 1, 1)->getTypeId());
		$this->plant(VanillaBlocks::TWISTING_VINES(), 5);
		$world->setBlockAt(5, self::Y - 1, 1, VanillaBlocks::STONE(), false);
		$this->tick(5);
		self::assertSame(BlockTypeIds::TWISTING_VINES, $world->getBlockAt(5, self::Y + 1, 1)->getTypeId());
	}

	public function testTorchflowerCanCancelItsFinalTransition() : void{
		$this->world->setCropGrowthMultiplier(PHP_FLOAT_MAX);
		$this->world->setBlockAt(1, self::Y - 1, 1, VanillaBlocks::FARMLAND(), false);
		$this->plant(VanillaBlocks::TORCHFLOWER_CROP());
		HandlerListManager::global()->getListFor(BlockGrowEvent::class)->register(new RegisteredListener(
			static function(BlockGrowEvent $event) : void{
				if($event->getNewState()->getTypeId() === BlockTypeIds::TORCHFLOWER){
					$event->cancel();
				}
			},
			EventPriority::NORMAL, $this->plugin, false, Pulse::zone("test.crop_growth")
		));
		$this->tick();
		$crop = $this->world->getBlockAt(1, self::Y, 1);
		self::assertInstanceOf(TorchflowerCrop::class, $crop);
		self::assertTrue($crop->isReady());
	}

	public function testDisablingGrowthDoesNotFreezeFarmlandHydration() : void{
		$world = $this->world;
		$world->setCropGrowthMultiplier(0.0);
		$this->plant(VanillaBlocks::FARMLAND()->setWetness(7));
		$this->tick();
		$farmland = $world->getBlockAt(1, self::Y, 1);
		self::assertInstanceOf(Farmland::class, $farmland);
		self::assertSame(6, $farmland->getWetness());
	}
}
