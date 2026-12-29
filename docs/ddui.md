# Data-driven forms

Use `quark\ddui\CustomForm` to show a Bedrock 1.26.70 or 1.26.71 data-driven screen. A definition can be reused across players. Each call to `show()` returns a separate `FormSession` whose values can change while the screen is open.

```php
use quark\ddui\CustomForm;
use quark\ddui\FormSession;
use quark\player\Player;

$settings = (new CustomForm("Settings"))
	->textField("name", "Display name", description: "Shown in chat and menus")
	->toggle("alerts", "Show alerts", true, description: "Play notifications while online")
	->slider("volume", "Volume", 0, 100, 50, description: "Alert volume level")
	->dropdown("theme", "Theme", [
		["label" => "Light", "description" => "Bright high-contrast palette"],
		["label" => "Dark", "description" => "Muted low-glare palette"],
	], description: "Interface color palette")
	->divider()
	->button("reset", "Reset", static function(Player $player, FormSession $form) : void{
		$form->setValues(["name" => "", "alerts" => true, "volume" => 50, "theme" => 0]);
		$form->setDescription("theme", "Defaults restored");
	}, tooltip: "Restore every setting to its default");

$session = $settings->show($player);
```

`show()` returns `null` when the player cannot open a screen or a packet hook vetoes the send. A successful send replaces the player's previous data-driven form. The client can still report `UserBusy` if another screen is open.

Pass `onChange` to an input to react to a player edit. The callback receives the same arguments as a button callback. Call `getValue($id)` to read the latest value. Dropdowns use zero-based indices and accept plain option labels or `["label" => ..., "description" => ...]` entries. `setValues()` sends value changes together, `batch()` coalesces value, text, visibility, and disabled updates into one packet, and server-side changes leave `onChange` callbacks untouched. Use `setTitle()`, `setLabel()`, `setDescription()`, `setTooltip()`, `setVisible()`, and `setDisabled()` to update the open screen. Pass `divider()` or `spacer()` with an optional control ID to toggle layout separators, and use `closeButton()` or `topCloseButton()` to toggle the built-in close controls.

Use `onClose()` to receive the player's client-reported close reason. Its callback receives the `Player` and a reason string such as `ClientClosed` or `UserBusy`. `close()` requests a programmatic close. Use `isOpen()` before working with a retained session after a delay. Quark retires sessions on replacement, death, world changes, and disconnect.
