# Inventories

Quark splits inventories into two parts:

- **Inventories** (`Inventory`, `SimpleInventory`) store items and notify listeners. They don't know who owns them or where they are.
- **Windows** (`InventoryWindow`) are one player's view of an inventory. A window says what kind of inventory it is and where it was opened from, like the block position of a chest. A window is created when a player opens something and discarded when it closes.

Because inventories hold no holder references, a tile's inventory can be read, copied or moved without dragging its position, world or viewers along.

## Opening menus

Blocks that open a menu implement `MenuAccessor`:

```php
use quark\block\utils\MenuAccessor;

$block = $world->getBlockAt($x, $y, $z);
if($block instanceof MenuAccessor){
    $block->openToUnchecked($player); //skips lock and obstruction checks
}
```

Container blocks (chests, barrels, furnaces, hoppers, dispensers, brewing stands, shulker boxes) also implement `block\utils\Container`. That adds `getInventory()` and `canOpenWith()` for locks. `Chest->getInventory()` returns both halves of a double chest as a `CombinedInventoryProxy`.

To show your own inventory, open a window on it:

```php
use quark\block\inventory\window\BlockInventoryWindow;

$inventory = new SimpleInventory(27);
$player->setCurrentWindow(new BlockInventoryWindow($player, $inventory, $position));
```

The client renders block windows at the given position, so a block must exist there client-side. `setCurrentWindow()` returns `false` if the open event was cancelled, or if an event handler opened another window first. Create a new window every time. Windows can't be reused or shared between players, and the same inventory can't be open in two windows of one player.

Several players can view the same inventory at once. `Inventory->getViewers()` returns everyone with a window open on it, and `Inventory->removeAllWindows()` closes all of them. Container tiles do this when they're destroyed.

## Native virtual inventories

`quark\inventory\VirtualInventory` opens a Bedrock chest-style screen with 1–54 slots and a title of up to 256 bytes. Quark requires negotiated protocol 2259 or newer for this API. A virtual inventory can be shown to several players, each with their own title and cursor. Reads and writes follow the usual inventory item ownership rules.

```php
use quark\inventory\VirtualInventory;
use quark\inventory\VirtualInventoryInteraction;
use quark\item\VanillaItems;

$menu = VirtualInventory::create(27, "Warp selector", $plugin);
$menu->setItems([
    4 => VanillaItems::COMPASS()->setCustomName("Spawn"),
    13 => VanillaItems::PAPER()->setCustomName("Market"),
]);

$menu->setInteractionCallback(function(VirtualInventoryInteraction $click) use ($warpService) : bool{
    $player = $click->getPlayer();
    $slots = $click->getSlots();
    if($slots === [4] && $warpService->mayWarpToSpawn($player)){
        $warpService->warpToSpawn($player);
    }
    return false;
});

$menu->open($player, "Choose a destination");
```

The default is read-only. Use `setEditable()` to allow transactions, and `setSlotLocked($slot)` to block changes to selected slots. An editable window can move items between its slots, the cursor, and the player's main inventory and hotbar. Standard slot validators can restrict which items a slot accepts. Use `setItem()` for one slot, `setItems()` for a sparse batch, and `setContents()` to replace the entire inventory. Updates send only dirty slots during normal synchronization.

The interaction callback runs at most once per validated stack request with a change to the virtual inventory. `getSlots()` returns the virtual slots touched by the proposal. `getActions()` returns the server-derived before and after items and the corresponding windows and slots. A drop has a null window and slot. Each item returned by the callback API is a copy. Use server-owned slot configuration and current player eligibility to choose rewards, destinations, or prices. A read-only or locked proposal is denied even if the callback returns true. In editable mode, return true to continue to the normal `InventoryTransactionEvent` and pre-execution validation. Returning false, throwing, or closing the window in the callback rejects the proposal. The callback runs before commit, so side effects performed in it are the caller's responsibility.

