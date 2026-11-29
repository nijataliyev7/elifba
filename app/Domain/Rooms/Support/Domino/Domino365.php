<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomTable;
use LogicException;

/**
 * «Telefon 365» — the app's standard table of its second game (docs/
 * architecture.md §12 "Telefon 365", ADR 039 decisions 2–5): what makes
 * the core's hands this game — who opens with what (T3–T6), the telephone
 * and its arms (T8), which ends are alike (decision 10), the plays that
 * fit and are refused (T13, T14), several doubles in one play (T12), what
 * a play scores (T9–T11), drawing one and keeping one with the boneyard
 * never closed (T16, reading 14), the count rounded up to five (T19–T22)
 * and the account to 365 with its 300 line (T23–T28, `DominoTally`).
 * Every refusal is judged from the table and the seat's own tiles alone,
 * so it tells of no tile the seat cannot see (ADR 038 decision 7). Each
 * reading of decision 5 is marked where it is taken, so a correction is a
 * case and a line.
 *
 * @implements DominoVariant<DominoTally>
 *
 * @phpstan-import-type Count from DominoVariant
 * @phpstan-import-type Score from DominoVariant
 * @phpstan-import-type Laid from DominoVariant
 * @phpstan-import-type Placed from DominoRules
 * @phpstan-import-type Arms from DominoRules
 * @phpstan-import-type Play from DominoRules
 */
final class Domino365 implements DominoVariant
{
    /** T27. */
    public const int TARGET = 365;

    /** T24: the 300 line. */
    public const int LINE = 300;

    /** T26: the points of one play that end the game. */
    public const int KNOCKOUT = 35;

    /** T28: the balance every other side stays at or under for a double win («Dominant həddi 225»). */
    public const int DOUBLE = 225;

    /** T10, T20–T22: points come in fives. */
    public const int STEP = 5;

    /** T11: what a `5-5` opening of a later hand scores. */
    public const int OPENING = 10;

    /** T16: «tək-tək». */
    public const int DRAW = 1;

    /** T16: the last tile is never drawn. */
    public const int RESERVE = 1;

    /** T19: a hand that holds `0-0` alone. */
    public const int LONE_BLANK = 10;

    /** T13: a tile refused because it would cover the open `5-5` (the state's `barred.why`). */
    public const string FIVE = 'five';

    /** T14: a tile refused because it would close the table without points. */
    public const string CLOSING = 'closing';

    public function target(): int
    {
        return self::TARGET;
    }

    public function drawSize(): int
    {
        return self::DRAW;
    }

    public function reserve(): int
    {
        return self::RESERVE;
    }

    /**
     * T3 for a game's first hand — `3-2`; else the lowest of `1-1` …
     * `6-6`; else `0-0`; else the lowest tile —, T4 for every later one:
     * the seat the hand before named (`next()`), which always names one.
     */
    public function opener(DominoDeal $deal, ?array $right): array
    {
        if ($right !== null && $right[0] !== null) {
            return [$right[0], $right[1]];
        }

        $holder = static function (DominoTile $tile) use ($deal): ?int {
            foreach ($deal->hands as $seat => $tiles) {
                if (in_array($tile, $tiles, true)) {
                    return $seat;
                }
            }

            return null;
        };

        $seat = $holder(DominoTile::of('3-2'));

        if ($seat !== null) {
            return [$seat, RoomOpenerWhy::ThreeTwo];
        }

        foreach (range(1, 6) as $number) {
            $seat = $holder(DominoTile::pair($number, $number));

            if ($seat !== null) {
                return [$seat, RoomOpenerWhy::LowestDouble];
            }
        }

        $seat = $holder(DominoTile::of('0-0'));

        if ($seat !== null) {
            return [$seat, RoomOpenerWhy::BlankDouble];
        }

        $lowest = null;

        foreach ($deal->hands as $seat => $tiles) {
            foreach ($tiles as $tile) {
                // ADR 039 reading 1: the fewest pips, then the smaller larger number — R7's one order.
                if ($lowest === null || Domino101::lower($tile, $lowest[1])) {
                    $lowest = [$seat, $tile];
                }
            }
        }

        return [$lowest[0] ?? throw new LogicException('A deal gives every seat tiles.'), RoomOpenerWhy::LowestTile];
    }

