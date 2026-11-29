<?php

declare(strict_types=1);

namespace quark\plugin;

use PHPUnit\Framework\TestCase;
use quark\FilesystemPaths;
use quark\lang\Language;
use quark\permission\Permission;
use quark\ProcessTestHelper;
use quark\Server;
use quark\thread\ThreadSafeClassLoader;
use quark\utils\MainLogger;
use quark\utils\Utils;
use function array_keys;
use function array_map;
use function assert;
use function bin2hex;
use function chmod;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function is_dir;
use function is_link;
use function iterator_to_array;
use function mkdir;
use function random_bytes;
use function rmdir;
use function symlink;
use function sys_get_temp_dir;
use function unlink;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

final class PluginFilesystemTest extends TestCase{
	private string $root;
	private FilesystemPaths $paths;
	private MainLogger $logger;

	protected function setUp() : void{
		$this->root = sys_get_temp_dir() . "/quark-plugins-" . bin2hex(random_bytes(8));
		mkdir($this->root);
		$this->paths = new FilesystemPaths($this->root, $this->root . "/plugins");
		mkdir($this->paths->plugins);
		mkdir($this->paths->pluginData(), 0777, true);
		$this->logger = new MainLogger(null, false, "Plugin filesystem test", new \DateTimeZone("UTC"));
	}

	protected function tearDown() : void{
		$this->logger->shutdownLogWriterThread();
		$remove = static function(string $path) use (&$remove) : void{
			if(is_dir($path) && !is_link($path)){
				foreach(new \FilesystemIterator($path) as $child){
					assert($child instanceof \SplFileInfo);
					$remove($child->getPathname());
				}
				rmdir($path);
			}elseif(PHP_OS_FAMILY === "Windows" && is_dir($path)){
				//windows removes a directory symlink with rmdir
				rmdir($path);
			}else{
				unlink($path);
			}
		};
		$remove($this->root);
	}

	private function script(string $file, string $name) : void{
		$namespace = "PluginFilesystem" . bin2hex(random_bytes(8));
		file_put_contents($this->paths->plugins . "/$file", "<?php\nnamespace $namespace;\n/**\n * @name $name\n * @main $namespace\\Main\n * @version 1.0.0\n * @api 6.0.0\n */\nfinal class Main extends \\quark\\plugin\\PluginBase {}\n");
	}

	/**
	 * Waits on the process instead of exec()'s pipe. On Windows the logger thread's console child can inherit that pipe
	 * and keep it open, which hangs exec() until the CI timeout.
	 */
	private function buildPhar(string $source, string $name) : void{
		[$status, $output, $errors] = ProcessTestHelper::run([PHP_BINARY, "-n", "-d", "phar.readonly=0", dirname(__DIR__) . "/build-plugin-phar.php", $source, $this->paths->plugins . "/$name.phar"], 30.0);
		self::assertSame(0, $status, $output . $errors);
	}

	private function manager(?PluginGraylist $graylist = null) : PluginManager{
		$server = $this->createMock(Server::class);
		$server->method("getApiVersion")->willReturn("6.0.0");
		$server->method("getLogger")->willReturn($this->logger);
		$server->method("getFilesystemPaths")->willReturn($this->paths);
		$language = $this->createMock(Language::class);
		$language->method("translate")->willReturn("plugin status");
		$server->method("getLanguage")->willReturn($language);
		$manager = new PluginManager($server, $graylist);
		$manager->registerInterface(new ScriptPluginLoader());
		return $manager;
	}

