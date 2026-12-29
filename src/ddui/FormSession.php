<?php

declare(strict_types=1);

namespace quark\ddui;

use pocketmine\network\mcpe\protocol\ClientboundDataDrivenUICloseScreenPacket;
use pocketmine\network\mcpe\protocol\ClientboundDataDrivenUIShowScreenPacket;
use pocketmine\network\mcpe\protocol\ClientboundDataStorePacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ListSizeLimits;
use pocketmine\network\mcpe\protocol\types\ddui\DataStoreChange;
use pocketmine\network\mcpe\protocol\types\ddui\DataStoreRemoval;
use pocketmine\network\mcpe\protocol\types\ddui\DataStoreUpdate;
use pocketmine\network\mcpe\protocol\types\ddui\update\BoolDataStoreUpdateValue;
use pocketmine\network\mcpe\protocol\types\ddui\update\DoubleDataStoreUpdateValue;
use pocketmine\network\mcpe\protocol\types\ddui\update\StringDataStoreUpdateValue;
use quark\player\Player;
use function array_values;
use function count;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;

/**
 * @phpstan-import-type Value from CustomForm
 * @phpstan-import-type Control from CustomForm
 */
final class FormSession{
	private readonly string $prefix;
	/** @var array<string, string> */
	private array $inputIds = [];
	/** @var array<string, int> */
	private array $revisions = [];
	/** @var array<string, Value>|null */
	private ?array $batch = null;

	/**
	 * @internal
	 * @param array<string, Value>                   $fields
	 * @param array<string, Control>                 $controls
	 * @param (\Closure(Player, string) : void)|null $onClose
	 */
	public function __construct(
		private ?FormController $controller,
		private readonly int $formId,
		private array $fields,
		private array $controls,
		private ?\Closure $onClose,
	){
		$this->prefix = "minecraft.custom_form_data_" . $this->formId . ".";
		foreach($controls as $id => $control){ // @phpstan-ignore pocketmine.foreach.stringKeys (control IDs start with a letter or underscore)
			$path = $control["path"];
			if(isset($fields[$path . "onClick"])){
				$this->inputIds[$this->prefix . $path . "onClick"] = $id;
			}elseif($control["writable"]){
				$this->inputIds[$this->prefix . $path . $control["value"]] = $id;
			}
		}
	}

	public function isOpen() : bool{ return $this->controller !== null; }

	public function close() : bool{ return $this->controller?->close($this) ?? false; }

	public function getValue(string $id) : bool|int|string{
		$control = $this->getControl($id);
		if($control["value"] === ""){
			throw new \InvalidArgumentException("DDUI control has no value");
		}
		$path = $control["path"] . $control["value"];
		return $this->batch[$path] ?? $this->fields[$path];
	}

	public function setValue(string $id, bool|int|string $value) : bool{
		return $this->setValues([$id => $value]);
	}

	/** @param array<int|string, Value> $values */
	public function setValues(array $values) : bool{
		if(!$this->isOpen()){
			return false;
		}
		$changes = [];
		foreach($values as $id => $value){
			$control = $this->getControl((string) $id);
			if($control["value"] === ""){
				throw new \InvalidArgumentException("DDUI control has no value");
			}
			$path = $control["path"] . $control["value"];
			if(!self::isValidValue($value, $this->fields[$path], $control["range"])){
				throw new \InvalidArgumentException("Invalid DDUI value for " . $id);
			}
			$changes[$path] = $value;
		}
		return $this->apply($changes);
	}

	/** @param \Closure(self) : void $changes */
	public function batch(\Closure $changes) : bool{
		if(!$this->isOpen()){
			return false;
		}
		if($this->batch !== null){
			$changes($this);
			return $this->isOpen();
		}
		$this->batch = [];
		try{
			$changes($this);
			$pending = $this->batch ?? [];
		}finally{
			$this->batch = null;
		}
		return $this->isOpen() && $this->apply($pending);
	}

	public function setTitle(string $title) : bool{
		if(!CustomForm::isValidText($title)){
			throw new \InvalidArgumentException("Invalid DDUI title");
		}
		return $this->apply(["title" => $title]);
	}

	public function setVisible(string $id, bool $visible) : bool{
		return $this->isOpen() && $this->apply([$this->getControl($id)["path"] . "visible" => $visible]);
	}

	public function setDisabled(string $id, bool $disabled) : bool{
		if(!$this->isOpen()){
			return false;
		}
		$path = $this->getControl($id)["path"] . "disabled";
		if(!isset($this->fields[$path])){
			throw new \InvalidArgumentException("DDUI control cannot be disabled");
		}
		return $this->apply([$path => $disabled]);
	}

	public function setLabel(string $id, string $label) : bool{
		if(!CustomForm::isValidText($label)){
			throw new \InvalidArgumentException("Invalid DDUI label");
		}
		if(!$this->isOpen()){
			return false;
		}
		$path = $this->getControl($id)["path"] . "label";
		if(!isset($this->fields[$path])){
			throw new \InvalidArgumentException("DDUI control has no label");
		}
		return $this->apply([$path => $label]);
	}

	public function setDescription(string $id, string $description) : bool{
		if(!CustomForm::isValidText($description)){
			throw new \InvalidArgumentException("Invalid DDUI description");
		}
		if(!$this->isOpen()){
			return false;
		}
		$control = $this->getControl($id);
		if(!$control["writable"]){
			throw new \InvalidArgumentException("DDUI control cannot have a description");
		}
		return $this->apply([$control["path"] . "description" => $description]);
	}

