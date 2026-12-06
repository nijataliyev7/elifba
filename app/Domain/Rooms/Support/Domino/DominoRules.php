<?php

namespace App\Domain\Rooms\Support\Domino;

use Closure;
use InvalidArgumentException;

/**
 * The one judge of a domino hand (docs/architecture.md §12 "Domino", ADR
 * 038 decisions 15, 18, 33; ADR 039 decision 12): the plays a seat may
 * make, where a tile lies, what each end counts, and what follows a play
 * by itself — the next seats drawing and passing round the table to one
 * that can play, or to the end of a blocked hand. What makes the hand one
 * game or the other — who opens with what, a draw's size and the tiles
 * kept, the boneyard shut, a telephone, a play that fits and is refused,
 * the points, the count — it asks the game's `DominoVariant`;
 * `DominoHand` folds a hand with it. Pure, PHP only, never mirrored in
 * TypeScript.
 *
 * The line is the row, from its left end to its right, and — once a game
 * that has one names it — the telephone, a double of the row, with its
 * two arms, each a list from the telephone outwards (ADR 039 T8).
 *
 * @phpstan-type Placed array{tile: DominoTile, left: int, right: int}
 * @phpstan-type Armed array{tile: DominoTile, near: int, far: int}
 * @phpstan-type Arms array<string, list<Armed>>
 * @phpstan-type Play array{tile: DominoTile, ends: list<string>}
 * @phpstan-type Pair array{tile: DominoTile, end: string|null}
 * @phpstan-type Then array{seat: int, drew: int, passed: bool}
 * @phpstan-type Draw array{take: int, passes: int, then: list<Then>, drawn: array<int, list<DominoTile>>, took: list<DominoTile>}
 * @phpstan-type Follow array{tiles: list<list<DominoTile>>, boneyard: list<DominoTile>, turn: int|null, then: list<Then>, drawn: array<int, list<DominoTile>>, draw: Draw|null}
 */
final class DominoRules
{
    /**
     * The number open at each end of a line, by the end's name, in the one
     * order of the ends (R10; ADR 039 decision 8): the row's left and
     * right, then — once the line has a telephone — `up` and `down`, each
     * the telephone's number while its arm is empty (T8). None before the
     * first tile.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @return array<string, int>
     */
    public static function ends(array $line, ?int $phone = null, array $arms = []): array
    {
        if ($line === []) {
            return [];
        }

        $ends = [
            DominoTile::LEFT => $line[0]['left'],
            DominoTile::RIGHT => $line[count($line) - 1]['right'],
        ];

        if ($phone !== null) {
            foreach ([DominoTile::UP, DominoTile::DOWN] as $arm) {
                $branch = $arms[$arm] ?? [];
                $ends[$arm] = $branch === [] ? $line[$phone]['right'] : $branch[count($branch) - 1]['far'];
            }
        }

        return $ends;
    }

    /**
     * The tile that lies at an end: the row's first or last, an arm's
     * outermost; null for an arm that holds no tile, or an end the line
     * does not have.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     */
    public static function atEnd(array $line, ?int $phone, array $arms, string $end): ?DominoTile
    {
        if ($line === []) {
            return null;
        }

        if ($end === DominoTile::LEFT) {
            return $line[0]['tile'];
        }

        if ($end === DominoTile::RIGHT) {
            return $line[count($line) - 1]['tile'];
        }

        $branch = $phone === null ? [] : ($arms[$end] ?? []);

        return $branch === [] ? null : $branch[count($branch) - 1]['tile'];
    }

    /**
     * What each end counts (ADR 039 T9): the number open there — twice it
     * when the tile at the end is a double, nothing for an arm of the
     * telephone that holds no tile. A line of one tile counts that tile's
     * pips: a double's at the left and nothing at the right (decision 4's
     * table). The telephone and every tile inside the line count nothing.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @return array<string, int>
     */
    public static function counts(array $line, ?int $phone = null, array $arms = []): array
    {
        $counts = [];

        foreach (self::ends($line, $phone, $arms) as $end => $number) {
            $tile = self::atEnd($line, $phone, $arms, $end);
            $counts[$end] = match (true) {
                $tile === null => 0,
                count($line) === 1 && $tile->isDouble() => $end === DominoTile::LEFT ? $tile->pips() : 0,
                $tile->isDouble() => 2 * $number,
                default => $number,
            };
        }

        return $counts;
    }

