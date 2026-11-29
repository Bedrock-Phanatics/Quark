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
use quark\world\format\io\exception\UnsupportedWorldFormatException;
use quark\world\format\io\leveldb\LevelDB;
use quark\world\format\io\zigrite\ZigriteDB;
use Symfony\Component\Filesystem\Path;
use Zigrite\Exception as ZigriteException;
use Zigrite\World as ZigriteWorld;
use function basename;
use function bin2hex;
use function copy;
use function date;
use function dirname;
use function disk_free_space;
use function extension_loaded;
use function fclose;
use function file_exists;
use function filesize;
use function fopen;
use function fsync;
use function hash_file;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function phpversion;
use function preg_match;
use function random_bytes;
use function readlink;
use function realpath;
use function rename;
use function round;
use function rtrim;
use function scandir;
use function str_starts_with;
use function substr;
use function version_compare;
use const SCANDIR_SORT_NONE;

/**
 * Converts unloaded worlds between LevelDB and ZigriteDB with ZigriteDB's native converter, which copies every
 * database record and world file as is and compares the result with the source before handing it over.
 *
 * The converted world is built in a hidden folder next to the world. Activation moves the world to a hidden
 * ".<name>.original-*" folder, moves the converted world into its place, then moves the original to the backups.
 * recover() finishes or undoes that after a crash, so a world folder is never left missing.
 */
final class WorldMigration{
	public const MODE_OFF = "off";
	public const MODE_MANUAL = "manual";
	public const MODE_AUTOMATIC = "automatic";

	public const LEVELDB = "leveldb";
	public const ZIGRITEDB = "zigritedb";

	/** Hidden folders a conversion leaves next to the world, including the native converter's own partial output. */
	public const STAGING_PATTERN = '/^\..+\.converting-[0-9a-f]{8}(?:\.zigrite-partial)?$/sD';
	private const ORIGINAL_PATTERN = '/^\.(.+)\.original-([0-9a-f]{8})$/sD';

	private const STATUS_NEEDS_MIGRATION = 16;

	private function __construct(){
		//NOOP
	}

	/**
	 * @throws UnsupportedWorldFormatException
	 */
	public static function checkSupported() : void{
		$version = extension_loaded("zigritedb") ? phpversion("zigritedb") : false;
		//older converters store chunk metadata where ZigriteDB worlds don't read it
		if($version === false || version_compare($version, "0.3.3", "<")){
			throw new UnsupportedWorldFormatException("Converting worlds needs ext-zigritedb 0.3.3 or newer, found " . ($version === false ? "none" : $version));
		}
		if(!ZigriteWorld::isSupported()){
			throw new UnsupportedWorldFormatException("ZigriteDB can't store worlds on this platform, so worlds can't be converted here");
		}
	}

	public static function detectFormat(string $path) : ?string{
		$leveldb = LevelDB::isValid($path);
		$zigrite = ZigriteDB::isValid($path);
		return $leveldb === $zigrite ? null : ($leveldb ? self::LEVELDB : self::ZIGRITEDB);
	}

	/**
	 * Whether a ZigriteDB world was written in an older disk format and must be migrated before it can be loaded.
	 */
	public static function needsFormatMigration(string $path) : bool{
		try{
			(new ZigriteWorld($path))->close();
			return false;
		}catch(ZigriteException $e){
			if($e->getCode() === self::STATUS_NEEDS_MIGRATION){
				return true;
			}
			throw $e;
		}
	}

