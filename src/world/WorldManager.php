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

namespace quark\world;

use quark\entity\Entity;
use quark\event\world\WorldInitEvent;
use quark\event\world\WorldLoadEvent;
use quark\event\world\WorldUnloadEvent;
use quark\lang\KnownTranslationFactory;
use quark\player\ChunkSelector;
use quark\scheduler\AsyncTask;
use quark\Server;
use quark\world\format\Chunk;
use quark\world\format\io\exception\CorruptedWorldException;
use quark\world\format\io\exception\UnsupportedWorldFormatException;
use quark\world\format\io\exception\WorldFormatNeedsMigrationException;
use quark\world\format\io\exception\WorldInUseException;
use quark\world\format\io\FormatConverter;
use quark\world\format\io\WorldMigration;
use quark\world\format\io\WorldProviderManager;
use quark\world\format\io\WorldProviderManagerEntry;
use quark\world\format\io\WritableWorldProvider;
use quark\world\generator\GeneratorManager;
use quark\world\generator\InvalidGeneratorOptionsException;
use Symfony\Component\Filesystem\Path;
use Vow\Deferred;
use Vow\Promise;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_shift;
use function assert;
use function basename;
use function clearstatcache;
use function count;
use function dirname;
use function explode;
use function file_exists;
use function floor;
use function implode;
use function intdiv;
use function is_dir;
use function is_link;
use function iterator_to_array;
use function microtime;
use function preg_match;
use function realpath;
use function round;
use function rtrim;
use function scandir;
use function sort;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strtolower;
use function strval;
use function trim;
use const PHP_OS_FAMILY;
use const SCANDIR_SORT_NONE;
use const SORT_STRING;

class WorldManager{
	public const TICKS_PER_AUTOSAVE = 300 * Server::TARGET_TICKS_PER_SECOND;

	/**
	 * @var World[]
	 * @phpstan-var array<int, World>
	 */
	private array $worlds = [];
	/**
	 * @var World[]
	 * @phpstan-var array<string, World>
	 */
	private array $worldsByName = [];
	/**
	 * Folder names reserved by running world file operations. They cannot be loaded or generated until it finishes.
	 * @phpstan-var array<int, list<string>>
	 */
	private array $busyNames = [];
	/** @phpstan-var array<int|string, Promise<bool>> */
	private array $pendingLoads = [];
	/** @var array<int|string, Promise<mixed>> */
	private array $conversions = [];
	/** @var array<int, true> */
	private array $unloadingWorlds = [];
	private int $nextBusyId = 0;
	private ?World $defaultWorld = null;

	/** @phpstan-var WorldMigration::MODE_* */
	private string $migrationMode = WorldMigration::MODE_MANUAL;

	private bool $autoSave = true;
	private int $autoSaveTicks = self::TICKS_PER_AUTOSAVE;
	private int $autoSaveTicker = 0;

	public function __construct(
		private Server $server,
		private string $dataPath,
		private WorldProviderManager $providerManager
	){}

	public function getProviderManager() : WorldProviderManager{
		return $this->providerManager;
	}

	/**
	 * @return World[]
	 * @phpstan-return array<int, World>
	 */
	public function getWorlds() : array{
		return $this->worlds;
	}

	public function getDefaultWorld() : ?World{
		return $this->defaultWorld;
	}

	/**
	 * Sets the default world to a different world
	 * This won't change the level-name property,
	 * it only affects the server on runtime
	 */
	public function setDefaultWorld(?World $world) : void{
		if($world === null || ($this->getWorld($world->getId()) === $world && $world !== $this->defaultWorld)){
			$this->defaultWorld = $world;
		}
	}

	public function isWorldLoaded(string $name) : bool{
		return isset($this->worldsByName[$name]);
	}

	public function getWorld(int $worldId) : ?World{
		return $this->worlds[$worldId] ?? null;
	}

	/**
	 * NOTE: This matches worlds based on the FOLDER name, NOT the display name.
	 */
	public function getWorldByName(string $name) : ?World{
		return $this->worldsByName[$name] ?? null;
	}

	/**
	 * Whether the name can be used as a world folder name. Names are relative paths split by "/" whose parts are not
	 * empty, do not start with a dot and have no surrounding spaces, so each folder has exactly one name and cannot
	 * lead outside the worlds directory.
	 */
	public function isValidWorldName(string $name) : bool{
		if($name === "" || strlen($name) > 255 || strpbrk($name, "\\:\0") !== false){
			return false;
		}
		foreach(explode("/", $name, 256) as $part){
			if($part === "" || $part[0] === "." || trim($part) !== $part || str_ends_with($part, ".")){
				return false;
			}
		}
		return true;
	}

