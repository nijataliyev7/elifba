<?php

use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoTile;
use Tests\Support\Domino;
use Tests\Support\Telefon;
use Tests\Support\TelefonOracle;

/*
 * A game of «Telefon 365» replayed from its acts (docs/architecture.md §12
 * "Telefon 365", ADR 039 decisions 9, 12, 18, T23–T27, readings 2 and 19):
 * a play's points written to the account inside the hand, a knockout that
 * ends the game before its hand is counted, a void first hand, and the
 * forms a play's `path` may take. The hands are `Domino365RulesTest`'s;
 * the oracle's `games.json` is replayed at the end.
 */

it('writes a play\'s points to its side\'s balance at once, inside the hand (ADR 039 T23, decision 12)', function (): void {
    $game = Telefon::game(RoomTable::Two, Domino::source([1 => Telefon::tut()]), Telefon::acts(array_slice(Telefon::TUT, 0, 4), 0, Domino::STARTS), Domino::STARTS + 4_000);

    expect($game->phase)->toBe(RoomDominoPhase::Play)
        ->and(Telefon::balances($game->ledger))->toBe([10, 10])
        ->and($game->hand()?->scored)->toBe([10, 10])
        ->and($game->lines)->toBe([])
        ->and($game->winner)->toBeNull();
});

test('ADR 039 reading 2 — a void first hand is followed by hand 2, a later hand: the same seat opens with any tile, and its 5-5 scores', function (): void {
    $first = Domino::deal(RoomTable::Pairs, [
        ['3-2', '3-0', '3-1', '4-3', '2-0', '2-1', '2-2'],
        ['0-0', '1-0', '1-1', '4-0', '4-1', '4-4', '5-0'],
        ['5-3', '6-3', '3-3', '4-2', '5-2', '6-2', '6-6'],
        ['5-1', '5-4', '5-5', '6-0', '6-1', '6-4', '6-5'],
    ]);
    $second = Domino::deal(RoomTable::Pairs, [
        ['5-5', '0-0', '1-1', '2-2', '1-0', '2-0', '2-1'],
        ['5-0', '5-1', '5-2', '3-0', '3-1', '3-2', '4-0'],
        ['5-3', '5-4', '6-5', '3-3', '4-4', '6-6', '6-0'],
        ['4-1', '4-2', '4-3', '6-1', '6-2', '6-3', '6-4'],
    ]);
    $opens = Domino::STARTS + 1_000 + Domino::REVEAL;
    $acts = [DominoAct::play(0, ['3-2'], Domino::STARTS + 1_000), DominoAct::play(1, ['5-5'], $opens + 1_000)];
    $sheet = Telefon::game(RoomTable::Pairs, Domino::source([1 => $first, 2 => $second]), $acts, $opens - 1);
    $game = Telefon::game(RoomTable::Pairs, Domino::source([1 => $first, 2 => $second]), $acts, $opens + 1_000);

    expect($sheet->hands[0]->why)->toBe(RoomOpenerWhy::ThreeTwo)
        ->and($sheet->hands[0]->ending)->toBe(RoomHandEnding::Void)
        ->and($sheet->next())->toBe([0, RoomOpenerWhy::Again])
        ->and($game->hands)->toHaveCount(2)
        ->and($game->hand()?->number)->toBe(2)
        ->and($game->hand()?->why)->toBe(RoomOpenerWhy::Again)
        ->and($game->hand()?->laid)->toMatchArray(['points' => 10, 'lined' => true])
        ->and(Telefon::balances($game->ledger))->toBe([10, 0])
        ->and($game->lines[1])->toBe([]);
});

