<?php

use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Domain\Rooms\Support\Domino\DominoPlaces;
use App\Domain\Rooms\Support\Domino\DominoTile;
use App\Domain\Rooms\Support\RoomSeed;
use Illuminate\Support\Facades\Config;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/*
 * The face-down pile (docs/architecture.md §12 "Tiles taken face down",
 * ADR 038 decisions 108–119 and 131): 28 places, the layout the deal's own
 * source cuts, a salt of its own, and a seal that is the SHA-256 of the
 * opened text — held here by a vector worked out by hand, outside PHP.
 */

/** The 28 tiles from the highest to the lowest, a layout written out by hand. */
const PILE_DOWNWARD = ['6-6', '6-5', '6-4', '6-3', '6-2', '6-1', '6-0', '5-5', '5-4', '5-3', '5-2', '5-1', '5-0', '4-4', '4-3', '4-2', '4-1', '4-0', '3-3', '3-2', '3-1', '3-0', '2-2', '2-1', '2-0', '1-1', '1-0', '0-0'];

/** A pile at `two` laid from the downward layout with the salt 00 01 … 1f. */
function pileDownward(): DominoPile
{
    $deal = DominoDeal::set(RoomTable::Two, [array_slice(PILE_DOWNWARD, 0, 7), array_slice(PILE_DOWNWARD, 7, 7)], array_slice(PILE_DOWNWARD, 14));

    return DominoPile::laid($deal, implode('', array_map(chr(...), range(0, 31))), 1, 0, 1_000, 0);
}

