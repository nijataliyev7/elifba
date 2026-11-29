<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomHandEnding;
use InvalidArgumentException;
use Random\Randomizer;

/**
 * The computer's play in a hand of domino (docs/architecture.md §12
 * "Domino (Y4–Y6)" → "The computer", "Telefon 365"; ADR 038 decisions
 * 54–56, ADR 039 decisions 20, 42–44). It decides from a `DominoView` —
 * what its seat has seen, with the game's rules — and a random source, and
 * from nothing else: it is given no game, hand or deal, and names none, so
 * that it cannot peek is a property of its types (`RoomsApartTest`). It
 * judges nothing: the play it returns is one of the view's `legal`, the
 * judge's own list, at one of the ends listed for it, or one of the view's
 * `together`; whatever it asks of a table it plays out, it asks the view's
 * rules. It only plays — never «Sən aç» (ADR 038 decision 56).
 *
 * The levels (`RoomComputerLevel`, the computer's own, never the game's
 * difficulty, which is a turn's time):
 *
 * - «Asan» plays one of its plays at random.
 * - «Orta» plays what scores most at once (`DominoVariant::points()` of
 *   the line after it, as the seat sees it); then sheds the most pips; of
 *   the same pips a double first; then the play that leaves open the
 *   numbers it holds most of. Ties go to the options' order: the tiles'
 *   one order, the ends' one order, the plays of several doubles last. In
 *   «101», where no play scores, that is ADR 038 decision 55's order.
 * - «Çətin» deals the tiles it has not seen `deals()` times in ways that
 *   agree with every pass and draw it saw (`DominoUnseen`), plays each of
 *   its plays out to the hand's end in each — every seat then playing as
 *   «Orta» — and takes the play whose hands came out best for its side, as
 *   the rules weigh a hand (`DominoVariant::weigh()`): what its side was
 *   written less what the best other side was, summed. Ties go to «Orta»'s
 *   order.
 *
 * A level is a count, never a time, and every sum is an integer: the same
 * view, level and source give the same play on every machine. The seat's
 * tiles are taken in the tiles' one order, never the order it got them in,
 * so ties fall the same way in every view that differs only in that.
 *
 * @phpstan-import-type Placed from DominoRules
 * @phpstan-import-type Arms from DominoRules
 * @phpstan-import-type Play from DominoRules
 * @phpstan-import-type Laid from DominoVariant
 * @phpstan-import-type Count from DominoVariant
 * @phpstan-import-type Scoring from DominoVariant
 *
 * @phpstan-type Option array{tile: DominoTile, end: string|null}
 */
final class DominoEngine
{
    /** «Orta»'s order: the points at once first, then the pips, then a double, then the numbers kept open. */
    private const int POINTS = 65_536;

    private const int PIPS = 1024;

    private const int DOUBLE = 512;

    /**
     * The play the computer makes: a tile of the view's `legal` and one of
     * the ends listed for it — null only for a hand's first tile —, or one
     * of the view's `together`, its doubles at their ends in the order of
     * the ends.
     *
     * @return Option|list<Laid>
     */
    public static function choose(DominoView $view, RoomComputerLevel $level, Randomizer $random): array
    {
        $view = self::sorted($view);
        $options = self::options($view->legal, $view->together);

        if ($options === []) {
            throw new InvalidArgumentException('The seat has no play.');
        }

        if (count($options) === 1) {
            return self::shaped($options[0]);
        }

        $index = match ($level) {
            RoomComputerLevel::Easy => $random->getInt(0, count($options) - 1),
            RoomComputerLevel::Medium => self::ranked($view->rules, $options, $view->tiles, $view->line, $view->phone, $view->arms, $view->hand)[0],
            RoomComputerLevel::Hard => self::lookAhead($view, $options, $level->deals($view->rules->computer()), $random),
        };

        return self::shaped($options[$index]);
    }

    /**
     * A play's tiles at their ends as a `path` stores them (ADR 039
     * decision 9): `[tile]`, `[tile, end]`, or the pairs one after another.
     *
     * @param  Option|list<Laid>  $choice
     * @return list<string>
     */
    public static function path(array $choice): array
    {
        $pairs = self::single($choice) ? [$choice] : $choice;
        $path = [];

        foreach ($pairs as $pair) {
            $path[] = $pair['tile']->name();

            if ($pair['end'] !== null) {
                $path[] = $pair['end'];
            }
        }

        return $path;
    }

    /**
     * Whether a choice is one tile — `{tile, end}`, keyed by name — and not
     * the list of a play of several doubles.
     *
     * @param  Option|list<Laid>  $choice
     *
     * @phpstan-assert-if-true Option $choice
     *
     * @phpstan-assert-if-false list<Laid> $choice
     */
    private static function single(array $choice): bool
    {
        return ! array_is_list($choice);
    }

