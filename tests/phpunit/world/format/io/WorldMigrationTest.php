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

use Bedwire\Nbt;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\world\format\PalettedBlockArray;
use quark\block\RuntimeBlockStateRegistry;
use quark\block\utils\StairShape;
use quark\block\VanillaBlocks;
use quark\data\bedrock\block\BlockStateData;
use quark\data\bedrock\block\BlockStateNames;
use quark\data\bedrock\WorldDataVersions;
use quark\event\EventPriority;
use quark\event\HandlerListManager;
use quark\event\RegisteredListener;
use quark\event\world\WorldLoadEvent;
use quark\FilesystemPaths;
use quark\lang\Language;
use quark\math\Facing;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\serializer\ChunkSerializer;
use quark\plugin\Plugin;
use quark\pulse\Pulse;
use quark\scheduler\AsyncPool;
use quark\scheduler\AsyncTask;
use quark\Server;
use quark\ServerConfigGroup;
use quark\thread\log\AttachableThreadSafeLogger;
use quark\utils\Filesystem;
use quark\utils\Utils;
use quark\world\format\Chunk;
use quark\world\format\io\leveldb\ChunkDataKey;
use quark\world\format\io\leveldb\LevelDB;
use quark\world\format\io\zigrite\ZigriteDB;
use quark\world\metadata\ChunkMetadata;
use quark\world\metadata\Retention;
use quark\world\WorldCreationOptions;
use quark\world\WorldManager;
use Symfony\Component\Filesystem\Path;
use function array_filter;
use function array_map;
use function array_shift;
use function array_unique;
use function array_values;
use function basename;
use function bin2hex;
use function chr;
use function count;
use function dirname;
use function explode;
use function extension_loaded;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fseek;
use function fwrite;
use function glob;
use function hash;
use function implode;
use function is_dir;
use function mkdir;
use function pack;
use function phpversion;
use function random_bytes;
use function rename;
use function scandir;
use function str_repeat;
use function strrev;
use function symlink;
use function sys_get_temp_dir;
use function version_compare;
use const LEVELDB_ZLIB_RAW_COMPRESSION;
use const SCANDIR_SORT_ASCENDING;

final class WorldMigrationTest extends TestCase{
	private string $root;
	private string $worlds;
	private string $backups;
	private string $world;
	/**
	 * @var string[]
	 * @phpstan-var array<string, string>
	 */
	private array $records;

	public function setUp() : void{
		$version = phpversion("zigritedb");
		if(!extension_loaded("leveldb") || $version === false || version_compare($version, "0.3.3", "<") || !\Zigrite\World::isSupported()){
			self::markTestSkipped("ext-zigritedb 0.3.3 with ZigriteDB storage, and ext-leveldb, are needed");
		}
		$this->root = Path::join(sys_get_temp_dir(), "quark-migration-" . bin2hex(random_bytes(6)));
		$this->worlds = Path::join($this->root, "worlds");
		$this->backups = Path::join((new FilesystemPaths($this->root, Path::join($this->root, "plugins")))->backups(), "worlds");
		$this->world = Path::join($this->worlds, "world");
		mkdir($this->worlds, 0777, true);
		$this->records = self::buildWorld($this->world);
	}

	public function tearDown() : void{
		if(isset($this->root)){
			Filesystem::recursiveUnlink($this->root);
		}
	}

	private static function logger() : \Logger{
		return new \PrefixedLogger(\GlobalLogger::get(), "WorldMigrationTest");
	}

	public function testRegisteredVanillaStatesSurviveConversionSaveAndNetworkEncoding() : void{
		$serializer = GlobalBlockStateHandlers::getSerializer();
		$deserializer = GlobalBlockStateHandlers::getDeserializer();
		$translator = TypeConverter::getInstance()->getBlockTranslator();
		$dictionary = $translator->getBlockStateDictionary();
		self::assertNull($dictionary->lookupStateIdFromData(BlockStateData::current("minecraft:beacon", ["wrong_property" => new IntTag(1)])));
		$states = (new RuntimeBlockStateRegistry())->getAllKnownStates();
		self::assertGreaterThan(18000, count($states));

		$groups = [];
		$stateIndex = 0;
		foreach($states as $stateId => $block){
			$data = $serializer->serializeBlock($block);
			$persistedId = $deserializer->deserialize($data);
			self::assertTrue($data->equals($serializer->serialize($persistedId)), $block->getName());
			$expectedNetworkId = $dictionary->lookupStateIdFromData($data);
			self::assertNotNull($expectedNetworkId, $block->getName());
			self::assertSame($expectedNetworkId, $translator->internalIdToNetworkId($stateId), $block->getName());
			$groups[$stateIndex >> 12][] = [$stateId, $persistedId, $expectedNetworkId];
			++$stateIndex;
		}

		$beacon = CompoundTag::create()->setString("id", "Beacon")->setInt("y", -47)->setInt("z", 31)
			->setInt("primary", 1)->setInt("secondary", 10)->setByte("isMovable", 1)
			->setTag("CustomPayload", new ListTag([new StringTag("retain unknown tags")]));
		$level = new LevelDB($this->world, self::logger());
		foreach($groups as $group => $entries){
			$chunk = new Chunk([], true);
			foreach($entries as $i => [$stateId]){
				$chunk->setBlockStateId(($i >> 8) & 15, ($i & 15) - 64, ($i >> 4) & 15, $stateId);
			}
			$chunk->setBlockStateId(15, -47, 15, VanillaBlocks::BEACON()->getStateId());
			$tile = (clone $beacon)->setInt("x", ($group << Chunk::COORD_BIT_SIZE) + 15);
			$level->saveChunk($group, 1, new ChunkData($chunk->getSubChunks(), true, [], [$tile]), Chunk::DIRTY_FLAGS_ALL);
		}
		$level->close();
		$result = WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		$level = new LevelDB($result["backup"], self::logger());
		$zigrite = new ZigriteDB($this->world, self::logger());
		foreach($groups as $group => $entries){
			$before = $level->loadChunk($group, 1);
			$converted = $zigrite->loadChunk($group, 1);
			self::assertNotNull($converted);
			self::assertSame(self::fingerprint($before), self::fingerprint($converted));
			$zigrite->saveChunk($group, 1, $converted->getData(), Chunk::DIRTY_FLAGS_ALL);
		}
		$level->close();
		$zigrite->flush();
		$zigrite->close();

		$zigrite = new ZigriteDB($this->world, self::logger());
		foreach($groups as $group => $entries){
			$loaded = $zigrite->loadChunk($group, 1);
			self::assertNotNull($loaded);
			$chunk = $loaded->getData();
			self::assertCount(1, $chunk->getTileNBT());
			self::assertTrue((clone $beacon)->setInt("x", ($group << Chunk::COORD_BIT_SIZE) + 15)->equals($chunk->getTileNBT()[0]));
			$sub = $chunk->getSubChunks()[-4];
			$writer = new ByteBufferWriter();
			ChunkSerializer::serializeSubChunk($sub, $translator, $writer, false);
			$reader = new ByteBufferReader($writer->getData());
			self::assertSame(8, Byte::readUnsigned($reader));
			self::assertSame(1, Byte::readUnsigned($reader));
			$header = Byte::readUnsigned($reader);
			self::assertSame(1, $header & 1);
			$bits = $header >> 1;
			$words = $reader->readByteArray(PalettedBlockArray::getExpectedWordArraySize($bits));
			$count = $bits === 0 ? 1 : VarInt::readSignedInt($reader);
			$palette = [];
			for($paletteIndex = 0; $paletteIndex < $count; ++$paletteIndex){
				$palette[] = VarInt::readSignedInt($reader);
			}
			$network = PalettedBlockArray::fromData($bits, $words, $palette);
			foreach($entries as $i => [, $persistedId, $networkId]){
				$x = ($i >> 8) & 15;
				$y = $i & 15;
				$z = ($i >> 4) & 15;
				self::assertSame($persistedId, $sub->getBlockStateId($x, $y, $z));
				self::assertSame($networkId, $network->get($x, $y, $z));
			}
		}
		$zigrite->close();
	}

