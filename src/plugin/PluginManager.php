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

namespace quark\plugin;

use quark\event\Cancellable;
use quark\event\Event;
use quark\event\EventPriority;
use quark\event\HandlerListManager;
use quark\event\Listener;
use quark\event\ListenerMethodTags;
use quark\event\plugin\PluginDisableEvent;
use quark\event\plugin\PluginEnableEvent;
use quark\event\RegisteredListener;
use quark\inventory\VirtualInventory;
use quark\lang\KnownTranslationFactory;
use quark\permission\DefaultPermissions;
use quark\permission\PermissionManager;
use quark\permission\PermissionParser;
use quark\pulse\internal\PulseZones;
use quark\Server;
use quark\utils\AssumptionFailedError;
use quark\utils\Filesystem;
use quark\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function array_diff_key;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function assert;
use function class_exists;
use function count;
use function dirname;
use function file_exists;
use function get_class;
use function implode;
use function is_a;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_string;
use function is_subclass_of;
use function iterator_to_array;
use function realpath;
use function rename;
use function rmdir;
use function sort;
use function sprintf;
use function str_contains;
use function strtolower;
use const PHP_OS_FAMILY;
use const SORT_STRING;

/**
 * Manages all the plugins
 */
class PluginManager{
	/**
	 * @var Plugin[]
	 * @phpstan-var array<string, Plugin>
	 */
	protected array $plugins = [];

	/**
	 * @var Plugin[]
	 * @phpstan-var array<string, Plugin>
	 */
	protected array $enabledPlugins = [];

	/** @var array<string, array<string, true>> */
	private array $pluginDependents = [];

	private bool $loadPluginsGuard = false;
	/** @var array<string, true> */
	private array $dataDirectoryNames = [];

	/**
	 * @var PluginLoader[]
	 * @phpstan-var array<class-string<PluginLoader>, PluginLoader>
	 */
	protected array $fileAssociations = [];

	public function __construct(
		private Server $server,
		private ?PluginGraylist $graylist = null
	){}

	public function getPlugin(string $name) : ?Plugin{
		if(isset($this->plugins[$name])){
			return $this->plugins[$name];
		}

		return null;
	}

	public function registerInterface(PluginLoader $loader) : void{
		$this->fileAssociations[get_class($loader)] = $loader;
	}

	/**
	 * @return Plugin[]
	 * @phpstan-return array<string, Plugin>
	 */
	public function getPlugins() : array{
		return $this->plugins;
	}

