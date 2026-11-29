<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomLedgerLine;

/**
 * The account of a domino game (docs/architecture.md §12 "Domino", ADR 039
 * decision 12): what `DominoGame`, `DominoView` and the driver read of it,
 * whichever game it keeps — each side's balance and what else the game
 * counts for a side, the bank, the lines the last hand wrote, and who has
 * won. Pure and immutable: a play that scores and a hand's end each give a
 * new account. `DominoLedger` is «101»'s, with its 13 (R20–R26);
 * `DominoTally` is «Telefon 365»'s, with its 300 line (T23–T28).
 *
 * @phpstan-type Line array{side: int|null, line: RoomLedgerLine, points: int}
 */
interface DominoAccount
{
    /** @var list<array<string, int|bool>> each side's account, in the order of the sides, its `balance` among its keys */
    public array $sides { get; }

    /** The points no side holds: a tied hand's, until a hand is won. */
    public int $bank { get; }

    /** @var list<Line> what the last hand changed, in the order it changed it */
    public array $lines { get; }

    /**
     * The account after a play that scored `$points` for a side, and what
     * was written of them; `$lined` when the 300 line holds them (ADR 039
     * T23, T24).
     *
     * @return array{0: static, 1: int}
     */
    public function scored(int $side, int $points, bool $lined): array;

    /**
     * The account after a hand: a win of a side (`finished`, `blocked`) by
     * its gain, a tie by the points that go to the bank, a void hand by
     * nothing.
     *
     * @return static
     */
    public function after(RoomHandEnding $ending, ?int $winner, int $points): self;

    /** Whether any side's account is open (R6, R8). */
    public function anyOpen(): bool;

    /** The side that has won the game; null while none has. */
    public function winner(): ?int;

    /** A win the game counts more than another: «101»'s dry win (R26), «Telefon 365»'s double (T28). */
    public function dry(): bool;

    /**
     * The sides in the server's order — by balance, the highest first,
     * then by side (ADR 038 decision 38) — each with its dense place.
     *
     * @return list<array{side: int, place: int}>
     */
    public function standing(): array;

    /** What the side still needs to reach the target. */
    public function toTarget(int $side): int;

    /**
     * Each side's balance, in the order of the sides.
     *
     * @return list<int>
     */
    public function balances(): array;
}