	public function testLegacyStairCornersUseAdjacentChunksAndKeepExplicitStraightStates() : void{
		$main = VanillaBlocks::OAK_STAIRS()->setFacing(Facing::EAST);
		$side = VanillaBlocks::OAK_STAIRS()->setFacing(Facing::SOUTH);
		$level = new LevelDB($this->world, self::logger());
		$serializer = GlobalBlockStateHandlers::getSerializer();
		$legacy = $serializer->serializeBlock($main)->toVanillaNbt();
		$legacy->getCompoundTag(BlockStateData::TAG_STATES)?->removeTag(BlockStateNames::MC_CORNER);
		$empty = Nbt::write(new TreeRoot($serializer->serializeBlock(VanillaBlocks::AIR())->toVanillaNbt()), Nbt::BEDROCK);
		$straight = Nbt::write(new TreeRoot($serializer->serializeBlock($main)->toVanillaNbt()), Nbt::BEDROCK);
		$corner = Nbt::write(new TreeRoot($serializer->serializeBlock($side)->toVanillaNbt()), Nbt::BEDROCK);
		$legacyBytes = Nbt::write(new TreeRoot($legacy), Nbt::BEDROCK);
		$db = $level->getDatabase();
		foreach([-2 => [$empty, $legacyBytes, $straight], -1 => [$empty, $corner, $corner]] as $chunkX => $palette){
			$blocks = new PalettedBlockArray(0);
			$x = $chunkX === -2 ? 15 : 0;
			$blocks->set($x, 7, 5, 1);
			$blocks->set($x, 7, 11, 2);
			$key = LevelDB::chunkIndex($chunkX, 2);
			$db->put($key . ChunkDataKey::NEW_VERSION, chr(WorldDataVersions::CHUNK));
			$db->put($key . ChunkDataKey::SUBCHUNK . chr(0xfc), "\x09\x01\xfc" .
				chr($blocks->getBitsPerBlock() << 1) . $blocks->getWordArray() . pack("V", count($palette)) . implode("", $palette));
		}

		$db->put(LevelDB::chunkIndex(-1, 2) . ChunkDataKey::BLOCK_ENTITIES, "\x0a");
		$liveNeighbor = new Chunk([], true);
		$withNeighbor = $level->loadChunkWithNeighbors(-2, 2, static fn(int $x, int $z) : ?Chunk => $x === -1 && $z === 2 ? $liveNeighbor : null);
		self::assertSame($main->getStateId(), $withNeighbor?->getData()->getSubChunks()[-4]->getBlockStateId(15, 7, 5));

		$check = static function(LevelDB|ZigriteDB $provider) use ($main) : LoadedChunkData{
			$loaded = $provider->loadChunk(-2, 2);
			self::assertNotNull($loaded);
			$sub = $loaded->getData()->getSubChunks()[-4];
			self::assertSame($main->getStateId(), $sub->getBlockStateId(15, 7, 11));
			self::assertSame((clone $main)->setShape(StairShape::OUTER_RIGHT)->getStateId(), $sub->getBlockStateId(15, 7, 5));
			return $loaded;
		};
		self::assertTrue($check($level)->isUpgraded());
		unset($db);
		$level->close();
		WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		$zigrite = new ZigriteDB($this->world, self::logger());
		$zigrite->saveChunk(-2, 2, $check($zigrite)->getData(), Chunk::DIRTY_FLAGS_ALL);
		$zigrite->flush();
		$zigrite->close();
		$zigrite = new ZigriteDB($this->world, self::logger());
		self::assertFalse($check($zigrite)->isUpgraded());
		$zigrite->close();
	}

