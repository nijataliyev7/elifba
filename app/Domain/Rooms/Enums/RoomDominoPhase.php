<?php

namespace App\Domain\Rooms\Enums;

/**
 * Where a domino game stands at a moment (docs/architecture.md §12
 * "Domino", ADR 038 decisions 24 and 38, the state's `domino.phase`):
 * `countdown` before the first hand opens, `play` while a hand is open,
 * `sheet` in the pause after a hand that did not end the game, `over` once
 * a side reached the target or the game was stopped. From Y13 (ADR 038
 * decisions 110–114) `deal`, in a game taken by hand alone: a hand's pile
 * lies face down and the seats take their seven — and, a deal R4 threw,
 * the pause before the next try's pile. Derived by `DominoGame` from the
 * acts and the moment, never stored.
 */
enum RoomDominoPhase: string
{
    case Countdown = 'countdown';
    case Deal = 'deal';
    case Play = 'play';
    case Sheet = 'sheet';
    case Over = 'over';
}
