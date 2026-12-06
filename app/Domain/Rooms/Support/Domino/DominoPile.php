<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\RoomSeed;
use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * One try of one hand's tiles laid face down (docs/architecture.md §12
 * "Tiles taken face down", ADR 038 decisions 108–119): 28 places, each its
 * number `1`–`28`, and under each a tile — the **layout**, the list
 * `DominoDeal::shuffled()` cuts from the deal's own keyed source, its first
 * tile in place 1 —, a salt of 32 bytes from a source of its own
 * (`RoomSeed::pile()`), and the **seal**, the SHA-256 of the opened text:
 * the salt in hexadecimal, then the 28 tiles' names in the order of the
 * places, single spaces between.
 *
 * It says which seat took which place and whether the server took it for
 * that seat, each seat's places of the deal in the order taken, and once
 * every seat holds seven the deal as the taps made it. Pure and derived:
 * nothing of it is stored but the acts that took its places, and the
 * layout and the salt leave it only through `tileAt()`, `deal()` and the
 * opened text — read by `DominoGame` and the driver alone, and sent only
 * once the pile is open (decision 119).
 *
 * @phpstan-type Reason array{seat: int, doubles: int}|array{seat: int, number: int, tiles: int}
 */
final class DominoPile
{
    /** The places of a pile: the 28 tiles. */
    public const int PLACES = 28;

    /** @var array<int, int> each taken place's seat, by place */
    public private(set) array $by = [];

    /** @var array<int, true> the places the server took for their seat */
    public private(set) array $stoodIn = [];

    /** @var list<list<int>> each seat's places of the deal, in the order taken */
    public private(set) array $taken;

    /** @var array<int, int> the moment each seat that holds seven took its seventh, by seat */
    public private(set) array $doneMs = [];

    /** The moment the deal was complete — every seat holding seven —; null while seats take. */
    public private(set) ?int $completeMs = null;

    /** @var list<Reason>|null R4's (T2's) reasons, when it threw this deal */
    public private(set) ?array $thrown = null;

    /**
     * @param  list<DominoTile>  $layout  the 28 tiles in the order of the places
     * @param  string  $salt  32 bytes
     * @param  int  $hand  the hand's number, from 1
     * @param  int  $try  the try of the hand, from 0
     * @param  int  $laidMs  when the pile was laid: the deal's clock starts
     * @param  int  $laidPly  the game's ply when it was laid: a take that names an earlier one is not for it
     */
    private function __construct(
        public readonly RoomTable $table,
        public readonly int $hand,
        public readonly int $try,
        private readonly array $layout,
        private readonly string $salt,
        public readonly int $laidMs,
        public readonly int $laidPly,
    ) {
        if (count($layout) !== self::PLACES || count(array_unique(DominoTile::names($layout))) !== self::PLACES || strlen($salt) !== 32) {
            throw new InvalidArgumentException('A pile is the 28 tiles, each once, and a salt of 32 bytes.');
        }

        $this->taken = array_fill(0, $table->seats(), []);
    }

    /**
     * A pile laid from a deal — its layout the deal's tiles in the order
     * `DominoDeal::shuffled()` cut them: every seat's seven, then the
     * boneyard —, with its salt.
     */
    public static function laid(DominoDeal $deal, string $salt, int $hand, int $try, int $laidMs, int $laidPly): self
    {
        return new self($deal->table, $hand, $try, self::layoutOf($deal), $salt, $laidMs, $laidPly);
    }

    /**
     * The list a deal was cut from: every seat's tiles in the order of the
     * seats, then the boneyard in its order.
     *
     * @return list<DominoTile>
     */
    public static function layoutOf(DominoDeal $deal): array
    {
        return [...array_merge(...$deal->hands), ...$deal->boneyard];
    }

    /**
     * The salts of a game's piles, by hand and try (decision 118): 32 bytes
     * of `RoomSeed::pile()` each.
     *
     * @return Closure(int, int): string
     */
    public static function salts(int $seed): Closure
    {
        return static fn (int $hand, int $try): string => RoomSeed::pile($seed, $hand, $try)->getBytes(32);
    }

    /** Whether a number names a place of a pile. */
    public static function isPlace(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= self::PLACES;
    }

    /** The pile's seal: the SHA-256 of its opened text, 64 lowercase hexadecimal characters. */
    public function seal(): string
    {
        return hash('sha256', $this->text());
    }

    /**
     * The opened text (decision 118): the salt as 64 hexadecimal
     * characters, then the 28 tiles' names in the order of the places,
     * single spaces between, no line end.
     */
    public function text(): string
    {
        return $this->saltHex().' '.implode(' ', DominoTile::names($this->layout));
    }

    /** The salt, as 64 lowercase hexadecimal characters: served only once the pile is open. */
    public function saltHex(): string
    {
        return bin2hex($this->salt);
    }

    /** The tile under a place. */
    public function tileAt(int $place): DominoTile
    {
        return $this->layout[$place - 1] ?? throw new InvalidArgumentException('A place is a number from 1 to 28.');
    }

    /** Whether nobody has taken a place. */
    public function isFree(int $place): bool
    {
        return self::isPlace($place) && ! isset($this->by[$place]);
    }

    /**
     * The places nobody has taken, in the order of their numbers.
     *
     * @return list<int>
     */
    public function free(): array
    {
        return array_values(array_filter(range(1, self::PLACES), fn (int $place): bool => ! isset($this->by[$place])));
    }

    /** How many places a seat took at the deal. */
    public function held(int $seat): int
    {
        return count($this->taken[$seat] ?? []);
    }

    /** Whether every seat holds its seven. */
    public function complete(): bool
    {
        return $this->completeMs !== null;
    }

    /**
     * The pile with a place taken by a seat at `$atMs` — at the deal
     * (`$deal`), or as a draw —, by the seat's own tap or by the server
     * for it (`$stoodIn`).
     */
    public function took(int $place, int $seat, bool $stoodIn, int $atMs, bool $deal): self
    {
        if (! $this->isFree($place) || ! isset($this->taken[$seat])) {
            throw new LogicException('A place is taken once, by a seat of the table.');
        }

        $next = clone $this;
        $next->by[$place] = $seat;

        if ($stoodIn) {
            $next->stoodIn[$place] = true;
        }

        if ($deal) {
            $next->taken[$seat][] = $place;

            if (count($next->taken[$seat]) === RoomTable::HAND) {
                $next->doneMs[$seat] = $atMs;
            }

            if (count($next->doneMs) === $this->table->seats()) {
                $next->completeMs = $atMs;
            }
        }

        return $next;
    }

    /**
     * The deal as the taps made it, once every seat holds seven: each
     * seat's tiles in the order it took them, and the boneyard — the
     * places nobody took — in the order of their numbers.
     */
    public function deal(): DominoDeal
    {
        if (! $this->complete()) {
            throw new LogicException('A deal stands once every seat holds seven.');
        }

        return DominoDeal::set(
            $this->table,
            array_map(fn (array $places): array => array_map(fn (int $place): string => $this->tileAt($place)->name(), $places), $this->taken),
            array_map(fn (int $place): string => $this->tileAt($place)->name(), $this->free()),
        );
    }

    /**
     * The pile of a complete deal that R4 (T2) throws, with its reasons
     * (decision 114).
     *
     * @param  list<Reason>  $reasons
     */
    public function threw(array $reasons): self
    {
        if (! $this->complete() || $reasons === []) {
            throw new LogicException('Only a complete deal is thrown, for a reason.');
        }

        $next = clone $this;
        $next->thrown = $reasons;

        return $next;
    }
}