	public function testOpaqueAndNormalizedPaletteEntriesSurviveAnEditAndWorkerRoundTrip() : void{
		$serializer = GlobalBlockStateHandlers::getSerializer();
		$air = $serializer->serializeBlock(VanillaBlocks::AIR())->toVanillaNbt();
		$bone = $serializer->serializeBlock(VanillaBlocks::BONE_BLOCK())->toVanillaNbt();
		$alias = clone $bone;
		$alias->getCompoundTag(BlockStateData::TAG_STATES)?->setInt(BlockStateNames::DEPRECATED, 2);
		$unknown = BlockStateData::current("minecraft:quark_test_missing_block", [])->toVanillaNbt();
		$other = BlockStateData::current("minecraft:quark_test_missing_block_with_other_state", [])->toVanillaNbt();
		$futureAir = (clone $air)->setInt(BlockStateData::TAG_VERSION, BlockStateData::CURRENT_VERSION + 1);
		$encoded = array_map(static fn(CompoundTag $tag) => Nbt::write(new TreeRoot($tag), Nbt::BEDROCK), [$air, $alias, $unknown, $other, $futureAir]);
		$blocks = new PalettedBlockArray(0);
		$blocks->set(4, 3, 2, 1);
		$blocks->set(7, 6, 5, 2);
		$blocks->set(10, 9, 8, 3);
		$blocks->set(1, 2, 3, 4);
		$storage = chr($blocks->getBitsPerBlock() << 1) . $blocks->getWordArray() . pack("V", count($encoded)) . implode("", $encoded);
		$level = new LevelDB($this->world, self::logger());
		$db = $level->getDatabase();
		$index = LevelDB::chunkIndex(-1, 4);
		$key = $index . ChunkDataKey::SUBCHUNK . "\x00";
		$db->put($index . ChunkDataKey::NEW_VERSION, chr(WorldDataVersions::CHUNK));
		$db->put($key, "\x08\x03" . $storage . $storage . $storage);
		unset($db);
		$level->close();

		WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		$zigrite = new ZigriteDB($this->world, self::logger());
		$loaded = $zigrite->loadChunk(-1, 4);
		self::assertNotNull($loaded);
		$chunk = FastChunkSerializer::deserializeTerrain(FastChunkSerializer::serializeTerrain(new Chunk($loaded->getData()->getSubChunks(), true)));
		$sub = $chunk->getSubChunk(0);
		$placeholder = $sub->getBlockStateId(7, 6, 5);
		self::assertSame(VanillaBlocks::BONE_BLOCK()->getStateId(), $sub->getBlockStateId(4, 3, 2));
		self::assertSame($placeholder, $sub->getBlockStateId(10, 9, 8));
		self::assertNotSame(VanillaBlocks::AIR()->getStateId(), $placeholder);
		$sub->setBlockStateId(7, 6, 5, VanillaBlocks::STONE()->getStateId());
		$sub->setBlockStateId(7, 6, 5, $placeholder);
		$sub->collectGarbage();
		self::assertCount(3, $sub->getPersistentBlockPalette(0)?->getStates() ?? []);
		$zigrite->saveChunk(-1, 4, new ChunkData($chunk->getSubChunks(), true, [], []), Chunk::DIRTY_FLAGS_ALL);
		$zigrite->flush();
		$zigrite->close();

		WorldMigration::convert($this->world, WorldMigration::LEVELDB, $this->backups);
		$level = new LevelDB($this->world, self::logger());
		$loaded = $level->loadChunk(-1, 4);
		self::assertNotNull($loaded);
		$sub = $loaded->getData()->getSubChunks()[0];
		self::assertSame($encoded[1], $sub->getPersistentBlockPalette(0)?->getState(4, 3, 2, VanillaBlocks::BONE_BLOCK()->getStateId()));
		self::assertNull($sub->getPersistentBlockPalette(0)?->getState(7, 6, 5, $placeholder));
		self::assertSame($encoded[3], $sub->getPersistentBlockPalette(0)?->getState(10, 9, 8, $placeholder));
		self::assertSame($encoded[4], $sub->getPersistentBlockPalette(0)?->getState(1, 2, 3, VanillaBlocks::AIR()->getStateId()));
		self::assertSame($encoded[2], $sub->getPersistentBlockPalette(1)?->getState(7, 6, 5, $placeholder));
		self::assertSame([1, $storage], $sub->getExtraBlockLayers());
		$level->close();
	}

