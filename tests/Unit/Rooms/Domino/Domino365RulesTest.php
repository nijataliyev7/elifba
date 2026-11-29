<?php

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\Domino\DominoRules;
use App\Domain\Rooms\Support\Domino\DominoTally;
use App\Domain\Rooms\Support\Domino\DominoTile;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Tests\Support\Domino;
use Tests\Support\Telefon;
use Tests\Support\TelefonOracle;

/*
 * The judge of a hand of «Telefon 365» (docs/architecture.md §12 "Telefon
 * 365", ADR 039 decisions 4–6 and 8–10): one case for each rule T1–T22 and
 * for each reading of decision 5 that a hand holds, named by it; the
 * account's T23–T28 are `DominoTallyTest`'s and a game's
 * `Domino365GameTest`'s. Written from ADR 039 and ADR 038 alone; the
 * oracle's fixtures are read at the end (`TelefonOracle`).
 *
 * Positions are set by hand, or were met in games the judge played with
 * itself and are written down here with their deal, every play and what
 * the case holds of them, counted by hand from the rules — never the
 * judge's own answer copied back.
 */

/** Two seats, the app's tutorial hand (decision 6, `tut`): seat 0 holds `3-2` and opens the game's first hand with it. */
function telefonTut(): DominoHand
{
    return Telefon::first(Telefon::tut());
}

/** Two seats, a later hand: seat 0 opens `3-3`, seat 1 covers one side, seat 0 the other — `3-3` is the telephone — and the row's left end comes to show 3. */
function telefonPhone(): DominoHand
{
    return Telefon::later(Domino::deal(RoomTable::Two, [
        ['3-3', '3-2', '4-3', '0-0', '5-5', '6-0', '5-0'],
        ['3-1', '4-1', '6-3', '1-1', '2-0', '6-2', '5-4'],
    ]));
}

/** Four seats (a game the judge played): `0-0` is the telephone, `5-5` lies at the left while the right shows 5; seat 3 to move. */
function telefonFive(): DominoHand
{
    return Telefon::play(Telefon::later(Domino::deal(RoomTable::Four, [
        ['3-2', '5-4', '5-1', '5-2', '5-3', '6-1', '1-1'],
        ['2-1', '2-0', '3-0', '5-0', '3-3', '6-3', '2-2'],
        ['4-3', '6-6', '0-0', '4-1', '6-2', '6-4', '5-5'],
        ['3-1', '4-4', '4-0', '4-2', '1-0', '6-0', '6-5'],
    ]), 2), '0-0', '4-0 left', '5-4 left', '5-0 right', '5-5 left');
}

/** Four seats, a game's first hand (a game the judge played): `5-5` lies at the left with one side covered while the right shows 5; seat 0 to move. */
function telefonFivePhone(): DominoHand
{
    return Telefon::play(Telefon::first(Domino::deal(RoomTable::Four, [
        ['3-1', '5-0', '2-2', '6-4', '6-5', '4-0', '5-3'],
        ['2-1', '4-4', '6-3', '6-1', '2-0', '4-1', '3-0'],
        ['6-2', '6-0', '3-3', '1-0', '4-3', '3-2', '6-6'],
        ['5-5', '4-2', '1-1', '5-4', '0-0', '5-2', '5-1'],
    ])), '3-2', '5-2 right', '5-3 left', '5-5 left');
}

/** Two seats (a game the judge played): seat 0 holds `5-0` alone; `3-3` is the telephone, `5-5` at the left and the right shows 5. */
function telefonFiveLast(): DominoHand
{
    return Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [
        ['5-0', '2-2', '6-4', '3-3', '5-1', '4-1', '2-0'],
        ['4-0', '4-2', '5-2', '6-3', '5-5', '3-2', '6-0'],
    ], ['6-5', '2-1', '5-4', '4-4', '4-3', '5-3', '3-1', '6-6', '0-0', '6-1', '1-1', '3-0', '6-2', '1-0'])), '3-3', '6-3 left', '6-4 left', '4-2 left', '2-0 left', '4-0 left', '4-1 left', '3-2 right', '5-1 left', '5-5 left', '2-2 right', '5-2 right');
}

/** Four seats (a game the judge played): the left shows 6, the right 3; seat 0 holds `6-6` and `6-3`. */
function telefonClosing(): DominoHand
{
    return Telefon::play(Telefon::later(Domino::deal(RoomTable::Four, [
        ['2-1', '5-3', '6-6', '6-3', '4-2', '5-5', '4-1'],
        ['4-0', '1-0', '1-1', '3-2', '5-4', '5-0', '6-5'],
        ['6-0', '2-2', '5-2', '6-1', '2-0', '4-3', '3-1'],
        ['3-0', '5-1', '6-4', '3-3', '4-4', '6-2', '0-0'],
    ])), '5-3', '5-0 left', '3-1 right', '3-0 left', '2-1 right', '3-2 right', '4-3 left', '6-4 left');
}

/** Four seats, or pairs (a game the judge played): before seat 0 plays `6-6` at the left, which leaves every seat without an allowed play. */
function telefonBlocked(RoomTable $table = RoomTable::Four): DominoHand
{
    return Telefon::play(Telefon::later(Domino::deal($table, [
        ['6-6', '2-0', '5-3', '4-0', '4-4', '5-1', '3-0'],
        ['4-3', '6-1', '2-2', '6-4', '3-3', '6-2', '1-1'],
        ['6-0', '1-0', '6-5', '2-1', '0-0', '4-2', '5-4'],
        ['3-2', '3-1', '6-3', '5-0', '4-1', '5-5', '5-2'],
    ]), 3), '5-0', '2-0 right', '6-2 right', '6-5 left', '6-3 left', '3-0 left', '6-1 right', '1-0 right', '4-0 left', '6-4 left', '0-0 right');
}

/** Four seats (a game the judge played): `5-5` is the telephone, every end but its empty `down` shows 5 or 2; seat 3 holds `5-2`, `4-0`, `6-0`. */
function telefonTied(): DominoHand
{
    return Telefon::play(Telefon::later(Domino::deal(RoomTable::Four, [
        ['5-4', '2-1', '3-1', '0-0', '3-3', '3-2', '2-0'],
        ['5-0', '1-0', '5-5', '4-2', '6-3', '6-2', '1-1'],
        ['4-1', '5-1', '4-3', '6-1', '6-6', '2-2', '6-4'],
        ['4-0', '6-0', '5-2', '4-4', '5-3', '6-5', '3-0'],
    ]), 3), '5-3', '3-3 right', '5-5 left', '5-1 left', '3-0 right', '3-1 left', '5-0 right', '4-3 left', '4-4 left', '5-4 left', '6-5 up', '6-2 up', '2-2 up');
}

/** Three seats, a game's first hand (a game the judge played): ends of 12, 4, 10 and 5; seat 1 holds `4-4`. */
function telefonKnockout(): DominoHand
{
    return Telefon::play(Telefon::first(Telefon::knockout()), ...array_slice(Telefon::KNOCKOUT, 0, 15));
}

/** Pairs (a game the judge played): neither seat 0 nor seat 2 holds a 2. */
function telefonVoid(): DominoDeal
{
    return Domino::deal(RoomTable::Pairs, [
        ['3-0', '6-1', '0-0', '5-3', '6-4', '4-3', '1-1'],
        ['4-4', '2-0', '4-2', '6-6', '3-2', '6-3', '2-2'],
        ['5-5', '3-1', '6-5', '5-0', '6-0', '5-4', '1-0'],
        ['2-1', '4-0', '3-3', '5-2', '6-2', '4-1', '5-1'],
    ]);
}

/** Two seats: seat 0 opens `6-6`; seat 1 holds no 6, and the boneyard gives it `1-0`, `2-0`, then `6-5`. */
function telefonDraw(): DominoHand
{
    return Telefon::later(Domino::deal(RoomTable::Two, [
        ['6-6', '6-0', '6-1', '6-2', '6-3', '4-4', '5-5'],
        ['1-1', '2-1', '3-1', '4-0', '3-2', '4-2', '5-3'],
    ], ['1-0', '2-0', '6-5']));
}

it('names every rule T1–T28 and every reading of decision 5 in a case of its own (ADR 039 decision 26)', function (): void {
    $names = array_merge(...array_map(
        static fn (string $file): array => preg_match_all("/^(?:test|it)\\('ADR 039 (T\\d+|reading \\d+|decision \\d+)\\b/m", (string) file_get_contents($file), $found) > 0 ? $found[1] : [],
        array_map(static fn (string $test): string => __DIR__."/{$test}.php", ['Domino365RulesTest', 'DominoTallyTest', 'Domino365GameTest']),
    ));

    expect(array_values(array_diff([...array_map(static fn (int $rule): string => "T{$rule}", range(1, 28)), ...array_map(static fn (int $reading): string => "reading {$reading}", range(1, 21))], $names)))->toBe([]);
});