test('ADR 039 reading 19 — a knockout wins for the side that scored the 35, which are written; its hand is not counted and the game has no sheet', function (): void {
    $acts = Telefon::acts(Telefon::KNOCKOUT, 0, Domino::STARTS);
    $game = Telefon::game(RoomTable::Three, Domino::source([1 => Telefon::knockout()]), $acts, Domino::STARTS + 60_000);
    $hand = $game->hand();

    expect($game->phase)->toBe(RoomDominoPhase::Over)
        ->and($game->knockout)->toBeTrue()
        ->and($game->winner)->toBe(1)
        ->and($game->overMs)->toBe($acts[15]->actedMs)
        ->and($hand?->laid['points'] ?? null)->toBe(35)
        ->and($hand?->over())->toBeFalse()
        // Nothing follows the 35 by itself: nobody draws or passes, nobody is to move (decision 28).
        ->and($hand?->last['then'] ?? null)->toBe([])
        ->and($hand?->turn)->toBeNull()
        ->and($hand?->count)->toBeNull()
        ->and($game->sheet())->toBeNull()
        ->and($game->next())->toBeNull()
        ->and($game->turn())->toBeNull()
        ->and($game->lines)->toBe([])
        ->and(Telefon::balances($game->ledger))->toBe(array_values($hand?->scored ?? []))
        ->and($game->ledger->sides[1]['balance'])->toBeGreaterThanOrEqual(35)
        // A knockout in the first hand leaves every other side far under 225: a double win (reading 21).
        ->and($game->dry())->toBeTrue();
});

test('ADR 039 decision 9 — a play\'s path is [tile], [tile, end] or the pairs of several doubles in the order of the ends; every other form is passed over', function (): void {
    $acts = [
        DominoAct::play(0, ['3-2', 'left'], Domino::STARTS + 1_000),
        ...Telefon::acts(array_slice(Telefon::TUT, 0, 4), 0, Domino::STARTS + 1_000),
    ];
    $at = Domino::STARTS + 6_000;

    foreach ([
        ['4-4', 'right', '6-6', 'left'],
        ['6-6', 'left', '6-6', 'left'],
        ['6-6', 'left', '4-4'],
        ['6-6', 'up', '4-4', 'right'],
        ['6-6', 'left', '4-4', 'right', '4-3', 'up'],
        ['6-1', 'left', '4-4', 'right'],
        ['6-6', 'middle', '4-4', 'right'],
        ['6-6', 'left', '4-4', 'right', '0-0', 'down', '1-1', 'up', '2-2', 'up'],
    ] as $path) {
        $acts[] = DominoAct::play(4, $path, $at += 1_000);
    }

    $refused = Telefon::game(RoomTable::Two, Domino::source([1 => Telefon::tut()]), $acts, $at);
    $acts[] = DominoAct::play(4, ['6-6', 'left', '4-4', 'right'], $at += 1_000);
    $taken = Telefon::game(RoomTable::Two, Domino::source([1 => Telefon::tut()]), $acts, $at);

    expect($refused->ply)->toBe(4)
        ->and($refused->turn())->toBe(0)
        ->and($refused->together())->toHaveCount(1)
        ->and($taken->ply)->toBe(5)
        ->and($taken->hand()?->laid['points'] ?? null)->toBe(20)
        ->and(DominoTile::names(array_column($taken->hand()?->line ?? [], 'tile')))->toBe(['6-6', '6-3', '3-3', '3-2', '4-2', '4-4'])
        ->and(Telefon::balances($taken->ledger))->toBe([30, 10]);
});

