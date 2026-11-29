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

namespace quark\world\format\io;

use quark\utils\Filesystem;
use quark\world\DimensionRegistry;
use quark\world\format\Chunk;
use quark\world\generator\GeneratorManager;
use quark\world\generator\normal\Normal;
use quark\world\WorldCreationOptions;
use Symfony\Component\Filesystem\Path;
use function basename;
use function crc32;
use function file_exists;
use function floor;
use function flush;
use function is_link;
use function microtime;
use function random_bytes;
use function rename;
use function round;
use function rtrim;
use const DIRECTORY_SEPARATOR;

class FormatConverter{
	private string $backupPath;
	private \Logger $logger;

	public function __construct(
		private WorldProvider $oldProvider,
		private WritableWorldProviderManagerEntry $newProvider,
		string $backupPath,
		\Logger $logger,
		private int $chunksPerProgressUpdate = 256
	){
		$this->logger = new \quark\log\SourceLogger($logger, "World Converter: " . $this->oldProvider->getWorldData()->getName());

		Filesystem::ensureDirectory($backupPath);
		$nextSuffix = "";
		do{
			$this->backupPath = Path::join($backupPath, basename($this->oldProvider->getPath()) . $nextSuffix);
			$nextSuffix = "_" . crc32(random_bytes(4));
		}while(file_exists($this->backupPath) || is_link($this->backupPath));
	}

	public function getBackupPath() : string{
		return $this->backupPath;
	}

	public function execute() : void{
		try{
			$path = $this->oldProvider->getPath();
			$new = $this->generateNew();
			try{
				$this->populateLevelData($new->getWorldData());
				if($this->oldProvider instanceof MetadataWorldProvider && ($record = $this->oldProvider->loadWorldMetadata()) !== null){
					if(!$new instanceof MetadataWorldProvider){
						throw new \RuntimeException("The new world format can't store world metadata");
					}
					$new->saveWorldMetadata($record);
				}
				$this->convertTerrain($new);
			}finally{
				$new->close();
			}
		}finally{
			$this->oldProvider->close();
		}

		$this->logger->info("Backing up pre-conversion world to " . $this->backupPath);
		if(!@rename($path, $this->backupPath)){
			throw new \RuntimeException("Cannot move original world to " . $this->backupPath . ". The original and converted worlds remain at $path and " . $new->getPath());
		}
		if(!@rename($new->getPath(), $path)){
			if(!@rename($this->backupPath, $path)){
				throw new \RuntimeException("Cannot activate converted world or restore the original. Recover the original from " . $this->backupPath . " before restarting. Converted data remains at " . $new->getPath());
			}
			throw new \RuntimeException("Cannot activate converted world. The original was restored at $path and converted data remains at " . $new->getPath());
		}

		$this->logger->info("Conversion completed");
	}

	private function generateNew() : WritableWorldProvider{
		$this->logger->info("Generating new world");
		$data = $this->oldProvider->getWorldData();

		$convertedOutput = rtrim($this->oldProvider->getPath(), "/" . DIRECTORY_SEPARATOR) . "_converted" . DIRECTORY_SEPARATOR;
		if(file_exists($convertedOutput) || is_link($convertedOutput)){
			throw new \RuntimeException("Previous world conversion data exists at $convertedOutput. Inspect or move it before retrying.");
		}
		$this->newProvider->generate($convertedOutput, $data->getName(), WorldCreationOptions::create()
			//TODO: defaulting to NORMAL here really isn't very good behaviour, but it's consistent with what we already
			//did previously; besides, WorldManager checks for unknown generators before this is reached anyway.
			->setGeneratorClass(GeneratorManager::getInstance()->getGenerator($data->getGenerator())?->getGeneratorClass() ?? Normal::class)
			->setGeneratorOptions($data->getGeneratorOptions())
			->setSeed($data->getSeed())
			->setSpawnPosition($data->getSpawn())
			->setDifficulty($data->getDifficulty())
			->setDimension(DimensionRegistry::getInstance()->get($data->getDimension()) ?? throw new \RuntimeException("Unknown dimension \"{$data->getDimension()}\""))
		);

		return $this->newProvider->fromPath($convertedOutput, $this->logger);
	}

	private function populateLevelData(WorldData $data) : void{
		$this->logger->info("Converting world manifest");
		$oldData = $this->oldProvider->getWorldData();
		$data->setDifficulty($oldData->getDifficulty());
		$data->setLightningLevel($oldData->getLightningLevel());
		$data->setLightningTime($oldData->getLightningTime());
		$data->setRainLevel($oldData->getRainLevel());
		$data->setRainTime($oldData->getRainTime());
		$data->setSpawn($oldData->getSpawn());
		$data->setTime($oldData->getTime());

		$data->save();
		$this->logger->info("Finished converting manifest");
		//TODO: add more properties as-needed
	}

	private function convertTerrain(WritableWorldProvider $new) : void{
		$this->logger->info("Calculating chunk count");
		$count = $this->oldProvider->calculateChunkCount();
		$this->logger->info("Discovered $count chunks");

		$counter = 0;

		$start = microtime(true);
		$thisRound = $start;
		foreach($this->oldProvider->getAllChunks(!$this->oldProvider instanceof MetadataWorldProvider, $this->logger) as $coords => $loadedChunkData){
			[$chunkX, $chunkZ] = $coords;
			$flags = Chunk::DIRTY_FLAGS_ALL;
			if($loadedChunkData->getData()->getMetadata() !== null){
				if(!$new instanceof MetadataWorldProvider){
					throw new \RuntimeException("Chunk $chunkX $chunkZ holds metadata, which the new world format can't store");
				}
				$flags |= Chunk::DIRTY_FLAG_METADATA;
			}
			$new->saveChunk($chunkX, $chunkZ, $loadedChunkData->getData(), $flags);
			$counter++;
			if(($counter % $this->chunksPerProgressUpdate) === 0){
				$time = microtime(true);
				$diff = $time - $thisRound;
				$thisRound = $time;
				$this->logger->info("Converted $counter / $count chunks (" . floor($this->chunksPerProgressUpdate / $diff) . " chunks/sec)");
				flush();
			}
			if(($counter % (2 ** 16)) === 0){
				$new->doGarbageCollection();
			}
		}
		$total = microtime(true) - $start;
		$this->logger->info("Converted $counter / $counter chunks in " . round($total, 3) . " seconds (" . floor($counter / $total) . " chunks/sec)");
	}
}