	public function testDeterministicLoadLifecycleAndDataPersistence() : void{
		$this->script("z-beta.php", "Beta");
		$this->script("a-alpha.php", "Alpha");
		$manager = $this->manager();
		$errors = 0;
		$plugins = $manager->loadPlugins($this->paths->plugins, $errors);
		self::assertSame(0, $errors);
		self::assertSame(["Alpha", "Beta"], array_keys($plugins));
		$alpha = $plugins["Alpha"];
		self::assertInstanceOf(PluginBase::class, $alpha);
		self::assertSame($this->paths->pluginData() . "/Alpha/", $alpha->getDataFolder());
		self::assertFalse($alpha->saveDefaultConfig());
		self::assertDirectoryDoesNotExist($this->paths->pluginConfig());
		self::assertSame($this->paths->pluginConfig() . "/Alpha/", $alpha->getConfigFolder());
		$alpha->getConfig()->set("saved", "yes");
		$alpha->saveConfig();
		$alpha->getConfig()->set("saved", "unsaved");
		$alpha->reloadConfig();
		self::assertSame("yes", $alpha->getConfig()->get("saved"));
		self::assertTrue($manager->enablePlugin($alpha));
		self::assertTrue($alpha->isEnabled());
		$manager->disablePlugin($alpha);
		self::assertFalse($alpha->isEnabled());
		self::assertFileExists($this->paths->pluginConfig() . "/Alpha/config.toml");
		self::assertFileDoesNotExist($this->paths->pluginData() . "/Alpha/config.toml");
		self::assertDirectoryDoesNotExist($this->paths->pluginConfig() . "/Beta");
		$manager->clearPlugins();
		$manager->registerInterface(new ScriptPluginLoader());
		$reloaded = $manager->loadPlugins($this->paths->plugins, $errors);
		self::assertInstanceOf(PluginBase::class, $reloaded["Alpha"]);
		self::assertSame("yes", $reloaded["Alpha"]->getConfig()->get("saved"));
	}

	public function testLegacyConfigsAreRecoveredOnlyWhenNoCanonicalConfigExists() : void{
		$this->script("recover.php", "Recover");
		$this->script("conflict.php", "Conflict");
		$this->script("yaml.php", "Yaml");
		$legacy = $this->paths->pluginData();
		$config = $this->paths->pluginConfig();
		$original = "# locally configured\nvalue = 'legacy'\n";
		mkdir("$legacy/Recover");
		mkdir("$legacy/Conflict");
		mkdir("$legacy/Yaml");
		mkdir("$config/Conflict", 0777, true);
		file_put_contents("$legacy/Recover/config.toml", $original);
		if(PHP_OS_FAMILY !== "Windows"){
			self::assertTrue(chmod("$legacy/Recover/config.toml", 0600));
		}
		file_put_contents("$legacy/Recover/storage.sqlite", "persistent");
		file_put_contents("$legacy/Conflict/config.yml", "value: stale\n");
		file_put_contents("$config/Conflict/config.toml", "value = 'canonical'\n");
		file_put_contents("$legacy/Yaml/config.yml", "value: legacy-yaml\n");

		$manager = $this->manager();
		$errors = 0;
		$plugins = $manager->loadPlugins($this->paths->plugins, $errors);
		self::assertSame(0, $errors);
		self::assertFileDoesNotExist("$config/Recover/config.toml");
		$recover = $plugins["Recover"];
		$conflict = $plugins["Conflict"];
		$yaml = $plugins["Yaml"];
		self::assertInstanceOf(PluginBase::class, $recover);
		self::assertInstanceOf(PluginBase::class, $conflict);
		self::assertInstanceOf(PluginBase::class, $yaml);
		self::assertFalse($recover->saveDefaultConfig());
		self::assertSame("$config/Recover/config.toml", $recover->getConfig()->getPath());
		self::assertSame("legacy", $recover->getConfig()->get("value"));
		self::assertSame($original, file_get_contents("$config/Recover/config.toml"));
		if(PHP_OS_FAMILY !== "Windows"){
			$mode = fileperms("$config/Recover/config.toml");
			self::assertNotFalse($mode);
			self::assertSame(0600, $mode & 0777);
		}
		$recover->getConfig()->set("value", "updated");
		$recover->saveConfig();
		self::assertSame($original, file_get_contents("$legacy/Recover/config.toml"));
		self::assertSame("persistent", file_get_contents("$legacy/Recover/storage.sqlite"));

		self::assertSame("canonical", $conflict->getConfig()->get("value"));
		self::assertSame("value: stale\n", file_get_contents("$legacy/Conflict/config.yml"));
		self::assertFileDoesNotExist("$config/Conflict/config.yml");
		self::assertSame("$config/Yaml/config.yml", $yaml->getConfig()->getPath());
		self::assertSame("legacy-yaml", $yaml->getConfig()->get("value"));
		$yaml->getConfig()->set("value", "updated-yaml");
		$yaml->saveConfig();
		$yaml->reloadConfig();
		self::assertSame("updated-yaml", $yaml->getConfig()->get("value"));
		self::assertFileDoesNotExist("$config/Yaml/config.toml");
	}