test('ADR 039 T1 — the 28 tiles, seven to a seat, a boneyard of 14, 7 or none, and the turns round the seats', function (): void {
    foreach ([[RoomTable::Two, 14], [RoomTable::Three, 7], [RoomTable::Four, 0], [RoomTable::Pairs, 0]] as [$table, $boneyard]) {
        $hand = Telefon::later(DominoDeal::shuffled($table, new Randomizer(new Xoshiro256StarStar(39))));

        expect(array_map(count(...), $hand->tiles))->toBe(array_fill(0, $table->seats(), 7), $table->value)
            ->and($hand->boneyard)->toHaveCount($boneyard)
            ->and(array_unique(DominoTile::names([...array_merge(...$hand->tiles), ...$hand->boneyard])))->toHaveCount(28);
    }

    $hand = telefonTut();

    expect($hand->turn)->toBe(0)
        ->and(Telefon::play($hand, '3-2')->turn)->toBe(1)
        ->and(Telefon::play($hand, '3-2', '4-2 right')->turn)->toBe(0);
});

test('ADR 039 T2 — a deal with five doubles in a seat, or five tiles of one number without its double, is dealt again before anyone sees it', function (): void {
    $doubles = Domino::deal(RoomTable::Two, [['1-1', '2-2', '3-3', '4-4', '5-5', '6-5', '6-4'], ['6-6', '0-0', '1-0', '2-0', '3-1', '4-2', '5-3']]);
    $sixes = Domino::deal(RoomTable::Two, [['6-0', '6-1', '6-2', '6-3', '6-4', '1-1', '2-2'], ['5-5', '0-0', '1-0', '2-0', '3-1', '4-2', '5-3']]);
    $kept = Domino::deal(RoomTable::Two, [['6-6', '6-0', '6-1', '6-2', '6-3', '1-1', '2-2'], ['5-5', '0-0', '1-0', '2-0', '3-1', '4-2', '5-3']]);
    $tut = telefonTut()->deal;
    $game = Telefon::game(RoomTable::Two, Domino::source([1 => [$doubles, $sixes, $tut]]), [], Domino::STARTS);

    expect($doubles->thrown())->toBeTrue()
        ->and($sixes->thrown())->toBeTrue()
        ->and($kept->thrown())->toBeFalse()
        ->and($game->hand()?->deal)->toBe($tut)
        ->and($game->hand()?->number)->toBe(1);
});