	public function setTooltip(string $id, string $tooltip) : bool{
		if(!CustomForm::isValidText($tooltip)){
			throw new \InvalidArgumentException("Invalid DDUI tooltip");
		}
		if(!$this->isOpen()){
			return false;
		}
		$control = $this->getControl($id);
		if(!isset($this->fields[$control["path"] . "onClick"])){
			throw new \InvalidArgumentException("DDUI control cannot have a tooltip");
		}
		return $this->apply([$control["path"] . "tooltip" => $tooltip]);
	}

	/** @return Control */
	private function getControl(string $id) : array{
		if(!$this->isOpen()){
			throw new \LogicException("DDUI form has closed");
		}
		return $this->controls[$id] ?? throw new \InvalidArgumentException("Unknown DDUI control ID " . $id);
	}

	/** @param array<string, Value> $values */
	private function apply(array $values, bool $force = false) : bool{
		$controller = $this->controller;
		if($controller === null){
			return false;
		}
		if(!$force && $this->batch !== null){
			$this->batch = [...$this->batch, ...$values];
			return true;
		}
		$updates = [];
		$newFields = 0;
		foreach($values as $path => $value){ // @phpstan-ignore pocketmine.foreach.stringKeys (all paths are fixed names or layout paths)
			$exists = isset($this->fields[$path]);
			if(!$exists && $value === ""){
				continue;
			}
			if($force || !$exists || $this->fields[$path] !== $value){
				if(!$exists && count($this->fields) + (++$newFields) > ListSizeLimits::DATA_STORE_UPDATES){
					throw new \LengthException("Too many DDUI form properties");
				}
				$revision = ($this->revisions[$path] ?? ($exists ? 1 : 0)) + 1;
				if($revision > 0xffffffff){
					return false;
				}
				$updates[$path] = self::change($this->prefix . $path, $value, $revision);
			}
		}
		if($updates === []){
			return true;
		}
		if(!$controller->sendUpdate($this, ClientboundDataStorePacket::create(array_values($updates)))){
			return false;
		}
		foreach($updates as $path => $update){ // @phpstan-ignore pocketmine.foreach.stringKeys (keys match the paths above)
			$this->revisions[$path] = $update->getUpdateCount();
			$this->fields[$path] = $values[$path];
		}
		return true;
	}

	/** @internal */
	public function handleUpdate(Player $player, DataStoreUpdate $update) : void{
		$id = $this->inputIds[$update->getName()] ?? null;
		if($id === null){
			return;
		}
		$control = $this->controls[$id];
		$base = $control["path"];
		$click = !$control["writable"];
		$path = $base . ($click ? "onClick" : $control["value"]);
		$revision = $update->getUpdateCount();
		if($revision > 0xffffffff || $revision !== ($this->revisions[$path] ?? 1) + 1){
			return;
		}
		$current = $this->fields[$path];
		$data = $update->getData();
		if(!$data instanceof StringDataStoreUpdateValue && !$data instanceof DoubleDataStoreUpdateValue && !$data instanceof BoolDataStoreUpdateValue){
			return;
		}
		$value = $data->getValue();
		if(is_float($value) && $value >= -9007199254740991 && $value <= 9007199254740991 && (float) (int) $value === $value){
			$value = (int) $value;
		}
		$this->revisions[$path] = $revision;
		if($this->fields[$base . "visible"] !== true || $this->fields[$base . "disabled"] === true ||
			is_float($value) || !self::isValidValue($value, $current, $click ? [0, 9007199254740991] : $control["range"])
		){
			$this->apply([$path => $current], true);
			return;
		}
		if($click || $current !== $value){
			$this->fields[$path] = $value;
			($control["callback"])?->__invoke($player, $this);
		}
	}

	/** @param array{int, int}|null $range */
	private static function isValidValue(bool|int|string $value, bool|int|string $current, ?array $range) : bool{
		return match(true){
			is_string($current) => is_string($value) && CustomForm::isValidText($value),
			is_int($current) => is_int($value) && $range !== null && $value >= $range[0] && $value <= $range[1],
			default => is_bool($value),
		};
	}

	/** @internal */
	public function getFormId() : int{ return $this->formId; }

	/**
	 * @internal
	 * @return list<ClientboundPacket>
	 */
	public function openingPackets() : array{
		$changes = [];
		foreach($this->fields as $path => $value){ // @phpstan-ignore pocketmine.foreach.stringKeys (all paths are fixed names or layout paths)
			$changes[] = self::change($this->prefix . $path, $value, 1);
		}
		return [ClientboundDataStorePacket::create($changes), ClientboundDataDrivenUIShowScreenPacket::create("minecraft:custom_form", $this->formId, $this->formId)];
	}

	/**
	 * @internal
	 * @return list<ClientboundPacket>
	 */
	public function closingPackets(bool $closeScreen) : array{
		$packets = $closeScreen ? [ClientboundDataDrivenUICloseScreenPacket::create($this->formId)] : [];
		$removals = [];
		foreach($this->fields as $path => $_){ // @phpstan-ignore pocketmine.foreach.stringKeys (all paths are fixed names or layout paths)
			$removals[] = new DataStoreRemoval($this->prefix . $path);
		}
		$packets[] = ClientboundDataStorePacket::create($removals);
		return $packets;
	}

	/** @internal */
	public function retire(?Player $player = null, ?string $reason = null) : void{
		$callback = $this->onClose;
		$this->controller = null;
		$this->onClose = null;
		$this->batch = null;
		$this->controls = $this->fields = $this->inputIds = $this->revisions = [];
		if($player !== null && $reason !== null){
			$callback?->__invoke($player, $reason);
		}
	}

	private static function change(string $name, bool|int|string $value, int $revision) : DataStoreChange{
		return new DataStoreChange($name, $revision, match(true){
			is_bool($value) => new BoolDataStoreUpdateValue($value),
			is_int($value) => new DoubleDataStoreUpdateValue((float) $value),
			default => new StringDataStoreUpdateValue($value),
		});
	}
}
