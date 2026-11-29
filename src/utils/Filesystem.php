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

namespace quark\utils;

use pocketmine\errorhandler\ErrorToExceptionHandler;
use Symfony\Component\Filesystem\Path;
use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function copy;
use function count;
use function dirname;
use function fclose;
use function fflush;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function flock;
use function fopen;
use function fsync;
use function ftruncate;
use function fwrite;
use function getmypid;
use function is_dir;
use function is_file;
use function is_link;
use function is_writable;
use function ltrim;
use function mkdir;
use function random_bytes;
use function realpath;
use function rename;
use function rmdir;
use function rtrim;
use function scandir;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function uksort;
use function unlink;
use function usort;
use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use const SCANDIR_SORT_NONE;

final class Filesystem{
	/** @var resource[] */
	private static array $lockFileHandles = [];
	/**
	 * @var string[]
	 * @phpstan-var array<string, string>
	 */
	private static array $cleanedPaths = [
		\quark\PATH => self::CLEAN_PATH_SRC_PREFIX
	];

	public const CLEAN_PATH_SRC_PREFIX = "pmsrc";
	public const CLEAN_PATH_PLUGINS_PREFIX = "plugins";

	private function __construct(){
		//NOOP
	}

	public static function ensureDirectory(string $path) : void{
		for($part = $path; $part !== dirname($part); $part = dirname($part)){
			if(is_link($part)){
				throw new \RuntimeException("Directory path contains a symbolic link: $part");
			}
		}
		if(!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path)){
			throw new \RuntimeException("Cannot create directory: $path");
		}
	}

	public static function retainNewestFiles(string $directory, string $prefix, string $suffix, int $limit, ?string $keep = null) : void{
		if($limit === 0){
			return;
		}
		if($limit < 0 || !is_dir($directory) || is_link($directory)){
			throw new \InvalidArgumentException("Invalid retention directory or limit: $directory");
		}
		$files = [];
		foreach(new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO) as $entry){
			if($entry instanceof \SplFileInfo && $entry->isFile() && !$entry->isLink() && str_starts_with($entry->getFilename(), $prefix) && str_ends_with($entry->getFilename(), $suffix)){
				$files[] = [$entry->getMTime(), $entry->getFilename(), $entry->getPathname()];
			}
		}
		$keepName = $keep === null ? null : basename($keep);
		usort($files, static function(array $a, array $b) use ($keepName) : int{
			if($a[1] === $keepName){ return -1; }
			if($b[1] === $keepName){ return 1; }
			$modified = $b[0] <=> $a[0];
			return $modified !== 0 ? $modified : $b[1] <=> $a[1];
		});
		for($i = $limit, $total = count($files); $i < $total; ++$i){
			$path = $files[$i][2];
			if(is_file($path) && !is_link($path) && !@unlink($path)){
				throw new \RuntimeException("Cannot remove expired diagnostic or log file: $path");
			}
		}
	}

	/**
	 * Deletes a file or a directory with everything in it. Links are removed without touching what they point to.
	 *
	 * @throws \RuntimeException if anything could not be deleted
	 */
	public static function recursiveUnlink(string $dir) : void{
		if(is_link($dir)){
			//directory links on Windows can only be removed with rmdir()
			if(!@unlink($dir) && !@rmdir($dir)){
				throw new \RuntimeException("Failed to remove link $dir");
			}
		}elseif(is_dir($dir)){
			$objects = Utils::assumeNotFalse(scandir($dir, SCANDIR_SORT_NONE), "scandir() shouldn't return false when is_dir() returns true");
			foreach($objects as $object){
				if($object !== "." && $object !== ".."){
					self::recursiveUnlink(Path::join($dir, $object));
				}
			}
			if(!@rmdir($dir)){
				throw new \RuntimeException("Failed to remove directory $dir");
			}
		}elseif(is_file($dir) && !@unlink($dir)){
			throw new \RuntimeException("Failed to remove file $dir");
		}
	}

	/**
	 * Recursively copies a directory to a new location. The parent directories for the destination must exist.
	 */
	public static function recursiveCopy(string $origin, string $destination) : void{
		if(!is_dir($origin)){
			throw new \RuntimeException("$origin does not exist, or is not a directory");
		}
		if(!is_dir($destination)){
			if(file_exists($destination)){
				throw new \RuntimeException("$destination already exists, and is not a directory");
			}
			if(!is_dir(dirname($destination))){
				//if the parent dir doesn't exist, the user most likely made a mistake
				throw new \RuntimeException("The parent directory of $destination does not exist, or is not a directory");
			}
			try{
				ErrorToExceptionHandler::trap(fn() => mkdir($destination));
			}catch(\ErrorException $e){
				if(!is_dir($destination)){
					throw new \RuntimeException("Failed to create output directory $destination: " . $e->getMessage());
				}
			}
		}
		self::recursiveCopyInternal($origin, $destination);
	}

	private static function recursiveCopyInternal(string $origin, string $destination) : void{
		if(is_link($origin)){
			//following links could copy files from elsewhere or loop forever
			return;
		}
		if(is_dir($origin)){
			if(!is_dir($destination)){
				if(file_exists($destination)){
					throw new \RuntimeException("Path $destination does not exist, or is not a directory");
				}
				if(!@mkdir($destination)){
					throw new \RuntimeException("Failed to create directory $destination");
				}
			}
			$objects = Utils::assumeNotFalse(scandir($origin, SCANDIR_SORT_NONE));
			foreach($objects as $object){
				if($object === "." || $object === ".."){
					continue;
				}
				self::recursiveCopyInternal(Path::join($origin, $object), Path::join($destination, $object));
			}
		}else{
			$dirName = dirname($destination);
			if(!is_dir($dirName)){ //the destination folder should already exist
				throw new AssumptionFailedError("The destination folder should have been created in the parent call");
			}
			if(!@copy($origin, $destination)){
				throw new \RuntimeException("Failed to copy $origin to $destination");
			}
		}
	}

	public static function addCleanedPath(string $path, string $replacement) : void{
		self::$cleanedPaths[$path] = $replacement;
		uksort(self::$cleanedPaths, function(string $str1, string $str2) : int{
			return strlen($str2) <=> strlen($str1); //longest first
		});
	}

	/**
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	public static function getCleanedPaths() : array{ return self::$cleanedPaths; }

	public static function cleanPath(string $path) : string{
		$result = str_replace([DIRECTORY_SEPARATOR, ".php", "phar://"], ["/", "", ""], $path);

		//remove relative paths
		//this should probably never have integer keys, but it's safer than making PHPStan ignore it
		foreach(Utils::stringifyKeys(self::$cleanedPaths) as $cleanPath => $replacement){
			$cleanPath = rtrim(str_replace([DIRECTORY_SEPARATOR, "phar://"], ["/", ""], $cleanPath), "/");
			if(str_starts_with($result, $cleanPath)){
				$result = ltrim(str_replace($cleanPath, $replacement, $result), "/");
			}
		}
		return $result;
	}

	/**
	 * Attempts to get a lock on the specified file, creating it if it does not exist. This is typically used for IPC to
	 * inform other processes that some file or folder is already in use, to avoid data corruption.
	 * If this function succeeds in gaining a lock on the file, it writes the current PID to the file.
	 *
	 * @return int|null Process ID of the current holder, -1 if unavailable, or null on success.
	 * @throws \InvalidArgumentException if the lock file path is invalid (e.g. parent directory doesn't exist, permission denied)
	 */
	public static function createLockFile(string $lockFilePath) : ?int{
		if(is_link($lockFilePath)){
			throw new \InvalidArgumentException("Lock file cannot be a symbolic link: $lockFilePath");
		}
		try{
			$resource = ErrorToExceptionHandler::trapAndRemoveFalse(fn() => fopen($lockFilePath, "a+b"));
		}catch(\ErrorException $e){
			throw new \InvalidArgumentException("Failed to open lock file: " . $e->getMessage(), 0, $e);
		}
		if(!flock($resource, LOCK_EX | LOCK_NB)){
			fclose($resource);
			return -1;
		}
		$pid = (string) getmypid();
		if(!@ftruncate($resource, 0) || @fwrite($resource, $pid) !== strlen($pid) || !@fflush($resource)){
			fclose($resource);
			throw new \InvalidArgumentException("Failed to write lock file: $lockFilePath");
		}
		self::$lockFileHandles[realpath($lockFilePath)] = $resource; //keep the resource alive to preserve the lock
		return null;
	}

	/**
	 * Releases a file lock previously acquired by createLockFile().
	 *
	 * @throws \InvalidArgumentException if the lock file path is invalid (e.g. parent directory doesn't exist, permission denied)
	 */
	public static function releaseLockFile(string $lockFilePath) : void{
		$lockFilePath = realpath($lockFilePath);
		if($lockFilePath === false){
			throw new \InvalidArgumentException("Invalid lock file path");
		}
		if(isset(self::$lockFileHandles[$lockFilePath])){
			flock(self::$lockFileHandles[$lockFilePath], LOCK_UN);
			fclose(self::$lockFileHandles[$lockFilePath]);
			unset(self::$lockFileHandles[$lockFilePath]);
		}
	}

	/**
	 * Replace an unchanged file, or create a new file when $original is null.
	 * A new file can inherit permissions from an existing file.
	 */
	public static function atomicWrite(string $path, #[\SensitiveParameter] string $content, #[\SensitiveParameter] ?string $original = null, ?string $permissionsFrom = null) : void{
		if(is_link($path) || ($original !== null && !is_writable($path))){
			throw new \RuntimeException("Cannot write configuration: $path");
		}
		$tmp = $path . "." . bin2hex(random_bytes(8)) . ".tmp";
		$stream = @fopen($tmp, "xb");
		if($stream === false){
			throw new \RuntimeException("Cannot create temporary configuration: $tmp");
		}
		try{
			try{
				$mode = false;
				if(DIRECTORY_SEPARATOR === "/" && ($permissionsFrom !== null || $original !== null)){
					$mode = @fileperms($permissionsFrom ?? $path);
					if($mode === false && $permissionsFrom !== null){
						throw new \RuntimeException("Cannot read configuration permissions: $permissionsFrom");
					}
				}
				if(($mode !== false && !@chmod($tmp, $mode & 0777)) || @fwrite($stream, $content) !== strlen($content) || !@fsync($stream)){
					throw new \RuntimeException("Cannot write configuration: $path");
				}
			}finally{
				fclose($stream);
			}
			clearstatcache(true, $path);
			if(is_link($path) || ($original === null ? file_exists($path) : self::fileGetContents($path) !== $original)){
				throw new \RuntimeException("Configuration changed before replacement: $path");
			}
			if(!@rename($tmp, $path)){
				throw new \RuntimeException("Cannot replace configuration: $path");
			}
		}finally{
			if(is_file($tmp)){
				@unlink($tmp);
			}
		}
	}

	/**
	 * Wrapper around file_put_contents() which writes to a temporary file before overwriting the original. If the disk
	 * is full, writing to the temporary file will fail before the original file is modified, leaving it untouched.
	 *
	 * This is necessary because file_put_contents() destroys the data currently in the file if it fails to write the
	 * new contents.
	 *
	 * @param resource|null $context Context to pass to file_put_contents
	 *
	 * @throws \RuntimeException if the operation failed for any reason
	 */
	public static function safeFilePutContents(string $fileName, string $contents, int $flags = 0, $context = null, bool $sync = false) : void{
		$directory = dirname($fileName);
		if(!is_dir($directory)){
			throw new \RuntimeException("Target directory path does not exist or is not a directory");
		}
		if(is_dir($fileName)){
			throw new \RuntimeException("Target file path already exists and is not a file");
		}

		$temporaryFileName = $fileName . "." . bin2hex(random_bytes(8)) . ".tmp";
		$renamed = false;
		try{
			$written = ErrorToExceptionHandler::trap(fn() => $context !== null ?
				file_put_contents($temporaryFileName, $contents, $flags, $context) :
				file_put_contents($temporaryFileName, $contents, $flags)
			);
			if($written !== strlen($contents)){
				throw new \RuntimeException("Incomplete write to temporary file $temporaryFileName");
			}
			if($sync){
				$stream = ErrorToExceptionHandler::trapAndRemoveFalse(fn() => $context !== null ? fopen($temporaryFileName, "r+b", false, $context) : fopen($temporaryFileName, "r+b"));
				try{
					if(!@fsync($stream)){
						throw new \RuntimeException("Failed to sync temporary file $temporaryFileName");
					}
				}finally{
					fclose($stream);
				}
			}
			$renamed = $context !== null ? @rename($temporaryFileName, $fileName, $context) : @rename($temporaryFileName, $fileName);
			if(!$renamed){
				throw new \RuntimeException("Failed to replace $fileName with $temporaryFileName");
			}
		}catch(\ErrorException $e){
			throw new \RuntimeException("Failed to write to temporary file $temporaryFileName: " . $e->getMessage(), 0, $e);
		}finally{
			if(!$renamed){
				$context !== null ? @unlink($temporaryFileName, $context) : @unlink($temporaryFileName);
			}
		}
	}

	/**
	 * Wrapper around file_get_contents() which throws an exception instead of generating E_* errors.
	 *
	 * @phpstan-param resource|null       $context
	 * @phpstan-param 0|positive-int      $offset
	 * @phpstan-param 0|positive-int|null $length
	 *
	 * @throws \RuntimeException
	 */
	public static function fileGetContents(string $fileName, bool $useIncludePath = false, $context = null, int $offset = 0, ?int $length = null) : string{
		try{
			return ErrorToExceptionHandler::trapAndRemoveFalse(fn() => file_get_contents($fileName, $useIncludePath, $context, $offset, $length));
		}catch(\ErrorException $e){
			throw new \RuntimeException("Failed to read file $fileName: " . $e->getMessage(), 0, $e);
		}
	}
}