test('ADR 039 T3 — the first hand opens with 3-2; else the lowest of 1-1 … 6-6; else 0-0; else the lowest tile', function (): void {
    $opens = static function (array $hands, array $boneyard = []): array {
        $hand = Telefon::first(Domino::deal(RoomTable::Two, $hands, $boneyard));

        return [$hand->turn, $hand->why, Telefon::legal($hand), $hand->mayGive()];
    };

    expect($opens([['1-1', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'], ['3-2', '0-0', '2-0', '3-0', '4-1', '6-1', '5-0']]))->toBe([1, RoomOpenerWhy::ThreeTwo, ['3-2'], false])
        ->and($opens([['5-5', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'], ['2-2', '4-4', '2-0', '3-0', '4-1', '6-1', '5-0']], ['3-2', '1-1']))->toBe([1, RoomOpenerWhy::LowestDouble, ['2-2'], false])
        ->and($opens([['6-5', '6-4', '5-4', '6-3', '5-3', '4-3', '2-1'], ['0-0', '2-0', '3-0', '4-1', '6-1', '5-0', '6-2']], ['3-2', '1-1', '2-2', '3-3', '4-4', '5-5', '6-6']))->toBe([1, RoomOpenerWhy::BlankDouble, ['0-0'], false])
        ->and($opens([['6-5', '6-4', '5-4', '6-3', '5-3', '4-3', '1-0'], ['2-0', '3-0', '4-1', '6-1', '5-0', '6-2', '2-1']], ['3-2', '0-0', '1-1', '2-2', '3-3', '4-4', '5-5', '6-6']))->toBe([0, RoomOpenerWhy::LowestTile, ['1-0'], false]);
});

test('ADR 039 T4 — a later hand is opened with any tile: by the finisher, by the seat that made a blocked hand\'s last play, after a void hand by the seat that played its first tile', function (): void {
    $rules = new Domino365;
    $finished = Telefon::play(telefonFiveLast(), '5-0 right');
    $blocked = Telefon::play(telefonBlocked(), '6-6 left');
    $tied = Telefon::play(telefonTied(), '5-2 up');
    $void = Telefon::play(Telefon::later(telefonVoid(), 1), '2-2');
    $later = DominoHand::open($rules, telefonVoid(), 2, $rules->next($finished, true), 0);

    expect([$finished->ending, $blocked->ending, $tied->ending, $void->ending])->toBe([RoomHandEnding::Finished, RoomHandEnding::Blocked, RoomHandEnding::Tied, RoomHandEnding::Void])
        ->and($rules->next($finished, true))->toBe([0, RoomOpenerWhy::Finished])
        ->and($rules->next($blocked, true))->toBe([0, RoomOpenerWhy::Blocker])
        ->and($rules->next($tied, true))->toBe([3, RoomOpenerWhy::Blocker])
        ->and($rules->next($void, true))->toBe([1, RoomOpenerWhy::Again])
        ->and($later->turn)->toBe(0)
        ->and(Telefon::legal($later))->toBe(['3-0', '6-1', '0-0', '5-3', '6-4', '4-3', '1-1']);
});

test('ADR 039 T5 — «Sən aç»: at pairs the seat with the right may give the opening to its partner, who opens with any tile and cannot give it back; under T3 nobody gives', function (): void {
    $hand = Telefon::later(telefonVoid(), 0);
    $given = Telefon::play($hand, 'give');

    expect($hand->mayGive())->toBeTrue()
        ->and($given->turn)->toBe(2)
        ->and($given->why)->toBe(RoomOpenerWhy::Given)
        ->and($given->mayGive())->toBeFalse()
        ->and(Telefon::legal($given))->toBe(['5-5', '3-1', '6-5', '5-0', '6-0', '5-4', '1-0'])
        ->and(Telefon::first(telefonVoid())->why)->toBe(RoomOpenerWhy::ThreeTwo)
        ->and(Telefon::first(telefonVoid())->mayGive())->toBeFalse()
        // At four seats nobody has a partner.
        ->and(Telefon::later(Domino::deal(RoomTable::Four, array_map(DominoTile::names(...), telefonVoid()->hands)), 0)->mayGive())->toBeFalse();
});

test('ADR 039 T6 — at pairs a first tile neither opponent can answer makes the hand void: nothing of it is counted, and the same seat opens again', function (): void {
    $void = Telefon::play(Telefon::later(telefonVoid(), 1), '2-2');

    expect($void->ending)->toBe(RoomHandEnding::Void)
        ->and($void->by)->toBe(1)
        ->and($void->count)->toMatchArray(['winner' => null, 'tied' => false, 'gain' => 0, 'bank' => 0])
        ->and($void->laid['points'] ?? null)->toBe(0)
        ->and($void->scored)->toBe([0, 0])
        ->and((new Domino365)->next($void, true))->toBe([1, RoomOpenerWhy::Again])
        // Seat 1's opponents hold a 6: `6-6` is answered.
        ->and(Telefon::play(Telefon::later(telefonVoid(), 1), '6-6')->ending)->toBeNull();
});

test('ADR 039 T7 — the first tile opens the row, larger number at the left; a tile goes to an end it matches and shows its other number there; a double lies across', function (): void {
    $hand = Telefon::play(telefonTut(), '3-2');

    expect(Telefon::table($hand)['row'])->toBe(['3|2'])
        ->and($hand->ends())->toBe(['left' => 3, 'right' => 2])
        ->and(Telefon::table(Telefon::play($hand, '4-2 right'))['row'])->toBe(['3|2', '2|4'])
        ->and(Telefon::table(Telefon::play($hand, '4-2 right', '3-3 left'))['row'])->toBe(['3|3', '3|2', '2|4'])
        ->and(Telefon::play($hand, '4-2 right', '3-3 left')->ends())->toBe(['left' => 3, 'right' => 4])
        ->and(Telefon::takes(Telefon::play($hand, '4-2 right'), '6-3 left'))->toBeFalse();
});

test('ADR 039 T8 — the first double with a tile on both its sides is the telephone, for the rest of the hand: up and down open at it and grow as arms; no other double opens anything', function (): void {
    $tut = Telefon::play(telefonTut(), '3-2', '4-2 right', '3-3 left');
    $phoned = Telefon::play($tut, '6-3 left');
    $five = telefonFive();
    $knockout = telefonKnockout();

    expect($tut->phone)->toBeNull()
        ->and(Telefon::table($phoned))->toBe(['row' => ['6|3', '3|3', '3|2', '2|4'], 'phone' => 1, 'arms' => ['up' => [], 'down' => []], 'ends' => ['left' => '6:6', 'right' => '4:4', 'up' => '3:0', 'down' => '3:0'], 'sum' => 10])
        // An arm grows from the telephone's number outwards.
        ->and(Telefon::table(Telefon::play($five, '6-0 up'))['arms'])->toBe(['up' => ['0|6'], 'down' => []])
        ->and(Telefon::play($five, '6-0 up')->ends())->toBe(['left' => 5, 'right' => 5, 'up' => 6, 'down' => 0])
        // `0-0` lies closed on both sides at index 2, but `2-2` was closed first: one telephone.
        ->and($knockout->phone)->toBe(6)
        ->and($knockout->line[6]['tile']->name())->toBe('2-2')
        ->and($knockout->line[2]['tile']->name())->toBe('0-0')
        ->and(array_keys($knockout->ends()))->toBe(['left', 'right', 'up', 'down']);
});

test('ADR 039 T9 — each end counts its number, twice for a double, nothing for an empty arm; the telephone and the tiles inside count nothing; a line of one tile its pips', function (): void {
    $row = static fn (string ...$tiles): array => array_map(static function (string $tile): array {
        [$left, $right] = array_map(intval(...), explode('|', $tile));

        return ['tile' => DominoTile::pair($left, $right), 'left' => $left, 'right' => $right];
    }, $tiles);
    $arm = static fn (string ...$tiles): array => array_map(static function (string $tile): array {
        [$near, $far] = array_map(intval(...), explode('|', $tile));

        return ['tile' => DominoTile::pair($near, $far), 'near' => $near, 'far' => $far];
    }, $tiles);
    $arms = static fn (array $up = [], array $down = []): array => ['up' => $up, 'down' => $down];

    // The table of decision 4, a shape a row: `tut`, `t3·3` frames 139 and 144, `t3·5` frame 237, `t3·2` frames 99 and 101, `t3·6` frames 255 and 257.
    expect(DominoRules::counts($row('3|2')))->toBe(['left' => 3, 'right' => 2])
        ->and(DominoRules::counts($row('5|5')))->toBe(['left' => 10, 'right' => 0])
        ->and(DominoRules::counts($row('3|4', '4|2')))->toBe(['left' => 3, 'right' => 2])
        ->and(DominoRules::counts($row('5|5', '5|0')))->toBe(['left' => 10, 'right' => 0])
        ->and(DominoRules::counts($row('6|6', '6|3', '3|3', '3|2', '2|4', '4|4'), 2, $arms()))->toBe(['left' => 12, 'right' => 8, 'up' => 0, 'down' => 0])
        ->and(DominoRules::counts($row('0|1', '1|1', '1|5'), 1, $arms()))->toBe(['left' => 0, 'right' => 5, 'up' => 0, 'down' => 0])
        ->and(DominoRules::counts($row('6|6', '6|0', '0|0', '0|4', '4|4'), 2, $arms($arm('0|5'))))->toBe(['left' => 12, 'right' => 8, 'up' => 5, 'down' => 0])
        ->and(DominoRules::counts($row('5|2', '2|0', '0|0', '0|6'), 2, $arms($arm('0|3'), $arm('0|1', '1|6'))))->toBe(['left' => 5, 'right' => 6, 'up' => 3, 'down' => 6])
        ->and(DominoRules::counts($row('3|2', '2|0', '0|0', '0|6'), 2, $arms($arm('0|5', '5|5'), $arm('0|1', '1|6'))))->toBe(['left' => 3, 'right' => 6, 'up' => 10, 'down' => 6])
        ->and(DominoRules::sum($row('3|2', '2|0', '0|0', '0|6'), 2, $arms($arm('0|5', '5|5'), $arm('0|1', '1|6'))))->toBe(25)
        ->and(DominoRules::counts($row('0|1', '1|1', '1|5', '5|5', '5|3'), 1, $arms()))->toBe(['left' => 0, 'right' => 3, 'up' => 0, 'down' => 0])
        ->and(DominoRules::sum([]))->toBe(0);
});

test('ADR 039 T10 — a play whose ends\' sum after it is a multiple of five above zero writes the sum to the mover\'s side at once; any other scores nothing', function (): void {
    $points = [];
    $hand = telefonTut();

    foreach (Telefon::TUT as $play) {
        $hand = Telefon::play($hand, $play);
        $points[] = [$play, $hand->sum(), $hand->laid['points'] ?? null];
    }

    expect($points)->toBe([
        ['3-2', 5, 0],
        ['4-2 right', 7, 0],
        ['3-3 left', 10, 10],
        ['6-3 left', 10, 10],
        ['6-6 left + 4-4 right', 20, 20],
        ['4-3 right', 15, 15],
    ])
        ->and($hand->scored)->toBe([30, 25])
        ->and(Domino365::scores(0))->toBeFalse()
        ->and(Domino365::scores(35))->toBeTrue()
        ->and(Telefon::play(telefonFive(), '6-0 up')->laid['points'] ?? null)->toBe(0);
});

test('ADR 039 T11 — a hand\'s first tile scores nothing, but 5-5 opening a later hand scores 10 through the 300 line', function (): void {
    $deal = Domino::deal(RoomTable::Two, [['5-5', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'], ['6-6', '2-0', '3-0', '4-1', '6-1', '5-0', '2-1']], ['3-2', '1-1', '2-2', '3-3', '4-4']);
    $first = Telefon::first($deal);
    $later = Telefon::play(Telefon::later($deal), '5-5');

    expect($first->why)->toBe(RoomOpenerWhy::LowestDouble)
        ->and(Telefon::play($first, '5-5')->laid)->toMatchArray(['points' => 0, 'lined' => false])
        ->and(Telefon::play($first, '5-5')->sum())->toBe(10)
        ->and($later->laid)->toMatchArray(['points' => 10, 'lined' => true])
        ->and($later->scored)->toBe([10, 0])
        ->and(Telefon::play(telefonTut(), '3-2')->laid)->toMatchArray(['points' => 0, 'lined' => false]);
});

test('ADR 039 T12 — a seat may put two or more doubles at ends of their own as one play when the sum after all of them scores; one turn, counted once', function (): void {
    $before = Telefon::play(telefonTut(), '3-2', '4-2 right', '3-3 left', '6-3 left');
    $after = Telefon::play($before, '6-6 left + 4-4 right');

    expect(Telefon::together($before))->toBe(['6-6 left + 4-4 right'])
        ->and(Telefon::legal($before))->toContain('6-6 left')->toContain('4-4 right')
        ->and($after->turn)->toBe(1)
        ->and($after->laid)->toMatchArray(['points' => 20, 'lined' => false])
        ->and(array_column(array_slice($after->events, -2), 'kind'))->toBe(['play', 'play'])
        ->and(Telefon::table($after)['row'])->toBe(['6|6', '6|3', '3|3', '3|2', '2|4', '4|4'])
        // Every other play is one tile: a double with another tile is refused, and so is one double named twice.
        ->and(Telefon::takes($before, '6-1 left + 4-4 right'))->toBeFalse()
        ->and(Telefon::takes($before, '6-6 left + 6-6 left'))->toBeFalse();
});

test('ADR 039 T13 — no tile goes on an open 5-5 at an end while another end shows 5', function (): void {
    $five = telefonFive();

    expect(Telefon::barred($five))->toBe(['6-5 left five'])
        ->and(Telefon::legal($five))->toBe(['1-0 up', '6-0 up', '6-5 right'])
        ->and(Telefon::takes($five, '6-5 left'))->toBeFalse()
        // Once no other end shows 5, the 5-5 may be covered.
        ->and(Telefon::legal(Telefon::play($five, '6-5 right')))->toContain('5-1 left')
        ->and(Telefon::barred(Telefon::play($five, '6-5 right')))->toBe([]);
});

test('ADR 039 T14 — a play that shuts the table — no tile off it but a double has an open number — is refused unless it scores or empties the hand', function (): void {
    $closing = telefonClosing();
    $open = Telefon::play($closing, '6-3 right');
    $scored = Telefon::play(telefonTied(), '5-2 up');

    // `6-3` at the left would leave 3 at both ends with all six 3s down, for 3 + 3 = 6; at the right 6 and 6, with `6-0` off the table.
    expect(Telefon::barred($closing))->toBe(['6-3 left closing'])
        ->and(Telefon::legal($closing))->toBe(['6-6 left', '6-3 right'])
        ->and(Telefon::takes($closing, '6-3 left'))->toBeFalse()
        ->and(Domino365::shut($closing->line, $closing->phone, $closing->arms))->toBeFalse()
        ->and(Domino365::shut($open->line, $open->phone, $open->arms))->toBeFalse()
        // `5-2` up shuts it with every end at 5 — the empty arm `down` among them — and scores 15: allowed.
        ->and(Telefon::legal(telefonTied()))->toContain('5-2 up')
        ->and(Domino365::shut($scored->line, $scored->phone, $scored->arms))->toBeTrue()
        ->and($scored->laid['points'] ?? null)->toBe(15);
});

test('ADR 039 T15 — a seat that holds a play the rules allow plays: it neither draws nor passes', function (): void {
    $hand = Telefon::play(telefonTut(), '3-2');

    expect($hand->turn)->toBe(1)
        ->and($hand->last['then'] ?? null)->toBe([])
        ->and($hand->boneyard)->toHaveCount(14)
        ->and($hand->drawable())->toBe(13);
});

test('ADR 039 T16 — a seat without a play draws one tile at a time until it holds one, and never the boneyard\'s last tile', function (): void {
    $drew = Telefon::play(telefonDraw(), '6-6');
    $last = Telefon::play(Telefon::later(Domino::deal(RoomTable::Three, [
        ['3-3', '6-0', '5-0', '5-3', '4-2', '3-2', '3-1'],
        ['4-0', '1-0', '2-2', '5-2', '5-5', '6-4', '6-2'],
        ['4-1', '6-5', '0-0', '4-4', '3-0', '1-1', '6-3'],
    ], ['2-1', '5-4', '6-1', '6-6', '2-0', '5-1', '4-3'])), '3-3');

    expect($drew->last['then'] ?? null)->toBe([['seat' => 1, 'drew' => 3, 'passed' => false]])
        ->and(DominoTile::names($drew->drawn[1] ?? []))->toBe(['1-0', '2-0', '6-5'])
        ->and($drew->turn)->toBe(1)
        ->and($drew->boneyard)->toHaveCount(11)
        // Seat 1 holds no 3: it draws six, and the seventh — `4-3`, which fits — stays.
        ->and($last->last['then'] ?? null)->toBe([['seat' => 1, 'drew' => 6, 'passed' => true]])
        ->and(DominoTile::names($last->boneyard))->toBe(['4-3'])
        ->and($last->turn)->toBe(2);
});

test('ADR 039 T17 — a seat that holds no allowed play and may not draw passes', function (): void {
    $hand = Telefon::play(Telefon::later(Domino::deal(RoomTable::Four, [
        ['6-6', '0-0', '1-0', '2-0', '3-0', '4-0', '1-1'],
        ['2-1', '3-1', '4-1', '5-1', '2-2', '3-2', '4-2'],
        ['6-5', '6-4', '6-3', '3-3', '4-3', '5-3', '5-0'],
        ['6-0', '6-1', '6-2', '4-4', '5-4', '5-5', '5-2'],
    ])), '6-6');

    expect($hand->last['then'] ?? null)->toBe([['seat' => 1, 'drew' => 0, 'passed' => true]])
        ->and($hand->turn)->toBe(2);
});

test('ADR 039 T18 — a hand ends when a seat plays its last tile, or blocked when no seat holds an allowed play and none may draw', function (): void {
    $finished = Telefon::play(telefonFiveLast(), '5-0 right');
    $blocked = Telefon::play(telefonBlocked(), '6-6 left');

    expect([$finished->ending, $finished->by, $finished->turn, $finished->tiles[0]])->toBe([RoomHandEnding::Finished, 0, null, []])
        ->and([$blocked->ending, $blocked->by, $blocked->turn])->toBe([RoomHandEnding::Blocked, 0, null])
        ->and(array_column($blocked->last['then'] ?? [], 'passed'))->toBe([true, true, true, true])
        ->and(array_map(count(...), $blocked->tiles))->toBe([3, 4, 4, 5]);
});

test('ADR 039 T19 — a hand\'s pips are its tiles\' sum, but 0-0 alone counts 10', function (): void {
    $rules = new Domino365;

    expect($rules->pips(DominoTile::list(['0-0'])))->toBe(10)
        ->and($rules->pips(DominoTile::list(['0-0', '1-0'])))->toBe(1)
        ->and($rules->pips(DominoTile::list(['6-5', '4-4'])))->toBe(19)
        ->and($rules->pips([]))->toBe(0);
});

test('ADR 039 T20 — the finisher\'s side wins the others\' pips rounded up to five, whether or not its last tile scored', function (): void {
    $scored = Telefon::play(telefonFiveLast(), '5-0 right');
    $unscored = Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [
        ['6-5', '3-0', '3-1', '6-4', '6-1', '4-0', '4-1'],
        ['2-0', '6-2', '0-0', '1-0', '4-3', '5-0', '5-3'],
    ], ['3-2', '5-5', '2-1', '1-1', '6-3', '6-0', '5-4', '3-3', '6-6', '5-1', '2-2', '5-2', '4-2', '4-4'])), '6-5', '6-2 left', '3-2 left', '5-0 right', '3-1 left', '1-0 right', '6-1 left', '2-1 right', '6-4 left', '2-0 right', '3-0 right', '5-3 right', '4-0 left', '0-0 left + 5-5 right', '6-0 left', '5-4 right', '6-3 left', '4-3 right');

    // Seat 1 is left with `6-0`: 6 → 10, the last tile having scored 10 itself.
    expect($scored->laid['points'] ?? null)->toBe(10)
        ->and($scored->count)->toMatchArray(['winner' => 0, 'left' => [0, 6], 'gain' => 10])
        // Seat 0 is left with `4-1` and `1-1`: 7 → 10, the last tile having scored nothing.
        ->and($unscored->laid['points'] ?? null)->toBe(0)
        ->and($unscored->ending)->toBe(RoomHandEnding::Finished)
        ->and($unscored->count)->toMatchArray(['winner' => 1, 'left' => [7, 0], 'gain' => 10]);
});

test('ADR 039 T21 — a blocked hand is won by the one side with the lowest count, the others\' counts summed and rounded up; the boneyard counts for nobody', function (): void {
    $blocked = Telefon::play(telefonBlocked(), '6-6 left');
    $boneyard = telefonBlockedByTheBoneyard();

    expect($blocked->count)->toMatchArray(['winner' => 1, 'tied' => false, 'left' => [22, 19, 24, 31], 'counts' => [22, 19, 24, 31], 'gain' => 80])
        // Seat 1 keeps seven tiles and `2-0` lies in the boneyard: 12 against 60, and the 2 of `2-0` counts for nobody.
        ->and($boneyard->ending)->toBe(RoomHandEnding::Blocked)
        ->and(DominoTile::names($boneyard->boneyard))->toBe(['2-0'])
        ->and($boneyard->count)->toMatchArray(['winner' => 0, 'counts' => [12, 60], 'gain' => 60]);
});

test('ADR 039 T22 — a tie for the lowest count wins nobody anything: every seat\'s pips, rounded up, go to the pot', function (): void {
    $tied = Telefon::play(telefonTied(), '5-2 up');

    expect($tied->ending)->toBe(RoomHandEnding::Tied)
        ->and($tied->count)->toMatchArray(['winner' => null, 'tied' => true, 'counts' => [10, 18, 34, 10], 'gain' => 0, 'bank' => 75]);
});

/** Two seats, a game's first hand (a game the judge played): seat 0's `6-2` at the right leaves 0 and 2 open with `2-0` in the boneyard's last tile. */
function telefonBlockedByTheBoneyard(): DominoHand
{
    return Telefon::play(Telefon::first(Domino::deal(RoomTable::Two, [
        ['3-2', '4-2', '1-1', '6-3', '5-2', '6-0', '6-6'],
        ['5-0', '1-0', '3-1', '5-1', '4-0', '0-0', '6-4'],
    ], ['2-1', '6-2', '5-4', '3-0', '3-3', '4-1', '2-2', '4-3', '5-3', '6-5', '5-5', '6-1', '4-4', '2-0'])), '3-2', '3-1 left', '5-2 right', '1-0 left', '6-0 left', '5-0 right', '6-3 left', '0-0 right', '3-0 left', '4-0 right', '4-2 right', '2-2 right', '2-1 right', '5-1 right', '5-4 right', '4-1 right', '1-1 right', '6-1 right', '6-2 right');
}

test('ADR 039 reading 1 — «ən kiçik daş» is the fewest pips, then the smaller larger number: 2-1 before 3-0', function (): void {
    $hand = Telefon::first(Domino::deal(RoomTable::Two, [
        ['6-5', '6-4', '5-4', '6-3', '5-3', '4-3', '3-0'],
        ['2-1', '4-1', '6-1', '5-0', '6-2', '5-2', '4-0'],
    ], ['3-2', '0-0', '1-0', '2-0', '1-1', '2-2', '3-3', '4-4', '5-5', '6-6']));

    expect([$hand->turn, $hand->why, Telefon::legal($hand)])->toBe([1, RoomOpenerWhy::LowestTile, ['2-1']]);
});

test('ADR 039 reading 3 — after a blocked hand, won or tied, the seat that made its last play opens — never the seat with the fewest pips', function (): void {
    $blocked = Telefon::play(telefonBlocked(), '6-6 left');
    $left = $blocked->count['left'] ?? [];

    expect(array_search(min($left), $left, true))->toBe(1)
        ->and((new Domino365)->next($blocked, true))->toBe([0, RoomOpenerWhy::Blocker])
        ->and((new Domino365)->next(Telefon::play(telefonTied(), '5-2 up'), true))->toBe([3, RoomOpenerWhy::Blocker]);
});

test('ADR 039 reading 4 — «Sən aç» is kept at pairs, and after a void hand the seat that played its first tile — a partner who was given the opening too — has the right and may give it', function (): void {
    $rules = new Domino365;
    $void = Telefon::play(Telefon::later(telefonVoid(), 3), 'give', '2-2');
    $again = DominoHand::open($rules, telefonVoid(), 3, $rules->next($void, true), 0);

    expect($void->ending)->toBe(RoomHandEnding::Void)
        ->and($void->opener)->toBe(1)
        ->and($rules->next($void, true))->toBe([1, RoomOpenerWhy::Again])
        ->and($again->turn)->toBe(1)
        ->and($again->mayGive())->toBeTrue()
        ->and(Telefon::play($again, 'give')->turn)->toBe(3);
});

test('ADR 039 reading 5 — a void hand\'s first tile stands as an act and writes nothing, not even the 10 of a 5-5 opening', function (): void {
    $void = Telefon::play(Telefon::later(Domino::deal(RoomTable::Pairs, [
        ['5-5', '5-0', '5-1', '5-2', '0-0', '1-1', '2-2'],
        ['1-0', '2-0', '3-0', '2-1', '3-2', '4-2', '6-3'],
        ['5-3', '5-4', '6-5', '3-3', '4-4', '6-6', '6-0'],
        ['4-0', '3-1', '4-1', '6-1', '6-2', '4-3', '6-4'],
    ])), '5-5');

    expect($void->ending)->toBe(RoomHandEnding::Void)
        ->and(Telefon::table($void)['row'])->toBe(['5|5'])
        ->and($void->events)->toHaveCount(1)
        ->and($void->laid)->toMatchArray(['points' => 0, 'lined' => false])
        ->and($void->scored)->toBe([0, 0]);
});

test('ADR 039 reading 6 — the telephone is the first double closed in time, the first tile counting as any; its arms are open from that very play', function (): void {
    $opened = Telefon::play(telefonPhone(), '3-3', '3-1 left');
    $phoned = Telefon::play($opened, '3-2 right');

    expect($opened->phone)->toBeNull()
        ->and($phoned->phone)->toBe(1)
        ->and($phoned->ends())->toBe(['left' => 1, 'right' => 2, 'up' => 3, 'down' => 3])
        // The next seat may put a tile on an arm at once.
        ->and(Telefon::legal($phoned))->toContain('6-3 up')
        ->and(Telefon::table(Telefon::play($phoned, '6-3 up'))['arms'])->toBe(['up' => ['3|6'], 'down' => []])
        // `2-2` closed in the knockout's hand before `0-0` was: `2-2` is the telephone.
        ->and(telefonKnockout()->line[telefonKnockout()->phone ?? 0]['tile']->name())->toBe('2-2');
});

test('ADR 039 reading 7 — a first tile whose numbers sum to five or ten scores nothing in any hand: only 5-5 does', function (): void {
    $deal = Domino::deal(RoomTable::Two, [['6-4', '5-0', '4-1', '3-2', '5-5', '1-1', '2-0'], ['6-6', '6-5', '6-3', '5-4', '5-3', '4-3', '2-1']]);
    $points = array_map(static fn (string $tile): int => Telefon::play(Telefon::later($deal), $tile)->laid['points'] ?? -1, ['6-4', '5-0', '4-1', '3-2', '5-5']);

    expect($points)->toBe([0, 0, 0, 0, 10]);
});

test('ADR 039 reading 8 — two, three or four doubles at different ends, the sum taken once after all; never a first play; a play that empties the hand must score too', function (): void {
    $three = Telefon::play(Telefon::later(Domino::deal(RoomTable::Three, [
        ['3-0', '4-2', '4-3', '6-4', '3-1', '4-1', '5-5'],
        ['5-1', '3-2', '5-2', '6-3', '4-0', '1-0', '4-4'],
        ['2-2', '6-1', '2-1', '3-3', '6-5', '5-3', '0-0'],
    ], ['1-1', '6-2', '5-4', '2-0', '5-0', '6-6', '6-0'])), '5-5', '5-1 left', '2-1 left', '4-2 left', '5-2 right', '5-3 up', '4-1 left', '1-0 left');
    $finish = Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [
        ['3-1', '6-2', '5-4', '5-1', '3-3', '5-0', '0-0'],
        ['2-1', '2-2', '6-6', '3-2', '5-5', '4-4', '6-3'],
    ], ['5-2', '2-0', '4-0', '3-0', '6-5', '5-3', '1-0', '6-0', '4-1', '1-1', '6-4', '4-3', '4-2', '6-1']), 1), '2-1', '5-1 right', '3-2 left', '3-1 left', '5-5 right', '5-4 right', '4-4 right', '5-0 up', '5-2 down', '6-2 down', '6-3 down');
    $last = Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [
        ['6-4', '5-3', '4-3', '6-3', '3-3', '4-1', '6-1'],
        ['5-0', '5-5', '6-0', '5-2', '2-0', '1-1', '0-0'],
    ], ['6-2', '4-2', '2-1', '3-2', '6-5', '2-2', '4-4', '5-1', '5-4', '6-6', '3-1', '3-0', '4-0', '1-0']), 1), '5-0', '5-3 left', '2-0 right', '3-3 left', '5-2 right', '6-3 left', '6-0 left', '4-3 up', '0-0 left', '4-1 up');

    // 0 + 2 + 3 + 0 = 5 before; `2-2` and `3-3` give 0 + 4 + 6 + 0 = 10, with `0-0` too still 10 — `0-0` with either alone 7 or 8.
    expect(Telefon::together($three))->toBe(['2-2 right + 3-3 up', '0-0 left + 2-2 right + 3-3 up'])
        ->and(Telefon::play($three, '0-0 left + 2-2 right + 3-3 up')->laid['points'] ?? null)->toBe(10)
        ->and(Telefon::takes($three, '2-2 right + 0-0 left'))->toBeFalse()
        // Seat 0's last two doubles finish the hand with 1 + 8 + 0 + 6 = 15.
        ->and(Telefon::together($finish))->toBe(['0-0 up + 3-3 down'])
        ->and(Telefon::play($finish, '0-0 up + 3-3 down')->ending)->toBe(RoomHandEnding::Finished)
        ->and(Telefon::play($finish, '0-0 up + 3-3 down')->laid['points'] ?? null)->toBe(15)
        // Seat 1's last two, `5-5` right and `1-1` up, would make 0 + 10 + 2 + 0 = 12: not listed, though they would empty its hand.
        ->and(Telefon::legal($last))->toBe(['5-5 right', '1-1 up'])
        ->and(Telefon::together($last))->toBe([])
        // A hand's first play is one tile.
        ->and(Telefon::together(telefonTut()))->toBe([]);
});

test('ADR 039 reading 9 — «başqa 5-lik uc» is an end other than that 5-5\'s: on a lone 5-5, and on one the play makes the telephone, a tile may go', function (): void {
    $phone = telefonFivePhone();
    $lone = Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [['5-5', '6-6', '1-0', '2-0', '3-1', '4-2', '6-2'], ['5-3', '5-4', '6-5', '3-3', '4-4', '6-0', '4-0']])), '5-5');

    expect($phone->ends())->toBe(['left' => 5, 'right' => 5])
        ->and(Telefon::barred($phone))->toBe([])
        ->and(Telefon::legal($phone))->toBe(['5-0 left', '5-0 right', '6-5 left', '6-5 right'])
        ->and(Telefon::play($phone, '5-0 left')->phone)->toBe(1)
        ->and(Telefon::play($phone, '5-0 left')->laid['points'] ?? null)->toBe(5)
        ->and(Telefon::legal($lone))->toBe(['5-3 left', '5-4 left', '6-5 left'])
        ->and(Telefon::barred($lone))->toBe([]);
});