	/**
	 * Converts an unloaded world in place and keeps the original under $backupDir. Blocks until done, which can take
	 * minutes for a large world, so the server only calls it off the main thread or before the world loads.
	 *
	 * @return int[]|string[]
	 * @phpstan-return array{from: string, backup: string, chunk_records: int, other_records: int, bytes: int, files: int}
	 *
	 * @throws \RuntimeException with a message saying what to do
	 */
	public static function convert(string $path, string $format, string $backupDir) : array{
		self::checkSupported();
		$path = rtrim($path, "/\\");
		if(is_link($path)){
			throw new \RuntimeException("$path is a symlink. Convert the world in the folder it points to.");
		}
		$sourcePath = realpath($path);
		$backupParent = Path::canonicalize($backupDir);
		$backupPath = realpath($backupParent);
		while($backupPath === false && ($parent = dirname($backupParent)) !== $backupParent){
			$backupParent = $parent;
			$backupPath = realpath($backupParent);
		}
		if($sourcePath !== false && $backupPath !== false && str_starts_with($backupPath . "/", $sourcePath . "/")){
			throw new \InvalidArgumentException("World backups must be outside the world being converted");
		}
		$from = self::detectFormat($path);
		if($from === null){
			throw new \RuntimeException("$path is not a LevelDB or ZigriteDB world");
		}
		if($format !== self::LEVELDB && $format !== self::ZIGRITEDB){
			throw new \InvalidArgumentException("Worlds can only be converted to " . self::LEVELDB . " or " . self::ZIGRITEDB);
		}
		$formatMigration = $from === self::ZIGRITEDB && $format === self::ZIGRITEDB;
		if($from === $format && !($formatMigration && self::needsFormatMigration($path))){
			throw new \RuntimeException("$path is already a $format world");
		}
		if($from === self::LEVELDB){
			self::checkLocalLevelDBLock($path);
		}

		$parent = dirname($path);
		$name = basename($path);
		$upgradeBeforeExport = $from === self::ZIGRITEDB && $format === self::LEVELDB && self::needsFormatMigration($path);
		self::checkFreeSpace($path, $parent, $format, $upgradeBeforeExport);
		$staging = Path::join($parent, ".$name.converting-" . bin2hex(random_bytes(4)));
		$upgraded = null;
		try{
			if($upgradeBeforeExport){
				$upgraded = Path::join($parent, ".$name.converting-" . bin2hex(random_bytes(4)));
				ZigriteWorld::migrate($path, $upgraded);
				ZigriteWorld::verify($upgraded);
			}
			$result = match(true){
				$formatMigration => ZigriteWorld::migrate($path, $staging),
				$format === self::ZIGRITEDB => ZigriteWorld::importBedrock($path, $staging),
				default => ZigriteWorld::exportBedrock($upgraded ?? $path, $staging)
			};
			if($formatMigration){
				ZigriteWorld::verify($staging);
			}
			if($format === self::LEVELDB){
				$result["files"] = ($result["files"] ?? 0) + self::copyExportExtras($path, $staging);
			}
		}catch(\Throwable $e){
			self::removeQuietly($staging);
			throw new \RuntimeException("Could not convert $path, the world was not changed: " . $e->getMessage(), 0, $e);
		}finally{
			if($upgraded !== null){
				self::removeQuietly($upgraded);
			}
		}

		$original = Path::join($parent, ".$name.original-" . bin2hex(random_bytes(4)));
		if(!@rename($path, $original)){
			self::removeQuietly($staging);
			throw new \RuntimeException("Could not move $path aside to activate the converted world, the world was not changed");
		}
		self::syncDirectory($parent);
		if(!@rename($staging, $path)){
			if(@rename($original, $path)){
				self::removeQuietly($staging);
				throw new \RuntimeException("Could not activate the converted world, the original was put back at $path");
			}
			throw new \RuntimeException("Could not activate the converted world or put the original back. The original is at $original and the server puts it back on its next start");
		}
		self::syncDirectory($parent);

		return [
			"from" => $from,
			"backup" => self::moveToBackups($original, $name, $from, $backupDir),
			"chunk_records" => $result["chunk_records"] ?? 0,
			"other_records" => $result["other_records"] ?? 0,
			"bytes" => $result["bytes"] ?? 0,
			"files" => $result["files"] ?? 0
		];
	}

	/**
	 * Checks every frame of every region of an unloaded ZigriteDB world.
	 *
	 * @return int[]
	 * @phpstan-return array<string, int>
	 */
	public static function verify(string $path) : array{
		self::checkSupported();
		$format = self::detectFormat($path);
		if($format !== self::ZIGRITEDB){
			throw new \RuntimeException($format === self::LEVELDB ?
				"Only ZigriteDB worlds have checksums to verify. LevelDB worlds are checked record by record when converted." :
				"$path is not a ZigriteDB world"
			);
		}
		return ZigriteWorld::verify($path);
	}

