<?php

/*
 * Measures the InventoryManager path through packet encoding, with a capture-only transport.
 * Run with: php tests/benchmarks/virtual-inventory.php [--runs=5] [--slots=54] [--viewers=500] [--path=virtual]
 * Use --transactions=20000 to measure accepted requests through InGamePacketHandler and response encoding.
 */

declare(strict_types=1);

namespace quark\benchmarks\virtualinventory;

use Closure;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\PlaceStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\TakeStackRequestAction;
use pocketmine\network\mcpe\protocol\types\inventory\stackresponse\ItemStackResponse;
use quark\block\inventory\window\BlockInventoryWindow;
use quark\inventory\Hotbar;
use quark\inventory\SimpleInventory;
use quark\inventory\VirtualInventory;
use quark\inventory\VirtualInventoryWindow;
use quark\item\VanillaItems;
use quark\network\mcpe\convert\TypeConverter;
use quark\network\mcpe\handler\InGamePacketHandler;
use quark\network\mcpe\InventoryManager;
use quark\network\mcpe\NetworkSession;
use quark\network\mcpe\protocol\EncodedPacket;
use quark\player\InventoryWindow;
use quark\player\Player;
use quark\player\PlayerInventoryType;
use quark\player\PlayerInventoryWindow;
use quark\world\Position;
use function array_fill;
use function count;
use function dirname;
use function gc_collect_cycles;
use function getopt;
use function hrtime;
use function intdiv;
use function max;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function min;
use function printf;
use function sort;
use function strlen;

require dirname(__DIR__, 2) . "/vendor/autoload.php";

final class CaptureSession extends NetworkSession{
	public int $bytes = 0;
	public int $packets = 0;
	public int $acceptedRequests = 0;

	// @phpstan-ignore constructor.missingParentCall (The capture session needs no socket or server.)
	public function __construct(private TypeConverter $converter){}

	public function canOpenVirtualInventory() : bool{ return true; }
	public function getTypeConverter() : TypeConverter{ return $this->converter; }

	public function sendDataPacket(ClientboundPacket|EncodedPacket $packet, bool $immediate = false) : bool{
		$this->bytes += strlen($packet instanceof EncodedPacket ? $packet->getBytes() : EncodedPacket::encode($packet));
		++$this->packets;
		if($packet instanceof ItemStackResponsePacket){
			foreach($packet->getResponses() as $response){
				if($response->getResult() === ItemStackResponse::RESULT_OK){
					++$this->acceptedRequests;
				}
			}
		}
		return true;
	}

	/** @param Closure() : bool $condition */
	public function sendDataPacketIf(ClientboundPacket $packet, Closure $condition) : bool{
		return $condition() && $this->sendDataPacket($packet);
	}

	/**
	 * @param list<ClientboundPacket> $packets
	 * @param Closure() : bool        $condition
	 */
	public function sendDataPacketGroup(array $packets, Closure $condition) : bool{
		if(!$condition()){
			return false;
		}
		foreach($packets as $packet){
			$this->sendDataPacket($packet);
		}
		return true;
	}
}

final class CaptureViewer extends Player{
	private ?InventoryWindow $window = null;
	public readonly InventoryManager $manager;
	/** @var array<string, PlayerInventoryWindow> */
	private array $permanent = [];

	// @phpstan-ignore constructor.missingParentCall (The capture viewer needs no entity or world.)
	public function __construct(public readonly CaptureSession $capture, ?SimpleInventory $cursor = null){
		$this->hotbar = new Hotbar();
		if($cursor !== null){
			$type = PlayerInventoryType::CURSOR;
			$this->permanent[$type->name] = new PlayerInventoryWindow($this, $cursor, $type);
		}
		$this->manager = new InventoryManager($this, $capture);
	}

	public function __destruct(){}
	public function getCurrentWindow() : ?InventoryWindow{ return $this->window; }
	public function getPermanentWindows() : array{ return $this->permanent; }
	public function getNetworkSession() : CaptureSession{ return $this->capture; }
	public function isConnected() : bool{ return true; }
	public function isAlive() : bool{ return true; }
	public function isSpectator() : bool{ return false; }
	public function setUsingItem(bool $value) : void{}