test('ADR 039 reading 10 — closing is judged from the table alone: the play that shuts it must score, the doubles left then fall freely, and a double never shuts it', function (): void {
    $shutDouble = Telefon::play(Telefon::later(Domino::deal(RoomTable::Four, [
        ['2-1', '2-0', '0-0', '4-0', '1-0', '5-2', '5-5'],
        ['3-1', '4-1', '6-4', '4-3', '6-5', '6-3', '3-2'],
        ['5-3', '6-2', '4-2', '5-4', '6-0', '4-4', '6-1'],
        ['1-1', '6-6', '3-0', '5-0', '5-1', '2-2', '3-3'],
    ]), 2), '6-2', '2-2 right', '2-1 right', '6-5 left', '4-2 up', '5-1 left', '1-0 left', '4-3 up', '5-3 up', '5-0 left', '5-2 down', '4-1 right', '5-4 right');
    $closing = telefonClosing();
    $tied = Telefon::play(telefonTied(), '5-2 up');

    expect(Telefon::barred($closing))->toBe(['6-3 left closing'])
        // `5-2` up shuts the table for 15: allowed, though every seat then passes.
        ->and($tied->laid['points'] ?? null)->toBe(15)
        ->and(Domino365::shut($tied->line, $tied->phone, $tied->arms))->toBeTrue()
        // Every end shows 5 and all six 5s lie: shut. `5-5` falls freely — and by T10 it scores, 10 + 5 + 5 + 5.
        ->and(Domino365::shut($shutDouble->line, $shutDouble->phone, $shutDouble->arms))->toBeTrue()
        ->and(Telefon::legal($shutDouble))->toBe(['5-5 left'])
        ->and(Telefon::play($shutDouble, '5-5 left')->laid['points'] ?? null)->toBe(25)
        // A double changes no open number.
        ->and((new Domino365)->allows($closing, $closing->tiles[0], DominoTile::of('6-6'), 'left'))->toBeTrue();
});

