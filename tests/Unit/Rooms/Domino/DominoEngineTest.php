<?php

use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino101;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoEngine;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\Domino\DominoRules;
use App\Domain\Rooms\Support\Domino\DominoTile;
use App\Domain\Rooms\Support\Domino\DominoUnseen;
use App\Domain\Rooms\Support\Domino\DominoView;
use Illuminate\Support\Facades\Config;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Tests\Support\Domino;
use Tests\Support\TelefonOracle;

/*
 * The computer of domino «101» (docs/architecture.md §12 "Domino (Y4–Y6)"
 * → "The computer", ADR 038 decisions 9, 54–56): it chooses from what its
 * seat has seen alone, one of the judge's plays with an end listed for it,
 * the same play for the same view, level and source — and «Çətin» plays
 * its plays out in deals of the unseen tiles that agree with every pass
 * and draw the seat saw, which the judge, given such a deal and the same
 * plays, shows the seat exactly as it saw them.
 *
 * The positions are every turn of the oracle's hands (`hands.json`) and of
 * every hand of its games (`games.json`), at every table: the seat to move
 * before its act — a play, or «Sən aç» where the fixture gave the opening.
 */

/** What a seat of a hand has seen, as a game shows it in the hand's own terms. */
function dominoEngineView(DominoHand $hand, int $seat): DominoView
{
    return new DominoView(
        seat: $seat,
        table: $hand->table,
        hand: $hand->number,
        opener: $hand->opener,
        why: $hand->why,
        turn: $hand->turn,
        tiles: $hand->tiles[$seat],
        line: $hand->line,
        ends: $hand->ends(),
        held: array_map(count(...), $hand->tiles),
        boneyard: count($hand->boneyard),
        drawable: $hand->drawable(),
        closed: $hand->closed(),
        events: $hand->events,
        legal: $hand->turn === $seat ? $hand->legal() : [],
        sides: (new Domino101)->ledger($hand->table->sides())->sides,
        bank: 0,
        phone: $hand->phone,
        arms: $hand->arms,
        sum: $hand->sum(),
        together: $hand->turn === $seat ? $hand->together() : [],
        rules: new Domino101,
    );
}

/**
 * Every position of the fixtures where a seat is to move, one at a time:
 * the hand before its act, the fixture's hand it is of and how many of its
 * acts came before. Walked again for each test (a few tens of
 * milliseconds) and never held whole, so the suite's memory does not carry
 * them.
 *
 * @return Generator<int, array{cite: string, entry: array<string, mixed>, number: int, acts: int, hand: DominoHand}>
 */
function dominoEnginePositions(int $every = 1, int $from = 0): Generator
{
    $index = 0;
    $entries = [];

    foreach (Domino::fixture('hands')['hands'] as $entry) {
        $entries[] = ["hands.json {$entry['id']}", $entry, 1];
    }

    foreach (Domino::fixture('games')['games'] as $game) {
        foreach ($game['hands'] as $hand) {
            $entries[] = ["games.json {$game['game']} · hand {$hand['hand']}", [...$hand, 'table' => $game['table']], $hand['hand']];
        }
    }

    foreach ($entries as [$cite, $entry, $number]) {
        $hand = Domino::opened($entry, $number);

        foreach ($entry['turns'] as $turnIndex => $turn) {
            if ($index++ % $every === $from) {
                yield ['cite' => "{$cite} · turn ".($turnIndex + 1), 'entry' => $entry, 'number' => $number, 'acts' => $turnIndex, 'hand' => $hand];
            }

            $hand = Domino::act($hand, $turn['act'], $turnIndex + 1) ?? throw new RuntimeException("{$cite}: the judge refused turn ".($turnIndex + 1).'.');
        }
    }
}

function dominoEngineRandom(int $seed): Randomizer
{
    return new Randomizer(new Xoshiro256StarStar($seed));
}

/**
 * A view with its tiles as a set, so a deal that orders a seat's tiles
 * otherwise compares equal.
 *
 * @return array<string, mixed>
 */
function dominoEngineSeen(DominoView $view): array
{
    $seen = get_object_vars($view);
    $seen['tiles'] = Domino::canon(DominoTile::names($view->tiles));
    $seen['legal'] = Domino::canon(array_map(static fn (array $play): array => [$play['tile']->name(), $play['ends']], $view->legal));

    return $seen;
}