    /**
     * The view with the seat's tiles and its plays in the tiles' one order
     * (`DominoTile::all()`): the order it got them in tells nothing of the
     * hand, so a view that differs only in it gets the same play.
     */
    private static function sorted(DominoView $view): DominoView
    {
        $rank = array_flip(array_keys(DominoTile::all()));
        $tiles = $view->tiles;
        $legal = $view->legal;
        usort($tiles, static fn (DominoTile $a, DominoTile $b): int => $rank[$a->name()] <=> $rank[$b->name()]);
        usort($legal, static fn (array $a, array $b): int => $rank[$a['tile']->name()] <=> $rank[$b['tile']->name()]);

        return new DominoView(
            seat: $view->seat,
            table: $view->table,
            hand: $view->hand,
            opener: $view->opener,
            why: $view->why,
            turn: $view->turn,
            tiles: $tiles,
            line: $view->line,
            ends: $view->ends,
            held: $view->held,
            boneyard: $view->boneyard,
            drawable: $view->drawable,
            closed: $view->closed,
            events: $view->events,
            legal: $legal,
            sides: $view->sides,
            bank: $view->bank,
            phone: $view->phone,
            arms: $view->arms,
            sum: $view->sum,
            together: $view->together,
            rules: $view->rules,
        );
    }

    /**
     * «Çətin»: each play played out in `$deals` deals of the unseen tiles.
     *
     * @param  list<list<Option>>  $options
     */
    private static function lookAhead(DominoView $view, array $options, int $deals, Randomizer $random): int
    {
        $sums = array_fill(0, count($options), 0);

        if ($deals > 0) {
            $unseen = DominoUnseen::of($view);

            for ($deal = 0; $deal < $deals; $deal++) {
                ['hands' => $hands, 'boneyard' => $boneyard] = $unseen->deal($random);

                foreach ($options as $index => $option) {
                    $sums[$index] += self::playOut($view, $hands, $boneyard, $option);
                }
            }
        }

        $best = null;

        foreach (self::ranked($view->rules, $options, $view->tiles, $view->line, $view->phone, $view->arms, $view->hand) as $index) {
            if ($best === null || $sums[$index] > $sums[$best]) {
                $best = $index;
            }
        }

        return $best ?? 0;
    }

    /**
     * A hand played out from the seat's play to its end, every seat then
     * playing as «Orta», asking the view's rules everything: what the
     * rules weigh it to have given the seat's side, less the best other
     * side's.
     *
     * @param  list<list<DominoTile>>  $hands
     * @param  list<DominoTile>  $boneyard
     * @param  list<Option>  $pairs
     */
    private static function playOut(DominoView $view, array $hands, array $boneyard, array $pairs): int
    {
        $rules = $view->rules;
        $table = $view->table;
        $seat = $view->seat;
        $line = $view->line;
        $phone = $view->phone;
        $arms = $view->arms;
        $phones = $rules->arms();
        /** @var list<Scoring> $plays */
        $plays = [];

        while (true) {
            $opening = $line === [];
            $laid = array_column($pairs, 'tile');
            $hands[$seat] = array_values(array_filter($hands[$seat], static fn (DominoTile $held): bool => ! in_array($held, $laid, true)));

            foreach ($pairs as ['tile' => $tile, 'end' => $end]) {
                ['line' => $line, 'phone' => $phone, 'arms' => $arms] = DominoRules::lay($line, $phone, $arms, $tile, $end, $phones);
            }

            // R5, T6: a first tile nobody of the other side can answer.
            $void = $opening && $hands[$seat] !== [] && $rules->void($table, $seat, $pairs[0]['tile'], $hands);
            $score = $rules->points($line, $phone, $arms, $view->hand, $void);

            if ($score['points'] > 0) {
                $plays[] = ['side' => $table->sideOf($seat), 'points' => $score['points'], 'lined' => $score['lined']];
            }

            if ($void) {
                return self::worth($view, $plays, RoomHandEnding::Void, $rules->count($table, RoomHandEnding::Void, $seat, $hands));
            }

            // T26: a play of 35 stops its hand (ADR 039 decision 28).
            if ($score['wins']) {
                return self::worth($view, $plays, null, null);
            }

            if ($hands[$seat] === []) {
                return self::worth($view, $plays, RoomHandEnding::Finished, $rules->count($table, RoomHandEnding::Finished, $seat, $hands));
            }

            $ends = DominoRules::ends($line, $phone, $arms);
            $marks = $rules->marks($line, $phone, $arms);
            // The last seat asked is the one to move: its plays are kept, not asked again.
            $asked = null;
            $follow = DominoRules::follow(
                $hands,
                $boneyard,
                $ends,
                $rules->closed($table, $line, $phone, $arms),
                $seat,
                $rules->drawSize(),
                $rules->reserve(),
                static function (array $held) use ($rules, $line, $phone, $arms, $ends, $marks, &$asked): bool {
                    $asked = ['held' => $held, 'plays' => self::singles($rules, $held, $line, $phone, $arms, $ends, $marks)];

                    return $asked['plays'] !== [];
                },
            );
            $hands = $follow['tiles'];
            $boneyard = $follow['boneyard'];

            if ($follow['turn'] === null) {
                $count = $rules->count($table, RoomHandEnding::Blocked, $seat, $hands);

                return self::worth($view, $plays, $count['tied'] ? RoomHandEnding::Tied : RoomHandEnding::Blocked, $count);
            }

            $seat = $follow['turn'];
            $singles = $asked !== null && $asked['held'] === $hands[$seat] ? $asked['plays'] : self::singles($rules, $hands[$seat], $line, $phone, $arms, $ends, $marks);
            $moves = self::options($singles, $rules->together($line, $phone, $arms, $singles));
            $pairs = $moves[self::ranked($rules, $moves, $hands[$seat], $line, $phone, $arms, $view->hand)[0]];
        }
    }

