# Migrating from PocketMine-MP 5.47 to Quark 6

Quark 6 is based on PocketMine-MP 5.47.0 but introduces breaking changes to namespaces, dependencies, configuration, and APIs.

## Plugin Migration

### Namespaces

- Core namespace: `pocketmine\` → `quark\`
- Math and colour types come from the native ext-qmath extension: `pocketmine\math` → `quark\math` and `pocketmine\color` → `quark\color`, with the same class names. See [Math](#math).
- Other external libraries such as `pocketmine\nbt` remain unchanged.
- Update reflection strings, serialized class names, PHPStan configuration, tests, and scripts referencing the old namespace.

### Math

`pocketmine/math` and `pocketmine/color` are replaced by [ext-qmath](https://github.com/Bedrock-Phanatics/ext-qmath), which Quark requires at runtime. Results match pmmp/Math 1.0 and pocketmine/color 0.3 exactly. Besides the namespace:

- `Vector3::getX()`, `getY()`, `getZ()` and `Vector2::getX()`, `getY()` are gone, read `->x`, `->y`, `->z`.
- `RayTraceResult::getBoundingBox()`, `getHitFace()`, `getHitVector()` are gone, read `->bb`, `->hitFace`, `->hitVector`. The properties are readonly.
- `Vector3::sidesArray()` is gone. `sides()` and `sidesAroundAxis()` return arrays keyed by facing instead of generators.
- `Vector3::maxPlainDistance()`, `getIntermediateWith*Value()`, `AxisAlignedBB::isVectorIn*()` and `Matrix` are gone.
- `VoxelRayTrace` returns a lazy `VoxelRayIterator` instead of a generator.
- Serialized vectors from PocketMine do not unserialize into the new classes.
- `Block::calculateIntercept()` is final, block raycasts use the block's collision boxes.
- `quark\world\generator\noise\Simplex` is final and samples natively.
- Collision queries outside ±33,554,432 blocks horizontally are not supported. Entities there stay in place instead of moving.
- `World::getBlockCollisionBoxes()` and `getCollisionRegion()` cover at most 4096 chunk sections per query, about 256 × 256 × 256 blocks, and throw `quark\math\collision\CollisionDataException` beyond that.

### Composer

- Server dependency: `pocketmine/pocketmine-mp` → `quark/quark`
- Existing `axolotl-pm/*` and `pocketmine/*` library dependencies remain supported where applicable.
- Quark no longer replaces `pocketmine/pocketmine-mp` through Composer.
- Regenerate the lock file and autoloader after updating dependencies.

### Files & Runtime

| PocketMine-MP 5 | Quark 6 |
|---|---|
| `PocketMine-MP.phar` | `Quark-v6.phar` |
| `src/PocketMine.php` | `src/Quark.php` |
| `pocketmine.yml` | `config/server.toml` |
| `plugin.yml` | `plugin.toml` |

- `pmmpthread` retains its existing extension name.
- Update deployment scripts, containers, service configurations, health checks, and file paths.

## API & Behavior Changes

### Loading worlds

With `world.format-migration = 'automatic'`, Quark converts LevelDB and ZigriteDB worlds to `world.default-format` before loading them. Startup waits for conversion. At runtime, conversion runs on the world-file worker and the world stays unavailable until loading finishes. Quark verifies the conversion, keeps the original in the world backups, and recovers interrupted swaps at the next startup. Convert worlds from their physical folder under the server's worlds directory, outside any other world. Worlds in the current target format load directly. Use `manual` for conversion through `/world convert`, or `off` to disable format migration.

Plugins that depend on a load should call `WorldManager::loadWorldAsync($name, $autoUpgrade)` and observe the returned Vow promise. Concurrent requests for the same world folder share a load. A `true` result means the world is registered and its `WorldLoadEvent` has finished. Handle both a `false` result and a rejected promise. A conversion failure leaves the world unloaded and preserves the original. Existing `loadWorld()` calls still return a boolean. If conversion is needed at runtime, `loadWorld()` queues the load and returns `false` while it is pending. The `$autoUpgrade` argument still controls legacy read-only world upgrades.

Use `WorldLoadEvent` for initialization that follows each world load. Plugins that need configured worlds and POSTWORLD plugins before completing startup can listen for `ServerStartupEvent`. Pass asynchronous work to its `waitFor()` method to delay network startup until that work completes. Use worker-backed operations that can complete before the first server tick.

### Forms

Quark provides built-in forms through `quark\form\type` and reusable controls through `quark\form\element`. Send them with `$player->sendForm($form)`. When replacing an external form library, update its imports and adapt builder-style calls and callbacks to these constructors.

| Form | Submit callback |
|---|---|
| `MenuForm` | `function(Player $player, int $selectedOption) : void` |
| `ModalForm` | `function(Player $player, bool $choice) : void` |
| `CustomForm` | `function(Player $player, CustomFormResponse $response) : void` |

- `MenuForm` takes `MenuOption` objects and uses one submit callback for all buttons. Selection indexes start at zero in the supplied option order, regardless of array keys.
- `ModalForm` returns `true` for its first button and `false` for its second. Cancellation is separate from either choice.
- All three forms accept an optional `onClose` closure with signature `function(Player $player) : void` for client cancellation. Cancellation does not call `onSubmit`. For `ModalForm`, `onClose` follows the optional button-text arguments and can be supplied by name.
- Custom controls take a unique name as their first constructor argument. Read submitted values by name through `CustomFormResponse::getString()`, `getBool()`, `getInt()` and `getFloat()`, or use `getAll()` for the complete map. Dropdowns and step sliders return zero-based option indexes. Use `getFloat()` for numeric sliders, which may submit either integers or floats.
- Missing response names and incompatible typed getters throw `InvalidArgumentException`. `getValue()` preserves the original value, including `null` for labels.
- Custom responses must contain one value per element in display order, including `null` for each label. Invalid types, indexes, counts and out-of-range slider values are rejected before the submit callback runs. Slider bounds, defaults and steps must be finite, and steps must be positive.
- A pending response is removed before its callback runs. Duplicate responses are ignored. `Player::closeAllForms()` clears pending forms without invoking their callbacks, so later responses cannot submit them. Disposal also releases pending forms.
- `ServerSettingsForm` only serializes custom-form data with an optional icon. The core does not register settings-menu forms. Sending one with `sendForm()` displays a regular custom form without a settings-menu entry or icon.

For example, replace positional custom-form response access with named controls:

```php
use quark\form\element\Input;
use quark\form\element\Slider;
use quark\form\element\Toggle;
use quark\form\type\CustomForm;
use quark\form\type\CustomFormResponse;
use quark\player\Player;

$form = new CustomForm(
    "Preferences",
    [
        new Input("nickname", "Nickname"),
        new Toggle("notifications", "Notifications", true),
        new Slider("volume", "Volume", 0, 100, 1, 50)
    ],
    static function(Player $player, CustomFormResponse $response) : void{
        $nickname = $response->getString("nickname");
        $notifications = $response->getBool("notifications") ? "on" : "off";
        $volume = $response->getFloat("volume");
        $player->sendMessage("Nickname: $nickname, notifications: $notifications, volume: $volume");
    },
    onClose: static function(Player $player) : void{
        $player->sendMessage("Preferences unchanged");
    }
);

$player->sendForm($form);
```

### Events

- `PlayerExhaustEvent` → `EntityExhaustEvent` (Replace `getPlayer()` with `getEntity()`, returning the affected `Human`).
- Event priorities were renamed and renumbered so lower values run first: `LOWEST` → `EARLIEST`, `LOW` → `EARLY`, `HIGH` → `LATE`, `HIGHEST` → `LATEST`. `NORMAL` and `MONITOR` keep their names. The old names no longer exist, so update both `@priority` tags and `EventPriority::` constants. Never persist the numeric values, they changed.
- `LegacyRawChatFormatter` was removed. Implement `ChatFormatter` directly.

### Inventories

Inventories now only store items. Who is looking at one and where it was opened from lives in an `InventoryWindow`, which is created each time a player opens something and thrown away when it closes. See [inventories.md](inventories.md) for the full guide.

- `Player->setCurrentWindow()` takes an `InventoryWindow` and `getCurrentWindow()` returns one. Create a new window every time, windows can't be reused or shared between players.
- Open block menus with `$block->openToUnchecked($player)` on any `MenuAccessor` block instead of passing the tile's inventory.
- `InventoryOpenEvent`, `InventoryCloseEvent`, `InventoryTransactionEvent` actions and `SlotChangeAction` expose the window (`getWindow()` / `getInventoryWindow()`). `getInventory()` still returns the storage. `InventoryOpenEvent` and `InventoryCloseEvent` no longer take a `Player` argument.
- `InventoryTransaction->getInventories()` → `getInventoryWindows()`.
- Removed `PlayerInventory`, `PlayerOffHandInventory`, `PlayerCursorInventory`, `PlayerCraftingInventory`, `PlayerEnderInventory`, `DelegateInventory`, `TemporaryInventory`, `DispenserInventory` and every `block\inventory\*Inventory` class. Tiles use `SimpleInventory`, check the window type (`PlayerInventoryWindow::getType()`, `FurnaceInventoryWindow`, ...) or the block instead of the inventory class.
- Hotbar: `$human->getInventory()->getHeldItemIndex()` → `$human->getHotbar()->getSelectedIndex()`, `getItemInHand()`/`setItemInHand()` → `$human->getMainHandItem()`/`setMainHandItem()`, `getOffHandInventory()->getItem(0)` → `getOffHandItem()`.
- `ArmorInventory`, inventories and block windows no longer have `getHolder()`. `BlockInventoryWindow::getHolder()` returns the block position.
- `DoubleChestInventory` → `CombinedInventoryProxy`, created on demand by `Chest->getInventory()`. The chest tile's `getInventory()` returns only its own half, `getRealInventory()` is gone.
- `tile\Container` → `tile\ContainerTile`, `tile\ContainerTrait` → `tile\ContainerTileTrait`. `block\utils\Container` is the new block-level interface.
- `TransactionBuilder->getInventory()` → `getActionBuilder(InventoryWindow)`, `TransactionBuilderInventory` → `SlotChangeActionBuilder`.
- `Inventory->removeAllViewers()` → `removeAllWindows()`, and `onOpen()`/`onClose()` take a window. Use `Player->setCurrentWindow()` rather than calling them.
- `PlayerEnchantingOptionsRequestEvent->getInventory()` → `getWindow()`.
- Shulker boxes now reject other shulker boxes through slot validation. `addItem()` doesn't run slot validators.

### Tiles

Tiles no longer need a position to exist, so their data can be built, copied or moved without a world.

- `new MyTile()` takes no arguments. Blocks still create their tiles automatically. Internally `World->addTile($tile, $pos)` attaches a tile and `World->removeTile($tile)` detaches it without closing it.
- `Tile->getPosition()` throws while the tile isn't in a world. Check `Tile->isAttached()` first. `Tile->$position` is private.
- `Tile->saveNBT()` no longer writes `x`/`y`/`z`, and `TileFactory->createFromData($nbt)` doesn't take a world. Copy a tile with `TileFactory::getInstance()->createFromData($tile->saveNBT())`.
- `Campfire::getInventory()` is nullable and reads the campfire tile at the block's position, since the tile owns the inventory and cooking progress. `getCookingTime()` and `setCookingTime()` go through the tile too, and do nothing without one.

### Blocks

- Default block states follow Bedrock Dedicated Server, so items from `asItem()` match the creative inventory and recipe ingredients. Stairs and trapdoors default to east, anvils, bells, furnaces, fence gates and lecterns to south, pistons and amethyst clusters to up, and sea pickles start underwater.
- To change the default facing of a custom block, override `DEFAULT_FACING` on the class. `HorizontalFacing` and `AnyFacing` declare it.
- `MinimumCostFlowCalculator` only asks its `canFlowInto` callback about blocks that can be flowed into, and reuses one answer per block state. Keep the callback state-based.
- Blocks and items that plugins such as DummyItemsBlocks used to fake are now built in, including sculk, trial chamber, crafter, decorated pot, shelf, copper chest, command and structure blocks, plus spawn eggs, sherds, chest boats, maps and more. Remove those plugins: their registrations now collide with core types. Many of these keep their state and block entity data but don't have gameplay yet; look for the `TODO` on each class.
- Worlds keep the block entity data of these blocks across saves. Data that Quark doesn't understand yet is stored as-is, but only for the tag names and types vanilla uses.
- `SaplingType::getTreeType()` returns null for cherry and pale oak, which can't grow yet. `BoatType` gained cherry, pale oak, bamboo and poplar, and `Boat` has a chest variant.
- The `bush` alias now gives the vanilla bush instead of a dead bush.

### Enums

- `LegacyEnumShimTrait` has been removed from all migrated native enums (`DyeColor`, `WoodType`, `GameMode`, `ToolTier`, `PotionType`, etc.).
- `Enum::CASE()` → `Enum::CASE`, `Enum::getAll()` → `Enum::cases()`, `$enum->name()` → `$enum->name`, `$enum->equals($other)` → `$enum === $other`, `$enum->id()` → `spl_object_id($enum)`.

### TNT

- `TNT::ignite(int $fuse = 80)` now returns `bool`.
- Returns `false` when ignition is rejected by the configured TNT limiter.
- Only consume ignition items or assume TNT was primed after a successful return.

### Redstone

- Native redstone management is available through `$server->getRedstoneManager()`.
- `setWorldEnabled($world, $enabled)` — Controls redstone per world.
- `setChunkEnabled($world, $chunkX, $chunkZ, $enabled)` — Overrides redstone per chunk.
- `clearChunkOverride($world, $chunkX, $chunkZ)` — Removes a chunk override.
- `clearWorldOverride($world)` — Removes a world override.
- Chunk overrides take precedence over world settings.
- Runtime overrides are not persistent and world operations must run on the main thread.
- Disable native redstone where plugins provide their own implementation.

### Chunk Loading

- `ChunkLoader` is now a final class instead of an interface. Replace implementations with `new ChunkLoader()` instances, one per owner.
- `Player::setViewDistance()` sets the distance the player wants, which Quark remembers as `Player::getRequestedViewDistance()`. `Player::getViewDistance()` is the effective distance: the request capped by `server.view-distance`, the world's `[view-distances]` entry (`World::getViewDistanceLimit()`), and the low-memory limit. Entering a world with a higher cap restores the request.
- `PlayerViewDistanceChangeEvent` fires whenever the effective distance changes, including world transfers and low-memory changes, not only client requests.
- `Server::getAllowedViewDistance()` takes an optional `World` to apply that world's cap.

### Damage

- Expanded protected-damage and final-damage access in `EntityDamageEvent`.
- Some damage modifier constants have changed integer values. Use named constants instead of hardcoded values.

### Effects

- `EffectInstance` is immutable, so one instance can be applied to any number of entities. `setDuration()`, `decreaseDuration()`, `hasExpired()`, `setAmplifier()`, `setVisible()`, `setAmbient()`, `setColor()` and `resetColor()` have been removed. Construct a new instance, or use `withDuration()`.
- `EffectInstance::getDuration()` is the duration the effect was created with. Use `EffectManager::getRemainingDuration()` for the ticks left on an active effect.
- `Effect::canTick()` has been removed. Implement `getApplyInterval()` instead.
- `EntityEffectRemoveEvent::isExpired()` tells whether the effect ran out.
- `EntityEffectAddEvent::getEffect()` no longer allows in-place changes. Call `setEffect()` with a modified copy of the same effect type.

### Enchantments

- `Item::addEnchantment()` takes the enchantment and level directly: `addEnchantment(VanillaEnchantments::SHARPNESS(), 5)` instead of `addEnchantment(new EnchantmentInstance(...))`. The level defaults to 1.

### Entities

- `Entity::getNetworkTypeId()` is an instance method. Remove the `static` keyword from custom entities, so one class can report different network types.
- `Entity::onNearbyBlockChange()` runs once per entity after a batch of neighbour updates instead of once per updated block, with the same set of entities. Treat it as a request to recheck physics, not a per-block callback.

### Player Data

Player data storage is asynchronous so a provider backed by SQL or a remote service never blocks the main thread.

- `PlayerDataProvider::hasData()`, `loadData()` and `saveData()` return a `Vow\Promise`. A failed load rejects with `PlayerDataLoadException` and a failed save with `PlayerDataSaveException`. Operations for the same player run one at a time in call order, so providers don't have to order them.
- A load rejects with `CorruptPlayerDataException` when the data was damaged and has been set aside. The player then starts over. Any other `PlayerDataLoadException` means the data may still be intact, so the login fails rather than risk overwriting it.
- The default provider compresses and writes saves on a worker thread of its own, so they never wait behind chunk generation. Loads stay on the main thread because decoding has to happen there anyway.
- A save that is still waiting behind an earlier operation for the same player is replaced by a newer save, so a stalled disk never builds up more than one queued save per player. Every caller's promise resolves when the newest data is written.
- Saves are written off the main thread, so a save only reaches disk when its promise resolves. A crash or normal shutdown waits for pending saves, but killing the process outright (`kill -9`, the OOM killer) right after a save was requested can lose that one save.
- `Server::getOfflinePlayer()`, `getOfflinePlayerData()`, `hasOfflinePlayerData()`, `saveOfflinePlayerData()` and `Player::save()` return promises too. Saves never reject, failures are logged.
- `OfflinePlayer` exposes `getInventory()`, `getArmorInventory()`, `getOffHandInventory()` and `getEnderInventory()` read from the saved data. To change them, use `Server::updateOfflinePlayer($name, fn(OfflinePlayer $player) => ...)`, which loads, updates and saves as one queued step so a joining player can't overwrite the change. It resolves with `false` without saving if the player is online or connecting, or has no saved data. Unlike a join, an item that can't be loaded makes the getters throw `SavedDataLoadingException` instead of turning into air, so the update rejects without saving.
- The server waits up to 30 seconds for pending saves on shutdown.

### Removed Mechanics

- Thorns and Frost Walker no longer function or appear through normal acquisition. `EntityFrostWalkerEvent` and the never-fired `BlockItemPickupEvent` are gone.
- Armor no longer receives unconditional per-tick callbacks.
- Turtle Helmets no longer grant Water Breathing.
- Plugins relying on these mechanics must implement their own behavior.

### Block Placement

- `Block::place()` no longer receives the clicked block. Use `$blockReplace->getSide(Facing::opposite($face))` for the block the placement is attached to.

### Plugin Resources

- `PluginBase::getResource()` has been removed because it returned a handle that had to be closed with `fclose()`. Use `file_get_contents($this->getResourcePath($name))` or `fopen()` on the same path instead.
- `ResourceProvider` and `DiskResourceProvider` have been removed, and the `Plugin` constructor no longer takes a resource provider.
- `getResourceFolder()` and `getResourcePath()` return the plugin's read-only `resources` folder and a file inside it.
- Bundle defaults in `resources/config.toml`. `getConfig()` and `reloadConfig()` write the default on first use. Use `getConfigFolder()` for additional configuration and `getDataFolder()` for persistent data and resources saved by `saveResource()`.
- `saveResource()` returns `false` for directories and for names that resolve outside the resources or data folder.

### Compression

- Compression algorithm is configurable rather than fixed to zlib.
- Plugins should use Quark's `Compressor` abstraction.
- Snappy requires `ext-snappy` and falls back to zlib when the extension is unavailable.

### Async Tasks

- `AsyncTask::publishProgress()` and `onProgressUpdate()` have been removed. Share progress from the task through a `ThreadSafeArray` and read it from a repeating scheduler task, or split the work into smaller tasks.

## Configuration

Review the [server directory layout and settings templates](../README.md#configuration) and set up `config/server.toml` for your server.

Per-world view distance caps use a flat table keyed by world folder name:

```toml
[server]
view-distance = 16

[view-distances]
nether = 8
"mini games" = 6
```

`server.view-distance` stays the global maximum, and a world entry (2 to 96) can only lower it; a larger value is capped with a warning. Unlisted worlds use the global maximum. The player's requested distance is kept separately and the lowest of the request, the global maximum, the world cap, and the low-memory limit applies. The template ships the table commented out.

Resource pack settings live in `config/resource-packs.toml`. Under `[encryption]`, set `enabled = true`; `packs = []` encrypts all eligible packs, or list filenames from `resource_stack`. Use either a stable 32-byte printable ASCII `key` or a local `key-file` beside the packs, never both. With neither set, Quark securely creates `resource-packs/.encryption.key` once. Back up this key and keep it stable across restarts. The template links to the 1Password password generator; 32 Unicode characters may exceed 32 bytes.

Original archives remain untouched. Prepared downloads are reused from `.quark-encryption` while source bytes, key and encryption format remain unchanged; corrupt cache files are rebuilt. Existing encrypted packs and their `<filename>.key` files retain their keys and bypass native encryption. Plugin resource-pack offers remain supported. Encryption deters casual extraction: the client receives the key. Native encryption limits archives to 65,535 entries, 1 GiB per file and 2 GiB expanded total, with at most 1,000:1 expansion and one unambiguous manifest root.

To check a client release, use a pack with a visible texture change, enable encryption, clear its entry under Minecraft's Settings → Storage → Cached Data, then join and accept the download. Confirm the texture renders, reconnect, restart Quark, and reconnect again; unchanged sources should reuse the cached archive. Repeat with mixed encrypted/plain packs, subpacks if used, and any plugin-modified offers. After changing assets, bump the manifest version so clients download the update.

### New Configuration Options

- `network.compression.algorithm`
- `network.compression.async`
- `network.compression.async-threshold`
- `gameplay.combat-low-latency-feedback`
- `memory.garbage-collection.php-automatic`
- `memory.garbage-collection.threshold`
- `memory.garbage-collection.period`
- `redstone.*`
- `tnt-limits.*`
- `block-physics.fast-falling-blocks` (off by default): falling blocks over open air start right above their landing spot. Landing, fall damage, `EntityBlockChangeEvent` and drops are unchanged, but the fall is not visible and `EntitySpawnEvent` sees the lower position. Blocks with their own `tickFalling()`, such as concrete powder, and falls into the void are never shortened. No config upgrade is needed; files without the key keep vanilla behaviour.

## Migration Checklist

1. Back up worlds, player data, plugins, and configurations.
2. Update plugin namespaces, metadata, and Composer dependencies.
3. Review form, event, inventory, TNT, damage, redstone, armor, and compression compatibility.
4. Install the required PHP runtime and native extensions.
5. Apply the desired settings to the generated TOML files.
6. Test plugins and production world copies under representative load.
7. Check logs for missing classes, compatibility issues, TNT rejections, and redstone limits before deployment.
