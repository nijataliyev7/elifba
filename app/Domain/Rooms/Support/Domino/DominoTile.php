<?php

namespace App\Domain\Rooms\Support\Domino;

use InvalidArgumentException;

/**
 * One of the 28 tiles of domino and the one notation (docs/architecture.md
 * §12 "Domino", ADR 038 decision 15, R1): a tile is its two numbers, the
 * larger first, with a hyphen — `6-5`, `1-1`, `3-0`, `0-0` — in a stored
 * act, the state, a fixture and the oracle's output, never an index; this
 * class alone turns a name into numbers and back. An end of the line is
 * `left` or `right` — and, in a game whose line has a telephone, `up` and
 * `down` beside them (ADR 039 decision 8), in that one order (`ENDS`).
 *
 * There is one instance of each tile (`of()`), so two tiles of one name
 * are the same object and compare with `===`.
 */
final class DominoTile
{
    public const string LEFT = 'left';

    public const string RIGHT = 'right';

    /** The telephone's two arms (ADR 039 T8, decision 8). */
    public const string UP = 'up';

    public const string DOWN = 'down';

    /** The four names of an end, in the order of every list of ends (ADR 039 decision 8). */
    public const array ENDS = [self::LEFT, self::RIGHT, self::UP, self::DOWN];

    /** @var array<string, self> */
    private static array $tiles = [];

    private function __construct(
        /** The larger number. */
        public readonly int $high,
        /** The smaller number. */
        public readonly int $low,
    ) {}

    /** The tile of a name; anything else is refused. */
    public static function of(string $name): self
    {
        return self::tryOf($name) ?? throw new InvalidArgumentException("Not a domino tile: {$name}");
    }

    /** The tile of a name, or null when the name is not one of the 28 written the one way. */
    public static function tryOf(string $name): ?self
    {
        return self::all()[$name] ?? null;
    }

    /** The tile of two numbers, in either order. */
    public static function pair(int $a, int $b): self
    {
        return self::of(max($a, $b).'-'.min($a, $b));
    }

    /**
     * The 28 tiles by name, in one fixed order: by the larger number, then
     * the smaller (`0-0`, `1-0`, `1-1`, `2-0` … `6-6`).
     *
     * @return array<string, self>
     */
    public static function all(): array
    {
        if (self::$tiles === []) {
            foreach (range(0, 6) as $high) {
                foreach (range(0, $high) as $low) {
                    self::$tiles["{$high}-{$low}"] = new self($high, $low);
                }
            }
        }

        return self::$tiles;
    }

    /**
     * The tiles of names, in their order.
     *
     * @param  list<string>  $names
     * @return list<self>
     */
    public static function list(array $names): array
    {
        return array_map(self::of(...), $names);
    }

    /**
     * The names of tiles, in their order.
     *
     * @param  list<self>  $tiles
     * @return list<string>
     */
    public static function names(array $tiles): array
    {
        return array_map(static fn (self $tile): string => $tile->name(), $tiles);
    }

    /**
     * Whether a name is an end of the row, `left` or `right` — the two
     * names an act's form takes until the state's `v: 11` (ADR 039
     * decisions 13 and 19: `RoomActData` changes in Y10).
     */
    public static function isEnd(string $end): bool
    {
        return $end === self::LEFT || $end === self::RIGHT;
    }

    /**
     * Whether a name is one of the four names of an end (ADR 039 decision
     * 8). A hand of «101» has two ends, so a play of it at `up` or `down`
     * is a play at an end the tile does not fit (decision 12). ADR 039
     * decision 12 has `isEnd()` itself know four; it keeps two, for the
     * form `RoomContractTest` holds in Y9.
     */
    public static function isAnyEnd(string $end): bool
    {
        return in_array($end, self::ENDS, true);
    }

    public function name(): string
    {
        return "{$this->high}-{$this->low}";
    }

    /** The sum of its two numbers (R1). */
    public function pips(): int
    {
        return $this->high + $this->low;
    }

    /** Both numbers the same (R1). */
    public function isDouble(): bool
    {
        return $this->high === $this->low;
    }

    /** Whether one of its numbers is `$number`. */
    public function has(int $number): bool
    {
        return $this->high === $number || $this->low === $number;
    }

    /** Its number other than `$number`, which it must have. */
    public function other(int $number): int
    {
        return $this->high === $number ? $this->low : $this->high;
    }
}