	/**
	 * Finishes or undoes conversions a crash interrupted in $dir: a world whose folder is missing gets its original
	 * back, and an original left beside a converted world goes to the backups. Staging folders are left for the
	 * usual cleanup.
	 *
	 * @return string[] what was done, for logging
	 * @phpstan-return list<string>
	 */
	public static function recover(string $dir, string $backupDir) : array{
		$done = [];
		$entries = @scandir($dir, SCANDIR_SORT_NONE);
		foreach($entries === false ? [] : $entries as $entry){
			if(preg_match(self::ORIGINAL_PATTERN, $entry, $matches) !== 1 || is_link($original = Path::join($dir, $entry)) || !is_dir($original)){
				continue;
			}
			$world = Path::join($dir, $matches[1]);
			if(!file_exists($world) && !is_link($world)){
				$done[] = @rename($original, $world) ?
					"Restored world $world, its conversion was interrupted before it finished" :
					"Could not restore world $world from $original after an interrupted conversion, move it back by hand";
			}elseif(is_link($world) || self::detectFormat($world) === null){
				$done[] = "Could not restore world $world because the destination is occupied. The original is at $original";
			}else{
				$backup = self::moveToBackups($original, $matches[1], self::detectFormat($original) ?? "unknown", $backupDir);
				$done[] = $backup === $original ?
					"Could not archive the original for $world. It remains at $original" :
					"Finished converting world $world, its original is at $backup";
			}
		}
		if($done !== []){
			self::syncDirectory($dir);
		}
		return $done;
	}

	/** An original that could not be restored still owns its world name. */
	public static function hasInterruptedOriginal(string $path) : bool{
		$path = rtrim($path, "/\\");
		$parent = dirname($path);
		$name = basename($path);
		$entries = @scandir($parent, SCANDIR_SORT_NONE);
		foreach($entries === false ? [] : $entries as $entry){
			if(preg_match(self::ORIGINAL_PATTERN, $entry, $matches) === 1 && $matches[1] === $name && is_dir(Path::join($parent, $entry))){
				return true;
			}
		}
		return false;
	}

	private static function checkLocalLevelDBLock(string $path) : void{
		$lock = realpath(Path::join($path, "db", "LOCK"));
		if($lock === false){
			return;
		}
		// Closing a competing LOCK descriptor releases this process's POSIX locks, even when acquiring the lock failed.
		$descriptors = @scandir("/proc/self/fd", SCANDIR_SORT_NONE);
		foreach($descriptors === false ? [] : $descriptors as $descriptor){
			if(@readlink("/proc/self/fd/$descriptor") === $lock){
				throw new \RuntimeException("Cannot import $path: the LevelDB database is open in this process");
			}
		}
	}

	/**
	 * Returns where the original ended up. When the backups can't take it, for example because they're on another
	 * drive, it's renamed to a hidden backup beside the world instead, so recover() never mistakes it for an
	 * unfinished conversion and puts it back after the converted world is deleted.
	 */
	private static function moveToBackups(string $original, string $name, string $from, string $backupDir) : string{
		$suffix = "$from-" . date("Y-m-d_H-i-s");
		try{
			Filesystem::ensureDirectory($backupDir);
		}catch(\RuntimeException){
			$backupDir = null;
		}
		if($backupDir !== null){
			$backup = self::unusedPath(Path::join($backupDir, "$name-$suffix"));
			if(@rename($original, $backup)){
				self::syncDirectory($backupDir);
				self::syncDirectory(dirname($original));
				return $backup;
			}
		}
		$beside = self::unusedPath(Path::join(dirname($original), ".$name.$suffix-backup"));
		if(!@rename($original, $beside)){
			$beside = self::unusedPath(Path::join(dirname($original), ".$name.backup-" . substr($original, -8)));
			if(!@rename($original, $beside)){
				return $original;
			}
		}
		self::syncDirectory(dirname($original));
		return $beside;
	}

