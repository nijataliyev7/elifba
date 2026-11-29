<?php

namespace Tests\Support;

use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAccount;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\Domino\DominoTally;
use App\Domain\Rooms\Support\Domino\DominoTile;
use Closure;
use InvalidArgumentException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use RuntimeException;

/**
 * «Telefon 365» in tests (ADR 039): hands opened from deals set by hand
 * (`Domino::deal()`), played from short lines — `3-2`, `6-3 left`, several
 * doubles as `6-6 left + 4-4 right`, `give` for «Sən aç» —, the table read
 * back in short lines, and games replayed or played out by the judge
 * itself. Written from ADR 039 and ADR 038 alone: it reads no fixture of
 * the oracle's.
 */
final class Telefon
{
    /** @var list<string> the six plays of the app's tutorial hand (ADR 039 decision 6, `tut`) */
    public const array TUT = ['3-2', '4-2 right', '3-3 left', '6-3 left', '6-6 left + 4-4 right', '4-3 right'];

    /** Two seats, the deal of the tutorial's hand: seat 0 holds `3-2` and opens a game's first hand with it. */
    public static function tut(): DominoDeal
    {
        return Domino::deal(RoomTable::Two, [
            ['3-2', '3-3', '6-6', '4-4', '1-0', '5-1', '6-1'],
            ['4-2', '6-3', '4-3', '5-0', '2-0', '6-0', '5-2'],
        ]);
    }

    /**
     * Three seats (a game the judge played): seat 1 opens the first hand
     * with `3-2`, and its `4-4` at the sixteenth play brings the ends to
     * 12 + 8 + 10 + 5 = 35 (`Domino365RulesTest`).
     */
    public static function knockout(): DominoDeal
    {
        return Domino::deal(RoomTable::Three, [
            ['6-0', '5-0', '5-5', '0-0', '3-1', '4-2', '5-4'],
            ['2-1', '4-3', '6-2', '3-2', '2-2', '4-4', '6-6'],
            ['4-0', '5-3', '5-2', '5-1', '1-1', '6-5', '6-4'],
        ], ['4-1', '3-3', '2-0', '6-3', '6-1', '3-0', '1-0']);
    }

    /** @var list<string> the knockout's sixteen plays, the last scoring 35 */
    public const array KNOCKOUT = ['3-2', '5-3 left', '5-0 left', '2-2 right', '5-2 right', '0-0 left', '2-1 up', '1-1 up', '5-4 right', '6-2 down', '6-5 down', '6-0 left', '6-6 left', '5-1 up', '5-5 up', '4-4 right'];

    /**
     * Each side's balance.
     *
     * @return list<int>
     */
    public static function balances(DominoAccount $account): array
    {
        return array_map(static fn (array $side): int => (int) $side['balance'], $account->sides);
    }

    /** A game's first hand dealt so, opened by T3. */
    public static function first(DominoDeal $deal): DominoHand
    {
        return DominoHand::open(new Domino365, $deal, 1, null, 0);
    }

    /** A later hand dealt so, opened by `$seat` with any tile (T4: it finished the hand before). */
    public static function later(DominoDeal $deal, int $seat = 0, int $number = 2): DominoHand
    {
        return DominoHand::open(new Domino365, $deal, $number, [$seat, RoomOpenerWhy::Finished], 0);
    }

    /**
     * A hand with plays made in turn, each `tile`, `tile end`, several
     * doubles `tile end + tile end`, or `give`; every one must be taken.
     */
    public static function play(DominoHand $hand, string ...$plays): DominoHand
    {
        foreach ($plays as $index => $play) {
            $next = $play === 'give' ? $hand->give($index + 1) : $hand->lay(self::pairs($play), $index + 1, false);

            if ($next === null) {
                throw new InvalidArgumentException("Not taken: {$play} (play ".($index + 1).').');
            }

            $hand = $next;
        }

        return $hand;
    }

    /** Whether the judge takes a play of the seat to move, as `play()` writes it. */
    public static function takes(DominoHand $hand, string $play): bool
    {
        return $hand->lay(self::pairs($play), 99, false) !== null;
    }

    /**
     * A play's line as tiles at their ends.
     *
     * @return list<array{tile: DominoTile, end: string|null}>
     */
    public static function pairs(string $play): array
    {
        return array_map(static function (string $part): array {
            $words = explode(' ', trim($part));

            return ['tile' => DominoTile::of($words[0]), 'end' => $words[1] ?? null];
        }, explode('+', $play));
    }

    /**
     * The plays of one tile a hand allows, as `tile` or `tile end` lines.
     *
     * @return list<string>
     */
    public static function legal(DominoHand $hand): array
    {
        return Domino::legal($hand);
    }

    /**
     * The plays of several doubles a hand allows, as `tile end + tile end` lines.
     *
     * @return list<string>
     */
    public static function together(DominoHand $hand): array
    {
        return array_map(
            static fn (array $play): string => implode(' + ', array_map(static fn (array $pair): string => "{$pair['tile']->name()} {$pair['end']}", $play)),
            $hand->together(),
        );
    }

