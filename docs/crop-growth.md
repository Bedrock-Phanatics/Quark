# Crop growth

Set a natural crop growth rate per world in `config/server.toml`. Use the world folder name. Individual block rates override the world rate.

```toml
[worlds."farm.world"]
crop-growth-multiplier = 5.0

[worlds."farm.world".block-growth-multipliers]
sugarcane = 10.0
melon_stem = 2.5
wheat = 1.0
```

Block names are lowercase `BlockTypeIds` constant names. Use `melon_stem` and `pumpkin_stem` for fruit production. `bamboo` and `bamboo_sapling` have separate rates, as do `pitcher_crop` and `double_pitcher_crop`.

`1.0` gives vanilla growth and is the world default. `0.0` pauses natural growth. Values between zero and one slow it down. Multipliers must be finite, non-negative numbers.

## Plugin API

```php
use quark\block\BlockTypeIds;

$world->setCropGrowthMultiplier(5.0);
$world->getCropGrowthMultiplier(); // 5.0

$world->setBlockGrowthMultiplier(BlockTypeIds::SUGARCANE, 10.0);
$world->getBlockGrowthMultiplier(BlockTypeIds::SUGARCANE); // 10.0

$world->setBlockGrowthMultiplier(BlockTypeIds::SUGARCANE, null);
$world->getBlockGrowthMultiplier(BlockTypeIds::SUGARCANE); // 5.0
```

The setters apply to subsequent random samples in the loaded world. Invalid values throw `InvalidArgumentException` and leave the setting intact. On load, the world reads its persistent settings from `server.toml` again.

## Growth behavior

- Wheat, carrots, potatoes, beetroot, nether wart, cocoa, sweet berries and immature stems can gain several ages from one sample. Farmland growth still depends on light, wetness and planting arrangement.
- Sugar cane and cactus can advance their age counters in one step. Their existing water, space, column height and flower checks still apply.
- Mature stems can place one fruit per sample. The boosted chance includes the number of eligible neighbouring positions.
- Bamboo saplings can complete both growth stages in one sample. Bamboo stalks can add several segments within their light, space and height limits.
- Torchflower and pitcher crops, glow berry vines, twisting vines, weeping vines and chorus flowers use the same world and block settings. A random sample can trigger at most one multi-block transition for these crops.

Age progression rounds the scaled expected progress to a whole number with one random draw when needed. An action that can happen once in a sample uses the chance of at least one success across the scaled number of attempts. Very high multipliers saturate at the crop's remaining stages or the space available. New growth can only start where the existing random-tick scheduler samples a block.

With `BlockGrowEvent` listeners, batched age changes still offer each stage to listeners in order. Cancellation or an edited stage ends the batch. Structure growth uses the existing cancellable `StructureGrowEvent` transaction, which listeners can edit. If a listener changes the source or a planned destination directly in the world during either event, the pending growth stops. Fertilizer, farmland hydration and other random-tick mechanics keep their own cadence.

## Benchmark

Run both modes with the same factor and seed using Quark's PHP runtime with development dependencies installed.

```sh
php -d opcache.enable_cli=1 tests/benchmarks/crop-growth.php crop 5 23361
php -d opcache.enable_cli=1 tests/benchmarks/crop-growth.php random 5 23361
```

By default, the benchmark ticks an in-memory farm with 50,400 wheat crops across 225 chunks. Pass a chunk radius as the fourth argument to change the farm size. The benchmark reports CPU time, peak PHP memory, mean and p95 milliseconds per tick, growth throughput in age steps, and mature crops after 600 ticks. Both modes run neighbour updates, the random-tick scheduler, and the light and changed-block flushes in world tick order. Player networking, storage and the rest of the server tick are outside the benchmark.

Measured with PHP 8.4.27 ZTS and CLI OPcache on WSL2 with an AMD Ryzen 5 5500. The 5× and 20× rows report the median of three runs with seeds 23361–23363. The baseline uses seed 23361.

| Mode | CPU seconds | Peak PHP MiB | Mean MSPT | p95 MSPT | Age steps/tick | Mature crops |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 1× baseline | 4.39 | 42 | 7.31 | 19.68 | 6.02 | 0 |
| 5× crop multiplier | 4.76 | 68 | 7.93 | 22.24 | 29.35 | 0 |
| 5× global random ticks | 5.86 | 68 | 9.78 | 24.20 | 29.49 | 0 |
| 20× crop multiplier | 4.57 | 68 | 7.62 | 19.72 | 114.89 | 1,715 |
| 20× global random ticks | 9.59 | 72 | 15.98 | 27.52 | 117.83 | 33 |

Crop multipliers used 19% less CPU at 5× and 52% less at 20×, with age throughput within 3% of the corresponding global-tick run. At 20×, batching concentrated age gains on sampled plants, so more of them matured within 600 ticks.

A second 20× comparison used 118,496 wheat crops across 529 chunks with seed 23361 and radius 11.

| Mode | CPU seconds | Peak PHP MiB | Mean MSPT | p95 MSPT | Age steps/tick | Mature crops |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 20× crop multiplier | 8.08 | 114 | 13.48 | 30.71 | 270.92 | 4,011 |
| 20× global random ticks | 21.71 | 118 | 36.20 | 54.95 | 277.03 | 100 |