    /**
     * The ends' sum (ADR 039 T9): the total of `counts()`.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     */
    public static function sum(array $line, ?int $phone = null, array $arms = []): int
    {
        return array_sum(self::counts($line, $phone, $arms));
    }

    /**
     * The ends a tile may go to (R10): each whose open number it has. Of
     * the ends that share a mark the first is listed alone — the plays
     * give positions the rules cannot tell apart. Without marks an end's
     * mark is its open number (ADR 038 decision 38: where both ends show
     * one number, the left); a game gives its own (`DominoVariant::mark()`,
     * ADR 039 decision 10).
     *
     * @param  array<string, int>  $ends
     * @param  array<string, int|string>|null  $marks  by end; null: the open numbers
     * @return list<string>
     */
    public static function endsFor(DominoTile $tile, array $ends, ?array $marks = null): array
    {
        $fits = [];
        $seen = [];

        foreach ($ends as $end => $number) {
            $mark = $marks === null ? $number : ($marks[$end] ?? $number);

            if (! in_array($mark, $seen, true) && $tile->has($number)) {
                $fits[] = $end;
            }

            $seen[] = $mark;
        }

        return $fits;
    }

    /**
     * The plays a seat holding `$tiles` may make, in the order it holds
     * them (R10, R11): before the first tile, the opening tiles the variant
     * allows, with no end; afterwards every tile that fits an end, with
     * the ends it fits (`endsFor()`).
     *
     * @param  list<DominoTile>  $tiles
     * @param  array<string, int>  $ends
     * @param  list<DominoTile>  $openings
     * @param  array<string, int|string>|null  $marks  by end; null: the open numbers
     * @return list<Play>
     */
    public static function plays(array $tiles, array $ends, array $openings, ?array $marks = null): array
    {
        if ($ends === []) {
            return array_map(static fn (DominoTile $tile): array => ['tile' => $tile, 'ends' => []], $openings);
        }

        $plays = [];

        foreach ($tiles as $tile) {
            $fits = self::endsFor($tile, $ends, $marks);

            if ($fits !== []) {
                $plays[] = ['tile' => $tile, 'ends' => $fits];
            }
        }

        return $plays;
    }

