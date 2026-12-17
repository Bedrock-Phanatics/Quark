# Data-driven forms

Use `quark\ddui\CustomForm` to show a Bedrock 1.26.70 or 1.26.71 data-driven screen. A definition can be reused across players. Each call to `show()` returns a separate `FormSession` whose values can change while the screen is open.

```php
use quark\ddui\CustomForm;
use quark\ddui\FormSession;
use quark\player\Player;

$settings = (new CustomForm("Settings"))
	->header("profile", "Profile")
	->textField("name", "Display name")
	->toggle("alerts", "Show alerts", true)
	->slider("volume", "Volume", 0, 100, 50)
	->dropdown("theme", "Theme", ["Light", "Dark"])
	->label("status", "")
	->button("reset", "Reset", static function(Player $player, FormSession $form) : void{
		$form->setValues(["name" => "", "alerts" => true, "volume" => 50, "theme" => 0, "status" => "Defaults restored"]);
	});

$session = $settings->show($player);
```

`show()` returns `null` when the player cannot open a screen or a packet hook vetoes the send. A successful send replaces the player's previous data-driven form. The client can still report `UserBusy` if another screen is open.

Pass `onChange` to an input to react to a player edit. The callback receives the same arguments as a button callback. Call `getValue($id)` to read the latest value. Dropdowns use zero-based indices. `setValues()` sends changes together, and server-side changes leave `onChange` callbacks untouched. Use `setTitle()`, `setVisible()`, and `setDisabled()` to update the open screen.

Use `onClose()` to receive the player's client-reported close reason. Its callback receives the `Player` and a reason string such as `ClientClosed` or `UserBusy`. `close()` requests a programmatic close. Use `isOpen()` before working with a retained session after a delay. Quark retires sessions on replacement, death, world changes, and disconnect.