test('ADR 039 reading 11 — a play is not refused for tiles nobody may see: a hand may end blocked on a table that is not shut', function (): void {
    $plain = telefonBlockedByTheBoneyard();
    $blocked = Telefon::play(telefonBlocked(), '6-6 left');

    expect($plain->ending)->toBe(RoomHandEnding::Blocked)
        ->and(Domino365::shut($plain->line, $plain->phone, $plain->arms))->toBeFalse()
        ->and($plain->laid['points'] ?? null)->toBe(0)
        // `6-0` fits both ends and lies in seat 2's hand, forbidden to it there.
        ->and(Domino365::shut($blocked->line, $blocked->phone, $blocked->arms))->toBeFalse()
        ->and($blocked->ending)->toBe(RoomHandEnding::Blocked);
});

test('ADR 039 reading 12 — "scores" is T10, and a seat\'s last tile is never refused by T13 or T14', function (): void {
    $five = telefonFiveLast();
    $closing = Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [
        ['6-5', '3-0', '3-1', '6-4', '6-1', '4-0', '4-1'],
        ['2-0', '6-2', '0-0', '1-0', '4-3', '5-0', '5-3'],
    ], ['3-2', '5-5', '2-1', '1-1', '6-3', '6-0', '5-4', '3-3', '6-6', '5-1', '2-2', '5-2', '4-2', '4-4'])), '6-5', '6-2 left', '3-2 left', '5-0 right', '3-1 left', '1-0 right', '6-1 left', '2-1 right', '6-4 left', '2-0 right', '3-0 right', '5-3 right', '4-0 left', '0-0 left + 5-5 right', '6-0 left', '5-4 right', '6-3 left');
    $finished = Telefon::play($closing, '4-3 right');

    // `5-0` on the open `5-5` while the right shows 5 — seat 0's last tile.
    expect($five->tiles[0])->toHaveCount(1)
        ->and(Telefon::legal($five))->toBe(['5-0 left', '5-0 right'])
        ->and(Telefon::barred($five))->toBe([])
        // `4-3` right shuts the table at 3 + 3 + 0 + 0 = 6 — seat 1's last tile.
        ->and(Telefon::barred($closing))->toBe([])
        ->and(Domino365::shut($finished->line, $finished->phone, $finished->arms))->toBeTrue()
        ->and($finished->ending)->toBe(RoomHandEnding::Finished);
});