    /**
     * T4: after a hand a seat finished, that seat; after a blocked hand —
     * won or tied — the seat that made its last play (reading 3: never the
     * seat with the fewest pips, which is «101»'s R8 b); after a void hand
     * the seat that played its first tile, a partner who was given the
     * opening too (T4 c, reading 4). Always a seat: «Telefon 365» has no
     * 13 to wait for (reading 2: a void first hand is followed by a later
     * hand).
     */
    public function next(DominoHand $before, bool $anyOpen): array
    {
        $by = $before->by ?? throw new LogicException('A hand that has ended has the seat that ended it.');

        return match ($before->ending) {
            RoomHandEnding::Finished => [$by, RoomOpenerWhy::Finished],
            RoomHandEnding::Blocked, RoomHandEnding::Tied => [$by, RoomOpenerWhy::Blocker],
            RoomHandEnding::Void => [$by, RoomOpenerWhy::Again],
            null => throw new LogicException('A hand that has not ended opens nothing.'),
        };
    }

    /** T3 opens with its tile; T4 and T5 with any tile the opener holds. */
    public function openings(DominoHand $hand): array
    {
        $tiles = $hand->turn === null ? [] : $hand->tiles[$hand->turn];

        if ($hand->why->byRight()) {
            return $tiles;
        }

        $lowest = null;

        foreach ($tiles as $tile) {
            $better = match ($hand->why) {
                RoomOpenerWhy::ThreeTwo => $tile === DominoTile::of('3-2'),
                RoomOpenerWhy::LowestDouble => $tile->isDouble() && $tile->high > 0 && ($lowest === null || $tile->high < $lowest->high),
                RoomOpenerWhy::BlankDouble => $tile === DominoTile::of('0-0'),
                default => $lowest === null || Domino101::lower($tile, $lowest),
            };

            if ($better) {
                $lowest = $tile;
            }
        }

        return $lowest === null ? [] : [$lowest];
    }

    /**
     * T5, as R9 (reading 4): at `pairs` the seat with the right of T4 may
     * give the opening to its partner before it plays — after a void hand
     * too —; the partner cannot give it back, and under T3 nobody gives.
     */
    public function mayGive(DominoHand $hand): bool
    {
        return $hand->table === RoomTable::Pairs
            && $hand->line === []
            && $hand->turn === $hand->entitled
            && $hand->why->byRight()
            && $hand->why !== RoomOpenerWhy::Given;
    }

    /**
     * ADR 039 reading 14: the boneyard is never closed — a seat without a
     * play draws though only a double, or nothing, could still fit (T16).
     */
    public function closed(DominoHand $hand): bool
    {
        return false;
    }

    /**
     * T6, as R5: at `pairs`, when neither opponent of the seat that played
     * the hand's first tile holds a tile with one of its numbers, the hand
     * is void — its first tile's play stands and nothing of it is counted
     * (reading 5).
     */
    public function void(DominoHand $hand): bool
    {
        if (count($hand->line) !== 1 || $hand->first === null) {
            return false;
        }

        return Domino101::unanswered($hand->table, $hand->opener, $hand->line[$hand->first]['tile'], $hand->tiles);
    }

    /** T8: the first double closed on both its sides is the telephone. */
    public function arms(): bool
    {
        return true;
    }

    /**
     * Decision 10: two ends are alike when a tile put at either gives
     * positions the rules cannot tell apart — the two arms while both are
     * empty, two ends that show one number where neither's tile is a
     * double, the two ends of a line of one double. An end whose tile is a
     * double has a mark of its own, and so has an empty arm beside a plain
     * end of the telephone's number.
     */
    public function mark(DominoHand $hand, string $end): int|string
    {
        $tile = DominoRules::atEnd($hand->line, $hand->phone, $hand->arms, $end);
        $number = $hand->ends()[$end] ?? -1;

        return match (true) {
            $tile === null => 'arm',
            count($hand->line) === 1 && $tile->isDouble() => 'one',
            $tile->isDouble() => "double {$number}",
            default => $number,
        };
    }