	private static function unusedPath(string $base) : string{
		$path = $base;
		for($i = 2; file_exists($path) || is_link($path); ++$i){
			$path = "$base-$i";
		}
		return $path;
	}

	/**
	 * Fails early instead of filling the disk the running server saves to.
	 * ponytail: factors from real worlds, where an import peaked at 3.4x the size of zlib LevelDB before compaction
	 */
	private static function checkFreeSpace(string $path, string $parent, string $format, bool $upgradeBeforeExport) : void{
		$size = self::measure($path);
		$free = @disk_free_space($parent);
		$needed = (int) ($size * (($format === self::ZIGRITEDB ? 4 : 1.2) + ($upgradeBeforeExport ? 4 : 0)));
		if($free !== false && $free < $needed){
			throw new \RuntimeException("Converting $path needs about " . round($needed / 1048576) . " MB free next to it, but only " . round($free / 1048576) . " MB is free");
		}
	}

	/** The native exporter copies bedrock/. Plugins may also keep files beside it. */
	private static function copyExportExtras(string $source, string $destination, bool $worldRoot = true) : int{
		$files = 0;
		foreach(new \DirectoryIterator($source) as $entry){
			if($entry->isDot()){
				continue;
			}
			$name = $entry->getFilename();
			if($worldRoot && (
				$name === "ZIGRITE" || $name === "bedrock" ||
				($entry->isDir() && preg_match('/^(?:[a-fA-F0-9]{8}-){2}[a-fA-F0-9]{8}\.region$/D', $name) === 1)
			)){
				continue;
			}
			$target = Path::join($destination, $name);
			if($entry->isDir()){
				if(is_link($target) || (!is_dir($target) && (file_exists($target) || !mkdir($target)))){
					throw new \RuntimeException("Could not preserve directory $target");
				}
				$files += self::copyExportExtras($entry->getPathname(), $target, false);
			}else{
				if(file_exists($target) || is_link($target)){
					throw new \RuntimeException("Cannot preserve $name because it also exists in the exported world");
				}
				$sourcePath = $entry->getPathname();
				if(!copy($sourcePath, $target) || ($hash = hash_file("sha256", $sourcePath)) === false || $hash !== hash_file("sha256", $target)){
					throw new \RuntimeException("Could not copy and verify $sourcePath");
				}
				$handle = fopen($target, "r+b");
				if($handle === false){
					throw new \RuntimeException("Could not open $target for syncing");
				}
				try{
					if(!fsync($handle)){
						throw new \RuntimeException("Could not sync $target");
					}
				}finally{
					fclose($handle);
				}
				++$files;
			}
		}
		self::syncDirectory($destination);
		return $files;
	}

	/**
	 * Returns the size of a world's files. A world folder holding another world is refused, since the inner world
	 * would end up buried in the converted world's files and vanish from the world list.
	 */
	private static function measure(string $path) : int{
		$total = 0;
		$entries = @scandir($path, SCANDIR_SORT_NONE);
		if($entries === false){
			throw new \RuntimeException("Could not read world directory $path");
		}
		foreach($entries as $entry){
			if($entry === "." || $entry === ".."){
				continue;
			}
			$child = Path::join($path, $entry);
			if(is_link($child) || (!is_dir($child) && !is_file($child))){
				throw new \RuntimeException("Cannot convert a world containing a link or special file: $child");
			}
			if(!is_dir($child)){
				$total += (int) @filesize($child);
			}elseif(self::detectFormat($child) !== null){
				throw new \RuntimeException("$child is a world inside the world being converted. Move it out first.");
			}else{
				$total += self::measure($child);
			}
		}
		return $total;
	}

	/**
	 * Makes renames in a directory durable, where the OS lets PHP open directories.
	 */
	private static function syncDirectory(string $dir) : void{
		$handle = @fopen($dir, "r");
		if($handle !== false){
			@fsync($handle);
			fclose($handle);
		}
	}

	private static function removeQuietly(string $path) : void{
		try{
			Filesystem::recursiveUnlink($path);
		}catch(\RuntimeException){
			//the cleanup at the next start removes it
		}
	}
}
