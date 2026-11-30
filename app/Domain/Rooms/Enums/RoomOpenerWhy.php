<?php

namespace App\Domain\Rooms\Enums;

/**
 * Why a seat opens a hand of domino (docs/architecture.md §12 "Domino",
 * ADR 038 decision 38's `OpenerWhy`, the state's `hand.why` and
 * `sheet.next.why`). Derived by the replay, never stored.
 */
enum RoomOpenerWhy: string
{
    /** «Telefon 365»'s first hand: the seat holds `3-2` and opens with it (ADR 039 T3). */
    case ThreeTwo = 'three_two';

    /** No account is open: the seat holds the lowest of `1-1` … `6-6` and opens with it (R6; in «Telefon 365» T3, when nobody holds `3-2`). */
    case LowestDouble = 'lowest_double';

    /** «Telefon 365»'s first hand and nobody holds `3-2` or `1-1` … `6-6`: the seat holds `0-0` and opens with it (ADR 039 T3). */
    case BlankDouble = 'blank_double';

    /** No account is open and no seat holds one of those doubles: the seat holds the lowest tile and opens with it (R7). */
    case LowestTile = 'lowest_tile';

    /** The seat finished the hand before (R8a). */
    case Finished = 'finished';

    /** The seat was left with the fewest pips in the blocked hand before (R8b). */
    case Fewest = 'fewest';

    /** The seat made the last play of the tied hand before (R8c) — in «Telefon 365» of any blocked hand, won or tied (ADR 039 T4 b, reading 3). */
    case Blocker = 'blocker';

    /** The hand before was void: the seat that had the right has it again (R8d). */
    case Again = 'again';

    /** The seat's partner gave it the opening (R9). */
    case Given = 'given';

    /** Whether «101» opens a hand for this reason (R6–R9): never by `3-2` or `0-0`, which are «Telefon 365»'s (ADR 039 decision 45). */
    public function in101(): bool
    {
        return $this !== self::ThreeTwo && $this !== self::BlankDouble;
    }

    /** Whether «Telefon 365» opens a hand for this reason (T3–T5): never by the fewest pips (ADR 039 decision 45). */
    public function in365(): bool
    {
        return $this !== self::Fewest;
    }

    /** Whether the seat opens by the right of R8 — with any tile it holds. */
    public function byRight(): bool
    {
        return match ($this) {
            self::Finished, self::Fewest, self::Blocker, self::Again, self::Given => true,
            self::ThreeTwo, self::LowestDouble, self::BlankDouble, self::LowestTile => false,
        };
    }
}