test('ADR 039 reading 13 — a seat whose every fitting tile is forbidden holds no play: it draws while it may, then passes; a hand where every seat stands so is blocked', function (): void {
    $blocked = Telefon::play(telefonBlocked(), '6-6 left');
    $drew = Telefon::play(Telefon::later(Domino::deal(RoomTable::Two, [
        ['6-0', '3-3', '4-1', '3-1', '2-0', '4-3', '2-2'],
        ['3-2', '5-1', '6-5', '5-4', '5-5', '3-0', '2-1'],
    ], ['1-0', '6-4', '5-0', '4-4', '6-2', '6-6', '4-0', '1-1', '6-3', '5-2', '4-2', '6-1', '5-3', '0-0'])), '6-0', '6-5 left', '2-0 right', '5-4 left', '4-1 left', '3-2 right', '4-3 right', '2-1 left', '2-2 left', '6-4 right', '6-2 right', '5-2 right', '5-0 right', '1-0 right', '3-1 right', '3-0 right', '4-2 left');

    // Seat 2 holds `6-0`, which fits both ends: at the left it shuts the table at 0, at the right at 12 + 6 = 18.
    expect(DominoTile::names($blocked->tiles[2]))->toContain('6-0')
        ->and($blocked->ending)->toBe(RoomHandEnding::Blocked)
        // Seat 1 holds `4-0`, which fits both ends and shuts the table at 0 and at 8: it draws two and passes.
        ->and(DominoTile::names($drew->tiles[1]))->toContain('4-0')
        ->and($drew->last['then'] ?? null)->toBe([['seat' => 1, 'drew' => 2, 'passed' => true]])
        ->and($drew->boneyard)->toHaveCount(1)
        ->and($drew->turn)->toBe(0);
});

test('ADR 039 reading 14 — the boneyard is never closed: after a play that shuts the table the next seat draws until it holds the double or one tile is left', function (): void {
    $hand = Telefon::play(Telefon::later(Domino::deal(RoomTable::Three, [
        ['4-3', '1-1', '5-2', '3-3', '6-1', '2-2', '6-4'],
        ['2-1', '3-2', '4-1', '2-0', '3-1', '6-3', '3-0'],
        ['5-4', '5-3', '6-6', '6-5', '0-0', '5-1', '4-2'],
    ], ['5-0', '1-0', '4-0', '5-5', '6-2', '4-4', '6-0']), 1), '3-1', '5-3 left', '5-2 left', '2-1 left', '5-1 left', '6-1 right', '6-3 right', '6-5 left', '6-4 left', '3-2 right', '4-2 right', '4-3 left', '3-0 left', '5-4 right', '5-0 left');

    expect(Domino365::shut($hand->line, $hand->phone, $hand->arms))->toBeTrue()
        ->and($hand->closed())->toBeFalse()
        ->and($hand->last['then'] ?? null)->toBe([['seat' => 1, 'drew' => 3, 'passed' => false]])
        ->and(DominoTile::names($hand->drawn[1] ?? []))->toBe(['1-0', '4-0', '5-5'])
        ->and(Telefon::legal($hand))->toBe(['5-5 left']);
});

test('ADR 039 reading 15 — the pips counted are summed first and rounded once; a blocked hand\'s counts are compared exact', function (): void {
    $pairs = Telefon::play(Telefon::later(Domino::deal(RoomTable::Pairs, [
        ['4-2', '6-4', '6-0', '5-4', '1-0', '6-3', '3-0'],
        ['4-3', '5-3', '6-1', '5-0', '3-3', '5-1', '0-0'],
        ['2-1', '4-4', '6-6', '4-1', '2-0', '5-5', '4-0'],
        ['3-2', '1-1', '5-2', '2-2', '6-5', '3-1', '6-2'],
    ]), 1), '5-0', '5-5 left', '6-5 left', '1-0 right', '6-1 left', '4-1 left', '5-2 up', '4-2 left', '5-1 down', '2-1 left', '2-2 up', '2-0 up', '1-1 left', '6-0 up', '6-6 up', '6-2 up', '3-1 right', '6-3 right', '3-2 up');
    $exact = Telefon::play(telefonBlocked(RoomTable::Pairs), '6-6 left');

    // Seat 3 finishes; its opponents keep 22 and 12 — 34 → 35, where each rounded would give 40 —, its partner's 21 count for nobody.
    expect($pairs->count)->toMatchArray(['winner' => 1, 'left' => [22, 21, 12, 0], 'counts' => [34, 21], 'gain' => 35])
        // 46 against 50, both 50 when rounded: 46 wins, and 50 is written as it is.
        ->and($exact->count)->toMatchArray(['winner' => 0, 'counts' => [46, 50], 'gain' => 50])
        ->and(Domino365::rounded(11))->toBe(15)
        ->and(Domino365::rounded(60))->toBe(60);
});

test('ADR 039 reading 16 — at three and four sides the one lowest count wins and takes all the others\'; any tie for the lowest is a tied hand', function (): void {
    expect(Telefon::play(telefonBlocked(), '6-6 left')->count)->toMatchArray(['winner' => 1, 'counts' => [22, 19, 24, 31], 'gain' => 80])
        ->and(Telefon::play(telefonTied(), '5-2 up')->count)->toMatchArray(['winner' => null, 'tied' => true, 'counts' => [10, 18, 34, 10]]);
});

test('ADR 039 reading 17 — a tied hand sends the pips of every seat, rounded up to five, to the pot', function (): void {
    $tied = Telefon::play(telefonTied(), '5-2 up');

    expect(array_sum($tied->count['left'] ?? []))->toBe(72)
        ->and($tied->count['bank'] ?? null)->toBe(75);
});

