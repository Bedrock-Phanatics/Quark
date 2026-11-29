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

use quark\command\Command;
use quark\command\CommandExecutor;
use quark\command\CommandSender;
use quark\command\PluginCommand;
use quark\lang\KnownTranslationFactory;
use quark\scheduler\TaskScheduler;
use quark\Server;
use quark\utils\Config;
use quark\utils\Filesystem;
use quark\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function basename;
use function copy;
use function count;
use function dirname;
use function file_exists;
use function in_array;
use function is_dir;
use function is_file;
use function is_link;
use function rtrim;
use function str_contains;
use function str_replace;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use const DIRECTORY_SEPARATOR;

abstract class PluginBase implements Plugin, CommandExecutor{
	private const CONFIG_FILENAMES = ["config.toml", "config.yml", "config.yaml"];

	private bool $isEnabled = false;

	private string $resourceFolder;

	private ?Config $config = null;

	private PluginLogger $logger;
	private TaskScheduler $scheduler;

	public function __construct(
		private PluginLoader $loader,
		private Server $server,
		private PluginDescription $description,
		private string $dataFolder,
		private string $configFolder,
		private string $file
	){
		$this->dataFolder = rtrim($dataFolder, "/" . DIRECTORY_SEPARATOR) . "/";
		//TODO: this is accessed externally via reflection, not unused
		$this->file = rtrim($file, "/" . DIRECTORY_SEPARATOR) . "/";
		$this->resourceFolder = Path::join($this->file, "resources") . "/";

		$this->configFolder = rtrim($configFolder, "/" . DIRECTORY_SEPARATOR);

		$prefix = $this->description->getPrefix();
		$this->logger = new PluginLogger($server->getLogger(), $prefix !== "" ? $prefix : $this->getName());
		$this->scheduler = new TaskScheduler($this->getFullName());

		$this->onLoad();

		$this->registerManifestCommands();
	}

	/**
	 * Called when the plugin is loaded, before calling onEnable()
	 */
	protected function onLoad() : void{

	}

	/**
	 * Called when the plugin is enabled
	 */
	protected function onEnable() : void{

	}

	/**
	 * Called when the plugin is disabled
	 * Use this to free open things and finish actions
	 */
	protected function onDisable() : void{

	}

	final public function isEnabled() : bool{
		return $this->isEnabled;
	}

	/**
	 * Called by the plugin manager when the plugin is enabled or disabled to inform the plugin of its enabled state.
	 *
	 * @internal This is intended for core use only and should not be used by plugins
	 * @see PluginManager::enablePlugin()
	 * @see PluginManager::disablePlugin()
	 */
	final public function onEnableStateChange(bool $enabled) : void{
		if($this->isEnabled !== $enabled){
			$this->isEnabled = $enabled;
			if($this->isEnabled){
				$this->onEnable();
			}else{
				$this->onDisable();
			}
		}
	}

	final public function isDisabled() : bool{
		return !$this->isEnabled;
	}

	final public function getDataFolder() : string{
		return $this->dataFolder;
	}

	final public function getConfigFolder() : string{
		Filesystem::ensureDirectory($this->configFolder);
		return $this->configFolder . "/";
	}

	final public function getDescription() : PluginDescription{
		return $this->description;
	}

	public function getLogger() : \AttachableLogger{
		return $this->logger;
	}

	/**
	 * Registers commands declared in the plugin manifest
	 */
	private function registerManifestCommands() : void{
		$pluginCmds = [];

		foreach(Utils::stringifyKeys($this->description->getCommands()) as $key => $data){
			if(str_contains($key, ":")){
				$this->logger->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_commandError($key, $this->description->getFullName(), ":")));
				continue;
			}

			$newCmd = new PluginCommand($key, $this, $this);
			if(($description = $data->getDescription()) !== null){
				$newCmd->setDescription($description);
			}

			if(($usageMessage = $data->getUsageMessage()) !== null){
				$newCmd->setUsage($usageMessage);
			}

			$aliasList = [];
			foreach($data->getAliases() as $alias){
				if(str_contains($alias, ":")){
					$this->logger->error($this->server->getLanguage()->translate(KnownTranslationFactory::quark_plugin_aliasError($alias, $this->description->getFullName(), ":")));
					continue;
				}
				$aliasList[] = $alias;
			}

			$newCmd->setAliases($aliasList);

			$newCmd->setPermission($data->getPermission());

			if(($permissionDeniedMessage = $data->getPermissionDeniedMessage()) !== null){
				$newCmd->setPermissionMessage($permissionDeniedMessage);
			}

