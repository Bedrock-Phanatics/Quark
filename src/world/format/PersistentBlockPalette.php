<?php

declare(strict_types=1);

namespace quark\world\format;

use pocketmine\world\format\PalettedBlockArray;

/**
 * @internal Preserves saved palette entries that the runtime cannot round-trip through its block mappings.
 */
final class PersistentBlockPalette{
	/** @param array<int, array{int, string, bool}> $states */
	public function __construct(
		private PalettedBlockArray $indices,
		private array $states
	){}

	public function getIndices() : PalettedBlockArray{ return $this->indices; }

	/** @return array<int, array{int, string, bool}> */
	public function getStates() : array{ return $this->states; }

	public function getState(int $x, int $y, int $z, int $runtimeId) : ?string{
		$entry = $this->states[$this->indices->get($x, $y, $z)] ?? null;
		return $entry !== null && $entry[0] === $runtimeId ? $entry[1] : null;
	}

	public function clear(int $x, int $y, int $z) : void{
		$this->indices->set($x, $y, $z, 0);
	}

	public function __clone(){
		$this->indices = clone $this->indices;
	}
}