it('lays the 28 tiles, each once, one in each of 28 places, place 1 the first of the layout (ADR 038 decision 108)', function (RoomTable $table): void {
    $deal = DominoDeal::source($table, 77)(3, 1);
    $pile = DominoPile::laid($deal, str_repeat("\0", 32), 3, 1, 0, 0);
    $tiles = array_map($pile->tileAt(...), range(1, DominoPile::PLACES));

    expect(DominoPile::PLACES)->toBe(28)
        ->and(DominoTile::names($tiles))->toHaveCount(28)
        ->and(array_unique(DominoTile::names($tiles)))->toHaveCount(28)
        ->and($pile->free())->toBe(range(1, 28))
        ->and(fn () => $pile->tileAt(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $pile->tileAt(29))->toThrow(InvalidArgumentException::class);
})->with([RoomTable::Two, RoomTable::Three, RoomTable::Four, RoomTable::Pairs]);

it('lays the very list DominoDeal::shuffled() cuts, for the same source (ADR 038 decision 109)', function (RoomTable $table): void {
    foreach ([[1, 1, 0], [42, 2, 0], [42, 2, 3], [9_999, 17, 1]] as [$seed, $hand, $try]) {
        $deal = DominoDeal::shuffled($table, RoomSeed::deal($seed, $hand, $try));
        $pile = DominoPile::laid(DominoDeal::source($table, $seed)($hand, $try), DominoPile::salts($seed)($hand, $try), $hand, $try, 0, 0);
        $expected = RoomSeed::deal($seed, $hand, $try)->shuffleArray(array_values(DominoTile::all()));

        expect(DominoTile::names(array_map($pile->tileAt(...), range(1, 28))))->toBe(DominoTile::names($expected))
            ->and(DominoTile::names(array_map($pile->tileAt(...), range(1, 28))))->toBe(DominoTile::names([...array_merge(...$deal->hands), ...$deal->boneyard]));
    }
})->with([RoomTable::Two, RoomTable::Pairs]);

it('gives the same seed, hand and try the same layout, salt and seal, and another app key others (ADR 038 decisions 109, 118)', function (): void {
    $pile = static fn (): DominoPile => DominoPile::laid(DominoDeal::source(RoomTable::Three, 31)(2, 0), DominoPile::salts(31)(2, 0), 2, 0, 0, 0);
    $first = $pile();
    $again = $pile();

    expect($again->text())->toBe($first->text())
        ->and($again->seal())->toBe($first->seal())
        ->and($first->saltHex())->toMatch('/^[0-9a-f]{64}$/')
        ->and($first->seal())->toMatch('/^[0-9a-f]{64}$/');

    Config::set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    $other = $pile();

    expect($other->saltHex())->not->toBe($first->saltHex())
        ->and(DominoTile::names(array_map($other->tileAt(...), range(1, 28))))->not->toBe(DominoTile::names(array_map($first->tileAt(...), range(1, 28))))
        ->and($other->seal())->not->toBe($first->seal());
});

it('gives no two piles of a game the same salt, nor a salt the deal\'s source gives (ADR 038 decision 118)', function (): void {
    $salts = [];

    foreach (range(1, 30) as $hand) {
        foreach (range(0, 3) as $try) {
            $salts[] = bin2hex(DominoPile::salts(5)($hand, $try));

            expect(bin2hex(DominoPile::salts(5)($hand, $try)))->not->toBe(bin2hex(RoomSeed::deal(5, $hand, $try)->getBytes(32)));
        }
    }

    expect(array_unique($salts))->toHaveCount(120)
        ->and(strlen(DominoPile::salts(5)(1, 0)))->toBe(32);
});

it('seals the opened text: the salt in hexadecimal, then the 28 names, single spaces between (ADR 038 decision 118, a vector by hand)', function (): void {
    $pile = pileDownward();

    expect($pile->text())->toBe('000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f '.implode(' ', PILE_DOWNWARD))
        ->and($pile->saltHex())->toBe('000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f')
        // printf '%s' "<the text>" | shasum -a 256
        ->and($pile->seal())->toBe('2da51752711e15f199c0cfe309738523082ea6774bcee0904861ed010fe732a0')
        ->and($pile->tileAt(1)->name())->toBe('6-6')
        ->and($pile->tileAt(28)->name())->toBe('0-0');
});

it('keeps the seal of a pile from its laying through every take (ADR 038 decision 118)', function (): void {
    $pile = pileDownward();
    $seal = $pile->seal();

    foreach (range(1, 14) as $index => $place) {
        $pile = $pile->took($place, $index % 2, false, 1_000 + $index, true);

        expect($pile->seal())->toBe($seal);
    }

    $pile = $pile->took(20, 0, true, 2_000, false);

    expect($pile->seal())->toBe($seal);
});

it('refuses a pile that is not the 28 tiles each once with a salt of 32 bytes', function (): void {
    $deal = DominoDeal::source(RoomTable::Two, 1)(1, 0);

    expect(fn () => DominoPile::laid($deal, str_repeat("\0", 31), 1, 0, 0, 0))->toThrow(InvalidArgumentException::class);
});

it('takes a place once, at the deal for a seat up to seven, and stands the deal as the taps made it (ADR 038 decisions 110, 111)', function (): void {
    $pile = pileDownward();
    $order = [[0, 28], [1, 1], [0, 2], [1, 27], [0, 3], [1, 26], [0, 4], [1, 25], [0, 5], [1, 24], [0, 6], [1, 23], [0, 7], [1, 22]];

    foreach ($order as $index => [$seat, $place]) {
        expect($pile->complete())->toBeFalse();

        $pile = $pile->took($place, $seat, $index === 3, 1_000 + $index, true);
    }

    expect($pile->complete())->toBeTrue()
        ->and($pile->completeMs)->toBe(1_013)
        ->and($pile->doneMs)->toBe([0 => 1_012, 1 => 1_013])
        ->and($pile->held(0))->toBe(7)
        ->and($pile->held(1))->toBe(7)
        ->and($pile->by[28])->toBe(0)
        ->and($pile->stoodIn)->toBe([27 => true])
        ->and($pile->free())->toBe([8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21])
        ->and(fn () => $pile->took(1, 0, false, 2_000, false))->toThrow(LogicException::class)
        ->and(fn () => $pile->took(8, 2, false, 2_000, false))->toThrow(LogicException::class);

    $deal = $pile->deal();

    // Each seat's tiles in the order it took them; the boneyard the places nobody took, in their order.
    expect(DominoTile::names($deal->hands[0]))->toBe(['0-0', '6-5', '6-4', '6-3', '6-2', '6-1', '6-0'])
        ->and(DominoTile::names($deal->hands[1]))->toBe(['6-6', '1-0', '1-1', '2-0', '2-1', '2-2', '3-0'])
        ->and(DominoTile::names($deal->boneyard))->toBe(array_slice(PILE_DOWNWARD, 7, 14));
});

it('throws a complete deal for R4\'s reasons alone (ADR 038 decision 114)', function (): void {
    $pile = pileDownward();

    expect(fn () => $pile->threw([['seat' => 0, 'doubles' => 5]]))->toThrow(LogicException::class)
        ->and(fn () => $pile->deal())->toThrow(LogicException::class);

    foreach ([1, 8, 2, 9, 3, 10, 4, 11, 5, 12, 6, 13, 7, 14] as $index => $place) {
        $pile = $pile->took($place, $index % 2, false, $index, true);
    }

    expect(fn () => $pile->threw([]))->toThrow(LogicException::class)
        ->and($pile->deal()->reasons())->toBe([['seat' => 0, 'number' => 6, 'tiles' => 6], ['seat' => 1, 'number' => 5, 'tiles' => 5]])
        ->and($pile->threw($pile->deal()->reasons())->thrown)->toBe($pile->deal()->reasons())
        ->and($pile->threw($pile->deal()->reasons())->seal())->toBe($pile->seal());
});

it('chooses the server\'s places from their numbers and a source alone (ADR 038 decisions 113, 117, 136)', function (): void {
    $chosen = static fn (int $seed): array => DominoPlaces::chosen([3, 5, 8, 13, 21], 3, new Randomizer(new Xoshiro256StarStar($seed)));

    expect($chosen(1))->toBe($chosen(1))
        ->and($chosen(1))->toHaveCount(3)
        ->and(array_diff($chosen(1), [3, 5, 8, 13, 21]))->toBe([])
        ->and(array_unique($chosen(1)))->toHaveCount(3)
        ->and(DominoPlaces::chosen([3, 5], 0, new Randomizer(new Xoshiro256StarStar(1))))->toBe([])
        ->and(fn () => DominoPlaces::chosen([3, 5], 3, new Randomizer(new Xoshiro256StarStar(1))))->toThrow(InvalidArgumentException::class);

    $method = new ReflectionMethod(DominoPlaces::class, 'chosen');

    // Numbers, a count and a source — no layout, no hand, no view.
    expect(array_map(static fn (ReflectionParameter $parameter): string => (string) $parameter->getType(), $method->getParameters()))->toBe(['array', 'int', 'Random\\Randomizer']);
});