test('ADR 039 decision 6 — the tutorial\'s hand: 3-2 for nothing, 3-3 for 10, 6-3 making it the telephone for 10, 6-6 and 4-4 together for 20, 4-3 for 15', function (): void {
    $hand = Telefon::play(telefonTut(), ...Telefon::TUT);

    expect(Telefon::table($hand))->toBe(['row' => ['6|6', '6|3', '3|3', '3|2', '2|4', '4|4', '4|3'], 'phone' => 2, 'arms' => ['up' => [], 'down' => []], 'ends' => ['left' => '6:12', 'right' => '3:3', 'up' => '3:0', 'down' => '3:0'], 'sum' => 15])
        ->and($hand->scored)->toBe([30, 25]);
});

test('ADR 039 decision 10 — alike ends are listed once: both empty arms (up), two plain ends of one number, a line of one double (left); a double\'s end, a plain end and an empty arm each apart', function (): void {
    $phoned = Telefon::play(telefonPhone(), '3-3', '3-1 left', '3-2 right', '4-1 left', '4-3 left');
    $drew = Telefon::play(telefonDraw(), '6-6');

    expect(Telefon::legal(telefonFive()))->toBe(['1-0 up', '6-0 up', '6-5 right'])
        ->and(Telefon::legal(telefonTied()))->toBe(['5-2 left', '5-2 up', '5-2 down'])
        ->and(Telefon::legal($drew))->toBe(['6-5 left'])
        ->and(Telefon::legal(telefonFiveLast()))->toBe(['5-0 left', '5-0 right'])
        // The left shows 3 on `4-3`, the arms 3 empty: `6-3` at the left or at up, never down.
        ->and($phoned->ends())->toBe(['left' => 3, 'right' => 2, 'up' => 3, 'down' => 3])
        ->and(array_values(array_filter(Telefon::legal($phoned), static fn (string $play): bool => str_starts_with($play, '6-3'))))->toBe(['6-3 left', '6-3 up'])
        ->and(Telefon::takes($phoned, '6-3 down'))->toBeFalse()
        ->and(Telefon::takes(telefonTied(), '5-2 right'))->toBeFalse();
});

/*
 * The oracle's fixtures (`tests/Fixtures/rooms/domino365/`, ADR 039
 * decisions 25–26): `cases.json` and `study.json`, written by hand, and the
 * hands and deals `scripts/domino-oracle/make365.py` wrote — every one read
 * through the judge (`TelefonOracle`). Each dataset names its entries by an
 * index, so the run never holds a fixture whole (`DominoDatasetsTest`).
 */

/**
 * The cases of `cases.json`, each by its index there, named by its rule
 * and name.
 *
 * @return array<string, array{0: int}>
 */
function telefonFixtureCases(): array
{
    $cases = [];

    foreach (TelefonOracle::fixture('cases')['cases'] as $index => $case) {
        $cases["{$case['rule']}".(isset($case['reading']) ? " (reading {$case['reading']})" : '').": {$case['name']}"] = [$index];
    }

    return $cases;
}

/**
 * Check one case of `cases.json` against the judge and the account.
 *
 * @param  array<string, mixed>  $case
 */
function telefonFixtureCase(array $case): void
{
    $cite = "{$case['rule']}: {$case['name']}";

    match ($case['kind']) {
        'tiles' => telefonFixtureTiles($case, $cite),
        'tables' => telefonFixtureTables($case, $cite),
        'deal' => telefonFixtureDeal($case, $cite),
        'deals' => telefonFixtureTries($case, $cite),
        'rounding' => telefonFixtureRounding($case, $cite),
        'hand' => telefonFixtureHand($case, $cite),
        'account' => telefonFixtureAccount($case, $cite),
    };
}

/** @param  array<string, mixed>  $case */
function telefonFixtureTiles(array $case, string $cite): void
{
    $tiles = array_values(DominoTile::all());
    $pips = array_map(static fn (DominoTile $tile): int => $tile->pips(), $tiles);

    expect(DominoTile::names($tiles))->toBe($case['tiles'], $cite)
        ->and($pips)->toBe($case['pips'], $cite)
        ->and(DominoTile::names(array_values(array_filter($tiles, static fn (DominoTile $tile): bool => $tile->isDouble()))))->toBe($case['doubles'], $cite)
        ->and(array_sum($pips))->toBe($case['total'], $cite);
}

/** @param  array<string, mixed>  $case */
function telefonFixtureTables(array $case, string $cite): void
{
    foreach ($case['tables'] as $expected) {
        $table = RoomTable::from($expected['table']);

        expect([
            'table' => $table->value,
            'seats' => $table->seats(),
            'hand' => RoomTable::HAND,
            'boneyard' => $table->boneyard(),
            'sides' => array_map($table->seatsOf(...), range(0, $table->sides() - 1)),
        ])->toBe($expected, "{$cite} · {$table->value}");
    }
}

/** @param  array<string, mixed>  $case */
function telefonFixtureDeal(array $case, string $cite): void
{
    $deal = Domino::dealOf(RoomTable::from($case['table']), $case['deal']);

    expect(['verdict' => $deal->thrown() ? 'thrown' : 'stands', 'why' => Domino::reasonsSet($deal->reasons())])
        ->toBe(['verdict' => $case['verdict'], 'why' => Domino::reasonsSet($case['why'])], $cite);
}

/** @param  array<string, mixed>  $case */
function telefonFixtureTries(array $case, string $cite): void
{
    $table = RoomTable::from($case['table']);
    $tries = array_map(static fn (array $deal): DominoDeal => Domino::dealOf($table, $deal), $case['tries']);
    $game = Telefon::game($table, Domino::source([1 => $tries]), [], Domino::STARTS);

    foreach (array_slice($tries, 0, $case['used'] + 1) as $try => $deal) {
        expect($deal->thrown())->toBe($try < $case['used'], "{$cite} · try {$try}");
    }

    expect(Domino::dealShape($game->hand()?->deal ?? throw new RuntimeException('No hand dealt.')))->toBe($case['tries'][$case['used']], $cite);
}

/** @param  array<string, mixed>  $case */
function telefonFixtureRounding(array $case, string $cite): void
{
    foreach ($case['pairs'] as [$points, $rounded]) {
        expect(Domino365::rounded($points))->toBe($rounded, "{$cite} · {$points}");
    }
}

/** @param  array<string, mixed>  $case */
function telefonFixtureHand(array $case, string $cite): void
{
    $hand = TelefonOracle::opened($case);
    $states = [$hand];

    foreach ($case['acts'] as $index => $act) {
        $hand = TelefonOracle::act($hand, $act, $index + 1);

        expect($hand)->not->toBeNull("{$cite} · act ".($index + 1).' '.json_encode($act).' is not taken');

        $states[] = $hand;
    }

    foreach ($case['checks'] as $check) {
        $after = $check['after'];
        $refused = $check['refused'] ?? [];
        unset($check['after'], $check['refused']);

        foreach (['legal', 'together', 'barred'] as $set) {
            if (isset($check[$set])) {
                $check[$set] = TelefonOracle::set($check[$set]);
            }
        }

        $actual = Domino::only(TelefonOracle::checked($states[$after]), $check);

        if (isset($check['end'], $actual['end'])) {
            $actual['end'] = Domino::only($actual['end'], $check['end']);
        }

        expect(Domino::canon($actual))->toBe(Domino::canon($check), "{$cite} · after {$after} acts");

        foreach ($refused as $act) {
            expect(TelefonOracle::act($states[$after], $act, $after + 1))->toBeNull("{$cite} · after {$after} acts: ".json_encode($act).' is refused');
        }
    }
}

/** @param  array<string, mixed>  $case */
function telefonFixtureAccount(array $case, string $cite): void
{
    $tally = (new Domino365)->ledger($case['sides']);
    $winner = null;
    $ending = null;

    foreach ($case['events'] as $index => $event) {
        $won = $tally->winner();
        [$tally, $written] = TelefonOracle::fold($tally, $event);
        $winner = $event['hand']['winner'] ?? $winner;

        if ($won === null && $tally->winner() !== null) {
            $ending = isset($event['scored']) ? 'knockout' : 'target';
        }

        $expected = $case['after'][$index];
        $actual = [...TelefonOracle::account($tally, $winner, $ending), ...($written ?? [])];

        expect(Domino::canon(Domino::only($actual, $expected)))->toBe(Domino::canon($expected), "{$cite} · after event ".($index + 1));
    }
}

it('names every rule T1–T28, decisions 9 and 10 and every row of decision 5 in a case of cases.json (ADR 039 decision 25)', function (): void {
    $cases = TelefonOracle::fixture('cases')['cases'];
    $rules = array_values(array_unique(array_map(static fn (array $case): string => $case['rule'], $cases)));
    $readings = array_values(array_unique(array_filter(array_map(static fn (array $case): ?int => $case['reading'] ?? null, $cases))));

    sort($rules);
    sort($readings);

    $all = [...array_map(static fn (int $rule): string => "ADR 039 T{$rule}", range(1, 28)), 'ADR 039 decision 9', 'ADR 039 decision 10'];
    sort($all);

    expect($rules)->toBe($all)
        ->and($readings)->toBe(range(1, 21));
});

