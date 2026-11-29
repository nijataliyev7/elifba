<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomOpenerWhy;

/**
 * What differs between domino games (docs/architecture.md §12 "Domino",
 * ADR 038 decision 60, ADR 039 decision 12): who opens a hand and with
 * what, how many tiles a draw takes and how many stay, when the boneyard
 * is shut, when a hand is void, whether the line has a telephone, which
 * ends are alike, which plays that fit are refused, which doubles may go
 * together, what a play scores, how a hand is counted, the account and the
 * target. The tiles, the tables, the seats and sides, the order of the
 * turns, the deal and R4, the line's named ends, a play's fit, what each
 * end counts and what follows a play by itself are the core's
 * (`DominoTile`, `DominoDeal`, `DominoRules`, `DominoHand`), the same for
 * every game; nothing in the core asks which game it plays. `Domino101`
 * and `Domino365` are the two.
 *
 * The account's type is a parameter whose default is «101»'s, so whatever
 * reads a game without naming its variant reads «101»'s account typed as
 * it is.
 *
 * @template-covariant TAccount of DominoAccount = DominoLedger
 *
 * @phpstan-type Count array{winner: int|null, tied: bool, left: list<int>, counts: list<int>, gain: int, bank: int}
 * @phpstan-type Score array{points: int, lined: bool, wins: bool}
 * @phpstan-type Laid array{tile: DominoTile, end: string}
 */
interface DominoVariant
{
    /** The balance that ends a game. */
    public function target(): int;

    /** The most tiles one draw takes. */
    public function drawSize(): int;

    /** The tiles of the boneyard that are never drawn. */
    public function reserve(): int;

    /**
     * Who opens a hand dealt so, and why: the seat the hand before gave the
     * right to (`next()`), or the deal's when it gave none.
     *
     * @param  array{0: int|null, 1: RoomOpenerWhy}|null  $right  what the hand before said (`next()`); null for a game's first hand
     * @return array{0: int, 1: RoomOpenerWhy}
     */
    public function opener(DominoDeal $deal, ?array $right): array;

    /**
     * Who opens the hand after this one, as far as this hand tells: a seat,
     * or null while the next deal decides it.
     *
     * @param  DominoHand  $before  a hand that has ended
     * @return array{0: int|null, 1: RoomOpenerWhy}
     */
    public function next(DominoHand $before, bool $anyOpen): array;

    /**
     * The tiles the seat to move may open the hand with.
     *
     * @return list<DominoTile>
     */
    public function openings(DominoHand $hand): array;

    /** Whether the seat to move may give the opening to its partner. */
    public function mayGive(DominoHand $hand): bool;

    /** Whether the boneyard is shut by the line: nobody draws, whatever is left. */
    public function closed(DominoHand $hand): bool;

    /** Whether a hand whose first tile was just played is void. */
    public function void(DominoHand $hand): bool;

    /** Whether the first double closed on both its sides opens two arms (ADR 039 T8). */
    public function arms(): bool;

    /**
     * An end's mark: of the ends a tile fits that share one, the judge
     * lists the first alone — they give positions the rules cannot tell
     * apart (ADR 039 decision 10).
     */
    public function mark(DominoHand $hand, string $end): int|string;

    /**
     * Whether a tile that fits an end of this hand may go there, played by
     * a seat that holds `$held`: true, or why not.
     *
     * @param  list<DominoTile>  $held  the seat's tiles, the tile among them
     */
    public function allows(DominoHand $hand, array $held, DominoTile $tile, string $end): true|string;

    /**
     * The plays of several tiles at once the seat to move may make, each a
     * list of tiles at their ends in the order of the ends; none for a
     * game that has none.
     *
     * @return list<list<Laid>>
     */
    public function together(DominoHand $hand): array;

    /**
     * What the play that led to this hand scores, whether the 300 line
     * holds it (ADR 039 T10, T11, T24), and whether it wins the game at
     * once (T26): then nothing follows it by itself.
     *
     * @return Score
     */
    public function points(DominoHand $hand): array;

    /**
     * The pips a seat's tiles count at a hand's end.
     *
     * @param  list<DominoTile>  $tiles
     */
    public function pips(array $tiles): int;

    /**
     * A hand that ended, counted: the winning side or none, whether a
     * blocked hand is tied, each seat's pips left, each side's count, the
     * winner's gain and what goes to the bank.
     *
     * @return Count
     */
    public function count(DominoHand $hand): array;

    /**
     * The account of a game with this many sides, before its first hand.
     *
     * @return TAccount
     */
    public function ledger(int $sides): DominoAccount;
}
