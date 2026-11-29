<?php

use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoTile;
use Tests\Support\Domino;
use Tests\Support\Telefon;

/*
 * A game of «Telefon 365» replayed from its acts (docs/architecture.md §12
 * "Telefon 365", ADR 039 decisions 9, 12, 18, T23–T27, readings 2 and 19):
 * a play's points written to the account inside the hand, a knockout that
 * ends the game before its hand is counted, a void first hand, and the
 * forms a play's `path` may take. The hands are `Domino365RulesTest`'s.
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