	/**
	 * Returns the folder names of every loaded world and every generated world directly in the worlds directory,
	 * in sorted order.
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function getWorldNames() : array{
		$names = [];
		foreach($this->worldsByName as $world){
			$names[$world->getFolderName()] = true;
		}
		$entries = is_dir($this->dataPath) ? @scandir($this->dataPath, SCANDIR_SORT_NONE) : false;
		foreach($entries === false ? [] : $entries as $name){
			if(
				!isset($names[$name]) && $this->isValidWorldName($name) &&
				is_dir($path = Path::join($this->dataPath, $name)) && count($this->providerManager->getMatchingProviders($path . "/")) > 0
			){
				$names[$name] = true;
			}
		}
		$names = array_map(strval(...), array_keys($names));
		sort($names, SORT_STRING);
		return $names;
	}

	/**
	 * Copies an unloaded world to a new folder off the main thread. The copy is written to a hidden folder and moved
	 * into place once complete, so a failed or interrupted copy never shows up as a world.
	 *
	 * @phpstan-return Promise<null>
	 * @throws \InvalidArgumentException if the source is loaded, busy or missing, or the target is taken
	 */
	public function copyWorld(string $source, string $target) : Promise{
		$sourcePath = $this->checkUnloadedWorld($source);
		if(
			!$this->isValidWorldName($target) || $this->isNameInUse($target, true) ||
			file_exists($targetPath = $this->getWorldPath($target)) || is_link(rtrim($targetPath, "/")) ||
			str_starts_with($this->resolvedPath($targetPath) . "/", $this->resolvedPath($sourcePath) . "/") ||
			$this->hasInterruptedConversion($target)
		){
			throw new \InvalidArgumentException("Cannot copy world \"$source\" to \"$target\": the target is invalid, in use or already exists");
		}
		/** @phpstan-var Deferred<null> $deferred */
		$deferred = new Deferred();
		return $this->runReserved(
			[$source, $target],
			"copy world \"$source\" to \"$target\"",
			new WorldFilesTask($sourcePath, $targetPath, $deferred),
			$deferred,
			fn() => $this->renameCopiedWorld($target, $targetPath)
		);
	}

	private function renameCopiedWorld(string $name, string $path) : void{
		$providers = $this->providerManager->getMatchingProviders($path);
		if(count($providers) !== 1){
			return;
		}
		try{
			$provider = array_shift($providers)->fromPath($path, new \quark\log\SourceLogger($this->server->getLogger(), "World Provider: $name"));
			try{
				$provider->getWorldData()->setName($name);
				$provider->getWorldData()->save();
			}finally{
				$provider->close();
			}
		}catch(\Throwable $e){
			//the copy itself is fine, it just keeps the old display name
			$this->server->getLogger()->warning("Could not rename copied world \"$name\": " . $e->getMessage());
		}
	}

	/**
	 * Deletes an unloaded world off the main thread. The folder is moved aside first, so the world is gone at once even
	 * if removing its files is interrupted.
	 *
	 * @phpstan-return Promise<null>
	 * @throws \InvalidArgumentException if the world is loaded, busy or missing
	 */
	public function deleteWorld(string $name) : Promise{
		$path = $this->checkUnloadedWorld($name);
		if(WorldMigration::hasInterruptedOriginal($path)){
			throw new \InvalidArgumentException("Recover the original for world \"$name\" before deleting it");
		}
		/** @phpstan-var Deferred<null> $deferred */
		$deferred = new Deferred();
		return $this->runReserved([$name], "delete world \"$name\"", new WorldFilesTask($path, null, $deferred), $deferred);
	}

	/**
	 * @phpstan-return WorldMigration::MODE_*
	 */
	public function getMigrationMode() : string{
		return $this->migrationMode;
	}

	/**
	 * @phpstan-param WorldMigration::MODE_* $mode
	 */
	public function setMigrationMode(string $mode) : void{
		$this->migrationMode = $mode;
	}

	private function getMigrationBackupPath() : string{
		return Path::join($this->server->getFilesystemPaths()->backups(), "worlds");
	}

	/**
	 * Converts an unloaded LevelDB or ZigriteDB world to the other format, or a ZigriteDB world in an older disk
	 * format to the current one, off the main thread. The world can't be loaded until it's done, and the original is
	 * kept in the world backups. Resolves with the record counts and where the original went.
	 *
	 * @phpstan-return Promise<array<string, int|string>>
	 * @throws \InvalidArgumentException if conversion is off, the format is unknown, or the world is loaded, busy or missing
	 */
	public function convertWorld(string $name, string $format) : Promise{
		if($this->migrationMode === WorldMigration::MODE_OFF){
			throw new \InvalidArgumentException("World conversion is turned off by world.format-migration in config/server.toml");
		}
		$format = strtolower($format);
		if($format !== WorldMigration::LEVELDB && $format !== WorldMigration::ZIGRITEDB){
			throw new \InvalidArgumentException("Worlds can only be converted to " . WorldMigration::LEVELDB . " or " . WorldMigration::ZIGRITEDB);
		}
		$path = $this->checkUnloadedWorld($name);
		$promise = $this->submitConversion($name, $path, $format, explicit: true);
		$this->logConversionStart($name, $format);
		return $promise;
	}