	public function open(InventoryWindow $window) : void{
		$this->window = $window;
		$window->onOpen();
		$this->manager->onCurrentWindowChange($window);
	}

	public function disposeCapture() : void{
		$this->window?->onClose();
		$this->window = null;
		$this->manager->dispose();
	}
}

/**
 * @param list<CaptureViewer> $viewers
 * @param Closure() : void    $operation
 * @return array{float, int, int, int}
 */
function measure(array $viewers, Closure $operation) : array{
	foreach($viewers as $viewer){
		$viewer->capture->bytes = $viewer->capture->packets = 0;
		$viewer->capture->acceptedRequests = 0;
	}
	$before = memory_get_usage();
	memory_reset_peak_usage();
	$start = hrtime(true);
	$operation();
	$milliseconds = (hrtime(true) - $start) / 1_000_000;
	$peakBytes = memory_get_peak_usage() - $before;
	$bytes = $packets = 0;
	foreach($viewers as $viewer){
		$bytes += $viewer->capture->bytes;
		$packets += $viewer->capture->packets;
	}
	return [$milliseconds, $packets, $bytes, $peakBytes];
}

/**
 * @return array{array{float, int, int, int}, array{float, int, int, int}, array{float, int, int, int}}
 */
function runSample(TypeConverter $converter, int $size, int $viewerCount, bool $virtual) : array{
	$inventory = $virtual ? VirtualInventory::create($size, "Bench") : new SimpleInventory($size);
	$original = VanillaItems::APPLE()->setCount(2);
	$inventory->setContents(array_fill(0, $size, $original));
	$replacement = VanillaItems::APPLE()->setCount(3);
	$batch = array_fill(0, min($size, 8), VanillaItems::APPLE()->setCount(4));
	$viewers = [];
	for($i = 0; $i < $viewerCount; ++$i){
		$viewers[] = new CaptureViewer(new CaptureSession($converter));
	}
	$position = new Position(0, 64, 0, null);
	$open = measure($viewers, static function() use ($viewers, $inventory, $position) : void{
		foreach($viewers as $viewer){
			$viewer->open($inventory instanceof VirtualInventory ?
				new VirtualInventoryWindow($viewer, $inventory, "Bench") :
				new BlockInventoryWindow($viewer, $inventory, $position)
			);
		}
	});
	$single = measure($viewers, static function() use ($viewers, $inventory, $replacement) : void{
		$inventory->setItem(0, $replacement);
		foreach($viewers as $viewer){
			$viewer->manager->flushPendingUpdates();
		}
	});
	$batched = measure($viewers, static function() use ($viewers, $inventory, $batch) : void{
		if($inventory instanceof VirtualInventory){
			$inventory->setItems($batch);
		}else{
			foreach($batch as $slot => $item){
				$inventory->setItem($slot, $item);
			}
		}
		foreach($viewers as $viewer){
			$viewer->manager->flushPendingUpdates();
		}
	});
	foreach($viewers as $viewer){
		$viewer->disposeCapture();
	}
	return [$open, $single, $batched];
}

/**
 * @return array{float, int, int, int}
 */