    /**
     * The ends a hand's tiles fit and may not go to, as `tile end why` lines.
     *
     * @return list<string>
     */
    public static function barred(DominoHand $hand): array
    {
        return array_map(static fn (array $bar): string => "{$bar['tile']->name()} {$bar['end']} {$bar['why']}", $hand->barred());
    }

    /**
     * The table: the row as its tiles lie (`left|right`), the telephone's
     * index, each arm from it outwards (`near|far`), and each end as
     * `number:counts`.
     *
     * @return array{row: list<string>, phone: int|null, arms: array<string, list<string>>, ends: array<string, string>, sum: int}
     */
    public static function table(DominoHand $hand): array
    {
        $counts = $hand->counts();
        $ends = [];

        foreach ($hand->ends() as $end => $number) {
            $ends[$end] = "{$number}:{$counts[$end]}";
        }

        return [
            'row' => Domino::line($hand),
            'phone' => $hand->phone,
            'arms' => array_map(static fn (array $arm): array => array_map(static fn (array $armed): string => "{$armed['near']}|{$armed['far']}", $arm), $hand->arms),
            'ends' => $ends,
            'sum' => $hand->sum(),
        ];
    }

    /**
     * The acts of plays at a ply each, `$secondsApart` seconds after
     * `$fromMs` and each other, as `play()` writes them.
     *
     * @param  list<string>  $plays
     * @return list<DominoAct>
     */
    public static function acts(array $plays, int $fromPly, int $fromMs, int $secondsApart = 1): array
    {
        $acts = [];

        foreach ($plays as $index => $play) {
            $at = $fromMs + ($index + 1) * $secondsApart * 1000;
            $acts[] = $play === 'give' ? DominoAct::yield($fromPly + $index, $at) : DominoAct::play($fromPly + $index, self::path($play), $at);
        }

        return $acts;
    }

    /**
     * A game of «Telefon 365» at the test's clock.
     *
     * @param  Closure(int, int): DominoDeal  $deals
     * @param  list<DominoAct>  $acts
     * @return DominoGame<DominoTally>
     */
    public static function game(RoomTable $table, Closure $deals, array $acts, int $nowMs): DominoGame
    {
        return DominoGame::replay(
            new Domino365,
            $table,
            $deals,
            array_fill(0, $table->seats(), RoomSeatStanding::Playing),
            Domino::STARTS,
            Domino::TURN,
            Domino::REVEAL,
            Domino::AWAY_AFTER,
            null,
            $acts,
            $nowMs,
        );
    }

    /**
     * A game played out by the judge itself from a seed's deals: each turn
     * one of the plays the judge lists — one tile or several doubles —
     * picked by a seeded source, a second apart within a hand and the next
     * hand at its opening, until the game is over or `$maxPlies` turns were
     * played. A hand is played on its own hand object and the game
     * replayed once a hand, so the replay is folded a few times, not once
     * a turn. `$watch` sees every hand before each of its plays and after
     * the play, with the play.
     *
     * @param  (Closure(DominoHand, DominoHand, string): void)|null  $watch
     * @return array{0: DominoGame<DominoTally>, 1: list<DominoAct>}
     */
    public static function playOut(RoomTable $table, int $seed, int $maxPlies = 1500, ?Closure $watch = null): array
    {
        $deals = DominoDeal::source($table, $seed);
        $random = new Randomizer(new Xoshiro256StarStar($seed));
        $acts = [];
        $at = Domino::STARTS;
        $game = self::game($table, $deals, $acts, $at);

        while ($game->overMs === null && count($acts) < $maxPlies) {
            $hand = $game->hand() ?? throw new RuntimeException('A game past its countdown has a hand.');

            if ($hand->over()) {
                $at = $game->untilMs() ?? throw new RuntimeException('A hand that is over has a next.');
                $game = self::game($table, $deals, $acts, $at);

                continue;
            }

            while (! $hand->over() && count($acts) < $maxPlies) {
                $options = [...self::legal($hand), ...self::together($hand)];

                if ($options === []) {
                    throw new RuntimeException('A hand in play with no legal play.');
                }

                $play = $options[$random->getInt(0, count($options) - 1)];
                $next = $hand->lay(self::pairs($play), 0, false) ?? throw new RuntimeException("The judge refused its own play {$play}.");
                $at += 1000;
                $acts[] = DominoAct::play(count($acts), self::path($play), $at);

                if ($watch !== null) {
                    $watch($hand, $next, $play);
                }

                $hand = $next;

                if (($next->laid['points'] ?? 0) === Domino365::KNOCKOUT) {
                    break;
                }
            }

            $game = self::game($table, $deals, $acts, $at);
        }

        return [$game, $acts];
    }

    /**
     * A play's `path` as stored (ADR 039 decision 9): `[tile]`, `[tile,
     * end]`, or the pairs of several doubles one after another.
     *
     * @return list<string>
     */
    public static function path(string $play): array
    {
        return array_merge(...array_map(static fn (string $part): array => explode(' ', trim($part)), explode('+', $play)));
    }
}