	public function testDisabledPluginKeepsItsData() : void{
		$this->script("a-alpha.php", "Alpha");
		$this->script("z-beta.php", "Beta");
		mkdir($this->paths->pluginData() . "/Beta");
		file_put_contents($this->paths->pluginData() . "/Beta/keep.bin", "persistent");
		$manager = $this->manager(new PluginGraylist(["Alpha"], true));
		$errors = 0;
		self::assertSame(["Alpha"], array_keys($manager->loadPlugins($this->paths->plugins, $errors)));
		self::assertSame(0, $errors);
		self::assertSame("persistent", file_get_contents($this->paths->pluginData() . "/Beta/keep.bin"));
	}

	public function testCaseOnlyPluginNameCollisionCannotShareData() : void{
		$this->script("a-alpha.php", "Alpha");
		$this->script("b-alpha.php", "alpha");
		$manager = $this->manager();
		$errors = 0;
		self::assertSame(["Alpha"], array_keys($manager->loadPlugins($this->paths->plugins, $errors)));
		self::assertSame(1, $errors);
		self::assertCount(1, iterator_to_array(new \FilesystemIterator($this->paths->pluginData())));
	}

	public function testUnsafePluginNamesAreRejected() : void{
		$rejected = 0;
		foreach([".", "..", "CON", "Folder.", "Folder\n"] as $name){
			try{
				new PluginDescription(["name" => $name, "main" => "Example\\Main", "version" => "1.0.0", "api" => ["6.0.0"]]);
				self::fail("Unsafe plugin name $name was accepted");
			}catch(PluginDescriptionParseException){
				++$rejected;
			}
		}
		self::assertSame(5, $rejected);
		self::assertSame("My_Plugin", (new PluginDescription(["name" => "My Plugin", "main" => "Example\\Main", "version" => "1.0.0", "api" => ["6.0.0"]]))->getName());
		$this->expectException(PluginDescriptionParseException::class);
		new PluginDescription(["name" => 42, "main" => "Example\\Main", "version" => "1.0.0", "api" => ["6.0.0"]]);
	}

	public function testTomlManifestAndDeprecatedYamlDescribeTheSamePlugin() : void{
		$toml = new PluginDescription(<<<'TOML'
			name = "Example"
			main = "Example\\Main"
			version = "1.2.0"
			api = "6.0.0"
			depend = ["Core"]

			[commands.hello]
			description = "Says hello"
			aliases = ["hi"]
			permission = "example.hello"

			[permissions."example.hello"]
			default = true
			TOML);
		$yaml = PluginDescription::fromYaml(<<<'YAML'
			name: Example
			main: Example\Main
			version: 1.2.0
			api: 6.0.0
			depend: [Core]
			commands:
			  hello:
			    description: Says hello
			    aliases: [hi]
			    permission: example.hello
			permissions:
			  example.hello:
			    default: true
			YAML);
		foreach([$toml, $yaml] as $description){
			self::assertSame("Example", $description->getName());
			self::assertSame("Example\\Main", $description->getMain());
			self::assertSame("1.2.0", $description->getVersion());
			self::assertSame(["6.0.0"], $description->getCompatibleApis());
			self::assertSame(["Core"], $description->getDepend());
			self::assertSame(["hi"], $description->getCommands()["hello"]->getAliases());
			self::assertSame(["example.hello"], array_map(fn(Permission $permission) => $permission->getName(), $description->getPermissions()["true"] ?? []));
		}
		self::assertFalse($toml->isYamlManifest());
		self::assertTrue($yaml->isYamlManifest());
		$this->expectException(PluginDescriptionParseException::class);
		new PluginDescription("name = ");
	}

	public function testUnquotedDottedPermissionTablesKeepTheirNames() : void{
		$manifest = "name = \"Example\"\nmain = \"Example\\\\Main\"\nversion = \"1.0.0\"\napi = \"6.0.0\"\n";
		$description = new PluginDescription($manifest . "[permissions.example]\ndefault = \"op\"\n[permissions.example.hello]\ndefault = true\n");
		$names = fn(string $default) => array_map(fn(Permission $permission) => $permission->getName(), $description->getPermissions()[$default] ?? []);
		self::assertSame(["example.hello"], $names("true"));
		self::assertSame(["example"], $names("op"));
		$this->expectExceptionMessage("declared twice");
		new PluginDescription($manifest . "[permissions.\"a.b\"]\ndefault = true\n[permissions.a.b]\ndefault = false\n");
	}

