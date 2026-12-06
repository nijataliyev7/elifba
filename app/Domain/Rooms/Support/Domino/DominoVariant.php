<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomTable;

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
 * The questions of a hand's table take the table — the row, the telephone
 * and its arms — and the seats' tiles, never the hand (ADR 039 decision
 * 42): `DominoHand` asks them with its own, and the computer, which knows
 * only what its seat has seen, asks them of a table it plays out (decision
 * 44). Who opens takes the hand or the deal: the computer never asks it.
 *
 * The account's type is a parameter whose default is «101»'s, so whatever
 * reads a game without naming its variant reads «101»'s account typed as
 * it is.
 *
 * @template-covariant TAccount of DominoAccount = DominoLedger
 *
 * @phpstan-import-type Placed from DominoRules
 * @phpstan-import-type Arms from DominoRules
 * @phpstan-import-type Play from DominoRules
 *
 * @phpstan-type Count array{winner: int|null, tied: bool, left: list<int>, counts: list<int>, gain: int, bank: int}
 * @phpstan-type Score array{points: int, lined: bool, wins: bool}
 * @phpstan-type Laid array{tile: DominoTile, end: string}
 * @phpstan-type Scoring array{side: int, points: int, lined: bool}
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
     * Why the deal is asked who opens a hand nobody has the right to open,
     * before it is dealt: the rule asked first (ADR 038 decision 133) —
     * what the state names while a hand's tiles are being taken.
     */
    public function askedFirst(): RoomOpenerWhy;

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

    /**
     * Whether the boneyard is shut by the line: nobody draws, whatever is
     * left.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     */
    public function closed(RoomTable $table, array $line, ?int $phone, array $arms): bool;

    /**
     * Whether a hand whose first tile `$opener` just played is void, every
     * seat holding `$tiles` after it.
     *
     * @param  list<list<DominoTile>>  $tiles
     */
    public function void(RoomTable $table, int $opener, DominoTile $first, array $tiles): bool;

    /** Whether the first double closed on both its sides opens two arms (ADR 039 T8). */
    public function arms(): bool;

    /**
     * Each end's mark, by name: of the ends a tile fits that share one, the
     * judge lists the first alone — they give positions the rules cannot
     * tell apart (ADR 039 decision 10).
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @return array<string, int|string>
     */
    public function marks(array $line, ?int $phone, array $arms): array;

    /**
     * Whether a tile that fits an end of this line may go there, played by
     * a seat that holds `$held` tiles, the tile among them: true, or why
     * not.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     */
    public function allows(array $line, ?int $phone, array $arms, int $held, DominoTile $tile, string $end): true|string;

    /**
     * The plays of several tiles at once a seat may make on this line, from
     * its plays of one tile (`$legal`), each a list of tiles at their ends
     * in the order of the ends; none for a game that has none.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @param  list<Play>  $legal
     * @return list<list<Laid>>
     */
    public function together(array $line, ?int $phone, array $arms, array $legal): array;

    /**
     * What a play that left this line scores in the hand numbered
     * `$hand` — nothing when it made the hand void —, whether the 300
     * line holds it (ADR 039 T10, T11, T24), and whether it wins the game
     * at once (T26): then nothing follows it by itself.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @return Score
     */
    public function points(array $line, ?int $phone, array $arms, int $hand, bool $void): array;

    /**
     * The pips a seat's tiles count at a hand's end.
     *
     * @param  list<DominoTile>  $tiles
     */
    public function pips(array $tiles): int;

    /**
     * A hand that ended so, counted from every seat's tiles left: the
     * winning side or none, whether a blocked hand is tied, each seat's
     * pips left, each side's count, the winner's gain and what goes to the
     * bank.
     *
     * @param  list<list<DominoTile>>  $tiles
     * @return Count
     */
    public function count(RoomTable $table, ?RoomHandEnding $ending, ?int $by, array $tiles): array;

    /**
     * The account of a game with this many sides, before its first hand.
     *
     * @return TAccount
     */
    public function ledger(int $sides): DominoAccount;

    /**
     * The tiles no seat was dealt when a hand opened with `$first` for
     * `$why` (R6, R7; ADR 039 T3): what the computer's guesses of the
     * unseen tiles keep out of the hands as dealt (decision 42).
     *
     * @return list<DominoTile>
     */
    public function undealt(RoomOpenerWhy $why, DominoTile $first): array;

    /**
     * What a hand played out from a seat's view gives each side, as the
     * computer's «Çətin» weighs it (ADR 038 decision 55, ADR 039 decision
     * 44): from the account as the view has it (`$sides`, `$bank`), the
     * plays that scored, in order, and how the hand ended — its count, or
     * none when a play of 35 stopped it. By side.
     *
     * @param  list<array<string, int|bool>>  $sides  `DominoAccount::$sides`
     * @param  list<Scoring>  $plays
     * @param  Count|null  $count
     * @return list<int>
     */
    public function weigh(array $sides, int $bank, array $plays, ?RoomHandEnding $ending, ?array $count): array;

    /** The key under `elifba.rooms.computer` of its computer's counts (decision 44). */
    public function computer(): string;
}