	/** @phpstan-return Promise<array<string, int|string>> */
	private function submitConversion(string $name, string $path, string $format, bool $explicit = false) : Promise{
		$this->checkMigrationLocation($name, $path);
		/** @phpstan-var Deferred<array<string, int|string>> $deferred */
		$deferred = new Deferred();
		return $this->runReserved([$name], "convert world \"$name\"", new WorldConvertTask($path, $format, $this->getMigrationBackupPath(), $deferred), $deferred, conversionName: $explicit ? $name : null);
	}

	/**
	 * Checks every checksum of an unloaded ZigriteDB world off the main thread.
	 *
	 * @phpstan-return Promise<array<string, int|string>>
	 * @throws \InvalidArgumentException if the world is loaded, busy or missing
	 */
	public function verifyWorld(string $name) : Promise{
		$path = $this->checkUnloadedWorld($name);
		/** @phpstan-var Deferred<array<string, int|string>> $deferred */
		$deferred = new Deferred();
		return $this->runReserved([$name], "verify world \"$name\"", new WorldConvertTask($path, null, "", $deferred), $deferred);
	}

	/**
	 * Removes the hidden folders left behind by copies, deletes and conversions that were interrupted, such as by a
	 * crash, off the main thread, after putting back any world an interrupted conversion moved aside. Returns how many
	 * folders were found.
	 *
	 * @throws \LogicException if a world file operation is running
	 */
	public function removeInterruptedWorldFiles() : int{
		if(!$this->server->isRunning()){
			throw new \LogicException("Cannot clean up interrupted world files during shutdown");
		}
		if($this->busyNames !== [] || $this->pendingLoads !== []){
			throw new \LogicException("Cannot clean up interrupted world files while a world file operation is running");
		}
		$found = [];
		$this->findStagingFolders($this->dataPath, "", $found);
		foreach($found as $path){
			/** @phpstan-var Deferred<null> $deferred */
			$deferred = new Deferred();
			$deferred->promise->observe(null, fn(\Throwable $e) => $this->server->getLogger()->warning("Failed to remove interrupted world files in $path: " . $e->getMessage()));
			$this->server->getWorldFilePool()->submitTask(new WorldFilesTask($path, null, $deferred, alreadyHidden: true));
		}
		if(count($found) > 0){
			$this->server->getLogger()->info("Removing " . count($found) . " folder(s) left by interrupted world copies, deletes or conversions");
		}
		return count($found);
	}

	/**
	 * @phpstan-param list<string> $found
	 * @phpstan-param-out list<string> $found
	 */
	private function findStagingFolders(string $dir, string $prefix, array &$found) : void{
		//a world whose conversion was cut short must be back in place before it's mistaken for a missing world
		foreach(WorldMigration::recover($dir, $this->getMigrationBackupPath()) as $message){
			$this->server->getLogger()->warning($message);
		}
		$entries = is_dir($dir) ? @scandir($dir, SCANDIR_SORT_NONE) : false;
		foreach($entries === false ? [] : $entries as $entry){
			if($entry === "." || $entry === ".." || is_link($path = Path::join($dir, $entry)) || !is_dir($path)){
				continue;
			}
			if(preg_match('/^\..+\.(?:copying|deleting)-[0-9a-f]{8}$/sD', $entry) === 1 || preg_match(WorldMigration::STAGING_PATTERN, $entry) === 1){
				$found[] = $path;
			}elseif($this->isValidWorldName($prefix . $entry) && count($this->providerManager->getMatchingProviders($path . "/")) === 0){
				//staging folders sit next to their world, so only folders that are not worlds themselves can hold more
				$this->findStagingFolders($path, $prefix . $entry . "/", $found);
			}
		}
	}

	private function checkUnloadedWorld(string $name) : string{
		if(!$this->isValidWorldName($name)){
			throw new \InvalidArgumentException("World \"$name\" does not exist");
		}
		if($this->isNameInUse($name, true)){
			throw new \InvalidArgumentException("World \"$name\" overlaps a loaded or busy world");
		}
		if(!$this->isWorldGenerated($name)){
			throw new \InvalidArgumentException("World \"$name\" does not exist");
		}
		return $this->getWorldPath($name);
	}

	private function hasInterruptedConversion(string $name) : bool{
		for(; $name !== "."; $name = dirname($name)){
			if(WorldMigration::hasInterruptedOriginal($this->getWorldPath($name))){
				return true;
			}
		}
		return false;
	}