    /**
     * Whether any of the tiles fits an end.
     *
     * @param  list<DominoTile>  $tiles
     * @param  array<string, int>  $ends
     */
    public static function fits(array $tiles, array $ends): bool
    {
        foreach ($tiles as $tile) {
            if (self::endsFor($tile, $ends) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The row with a tile put at its left or right end (R10): the end's
     * open number is then the tile's other number. A hand's first tile lies
     * as its name is written, the larger number at the left (ADR 038
     * decision 62). `lay()` puts a tile at any of the four ends.
     *
     * @param  list<Placed>  $line
     * @return list<Placed>
     */
    public static function place(array $line, DominoTile $tile, ?string $end): array
    {
        if ($line === []) {
            return [['tile' => $tile, 'left' => $tile->high, 'right' => $tile->low]];
        }

        $number = self::ends($line)[$end ?? ''] ?? throw new InvalidArgumentException('A tile goes to the left or the right end.');

        if (! $tile->has($number)) {
            throw new InvalidArgumentException("{$tile->name()} does not fit {$number}.");
        }

        return $end === DominoTile::LEFT
            ? [['tile' => $tile, 'left' => $tile->other($number), 'right' => $number], ...$line]
            : [...$line, ['tile' => $tile, 'left' => $number, 'right' => $tile->other($number)]];
    }

    /**
     * The line with a tile put at one of its ends (ADR 039 T7, T8,
     * decision 12): at the row's left or right as `place()` puts it, or at
     * the outer end of an arm — the arm's open number then the tile's
     * other. Where the game has a telephone (`$phones`) and the line none
     * yet, the double whose second side this tile covers is the telephone
     * from this play, its two arms open and empty (T8, reading 6). Only a
     * tile at the row can cover a double's second side — a double never
     * fits a double —, and the telephone's index follows a tile put at the
     * left. ADR 039 decision 12 has `place()` itself put a tile at any of
     * the four ends; `place()` keeps the row's two, as `DominoUnseen` calls
     * it, and this is the four.
     *
     * @param  list<Placed>  $line
     * @param  Arms  $arms
     * @return array{line: list<Placed>, phone: int|null, arms: Arms}
     */
    public static function lay(array $line, ?int $phone, array $arms, DominoTile $tile, ?string $end, bool $phones): array
    {
        if ($end === DominoTile::UP || $end === DominoTile::DOWN) {
            if ($phone === null) {
                throw new InvalidArgumentException('A line without a telephone has no arm.');
            }

            $number = self::ends($line, $phone, $arms)[$end];

            if (! $tile->has($number)) {
                throw new InvalidArgumentException("{$tile->name()} does not fit {$number}.");
            }

            $arms[$end] = [...($arms[$end] ?? []), ['tile' => $tile, 'near' => $number, 'far' => $tile->other($number)]];

            return ['line' => $line, 'phone' => $phone, 'arms' => $arms];
        }

        $placed = self::place($line, $tile, $end);

        if ($line === []) {
            return ['line' => $placed, 'phone' => $phone, 'arms' => $arms];
        }

        if ($phone !== null && $end === DominoTile::LEFT) {
            $phone++;
        }

        if ($phones && $phone === null) {
            $covered = $end === DominoTile::LEFT ? 1 : count($placed) - 2;

            if ($covered > 0 && $covered < count($placed) - 1 && $placed[$covered]['tile']->isDouble()) {
                $phone = $covered;
                $arms = [DominoTile::UP => [], DominoTile::DOWN => []];
            }
        }

        return ['line' => $placed, 'phone' => $phone, 'arms' => $arms];
    }

    /**
     * What follows a play by itself (ADR 038 decision 18): from the seat
     * after `$mover`, each seat that holds no play draws while it may (R12)
     * and the boneyard is not shut (R13), then plays (R11) — the turn is
     * its — or passes (R14), and so round the table. When every seat has
     * passed, the mover too, the hand is blocked (R15): the turn is null.
     * Drawing takes the variant's draw size, but never below its reserve —
     * ADR 038 decision 34, reading R12: with three left a seat draws one —,
     * and a seat looks at its tiles again only after the whole draw
     * (decision 67). `then` names each seat that drew or passed, in the
     * order of the turns from the mover; the seat that is to move only
     * when it drew (decision 68).
     *
     * Whether a seat holds a play is `$plays`' — the hand's own judgement:
     * a play the rules allow (ADR 039 T15, reading 13) — or, without it,
     * a tile that fits an end (R11).
     *
     * In a hand taken by hand (`$stops`, ADR 038 decision 115) it is the
     * same loop, stopped where a seat that holds no play may draw: the turn
     * is then that seat's to draw — `draw` holds how many places its draw
     * takes and where the loop stands — and `drew()` takes it up again
     * after its act. `then` and `drawn` then say what happened so far, the
     * seat that is drawing named once it drew (decision 132).
     *
     * @param  list<list<DominoTile>>  $tiles  every seat's tiles after the play
     * @param  list<DominoTile>  $boneyard  in the order it is drawn
     * @param  array<string, int>  $ends  the line's ends after the play
     * @param  bool  $closed  the boneyard is shut by the line (R13)
     * @param  (Closure(list<DominoTile>): bool)|null  $plays  whether a seat holding those tiles has a play
     * @param  bool  $stops  stop where a seat is to draw: its tiles are taken by its own taps
     * @return Follow
     */
    public static function follow(array $tiles, array $boneyard, array $ends, bool $closed, int $mover, int $drawSize, int $reserve, ?Closure $plays = null, bool $stops = false): array
    {
        return self::run($tiles, $boneyard, $ends, $closed, ($mover + 1) % count($tiles), 0, [], [], [], false, $drawSize, $reserve, $plays, $stops);
    }

    /**
     * What follows a seat's own draw (ADR 038 decisions 115–116): the tiles
     * its places held were moved to the front of the boneyard, so the judge
     * takes its own step — the draw size, never below the reserve — and the
     * loop goes on from that seat as `follow()` left it: it plays, is to draw
     * again, or passes, and so round the table.
     *
     * @param  list<list<DominoTile>>  $tiles  every seat's tiles before the draw
     * @param  list<DominoTile>  $boneyard  with the drawn tiles first, in the order named
     * @param  array<string, int>  $ends
     * @param  int  $seat  the seat that drew: the turn the loop stopped at
     * @param  Draw  $draw  where the loop stopped
     * @param  (Closure(list<DominoTile>): bool)|null  $plays
     * @return Follow
     */
    public static function drew(array $tiles, array $boneyard, array $ends, bool $closed, int $seat, array $draw, int $drawSize, int $reserve, ?Closure $plays = null): array
    {
        return self::run($tiles, $boneyard, $ends, $closed, $seat, $draw['passes'], $draw['then'], $draw['drawn'], $draw['took'], true, $drawSize, $reserve, $plays, true);
    }

    /**
     * The loop of `follow()` from `$seat`, with the passes, the `then`, the
     * draws and the seat's own tiles taken so far; `$step`: the seat takes
     * one step of the draw before the loop may stop again.
     *
     * @param  list<list<DominoTile>>  $tiles
     * @param  list<DominoTile>  $boneyard
     * @param  array<string, int>  $ends
     * @param  list<Then>  $then
     * @param  array<int, list<DominoTile>>  $drawn
     * @param  list<DominoTile>  $took
     * @param  (Closure(list<DominoTile>): bool)|null  $plays
     * @return Follow
     */
    private static function run(array $tiles, array $boneyard, array $ends, bool $closed, int $seat, int $passes, array $then, array $drawn, array $took, bool $step, int $drawSize, int $reserve, ?Closure $plays, bool $stops): array
    {
        $seats = count($tiles);

        while (true) {
            while (! self::holds($tiles[$seat], $ends, $plays) && ! $closed && count($boneyard) > $reserve) {
                $size = min($drawSize, count($boneyard) - $reserve);

                if ($stops && ! $step) {
                    $shown = $drawn;
                    $shownThen = $then;

                    if ($took !== []) {
                        $shown[$seat] = $took;
                        $shownThen[] = ['seat' => $seat, 'drew' => count($took), 'passed' => false];
                    }

                    return ['tiles' => $tiles, 'boneyard' => $boneyard, 'turn' => $seat, 'then' => $shownThen, 'drawn' => $shown, 'draw' => ['take' => $size, 'passes' => $passes, 'then' => $then, 'drawn' => $drawn, 'took' => $took]];
                }

                $step = false;
                $taken = array_splice($boneyard, 0, $size);
                $took = [...$took, ...$taken];
                $tiles[$seat] = [...$tiles[$seat], ...$taken];
            }

            if ($took !== []) {
                $drawn[$seat] = $took;
            }

            if (self::holds($tiles[$seat], $ends, $plays)) {
                if ($took !== []) {
                    $then[] = ['seat' => $seat, 'drew' => count($took), 'passed' => false];
                }

                return ['tiles' => $tiles, 'boneyard' => $boneyard, 'turn' => $seat, 'then' => $then, 'drawn' => $drawn, 'draw' => null];
            }

            $then[] = ['seat' => $seat, 'drew' => count($took), 'passed' => true];

            if (++$passes === $seats) {
                return ['tiles' => $tiles, 'boneyard' => $boneyard, 'turn' => null, 'then' => $then, 'drawn' => $drawn, 'draw' => null];
            }

            $seat = ($seat + 1) % $seats;
            $took = [];
            $step = false;
        }
    }

    /**
     * Whether a seat holding `$held` has a play: `$plays`' judgement, or a
     * tile that fits an end.
     *
     * @param  list<DominoTile>  $held
     * @param  array<string, int>  $ends
     * @param  (Closure(list<DominoTile>): bool)|null  $plays
     */
    private static function holds(array $held, array $ends, ?Closure $plays): bool
    {
        return $plays === null ? self::fits($held, $ends) : $plays($held);
    }
}
