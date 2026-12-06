<?php

use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoEngine;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoTile;
use App\Domain\Rooms\Support\Domino\DominoView;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Tests\Support\Domino;
use Tests\Support\DominoRooms;
use Tests\Support\Telefon;

/*
 * What one seat has seen (docs/architecture.md §12 "Domino", ADR 038
 * decisions 9 and 54): its own tiles, the line, the counts, every play,
 * draw and pass by seat, the account — and no field for another seat's
 * tile, the boneyard's order or the seed. Two games that differ only in
 * tiles a seat has not seen give that seat an equal view, and so the same
 * choice of the computer at every level: deciding from a view alone (Y5),
 * it cannot peek.
 */

/**
 * A game at a table from one deal, after its first `$plays`, a second apart.
 *
 * @param  list<string>  $plays
 */
function dominoSeen(RoomTable $table, DominoDeal $deal, array $plays): DominoGame
{
    return Domino::game($table, Domino::source([1 => $deal]), Domino::acts($plays, 0, Domino::STARTS), Domino::STARTS + count($plays) * 1_000);
}

it('holds nothing but what a seat has seen: no field for another seat\'s tile, the boneyard\'s order or the seed (ADR 038 decision 54)', function (): void {
    $fields = array_map(
        static fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(DominoView::class))->getProperties(),
    );

    // ADR 039 decision 43: from Y10 the telephone, its arms, the ends' sum, the seat's plays of several
    // doubles and the game's rules, which hold nothing of a game.
    expect($fields)->toBe(['seat', 'table', 'hand', 'opener', 'why', 'turn', 'tiles', 'line', 'ends', 'held', 'boneyard', 'drawable', 'closed', 'events', 'legal', 'sides', 'bank', 'phone', 'arms', 'sum', 'together', 'rules']);

    foreach ((new ReflectionClass(DominoView::class))->getProperties() as $property) {
        expect((string) $property->getType())->not->toContain('Deal')->not->toContain('Hand')->not->toContain('Game');
    }
});