    /**
     * T13 and T14, from the table and the seat's own tiles alone (readings
     * 9–12). A seat's last tile is never refused (reading 12).
     *
     * T13: no tile goes on a `5-5` that lies at an end while an end other
     * than that `5-5`'s shows 5 — unless the play makes it the telephone
     * (reading 9: before the hand has a telephone a tile on it always does,
     * or finds it the only tile).
     *
     * T14: a tile after which the table is shut — no tile off it but a
     * double has a number open at an end, the empty arms among the ends —
     * is refused unless it scores, when the table was not shut before it
     * (reading 10: the play that shuts it «opens the road»; on a shut table
     * the doubles fall freely, and a double never shuts one). Nothing is
     * refused for tiles the seat cannot see (reading 11).
     */
    public function allows(DominoHand $hand, array $held, DominoTile $tile, string $end): true|string
    {
        if (count($held) <= 1) {
            return true;
        }

        $after = DominoRules::lay($hand->line, $hand->phone, $hand->arms, $tile, $end, true);
        $five = DominoTile::of('5-5');
        $at = DominoRules::atEnd($hand->line, $hand->phone, $hand->arms, $end);

        if ($at === $five) {
            $phoned = $hand->phone === null && $after['phone'] !== null && $after['line'][$after['phone']]['tile'] === $five;

            foreach ($hand->ends() as $other => $number) {
                if (! $phoned && $number === 5 && DominoRules::atEnd($hand->line, $hand->phone, $hand->arms, $other) !== $five) {
                    return self::FIVE;
                }
            }
        }

        if (! $tile->isDouble()
            && ! self::shut($hand->line, $hand->phone, $hand->arms)
            && self::shut($after['line'], $after['phone'], $after['arms'])
            && ! self::scores(DominoRules::sum($after['line'], $after['phone'], $after['arms']))) {
            return self::CLOSING;
        }

        return true;
    }

    /**
     * T12: two or more of the seat's doubles, each at an end of its own
     * that it fits — the end the judge lists for it —, when the ends' sum
     * after all of them scores; never a hand's first play, and a play that
     * empties the hand must score too (reading 8). Each play's doubles in
     * the order of the ends (decision 9); the plays by how many doubles,
     * then by their ends in that order — a double at an end is the double
     * of the end's number, so its ends name a play. ADR 039 is silent on
     * the order of the list itself (decision 10 says only that every set
     * is listed); this is the judge's.
     */
    public function together(DominoHand $hand): array
    {
        if ($hand->turn === null || $hand->line === []) {
            return [];
        }

        $doubles = array_values(array_filter($hand->legal(), static fn (array $play): bool => $play['tile']->isDouble()));

        if (count($doubles) < 2) {
            return [];
        }

        $order = array_flip(DominoTile::ENDS);
        $plays = [];

        foreach (self::choices($doubles) as $choice) {
            usort($choice, static fn (array $a, array $b): int => $order[$a['end']] <=> $order[$b['end']]);
            $line = ['line' => $hand->line, 'phone' => $hand->phone, 'arms' => $hand->arms];

            foreach ($choice as ['tile' => $tile, 'end' => $end]) {
                $line = DominoRules::lay($line['line'], $line['phone'], $line['arms'], $tile, $end, true);
            }

            if (self::scores(DominoRules::sum($line['line'], $line['phone'], $line['arms']))) {
                $plays[] = $choice;
            }
        }

        usort($plays, static fn (array $a, array $b): int => [count($a), array_map(static fn (array $pair): int => $order[$pair['end']], $a)]
            <=> [count($b), array_map(static fn (array $pair): int => $order[$pair['end']], $b)]);

        return $plays;
    }

    /**
     * T10: a play scores the ends' sum after it, when that is a multiple
     * of five above zero. T11: a hand's first tile scores nothing — but
     * `5-5` opening a later hand scores 10, through the 300 line (reading
     * 2: every hand after hand 1; reading 7: no other first tile scores,
     * though its pips be five or ten). A void hand's first tile scores
     * nothing (reading 5). A play of exactly 35 wins the game at once
     * (T26).
     */
    public function points(DominoHand $hand): array
    {
        // ADR 039 reading 10 has the doubles that fall on a shut table «score
        // nothing»; T10 scores every play whose sum is a multiple of five
        // above zero, and a `5-5` or a `0-0` there can make one. T10 is the
        // rule (decision 12: the text of decisions 4–5 decides): the sum decides.
        if ($hand->ending === RoomHandEnding::Void) {
            return ['points' => 0, 'lined' => false, 'wins' => false];
        }

        if (count($hand->line) === 1) {
            return $hand->number > 1 && $hand->line[0]['tile'] === DominoTile::of('5-5')
                ? ['points' => self::OPENING, 'lined' => true, 'wins' => false]
                : ['points' => 0, 'lined' => false, 'wins' => false];
        }

        $points = self::scores($hand->sum()) ? $hand->sum() : 0;

        return ['points' => $points, 'lined' => false, 'wins' => $points === self::KNOCKOUT];
    }