function runTransactionSample(TypeConverter $converter, int $size, int $transactionCount) : array{
	$inventory = VirtualInventory::create($size, "Bench");
	$inventory->setEditable();
	$inventory->setItem(0, VanillaItems::APPLE()->setCount(2));
	$cursor = new SimpleInventory(1);
	$session = new CaptureSession($converter);
	$viewer = new CaptureViewer($session, $cursor);
	$manager = $viewer->manager;
	$manager->syncAll();
	$viewer->open(new VirtualInventoryWindow($viewer, $inventory, "Bench"));
	$handler = new InGamePacketHandler($viewer, $session, $manager);
	$menuName = new FullContainerName(ContainerUIIds::VIRTUAL_CONTAINER);
	$cursorName = new FullContainerName(ContainerUIIds::CURSOR);

	$result = measure([$viewer], static function() use ($handler, $manager, $inventory, $cursor, $menuName, $cursorName, $transactionCount) : void{
		for($i = 0; $i < $transactionCount; ++$i){
			$menuStack = $manager->getItemStackInfo($inventory, 0) ?? throw new \LogicException("Missing menu stack");
			$cursorStack = $manager->getItemStackInfo($cursor, 0) ?? throw new \LogicException("Missing cursor stack");
			$menuSlot = new ItemStackRequestSlotInfo($menuName, 0, $menuStack->getStackId());
			$cursorSlot = new ItemStackRequestSlotInfo($cursorName, 0, $cursorStack->getStackId());
			$action = ($i & 1) === 0 ? new TakeStackRequestAction(1, $menuSlot, $cursorSlot) : new PlaceStackRequestAction(1, $cursorSlot, $menuSlot);
			$handler->handleItemStackRequest(ItemStackRequestPacket::create([new ItemStackRequest(-2 * $i - 1, [$action], [], 0)]));
			$manager->flushPendingUpdates();
		}
	});
	$viewer->disposeCapture();
	if($session->acceptedRequests !== $transactionCount ||
		$cursor->getItem(0)->getCount() !== ($transactionCount & 1) ||
		$inventory->getItem(0)->getCount() !== 2 - ($transactionCount & 1)){
		throw new \LogicException("Benchmark requests did not complete with the expected items");
	}
	return $result;
}

$options = getopt("", ["runs:", "slots:", "viewers:", "path:", "transactions:"]);
$runs = max(3, (int) ($options["runs"] ?? 5));
$sizes = isset($options["slots"]) ? [(int) $options["slots"]] : [1, 27, 54];
$converter = new TypeConverter();
if(isset($options["transactions"])){
	$transactionCount = max(1, (int) $options["transactions"]);
	runTransactionSample($converter, 27, min(1000, $transactionCount));
	printf("slots,transactions,median_ms,transactions_per_second,packets,wire_bytes,median_peak_bytes\n");
	foreach($sizes as $size){
		$times = $peaks = [];
		$packets = $bytes = 0;
		for($run = 0; $run < $runs; ++$run){
			gc_collect_cycles();
			[$time, $packets, $bytes, $peak] = runTransactionSample($converter, $size, $transactionCount);
			$times[] = $time;
			$peaks[] = $peak;
		}
		sort($times);
		sort($peaks);
		$median = intdiv(count($times), 2);
		printf("%d,%d,%.3f,%.0f,%d,%d,%d\n", $size, $transactionCount, $times[$median],
			$transactionCount * 1000 / $times[$median], $packets, $bytes, $peaks[$median]);
	}
	return;
}

$viewerCounts = isset($options["viewers"]) ? [(int) $options["viewers"]] : [1, 27, 54, 150, 500];
$pathFilter = $options["path"] ?? null;
runSample($converter, 27, 1, false);
runSample($converter, 27, 1, true);

printf("slots,viewers,path,operation,median_ms,viewers_per_second,packets,wire_bytes,median_peak_bytes\n");
foreach($sizes as $size){
	foreach($viewerCounts as $viewerCount){
		$samples = [];
		for($run = 0; $run < $runs; ++$run){
			foreach($run % 2 === 0 ? [false, true] : [true, false] as $virtual){
				if($pathFilter !== null && $pathFilter !== ($virtual ? "virtual" : "block")){
					continue;
				}
				gc_collect_cycles();
				foreach(runSample($converter, $size, $viewerCount, $virtual) as $operation => $sample){
					$samples[(int) $virtual][$operation][] = $sample;
				}
			}
		}
		foreach($samples as $path => $operations){
			foreach($operations as $operation => $operationSamples){
				$times = $peaks = [];
				[, $packets, $bytes] = $operationSamples[0];
				foreach($operationSamples as [$time, , , $peak]){
					$times[] = $time;
					$peaks[] = $peak;
				}
				sort($times);
				sort($peaks);
				$median = intdiv(count($times), 2);
				printf("%d,%d,%s,%s,%.3f,%.0f,%d,%d,%d\n", $size, $viewerCount, $path === 1 ? "virtual" : "block", ["open", "single", "batch"][$operation],
					$times[$median], $viewerCount * 1000 / $times[$median], $packets, $bytes, $peaks[$median]);
			}
		}
	}
}