	private function internalLoadPlugin(string $path, PluginLoader $loader, PluginDescription $description) : ?Plugin{
		$language = $this->server->getLanguage();
		$this->server->getLogger()->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_load($description->getFullName())));

		$paths = $this->server->getFilesystemPaths();
		$dataFolder = Path::join($paths->pluginData(), $description->getName());
		$legacyConfigRoot = Path::join($paths->config(), "plugins");
		$legacyConfigFolder = Path::join($legacyConfigRoot, $description->getName());

		$prefixed = $loader->getAccessProtocol() . $path;
		$loader->loadPlugin($prefixed, $description);

		$mainClass = $description->getMain();
		if(!class_exists($mainClass, true)){
			$this->server->getLogger()->critical($language->translate(KnownTranslationFactory::quark_plugin_loadError(
				$description->getName(),
				KnownTranslationFactory::quark_plugin_mainClassNotFound()
			)));
			return null;
		}
		if(!is_a($mainClass, Plugin::class, true)){
			$this->server->getLogger()->critical($language->translate(KnownTranslationFactory::quark_plugin_loadError(
				$description->getName(),
				KnownTranslationFactory::quark_plugin_mainClassWrongType(Plugin::class)
			)));
			return null;
		}
		$reflect = new \ReflectionClass($mainClass); //this shouldn't throw; we already checked that it exists
		if(!$reflect->isInstantiable()){
			$this->server->getLogger()->critical($language->translate(KnownTranslationFactory::quark_plugin_loadError(
				$description->getName(),
				KnownTranslationFactory::quark_plugin_mainClassAbstract()
			)));
			return null;
		}

		$permManager = PermissionManager::getInstance();
		foreach($description->getPermissions() as $permsGroup){
			foreach($permsGroup as $perm){
				if($permManager->getPermission($perm->getName()) !== null){
					$this->server->getLogger()->critical($language->translate(KnownTranslationFactory::quark_plugin_loadError(
						$description->getName(),
						KnownTranslationFactory::quark_plugin_duplicatePermissionError($perm->getName())
					)));
					return null;
				}
			}
		}
		try{
			Filesystem::ensureDirectory($dataFolder);
			if(is_dir($legacyConfigFolder) || is_link($legacyConfigFolder)){
				$this->migratePluginConfig($legacyConfigFolder, $dataFolder);
				@rmdir($legacyConfigRoot);
			}
		}catch(\RuntimeException $e){
			$this->server->getLogger()->critical($language->translate(KnownTranslationFactory::quark_plugin_loadError(
				$description->getName(),
				$e->getMessage()
			)));
			return null;
		}
		$opRoot = $permManager->getPermission(DefaultPermissions::ROOT_OPERATOR);
		$everyoneRoot = $permManager->getPermission(DefaultPermissions::ROOT_USER);
		foreach(Utils::stringifyKeys($description->getPermissions()) as $default => $perms){
			foreach($perms as $perm){
				$permManager->addPermission($perm);
				switch($default){
					case PermissionParser::DEFAULT_TRUE:
						$everyoneRoot->addChild($perm->getName(), true);
						break;
					case PermissionParser::DEFAULT_OP:
						$opRoot->addChild($perm->getName(), true);
						break;
					case PermissionParser::DEFAULT_NOT_OP:
						//TODO: I don't think anyone uses this, and it currently relies on some magic inside PermissibleBase
						//to ensure that the operator override actually applies.
						//Explore getting rid of this.
						//The following grants this permission to anyone who has the "everyone" root permission.
						//However, if the operator root node (which has higher priority) is present, the
						//permission will be denied instead.
						$everyoneRoot->addChild($perm->getName(), true);
						$opRoot->addChild($perm->getName(), false);
						break;
					default:
						break;
				}
			}
		}

		/**
		 * @var Plugin $plugin
		 * @see Plugin::__construct()
		 */
		$plugin = new $mainClass($loader, $this->server, $description, $dataFolder, $dataFolder, $prefixed);
		$this->plugins[$plugin->getDescription()->getName()] = $plugin;

		return $plugin;
	}

	private function migratePluginConfig(string $source, string $destination) : void{
		Filesystem::ensureDirectory($source);
		$activeConfig = null;
		foreach(PluginBase::CONFIG_FILENAMES as $filename){
			$file = Path::join($source, $filename);
			if(is_link($file) || (file_exists($file) && !is_file($file))){
				throw new \RuntimeException("Plugin configuration must be a regular file: $file");
			}
			if(is_file($file)){
				$activeConfig = $filename;
				break;
			}
		}

		$this->movePluginConfigFiles($source, $destination, $activeConfig);
		if($activeConfig !== null){
			// Install the active config last so an interrupted migration can resume.
			foreach(PluginBase::CONFIG_FILENAMES as $filename){
				$file = Path::join($destination, $filename);
				if(file_exists($file) || is_link($file)){
					$this->movePluginConfigFile($file, $file . ".pre-migration");
				}
				if($filename === $activeConfig){
					break;
				}
			}
			$this->movePluginConfigFile(Path::join($source, $activeConfig), Path::join($destination, $activeConfig));
		}
		@rmdir($source);
	}

	private function movePluginConfigFiles(string $source, string $destination, ?string $skip = null) : void{
		Filesystem::ensureDirectory($destination);
		foreach(new \FilesystemIterator($source) as $entry){
			assert($entry instanceof \SplFileInfo);
			$name = $entry->getFilename();
			if((PHP_OS_FAMILY === "Windows" ? strtolower($name) : $name) === $skip){
				continue;
			}
			$from = Path::join($source, $name);
			$to = Path::join($destination, $name);
			if(!$entry->isLink() && $entry->isDir()){
				if(is_link($to) || (file_exists($to) && !is_dir($to))){
					$to = $this->unusedMigrationPath($to);
				}
				$this->movePluginConfigFiles($from, $to);
				@rmdir($from);
			}else{
				$this->movePluginConfigFile($from, $to);
			}
		}
	}

	private function movePluginConfigFile(string $source, string $destination) : void{
		if(is_link($source) || !is_file($source)){
			throw new \RuntimeException("Plugin configuration must be a regular file: $source");
		}
		if(!@rename($source, $this->unusedMigrationPath($destination))){
			throw new \RuntimeException("Cannot move plugin configuration: $source");
		}
	}

	private function unusedMigrationPath(string $destination) : string{
		$target = $destination;
		for($suffix = 1; file_exists($target) || is_link($target); ++$suffix){
			$target = $destination . ".migration-" . $suffix;
		}
		return $target;
	}

	/**
	 * @param string[]|null $newLoaders
	 * @phpstan-param list<class-string<PluginLoader>> $newLoaders
	 */
	private function triagePlugins(string $path, PluginLoadTriage $triage, int &$loadErrorCount, ?array $newLoaders = null) : void{
		if(is_array($newLoaders)){
			$loaders = [];
			foreach($newLoaders as $key){
				if(isset($this->fileAssociations[$key])){
					$loaders[$key] = $this->fileAssociations[$key];
				}
			}
		}else{
			$loaders = $this->fileAssociations;
		}

		for($part = $path; $part !== dirname($part); $part = dirname($part)){
			if(is_link($part)){
				throw new \RuntimeException("Plugin package path contains a symbolic link: $part");
			}
		}
		if(is_dir($path)){
			$files = iterator_to_array(new \FilesystemIterator($path, \FilesystemIterator::CURRENT_AS_PATHNAME | \FilesystemIterator::SKIP_DOTS));
			sort($files, SORT_STRING);
		}elseif(is_file($path)){
			$realPath = Utils::assumeNotFalse(realpath($path), "realpath() should not return false on an accessible, existing file");
			$files = [$realPath];
		}else{
			return;
		}
		foreach($files as $key => $file){
			if(!is_string($file)) throw new AssumptionFailedError("FilesystemIterator current should be string when using CURRENT_AS_PATHNAME");
			if(is_link($file)){
				$this->server->getLogger()->critical("Plugin package cannot be a symbolic link: $file");
				unset($files[$key]);
				++$loadErrorCount;
			}
		}

		$loadabilityChecker = new PluginLoadabilityChecker($this->server->getApiVersion());
		foreach($loaders as $loader){
			foreach($files as $file){
				if(!is_string($file)) throw new AssumptionFailedError("FilesystemIterator current should be string when using CURRENT_AS_PATHNAME");
				if(!$loader->canLoadPlugin($file)){
					continue;
				}
				try{
					$description = $loader->getPluginDescription($file);
				}catch(PluginDescriptionParseException $e){
					$this->server->getLogger()->critical($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_loadError(
						$file,
						KnownTranslationFactory::quark_plugin_invalidManifest($e->getMessage())
					)));
					$loadErrorCount++;
					continue;
				}catch(\RuntimeException $e){ //TODO: more specific exception handling
					$this->server->getLogger()->critical($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_loadError($file, $e->getMessage())));
					$this->server->getLogger()->logException($e);
					$loadErrorCount++;
					continue;
				}
				if($description === null){
					continue;
				}

				$name = $description->getName();

				if($this->graylist !== null && !$this->graylist->isAllowed($name)){
					$this->server->getLogger()->notice($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_loadError(
						$name,
						$this->graylist->isWhitelist() ? KnownTranslationFactory::quark_plugin_disallowedByWhitelist() : KnownTranslationFactory::quark_plugin_disallowedByBlacklist()
					)));
					//this does NOT increment loadErrorCount, because using the graylist to prevent a plugin from
					//loading is not considered accidental; this is the same as if the plugin were manually removed
					//this means that the server will continue to boot even if some plugins were blocked by graylist
					continue;
				}

				if(($loadabilityError = $loadabilityChecker->check($description)) !== null){
					$this->server->getLogger()->critical($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_loadError($name, $loadabilityError)));
					$loadErrorCount++;
					continue;
				}

				if(isset($this->dataDirectoryNames[strtolower($name)])){
					$this->server->getLogger()->critical($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_duplicateError($name)));
					$loadErrorCount++;
					continue;
				}

				if(str_contains($name, " ")){
					$this->server->getLogger()->warning($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_spacesDiscouraged($name)));
				}
				if($description->isYamlManifest()){
					$this->server->getLogger()->warning($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_yamlManifestDeprecated($name)));
				}

				$triage->plugins[$name] = new PluginLoadTriageEntry($file, $loader, $description);
				$this->dataDirectoryNames[strtolower($name)] = true;

				$triage->softDependencies[$name] = array_merge($triage->softDependencies[$name] ?? [], $description->getSoftDepend());
				$triage->dependencies[$name] = $description->getDepend();

				foreach($description->getLoadBefore() as $before){
					if(isset($triage->softDependencies[$before])){
						$triage->softDependencies[$before][] = $name;
					}else{
						$triage->softDependencies[$before] = [$name];
					}
				}
			}
		}
	}

	/**
	 * @param string[][] $dependencyLists
	 * @param Plugin[]   $loadedPlugins
	 *
	 * @phpstan-param array<string, array<string>> $dependencyLists
	 * @phpstan-param-out array<string, array<string>> $dependencyLists
	 */
	private function checkDepsForTriage(string $pluginName, string $dependencyType, array &$dependencyLists, array $loadedPlugins, PluginLoadTriage $triage) : void{
		if(isset($dependencyLists[$pluginName])){
			foreach(Utils::promoteKeys($dependencyLists[$pluginName]) as $key => $dependency){
				if(isset($loadedPlugins[$dependency]) || $this->getPlugin($dependency) instanceof Plugin){
					$this->server->getLogger()->debug("Successfully resolved $dependencyType dependency \"$dependency\" for plugin \"$pluginName\"");
					unset($dependencyLists[$pluginName][$key]);
				}elseif(array_key_exists($dependency, $triage->plugins)){
					$this->server->getLogger()->debug("Deferring resolution of $dependencyType dependency \"$dependency\" for plugin \"$pluginName\" (found but not loaded yet)");
				}
			}

			if(count($dependencyLists[$pluginName]) === 0){
				unset($dependencyLists[$pluginName]);
			}
		}
	}

	/**
	 * @return Plugin[]
	 */
	public function loadPlugins(string $path, int &$loadErrorCount = 0) : array{
		if($this->loadPluginsGuard){
			throw new \LogicException(__METHOD__ . "() cannot be called from within itself");
		}
		$this->loadPluginsGuard = true;
		$this->dataDirectoryNames = [];
		foreach(array_keys($this->plugins) as $name){
			$this->dataDirectoryNames[strtolower($name)] = true;
		}

		$triage = new PluginLoadTriage();
		try{
			$this->triagePlugins($path, $triage, $loadErrorCount);
		}catch(\Throwable $e){
			$this->loadPluginsGuard = false;
			throw $e;
		}

		$loadedPlugins = [];

		while(count($triage->plugins) > 0){
			$loadedThisLoop = 0;
			foreach(Utils::stringifyKeys($triage->plugins) as $name => $entry){
				$this->checkDepsForTriage($name, "hard", $triage->dependencies, $loadedPlugins, $triage);
				$this->checkDepsForTriage($name, "soft", $triage->softDependencies, $loadedPlugins, $triage);

				if(!isset($triage->dependencies[$name]) && !isset($triage->softDependencies[$name])){
					unset($triage->plugins[$name]);
					$loadedThisLoop++;

					$oldRegisteredLoaders = $this->fileAssociations;
					if(($plugin = $this->internalLoadPlugin($entry->getFile(), $entry->getLoader(), $entry->getDescription())) instanceof Plugin){
						$loadedPlugins[$name] = $plugin;
						$diffLoaders = [];
						foreach($this->fileAssociations as $k => $loader){
							if(!array_key_exists($k, $oldRegisteredLoaders)){
								$diffLoaders[] = $k;
							}
						}
						if(count($diffLoaders) !== 0){
							$this->server->getLogger()->debug("Plugin $name registered a new plugin loader during load, scanning for new plugins");
							$plugins = $triage->plugins;
							$this->triagePlugins($path, $triage, $loadErrorCount, $diffLoaders);
							$diffPlugins = array_diff_key($triage->plugins, $plugins);
							$this->server->getLogger()->debug("Re-triage found plugins: " . implode(", ", array_keys($diffPlugins)));
						}
					}else{
						$loadErrorCount++;
					}
				}
			}

			if($loadedThisLoop === 0){
				//No plugins loaded :(

				//check for skippable soft dependencies first, in case the dependents could resolve hard dependencies
				foreach(Utils::stringifyKeys($triage->plugins) as $name => $file){
					if(isset($triage->softDependencies[$name]) && !isset($triage->dependencies[$name])){
						foreach(Utils::promoteKeys($triage->softDependencies[$name]) as $k => $dependency){
							if($this->getPlugin($dependency) === null && !array_key_exists($dependency, $triage->plugins)){
								$this->server->getLogger()->debug("Skipping resolution of missing soft dependency \"$dependency\" for plugin \"$name\"");
								unset($triage->softDependencies[$name][$k]);
							}
						}
						if(count($triage->softDependencies[$name]) === 0){
							unset($triage->softDependencies[$name]);
							continue 2; //go back to the top and try again
						}
					}
				}

				foreach(Utils::stringifyKeys($triage->plugins) as $name => $file){
					if(isset($triage->dependencies[$name])){
						$unknownDependencies = [];

						foreach($triage->dependencies[$name] as $dependency){
							if($this->getPlugin($dependency) === null && !array_key_exists($dependency, $triage->plugins)){
								//assume that the plugin is never going to be loaded
								//by this point all soft dependencies have been ignored if they were able to be, so
								//there's no chance of this dependency ever being resolved
								$unknownDependencies[$dependency] = $dependency;
							}
						}

						if(count($unknownDependencies) > 0){
							$this->server->getLogger()->critical($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_loadError(
								$name,
								KnownTranslationFactory::quark_plugin_unknownDependency(implode(", ", $unknownDependencies))
							)));
							unset($triage->plugins[$name]);
							$loadErrorCount++;
						}
					}
				}

				foreach(Utils::stringifyKeys($triage->plugins) as $name => $file){
					$this->server->getLogger()->critical($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_loadError($name, KnownTranslationFactory::quark_plugin_circularDependency())));
					$loadErrorCount++;
				}
				break;
			}
		}

		$this->loadPluginsGuard = false;
		return $loadedPlugins;
	}

	public function isPluginEnabled(Plugin $plugin) : bool{
		return isset($this->plugins[$plugin->getDescription()->getName()]) && $plugin->isEnabled();
	}

	public function enablePlugin(Plugin $plugin) : bool{
		if(!$plugin->isEnabled()){
			$this->server->getLogger()->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_enable($plugin->getDescription()->getFullName())));

			$plugin->getScheduler()->setEnabled(true, $this->server->getTick());
			try{
				PulseZones::getPluginLifecycleZone($plugin->getDescription()->getFullName(), "enable")->time(fn() => $plugin->onEnableStateChange(true));
			}catch(DisablePluginException){
				$this->disablePlugin($plugin);
			}

			if($plugin->isEnabled()){ //the plugin may have disabled itself during onEnable()
				$this->enabledPlugins[$plugin->getDescription()->getName()] = $plugin;
				$this->server->getCommandMap()->invalidateClientMetadata();

				foreach($plugin->getDescription()->getDepend() as $dependency){
					$this->pluginDependents[$dependency][$plugin->getDescription()->getName()] = true;
				}
				foreach($plugin->getDescription()->getSoftDepend() as $dependency){
					if(isset($this->plugins[$dependency])){
						$this->pluginDependents[$dependency][$plugin->getDescription()->getName()] = true;
					}
				}

				(new PluginEnableEvent($plugin))->call();

				return true;
			}else{
				$this->server->getLogger()->critical($this->server->getLanguage()->translate(
					KnownTranslationFactory::quark_plugin_enableError(
						$plugin->getName(),
						KnownTranslationFactory::quark_plugin_suicide()
					)
				));

				return false;
			}
		}

		return true; //TODO: maybe this should be an error?
	}

	public function disablePlugins() : void{
		while(count($this->enabledPlugins) > 0){
			foreach($this->enabledPlugins as $plugin){
				if(!$plugin->isEnabled()){
					continue; //in case a plugin disabled another plugin
				}
				$name = $plugin->getDescription()->getName();
				if(isset($this->pluginDependents[$name]) && count($this->pluginDependents[$name]) > 0){
					$this->server->getLogger()->debug("Deferring disable of plugin $name due to dependent plugins still enabled: " . implode(", ", array_keys($this->pluginDependents[$name])));
					continue;
				}

				try{
					$this->disablePlugin($plugin);
				}catch(\Throwable $e){
					$this->server->getLogger()->critical("Plugin $name failed to shut down: " . $e->getMessage());
					$this->server->getLogger()->logException($e);
				}
			}
		}
	}

	public function disablePlugin(Plugin $plugin) : void{
		if($plugin->isEnabled()){
			$this->server->getLogger()->info($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_disable($plugin->getDescription()->getFullName())));
			$failure = null;
			try{
				(new PluginDisableEvent($plugin))->call();
			}catch(\Throwable $e){
				$failure = $e;
			}

			unset($this->enabledPlugins[$plugin->getDescription()->getName()]);
			foreach(Utils::stringifyKeys($this->pluginDependents) as $dependency => $dependentList){
				if(isset($this->pluginDependents[$dependency][$plugin->getDescription()->getName()])){
					if(count($this->pluginDependents[$dependency]) === 1){
						unset($this->pluginDependents[$dependency]);
					}else{
						unset($this->pluginDependents[$dependency][$plugin->getDescription()->getName()]);
					}
				}
			}

			$commandMap = $this->server->getCommandMap();
			//every step runs even if a plugin throws, the first failure is rethrown afterwards
			foreach([
				fn() => PulseZones::getPluginLifecycleZone($plugin->getDescription()->getFullName(), "disable")->time(fn() => $plugin->onEnableStateChange(false)),
				fn() => VirtualInventory::closeOwnedBy($plugin),
				fn() => $plugin->getScheduler()->shutdown(),
				function() use ($plugin) : void{
					foreach($this->server->getOnlinePlayers() as $player){
						try{
							$player->getNetworkSession()->getNpcDialogueControllerIfCreated()?->cancelForOwner($plugin);
							$player->getCameraIfCreated()?->cancelForOwner($plugin);
						}catch(\Throwable $e){
							$this->server->getLogger()->logException($e);
						}
					}
				},
				fn() => HandlerListManager::global()->unregisterAll($plugin),
				fn() => $commandMap->unregisterPluginSyntaxCommands($plugin),
			] as $step){
				try{
					$step();
				}catch(\Throwable $e){
					if($failure === null){
						$failure = $e;
					}else{
						$this->server->getLogger()->logException($e);
					}
				}
			}
			$commandMap->invalidateClientMetadata();
			if($failure !== null){
				throw $failure;
			}
		}
	}

	public function tickSchedulers(int $currentTick) : void{
		foreach(Utils::promoteKeys($this->enabledPlugins) as $pluginName => $p){
			if(isset($this->enabledPlugins[$pluginName])){
				//the plugin may have been disabled as a result of updating other plugins' schedulers, and therefore
				//removed from enabledPlugins; however, foreach will still see it due to copy-on-write
				$p->getScheduler()->mainThreadHeartbeat($currentTick);
			}
		}
	}

	public function clearPlugins() : void{
		$this->disablePlugins();
		$this->plugins = [];
		$this->enabledPlugins = [];
		$this->fileAssociations = [];
	}

	/**
	 * Returns whether the given ReflectionMethod could be used as an event handler. Used to filter methods on Listeners
	 * when registering.
	 *
	 * Note: This DOES NOT validate the listener annotations; if this method returns false, the method will be ignored
	 * completely. Invalid annotations on candidate listener methods should result in an error, so those aren't checked
	 * here.
	 *
	 * @phpstan-return class-string<Event>|null
	 */
	private function getEventsHandledBy(\ReflectionMethod $method) : ?string{
		if($method->isStatic() || !$method->getDeclaringClass()->implementsInterface(Listener::class)){
			return null;
		}
		$tags = Utils::parseDocComment((string) $method->getDocComment());
		if(isset($tags[ListenerMethodTags::NOT_HANDLER])){
			return null;
		}

		$parameters = $method->getParameters();
		if(count($parameters) !== 1){
			return null;
		}

		$paramType = $parameters[0]->getType();
		//isBuiltin() returns false for builtin classes ..................
		if(!$paramType instanceof \ReflectionNamedType || $paramType->isBuiltin()){
			return null;
		}

		/** @phpstan-var class-string $paramClass */
		$paramClass = $paramType->getName();
		$eventClass = new \ReflectionClass($paramClass);
		if(!$eventClass->isSubclassOf(Event::class)){
			return null;
		}

		/** @var \ReflectionClass<Event> $eventClass */
		return $eventClass->getName();
	}

	/**
	 * Registers all the events in the given Listener class
	 *
	 * @throws PluginException
	 */
	public function registerEvents(Listener $listener, Plugin $plugin) : void{
		if(!$plugin->isEnabled()){
			throw new PluginException("Plugin attempted to register " . get_class($listener) . " while not enabled");
		}

		$reflection = new \ReflectionClass(get_class($listener));
		foreach($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method){
			$tags = Utils::parseDocComment((string) $method->getDocComment());
			if(isset($tags[ListenerMethodTags::NOT_HANDLER]) || ($eventClass = $this->getEventsHandledBy($method)) === null){
				continue;
			}
			$handlerClosure = $method->getClosure($listener);
			if($handlerClosure === null) throw new AssumptionFailedError("This should never happen");

			try{
				$priority = isset($tags[ListenerMethodTags::PRIORITY]) ? EventPriority::fromString($tags[ListenerMethodTags::PRIORITY]) : EventPriority::NORMAL;
			}catch(\InvalidArgumentException $e){
				throw new PluginException("Event handler " . Utils::getNiceClosureName($handlerClosure) . "() declares invalid/unknown priority \"" . $tags[ListenerMethodTags::PRIORITY] . "\"");
			}

			$handleCancelled = false;
			if(isset($tags[ListenerMethodTags::HANDLE_CANCELLED])){
				if(!is_a($eventClass, Cancellable::class, true)){
					throw new PluginException(sprintf(
						"Event handler %s() declares @%s for non-cancellable event of type %s",
						Utils::getNiceClosureName($handlerClosure),
						ListenerMethodTags::HANDLE_CANCELLED,
						$eventClass
					));
				}
				switch(strtolower($tags[ListenerMethodTags::HANDLE_CANCELLED])){
					case "true":
					case "":
						$handleCancelled = true;
						break;
					case "false":
						break;
					default:
						throw new PluginException("Event handler " . Utils::getNiceClosureName($handlerClosure) . "() declares invalid @" . ListenerMethodTags::HANDLE_CANCELLED . " value \"" . $tags[ListenerMethodTags::HANDLE_CANCELLED] . "\"");
				}
			}

			$this->registerEvent($eventClass, $handlerClosure, $priority, $plugin, $handleCancelled);
		}
	}

	/**
	 * @param string $event Class name that extends Event
	 *
	 * @phpstan-template TEvent of Event
	 * @phpstan-param class-string<TEvent> $event
	 * @phpstan-param \Closure(TEvent) : void $handler
	 * @phpstan-return RegisteredListener<TEvent>
	 *
	 * @throws \ReflectionException
	 */
	public function registerEvent(string $event, \Closure $handler, int $priority, Plugin $plugin, bool $handleCancelled = false) : RegisteredListener{
		if(!is_subclass_of($event, Event::class)){
			throw new PluginException($event . " is not an Event");
		}

		$handlerName = Utils::getNiceClosureName($handler);

		$reflect = new \ReflectionFunction($handler);
		if($reflect->isGenerator()){
			throw new PluginException("Generator function $handlerName cannot be used as an event handler");
		}

		if(!$plugin->isEnabled()){
			throw new PluginException("Plugin attempted to register event handler " . $handlerName . "() to event " . $event . " while not enabled");
		}

		$pulse = PulseZones::getEventHandlerZone($event, $handlerName, $plugin->getDescription()->getFullName());

		$registeredListener = new RegisteredListener($handler, $priority, $plugin, $handleCancelled, $pulse);
		HandlerListManager::global()->getListFor($event)->register($registeredListener);
		return $registeredListener;
	}
}