it('gives a seat its own tiles, every seat\'s count and the boneyard\'s, and a draw as a count (ADR 038 decision 54)', function (): void {
    $deal = Domino::deal(RoomTable::Two, [
        ['1-1', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'],
        ['0-0', '2-0', '3-0', '2-2', '3-2', '4-2', '6-6'],
    ], ['4-0', '5-0', '6-0', '3-1']);
    $game = dominoSeen(RoomTable::Two, $deal, ['1-1']);
    $mine = $game->view(0);
    $theirs = $game->view(1);

    expect(DominoTile::names($mine->tiles))->toBe(['6-5', '6-4', '5-4', '6-3', '5-3', '4-3'])
        ->and($mine->held)->toBe([6, 11])
        ->and($mine->boneyard)->toBe(10)
        ->and($mine->drawable)->toBe(8)
        ->and($mine->turn)->toBe(1)
        ->and($mine->legal)->toBe([])
        ->and($mine->events[1])->toBe(['seat' => 1, 'kind' => 'draw', 'tile' => null, 'end' => null, 'count' => 4])
        ->and($mine->ends)->toBe(['left' => 1, 'right' => 1])
        ->and($mine->side())->toBe(0)
        ->and(DominoTile::names($theirs->tiles))->toBe(['0-0', '2-0', '3-0', '2-2', '3-2', '4-2', '6-6', '4-0', '5-0', '6-0', '3-1'])
        ->and(DominoTile::names(array_column($theirs->legal, 'tile')))->toBe(['3-1']);
});

it('gives a seat an equal view of two games whose boneyards differ in tiles it has not seen (ADR 038 decisions 9, 54)', function (): void {
    $hands = [
        ['1-1', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'],
        ['0-0', '2-0', '3-0', '2-2', '3-2', '4-2', '6-6'],
    ];
    // Seat 1 draws two in both — a different pair — and the rest of the
    // boneyard lies in another order.
    $one = dominoSeen(RoomTable::Two, Domino::deal(RoomTable::Two, $hands, ['4-0', '2-1', '5-5', '3-3']), ['1-1']);
    $other = dominoSeen(RoomTable::Two, Domino::deal(RoomTable::Two, $hands, ['5-0', '3-1', '3-3', '5-5']), ['1-1']);

    expect($one->view(0))->toEqual($other->view(0))
        ->and($one->view(1))->not->toEqual($other->view(1));
});

it('gives a seat an equal view of two games whose other hands differ in tiles it has not seen, play after play (ADR 038 decisions 9, 54)', function (): void {
    $hands = static fn (string $one, string $three): array => [
        ['5-0', '0-0', '4-1', '4-0', '5-3', '4-3', '6-0'],
        ['6-3', $one, '3-1', '1-0', '3-0', '6-2', '2-0'],
        ['4-2', '5-1', '1-1', '4-4', '6-5', '2-1', '6-1'],
        ['3-3', '3-2', $three, '5-2', '5-4', '6-4', '2-2'],
    ];
    $plays = ['1-1', '4-1 left', '3-1 right', '4-4 left', '3-3 right', '4-3 right', '4-2 left', '3-2 left', '4-0 right', '1-0 right', '2-1 right', '2-2 right', '5-3 left', '2-0 right', '5-1 left'];
    $one = Domino::deal(RoomTable::Pairs, $hands('6-6', '5-5'));
    $other = Domino::deal(RoomTable::Pairs, $hands('5-5', '6-6'));

    foreach (range(0, count($plays)) as $count) {
        $a = dominoSeen(RoomTable::Pairs, $one, array_slice($plays, 0, $count));
        $b = dominoSeen(RoomTable::Pairs, $other, array_slice($plays, 0, $count));

        expect($a->ply)->toBe($count)
            ->and($b->ply)->toBe($count)
            ->and($a->view(0))->toEqual($b->view(0))
            ->and($a->view(2))->toEqual($b->view(2))
            ->and($a->view(1))->not->toEqual($b->view(1))
            ->and($a->view(3))->not->toEqual($b->view(3));
    }
});

it('gives the seats that did not draw an equal view of two games where another seat drew in another order (ADR 038 decisions 9, 54)', function (): void {
    $hands = [
        ['2-0', '5-4', '5-2', '5-1', '6-0', '5-3', '3-0'],
        ['6-1', '4-4', '4-1', '4-0', '3-1', '6-3', '0-0'],
        ['4-3', '5-0', '6-2', '2-1', '6-6', '2-2', '3-3'],
    ];
    $plays = ['2-2', '2-0 left', '0-0 left', '5-0 left', '5-2 right', '6-5 left', '6-6 left', '5-4 right', '4-1 right', '6-2 left', '5-1 right', '4-2 left', '4-3 left', '5-3 left', '5-5 left'];
    $one = Domino::deal(RoomTable::Three, $hands, ['6-4', '4-2', '6-5', '5-5', '3-2', '1-0', '1-1']);
    $other = Domino::deal(RoomTable::Three, $hands, ['4-2', '6-4', '6-5', '5-5', '1-1', '3-2', '1-0']);

    foreach ([5, 6, 11, 15] as $count) {
        $a = dominoSeen(RoomTable::Three, $one, array_slice($plays, 0, $count));
        $b = dominoSeen(RoomTable::Three, $other, array_slice($plays, 0, $count));

        expect($a->view(0))->toEqual($b->view(0))
            ->and($a->view(2))->toEqual($b->view(2));

        // Seat 1 holds both tiles it drew in another order until it plays `4-2`.
        if ($count < 12) {
            expect($a->view(1))->not->toEqual($b->view(1));
        }
    }
});

it('gives the same choice at every level in two games that differ only in tiles the seat to move has not seen (ADR 038 decisions 9, 54–55)', function (RoomComputerLevel $level): void {
    // The two pairs of games above: seats 1 and 3 hold `6-6` and `5-5` the
    // other way round; seat 1 drew the same tiles in another order.
    $pairs = static fn (string $one, string $three): array => [
        ['5-0', '0-0', '4-1', '4-0', '5-3', '4-3', '6-0'],
        ['6-3', $one, '3-1', '1-0', '3-0', '6-2', '2-0'],
        ['4-2', '5-1', '1-1', '4-4', '6-5', '2-1', '6-1'],
        ['3-3', '3-2', $three, '5-2', '5-4', '6-4', '2-2'],
    ];
    $three = [
        ['2-0', '5-4', '5-2', '5-1', '6-0', '5-3', '3-0'],
        ['6-1', '4-4', '4-1', '4-0', '3-1', '6-3', '0-0'],
        ['4-3', '5-0', '6-2', '2-1', '6-6', '2-2', '3-3'],
    ];
    $games = [
        [RoomTable::Pairs, Domino::deal(RoomTable::Pairs, $pairs('6-6', '5-5')), Domino::deal(RoomTable::Pairs, $pairs('5-5', '6-6')), [0, 2],
            ['1-1', '4-1 left', '3-1 right', '4-4 left', '3-3 right', '4-3 right', '4-2 left', '3-2 left', '4-0 right', '1-0 right', '2-1 right', '2-2 right', '5-3 left', '2-0 right', '5-1 left']],
        [RoomTable::Three, Domino::deal(RoomTable::Three, $three, ['6-4', '4-2', '6-5', '5-5', '3-2', '1-0', '1-1']), Domino::deal(RoomTable::Three, $three, ['4-2', '6-4', '6-5', '5-5', '1-1', '3-2', '1-0']), [0, 2],
            ['2-2', '2-0 left', '0-0 left', '5-0 left', '5-2 right', '6-5 left', '6-6 left', '5-4 right', '4-1 right', '6-2 left', '5-1 right', '4-2 left', '4-3 left', '5-3 left', '5-5 left']],
    ];
    $chose = 0;

    foreach ($games as [$table, $one, $other, $blind, $plays]) {
        foreach (range(0, count($plays) - 1) as $count) {
            $a = dominoSeen($table, $one, array_slice($plays, 0, $count));
            $b = dominoSeen($table, $other, array_slice($plays, 0, $count));
            $seat = $a->turn();

            if (! in_array($seat, $blind, true)) {
                continue;
            }

            $seed = 1_009 * $count + $seat;

            expect($a->view($seat))->toEqual($b->view($seat), "{$table->value} · ply {$count}")
                ->and(DominoEngine::choose($a->view($seat), $level, new Randomizer(new Xoshiro256StarStar($seed))))
                ->toBe(DominoEngine::choose($b->view($seat), $level, new Randomizer(new Xoshiro256StarStar($seed))), "{$table->value} · ply {$count}");
            $chose++;
        }
    }

    expect($chose)->toBeGreaterThan(10);
})->with(RoomComputerLevel::cases());

it('gives a seat of «Telefon 365» the telephone, its arms, the sum, its own plays of several doubles and the rules — and an equal view, and the same choice, in two games that differ only in tiles it has not seen (ADR 039 decisions 12, 26, 43)', function (RoomComputerLevel $level): void {
    // Seats 1 and 3 hold `6-6` and `5-5` the other way round; seats 0 and 2 cannot tell the games apart.
    $hands = static fn (string $one, string $three): array => [
        ['5-0', '0-0', '4-1', '4-0', '5-3', '4-3', '6-0'],
        ['6-3', $one, '3-1', '1-0', '3-0', '6-2', '2-0'],
        ['4-2', '5-1', '1-1', '4-4', '6-5', '2-1', '6-1'],
        ['3-3', '3-2', $three, '5-2', '5-4', '6-4', '2-2'],
    ];
    $one = Domino::source([1 => Domino::deal(RoomTable::Pairs, $hands('6-6', '5-5'))]);
    $other = Domino::source([1 => Domino::deal(RoomTable::Pairs, $hands('5-5', '6-6'))]);
    $acts = [];
    $at = Domino::STARTS;
    $chose = 0;
    $phoned = false;

    for ($step = 0; $step < 28; $step++) {
        $a = Telefon::game(RoomTable::Pairs, $one, $acts, $at);
        $b = Telefon::game(RoomTable::Pairs, $other, $acts, $at);
        $seat = $a->turn();

        if ($seat === null || $b->turn() !== $seat) {
            break;
        }

        if (in_array($seat, [0, 2], true)) {
            $seed = 1_009 * $step + $seat;

            expect($a->view($seat))->toEqual($b->view($seat), "ply {$step}")
                ->and($a->view($seat)->rules)->toBeInstanceOf(Domino365::class)
                ->and(DominoEngine::choose($a->view($seat), $level, new Randomizer(new Xoshiro256StarStar($seed))))
                ->toBe(DominoEngine::choose($b->view($seat), $level, new Randomizer(new Xoshiro256StarStar($seed))), "ply {$step}");
            $chose++;
        }

        $view = $a->view($seat);
        $phoned = $phoned || $view->phone !== null;

        expect($view->sum)->toBe(array_sum($a->hand()?->counts() ?? []))
            ->and($view->together)->toBe($a->together())
            ->and($view->arms)->toBe($a->hand()?->arms ?? []);

        // The seat plays its scripted play; one of the doubles that differ ends the twins.
        $path = DominoRooms::firstPlay($a->hand() ?? throw new RuntimeException('A hand.'));

        if (in_array($path[0], ['6-6', '5-5'], true)) {
            break;
        }

        $at = (int) $a->sinceMs() + 1_000;
        $acts[] = DominoAct::play($a->ply, $path, $at);
    }

    expect($chose)->toBeGreaterThan(4)
        ->and($phoned)->toBeTrue();
})->with(RoomComputerLevel::cases());

it('gives a seat one view and the computer one choice in two games taken by hand that differ only under places the seat has not taken (ADR 038 decisions 116, 139; Y13)', function (RoomComputerLevel $level): void {
    // The pairs games above, taken by hand: their piles differ in places 9 and 24 alone — seat 1's and seat 3's.
    $pairs = static fn (string $one, string $three): DominoDeal => Domino::deal(RoomTable::Pairs, [
        ['5-0', '0-0', '4-1', '4-0', '5-3', '4-3', '6-0'],
        ['6-3', $one, '3-1', '1-0', '3-0', '6-2', '2-0'],
        ['4-2', '5-1', '1-1', '4-4', '6-5', '2-1', '6-1'],
        ['3-3', '3-2', $three, '5-2', '5-4', '6-4', '2-2'],
    ]);
    $takes = Domino::takes(RoomTable::Pairs, 0, Domino::STARTS);
    $stands = Domino::STARTS + 27 * 10;
    $plays = Domino::acts(['1-1', '4-1 left', '3-1 right', '4-4 left', '3-3 right', '4-3 right', '4-2 left', '3-2 left', '4-0 right', '1-0 right', '2-1 right', '2-2 right', '5-3 left', '2-0 right', '5-1 left'], 28, $stands);
    $acts = [...$takes, ...$plays];
    $game = static fn (DominoDeal $deal, int $count): DominoGame => Domino::byHand(RoomTable::Pairs, Domino::source([1 => $deal]), array_slice($acts, 0, $count), $count === 0 ? Domino::STARTS : $acts[$count - 1]->actedMs + 1);
    $chose = 0;

    foreach (range(0, count($acts) - 1) as $count) {
        $a = $game($pairs('6-6', '5-5'), $count);
        $b = $game($pairs('5-5', '6-6'), $count);

        expect($a->pile?->seal())->not->toBe($b->pile?->seal());

        foreach ([0, 2] as $seat) {
            expect($a->view($seat))->toEqual($b->view($seat), "seat {$seat} · act {$count}");
        }

        $seat = $a->turn();

        if (in_array($seat, [0, 2], true)) {
            $seed = 1_009 * $count + $seat;

            expect(DominoEngine::choose($a->view($seat), $level, new Randomizer(new Xoshiro256StarStar($seed))))
                ->toBe(DominoEngine::choose($b->view($seat), $level, new Randomizer(new Xoshiro256StarStar($seed))), "act {$count}");
            $chose++;
        }
    }

    expect($chose)->toBeGreaterThan(5);
})->with(RoomComputerLevel::cases());

it('gives a seat in the deal a view of the hand being dealt: no tile, each seat\'s count of places, nobody to move (ADR 038 decision 139)', function (): void {
    $game = Domino::byHand(RoomTable::Three, DominoDeal::source(RoomTable::Three, 5), array_slice(Domino::takes(RoomTable::Three, 0, Domino::STARTS), 0, 8), Domino::STARTS + 100);
    $view = $game->view(1);

    expect([$view->hand, $view->turn, $view->tiles, $view->line, $view->held, $view->boneyard, $view->drawable, $view->events, $view->legal, $view->together])
        ->toBe([1, null, [], [], [3, 3, 2], 0, 0, [], [], []]);
});
