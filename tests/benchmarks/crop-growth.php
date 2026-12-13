<?php

declare(strict_types=1);

use pocketmine\world\format\LightArray;
use quark\block\VanillaBlocks;
use quark\Server;
use quark\world\ChunkTicker;
use quark\world\redstone\RedstoneHarness;
use quark\world\World;

require dirname(__DIR__, 2) . "/vendor/autoload.php";

$mode = $argv[1] ?? "crop";
$factor = filter_var($argv[2] ?? "5", FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 100]]);
$seed = filter_var($argv[3] ?? "23361", FILTER_VALIDATE_INT);
$radius = filter_var($argv[4] ?? "7", FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 16]]);
if(($mode !== "crop" && $mode !== "random") || $factor === false || $seed === false || $radius === false){
	throw new InvalidArgumentException("Usage: php tests/benchmarks/crop-growth.php [crop|random] [factor 1–100] [seed] [chunk radius 1–16]");
}

$ticks = 600;
$y = 65;
$harness = new RedstoneHarness($radius + 1);
$world = $harness->world;
$world->setChunkTickRadius(1);
$world->setRandomTicksPerSubchunk($mode === "random" ? 3 * $factor : 3);
$world->setCropGrowthMultiplier($mode === "crop" ? (float) $factor : 1.0);
$ticker = new ChunkTicker();

$wheat = VanillaBlocks::WHEAT();
$wheatId = $wheat->getStateId();
$wetId = VanillaBlocks::FARMLAND()->setWetness(7)->getStateId();
$waterId = VanillaBlocks::WATER()->getStateId();
$ageById = [];
for($age = 0; $age <= $wheat->getMaxAge(); ++$age){
	$ageById[$wheat->setAge($age)->getStateId()] = $age;
}
$crops = 0;
for($cx = -$radius - 1; $cx <= $radius + 1; ++$cx){
	for($cz = -$radius - 1; $cz <= $radius + 1; ++$cz){
		$chunk = $world->getChunk($cx, $cz) ?? throw new LogicException("Missing benchmark chunk");
		$chunk->setLightPopulated(true);
		if($cx === $radius + 1 && abs($cz) <= $radius){
			for($z = 0; $z < 16; ++$z){
				$chunk->setBlockStateId(0, $y - 1, $z, $waterId);
			}
		}
		if(abs($cx) > $radius || abs($cz) > $radius){
			continue;
		}
		$chunk->getSubChunk($y >> 4)->setBlockSkyLightArray(LightArray::fill(15));
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				if(($x & 7) === 0){
					$chunk->setBlockStateId($x, $y - 1, $z, $waterId);
				}else{
					$chunk->setBlockStateId($x, $y - 1, $z, $wetId);
					$chunk->setBlockStateId($x, $y, $z, $wheatId);
					++$crops;
				}
			}
		}
		$world->registerTickingChunk($ticker, $cx, $cz);
	}
}

$advance = Closure::bind(fn() : int => ++$this->tickCounter, $world->getServer(), Server::class);
$tick = Closure::bind(function() : void{
	$this->runNeighbourBlockUpdates();
	$this->tickChunks();
	$this->executeQueuedLightUpdates();
	if($this->changedBlocks !== []){
		$this->sendChangedBlocks();
	}
}, $world, World::class);
$cpuTime = static function() : float{
	$usage = getrusage();
	if($usage === false){
		throw new RuntimeException("Process CPU accounting is unavailable");
	}
	return $usage["ru_utime.tv_sec"] + $usage["ru_stime.tv_sec"] +
		($usage["ru_utime.tv_usec"] + $usage["ru_stime.tv_usec"]) / 1_000_000;
};
mt_srand($seed);
memory_reset_peak_usage();
$cpuStart = $cpuTime();
$times = [];
for($i = 0; $i < $ticks; ++$i){
	$start = hrtime(true);
	$advance();
	$tick();
	$times[] = (hrtime(true) - $start) / 1_000_000;
}
$cpuSeconds = $cpuTime() - $cpuStart;
$peakMiB = memory_get_peak_usage(true) / (1024 ** 2);
sort($times);
if(count($world->getTickingChunks()) !== (2 * $radius + 1) ** 2){
	throw new RuntimeException("Some farm chunks did not tick");
}

$progress = $mature = 0;
for($x = -16 * $radius, $end = 16 * ($radius + 1); $x < $end; ++$x){
	for($z = -16 * $radius; $z < $end; ++$z){
		if(($x & 7) !== 0){
			$state = $world->getBlockStateIdAt($x, $y, $z);
			$age = $ageById[$state] ?? throw new RuntimeException("Crop lost at $x, $y, $z");
			$progress += $age;
			$mature += (int) ($age === $wheat->getMaxAge());
		}
	}
}

echo json_encode([
	"mode" => $mode,
	"factor" => $factor,
	"seed" => $seed,
	"chunks" => count($world->getTickingChunks()),
	"crops" => $crops,
	"ticks" => $ticks,
	"cpu_seconds" => round($cpuSeconds, 3),
	"peak_php_mib" => $peakMiB,
	"mean_mspt" => round(array_sum($times) / $ticks, 3),
	"p95_mspt" => round($times[(int) ceil($ticks * 0.95) - 1], 3),
	"age_steps" => $progress,
	"age_steps_per_tick" => round($progress / $ticks, 2),
	"age_steps_per_cpu_second" => round($progress / $cpuSeconds),
	"mature_crops" => $mature,
], JSON_THROW_ON_ERROR), PHP_EOL;