    /**
     * A hand's end as the side sees it, by the rules' weighing: what its
     * side was written less what the best other side was.
     *
     * @param  list<Scoring>  $plays
     * @param  Count|null  $count
     */
    private static function worth(DominoView $view, array $plays, ?RoomHandEnding $ending, ?array $count): int
    {
        $gains = $view->rules->weigh($view->sides, $view->bank, $plays, $ending, $count);
        $side = $view->side();
        $others = array_values(array_diff_key($gains, [$side => true]));

        return ($gains[$side] ?? 0) - ($others === [] ? 0 : max($others));
    }

    /**
     * The plays of one tile a seat holding `$held` may make on this line,
     * as the judge lists them: each tile that fits at each end listed for
     * it that the rules allow.
     *
     * @param  list<DominoTile>  $held
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @param  array<string, int>  $ends
     * @param  array<string, int|string>  $marks
     * @return list<Play>
     */
    private static function singles(DominoVariant $rules, array $held, array $line, ?int $phone, array $arms, array $ends, array $marks): array
    {
        $plays = [];

        foreach (DominoRules::plays($held, $ends, [], $marks) as $play) {
            $allowed = array_values(array_filter($play['ends'], static fn (string $end): bool => $rules->allows($line, $phone, $arms, count($held), $play['tile'], $end) === true));

            if ($allowed !== []) {
                $plays[] = ['tile' => $play['tile'], 'ends' => $allowed];
            }
        }

        return $plays;
    }

    /**
     * Every play as its tiles at their ends: each tile of `$legal` at each
     * end listed for it, in the judge's order — the end null for a hand's
     * first tile —, then the plays of several doubles.
     *
     * @param  list<array{tile: DominoTile, ends: list<string>}>  $legal
     * @param  list<list<Laid>>  $together
     * @return list<list<Option>>
     */
    private static function options(array $legal, array $together): array
    {
        $options = [];

        foreach ($legal as $play) {
            if ($play['ends'] === []) {
                $options[] = [['tile' => $play['tile'], 'end' => null]];
            }

            foreach ($play['ends'] as $end) {
                $options[] = [['tile' => $play['tile'], 'end' => $end]];
            }
        }

        foreach ($together as $doubles) {
            $options[] = $doubles;
        }

        return $options;
    }

    /**
     * The options' indexes in «Orta»'s order: the most points at once
     * first, then the most pips shed, then a double, then the most of its
     * own tiles left that have a number open after the play (an end
     * counted once for each end that shows it); ties in the order given.
     *
     * @param  list<list<Option>>  $options
     * @param  list<DominoTile>  $tiles  the seat's tiles before the play
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @return list<int>
     */
    private static function ranked(DominoVariant $rules, array $options, array $tiles, array $line, ?int $phone, array $arms, int $hand): array
    {
        $phones = $rules->arms();
        $scores = [];

        foreach ($options as $index => $pairs) {
            $after = ['line' => $line, 'phone' => $phone, 'arms' => $arms];
            $laid = array_column($pairs, 'tile');
            $pips = 0;

            foreach ($pairs as ['tile' => $tile, 'end' => $end]) {
                $after = DominoRules::lay($after['line'], $after['phone'], $after['arms'], $tile, $end, $phones);
                $pips += $tile->pips();
            }

            $kept = 0;

            foreach (DominoRules::ends($after['line'], $after['phone'], $after['arms']) as $number) {
                foreach ($tiles as $held) {
                    if (! in_array($held, $laid, true) && $held->has($number)) {
                        $kept++;
                    }
                }
            }

            $points = $rules->points($after['line'], $after['phone'], $after['arms'], $hand, false)['points'];
            $scores[$index] = $points * self::POINTS + $pips * self::PIPS + ($pairs[0]['tile']->isDouble() ? self::DOUBLE : 0) + $kept;
        }

        $order = array_keys($options);
        usort($order, static fn (int $a, int $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);

        return $order;
    }

    /**
     * A play as `choose()` returns it: one tile as `{tile, end}`, several
     * as their list.
     *
     * @param  list<Option>  $pairs
     * @return Option|list<Laid>
     */
    private static function shaped(array $pairs): array
    {
        if (count($pairs) === 1) {
            return $pairs[0];
        }

        return array_map(static fn (array $pair): array => ['tile' => $pair['tile'], 'end' => $pair['end'] ?? throw new InvalidArgumentException('Doubles together lie at ends.')], $pairs);
    }
}