it('takes what the account wrote of a play as the hand\'s: the 300 line may write less of a 5-5 opening (ADR 039 T24, decision 18)', function (): void {
    $opened = Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [['5-5', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'], ['6-6', '2-0', '3-0', '4-1', '6-1', '5-0', '2-1']])), '5-5');
    $written = $opened->written(5);

    expect($opened->laid)->toMatchArray(['points' => 10, 'lined' => true])
        ->and($written->laid)->toMatchArray(['points' => 5, 'lined' => true])
        ->and($written->scored)->toBe([5, 0]);
});

it('leaves «101» two ends and one tile a play: a path of pairs, or a play at up, is refused there (ADR 039 decision 12)', function (): void {
    $hand = Domino::play(Domino::hand(Domino::deal(RoomTable::Two, [
        ['1-1', '3-2', '5-4', '6-0', '4-2', '6-6', '3-0'],
        ['2-1', '4-3', '6-5', '2-0', '6-4', '6-3', '5-5'],
    ])), '1-1');

    expect($hand->ends())->toBe(['left' => 1, 'right' => 1])
        ->and($hand->phone)->toBeNull()
        ->and($hand->arms)->toBe([])
        ->and($hand->together())->toBe([])
        ->and($hand->barred())->toBe([])
        ->and($hand->play(DominoTile::of('2-1'), 'up', 2, false))->toBeNull()
        ->and($hand->lay([['tile' => DominoTile::of('2-1'), 'end' => 'left'], ['tile' => DominoTile::of('2-1'), 'end' => 'right']], 2, false))->toBeNull()
        ->and(Domino::play($hand, '2-1 left')->laid)->toMatchArray(['points' => 0, 'lined' => false]);
});

/*
 * The oracle's games (`games.json`, ADR 039 decisions 25–26): whole games
 * to 365 at each table — deals T2 threw before a hand, every act with what
 * it scored and what the account wrote of it, every hand's end and the
 * account after it, a game ended inside a hand by a knockout, a game that
 * goes on past 365 and a double win. Each hand is walked through the judge
 * on its own and folded into the account, and the game is replayed from
 * its acts at every hand's opening and end, a second an act and the sheet's
 * pause between hands.
 */

/**
 * Each game's index in `games.json`, named by the game and its number of
 * hands.
 *
 * @return array<string, array{0: int}>
 */
function telefonFixtureGames(): array
{
    $games = [];

    foreach (TelefonOracle::fixture('games')['games'] as $index => $game) {
        $games["{$game['game']}: ".count($game['hands']).' hands'] = [$index];
    }

    return $games;
}

/**
 * A game of `games.json` as a room would hold it: each hand's tries, its
 * acts a second apart from the hand's opening, and when each hand opened
 * and ended.
 *
 * @param  array<string, mixed>  $game
 * @return array{acts: list<DominoAct>, opens: list<int>, ends: list<int>}
 */
function telefonFixtureGame(array $game): array
{
    $acts = [];
    $opens = [];
    $ends = [];
    $at = Domino::STARTS;

    foreach ($game['hands'] as $hand) {
        $opens[] = $at;

        foreach ($hand['acts'] as $index => $act) {
            $actedMs = $at + ($index + 1) * 1000;
            $acts[] = $act[0] === 'yield'
                ? DominoAct::yield(count($acts), $actedMs)
                : DominoAct::play(count($acts), array_slice($act, 1), $actedMs);
        }

        $ends[] = $at + count($hand['acts']) * 1000;
        $at = $ends[count($ends) - 1] + Domino::REVEAL;
    }

    return ['acts' => $acts, 'opens' => $opens, 'ends' => $ends];
}

/**
 * The side of each act of a hand of `games.json`, as the judge has the
 * seat to move make it.
 *
 * @param  array<string, mixed>  $entry
 * @return list<int>
 */
function telefonFixtureActSides(array $entry): array
{
    $hand = TelefonOracle::opened($entry, $entry['hand']);
    $sides = [];

    foreach ($entry['acts'] as $at => $act) {
        $sides[] = $hand->table->sideOf($hand->turn ?? throw new RuntimeException('Nobody is to move.'));
        $hand = TelefonOracle::act($hand, $act, $at + 1) ?? throw new RuntimeException('An act of the oracle\'s is not taken.');
    }

    return $sides;
}

/*
 * A hand walked on its own knows nothing of the game after it, so who opens
 * the next hand is the replay's to check below: on a game's last hand it
 * is null (ADR 038 decision 66).
 */
it('plays every hand of the oracle\'s game as the oracle does, act by act — its points and what the account wrote — to the same end and account (ADR 039 T3–T28)', function (int $index): void {
    $game = TelefonOracle::fixture('games')['games'][$index];
    $tally = (new Domino365)->ledger(RoomTable::from($game['table'])->sides());
    $ending = null;

    foreach ($game['hands'] as $entry) {
        $cite = "games.json {$game['game']} · hand {$entry['hand']}";
        $hand = TelefonOracle::opened([...$entry, 'table' => $game['table']], $entry['hand']);
        $points = [];
        $written = [];

        foreach ($entry['acts'] as $at => $act) {
            $hand = TelefonOracle::act($hand, $act, $at + 1) ?? throw new RuntimeException("{$cite} · act ".($at + 1).' '.json_encode($act).' is not taken.');
            $scored = $act[0] === 'play' ? ($hand->laid['points'] ?? 0) : 0;
            $points[] = $scored;

            if ($scored > 0) {
                [$tally, $wrote] = $tally->scored($hand->table->sideOf($hand->last['seat'] ?? 0), $scored, $hand->laid['lined'] ?? false);
                $written[] = $wrote;
                $ending = $tally->winner() === null ? null : 'knockout';
            } else {
                $written[] = 0;
            }
        }

        $end = TelefonOracle::endOf($hand);
        $expected = $entry['end'];
        unset($expected['next']);

        if ($end !== null && $end['ending'] !== 'knockout') {
            $end['line'] = TelefonOracle::line($hand);
            unset($end['next']);
            $count = $hand->count ?? throw new RuntimeException("{$cite}: not counted.");
            $tally = $tally->after($hand->ending ?? throw new RuntimeException("{$cite}: no ending."), $count['winner'], $count['tied'] ? $count['bank'] : $count['gain']);
            $ending = $tally->winner() === null ? null : 'target';
        }

        expect(['seat' => $hand->opener, 'why' => $hand->why->value])->toBe($entry['opener'], "{$cite} · the opener")
            ->and($points)->toBe($entry['points'], "{$cite} · each act's points")
            ->and($written)->toBe($entry['written'], "{$cite} · what the account wrote of each")
            ->and(Domino::canon($end))->toBe(Domino::canon($expected), "{$cite} · the end")
            ->and(Domino::canon(TelefonOracle::account($tally, $ending)))->toBe(Domino::canon($entry['account']), "{$cite} · the account");
    }

    expect([$tally->winner(), $tally->dry(), $ending])->toBe([$game['winner'], $game['double'], $game['ending']], "games.json {$game['game']} · the winner");
})->with(telefonFixtureGames());

it('replays the oracle\'s game from its acts: the deal T2 keeps, the opener, every hand\'s end, the account after it and the winner (ADR 039 T2, T4, T23–T28, reading 19)', function (int $index): void {
    $game = TelefonOracle::fixture('games')['games'][$index];
    $table = RoomTable::from($game['table']);
    $deals = Domino::source(TelefonOracle::tries($game));
    ['acts' => $acts, 'opens' => $opens, 'ends' => $ends] = telefonFixtureGame($game);
    $last = count($game['hands']) - 1;

    foreach ($game['hands'] as $index => $entry) {
        $cite = "games.json {$game['game']} · hand {$entry['hand']}";
        $opened = Telefon::game($table, $deals, $acts, $opens[$index]);
        $first = $opened->hand() ?? throw new RuntimeException("{$cite}: not dealt.");

        expect($opened->phase)->toBe(RoomDominoPhase::Play, "{$cite} · opened")
            ->and($first->number)->toBe($entry['hand'], "{$cite} · its number")
            ->and(Domino::dealShape($first->deal))->toBe($entry['deal'], "{$cite} · the deal T2 keeps, after ".count($entry['thrown']).' thrown')
            ->and(['seat' => $first->opener, 'why' => $first->why->value])->toBe($entry['right'] ?? $entry['opener'], "{$cite} · who has the right");

        $ended = Telefon::game($table, $deals, $acts, $ends[$index]);
        $played = $ended->hand() ?? throw new RuntimeException("{$cite}: no hand.");
        $knockout = $entry['end']['ending'] === 'knockout';

        expect($ended->phase)->toBe($index === $last ? RoomDominoPhase::Over : RoomDominoPhase::Sheet, "{$cite} · the phase at its end")
            ->and($ended->knockout)->toBe($knockout, "{$cite} · ended by a knockout")
            ->and($ended->sheet())->toBe($knockout ? null : $played, "{$cite} · its sheet")
            ->and(['seat' => $played->opener, 'why' => $played->why->value])->toBe($entry['opener'], "{$cite} · the opener")
            ->and(Domino::canon(TelefonOracle::account($ended->ledger, $ended->winner === null ? null : ($knockout ? 'knockout' : 'target'))))->toBe(Domino::canon($entry['account']), "{$cite} · the account")
            ->and($ended->lines[$entry['hand']] ?? [])->toBe($knockout ? [] : $ended->ledger->lines, "{$cite} · the hand's lines");

        // The game's hand holds each side's points as the account wrote them
        // (decision 18); the oracle's `scored` is before the 300 line, which
        // only a `5-5` opening meets: its acts' `written` say what was written.
        $written = array_fill(0, $table->sides(), 0);

        foreach (telefonFixtureActSides([...$entry, 'table' => $game['table']]) as $at => $side) {
            $written[$side] += $entry['written'][$at];
        }

        expect(array_values($played->scored))->toBe($written, "{$cite} · each side's points of the hand, as written");

        if (! $knockout) {
            [$seat, $why] = $ended->next() ?? [null, null];
            $end = [...(TelefonOracle::endOf($played) ?? []), 'next' => $why === null ? null : ['seat' => $seat, 'why' => $why->value], 'line' => TelefonOracle::line($played)];
            $expected = $entry['end'];
            unset($end['scored'], $expected['scored']);

            expect(Domino::canon($end))->toBe(Domino::canon($expected), "{$cite} · the end, and who opens next");
        }
    }

    $over = Telefon::game($table, $deals, $acts, $ends[$last] + 60_000);

    expect([$over->winner, $over->dry(), $over->knockout ? 'knockout' : 'target'])->toBe([$game['winner'], $game['double'], $game['ending']], "games.json {$game['game']} · the winner");
})->with(telefonFixtureGames());

it('holds games at every table, ended by a knockout, going on past 365 and won double (ADR 039 decision 25)', function (): void {
    $games = TelefonOracle::fixture('games')['games'];
    $tables = array_values(array_unique(array_map(static fn (array $game): string => $game['table'], $games)));
    $endings = array_values(array_unique(array_map(static fn (array $game): string => $game['ending'], $games)));

    sort($tables);
    sort($endings);

    expect($tables)->toBe(['four', 'pairs', 'three', 'two'])
        ->and($endings)->toBe(['knockout', 'target'])
        ->and(array_filter(array_column($games, 'double')))->not->toBeEmpty()
        ->and(array_column($games, 'game'))->toContain('two-knockout', 'two-past-365', 'four-double');
});

/*
 * «Telefon 365» taken by hand (Y13, ADR 038 decisions 108–140 as ADR 039
 * decision 76 applies them): a seat draws one place at a time (T16), each
 * draw its own act, and passes at the reserve of one.
 */

it('draws one place at a time at «Bazar», each its own act, until the seat holds a play or the reserve is reached (ADR 039 T16, decision 76)', function (): void {
    ['game' => $game, 'acts' => $acts, 'at' => $at] = Domino::pickedTo(new Domino365, RoomTable::Two, 1, 25);
    $drawing = $game->drawing();
    $free = $game->pile?->free() ?? [];
    $replay = static fn (array $more, int $nowMs) => Domino::byHand(RoomTable::Two, DominoDeal::source(RoomTable::Two, 1), [...$acts, ...$more], $nowMs, rules: new Domino365);

    expect($drawing['take'] ?? null)->toBe(1)
        ->and($drawing['seat'] ?? null)->toBe($game->turn())
        ->and($game->legal())->toBe([])
        ->and($game->together())->toBe([]);

    // Two places at once are passed over; one is taken, and the seat that still has no play draws again.
    expect($replay([DominoAct::draw($game->ply, array_slice($free, 0, 2), $at + 100)], $at + 200)->ply)->toBe($game->ply);

    $one = $replay([DominoAct::draw($game->ply, [$free[0]], $at + 100)], $at + 200);

    expect($one->ply)->toBe($game->ply + 1)
        ->and($one->pile?->by[$free[0]] ?? null)->toBe($drawing['seat'] ?? null)
        ->and($one->drawing() === null || $one->drawing() === ['seat' => $drawing['seat'], 'take' => 1])->toBeTrue();
});

it('passes a seat without a play by itself at the reserve of one (ADR 039 T16)', function (): void {
    ['game' => $game] = Domino::pickedTo(new Domino365, RoomTable::Two, 89, 51);
    $hand = $game->hand();

    expect(count($hand->boneyard ?? []))->toBe(Domino365::RESERVE)
        ->and($hand?->drawable())->toBe(0)
        ->and(array_filter($hand->last['then'] ?? [], static fn (array $then): bool => $then['passed'] && $then['drew'] === 0))->not->toBe([])
        ->and($game->drawing())->toBeNull();
});