describe('the oracle\'s cases (cases.json)', function (): void {
    it('passes the case', function (int $index): void {
        telefonFixtureCase(TelefonOracle::fixture('cases')['cases'][$index]);
    })->with(telefonFixtureCases());
});

/**
 * The deals of `hands.json`, each by its index there.
 *
 * @return array<string, array{0: int}>
 */
function telefonFixtureDeals(): array
{
    $deals = [];

    foreach (TelefonOracle::fixture('hands')['deals'] as $index => $entry) {
        $deals["deal {$index} at {$entry['table']}: {$entry['verdict']}"] = [$index];
    }

    return $deals;
}

/**
 * The hands of `hands.json`, each by its index there, named by its id and
 * what it shows.
 *
 * @return array<string, array{0: int}>
 */
function telefonFixtureHands(): array
{
    $hands = [];

    foreach (TelefonOracle::fixture('hands')['hands'] as $index => $entry) {
        $hands["{$entry['id']} (".implode(', ', $entry['shows']).')'] = [$index];
    }

    return $hands;
}

describe('the oracle\'s hands (hands.json)', function (): void {
    it('throws away the oracle\'s deal for the same reasons, or keeps it (ADR 039 T2)', function (int $index): void {
        $entry = TelefonOracle::fixture('hands')['deals'][$index];
        $deal = Domino::dealOf(RoomTable::from($entry['table']), $entry['deal']);

        expect(['verdict' => $deal->thrown() ? 'thrown' : 'stands', 'why' => Domino::reasonsSet($deal->reasons())])
            ->toBe(['verdict' => $entry['verdict'], 'why' => Domino::reasonsSet($entry['why'])], "hands.json deal {$index}");
    })->with(telefonFixtureDeals());

    it('plays the hand as the oracle does, play by play, to the same end', function (int $index): void {
        $entry = TelefonOracle::fixture('hands')['hands'][$index];
        $cite = "hands.json {$entry['id']} (".implode(', ', $entry['shows']).')';
        $walk = TelefonOracle::walk($entry);

        foreach ($walk['steps'] as $step) {
            expect(Domino::canon($step['actual']))->toBe(Domino::canon($step['expected']), "{$cite} · turn {$step['turn']}");
        }

        $hand = $walk['hand'];

        expect(['seat' => $hand->opener, 'why' => $hand->why->value])->toBe($entry['opener'], "{$cite} · the opener")
            ->and(Domino::canon(TelefonOracle::endOf($hand)))->toBe(Domino::canon($entry['end']), "{$cite} · the end");
    })->with(telefonFixtureHands());

    it('holds hands at every table, each ending, a knockout, and every rule a hand can show', function (): void {
        $hands = TelefonOracle::fixture('hands')['hands'];
        $tables = array_count_values(array_map(static fn (array $entry): string => $entry['table'], $hands));
        $endings = array_count_values(array_map(static fn (array $entry): string => $entry['end']['ending'], $hands));
        $shows = array_values(array_unique(array_merge(...array_map(static fn (array $entry): array => $entry['shows'], $hands))));

        ksort($tables);
        ksort($endings);
        sort($shows);

        expect(array_keys($tables))->toBe(['four', 'pairs', 'three', 'two'])
            ->and(array_keys($endings))->toBe(['blocked', 'finished', 'knockout', 'tied', 'void'])
            ->and($shows)->toBe(['T11', 'T12', 'T12 three', 'T13', 'T14', 'T14 shut', 'T16', 'T16 last', 'T17', 'T19 lone 0-0', 'T20', 'T21', 'T22', 'T26', 'T3 blank_double', 'T3 lowest_double', 'T3 lowest_tile', 'T3 three_two', 'T4', 'T5', 'T6', 'T8', 'T8 both arms', 'reading 11']);
    });
});

/**
 * The study's hands, each by its game's index in `study.json` and its own
 * in that game — the test replays the game's hands before it.
 *
 * @return array<string, array{0: int, 1: int}>
 */
function telefonFixtureStudyHands(): array
{
    $hands = [];

    foreach (TelefonOracle::fixture('study')['games'] as $game => $entry) {
        foreach ($entry['hands'] as $index => $hand) {
            $hands[$hand['id']] = [$game, $index];
        }
    }

    return $hands;
}

/**
 * Replay a study hand's rows through the judge and the account: each play
 * row's seat is the seat to move, its path is taken, and the ends' sum and
 * the points after it are the frames'; each draw row is the next draw the
 * judge made by itself after the play before, its seat and its count; an
 * `unseen` row is a play set before the frames begin, its points not
 * checked. Draws the judge makes after the last row are not differences.
 *
 * @param  array<string, mixed>  $entry
 * @param  array{0: int, 1: RoomOpenerWhy}|null  $right
 * @return array{0: DominoHand, 1: DominoTally}
 */
function telefonFixtureStudyHand(array $entry, int $number, ?array $right, DominoTally $tally): array
{
    $hand = DominoHand::open(new Domino365, Domino::dealOf(RoomTable::Two, $entry['deal']), $number, $right, 0);
    $draws = [];

    expect(['seat' => $hand->opener, 'why' => $hand->why->value])->toBe($entry['opener'], "study {$entry['id']}: the opener");

    foreach ($entry['rows'] as $index => $row) {
        $cite = "study {$entry['id']} · row ".($index + 1).' '.json_encode($row);

        if (isset($row['drew'])) {
            expect(array_shift($draws))->toBe(['seat' => $row['seat'], 'drew' => $row['drew']], "{$cite}: the judge's own draw");

            continue;
        }

        expect($draws)->toBe([], "{$cite}: a draw the judge made is not written")
            ->and($hand->turn)->toBe($row['seat'], "{$cite}: the seat to move");

        $next = TelefonOracle::act($hand, ['play', ...$row['path']], $index + 1);

        expect($next)->not->toBeNull("{$cite}: taken");

        $hand = $next ?? throw new RuntimeException("{$cite}: not taken.");
        $laid = $hand->laid ?? throw new RuntimeException("{$cite}: no play.");

        // A play before the frames begin is in the score they begin with.
        if ($laid['points'] > 0 && ! ($row['unseen'] ?? false)) {
            [$tally] = $tally->scored($hand->table->sideOf($row['seat']), $laid['points'], $laid['lined']);
        }

        if (! ($row['unseen'] ?? false)) {
            expect(['sum' => $hand->sum(), 'points' => $laid['points']])->toBe(['sum' => $row['sum'], 'points' => $row['points']], "{$cite}: the ends' sum and the points");
        }

        $draws = array_values(array_map(
            static fn (array $step): array => ['seat' => $step['seat'], 'drew' => $step['drew']],
            array_filter($hand->last['then'] ?? [], static fn (array $step): bool => $step['drew'] > 0),
        ));
    }

    if ($hand->over()) {
        $count = $hand->count ?? throw new RuntimeException("study {$entry['id']}: not counted.");
        $ending = $hand->ending ?? throw new RuntimeException("study {$entry['id']}: no ending.");
        $tally = $tally->after($ending, $count['winner'], $ending === RoomHandEnding::Tied ? $count['bank'] : $count['gain']);
    }

    return [$hand, $tally];
}

describe('the study\'s hands (study.json)', function (): void {
    it('replays the hand row by row to what the frames showed: the seat to move, each play\'s sum and points, each draw, the end and the score', function (int $game, int $index): void {
        $study = TelefonOracle::fixture('study')['games'][$game];
        $variant = new Domino365;
        $tally = TelefonOracle::from($study['from']);
        $right = Domino::rightOf($study['right']);
        $base = $study['right'] === null ? 1 : 2;

        foreach (array_slice($study['hands'], 0, $index + 1) as $number => $entry) {
            [$hand, $tally] = telefonFixtureStudyHand($entry, $base + $number, $right, $tally);
            $right = $hand->over() ? $variant->next($hand, true) : null;
        }

        $entry = $study['hands'][$index];
        $balances = Telefon::balances($tally);

        if (isset($entry['end'])) {
            expect(['ending' => $hand->ending?->value, 'by' => $hand->by, 'gain' => $hand->count['gain'] ?? null, 'score' => $balances])
                ->toBe(Domino::only($entry['end'], ['ending' => 0, 'by' => 0, 'gain' => 0, 'score' => 0]), "study {$entry['id']}: the end");
        } else {
            expect($balances)->toBe($entry['score'], "study {$entry['id']}: the score where the frames stop");
        }
    })->with(telefonFixtureStudyHands());

    it('holds the tutorial\'s hand and the watched table\'s six', function (): void {
        expect(array_keys(telefonFixtureStudyHands()))->toBe(['tut', 't3·1', 't3·2', 't3·3', 't3·4', 't3·5', 't3·6']);
    });
});