	public function testPharManifestsAndBundledConfigs() : void{
		$classLoader = new ThreadSafeClassLoader();
		$classLoader->register(true);
		$build = function(string $name, array $files) : void{
			$source = $this->root . "/src-$name";
			$files["src/Main.php"] = "<?php\nnamespace $name;\nfinal class Main extends \\quark\\plugin\\PluginBase {}\n";
			foreach(Utils::stringifyKeys($files) as $path => $contents){
				@mkdir(dirname("$source/$path"), 0777, true);
				file_put_contents("$source/$path", $contents);
			}
			$this->buildPhar($source, $name);
		};
		$prefix = "PharManifest" . bin2hex(random_bytes(4));
		$build("{$prefix}Legacy", [
			"plugin.yml" => "name: Legacy\nmain: {$prefix}Legacy\\Main\nsrc-namespace-prefix: {$prefix}Legacy\nversion: 1.0.0\napi: 6.0.0\n",
			"resources/config.toml" => "# packaged default\ngreeting = 'hi'\n"
		]);
		$build("{$prefix}Modern", [
			"plugin.toml" => "name = \"Modern\"\nmain = \"{$prefix}Modern\\\\Main\"\nsrc-namespace-prefix = \"{$prefix}Modern\"\nversion = \"2.0.0\"\napi = \"6.0.0\"\n",
			"plugin.yml" => "name: Modern\nmain: {$prefix}Modern\\Main\nsrc-namespace-prefix: {$prefix}Modern\nversion: 1.0.0\napi: 6.0.0\n",
			"resources/config.toml" => "greeting = 'hello'\n",
			"resources/config.yml" => "greeting: old-default\n"
		]);
		$build("{$prefix}Yaml", [
			"plugin.yml" => "name: Yaml\nmain: {$prefix}Yaml\\Main\nsrc-namespace-prefix: {$prefix}Yaml\nversion: 1.0.0\napi: 6.0.0\n",
			"resources/config.yml" => "greeting: hello-yaml\n"
		]);
		$manager = $this->manager();
		$manager->registerInterface(new PharPluginLoader($classLoader));
		$errors = 0;
		$plugins = $manager->loadPlugins($this->paths->plugins, $errors);
		self::assertSame(0, $errors);
		[$legacy, $modern, $yaml] = [$plugins["Legacy"], $plugins["Modern"], $plugins["Yaml"]];
		self::assertInstanceOf(PluginBase::class, $legacy);
		self::assertInstanceOf(PluginBase::class, $modern);
		self::assertInstanceOf(PluginBase::class, $yaml);
		self::assertSame("2.0.0", $modern->getDescription()->getVersion(), "plugin.toml wins over plugin.yml");
		self::assertTrue($legacy->getDescription()->isYamlManifest());
		self::assertSame("hi", $legacy->getConfig()->get("greeting"));
		self::assertSame("# packaged default\ngreeting = 'hi'\n", file_get_contents($legacy->getConfigFolder() . "config.toml"));
		self::assertFileDoesNotExist($this->paths->pluginData() . "/Legacy/config.toml");
		self::assertTrue($modern->saveDefaultConfig());
		self::assertSame("hello", $modern->getConfig()->get("greeting"));
		$modern->getConfig()->set("greeting", "edited");
		$modern->saveConfig();
		self::assertFalse($modern->saveDefaultConfig());
		self::assertFalse($modern->saveResource("./config.toml"));
		$modern->reloadConfig();
		self::assertSame("edited", $modern->getConfig()->get("greeting"));
		self::assertTrue($modern->saveResource("./config.toml", true));
		self::assertFalse($modern->saveResource("config.yml", true));
		self::assertSame("hello", $modern->getConfig()->get("greeting"));
		self::assertFileDoesNotExist($modern->getDataFolder() . "config.toml");
		self::assertFileDoesNotExist($modern->getDataFolder() . "config.yml");
		self::assertFileDoesNotExist($modern->getConfigFolder() . "config.yml");

		self::assertTrue($yaml->saveResource("config.yml"));
		self::assertFalse($yaml->saveDefaultConfig());
		self::assertSame("hello-yaml", $yaml->getConfig()->get("greeting"));
		self::assertFileExists($yaml->getConfigFolder() . "config.yml");
		self::assertFileDoesNotExist($yaml->getConfigFolder() . "config.toml");
		self::assertFileDoesNotExist($yaml->getDataFolder() . "config.yml");
	}

