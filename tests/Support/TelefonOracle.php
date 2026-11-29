<?php

namespace Tests\Support;

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\Domino\DominoTally;
use App\Domain\Rooms\Support\Domino\DominoTile;
use InvalidArgumentException;
use RuntimeException;

/**
 * The «Telefon 365» oracle's fixtures under `tests/Fixtures/rooms/domino365/`
 * (ADR 039 decision 25; their format is `scripts/domino-oracle/README-365.md`'s)
 * read into the judge's terms, and the judge's answers written back in the
 * fixtures' shapes. A fixture's act is read by the replay's own reading of a
 * stored `path` (`DominoGame::played()`); a knockout is the account's — the
 * play after which `DominoTally` has a winner (T26) —, so a hand walked on
 * its own is told it by folding its plays' points. `Telefon` beside it is the
 * judge's own, written apart from these files.
 */
final class TelefonOracle
{
    /**
     * A fixture of the oracle's (`hands`, `account`, `games`) or written by
     * hand (`cases`, `study`).
     *
     * @return array<string, mixed>
     */
    public static function fixture(string $name): array
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__)."/Fixtures/rooms/domino365/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : throw new RuntimeException("{$name}.json is no object.");
    }

    /**
     * A hand as a fixture opens it: a game's first hand (`first`, T3) is
     * hand 1, any other a later hand — hand 2 unless the fixture numbers it —
     * opened by the seat its `right` names (T4).
     *
     * @param  array<string, mixed>  $entry
     */
    public static function opened(array $entry, ?int $number = null): DominoHand
    {
        $table = RoomTable::from($entry['table']);
        $first = (bool) ($entry['first'] ?? false);

        return DominoHand::open(
            new Domino365,
            Domino::dealOf($table, $entry['deal']),
            $number ?? ($first ? 1 : 2),
            $first ? null : Domino::rightOf($entry['right'] ?? throw new InvalidArgumentException('A later hand is told its right.')),
            0,
        );
    }

    /**
     * A fixture's act on a hand — `["play", …path]` (decision 9) or
     * `["yield"]` — at `$atMs`, as the replay takes a stored one; null when
     * the judge does not take it.
     *
     * @param  list<string>  $act
     */
    public static function act(DominoHand $hand, array $act, int $atMs): ?DominoHand
    {
        return match ($act[0]) {
            'play' => DominoGame::played($hand, DominoAct::play(0, array_slice($act, 1), $atMs)),
            'yield' => $hand->give($atMs),
            default => throw new InvalidArgumentException("No act {$act[0]}."),
        };
    }

    /**
     * A play's tiles at their ends as a `path` (decision 9).
     *
     * @param  list<array{tile: DominoTile, end: string|null}>  $pairs
     * @return list<string>
     */
    public static function path(array $pairs): array
    {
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
     * A list compared as a set: each entry in JSON's canonical order,
     * sorted, so an order that is only the oracle's choice compares equal.
     *
     * @param  list<mixed>  $entries
     * @return list<mixed>
     */
    public static function set(array $entries): array
    {
        $entries = array_map(Domino::canon(...), $entries);
        usort($entries, static fn (mixed $a, mixed $b): int => json_encode($a) <=> json_encode($b));

        return $entries;
    }

    /**
     * The plays of one tile of the seat to move as a set: `[[tile, [ends]], …]`.
     *
     * @return list<mixed>
     */
    public static function legal(DominoHand $hand): array
    {
        return self::set(array_map(static fn (array $play): array => [$play['tile']->name(), $play['ends']], $hand->legal()));
    }

    /**
     * The plays of several doubles of the seat to move as a set of paths.
     *
     * @return list<mixed>
     */
    public static function together(DominoHand $hand): array
    {
        return self::set(array_map(self::path(...), $hand->together()));
    }

    /**
     * The ends the seat to move's tiles fit and may not go to, as a set of
     * `[tile, end, why]`.
     *
     * @return list<mixed>
     */
    public static function barred(DominoHand $hand): array
    {
        return self::set(array_map(static fn (array $bar): array => [$bar['tile']->name(), $bar['end'], $bar['why']], $hand->barred()));
    }

    /**
     * The line as the fixtures write it: the row `[[tile, left, right], …]`,
     * the telephone's index, its arms `{up, down}` of `[tile, near, far]`,
     * the ends `[[end, number, counts], …]` in their order and their sum.
     *
     * @return array{row: list<array{0: string, 1: int, 2: int}>, phone: int|null, arms: array{up: list<array{0: string, 1: int, 2: int}>, down: list<array{0: string, 1: int, 2: int}>}, ends: list<array{0: string, 1: int, 2: int}>, sum: int}
     */
    public static function line(DominoHand $hand): array
    {
        $arm = static fn (string $name): array => array_map(static fn (array $armed): array => [$armed['tile']->name(), $armed['near'], $armed['far']], $hand->arms[$name] ?? []);
        $counts = $hand->counts();
        $ends = [];

        foreach ($hand->ends() as $end => $number) {
            $ends[] = [$end, $number, $counts[$end]];
        }

        return [
            'row' => Domino::lineOf($hand),
            'phone' => $hand->phone,
            'arms' => ['up' => $arm(DominoTile::UP), 'down' => $arm(DominoTile::DOWN)],
            'ends' => $ends,
            'sum' => $hand->sum(),
        ];
    }

    /** Whether the table is shut (T14). */
    public static function shut(DominoHand $hand): bool
    {
        return Domino365::shut($hand->line, $hand->phone, $hand->arms);
    }

    /**
     * Whether the latest play won the game at once (T26): the account the
     * hand's plays were folded into has a winner.
     */
    public static function knocked(DominoHand $hand): bool
    {
        $laid = $hand->laid;

        if ($laid === null || $hand->last === null) {
            return false;
        }

        [$tally] = (new Domino365)->ledger($hand->table->sides())->scored($hand->table->sideOf($hand->last['seat']), $laid['points'], $laid['lined']);

        return $tally->winner() !== null;
    }

    /**
     * Each side's points from the hand's plays, as the fixtures write them.
     *
     * @return list<array{side: int, points: int}>
     */
    public static function scored(DominoHand $hand): array
    {
        return array_map(static fn (int $side): array => ['side' => $side, 'points' => $hand->scored[$side]], array_keys($hand->scored));
    }

    /**
     * A hand's end as the fixtures write it: how it ended, by whom, the
     * winning side, every seat's tiles left and their pips (T19), each
     * side's count, the bonus and the pot (T20–T22), each side's points of
     * the hand's plays and who opens the next hand (T4) — or, for a hand
     * that stopped at a play that won the game, `knockout` with who made
     * it, its side and the points (reading 19, decision 28); null while
     * the hand goes on. A hand that has an ending says it, so a hand
     * counted after a knockout reads as counted.
     *
     * @return array<string, mixed>|null
     */
    public static function endOf(DominoHand $hand): ?array
    {
        if ($hand->ending === null || $hand->count === null) {
            if (! self::knocked($hand)) {
                return null;
            }

            $by = $hand->last['seat'] ?? throw new RuntimeException('A knockout is a play.');

            return ['ending' => 'knockout', 'by' => $by, 'winner' => $hand->table->sideOf($by), 'scored' => self::scored($hand)];
        }

        [$seat, $why] = (new Domino365)->next($hand, true);

        return [
            'ending' => $hand->ending->value,
            'by' => $hand->by,
            'winner' => $hand->count['winner'],
            'left' => array_map(
                static fn (int $seat): array => ['seat' => $seat, 'tiles' => DominoTile::names($hand->tiles[$seat]), 'pips' => $hand->count['left'][$seat]],
                array_keys($hand->tiles),
            ),
            'counts' => array_map(
                static fn (int $side): array => ['side' => $side, 'pips' => $hand->count['counts'][$side]],
                array_keys($hand->count['counts']),
            ),
            'gain' => $hand->count['gain'],
            'pot' => $hand->count['bank'],
            'scored' => self::scored($hand),
            'next' => $seat === null ? null : ['seat' => $seat, 'why' => $why->value],
        ];
    }

    /**
     * Everything a fixture may name of a hand after some acts: who is to
     * move — nobody once it is over or a play won the game (T26) —, its plays of
     * one tile and of several doubles and its barred ends as sets, whether
     * it may give, who opens and why, what followed the latest act by
     * itself, that act's points and whether the 300 line holds them, the
     * line, the boneyard, whether the table is shut, every seat's tiles and
     * the end.
     *
     * @return array<string, mixed>
     */
    public static function checked(DominoHand $hand): array
    {
        return [
            'turn' => $hand->turn,
            'legal' => self::legal($hand),
            'together' => self::together($hand),
            'barred' => self::barred($hand),
            'may_yield' => $hand->mayGive(),
            'opener' => ['seat' => $hand->opener, 'why' => $hand->why->value],
            'then' => Domino::thenOf($hand),
            'points' => $hand->laid['points'] ?? 0,
            'held' => $hand->laid['lined'] ?? false,
            ...self::line($hand),
            'boneyard' => count($hand->boneyard),
            'shut' => self::shut($hand),
            'hands' => array_map(DominoTile::names(...), $hand->tiles),
            'end' => self::endOf($hand),
        ];
    }

    /**
     * Walk a hand of `hands.json` turn by turn: before each act the seat to
     * move, its plays, its barred ends and whether it may give; after it
     * what followed by itself, its points, the line, the boneyard and
     * whether the table is shut. Each step is the fixture's turn beside the
     * judge's answer in the same keys; a step whose act the judge does not
     * take ends the walk with `taken: false`.
     *
     * @param  array<string, mixed>  $entry
     * @return array{hand: DominoHand, steps: list<array{turn: int, expected: array<string, mixed>, actual: array<string, mixed>}>}
     */
    public static function walk(array $entry): array
    {
        $hand = self::opened($entry);
        $steps = [];
        $after = ['then', 'points', 'held', 'row', 'phone', 'arms', 'ends', 'sum', 'boneyard', 'shut'];

        foreach ($entry['turns'] as $index => $turn) {
            $before = self::checked($hand);
            $expected = [
                'seat' => $turn['seat'],
                'legal' => self::set($turn['legal']),
                'together' => self::set($turn['together']),
                'barred' => self::set($turn['barred']),
                'may_yield' => $turn['may_yield'],
                'taken' => true,
                ...array_intersect_key($turn, array_flip($after)),
            ];
            $next = self::act($hand, $turn['act'], $index + 1);
            $actual = [
                'seat' => $before['turn'],
                'legal' => $before['legal'],
                'together' => $before['together'],
                'barred' => $before['barred'],
                'may_yield' => $before['may_yield'],
                'taken' => $next !== null,
            ];

            if ($next !== null) {
                $actual += array_intersect_key(self::checked($next), array_flip($after));
            }

            $steps[] = ['turn' => $index + 1, 'expected' => $expected, 'actual' => $actual];

            if ($next === null) {
                break;
            }

            $hand = $next;
        }

        return ['hand' => $hand, 'steps' => $steps];
    }

    /**
     * An account event of the fixtures folded into the account: a play's
     * points (`scored`, T23, T24) or a hand's result (`hand`, T20–T22,
     * T25, T27); with what the play wrote and what the 300 line kept of it.
     *
     * @param  array<string, mixed>  $event
     * @return array{0: DominoTally, 1: array{written: int, kept: int}|null}
     */
    public static function fold(DominoTally $tally, array $event): array
    {
        if (isset($event['scored'])) {
            ['side' => $side, 'points' => $points, 'held' => $held] = $event['scored'];
            [$tally, $written] = $tally->scored($side, $points, $held);

            return [$tally, ['written' => $written, 'kept' => $points - $written]];
        }

        $result = $event['hand'];
        $ending = RoomHandEnding::from($result['ending']);

        return [$tally->after($ending, $result['winner'], $ending === RoomHandEnding::Tied ? $result['pot'] : $result['gain']), null];
    }

    /**
     * The account in the fixtures' shape: every side's balance and whether
     * it stands at the 300 line, the pot, the lines the last hand wrote —
     * with what the line kept of the winner's bonus and pot as `capped`
     * after them (`DominoTally::$capped`, decision 18's order) —, whether
     * the game is over, its winner, a double win and how it ended:
     * `knockout` when a play won it, `target` when a hand did.
     *
     * @param  int|null  $winner  the side that won the last hand, whose the capped points were
     * @return array<string, mixed>
     */
    public static function account(DominoTally $tally, ?int $winner, ?string $ending): array
    {
        $lines = array_map(
            static fn (array $line): array => ['side' => $line['side'], 'line' => $line['line']->value, 'points' => $line['points']],
            $tally->lines,
        );

        if ($tally->capped > 0) {
            $lines[] = ['side' => $winner, 'line' => 'capped', 'points' => $tally->capped];
        }

        return [
            'sides' => array_map(static fn (array $side): array => ['balance' => $side['balance'], 'lined' => $side['lined']], $tally->sides),
            'bank' => $tally->bank,
            'lines' => $lines,
            'over' => $tally->winner() !== null,
            'winner' => $tally->winner(),
            'double' => $tally->dry(),
            'ending' => $tally->winner() === null ? null : $ending,
        ];
    }

    /**
     * A source of deals for a game of `games.json`: each hand's tries — a
     * deal T2 throws for each the oracle threw, then its deal.
     *
     * @param  array<string, mixed>  $game
     * @return array<int, list<DominoDeal>>
     */
    public static function tries(array $game): array
    {
        $table = RoomTable::from($game['table']);
        $tries = [];

        foreach ($game['hands'] as $hand) {
            $tries[$hand['hand']] = [
                ...array_fill(0, count($hand['thrown']), self::thrown($table)),
                Domino::dealOf($table, $hand['deal']),
            ];
        }

        return $tries;
    }

    /** A deal at a table that T2 throws away: seat 0 holds five doubles. */
    public static function thrown(RoomTable $table): DominoDeal
    {
        $first = ['0-0', '1-1', '2-2', '3-3', '4-4', '1-0', '2-1'];
        $rest = array_values(array_diff(array_keys(DominoTile::all()), $first));
        $hands = [$first];

        foreach (range(1, $table->seats() - 1) as $seat) {
            $hands[] = array_slice($rest, ($seat - 1) * RoomTable::HAND, RoomTable::HAND);
        }

        return DominoDeal::set($table, $hands, array_slice($rest, ($table->seats() - 1) * RoomTable::HAND));
    }

    /**
     * An account at the balances a study game's frames begin with: each
     * side brought there by a won hand's bonus — no play of 35, which would
     * end the game.
     *
     * @param  list<int>  $balances
     */
    public static function from(array $balances): DominoTally
    {
        $tally = (new Domino365)->ledger(count($balances));

        foreach ($balances as $side => $balance) {
            if ($balance > 0) {
                $tally = $tally->after(RoomHandEnding::Finished, $side, $balance);
            }
        }

        return $tally;
    }
}