    /** T19, as R16: the sum of the tiles' pips — but `0-0` alone counts 10. */
    public function pips(array $tiles): int
    {
        if (count($tiles) === 1 && $tiles[0]->pips() === 0) {
            return self::LONE_BLANK;
        }

        return array_sum(array_map(static fn (DominoTile $tile): int => $tile->pips(), $tiles));
    }

    /**
     * T20: the finisher's side wins; its bonus is the pips of every seat
     * not of its side, summed and rounded up to five — whether or not its
     * last tile scored. T21: in a blocked hand the one side with the lowest
     * count wins, its bonus the counts of all the others summed and rounded
     * up; the boneyard counts for nobody. T22: a tie for the lowest — any
     * tie, at three and four sides too (reading 16) — wins nobody anything
     * and sends the pips of every seat, rounded up, to the pot (reading
     * 17). Reading 15: the pips are summed first and rounded once, and the
     * counts compared exact. A void hand counts nothing: its tiles and
     * counts stand as facts (reading 5).
     */
    public function count(DominoHand $hand): array
    {
        $table = $hand->table;
        $left = array_map($this->pips(...), $hand->tiles);
        $counts = array_map(
            static fn (int $side): int => array_sum(array_map(static fn (int $seat): int => $left[$seat], $table->seatsOf($side))),
            range(0, $table->sides() - 1),
        );

        $nobody = ['winner' => null, 'tied' => false, 'left' => $left, 'counts' => $counts, 'gain' => 0, 'bank' => 0];

        switch ($hand->ending) {
            case RoomHandEnding::Finished:
                $winner = $table->sideOf($hand->by ?? throw new LogicException('A finished hand has a finisher.'));

                return [...$nobody, 'winner' => $winner, 'gain' => self::rounded(array_sum($counts) - $counts[$winner])];
            case RoomHandEnding::Blocked:
            case RoomHandEnding::Tied:
                $lowest = min($counts);
                $lows = array_keys($counts, $lowest, true);

                if (count($lows) > 1) {
                    return [...$nobody, 'tied' => true, 'bank' => self::rounded(array_sum($left))];
                }

                return [...$nobody, 'winner' => $lows[0], 'gain' => self::rounded(array_sum($counts) - $lowest)];
            default:
                return $nobody;
        }
    }

    public function ledger(int $sides): DominoTally
    {
        return DominoTally::start($sides, self::TARGET, self::LINE, self::KNOCKOUT, self::DOUBLE);
    }

    /**
     * T14: the table is shut when no tile off it but a double has a number
     * that is open at an end — the telephone's empty arms among the ends,
     * at every table (ADR 039 reading 10: a fact of the table alone).
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     */
    public static function shut(array $line, ?int $phone, array $arms): bool
    {
        $ends = DominoRules::ends($line, $phone, $arms);

        if ($ends === []) {
            return false;
        }

        $lying = [];

        foreach ($line as $placed) {
            $lying[$placed['tile']->name()] = true;
        }

        foreach ($arms as $branch) {
            foreach ($branch as $armed) {
                $lying[$armed['tile']->name()] = true;
            }
        }

        foreach (array_unique($ends) as $number) {
            foreach (range(0, 6) as $other) {
                if ($other !== $number && ! isset($lying[DominoTile::pair($number, $other)->name()])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** T10, reading 12: a sum scores when it is a multiple of five above zero. */
    public static function scores(int $sum): bool
    {
        return $sum > 0 && $sum % self::STEP === 0;
    }

    /** T20–T22: rounded up to a multiple of five; a multiple of five stays (reading 15). */
    public static function rounded(int $pips): int
    {
        return intdiv($pips + self::STEP - 1, self::STEP) * self::STEP;
    }

    /**
     * Every choice of two or more of the doubles, each at one of its ends,
     * no end twice.
     *
     * @param  list<Play>  $doubles
     * @return list<list<Laid>>
     */
    private static function choices(array $doubles): array
    {
        $choices = [[]];

        foreach ($doubles as $play) {
            $more = [];

            foreach ($choices as $choice) {
                foreach ($play['ends'] as $end) {
                    if (! in_array($end, array_column($choice, 'end'), true)) {
                        $more[] = [...$choice, ['tile' => $play['tile'], 'end' => $end]];
                    }
                }
            }

            $choices = [...$choices, ...$more];
        }

        return array_values(array_filter($choices, static fn (array $choice): bool => count($choice) >= 2));
    }
}