/**
 * The plays the view lists, as `tile` or `tile end`.
 *
 * @return list<string>
 */
function dominoEngineLegal(DominoView $view): array
{
    $plays = [];

    foreach ($view->legal as $play) {
        foreach ($play['ends'] === [] ? [null] : $play['ends'] as $end) {
            $plays[] = trim("{$play['tile']->name()} {$end}");
        }
    }

    return $plays;
}

/**
 * @param  array{tile: DominoTile, end: string|null}  $choice
 */
function dominoEnginePlay(array $choice): string
{
    return trim("{$choice['tile']->name()} {$choice['end']}");
}

it('deals the unseen tiles only in ways the judge, given the same plays, shows the seat exactly as it saw them (ADR 038 decisions 54–55)', function (): void {
    $checked = 0;

    foreach (dominoEnginePositions(3) as $position) {
        $hand = $position['hand'];
        $seat = $hand->turn ?? throw new RuntimeException('No turn.');
        $view = dominoEngineView($hand, $seat);
        $unseen = DominoUnseen::of($view);
        $random = dominoEngineRandom(crc32($position['cite']));

        foreach (range(1, 4) as $try) {
            $cite = "{$position['cite']} · deal {$try}";
            $deal = $unseen->deal($random);
            $replay = DominoHand::open(
                new Domino101,
                DominoDeal::set($hand->table, array_map(DominoTile::names(...), $deal['dealt']), DominoTile::names($deal['stock'])),
                $position['number'],
                Domino::rightOf($position['entry']['right']),
                0,
            );

            foreach (array_slice($position['entry']['turns'], 0, $position['acts']) as $index => $turn) {
                $replay = Domino::act($replay, $turn['act'], $index + 1) ?? throw new RuntimeException("{$cite}: the judge refused turn ".($index + 1).' of the guessed deal.');
            }

            expect(dominoEngineSeen(dominoEngineView($replay, $seat)))->toEqual(dominoEngineSeen($view), $cite)
                ->and(array_map(static fn (array $tiles): array => Domino::canon(DominoTile::names($tiles)), $deal['hands']))
                ->toBe(array_map(static fn (array $tiles): array => Domino::canon(DominoTile::names($tiles)), $replay->tiles), "{$cite} · the hands now")
                ->and(DominoTile::names($deal['boneyard']))->toBe(DominoTile::names($replay->boneyard), "{$cite} · the boneyard now");
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(1500);
});

/** A deal at a table that R4 throws away: seat 0 holds five doubles. */
function dominoEngineThrown(RoomTable $table): DominoDeal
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
 * A game of `games.json` replayed as a room holds it, just before each of
 * its acts: the game a seat's view is taken from in the room.
 *
 * @param  array<string, mixed>  $game
 * @return list<array{cite: string, game: DominoGame}>
 */
function dominoEngineGames(array $game, int $every): array
{
    $table = RoomTable::from($game['table']);
    $tries = [];
    $acts = [];
    $before = [];
    $at = Domino::STARTS;

    foreach ($game['hands'] as $hand) {
        $tries[$hand['hand']] = [...array_fill(0, count($hand['thrown']), dominoEngineThrown($table)), Domino::dealOf($table, $hand['deal'])];

        foreach ($hand['turns'] as $index => $turn) {
            $actedMs = $at + ($index + 1) * 1000;
            $before[] = ["games.json {$game['game']} · hand {$hand['hand']} · turn ".($index + 1), $actedMs - 500];
            $acts[] = $turn['act'][0] === 'yield'
                ? Domino::acts(['give'], count($acts), $actedMs - 1000)[0]
                : Domino::acts([implode(' ', array_slice($turn['act'], 1))], count($acts), $actedMs - 1000)[0];
        }

        $at += count($hand['turns']) * 1000 + Domino::REVEAL;
    }

    $games = [];

    foreach ($before as $index => [$cite, $nowMs]) {
        if ($index % $every === 0) {
            $games[] = ['cite' => $cite, 'game' => Domino::game($table, Domino::source($tries), $acts, $nowMs)];
        }
    }

    return $games;
}

it('chooses one of the judge\'s plays with an end listed for it, at every position, table and level — and never gives the opening (ADR 038 decisions 54–56)', function (RoomComputerLevel $level): void {
    // «Çətin» looks at a few deals here; how many it looks at changes which play, never whether it is one.
    Config::set('elifba.rooms.computer.domino.3.deals', 3);
    $tables = [];

    foreach (dominoEnginePositions() as $position) {
        $hand = $position['hand'];
        $view = dominoEngineView($hand, $hand->turn ?? throw new RuntimeException('No turn.'));
        $choice = DominoEngine::choose($view, $level, dominoEngineRandom(crc32($position['cite'])));

        expect(dominoEnginePlay($choice))->toBeIn(dominoEngineLegal($view), $position['cite'])
            ->and($choice['end'] === null)->toBe($view->line === [], $position['cite']);
        $tables[$hand->table->value] = true;
    }

    expect(array_keys($tables))->toEqualCanonicalizing(array_map(static fn (RoomTable $table): string => $table->value, RoomTable::cases()));
})->with(RoomComputerLevel::cases());

it('chooses from the view a room game gives its seat, at every level (ADR 038 decisions 28, 54)', function (string $name): void {
    Config::set('elifba.rooms.computer.domino.3.deals', 3);
    $game = array_column(Domino::fixture('games')['games'], null, 'game')[$name];

    foreach (dominoEngineGames($game, 4) as ['cite' => $cite, 'game' => $replayed]) {
        $view = $replayed->view($replayed->turn() ?? throw new RuntimeException("{$cite}: no turn."));

        foreach (RoomComputerLevel::cases() as $level) {
            expect(dominoEnginePlay(DominoEngine::choose($view, $level, dominoEngineRandom(crc32($cite)))))->toBeIn(dominoEngineLegal($view), "{$cite} · level {$level->value}");
        }
    }
})->with(fn (): array => array_column(Domino::fixture('games')['games'], 'game'));

it('chooses the same play for the same view, level and source (ADR 038 decisions 55, 56)', function (RoomComputerLevel $level): void {
    foreach (dominoEnginePositions(25, 7) as $position) {
        $view = dominoEngineView($position['hand'], $position['hand']->turn ?? throw new RuntimeException('No turn.'));
        $seed = crc32($position['cite']);

        expect(dominoEnginePlay(DominoEngine::choose($view, $level, dominoEngineRandom($seed))))
            ->toBe(dominoEnginePlay(DominoEngine::choose($view, $level, dominoEngineRandom($seed))), $position['cite']);
    }
})->with(RoomComputerLevel::cases());

it('chooses the same play for two views equal in all the seat may know — another deal of what it has not seen, its own tiles got in another order (ADR 038 decisions 9, 54)', function (RoomComputerLevel $level): void {
    Config::set('elifba.rooms.computer.domino.3.deals', 6);
    $differed = 0;

    foreach (dominoEnginePositions(9, 4) as $position) {
        $hand = $position['hand'];
        $seat = $hand->turn ?? throw new RuntimeException('No turn.');
        $view = dominoEngineView($hand, $seat);
        $deal = DominoUnseen::of($view)->deal(dominoEngineRandom(crc32("other {$position['cite']}")));
        $other = DominoHand::open(
            new Domino101,
            DominoDeal::set($hand->table, array_map(DominoTile::names(...), $deal['dealt']), DominoTile::names($deal['stock'])),
            $position['number'],
            Domino::rightOf($position['entry']['right']),
            0,
        );

        foreach (array_slice($position['entry']['turns'], 0, $position['acts']) as $index => $turn) {
            $other = Domino::act($other, $turn['act'], $index + 1) ?? throw new RuntimeException("{$position['cite']}: refused.");
        }

        $seed = crc32($position['cite']);

        if ($other->tiles !== $hand->tiles || $other->boneyard !== $hand->boneyard) {
            $differed++;
        }

        expect(dominoEnginePlay(DominoEngine::choose(dominoEngineView($other, $seat), $level, dominoEngineRandom($seed))))
            ->toBe(dominoEnginePlay(DominoEngine::choose($view, $level, dominoEngineRandom($seed))), $position['cite']);
    }

    expect($differed)->toBeGreaterThan(200);
})->with(RoomComputerLevel::cases());

it('chooses the same play in two games whose other hands differ, at every seat that cannot tell them apart (ADR 038 decisions 9, 54)', function (RoomComputerLevel $level): void {
    // The game of `DominoViewTest`: seats 1 and 3 hold `6-6` and `5-5` the other way round.
    $hands = static fn (string $one, string $three): array => [
        ['5-0', '0-0', '4-1', '4-0', '5-3', '4-3', '6-0'],
        ['6-3', $one, '3-1', '1-0', '3-0', '6-2', '2-0'],
        ['4-2', '5-1', '1-1', '4-4', '6-5', '2-1', '6-1'],
        ['3-3', '3-2', $three, '5-2', '5-4', '6-4', '2-2'],
    ];
    $plays = ['1-1', '4-1 left', '3-1 right', '4-4 left', '3-3 right', '4-3 right', '4-2 left', '3-2 left', '4-0 right', '1-0 right', '2-1 right', '2-2 right', '5-3 left', '2-0 right', '5-1 left'];
    $one = Domino::hand(Domino::deal(RoomTable::Pairs, $hands('6-6', '5-5')));
    $other = Domino::hand(Domino::deal(RoomTable::Pairs, $hands('5-5', '6-6')));
    $chose = 0;

    foreach ($plays as $ply => $play) {
        foreach ([0, 2] as $seat) {
            if ($one->turn === $seat) {
                $mine = dominoEngineView($one, $seat);

                expect($mine)->toEqual(dominoEngineView($other, $seat))
                    ->and(DominoEngine::choose($mine, $level, dominoEngineRandom($ply)))->toBe(DominoEngine::choose(dominoEngineView($other, $seat), $level, dominoEngineRandom($ply)), "ply {$ply}");
                $chose++;
            }
        }

        $one = Domino::play($one, $play);
        $other = Domino::play($other, $play);
    }

    expect($chose)->toBeGreaterThan(5);
})->with(RoomComputerLevel::cases());

/**
 * A seat to move in the middle of a hand: its tiles and the line's two
 * ends, the line two tiles it does not hold. What «Asan» and «Orta» read.
 *
 * @param  list<string>  $tiles
 */
function dominoEngineAt(array $tiles, int $left, int $right): DominoView
{
    $held = DominoTile::list($tiles);

    foreach (range(0, 6) as $middle) {
        $line = [
            ['tile' => DominoTile::pair($left, $middle), 'left' => $left, 'right' => $middle],
            ['tile' => DominoTile::pair($middle, $right), 'left' => $middle, 'right' => $right],
        ];

        if ($line[0]['tile'] !== $line[1]['tile'] && ! in_array($line[0]['tile'], $held, true) && ! in_array($line[1]['tile'], $held, true)) {
            $ends = ['left' => $left, 'right' => $right];

            return new DominoView(
                seat: 0,
                table: RoomTable::Four,
                hand: 1,
                opener: 0,
                why: RoomOpenerWhy::Finished,
                turn: 0,
                tiles: $held,
                line: $line,
                ends: $ends,
                held: [count($held), 7, 7, 7],
                boneyard: 0,
                drawable: 0,
                closed: false,
                events: [],
                legal: DominoRules::plays($held, $ends, []),
                sides: (new Domino101)->ledger(4)->sides,
                bank: 0,
                phone: null,
                arms: [],
                sum: 0,
                together: [],
                rules: new Domino101,
            );
        }
    }

    throw new RuntimeException('No line shows those ends.');
}

it('plays as «Orta»: the most pips first (ADR 038 decision 55)', function (): void {
    expect(dominoEnginePlay(DominoEngine::choose(dominoEngineAt(['1-0', '6-2', '6-5'], 6, 1), RoomComputerLevel::Medium, dominoEngineRandom(1))))->toBe('6-5 left');
});

it('plays as «Orta»: of the same pips a double first, before the numbers it keeps open (ADR 038 decision 55)', function (): void {
    // `6-2` on the right would leave 4 and 2 open — three of its tiles — and `4-4` on the left 4 and 6, one.
    expect(dominoEnginePlay(DominoEngine::choose(dominoEngineAt(['6-2', '2-0', '2-1', '4-4'], 4, 6), RoomComputerLevel::Medium, dominoEngineRandom(1))))->toBe('4-4 left');
});

it('plays as «Orta»: the end that leaves open the numbers it holds most of (ADR 038 decision 55)', function (): void {
    expect(dominoEnginePlay(DominoEngine::choose(dominoEngineAt(['5-3', '3-1', '3-0'], 5, 3), RoomComputerLevel::Medium, dominoEngineRandom(1))))->toBe('5-3 left')
        ->and(dominoEnginePlay(DominoEngine::choose(dominoEngineAt(['5-3', '5-1', '5-0'], 5, 3), RoomComputerLevel::Medium, dominoEngineRandom(1))))->toBe('5-3 right');
});

it('plays as «Asan»: any of its plays, by its source (ADR 038 decision 55)', function (): void {
    $view = dominoEngineAt(['6-2', '2-0', '2-1', '4-4', '6-6'], 4, 6);
    $chosen = [];

    foreach (range(1, 64) as $seed) {
        $chosen[] = dominoEnginePlay(DominoEngine::choose($view, RoomComputerLevel::Easy, dominoEngineRandom($seed)));
    }

    expect(array_values(array_unique($chosen)))->toEqualCanonicalizing(dominoEngineLegal($view));
});

it('plays as «Orta» at «Çətin» when it may look at no deal, and otherwise sometimes not (ADR 038 decision 55)', function (): void {
    $differ = 0;

    foreach (dominoEnginePositions(20, 3) as $position) {
        $view = dominoEngineView($position['hand'], $position['hand']->turn ?? throw new RuntimeException('No turn.'));
        $medium = dominoEnginePlay(DominoEngine::choose($view, RoomComputerLevel::Medium, dominoEngineRandom(1)));
        Config::set('elifba.rooms.computer.domino.3.deals', 0);

        expect(dominoEnginePlay(DominoEngine::choose($view, RoomComputerLevel::Hard, dominoEngineRandom(1))))->toBe($medium, $position['cite']);

        Config::set('elifba.rooms.computer.domino.3.deals', 8);

        if (dominoEnginePlay(DominoEngine::choose($view, RoomComputerLevel::Hard, dominoEngineRandom(1))) !== $medium) {
            $differ++;
        }
    }

    expect($differ)->toBeGreaterThan(5);
});

it('refuses a view whose seat has no play', function (): void {
    $position = dominoEnginePositions()->current();
    $hand = $position['hand'];
    $waiting = (($hand->turn ?? 0) + 1) % $hand->table->seats();

    DominoEngine::choose(dominoEngineView($hand, $waiting), RoomComputerLevel::Medium, dominoEngineRandom(1));
})->throws(InvalidArgumentException::class);

it('chooses the pinned play at each level with the configured deals: integers and counts, no clock and no hash order, so every machine agrees (ADR 038 decision 55)', function (): void {
    // «Asan», «Orta», «Çətin» from the source `crc32(cite)`; a change of `elifba.rooms.computer.domino` changes «Çətin»'s.
    $pinned = [
        'hands.json two-first-3 · turn 10' => ['3-3 right', '6-5 left', '6-2 left'],
        'hands.json four-later-1 · turn 1' => ['5-3', '6-4', '5-3'],
        'hands.json pairs-later-3 · turn 2' => ['5-4 left', '5-4 left', '4-2 left'],
        'hands.json four-r16-lone-0-0 · turn 12' => ['6-1 right', '6-2 right', '6-1 right'],
        'games.json two-2 · hand 5 · turn 11' => ['4-2 left', '6-4 left', '4-1 left'],
        'games.json three-2 · hand 2 · turn 3' => ['6-6 right', '6-6 right', '5-5 left'],
        'games.json four-1 · hand 1 · turn 11' => ['4-1 right', '6-0 left', '4-1 right'],
        'games.json pairs-1 · hand 2 · turn 1' => ['2-1', '6-6', '4-4'],
        'games.json pairs-2 · hand 3 · turn 5' => ['1-0 left', '3-2 right', '2-2 right'],
        'games.json pairs-3 · hand 6 · turn 7' => ['3-3 left', '6-3 left', '3-3 left'],
    ];
    $hands = [];

    foreach (dominoEnginePositions() as $position) {
        if (isset($pinned[$position['cite']])) {
            $hands[$position['cite']] = $position['hand'];
        }
    }

    expect(RoomComputerLevel::Hard->deals())->toBe(40)
        ->and(array_keys($hands))->toEqualCanonicalizing(array_keys($pinned));

    foreach ($pinned as $cite => $plays) {
        $hand = $hands[$cite];
        $view = dominoEngineView($hand, $hand->turn ?? throw new RuntimeException('No turn.'));

        foreach (RoomComputerLevel::cases() as $index => $level) {
            expect(dominoEnginePlay(DominoEngine::choose($view, $level, dominoEngineRandom(crc32($cite)))))->toBe($plays[$index], "{$cite} · level {$level->value}");
        }
    }
});

it('takes its only play at every level, wherever the judge lists one (ADR 038 decision 55, "As built (Y5)")', function (RoomComputerLevel $level): void {
    $only = [];

    foreach (dominoEnginePositions() as $position) {
        $hand = $position['hand'];
        $view = dominoEngineView($hand, $hand->turn ?? throw new RuntimeException('No turn.'));
        $plays = dominoEngineLegal($view);

        if (count($plays) === 1) {
            expect(dominoEnginePlay(DominoEngine::choose($view, $level, dominoEngineRandom(crc32($position['cite'])))))->toBe($plays[0], $position['cite']);
            $at = $view->line === [] ? 'first' : 'later';
            $only[$at] = ($only[$at] ?? 0) + 1;
        }
    }

    // A hand's first tile under R6 or R7 is the one play, and so is a tile that alone fits.
    expect($only['first'] ?? 0)->toBeGreaterThan(20)
        ->and($only['later'] ?? 0)->toBeGreaterThan(100);
})->with(RoomComputerLevel::cases());

/**
 * Two levels over `$deals` seeded deals at a table, each deal played twice
 * with the levels swapped between the sides — the duplicate format, so a
 * deal's luck falls to both — through the judge alone: every play is the
 * engine's from the view of the seat to move, and `DominoHand` takes it or
 * the test fails. Half the deals open by the deal (R6, R7), half by right
 * (R8 a), where the first tile is a choice. The seeds are the bench's of
 * Y5 (architecture §12 "Domino (Y4–Y6)" → "The computer"), so the rates
 * here are the ones written there.
 *
 * @return array{hands: int, won: array{0: int, 1: int}, points: array{0: int, 1: int}}
 */
function dominoEngineDuel(RoomTable $table, RoomComputerLevel $first, RoomComputerLevel $second, int $deals): array
{
    $levels = [$first, $second];
    $won = [0, 0];
    $points = [0, 0];

    for ($index = 0; $index < $deals; $index++) {
        $try = 0;

        do {
            $deal = DominoDeal::shuffled($table, dominoEngineRandom(1_000_003 * $index + $try++));
        } while ($deal->thrown());

        $right = $index % 2 === 0 ? null : [$index % $table->seats(), RoomOpenerWhy::Finished];

        foreach ([0, 1] as $swap) {
            $hand = DominoHand::open(new Domino101, $deal, 1, $right, 0);
            $ply = 0;

            while (! $hand->over()) {
                $seat = $hand->turn ?? throw new RuntimeException('No turn.');
                $choice = DominoEngine::choose(dominoEngineView($hand, $seat), $levels[($table->sideOf($seat) + $swap) % 2], dominoEngineRandom(crc32("{$index}:{$swap}:{$ply}")));
                $hand = $hand->play($choice['tile'], $choice['end'], ++$ply, false) ?? throw new RuntimeException("Deal {$index}: the judge refused the computer's play.");
            }

            $count = $hand->count ?? throw new RuntimeException("Deal {$index}: no count.");

            if ($count['winner'] !== null) {
                $level = ($count['winner'] + $swap) % 2;
                $won[$level]++;
                $points[$level] += $count['gain'];
            }
        }
    }

    return ['hands' => 2 * $deals, 'won' => $won, 'points' => $points];
}

it('wins more at each level than at the one below, over 300 seeded hands at `two` and at `pairs` (ADR 038 decision 55)', function (RoomTable $table): void {
    // «101» is played to 101 points, so a level beats another by the points
    // of the hands it wins. «Orta» wins about as many hands as «Asan» — a
    // hand goes to who empties first — but sheds the heavy tiles, so it wins
    // more when it wins and gives less when it loses; «Çətin» also wins most
    // hands. The levels come in the bench's order, the lower first, so the
    // rates are the ones written in architecture §12; 300 hands are one
    // sample — with the levels the other way round «Asan» draws other plays
    // and «Orta» won 55 % and 53 % of the hands — so the bounds stand well
    // inside both, and a change that weakens a level fails here.
    $medium = dominoEngineDuel($table, RoomComputerLevel::Easy, RoomComputerLevel::Medium, 150);
    $hard = dominoEngineDuel($table, RoomComputerLevel::Medium, RoomComputerLevel::Hard, 150);

    foreach (['«Asan» against «Orta»' => $medium, '«Orta» against «Çətin»' => $hard] as $pairing => $duel) {
        fwrite(STDERR, sprintf(
            "\n  %s, %s: %d hands — won %d (%.0f %%) to %d (%.0f %%), points %d to %d",
            $table->value, $pairing, $duel['hands'],
            $duel['won'][0], 100 * $duel['won'][0] / $duel['hands'], $duel['won'][1], 100 * $duel['won'][1] / $duel['hands'],
            $duel['points'][0], $duel['points'][1],
        ));
    }

    expect($medium['points'][1])->toBeGreaterThan(intdiv(115 * $medium['points'][0], 100))
        ->and($medium['won'][1])->toBeGreaterThan(intdiv(90 * $medium['won'][0], 100))
        ->and($hard['points'][1])->toBeGreaterThan(2 * $hard['points'][0])
        ->and($hard['won'][1])->toBeGreaterThan(2 * $hard['won'][0]);
})->with([RoomTable::Two, RoomTable::Pairs])->group('slow');

/*
 * «Telefon 365» (ADR 039 decisions 20, 42–44, 26's Y10 row): the computer
 * asks the view's rules, so it plays the second game with the same code —
 * one of the judge's plays at every position, a tile at a listed end or one
 * of `together`; deals of the unseen tiles that agree with what the seat
 * saw, a seat that passed or drew holding no play the rules allow.
 */

/** What a seat of a hand of «Telefon 365» has seen, its account fresh. */
function telefonEngineView(DominoHand $hand, int $seat): DominoView
{
    return new DominoView(
        seat: $seat,
        table: $hand->table,
        hand: $hand->number,
        opener: $hand->opener,
        why: $hand->why,
        turn: $hand->turn,
        tiles: $hand->tiles[$seat],
        line: $hand->line,
        ends: $hand->ends(),
        held: array_map(count(...), $hand->tiles),
        boneyard: count($hand->boneyard),
        drawable: $hand->drawable(),
        closed: $hand->closed(),
        events: $hand->events,
        legal: $hand->turn === $seat ? $hand->legal() : [],
        sides: (new Domino365)->ledger($hand->table->sides())->sides,
        bank: 0,
        phone: $hand->phone,
        arms: $hand->arms,
        sum: $hand->sum(),
        together: $hand->turn === $seat ? $hand->together() : [],
        rules: new Domino365,
    );
}

/**
 * Every `$every`-th position of the oracle's hands and games of «Telefon
 * 365» where a seat is to move, with the acts before it.
 *
 * @return Generator<int, array{cite: string, entry: array<string, mixed>, number: int|null, acts: list<list<string>>, hand: DominoHand}>
 */
function telefonEnginePositions(int $every): Generator
{
    $index = 0;
    $entries = [];

    foreach (TelefonOracle::fixture('hands')['hands'] as $entry) {
        $entries[] = ["hands.json {$entry['id']}", $entry, null, array_map(static fn (array $turn): array => $turn['act'], $entry['turns'])];
    }

    foreach (TelefonOracle::fixture('games')['games'] as $game) {
        foreach ($game['hands'] as $hand) {
            $entries[] = ["games.json {$game['game']} · hand {$hand['hand']}", [...$hand, 'table' => $game['table']], $hand['hand'], $hand['acts']];
        }
    }

    foreach ($entries as [$cite, $entry, $number, $acts]) {
        $hand = TelefonOracle::opened($entry, $number);

        foreach ($acts as $at => $act) {
            if ($hand->turn === null) {
                break;
            }

            if ($act[0] === 'play' && $index++ % $every === 0) {
                yield ['cite' => "{$cite} · act ".($at + 1), 'entry' => $entry, 'number' => $number, 'acts' => array_slice($acts, 0, $at), 'hand' => $hand];
            }

            $hand = TelefonOracle::act($hand, $act, $at + 1) ?? throw new RuntimeException("{$cite}: the judge refused act ".($at + 1).'.');
        }
    }
}

/**
 * The plays a view of «Telefon 365» lists — a tile at an end as `tile end`,
 * several doubles as their pairs joined by `+` — and a choice in the same
 * words.
 *
 * @return list<string>
 */
function telefonEngineOptions(DominoView $view): array
{
    $options = dominoEngineLegal($view);

    foreach ($view->together as $play) {
        $options[] = implode(' + ', array_map(static fn (array $pair): string => "{$pair['tile']->name()} {$pair['end']}", $play));
    }

    return $options;
}

/** @param  array{tile: DominoTile, end: string|null}|list<array{tile: DominoTile, end: string}>  $choice */
function telefonEngineChoice(array $choice): string
{
    return array_is_list($choice)
        ? implode(' + ', array_map(static fn (array $pair): string => "{$pair['tile']->name()} {$pair['end']}", $choice))
        : dominoEnginePlay($choice);
}

it('plays «Telefon 365» with one of the judge\'s plays — a tile at a listed end, or a play of several doubles — at every level (ADR 039 decisions 20, 44)', function (RoomComputerLevel $level): void {
    // «Çətin» looks at a few deals here; how many changes which play, never whether it is one.
    Config::set('elifba.rooms.computer.domino_365.3.deals', 2);
    $chose = 0;
    $together = 0;

    foreach (telefonEnginePositions($level === RoomComputerLevel::Hard ? 9 : 2) as $position) {
        $hand = $position['hand'];
        $view = telefonEngineView($hand, $hand->turn ?? throw new RuntimeException('No turn.'));
        $choice = DominoEngine::choose($view, $level, dominoEngineRandom(crc32($position['cite'])));

        expect(telefonEngineChoice($choice))->toBeIn(telefonEngineOptions($view), $position['cite'])
            ->and(DominoGame::played($hand, DominoAct::play(0, DominoEngine::path($choice), 1, true)))->not->toBeNull($position['cite']);
        $chose++;
        $together += array_is_list($choice) ? 1 : 0;
    }

    expect($chose)->toBeGreaterThan(250);

    // «Orta» takes what scores most at once: a play of several doubles where one scores more than any tile.
    if ($level === RoomComputerLevel::Medium) {
        expect($together)->toBeGreaterThan(0);
    }
})->with(RoomComputerLevel::cases());

it('reads «Telefon 365»\'s count of deals under its own key, and «101»\'s stays its own (ADR 039 decision 44)', function (): void {
    expect(RoomComputerLevel::Hard->deals())->toBe(40)
        ->and(RoomComputerLevel::Hard->deals((new Domino365)->computer()))->toBe(Config::integer('elifba.rooms.computer.domino_365.3.deals'))
        ->and(RoomComputerLevel::Medium->deals((new Domino365)->computer()))->toBe(0)
        ->and((new Domino101)->computer())->toBe('domino');
});

it('deals the tiles a seat of «Telefon 365» has not seen only in ways the judge, given the same acts, shows it exactly as it saw them (ADR 039 decision 43)', function (): void {
    $checked = 0;

    foreach (telefonEnginePositions(7) as $position) {
        $hand = $position['hand'];
        $seat = $hand->turn ?? throw new RuntimeException('No turn.');
        $view = telefonEngineView($hand, $seat);
        $unseen = DominoUnseen::of($view);
        $random = dominoEngineRandom(crc32($position['cite']));

        foreach (range(1, 2) as $try) {
            $cite = "{$position['cite']} · deal {$try}";
            $deal = $unseen->deal($random);
            $entry = $position['entry'];
            $replay = DominoHand::open(
                new Domino365,
                DominoDeal::set($hand->table, array_map(DominoTile::names(...), $deal['dealt']), DominoTile::names($deal['stock'])),
                $hand->number,
                ($entry['first'] ?? false) ? null : Domino::rightOf($entry['right']),
                0,
            );

            foreach ($position['acts'] as $at => $act) {
                $replay = TelefonOracle::act($replay, $act, $at + 1) ?? throw new RuntimeException("{$cite}: the judge refused act ".($at + 1).' of the guessed deal.');
            }

            $seen = static fn (DominoView $seen): array => [...dominoEngineSeen($seen), 'rules' => null, 'together' => array_map(static fn (array $play): array => array_map(static fn (array $pair): string => "{$pair['tile']->name()} {$pair['end']}", $play), $seen->together)];

            expect($seen(telefonEngineView($replay, $seat)))->toEqual($seen($view), $cite)
                ->and(array_map(static fn (array $tiles): array => Domino::canon(DominoTile::names($tiles)), $deal['hands']))
                ->toBe(array_map(static fn (array $tiles): array => Domino::canon(DominoTile::names($tiles)), $replay->tiles), "{$cite} · the hands now");
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(600);
});