	private static function chunk(int $seed) : ChunkData{
		$chunk = new Chunk([], true);
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				$chunk->setBlockStateId($x, ($x * 16 + $z + $seed) % 200 - 64, $z, ($x + $seed) % 2 === 0 ? VanillaBlocks::STONE()->getStateId() : VanillaBlocks::DIRT()->getStateId());
			}
		}
		$tiles = [];
		$entities = [];
		for($i = 0; $i < 40; ++$i){
			$tiles[] = CompoundTag::create()->setString("id", "Sign")->setInt("x", $i)->setInt("y", 64)->setInt("z", $seed)->setTag("", new ListTag([new StringTag("line $i")]));
			$entities[] = CompoundTag::create()->setString("identifier", "minecraft:pig")->setTag("Pos", new ListTag([]))->setString("Tag", "$seed-$i");
		}
		return new ChunkData($chunk->getSubChunks(), true, $entities, $tiles);
	}

	/**
	 * A Quark-saved world plus the records vanilla Bedrock keeps beside chunks, in every dimension.
	 *
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	private static function buildWorld(string $path) : array{
		LevelDB::generate($path, "Migration Test", WorldCreationOptions::create());
		file_put_contents(Path::join($path, "levelname.txt"), "Migration Test");
		mkdir(Path::join($path, "behavior_packs", "pack"), 0777, true);
		file_put_contents(Path::join($path, "behavior_packs", "pack", "manifest.json"), "{}");

		$provider = new LevelDB($path, self::logger());
		foreach([[0, 0], [-1, -1], [-300, 451], [2_000_000, -2_000_000]] as $i => [$x, $z]){
			$provider->saveChunk($x, $z, self::chunk($i), Chunk::DIRTY_FLAGS_ALL);
		}
		$db = $provider->getDatabase();
		$batch = new \LevelDBWriteBatch();
		foreach([1, 2] as $dimension){
			$index = pack("VVV", -5 & 0xffffffff, 7, $dimension);
			$batch->put($index . "\x2c", "\x28");
			$batch->put($index . "\x2f\xfc", str_repeat("s$dimension", 3000));
			$batch->put($index . "\x32", str_repeat("e", 500));
			$batch->put("digp" . $index, pack("P", $dimension));
		}
		$batch->put("digp" . pack("VV", 0, 0), pack("PP", 1, 2));
		for($i = 0; $i < 2000; ++$i){
			$batch->put("actorprefix" . pack("J", $i), str_repeat("actor", 40) . $i);
		}
		$batch->put("~local_player", str_repeat("p", 3000));
		$batch->put("player_server_8f3b2f44-0000-4000-8000-000000000001", "inventory");
		$batch->put("map_-4294967295", str_repeat("m", 16384));
		$batch->put("scoreboard", "objectives");
		$batch->put("BiomeData", "biomes");
		$batch->put("FutureKey\x00\xff", "unknown to everyone");
		$batch->put("big_record", random_bytes(3 * 1024 * 1024));
		$db->write($batch);
		unset($db);
		$provider->close();
		return self::records($path);
	}

	/**
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	private static function records(string $path) : array{
		$db = new \LevelDB(Path::join($path, "db"), ["compression" => LEVELDB_ZLIB_RAW_COMPRESSION]);
		$records = [];
		foreach($db->getIterator() as $key => $value){
			$records[(string) $key] = $value;
		}
		unset($db);
		return $records;
	}

	private static function fingerprint(?LoadedChunkData $loaded) : string{
		self::assertNotNull($loaded);
		$data = $loaded->getData();
		return FastChunkSerializer::serializeTerrain(new Chunk($data->getSubChunks(), $data->isPopulated())) . "|" .
			implode(",", array_map(fn(CompoundTag $tag) => $tag->toString(), $data->getEntityNBT())) . "|" .
			implode(",", array_map(fn(CompoundTag $tag) => $tag->toString(), $data->getTileNBT()));
	}

	/**
	 * @return string[]
	 */
	private function hiddenLeftovers() : array{
		return array_values(array_filter(Utils::assumeNotFalse(scandir($this->worlds, SCANDIR_SORT_ASCENDING)), fn(string $entry) => $entry[0] === "." && $entry !== "." && $entry !== ".."));
	}

	public function testRoundTripKeepsEveryRecordAndFile() : void{
		$levelDat = file_get_contents(Path::join($this->world, "level.dat"));
		mkdir(Path::join($this->world, "pluginData"));
		file_put_contents(Path::join($this->world, "pluginData/a"), "from LevelDB");
		$result = WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		self::assertSame(WorldMigration::LEVELDB, $result["from"]);
		self::assertSame(count($this->records), $result["chunk_records"] + $result["other_records"]);
		self::assertSame(WorldMigration::ZIGRITEDB, WorldMigration::detectFormat($this->world));
		self::assertTrue(ZigriteDB::isValid($this->world));
		self::assertFalse(LevelDB::isValid($this->world));
		self::assertSame([], $this->hiddenLeftovers());
		self::assertSame($this->records, self::records($result["backup"]), "the backup is the untouched original");
		self::assertGreaterThan(0, WorldMigration::verify($this->world)["regions"]);

		file_put_contents(Path::join($this->world, "plugin.dat"), "opaque\x00file");
		mkdir(Path::join($this->world, "pluginData"));
		file_put_contents(Path::join($this->world, "pluginData/b"), "from ZigriteDB");
		$back = WorldMigration::convert($this->world, WorldMigration::LEVELDB, $this->backups);
		self::assertSame(WorldMigration::ZIGRITEDB, $back["from"]);
		self::assertSame("opaque\x00file", file_get_contents(Path::join($this->world, "plugin.dat")));
		self::assertSame("from LevelDB", file_get_contents(Path::join($this->world, "pluginData/a")));
		self::assertSame("from ZigriteDB", file_get_contents(Path::join($this->world, "pluginData/b")));
		self::assertSame(WorldMigration::LEVELDB, WorldMigration::detectFormat($this->world));
		self::assertSame($this->records, self::records($this->world));
		self::assertSame($levelDat, file_get_contents(Path::join($this->world, "level.dat")));
		self::assertSame("{}", file_get_contents(Path::join($this->world, "behavior_packs", "pack", "manifest.json")));
		self::assertSame("Migration Test", file_get_contents(Path::join($this->world, "levelname.txt")));
		self::assertTrue(ZigriteDB::isValid($back["backup"]));
		self::assertSame([], $this->hiddenLeftovers());
	}

	public function testMetadataSurvivesConversionBothWays() : void{
		$chunkRecord = static function(string $value) : string{
			$metadata = new ChunkMetadata();
			$metadata->setBlockValue(ChunkMetadata::blockHash(1, -64, 2), "someplugin:owner", Retention::BLOCK_TYPE->value, $value);
			$metadata->setValue("unloaded_plugin:data", 0x80, "\x00\xff");
			return $metadata->encode();
		};
		$provider = new LevelDB($this->world, self::logger());
		$saved = self::chunk(1);
		$provider->saveChunk(-300, 451, new ChunkData($saved->getSubChunks(), true, [], [], $chunkRecord("leveldb")), Chunk::DIRTY_FLAGS_ALL | Chunk::DIRTY_FLAG_METADATA);
		$provider->saveChunk(0, 0, new ChunkData($saved->getSubChunks(), true, [], [], $chunkRecord("metadata only")), Chunk::DIRTY_FLAG_METADATA);
		$provider->saveWorldMetadata("world record");
		$provider->close();

		WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		$provider = new ZigriteDB($this->world, self::logger());
		self::assertSame($chunkRecord("leveldb"), $provider->loadChunk(-300, 451)?->getData()->getMetadata(), "chunk metadata stays a chunk record");
		self::assertSame($chunkRecord("metadata only"), $provider->loadChunk(0, 0)?->getData()->getMetadata());
		self::assertNull($provider->loadChunk(-1, -1)?->getData()->getMetadata());
		self::assertSame("world record", $provider->loadWorldMetadata());
		$provider->saveChunk(40, 40, new ChunkData($saved->getSubChunks(), true, [], [], $chunkRecord("zigritedb")), Chunk::DIRTY_FLAGS_ALL | Chunk::DIRTY_FLAG_METADATA);
		$provider->saveChunk(-300, 451, new ChunkData($saved->getSubChunks(), true, [], [], null), Chunk::DIRTY_FLAG_METADATA);
		$provider->saveWorldMetadata("updated world record");
		$provider->close();

		WorldMigration::convert($this->world, WorldMigration::LEVELDB, $this->backups);
		$provider = new LevelDB($this->world, self::logger());
		self::assertSame($chunkRecord("zigritedb"), $provider->loadChunk(40, 40)?->getData()->getMetadata());
		self::assertSame($chunkRecord("metadata only"), $provider->loadChunk(0, 0)?->getData()->getMetadata());
		self::assertNull($provider->loadChunk(-300, 451)?->getData()->getMetadata(), "a deleted record stays deleted");
		self::assertSame("updated world record", $provider->loadWorldMetadata());
		$provider->close();
	}

	public function testConvertedWorldLoadsSavesAndReopens() : void{
		$original = new LevelDB($this->world, self::logger());
		$expected = [];
		foreach([[0, 0], [-1, -1], [-300, 451], [2_000_000, -2_000_000]] as [$x, $z]){
			$expected["$x:$z"] = self::fingerprint($original->loadChunk($x, $z));
		}
		$original->close();

		WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		$provider = new ZigriteDB($this->world, self::logger());
		self::assertSame("Migration Test", $provider->getWorldData()->getName());
		self::assertSame(count($expected), $provider->calculateChunkCount());
		foreach($expected as $coords => $fingerprint){
			[$x, $z] = array_map("intval", explode(":", $coords, 2));
			self::assertSame($fingerprint, self::fingerprint($provider->loadChunk($x, $z)), $coords);
		}
		$provider->saveChunk(-1, -1, self::chunk(9), Chunk::DIRTY_FLAGS_ALL);
		$provider->saveChunk(40, 40, self::chunk(10), Chunk::DIRTY_FLAGS_ALL);
		$saved = self::fingerprint($provider->loadChunk(-1, -1));
		$added = self::fingerprint($provider->loadChunk(40, 40));
		self::assertNotSame($expected["-1:-1"], $saved);
		$provider->getWorldData()->setName("Renamed");
		$provider->getWorldData()->save();
		$provider->close();

		$provider = new ZigriteDB($this->world, self::logger());
		self::assertSame("Renamed", $provider->getWorldData()->getName());
		self::assertSame($saved, self::fingerprint($provider->loadChunk(-1, -1)));
		self::assertSame($added, self::fingerprint($provider->loadChunk(40, 40)));
		self::assertSame($expected["0:0"], self::fingerprint($provider->loadChunk(0, 0)));
		$provider->close();

		//saved chunks survive the way back to LevelDB too
		WorldMigration::convert($this->world, WorldMigration::LEVELDB, $this->backups);
		$provider = new LevelDB($this->world, self::logger());
		self::assertSame($added, self::fingerprint($provider->loadChunk(40, 40)));
		self::assertSame($saved, self::fingerprint($provider->loadChunk(-1, -1)));
		self::assertSame("Renamed", $provider->getWorldData()->getName());
		$provider->close();
	}

	public function testDamagedLevelDBLeavesTheWorldAlone() : void{
		//reopening the database in buildWorld() already flushed its log into tables
		$tables = Utils::assumeNotFalse(glob(Path::join($this->world, "db", "*.ldb")));
		self::assertNotEmpty($tables);
		$handle = fopen($tables[0], "r+");
		self::assertNotFalse($handle);
		fseek($handle, 100);
		fwrite($handle, "corrupted bytes in the middle of a block");

		try{
			WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
			self::fail("A damaged world was converted");
		}catch(\RuntimeException $e){
			self::assertStringContainsString("the world was not changed", $e->getMessage());
			self::assertStringContainsString("damaged", $e->getMessage());
		}
		self::assertSame(WorldMigration::LEVELDB, WorldMigration::detectFormat($this->world));
		self::assertSame([], $this->hiddenLeftovers());
		self::assertFalse(is_dir($this->backups));
	}

	public function testWorldOpenElsewhereIsRefused() : void{
		$provider = new LevelDB($this->world, self::logger());
		try{
			for($attempt = 0; $attempt < 2; ++$attempt){
				try{
					WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
					self::fail("A world in use was converted");
				}catch(\RuntimeException $e){
					self::assertStringContainsString("LevelDB database is open", $e->getMessage());
				}
			}
		}finally{
			$provider->close();
		}
		self::assertSame(WorldMigration::LEVELDB, WorldMigration::detectFormat($this->world));
		self::assertSame([], $this->hiddenLeftovers());
	}

	public function testRefusesWhatItCannotConvertSafely() : void{
		symlink($this->world, $link = Path::join($this->worlds, "link"));
		foreach([
			[$link, WorldMigration::ZIGRITEDB, "symlink"],
			[$this->world, WorldMigration::LEVELDB, "already"],
			[$this->worlds, WorldMigration::ZIGRITEDB, "not a LevelDB or ZigriteDB world"],
		] as [$path, $format, $message]){
			try{
				WorldMigration::convert($path, $format, $this->backups);
				self::fail("$path was converted to $format");
			}catch(\RuntimeException $e){
				self::assertStringContainsString($message, $e->getMessage());
			}
		}
		try{
			WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, Path::join($this->world, "plugin/backups"));
			self::fail("A backup inside the source was accepted");
		}catch(\InvalidArgumentException $e){
			self::assertStringContainsString("World backups must be outside", $e->getMessage());
		}
		$this->expectException(\RuntimeException::class);
		WorldMigration::verify($this->world);
	}

	public function testWorldsInsideTheWorldAreRefused() : void{
		LevelDB::generate($inner = Path::join($this->world, "maps", "arena"), "Arena", WorldCreationOptions::create());
		try{
			WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
			self::fail("A world holding another world was converted");
		}catch(\RuntimeException $e){
			self::assertStringContainsString("$inner is a world inside", $e->getMessage());
		}
		$manager = $this->manager();
		$external = Path::join($this->root, "external");
		LevelDB::generate(Path::join($external, "arena"), "Arena", WorldCreationOptions::create());
		symlink($external, Path::join($this->worlds, "linked"));
		foreach(["world/maps/arena", "linked/arena"] as $name){
			try{
				$manager->convertWorld($name, WorldMigration::ZIGRITEDB);
				self::fail("Conversion queued in a folder startup recovery skips");
			}catch(\InvalidArgumentException $e){
				self::assertStringContainsString("outside linked folders and other worlds", $e->getMessage());
			}
		}
		self::assertSame([], $this->tasks);
		self::assertSame(WorldMigration::LEVELDB, WorldMigration::detectFormat($this->world));
		self::assertSame([], $this->hiddenLeftovers());
	}

	public function testOriginalStaysBesideTheWorldWhenBackupsAreUnusable() : void{
		file_put_contents($blocked = Path::join($this->root, "not-a-folder"), "");
		$backup = WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $blocked)["backup"];
		self::assertSame($this->worlds, dirname($backup));
		self::assertMatchesRegularExpression('/^\.world\.leveldb-.+-backup$/', basename($backup));
		self::assertSame($this->records, self::records($backup));
		//it's a finished backup, not an unfinished conversion, so deleting the world doesn't bring it back
		Filesystem::recursiveUnlink($this->world);
		self::assertSame([], WorldMigration::recover($this->worlds, $blocked));
		self::assertFalse(is_dir($this->world));
	}

	public function testLongWorldNamesLeavePermanentBackupsAndCleanUpPartialOutput() : void{
		$name = str_repeat("x", 216) . "\ny";
		$world = Path::join($this->worlds, $name);
		$partial = Path::join($this->worlds, ".$name.converting-12345678.zigrite-partial");
		ZigriteDB::generate($world, "Long name", WorldCreationOptions::create());
		mkdir($partial);
		$manager = $this->manager();
		self::assertSame(1, $manager->removeInterruptedWorldFiles());
		$this->runTasks();
		self::assertFalse(is_dir($partial));

		file_put_contents($blocked = Path::join($this->root, "not-a-folder"), "");
		$backup = WorldMigration::convert($world, WorldMigration::LEVELDB, $blocked)["backup"];
		self::assertTrue(ZigriteDB::isValid($backup));
		Filesystem::recursiveUnlink($world);
		self::assertSame([], WorldMigration::recover($this->worlds, $blocked));
		self::assertFalse(is_dir($world));
	}

	public function testRepeatedConversionsKeepEveryBackup() : void{
		$backups = [];
		foreach([WorldMigration::ZIGRITEDB, WorldMigration::LEVELDB, WorldMigration::ZIGRITEDB, WorldMigration::LEVELDB] as $format){
			$backups[] = WorldMigration::convert($this->world, $format, $this->backups)["backup"];
			self::assertSame($format, WorldMigration::detectFormat($this->world));
		}
		self::assertCount(4, array_unique($backups));
		self::assertSame($this->records, self::records($this->world));
		self::assertSame($this->records, self::records($backups[2]));
	}

	public function testEmptyWorldConverts() : void{
		$empty = Path::join($this->worlds, "empty");
		LevelDB::generate($empty, "Empty", WorldCreationOptions::create());
		(new LevelDB($empty, self::logger()))->close();
		$result = WorldMigration::convert($empty, WorldMigration::ZIGRITEDB, $this->backups);
		self::assertSame(0, $result["chunk_records"]);
		$provider = new ZigriteDB($empty, self::logger());
		self::assertSame(0, $provider->calculateChunkCount());
		self::assertSame("Empty", $provider->getWorldData()->getName());
		$provider->close();
		WorldMigration::convert($empty, WorldMigration::LEVELDB, $this->backups);
		self::assertSame([], self::records($empty));
	}

	public function testInterruptedConversionsAreRecovered() : void{
		//moved aside, but the converted world never made it into place
		WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		$converted = Path::join($this->worlds, ".world.converting-0badc0de");
		rename($this->world, $converted);
		$aside = glob(Path::join($this->backups, "world-leveldb-*"))[0] ?? self::fail("no backup");
		rename($aside, $original = Path::join($this->worlds, ".world.original-12345678"));
		mkdir(Path::join($this->worlds, ".other.converting-89abcdef.zigrite-partial"));

		$manager = $this->manager();
		self::assertFalse($manager->generateWorld("world", WorldCreationOptions::create()));
		self::assertFalse($manager->generateWorld("world/child", WorldCreationOptions::create()));
		mkdir($this->world);
		self::assertStringContainsString("destination is occupied", WorldMigration::recover($this->worlds, $this->backups)[0] ?? "");
		self::assertTrue(is_dir($original));
		Filesystem::recursiveUnlink($this->world);
		self::assertSame(2, $manager->removeInterruptedWorldFiles(), "the restored world is not a leftover");
		$this->runTasks();
		self::assertSame(WorldMigration::LEVELDB, WorldMigration::detectFormat($this->world));
		self::assertSame($this->records, self::records($this->world));
		self::assertSame([], $this->hiddenLeftovers());

		//the converted world is in place, only the original wasn't moved to the backups yet
		WorldMigration::convert($this->world, WorldMigration::ZIGRITEDB, $this->backups);
		$aside = glob(Path::join($this->backups, "world-leveldb-*"))[0] ?? self::fail("no backup");
		rename($aside, $original);
		self::assertSame(["Finished converting world " . $this->world . ", its original is at " . $aside], WorldMigration::recover($this->worlds, $this->backups));
		self::assertSame(WorldMigration::ZIGRITEDB, WorldMigration::detectFormat($this->world));
		self::assertSame($this->records, self::records($aside));
		self::assertSame([], $this->hiddenLeftovers());
	}

	public function testManagerReservesTheWorldWhileConverting() : void{
		$manager = $this->manager();
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$done = null;
		$joinedOnSubmit = null;
		$this->onTaskSubmitted = static function() use ($manager, &$joinedOnSubmit) : void{
			$joinedOnSubmit = $manager->loadWorldAsync("world");
		};
		$manager->convertWorld("world", "ZigriteDB")->observe(function(array $result) use (&$done) : void{ $done = $result; }, fn(\Throwable $e) => self::fail($e->getMessage()));
		$this->onTaskSubmitted = null;
		self::assertFalse($manager->loadWorld("world"));
		$load = $manager->loadWorldAsync("world");
		self::assertSame($load, $joinedOnSubmit);
		self::assertTrue($load->isPending());
		self::assertSame($load, $manager->loadWorldAsync("world"));
		self::assertCount(1, $this->tasks);
		self::assertFalse($manager->generateWorld("world/inner", WorldCreationOptions::create()));
		try{
			$manager->deleteWorld("world");
			self::fail("A world being converted was deleted");
		}catch(\InvalidArgumentException){
		}
		$this->runTasks();
		self::assertIsArray($done);
		self::assertTrue($load->value());
		self::assertSame(WorldMigration::ZIGRITEDB, WorldMigration::detectFormat($this->world));
		$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));

		$failed = null;
		$verification = $manager->verifyWorld("world");
		try{
			$manager->convertWorld("world", "leveldb");
			self::fail("Two requests ran on one world at once");
		}catch(\InvalidArgumentException){
		}
		$this->runTasks();
		self::assertSame(0, $verification->value()["problems"]);
		$manager->convertWorld("world", "zigritedb")->observe(fn() => self::fail("converted twice"), function(\Throwable $e) use (&$failed) : void{ $failed = $e->getMessage(); });
		$this->runTasks();
		self::assertIsString($failed);
		self::assertStringContainsString("already a zigritedb world", $failed);

		$manager->setMigrationMode(WorldMigration::MODE_OFF);
		$this->expectException(\InvalidArgumentException::class);
		$manager->convertWorld("world", "leveldb");
	}

	public function testAsyncStartupConversionPublishesBeforeObserversRun() : void{
		$manager = $this->manager();
		$providers = $manager->getProviderManager();
		$zigrite = $providers->getProviderByName(WorldMigration::ZIGRITEDB);
		self::assertInstanceOf(WritableWorldProviderManagerEntry::class, $zigrite);
		$providers->setDefault($zigrite);
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$load = $manager->loadWorldAsync("world", true);
		self::assertNull($manager->getWorldByName("world"));
		self::assertTrue($load->isPending());
		self::assertFalse($manager->loadWorld("world"));
		self::assertCount(1, $this->tasks);

		$events = [];
		$listener = new RegisteredListener(static function(WorldLoadEvent $event) use ($manager, $load, &$events) : void{
			$world = $event->getWorld();
			self::assertSame($world, $manager->getWorldByName("world"));
			self::assertTrue($world->isLoaded());
			self::assertSame($load, $manager->loadWorldAsync("world"));
			self::assertTrue($load->isPending());
			$events[] = "world load";
		}, EventPriority::NORMAL, $this->createMock(Plugin::class), false, Pulse::zone("migration.test.startup"));
		$list = HandlerListManager::global()->getListFor(WorldLoadEvent::class);
		$list->register($listener);
		try{
			$load->observe(static function(bool $loaded) use (&$events) : void{
				self::assertTrue($loaded);
				$events[] = "dependent initialization";
			});
			$this->runTasks();
			self::assertSame(["world load", "dependent initialization"], $events);
			self::assertSame([], $manager->getPendingWorldLoads());
			$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));
		}finally{
			$list->unregister($listener);
		}
	}

	public function testAutomaticLoadingAndLegacyPluginResult() : void{
		$manager = $this->manager();
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$providers = $manager->getProviderManager();
		$leveldb = $providers->getDefault();
		$zigrite = $providers->getProviderByName(WorldMigration::ZIGRITEDB);
		self::assertInstanceOf(WritableWorldProviderManagerEntry::class, $zigrite);
		$providers->setDefault($zigrite);
		self::assertTrue($manager->loadWorld("world"));
		self::assertTrue($manager->isWorldLoaded("world"));
		self::assertSame([], $this->tasks);
		self::assertSame(WorldMigration::ZIGRITEDB, WorldMigration::detectFormat($this->world));
		$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));
		$this->tick = 1;
		self::assertTrue($manager->loadWorldAsync("world")->value());
		self::assertSame([], $this->tasks);
		$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));
		$providers->setDefault($leveldb);
		foreach([WorldMigration::MODE_OFF, WorldMigration::MODE_MANUAL] as $mode){
			$manager->setMigrationMode($mode);
			self::assertTrue($manager->loadWorld("world"));
			self::assertSame(WorldMigration::ZIGRITEDB, WorldMigration::detectFormat($this->world));
			$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));
		}
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$reentered = null;
		$this->onTaskSubmitted = static function() use ($manager, &$reentered) : void{
			$reentered = $manager->loadWorldAsync("world");
		};
		self::assertFalse($manager->loadWorld("world"));
		$load = $manager->loadWorldAsync("world");
		self::assertSame($load, $reentered);
		self::assertTrue($load->isPending());
		self::assertSame($load, $manager->loadWorldAsync("world"));
		self::assertFalse($manager->isWorldLoaded("world"));
		symlink($this->world, Path::join($this->worlds, "alias"));
		self::assertFalse($manager->loadWorld("alias"));
		self::assertFalse($manager->generateWorld("alias/child", WorldCreationOptions::create()));
		self::assertCount(1, $this->tasks);
		$this->runTasks();
		self::assertTrue($load->value());
		self::assertTrue($manager->isWorldLoaded("world"));
		self::assertTrue($manager->loadWorld("world"));
		self::assertSame(WorldMigration::LEVELDB, WorldMigration::detectFormat($this->world));
		self::assertCount(2, Utils::assumeNotFalse(glob(Path::join($this->backups, "world-*"))));
		$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));
	}

	public function testFailedAutomaticLoadCanRetryAndShutdownDoesNotOpenTheWorld() : void{
		$manager = $this->manager();
		$providers = $manager->getProviderManager();
		$zigrite = $providers->getProviderByName(WorldMigration::ZIGRITEDB);
		self::assertInstanceOf(WritableWorldProviderManagerEntry::class, $zigrite);
		$providers->setDefault($zigrite);
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$held = new LevelDB($this->world, self::logger());
		self::assertFalse($manager->loadWorld("world"));
		self::assertSame([], $this->tasks);
		$failedAtStartup = $manager->loadWorldAsync("world");
		$this->runTasks();
		self::assertTrue($failedAtStartup->isRejected());
		$this->tick = 1;
		$failed = $manager->loadWorldAsync("world");
		$this->runTasks();
		self::assertTrue($failed->isRejected());
		$held->close();
		self::assertSame($this->records, self::records($this->world));
		$retry = $manager->loadWorldAsync("world");
		self::assertTrue($retry->isPending());
		self::assertFalse($manager->generateWorld("world/child", WorldCreationOptions::create()));
		try{
			$manager->deleteWorld("world");
			self::fail("Deleted a world reserved for loading");
		}catch(\InvalidArgumentException){
		}
		$this->running = false;
		$this->runTasks();
		self::assertFalse($retry->value());
		self::assertFalse($manager->isWorldLoaded("world"));
		self::assertSame(WorldMigration::ZIGRITEDB, WorldMigration::detectFormat($this->world));
		$this->running = true;
		self::assertTrue($manager->loadWorld("world"));
		$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));
	}

	public function testRefusedRuntimeConversionDoesNotThrowFromLegacyLoad() : void{
		$manager = $this->manager();
		$providers = $manager->getProviderManager();
		$zigrite = $providers->getProviderByName(WorldMigration::ZIGRITEDB);
		self::assertInstanceOf(WritableWorldProviderManagerEntry::class, $zigrite);
		$providers->setDefault($zigrite);
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$this->tick = 1;
		mkdir(Path::join($this->worlds, ".world.original-0123abcd"));
		self::assertFalse($manager->loadWorld("world"));
		self::assertTrue($manager->loadWorldAsync("world")->isRejected());
		self::assertSame([], $this->tasks);
		self::assertFalse($manager->isWorldLoaded("world"));
		self::assertSame(WorldMigration::LEVELDB, WorldMigration::detectFormat($this->world));
	}

	public function testOldZigriteWorldMigratesToTheConfiguredFormat() : void{
		$manager = $this->manager();
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$providers = $manager->getProviderManager();
		$leveldb = $providers->getDefault();
		$zigrite = $providers->getProviderByName(WorldMigration::ZIGRITEDB);
		self::assertInstanceOf(WritableWorldProviderManagerEntry::class, $zigrite);

		foreach([$leveldb, $zigrite] as $tick => $target){
			$name = "old-$tick";
			$path = Path::join($this->worlds, $name);
			ZigriteDB::generate($path, $name, WorldCreationOptions::create());
			$header = "ZGWD" . pack("v2", 1, 0);
			$oldFormat = $header . strrev(hash("crc32c", $header, true));
			file_put_contents(Path::join($path, "ZIGRITE"), $oldFormat);
			self::assertTrue(WorldMigration::needsFormatMigration($path));

			$providers->setDefault($target);
			$this->tick = $tick;
			$load = $manager->loadWorldAsync($name);
			self::assertTrue($load->isPending());
			self::assertCount(1, $this->tasks);
			$this->runTasks();
			self::assertTrue($load->value());
			$manager->unloadWorld($manager->getWorldByName($name) ?? self::fail("Missing world"));

			$format = $tick === 0 ? WorldMigration::LEVELDB : WorldMigration::ZIGRITEDB;
			self::assertSame($format, WorldMigration::detectFormat($path));
			if($format === WorldMigration::ZIGRITEDB){
				self::assertFalse(WorldMigration::needsFormatMigration($path));
			}
			$backup = glob(Path::join($this->backups, "$name-zigritedb-*"))[0] ?? self::fail("Missing backup");
			self::assertSame($oldFormat, file_get_contents(Path::join($backup, "ZIGRITE")));
		}
	}

	public function testThrowingLoadListenersAndObserversLeaveTheLoadSettled() : void{
		$manager = $this->manager();
		$providers = $manager->getProviderManager();
		$zigrite = $providers->getProviderByName(WorldMigration::ZIGRITEDB);
		self::assertInstanceOf(WritableWorldProviderManagerEntry::class, $zigrite);
		$providers->setDefault($zigrite);
		$manager->setMigrationMode(WorldMigration::MODE_AUTOMATIC);
		$this->tick = 1;
		$listenerCalled = false;
		$listener = new RegisteredListener(static function(WorldLoadEvent $event) : void{
			throw new \RuntimeException("Test load listener failure");
		}, EventPriority::NORMAL, $this->createMock(Plugin::class), false, Pulse::zone("migration.test"));
		$dependent = new RegisteredListener(static function(WorldLoadEvent $event) use (&$listenerCalled) : void{
			$listenerCalled = $event->getWorld()->getFolderName() === "world";
		}, EventPriority::MONITOR, $this->createMock(Plugin::class), false, Pulse::zone("migration.test.dependent"));
		$list = HandlerListManager::global()->getListFor(WorldLoadEvent::class);
		$list->register($listener);
		$list->register($dependent);
		try{
			$load = $manager->loadWorldAsync("world");
			$load->observe(static function() : void{
				throw new \RuntimeException("Test load observer failure");
			});
			$observed = false;
			$load->observe(static function(bool $loaded) use (&$observed) : void{ $observed = $loaded; });
			$this->runTasks();
			self::assertTrue($listenerCalled);
			self::assertTrue($observed);
			self::assertTrue($load->value());
			self::assertTrue($manager->isWorldLoaded("world"));
			$manager->unloadWorld($manager->getWorldByName("world") ?? self::fail("Missing world"));
			self::assertSame(0, $manager->removeInterruptedWorldFiles());
			$settled = \WeakReference::create($load);
			unset($load);
			self::assertNull($settled->get());
		}finally{
			$list->unregister($listener);
			$list->unregister($dependent);
		}
	}

	private bool $running = true;
	private int $tick = 0;
	/** @var (\Closure() : void)|null */
	private ?\Closure $onTaskSubmitted = null;
	/** @var AsyncTask[] */
	private array $tasks = [];

	private function manager() : WorldManager{
		$pool = $this->createMock(AsyncPool::class);
		$pool->method("submitTask")->willReturnCallback(function(AsyncTask $task) : int{
			$this->tasks[] = $task;
			$this->onTaskSubmitted?->__invoke();
			return 0;
		});
		$server = $this->createMock(Server::class);
		$server->method("isRunning")->willReturnCallback(fn() => $this->running);
		$server->method("getTick")->willReturnCallback(fn() => $this->tick);
		$server->method("getLanguage")->willReturn(new Language("eng"));
		$config = Path::join($this->root, "server.toml");
		file_put_contents($config, "");
		$server->method("getConfigGroup")->willReturn(ServerConfigGroup::load($config));
		$server->method("getAsyncPool")->willReturn($pool);
		$server->method("getWorldFilePool")->willReturn($pool);
		$server->method("getFilesystemPaths")->willReturn(new FilesystemPaths($this->root, Path::join($this->root, "plugins")));
		$server->method("getLogger")->willReturn(new class extends AttachableThreadSafeLogger{
			public function emergency($message){}
			public function alert($message){}
			public function critical($message){}
			public function error($message){}
			public function warning($message){}
			public function notice($message){}
			public function info($message){}
			public function debug($message){}
			public function log($level, $message){}
			public function logException(\Throwable $e, $trace = null){}
		});
		return new WorldManager($server, $this->worlds, new WorldProviderManager());
	}

	private function runTasks() : void{
		while(($task = array_shift($this->tasks)) !== null){
			$task->onRun();
			$task->onCompletion();
		}
	}
}
