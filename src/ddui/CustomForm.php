<?php

declare(strict_types=1);

namespace quark\ddui;

use pocketmine\network\mcpe\protocol\ListSizeLimits;
use quark\player\Player;
use function array_is_list;
use function count;
use function is_string;
use function json_encode;
use function mb_check_encoding;
use function preg_match;
use function strlen;
use const JSON_THROW_ON_ERROR;

/**
 * @phpstan-type Value bool|int|string
 * @phpstan-type FormCallback \Closure(Player, FormSession) : void
 * @phpstan-type Control array{path: string, value: string, writable: bool, range: array{int, int}|null, callback: FormCallback|null}
 */
final class CustomForm{
	/** @internal */
	public const int MAX_TEXT_BYTES = 4096;

	/** @var array<string, Value> */
	private array $fields = [
		"style_id" => "modalForm",
		"top_close_button_visible" => true,
		"layout.length" => 0,
		"closeButton.button_visible" => true,
		"closeButton.label" => "Close",
		"closeButton.onClick" => 0,
		"closeButton.visible" => true,
	];
	/** @var array<string, Control> */
	private array $controls = [];
	private int $layoutSize = 0;
	/** @var (\Closure(Player, string) : void)|null */
	private ?\Closure $onClose = null;

	public function __construct(string $title){
		self::checkText($title);
		$this->fields["title"] = $title;
	}

	public function label(string $id, string $text, bool $visible = true) : self{
		return $this->add($id, "label", "text", ["text" => $text], $visible);
	}

	public function header(string $id, string $text, bool $visible = true) : self{
		return $this->add($id, "header", "text", ["text" => $text], $visible);
	}

	public function spacer() : self{
		return $this->add(null, "spacer", "", [], true);
	}

	/** @param FormCallback $onClick */
	public function button(string $id, string $label, \Closure $onClick, bool $visible = true, bool $disabled = false) : self{
		return $this->add($id, "button", "label", ["label" => $label, "onClick" => 0, "disabled" => $disabled], $visible, callback: $onClick);
	}

	/** @param FormCallback|null $onChange */
	public function textField(string $id, string $label, string $value = "", ?\Closure $onChange = null, bool $visible = true, bool $disabled = false) : self{
		return $this->add($id, "textfield", "text", ["label" => $label, "text" => $value, "disabled" => $disabled], $visible, true, callback: $onChange);
	}

	/** @param FormCallback|null $onChange */
	public function toggle(string $id, string $label, bool $value = false, ?\Closure $onChange = null, bool $visible = true, bool $disabled = false) : self{
		return $this->add($id, "toggle", "toggled", ["label" => $label, "toggled" => $value, "disabled" => $disabled], $visible, true, callback: $onChange);
	}

	/** @param FormCallback|null $onChange */
	public function slider(string $id, string $label, int $min, int $max, int $value, ?\Closure $onChange = null, bool $visible = true, bool $disabled = false) : self{
		if($min < -9007199254740991 || $max > 9007199254740991 || $min >= $max || $value < $min || $value > $max){
			throw new \InvalidArgumentException("Invalid DDUI slider bounds or value");
		}
		return $this->add($id, "slider", "value", ["label" => $label, "value" => $value, "minValue" => $min, "maxValue" => $max, "step" => 1, "disabled" => $disabled], $visible, true, [$min, $max], $onChange);
	}

	/**
	 * @param list<string>      $items
	 * @param FormCallback|null $onChange
	 */
	public function dropdown(string $id, string $label, array $items, int $selected = 0, ?\Closure $onChange = null, bool $visible = true, bool $disabled = false) : self{
		if(!array_is_list($items) || $selected < 0 || !isset($items[$selected]) || count($items) > 100){
			throw new \InvalidArgumentException("Invalid DDUI dropdown items or selection");
		}
		$options = [];
		foreach($items as $index => $item){
			self::checkText($item);
			$options[] = ["label" => $item, "value" => $index, "description" => ""];
		}
		return $this->add($id, "dropdown", "value", ["label" => $label, "value" => $selected, "items.__is_array" => true, "items" => json_encode($options, JSON_THROW_ON_ERROR), "disabled" => $disabled], $visible, true, [0, count($items) - 1], $onChange);
	}

	/** @param \Closure(Player, string) : void $callback */
	public function onClose(\Closure $callback) : self{
		$this->onClose = $callback;
		return $this;
	}

	public function show(Player $player) : ?FormSession{
		return $player->getNetworkSession()->openDataDrivenForm($this);
	}

	/** @internal */
	public function createSession(FormController $controller, int $formId) : FormSession{
		return new FormSession($controller, $formId, $this->fields, $this->controls, $this->onClose);
	}

	/**
	 * @param array<string, Value> $fields
	 * @param array{int, int}|null $range
	 * @param FormCallback|null    $callback
	 */
	private function add(?string $id, string $type, string $value, array $fields, bool $visible, bool $writable = false, ?array $range = null, ?\Closure $callback = null) : self{
		if($id !== null && (preg_match('/\A[A-Za-z_][A-Za-z0-9_.-]{0,63}\z/', $id) !== 1 || isset($this->controls[$id]))){
			throw new \InvalidArgumentException("Invalid or duplicate DDUI control ID");
		}
		if(count($this->fields) + count($fields) + 2 > ListSizeLimits::DATA_STORE_UPDATES){
			throw new \LengthException("Too many DDUI form properties");
		}
		foreach($fields as $field){
			if(is_string($field)){
				self::checkText($field);
			}
		}
		$path = "layout[" . $this->layoutSize . "].";
		$this->fields["layout.length"] = ++$this->layoutSize;
		$this->fields[$path . $type . "_visible"] = true;
		$this->fields[$path . "visible"] = $visible;
		foreach($fields as $name => $field){ // @phpstan-ignore pocketmine.foreach.stringKeys (field names are fixed identifiers)
			$this->fields[$path . $name] = $field;
		}
		if($id !== null){
			$this->controls[$id] = ["path" => $path, "value" => $value, "writable" => $writable, "range" => $range, "callback" => $callback];
		}
		return $this;
	}

	/** @internal */
	public static function isValidText(string $text) : bool{
		return strlen($text) <= self::MAX_TEXT_BYTES && mb_check_encoding($text, "UTF-8");
	}

	private static function checkText(string $text) : void{
		if(!self::isValidText($text)){
			throw new \InvalidArgumentException("DDUI text must be UTF-8 and at most 4096 bytes");
		}
	}
}