`open()` returning true means Quark accepted the window. The remote screen may still be closing a previous window or unable to open. Bedrock sends only a close outcome if it cannot show the screen. `getViewers()` includes accepted windows waiting for the preceding close handshake. An unchanged title on the same open inventory is idempotent. To change a viewer's title, call `open()` with the new title. Quark closes the old view and waits for its transport handshake before showing the replacement.

`close($player)` and `closeAll()` detach the logical view. Quark returns the player's cursor items to their inventory and drops any overflow. The virtual inventory retains its contents. The `InventoryCloseEvent` runs after detachment, followed by the callback registered with `setCloseCallback()`. It receives the player and a `VirtualContainerCloseCause`. The callback is local and may run before the transport close completes. Requests that arrive while a close is pending receive errors. Quark queues their responses before the close confirmation. Disconnect, death and teleport use the player's window cleanup, and passing an enabled plugin as the owner closes its views on disable. The disabled owner's virtual callbacks are skipped.

Bedrock identifies open and close packets with a connection-scoped session ID. Stack requests identify slots by container and stack ID. Quark uses ordered close handling, per-slot revisions, and bounded request ID tracking to reject stale traffic. An empty slot uses stack ID zero on every opening. A new request ID that matches the current stack and slot state is evaluated against the current view.

Quark holds at most one deferred open per connection. After a virtual close starts, the connection has ten seconds to finish the handshake. The same deadline applies when a legacy close blocks a virtual open. On timeout Quark disconnects the session and releases the deferred view.

## Window types

| Window | Used for |
|---|---|
| `player\PlayerInventoryWindow` | The player's own inventory, armor, off-hand, cursor and 2x2 crafting grid (`getType()` returns a `PlayerInventoryType`). These are always open, get them with `$player->getPermanentWindow()`. |
| `block\inventory\window\BlockInventoryWindow` | Generic containers like chests, barrels, shulker boxes and ender chests. |
| `DoubleChestInventoryWindow` | Double chests, with `getLeft()`/`getRight()` positions. |
| `FurnaceInventoryWindow`, `BrewingStandInventoryWindow`, `HopperInventoryWindow`, `DispenserInventoryWindow` | Container blocks with their own client UI. Slot numbers are constants on the window classes. |
| `CraftingTableInventoryWindow`, `EnchantingTableInventoryWindow`, `AnvilInventoryWindow`, `LoomInventoryWindow`, `StonecutterInventoryWindow`, `SmithingTableInventoryWindow`, `CartographyTableInventoryWindow` | Workstations. Their inventory exists only while the window is open. |

Windows implementing `TemporaryInventoryWindow` return anything left in them to the player (dropping what doesn't fit) when they close. The cursor and crafting grid are emptied the same way.

## Transactions and events

Transactions record which window each change was made through:

```php
use quark\block\inventory\window\BlockInventoryWindow;
use quark\event\inventory\InventoryTransactionEvent;
use quark\inventory\transaction\action\SlotChangeAction;

public function onTransaction(InventoryTransactionEvent $event) : void{
    foreach($event->getTransaction()->getActions() as $action){
        if($action instanceof SlotChangeAction && $action->getInventoryWindow() instanceof BlockInventoryWindow){
            $position = $action->getInventoryWindow()->getHolder();
        }
    }
}
```

`InventoryOpenEvent` and `InventoryCloseEvent` expose the window with `getWindow()`. To build a transaction yourself, use `TransactionBuilder->getActionBuilder($window)`, which gives an inventory you can change with the normal API without touching the real one, then turn the changes into actions with `generateActions()`.

Transactions are validated again after the event handlers run, so handlers that change or close inventories can't make a stale transaction go through.

## Hotbar and hands

The first `Hotbar::SIZE` slots of `Human->getInventory()` are the hotbar. `Human->getHotbar()` tracks the selected slot. Use `getMainHandItem()`/`setMainHandItem()` and `getOffHandItem()`/`setOffHandItem()` for held items. `Player->selectHotbarSlot()` fires `PlayerItemHeldEvent`, `Hotbar->setSelectedIndex()` doesn't.

## Threading

Inventories, windows and listeners are main-thread only. Don't keep windows after they close. Keep the inventory instead and open a new window when you need one.