			$pluginCmds[] = $newCmd;
		}

		if(count($pluginCmds) > 0){
			$this->server->getCommandMap()->registerAll($this->description->getName(), $pluginCmds);
		}
	}

	/**
	 * @return Command|PluginOwned|null
	 * @phpstan-return (Command&PluginOwned)|null
	 */
	public function getCommand(string $name){
		$command = $this->server->getPluginCommand($name);
		if($command === null || $command->getOwningPlugin() !== $this){
			$command = $this->server->getPluginCommand(strtolower($this->description->getName()) . ":" . $name);
		}

		if($command instanceof PluginOwned && $command->getOwningPlugin() === $this){
			return $command;
		}else{
			return null;
		}
	}

	/**
	 * @param string[] $args
	 */
	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		return false;
	}

	/**
	 * Returns the path to the folder where the plugin's embedded resource files are usually located.
	 * Note: This is NOT the same as the data folder. The files in this folder should be considered read-only.
	 */
	public function getResourceFolder() : string{
		return $this->resourceFolder;
	}

	/**
	 * Returns the full path to a data file in the plugin's resources folder.
	 * This path can be used with standard PHP functions like fopen() or file_get_contents().
	 *
	 * Note: Any path returned by this function should be considered READ-ONLY.
	 */
	public function getResourcePath(string $filename) : string{
		return Path::join($this->getResourceFolder(), $filename);
	}

	/**
	 * Saves an embedded resource to its relative location in the data folder.
	 * The main configuration is saved to the configuration folder.
	 */
	public function saveResource(string $filename, bool $replace = false) : bool{
		if(trim($filename) === ""){
			return false;
		}

		$source = Path::join($this->resourceFolder, $filename);
		$destination = Path::join($this->dataFolder, $filename);
		if(!is_file($source) || !Path::isBasePath($this->resourceFolder, $source) || !Path::isBasePath($this->dataFolder, $destination)){
			return false;
		}

		if(in_array(strtolower(Path::makeRelative($source, $this->resourceFolder)), self::CONFIG_FILENAMES, true)){
			[, $saved] = $this->prepareConfigFile($source, $replace);
			if($saved){
				$this->config = null;
			}
			return $saved;
		}

		if(is_link($destination) || (file_exists($destination) && !$replace)){
			return false;
		}

		Filesystem::ensureDirectory(dirname($destination));
		return copy($source, $destination);
	}

	/**
	 * Returns all the resources packaged with the plugin in the form ["path/in/resources" => SplFileInfo]
	 *
	 * @return \SplFileInfo[]
	 */
	public function getResources() : array{
		$resources = [];
		if(is_dir($this->resourceFolder)){
			/** @var \SplFileInfo $resource */
			foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->resourceFolder, \FilesystemIterator::SKIP_DOTS)) as $resource){
				if($resource->isFile()){
					$path = str_replace(DIRECTORY_SEPARATOR, "/", substr((string) $resource, strlen($this->resourceFolder)));
					$resources[$path] = $resource;
				}
			}
		}

		return $resources;
	}

	public function getConfig() : Config{
		if($this->config === null){
			$this->reloadConfig();
		}

		return $this->config;
	}

	public function saveConfig() : void{
		$this->getConfig()->save();
	}

	/**
	 * Saves the bundled configuration if no user configuration exists.
	 */
	public function saveDefaultConfig() : bool{
		[, $saved] = $this->prepareConfigFile();
		return $saved;
	}

	public function reloadConfig() : void{
		$this->getConfigFolder();
		[$file] = $this->prepareConfigFile();
		$this->config = new Config($file);
	}

	private function findConfigFile(string $folder) : ?string{
		foreach(self::CONFIG_FILENAMES as $filename){
			$file = Path::join($folder, $filename);
			if(is_link($file) || (file_exists($file) && !is_file($file))){
				throw new \RuntimeException("Plugin configuration must be a regular file: $file");
			}
			if(is_file($file)){
				return $file;
			}
		}
		return null;
	}

	/** @return array{string, bool} Path and whether a bundled resource was written */
	private function prepareConfigFile(?string $resource = null, bool $replace = false) : array{
		$existing = $this->findConfigFile($this->configFolder);
		if($existing !== null){
			if(!$replace || $resource === null || basename($existing) !== strtolower(basename($resource))){
				return [$existing, false];
			}
		}elseif(($legacy = $this->findConfigFile($this->dataFolder)) !== null){
			Filesystem::ensureDirectory(dirname($legacy));
			$file = Path::join($this->getConfigFolder(), basename($legacy));
			Filesystem::atomicWrite($file, Filesystem::fileGetContents($legacy), permissionsFrom: $legacy);
			return [$file, false];
		}

		foreach($resource === null ? self::CONFIG_FILENAMES : [strtolower(basename($resource))] as $filename){
			$source = $resource ?? $this->getResourcePath($filename);
			if(is_file($source)){
				$file = Path::join($this->getConfigFolder(), $filename);
				Filesystem::atomicWrite($file, Filesystem::fileGetContents($source), $existing !== null ? Filesystem::fileGetContents($existing) : null);
				return [$file, true];
			}
		}
		return [$existing ?? Path::join($this->configFolder, self::CONFIG_FILENAMES[0]), false];
	}

	final public function getServer() : Server{
		return $this->server;
	}

	final public function getName() : string{
		return $this->description->getName();
	}

	final public function getFullName() : string{
		return $this->description->getFullName();
	}

	protected function getFile() : string{
		return $this->file;
	}

	public function getPluginLoader() : PluginLoader{
		return $this->loader;
	}

	public function getScheduler() : TaskScheduler{
		return $this->scheduler;
	}
}