	private function checkMigrationLocation(string $name, string $path) : void{
		if(WorldMigration::hasInterruptedOriginal($path)){
			throw new \InvalidArgumentException("Recover the original for world \"$name\" before converting it again");
		}
		for($parent = dirname($name); $parent !== "."; $parent = dirname($parent)){
			if(is_link(rtrim($this->getWorldPath($parent), "/")) || $this->isWorldGenerated($parent)){
				throw new \InvalidArgumentException("World \"$name\" must be outside linked folders and other worlds to be converted");
			}
		}
	}

	/** Resolve existing ancestors as copy and generation targets may not exist yet. */
	private function resolvedPath(string $path) : string{
		$resolved = realpath($path);
		if($resolved !== false){
			// Windows can return an 8.3 path stored in a symlink instead of the canonical long path.
			if(PHP_OS_FAMILY === "Windows"){
				$canonical = realpath($resolved);
				if($canonical !== false){
					$resolved = $canonical;
				}
			}
			return strtolower(str_replace("\\", "/", $resolved));
		}
		$parent = dirname($path);
		return $parent === $path ? $path : $this->resolvedPath($parent) . "/" . strtolower(basename($path));
	}

	private function isNameInUse(string $name, bool $checkLoaded) : bool{
		$key = strtolower($name) . "/";
		$resolved = null;
		$overlaps = function(string $other) use ($name, $key, &$resolved) : bool{
			$otherKey = strtolower($other) . "/";
			if(str_starts_with($otherKey, $key) || str_starts_with($key, $otherKey)){
				return true;
			}
			$resolved ??= $this->resolvedPath($this->getWorldPath($name)) . "/";
			$otherPath = $this->resolvedPath($this->getWorldPath($other)) . "/";
			return str_starts_with($otherPath, $resolved) || str_starts_with($resolved, $otherPath);
		};
		foreach($this->pendingLoads as $pendingName => $_){
			if($overlaps((string) $pendingName)){
				return true;
			}
		}
		foreach($this->busyNames as $names){
			foreach($names as $other){
				if($overlaps($other)){
					return true;
				}
			}
		}
		if($checkLoaded){
			foreach($this->worldsByName as $world){
				if($overlaps($world->getFolderName())){
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The names stay reserved until the task and $onSuccess are done.
	 *
	 * @phpstan-template TValue
	 * @phpstan-param list<string> $names
	 * @phpstan-param Deferred<TValue> $deferred settled by $task
	 * @phpstan-param (\Closure() : void)|null $onSuccess
	 * @phpstan-return Promise<TValue>
	 */
	private function runReserved(array $names, string $description, AsyncTask $task, Deferred $deferred, ?\Closure $onSuccess = null, ?string $conversionName = null) : Promise{
		if(!$this->server->isRunning()){
			throw new \LogicException("Cannot $description during shutdown");
		}
		$id = $this->nextBusyId++;
		$this->busyNames[$id] = $names;
		$operation = $deferred->promise->then(
			/**
			 * @phpstan-param TValue $value
			 * @phpstan-return TValue
			 */
			function(mixed $value) use ($id, $onSuccess) : mixed{
				try{
					if($onSuccess !== null){
						$onSuccess();
					}
				}finally{
					unset($this->busyNames[$id]);
				}
				return $value;
			},
			function(\Throwable $e) use ($id, $description) : never{
				unset($this->busyNames[$id]);
				throw new \RuntimeException("Failed to $description: " . $e->getMessage(), 0, $e);
			}
		);
		if($conversionName !== null){
			$operation = $this->conversions[$conversionName] = $operation->finally(function() use ($conversionName) : void{
				unset($this->conversions[$conversionName]);
				clearstatcache(true);
			});
		}
		try{
			$this->server->getWorldFilePool()->submitTask($task);
		}catch(\Throwable $e){
			try{
				$deferred->reject($e);
			}catch(\Throwable $observerError){
				$this->server->getLogger()->logException($observerError);
			}
			$operation->reason();
			throw $e;
		}
		return $operation;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function unloadWorld(World $world, bool $forceUnload = false) : bool{
		if(($this->worlds[$world->getId()] ?? null) !== $world){
			throw new \InvalidArgumentException("World \"" . $world->getFolderName() . "\" is not loaded");
		}
		if($world === $this->getDefaultWorld() && !$forceUnload){
			throw new \InvalidArgumentException("The default world cannot be unloaded while running, please switch worlds.");
		}
		if($world->isDoingTick()){
			throw new \InvalidArgumentException("Cannot unload a world during world tick");
		}
		if(isset($this->pendingLoads[$world->getFolderName()])){
			throw new \InvalidArgumentException("Cannot unload a world during initialization or its load event");
		}

		$id = $world->getId();
		if(isset($this->unloadingWorlds[$id])){
			return false;
		}
		$this->unloadingWorlds[$id] = true;
		try{
			return $this->unloadWorldInternal($world, $forceUnload);
		}finally{
			unset($this->unloadingWorlds[$id]);
		}
	}

	private function unloadWorldInternal(World $world, bool $forceUnload) : bool{
		$ev = new WorldUnloadEvent($world);
		try{
			$ev->call();
		}catch(\Throwable $e){
			if(!$forceUnload){
				throw $e;
			}
			$this->server->getLogger()->logException($e);
		}

		if(!$forceUnload && $ev->isCancelled()){
			return false;
		}

		$this->server->getLogger()->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_unloading($world->getDisplayName())));
		if(count($world->getPlayers()) !== 0){
			try{
				$safeSpawn = $this->defaultWorld !== null && $this->defaultWorld !== $world ? $this->defaultWorld->getSafeSpawn() : null;
			}catch(WorldException $e){
				$safeSpawn = null;
			}
			foreach($world->getPlayers() as $player){
				if($safeSpawn !== null){
					$player->teleport($safeSpawn);
				}
				if($player->isConnected() && $player->getWorld() === $world){
					$player->disconnect("World unloaded");
				}
			}
		}

		if($world === $this->defaultWorld){
			$this->defaultWorld = null;
		}
		$id = $this->nextBusyId++;
		$name = $world->getFolderName();
		$this->busyNames[$id] = [$name];
		unset($this->worlds[$world->getId()], $this->worldsByName[$name]);
		try{
			$world->onUnload();
		}finally{
			unset($this->busyNames[$id]);
		}
		return true;
	}

	/**
	 * Loads a world from the data directory. Returns false while a runtime migration is pending.
	 *
	 * @param bool $autoUpgrade Upgrades legacy read-only worlds independently of the migration setting.
	 *
	 * @throws WorldException
	 */
	public function loadWorld(string $name, bool $autoUpgrade = false) : bool{
		if($this->isWorldLoaded($name)){
			return true;
		}
		$load = $this->requestWorldLoad($name, $autoUpgrade, $this->server->getTick() === 0);
		return $load instanceof Promise ? $load->isFulfilled() && $load->value() : $load;
	}

	/**
	 * Concurrent requests for the same folder share the conversion and load.
	 * Resolves after the world is registered and WorldLoadEvent has finished.
	 *
	 * @phpstan-return Promise<bool>
	 */
	public function loadWorldAsync(string $name, bool $autoUpgrade = false) : Promise{
		try{
			$load = $this->requestWorldLoad($name, $autoUpgrade);
			return $load instanceof Promise ? $load : Promise::resolved($load);
		}catch(\Throwable $e){
			return Promise::rejected($e);
		}
	}

	/**
	 * @internal
	 * @return array<int|string, Promise<bool>>
	 */
	public function getPendingWorldLoads() : array{
		return $this->pendingLoads;
	}

	/** @phpstan-return bool|Promise<bool> */
	private function requestWorldLoad(string $name, bool $autoUpgrade, bool $synchronousStartup = false) : bool|Promise{
		if(!$this->isValidWorldName($name)){
			throw new \InvalidArgumentException("Invalid world name \"$name\"");
		}
		if(isset($this->pendingLoads[$name])){
			return $this->pendingLoads[$name];
		}
		if($this->isWorldLoaded($name)){
			return true;
		}
		if(!$this->server->isRunning()){
			return false;
		}

		$path = $this->getWorldPath($name);
		$conversion = $this->conversions[$name] ?? null;
		if($conversion === null && $this->isNameInUse($name, true)){
			return false;
		}

		return $this->trackWorldLoad($name, function() use ($name, $autoUpgrade, $synchronousStartup, $path, $conversion) : bool|Promise{
			if($conversion !== null){
				return $conversion->then(fn() => $this->openConvertedWorld($name, $path, $autoUpgrade));
			}
			return $this->openOrConvertWorld($name, $path, $autoUpgrade, $synchronousStartup);
		});
	}

	/** @return bool|Promise<bool> */
	private function openOrConvertWorld(string $name, string $path, bool $autoUpgrade, bool $synchronousStartup) : bool|Promise{
		$providers = $this->providerManager->getMatchingProviders($path);
		if($providers === []){
			return false;
		}
		$source = count($providers) === 1 ? (string) array_key_first($providers) : null;
		$target = $this->getAutomaticMigrationTarget($source);
		if($target === null){
			return $this->openWorld($name, $autoUpgrade, $path, $providers);
		}
		if($source === $target){
			try{
				return $this->openWorld($name, $autoUpgrade, $path, $providers, $target === WorldMigration::ZIGRITEDB);
			}catch(WorldFormatNeedsMigrationException){
				// The ZigriteDB open checks the disk version without opening a current world twice.
			}
		}
		if($synchronousStartup){
			return $this->convertBeforeStartupLoad($name, $path, $target, $autoUpgrade);
		}

		try{
			$conversion = $this->submitConversion($name, $path, $target);
		}catch(\Throwable $e){
			return Promise::rejected($e);
		}
		$this->logConversionStart($name, $target);
		return $conversion->then(function(array $result) use ($name, $path, $target, $autoUpgrade) : bool{
			clearstatcache(true);
			$this->logConversionComplete($name, $target, (string) $result["backup"]);
			return $this->openConvertedWorld($name, $path, $autoUpgrade);
		});
	}

	/**
	 * @param \Closure() : (bool|Promise<bool>) $start
	 * @return bool|Promise<bool>
	 */
	private function trackWorldLoad(string $name, \Closure $start) : bool|Promise{
		/** @var Deferred<bool> $load */
		$load = new Deferred();
		$this->pendingLoads[$name] = $load->promise;
		$complete = function(bool $loaded) use ($name, $load) : void{
			unset($this->pendingLoads[$name]);
			try{
				$load->resolve($loaded);
			}catch(\Throwable $observerError){
				$this->server->getLogger()->logException($observerError);
			}
		};
		$fail = function(\Throwable $error) use ($name, $load) : void{
			unset($this->pendingLoads[$name]);
			try{
				$load->reject($error);
			}catch(\Throwable $observerError){
				$this->server->getLogger()->logException($observerError);
			}
			$load->promise->reason();
		};
		try{
			$result = $start();
		}catch(\Throwable $error){
			$fail($error);
			throw $error;
		}
		if($result instanceof Promise){
			$load->promise->observe(null, fn(\Throwable $error) => $this->server->getLogger()->error($error->getMessage()));
			$result->observe($complete, $fail);
			return $load->promise;
		}
		$complete($result);
		return $result;
	}

	/** @deprecated Startup loads now handle migration directly. */
	public function migrateOnStartup(string $name) : void{
		if($this->server->getTick() !== 0 || $this->migrationMode !== WorldMigration::MODE_AUTOMATIC || !$this->isValidWorldName($name) || $this->isNameInUse($name, true)){
			return;
		}
		$path = $this->getWorldPath($name);
		try{
			$source = WorldMigration::detectFormat($path);
			$target = $this->getAutomaticMigrationTarget($source);
			if($target !== null && ($source !== $target || ($target === WorldMigration::ZIGRITEDB && WorldMigration::needsFormatMigration($path)))){
				$this->convertBeforeStartupLoad($name, $path, $target, null);
			}
		}catch(\Throwable $e){
			$this->server->getLogger()->error("Failed to convert world \"$name\": " . $e->getMessage());
		}
	}

	private function convertBeforeStartupLoad(string $name, string $path, string $target, ?bool $autoUpgrade) : bool{
		$id = $this->nextBusyId++;
		$this->busyNames[$id] = [$name];
		try{
			$this->logConversionStart($name, $target);
			try{
				$this->checkMigrationLocation($name, $path);
				$result = WorldMigration::convert($path, $target, $this->getMigrationBackupPath());
			}catch(\RuntimeException | \InvalidArgumentException $e){
				if(!$this->isWorldGenerated($name)){
					// Do not let startup generate over a world whose original needs to be restored.
					throw $e;
				}
				$this->server->getLogger()->error("Failed to convert world \"$name\": " . $e->getMessage());
				return false;
			}
			$this->logConversionComplete($name, $target, $result["backup"]);
			return $autoUpgrade === null || $this->openConvertedWorld($name, $path, $autoUpgrade);
		}finally{
			unset($this->busyNames[$id]);
		}
	}

	private function openConvertedWorld(string $name, string $path, bool $autoUpgrade) : bool{
		return $this->server->isRunning() && $this->openWorld($name, $autoUpgrade, $path, $this->providerManager->getMatchingProviders($path));
	}

	private function logConversionStart(string $name, string $format) : void{
		$this->server->getLogger()->notice("Converting world \"$name\" to $format");
	}

	private function logConversionComplete(string $name, string $format, string $backup) : void{
		$this->server->getLogger()->notice("Converted world \"$name\" to $format. Backup: $backup");
	}

	private function getAutomaticMigrationTarget(?string $source) : ?string{
		if($this->migrationMode === WorldMigration::MODE_AUTOMATIC && ($source === WorldMigration::LEVELDB || $source === WorldMigration::ZIGRITEDB)){
			foreach([WorldMigration::LEVELDB, WorldMigration::ZIGRITEDB] as $format){
				if($this->providerManager->getDefault() === $this->providerManager->getProviderByName($format)){
					return $format;
				}
			}
		}
		return null;
	}

	/** @param array<string, WorldProviderManagerEntry> $providers */
	private function openWorld(string $name, bool $autoUpgrade, string $path, array $providers, bool $migrateOlderFormat = false) : bool{
		if(count($providers) !== 1){
			$this->server->getLogger()->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_loadError(
				$name,
				count($providers) === 0 ?
					KnownTranslationFactory::quark_level_unknownFormat() :
					KnownTranslationFactory::quark_level_ambiguousFormat(implode(", ", array_keys($providers)))
			)));
			return false;
		}
		$providerClass = array_shift($providers);

		try{
			$provider = $providerClass->fromPath($path, new \quark\log\SourceLogger($this->server->getLogger(), "World Provider: $name"));
		}catch(CorruptedWorldException $e){
			$this->server->getLogger()->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_loadError(
				$name,
				KnownTranslationFactory::quark_level_corrupted($e->getMessage())
			)));
			return false;
		}catch(UnsupportedWorldFormatException $e){
			if($migrateOlderFormat && $e instanceof WorldFormatNeedsMigrationException){
				throw $e;
			}
			$this->server->getLogger()->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_loadError(
				$name,
				KnownTranslationFactory::quark_level_unsupportedFormat($e->getMessage())
			)));
			return false;
		}catch(WorldInUseException $e){
			$this->server->getLogger()->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_loadError(
				$name,
				KnownTranslationFactory::quark_level_inUse($e->getMessage())
			)));
			return false;
		}

		$ownsProvider = true;
		try{
			$generatorEntry = GeneratorManager::getInstance()->getGenerator($provider->getWorldData()->getGenerator());
			if($generatorEntry === null){
				$this->server->getLogger()->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_loadError(
					$name,
					KnownTranslationFactory::quark_level_unknownGenerator($provider->getWorldData()->getGenerator())
				)));
				return false;
			}
			try{
				$generatorEntry->validateGeneratorOptions($provider->getWorldData()->getGeneratorOptions());
			}catch(InvalidGeneratorOptionsException $e){
				$this->server->getLogger()->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_loadError(
					$name,
					KnownTranslationFactory::quark_level_invalidGeneratorOptions(
						$provider->getWorldData()->getGeneratorOptions(),
						$provider->getWorldData()->getGenerator(),
						$e->getMessage()
					)
				)));
				return false;
			}
			$dimension = $provider->getWorldData()->getDimension();
			if(DimensionRegistry::getInstance()->get($dimension) === null){
				$this->server->getLogger()->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_loadError(
					$name,
					"Unknown dimension \"$dimension\", it must be registered by a plugin before the world loads"
				)));
				return false;
			}
			if(!($provider instanceof WritableWorldProvider)){
				if(!$autoUpgrade){
					throw new UnsupportedWorldFormatException("World \"$name\" is in an unsupported format and needs to be upgraded");
				}
				$this->server->getLogger()->notice($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_conversion_start($name)));

				$providerClass = $this->providerManager->getDefault();
				$converter = new FormatConverter($provider, $providerClass, Path::join($this->server->getFilesystemPaths()->backups(), "worlds"), $this->server->getLogger());
				$ownsProvider = false;
				$converter->execute();
				$provider = $providerClass->fromPath($path, new \quark\log\SourceLogger($this->server->getLogger(), "World Provider: $name"));
				$ownsProvider = true;

				$this->server->getLogger()->notice($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_conversion_finish($name, $converter->getBackupPath())));
			}

			$world = new World($this->server, $name, $provider, $this->server->getAsyncPool());
			$ownsProvider = false;
		}finally{
			if($ownsProvider){
				$provider->close();
			}
		}

		$this->publishWorld($world, false);
		return true;
	}

	/**
	 * Generates a new world if it does not exist
	 *
	 * @throws \InvalidArgumentException
	 */
	public function generateWorld(string $name, WorldCreationOptions $options, bool $backgroundGeneration = true) : bool{
		if(!$this->isValidWorldName($name) || $this->isNameInUse($name, false) || $this->isWorldGenerated($name)){
			return false;
		}
		$path = $this->getWorldPath($name);
		if($this->hasInterruptedConversion($name)){
			return false;
		}

		return $this->trackWorldLoad($name, fn() => $this->generateWorldInternal($name, $path, $options, $backgroundGeneration)) === true;
	}

	private function generateWorldInternal(string $name, string $path, WorldCreationOptions $options, bool $backgroundGeneration) : bool{
		$providerEntry = $this->providerManager->getDefault();
		$providerEntry->generate($path, $name, $options);
		$provider = $providerEntry->fromPath($path, new \quark\log\SourceLogger($this->server->getLogger(), "World Provider: $name"));
		try{
			$world = new World($this->server, $name, $provider, $this->server->getAsyncPool());
		}catch(\Throwable $e){
			$provider->close();
			throw $e;
		}
		$this->publishWorld($world, true);
		if($backgroundGeneration){
			$this->server->getLogger()->notice($this->server->getLanguage()->translate(KnownTranslationFactory::quark_level_backgroundGeneration($name)));

			$spawnLocation = $world->getSpawnLocation();
			$centerX = $spawnLocation->getFloorX() >> Chunk::COORD_BIT_SIZE;
			$centerZ = $spawnLocation->getFloorZ() >> Chunk::COORD_BIT_SIZE;

			$selected = iterator_to_array((new ChunkSelector())->selectChunks(8, $centerX, $centerZ), preserve_keys: false);
			$done = 0;
			$total = count($selected);
			foreach($selected as $index){
				World::getXZ($index, $chunkX, $chunkZ);
				$world->orderChunkPopulation($chunkX, $chunkZ, null)->observe(
					static function() use ($world, &$done, $total) : void{
						$oldProgress = (int) floor(($done / $total) * 100);
						$newProgress = (int) floor((++$done / $total) * 100);
						if(intdiv($oldProgress, 10) !== intdiv($newProgress, 10) || $done === $total || $done === 1){
							$world->getLogger()->info($world->getServer()->getLanguage()->translate(KnownTranslationFactory::quark_level_spawnTerrainGenerationProgress(strval($done), strval($total), strval($newProgress))));
						}
					},
					static function() : void{} // Generation failures are logged by the world.
				);
			}
		}

		return true;
	}

	private function publishWorld(World $world, bool $generated) : void{
		$name = $world->getFolderName();
		$id = $world->getId();
		$this->worlds[$id] = $world;
		$this->worldsByName[$name] = $world;
		$world->setAutoSave($this->autoSave);
		try{
			if($generated){
				(new WorldInitEvent($world))->call();
			}
			try{
				(new WorldLoadEvent($world))->call();
			}catch(\Throwable $e){
				$this->server->getLogger()->logException($e);
			}
		}catch(\Throwable $e){
			unset($this->worlds[$id], $this->worldsByName[$name]);
			if($this->defaultWorld === $world){
				$this->defaultWorld = null;
			}
			try{
				$world->onUnload();
			}catch(\Throwable $cleanupError){
				$this->server->getLogger()->logException($cleanupError);
			}
			throw $e;
		}
	}

	private function getWorldPath(string $name) : string{
		return Path::join($this->dataPath, $name) . "/"; //TODO: check if we still need the trailing dirsep (I'm a little scared to remove it)
	}

	public function isWorldGenerated(string $name) : bool{
		if(isset($this->worldsByName[$name])){
			return true;
		}
		return $this->isValidWorldName($name) && count($this->providerManager->getMatchingProviders($this->getWorldPath($name))) > 0;
	}

	/**
	 * Searches all worlds for the entity with the specified ID.
	 * Useful for tracking entities across multiple worlds without needing strong references.
	 */
	public function findEntity(int $entityId) : ?Entity{
		foreach($this->worlds as $world){
			assert($world->isLoaded());
			if(($entity = $world->getEntity($entityId)) instanceof Entity){
				return $entity;
			}
		}

		return null;
	}

	public function tick(int $currentTick) : void{
		foreach($this->worlds as $k => $world){
			if(!isset($this->worlds[$k])){
				// World unloaded during the tick of a world earlier in this loop, perhaps by plugin
				continue;
			}

			$worldTime = microtime(true);
			$world->doTick($currentTick);
			$tickMs = (microtime(true) - $worldTime) * 1000;
			$world->tickRateTime = $tickMs;
			if($tickMs >= Server::TARGET_SECONDS_PER_TICK * 1000){
				$world->getLogger()->debug(sprintf("Tick took too long: %gms (%g ticks)", $tickMs, round($tickMs / (Server::TARGET_SECONDS_PER_TICK * 1000), 2)));
			}
		}

		if($this->autoSave && ++$this->autoSaveTicker >= $this->autoSaveTicks){
			$this->autoSaveTicker = 0;
			$this->server->getLogger()->debug("[Auto Save] Saving worlds...");
			$start = microtime(true);
			$this->doAutoSave();
			$time = microtime(true) - $start;
			$this->server->getLogger()->debug("[Auto Save] Save completed in " . ($time >= 1 ? round($time, 3) . "s" : round($time * 1000) . "ms"));
		}
	}

	public function getAutoSave() : bool{
		return $this->autoSave;
	}

	public function setAutoSave(bool $value) : void{
		$this->autoSave = $value;
		foreach($this->worlds as $world){
			$world->setAutoSave($this->autoSave);
		}
	}

	/**
	 * Returns the period in ticks after which loaded worlds will be automatically saved to disk.
	 */
	public function getAutoSaveInterval() : int{
		return $this->autoSaveTicks;
	}

	public function setAutoSaveInterval(int $autoSaveTicks) : void{
		if($autoSaveTicks <= 0){
			throw new \InvalidArgumentException("Autosave ticks must be positive");
		}
		$this->autoSaveTicks = $autoSaveTicks;
	}

	private function doAutoSave() : void{
		foreach($this->worlds as $world){
			foreach($world->getPlayers() as $player){
				if($player->spawned){
					$player->save();
				}
			}
			$world->save(false);
		}
	}
}