	public function testPharDescriptionIsReadOncePerPlugin() : void{
		$classLoader = new ThreadSafeClassLoader();
		$classLoader->register(true);
		$name = "PharOnce" . bin2hex(random_bytes(4));
		$source = $this->root . "/src-$name";
		foreach([
			"plugin.yml" => "name: Once\nmain: $name\\Main\nsrc-namespace-prefix: $name\nversion: 1.0.0\napi: 6.0.0\n",
			"src/Main.php" => "<?php\nnamespace $name;\nfinal class Main extends \\quark\\plugin\\PluginBase {}\n"
		] as $path => $contents){
			@mkdir(dirname("$source/$path"), 0777, true);
			file_put_contents("$source/$path", $contents);
		}
		$this->buildPhar($source, $name);
		$loader = new class($classLoader) extends PharPluginLoader{
			public int $reads = 0;

			public function getPluginDescription(string $file) : ?PluginDescription{
				$this->reads++;
				return parent::getPluginDescription($file);
			}
		};
		$manager = $this->manager();
		$manager->registerInterface($loader);
		$errors = 0;
		self::assertSame(["Once"], array_keys($manager->loadPlugins($this->paths->plugins, $errors)));
		self::assertSame(0, $errors);
		self::assertSame(1, $loader->reads);
	}

	public function testResourcesAreScopedToTheResourceFolder() : void{
		$classLoader = new ThreadSafeClassLoader();
		$classLoader->register(true);
		$name = "PharResources" . bin2hex(random_bytes(4));
		$source = $this->root . "/src-$name";
		foreach([
			"plugin.yml" => "name: Res
main: $name\Main
src-namespace-prefix: $name
version: 1.0.0
api: 6.0.0
",
			"src/Main.php" => "<?php
namespace $name;
final class Main extends \quark\plugin\PluginBase {}
",
			"resources/a.txt" => "a",
			"resources/lang/b.txt" => "b"
		] as $path => $contents){
			@mkdir(dirname("$source/$path"), 0777, true);
			file_put_contents("$source/$path", $contents);
		}
		$this->buildPhar($source, $name);
		file_put_contents($this->paths->pluginData() . "/secret.txt", "secret");
		$manager = $this->manager();
		$manager->registerInterface(new PharPluginLoader($classLoader));
		$errors = 0;
		$plugin = $manager->loadPlugins($this->paths->plugins, $errors)["Res"];
		self::assertInstanceOf(PluginBase::class, $plugin);
		self::assertSame(["a.txt", "lang/b.txt"], array_keys($plugin->getResources()));
		self::assertSame("b", file_get_contents($plugin->getResourcePath("lang/b.txt")));
		self::assertFalse($plugin->saveResource("lang"), "directories are not resources");
		self::assertFalse($plugin->saveResource("../../plugin.yml"), "path traversal is rejected");
		self::assertFalse($plugin->saveResource("missing.txt"));
		self::assertTrue($plugin->saveResource("lang/b.txt"));
		self::assertSame("b", file_get_contents($plugin->getDataFolder() . "lang/b.txt"));
		file_put_contents($plugin->getDataFolder() . "lang/b.txt", "edited");
		self::assertFalse($plugin->saveResource("lang/b.txt"));
		self::assertTrue($plugin->saveResource("lang/b.txt", true));
		self::assertSame("b", file_get_contents($plugin->getDataFolder() . "lang/b.txt"));
	}

	public function testSymlinkedPluginDataFolderIsRejected() : void{
		$this->script("alpha.php", "Alpha");
		mkdir($this->root . "/outside");
		if(!@symlink($this->root . "/outside", $this->paths->pluginData() . "/Alpha")){
			self::markTestSkipped("Creating symbolic links is unavailable");
		}
		$manager = $this->manager();
		$errors = 0;
		self::assertSame([], $manager->loadPlugins($this->paths->plugins, $errors));
		self::assertSame(1, $errors);
		self::assertSame([], iterator_to_array(new \FilesystemIterator($this->root . "/outside")));
	}

	public function testSymlinkedPluginConfigFolderIsRejected() : void{
		$this->script("alpha.php", "Alpha");
		$outside = $this->root . "/outside";
		mkdir($outside);
		mkdir($this->paths->pluginConfig(), 0777, true);
		if(!@symlink($outside, $this->paths->pluginConfig() . "/Alpha")){
			self::markTestSkipped("Creating symbolic links is unavailable");
		}
		$manager = $this->manager();
		$errors = 0;
		$plugin = $manager->loadPlugins($this->paths->plugins, $errors)["Alpha"];
		self::assertInstanceOf(PluginBase::class, $plugin);
		$this->expectExceptionMessage("Directory path contains a symbolic link");
		$plugin->getConfig();
	}
}
