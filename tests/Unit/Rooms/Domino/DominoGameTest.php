<?php

use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomLedgerLine;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino101;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoRules;
use App\Domain\Rooms\Support\Domino\DominoTile;
use Illuminate\Support\Facades\Config;
use Tests\Support\Domino;

/*
 * A game of «101» replayed from its start facts and its acts at a moment
 * (docs/architecture.md §12 "Domino", ADR 038 decisions 16–28): the
 * phases and the pause between hands, the turn and its flag, away and
 * back, a void hand, a leaver, the host's end, the end at 101, and `ply`
 * counting plays and gives over the whole game. Nothing of it is stored.
 *
 * The game below is at pairs. Hand 1: seat 2 opens with `1-1` (R6) and
 * finishes with its nineteenth play; side 0 gains 58 and opens its account.
 * Hand 2: seat 2 has the right (R8 a); a blocked hand gives side 0 56 more
 * — 114, a dry win.
 */

/** @var list<string> hand 1's plays, by seats 2 0 1 2 3 0 2 3 0 1 2 3 0 1 2 0 2 3 2 */
const DOMINO_HAND_ONE = ['1-1', '4-1 left', '3-1 right', '4-4 left', '3-3 right', '4-3 right', '4-2 left', '3-2 left', '4-0 right', '1-0 right', '2-1 right', '2-2 right', '5-3 left', '2-0 right', '5-1 left', '5-0 right', '6-5 right', '6-4 right', '6-1 left'];

/** @var list<string> hand 2's plays, blocked by seat 0's */
const DOMINO_HAND_TWO = ['1-1', '2-1 left', '5-2 left', '5-3 left', '3-0 left', '2-0 left', '5-1 right', '6-5 right', '3-2 left', '6-0 right', '4-3 left', '0-0 right', '4-0 left', '1-0 left', '4-1 left', '5-4 left', '5-0 left'];

/** Hand 1 ends with its last play; hand 2 opens after the pause. */
const DOMINO_HAND_ONE_ENDS = Domino::STARTS + 19_000;

const DOMINO_HAND_TWO_OPENS = DOMINO_HAND_ONE_ENDS + Domino::REVEAL;

/**
 * @return Closure(int, int): DominoDeal
 */
function dominoPairsDeals(): Closure
{
    return Domino::source([
        1 => Domino::deal(RoomTable::Pairs, [
            ['5-0', '0-0', '4-1', '4-0', '5-3', '4-3', '6-0'],
            ['6-3', '6-6', '3-1', '1-0', '3-0', '6-2', '2-0'],
            ['4-2', '5-1', '1-1', '4-4', '6-5', '2-1', '6-1'],
            ['3-3', '3-2', '5-5', '5-2', '5-4', '6-4', '2-2'],
        ]),
        2 => Domino::deal(RoomTable::Pairs, [
            ['5-1', '5-0', '1-0', '6-0', '4-4', '5-2', '4-2'],
            ['4-3', '5-3', '4-1', '6-3', '6-4', '6-6', '6-1'],
            ['3-1', '3-0', '1-1', '3-3', '2-2', '6-5', '0-0'],
            ['5-5', '3-2', '2-1', '4-0', '5-4', '6-2', '2-0'],
        ]),
        3 => Domino::deal(RoomTable::Pairs, [
            ['1-1', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'],
            ['0-0', '2-0', '3-0', '2-2', '3-2', '4-2', '6-6'],
            ['2-1', '3-1', '4-1', '5-1', '3-3', '4-4', '6-2'],
            ['4-0', '5-0', '6-0', '5-5', '5-2', '1-0', '6-1'],
        ]),
    ]);
}

/**
 * The game at pairs at a moment.
 *
 * @param  list<DominoAct>  $acts
 * @param  list<RoomSeatStanding>|null  $presence
 */
function dominoPairs(array $acts, int $nowMs, ?array $presence = null, ?int $endedMs = null): DominoGame
{
    return Domino::game(RoomTable::Pairs, dominoPairsDeals(), $acts, $nowMs, $presence, $endedMs);
}

/**
 * Hand 1's first `$count` plays, a second apart from the start.
 *
 * @return list<DominoAct>
 */
function dominoHandOne(int $count = 19): array
{
    return Domino::acts(array_slice(DOMINO_HAND_ONE, 0, $count), 0, Domino::STARTS);
}

/**
 * Hand 1 whole, then hand 2's first `$count` plays a second apart from its opening.
 *
 * @return list<DominoAct>
 */
function dominoHandTwo(int $count = 17): array
{
    return [...dominoHandOne(), ...Domino::acts(array_slice(DOMINO_HAND_TWO, 0, $count), 19, DOMINO_HAND_TWO_OPENS)];
}

it('counts down before the first hand opens, with nothing dealt (ADR 038 decision 24)', function (): void {
    $game = dominoPairs([], Domino::STARTS - 1);

    expect($game->phase)->toBe(RoomDominoPhase::Countdown)
        ->and($game->startsMs)->toBe(Domino::STARTS)
        ->and($game->hand())->toBeNull()
        ->and($game->turn())->toBeNull()
        ->and($game->sinceMs())->toBeNull()
        ->and($game->flagMs())->toBeNull()
        ->and($game->legal())->toBe([])
        ->and($game->serverPlaysFrom(1_000))->toBeNull()
        ->and($game->ply)->toBe(0)
        ->and($game->view(0)->hand)->toBe(0)
        ->and($game->view(0)->tiles)->toBe([]);
});

it('opens the first hand at started_ms, its opener to move, the flag a turn later (ADR 038 decisions 23–24, R6)', function (): void {
    $game = dominoPairs([], Domino::STARTS);

    expect($game->phase)->toBe(RoomDominoPhase::Play)
        ->and($game->hand()?->number)->toBe(1)
        ->and($game->hand()?->opensMs)->toBe(Domino::STARTS)
        ->and($game->turn())->toBe(2)
        ->and($game->hand()?->why)->toBe(RoomOpenerWhy::LowestDouble)
        ->and($game->sinceMs())->toBe(Domino::STARTS)
        ->and($game->flagMs())->toBe(Domino::STARTS + Domino::TURN)
        ->and(DominoTile::names(array_column($game->legal(), 'tile')))->toBe(['1-1'])
        ->and($game->mayGive())->toBeFalse();
});

it('passes the turn with each play, the next turn beginning at the play (ADR 038 decisions 17, 23)', function (): void {
    $game = dominoPairs(dominoHandOne(3), Domino::STARTS + 3_500);

    // Seat 3 passed after `1-1` by itself (decision 18).
    expect($game->ply)->toBe(3)
        ->and($game->turn())->toBe(2)
        ->and($game->sinceMs())->toBe(Domino::STARTS + 3_000)
        ->and($game->flagMs())->toBe(Domino::STARTS + 3_000 + Domino::TURN)
        ->and($game->hand()?->last)->toBe(['seat' => 1, 'kind' => 'play', 'tile' => DominoTile::of('3-1'), 'end' => 'right', 'stoodIn' => false, 'then' => []])
        ->and(dominoPairs(dominoHandOne(1), Domino::STARTS + 1_000)->hand()?->last['then'])->toBe([['seat' => 3, 'drew' => 0, 'passed' => true]]);
});

it('passes over a turn act at another ply, at or after the flag, or the judge does not take (ADR 038 decisions 16, 20, 23)', function (DominoAct $act): void {
    $game = dominoPairs([...dominoHandOne(1), $act], Domino::STARTS + 60_000);

    expect($game->ply)->toBe(1)
        ->and($game->turn())->toBe(0)
        ->and($game->hand()?->line)->toHaveCount(1);
})->with([
    'a stale ply' => [fn (): DominoAct => DominoAct::play(0, ['4-1', 'left'], Domino::STARTS + 2_000)],
    'a ply ahead' => [fn (): DominoAct => DominoAct::play(2, ['4-1', 'left'], Domino::STARTS + 2_000)],
    'at the flag' => [fn (): DominoAct => DominoAct::play(1, ['4-1', 'left'], Domino::STARTS + 1_000 + Domino::TURN)],
    'after the flag' => [fn (): DominoAct => DominoAct::play(1, ['4-1', 'left'], Domino::STARTS + 1_000 + Domino::TURN + 5_000)],
    'a tile the seat does not hold' => [fn (): DominoAct => DominoAct::play(1, ['2-1', 'left'], Domino::STARTS + 2_000)],
    'an end the tile does not fit' => [fn (): DominoAct => DominoAct::play(1, ['4-0', 'left'], Domino::STARTS + 2_000)],
    'the right where both ends show one number' => [fn (): DominoAct => DominoAct::play(1, ['4-1', 'right'], Domino::STARTS + 2_000)],
    'no end after the first tile' => [fn (): DominoAct => DominoAct::play(1, ['4-1'], Domino::STARTS + 2_000)],
    'an end that is no end' => [fn (): DominoAct => DominoAct::play(1, ['4-1', 'middle'], Domino::STARTS + 2_000)],
    'a tile written the other way' => [fn (): DominoAct => DominoAct::play(1, ['1-4', 'left'], Domino::STARTS + 2_000)],
    'no path' => [fn (): DominoAct => new DominoAct(DominoAct::PLAY, 1, null, null, false, Domino::STARTS + 2_000)],
    'a give under R6' => [fn (): DominoAct => DominoAct::yield(1, Domino::STARTS + 2_000)],
]);

it('takes a play just before the flag, and the server\'s play after it (ADR 038 decisions 23, 25)', function (): void {
    $flag = Domino::STARTS + 1_000 + Domino::TURN;
    $device = dominoPairs([...dominoHandOne(1), DominoAct::play(1, ['4-1', 'left'], $flag - 1)], $flag);
    $server = dominoPairs([...dominoHandOne(1), DominoAct::play(1, ['4-1', 'left'], $flag + 400, stoodIn: true)], $flag + 500);

    expect($device->ply)->toBe(2)
        ->and($device->hand()?->last['stoodIn'] ?? null)->toBeFalse()
        ->and($server->ply)->toBe(2)
        ->and($server->hand()?->last['stoodIn'] ?? null)->toBeTrue()
        ->and($server->sinceMs())->toBe($flag + 400);
});

it('shows the sheet in the pause after a hand, with nothing to play, then opens the next (ADR 038 decisions 24, 38, R8 a)', function (): void {
    $sheet = dominoPairs(dominoHandOne(), DOMINO_HAND_ONE_ENDS + 500);

    expect($sheet->phase)->toBe(RoomDominoPhase::Sheet)
        ->and($sheet->sheet()?->number)->toBe(1)
        ->and($sheet->sheet()?->ending)->toBe(RoomHandEnding::Finished)
        ->and($sheet->sheet()?->by)->toBe(2)
        ->and($sheet->untilMs())->toBe(DOMINO_HAND_TWO_OPENS)
        ->and($sheet->lines[1])->toBe([['side' => 0, 'line' => RoomLedgerLine::Opened, 'points' => 58]])
        ->and($sheet->ledger->sides[0]['balance'])->toBe(58)
        ->and($sheet->next())->toBe([2, RoomOpenerWhy::Finished])
        ->and($sheet->turn())->toBeNull()
        ->and($sheet->flagMs())->toBeNull()
        ->and($sheet->legal())->toBe([])
        ->and($sheet->ply)->toBe(19);

    $next = dominoPairs(dominoHandOne(), DOMINO_HAND_TWO_OPENS);

    expect($next->phase)->toBe(RoomDominoPhase::Play)
        ->and($next->hand()?->number)->toBe(2)
        ->and($next->hand()?->opensMs)->toBe(DOMINO_HAND_TWO_OPENS)
        ->and($next->turn())->toBe(2)
        ->and($next->hand()?->why)->toBe(RoomOpenerWhy::Finished)
        ->and($next->sinceMs())->toBe(DOMINO_HAND_TWO_OPENS)
        ->and($next->legal())->toHaveCount(7)
        ->and($next->mayGive())->toBeTrue()
        ->and($next->sheet())->toBeNull()
        ->and($next->untilMs())->toBeNull();
});

it('passes over a turn act in the pause (ADR 038 decision 24)', function (): void {
    $game = dominoPairs([...dominoHandOne(), DominoAct::play(19, ['1-1'], DOMINO_HAND_TWO_OPENS - 1)], DOMINO_HAND_TWO_OPENS + 1_000);

    expect($game->ply)->toBe(19)
        ->and($game->hand()?->number)->toBe(2)
        ->and($game->hand()?->line)->toBe([]);
});

it('counts a give as a turn act, the partner then opening (ADR 038 decision 16, R9)', function (): void {
    $acts = [...dominoHandOne(), DominoAct::yield(19, DOMINO_HAND_TWO_OPENS + 2_000)];
    $game = dominoPairs($acts, DOMINO_HAND_TWO_OPENS + 2_500);

    expect($game->ply)->toBe(20)
        ->and($game->turn())->toBe(0)
        ->and($game->hand()?->why)->toBe(RoomOpenerWhy::Given)
        ->and($game->sinceMs())->toBe(DOMINO_HAND_TWO_OPENS + 2_000)
        ->and($game->mayGive())->toBeFalse()
        ->and($game->legal())->toHaveCount(7)
        ->and(dominoPairs([...$acts, DominoAct::play(20, ['5-1'], DOMINO_HAND_TWO_OPENS + 3_000)], DOMINO_HAND_TWO_OPENS + 3_000)->ply)->toBe(21);
});

it('never takes a give the server made: it only plays (ADR 038 decision 28)', function (): void {
    $acts = [...dominoHandOne(), new DominoAct(DominoAct::YIELD, 19, null, null, true, DOMINO_HAND_TWO_OPENS + 2_000)];

    expect(dominoPairs($acts, DOMINO_HAND_TWO_OPENS + 3_000)->ply)->toBe(19);
});

it('ends the game at the act that brings a side to 101, with no pause: a dry win (ADR 038 decision 24, R25, R26)', function (): void {
    $last = DOMINO_HAND_TWO_OPENS + 17_000;
    $game = dominoPairs(dominoHandTwo(), $last + 60_000);

    expect($game->phase)->toBe(RoomDominoPhase::Over)
        ->and($game->winner)->toBe(0)
        ->and($game->dry())->toBeTrue()
        ->and($game->stopped)->toBeFalse()
        ->and($game->overMs)->toBe($last)
        ->and($game->ply)->toBe(36)
        ->and($game->hands)->toHaveCount(2)
        ->and($game->sheet()?->ending)->toBe(RoomHandEnding::Blocked)
        ->and($game->sheet()?->by)->toBe(0)
        ->and($game->lines[2])->toBe([['side' => 0, 'line' => RoomLedgerLine::Gained, 'points' => 56]])
        ->and($game->ledger->sides[0]['balance'])->toBe(114)
        ->and($game->ledger->sides[1]['balance'])->toBe(0)
        ->and($game->untilMs())->toBeNull()
        ->and($game->next())->toBeNull()
        ->and($game->turn())->toBeNull()
        ->and($game->serverPlaysFrom(1_000))->toBeNull()
        ->and(dominoPairs(dominoHandTwo(16), $last - 500)->phase)->toBe(RoomDominoPhase::Play);
});

it('passes over every act after the game is over (ADR 038 decision 20)', function (): void {
    $acts = [...dominoHandTwo(), DominoAct::play(36, ['1-1'], DOMINO_HAND_TWO_OPENS + 27_000)];
    $game = dominoPairs($acts, DOMINO_HAND_TWO_OPENS + 60_000);

    expect($game->ply)->toBe(36)
        ->and($game->hands)->toHaveCount(2)
        ->and($game->overMs)->toBe(DOMINO_HAND_TWO_OPENS + 17_000);
});

it('counts ply over the whole game, plays and gives, never a back (ADR 038 decision 16)', function (): void {
    $acts = [
        ...dominoHandOne(),
        DominoAct::back(1, 19, DOMINO_HAND_TWO_OPENS + 500),
        DominoAct::yield(19, DOMINO_HAND_TWO_OPENS + 1_000),
        DominoAct::play(20, ['5-1'], DOMINO_HAND_TWO_OPENS + 2_000),
    ];

    expect(dominoPairs($acts, DOMINO_HAND_TWO_OPENS + 2_500)->ply)->toBe(21);
});

it('makes a seat away when its last two turns were played for it, until it comes back (ADR 038 decision 26)', function (): void {
    // Seat 0's turns are plies 1 and 5; seat 1's, 2 and 9.
    $stood = static fn (int $from, int $to): array => array_map(
        static fn (DominoAct $act): DominoAct => in_array($act->ply, [1, 5], true) ? new DominoAct($act->kind, $act->ply, $act->path, null, true, $act->actedMs) : $act,
        array_slice(dominoHandOne(), $from, $to - $from),
    );
    $once = dominoPairs($stood(0, 2), Domino::STARTS + 2_500);
    $away = dominoPairs($stood(0, 8), Domino::STARTS + 8_500);

    expect($once->away(0))->toBeFalse()
        ->and($once->standing(0))->toBe(RoomSeatStanding::Playing)
        ->and($away->away(0))->toBeTrue()
        ->and($away->standing(0))->toBe(RoomSeatStanding::Away)
        ->and($away->turn())->toBe(0)
        ->and($away->serverPlaysFrom(1_200))->toBe(Domino::STARTS + 8_000 + 1_200)
        ->and($away->view(0)->tiles)->not->toBe([]);

    $back = dominoPairs([...$stood(0, 8), DominoAct::back(0, 8, Domino::STARTS + 8_200)], Domino::STARTS + 8_500);

    expect($back->away(0))->toBeFalse()
        ->and($back->standing(0))->toBe(RoomSeatStanding::Playing)
        ->and($back->ply)->toBe(8)
        ->and($back->serverPlaysFrom(1_200))->toBe(Domino::STARTS + 8_000 + Domino::TURN);

    // A seat's own play ends it as well.
    $played = dominoPairs($stood(0, 9), Domino::STARTS + 9_500);

    expect($played->away(0))->toBeFalse();
});

it('counts the turns played for a seat across hands: the pause is no back (ADR 038 decisions 26, 72)', function (): void {
    // Seat 2's last turn of hand 1 is ply 18, its first of hand 2 ply 19 (R8 a).
    $acts = array_map(
        static fn (DominoAct $act): DominoAct => in_array($act->ply, [18, 19], true) ? new DominoAct($act->kind, $act->ply, $act->path, null, true, $act->actedMs) : $act,
        dominoHandTwo(1),
    );
    $pause = dominoPairs(array_slice($acts, 0, 19), DOMINO_HAND_ONE_ENDS + 1_000);
    $game = dominoPairs($acts, DOMINO_HAND_TWO_OPENS + 1_500);

    expect($pause->phase)->toBe(RoomDominoPhase::Sheet)
        ->and($pause->away(2))->toBeFalse()
        ->and($game->hand()?->number)->toBe(2)
        ->and($game->ply)->toBe(20)
        ->and($game->away(2))->toBeTrue();
});

it('takes a back in the pause between hands (ADR 038 decisions 26, 72)', function (): void {
    // Seat 2's last two turns of hand 1 are plies 16 and 18.
    $acts = array_map(
        static fn (DominoAct $act): DominoAct => in_array($act->ply, [16, 18], true) ? new DominoAct($act->kind, $act->ply, $act->path, null, true, $act->actedMs) : $act,
        dominoHandOne(),
    );
    $away = dominoPairs($acts, DOMINO_HAND_ONE_ENDS + 2_000);
    $back = dominoPairs([...$acts, DominoAct::back(2, 19, DOMINO_HAND_ONE_ENDS + 1_000)], DOMINO_HAND_ONE_ENDS + 2_000);

    expect($away->phase)->toBe(RoomDominoPhase::Sheet)
        ->and($away->away(2))->toBeTrue()
        ->and($back->phase)->toBe(RoomDominoPhase::Sheet)
        ->and($back->away(2))->toBeFalse();
});

it('passes over a back from a seat that is not away (ADR 038 decision 16)', function (): void {
    $acts = array_map(
        static fn (DominoAct $act): DominoAct => in_array($act->ply, [2, 9], true) ? new DominoAct($act->kind, $act->ply, $act->path, null, true, $act->actedMs) : $act,
        dominoHandOne(10),
    );
    // Seat 1's back after one turn played for it changes nothing: its next is the second.
    array_splice($acts, 3, 0, [DominoAct::back(1, 3, Domino::STARTS + 3_200)]);

    expect(dominoPairs($acts, Domino::STARTS + 10_500)->away(1))->toBeTrue();
});

it('plays on for a seat whose player left, at the computer\'s pace (ADR 038 decisions 27, 28)', function (): void {
    $presence = [RoomSeatStanding::Playing, RoomSeatStanding::Left, RoomSeatStanding::Playing, RoomSeatStanding::Playing];
    $before = dominoPairs(dominoHandOne(2), Domino::STARTS + 2_100, $presence);
    $acts = [...dominoHandOne(2), DominoAct::play(2, ['3-1', 'right'], Domino::STARTS + 3_000, stoodIn: true)];
    $after = dominoPairs($acts, Domino::STARTS + 3_100, $presence);

    expect($before->turn())->toBe(1)
        ->and($before->standing(1))->toBe(RoomSeatStanding::Left)
        ->and($before->away(1))->toBeFalse()
        ->and($before->serverPlaysFrom(900))->toBe(Domino::STARTS + 2_000 + 900)
        ->and($before->serverPlaysFrom(900))->toBeLessThan($before->flagMs() ?? 0)
        ->and($after->ply)->toBe(3)
        ->and($after->phase)->toBe(RoomDominoPhase::Play)
        ->and($after->standing(1))->toBe(RoomSeatStanding::Left);
});

it('plays a computer\'s seat at the computer\'s pace, and never calls it away (ADR 038 decision 28)', function (): void {
    $presence = [RoomSeatStanding::Playing, RoomSeatStanding::Playing, RoomSeatStanding::Computer, RoomSeatStanding::Computer];
    $acts = array_map(
        static fn (DominoAct $act): DominoAct => in_array($act->ply, [0, 3, 4, 6, 7], true) ? new DominoAct($act->kind, $act->ply, $act->path, null, true, $act->actedMs) : $act,
        dominoHandOne(8),
    );
    $game = dominoPairs($acts, Domino::STARTS + 8_100, $presence);

    expect($game->turn())->toBe(0)
        ->and($game->standing(2))->toBe(RoomSeatStanding::Computer)
        ->and($game->away(2))->toBeFalse()
        ->and($game->serverPlaysFrom(900))->toBe(Domino::STARTS + 8_000 + Domino::TURN)
        ->and(dominoPairs(dominoHandOne(), Domino::STARTS, $presence)->serverPlaysFrom(900))->toBe(Domino::STARTS + 900);
});

it('refuses a presence that is not one per seat, or that says away', function (array $presence): void {
    expect(fn () => dominoPairs([], Domino::STARTS, $presence))->toThrow(InvalidArgumentException::class);
})->with([
    'three at four' => [[RoomSeatStanding::Playing, RoomSeatStanding::Playing, RoomSeatStanding::Playing]],
    'away' => [[RoomSeatStanding::Playing, RoomSeatStanding::Away, RoomSeatStanding::Playing, RoomSeatStanding::Playing]],
]);

it('ends the game without a result at ended_ms: inside a hand, no sheet (ADR 038 decision 27)', function (): void {
    $ended = Domino::STARTS + 5_500;
    $game = dominoPairs(dominoHandOne(8), $ended + 60_000, endedMs: $ended);

    expect($game->phase)->toBe(RoomDominoPhase::Over)
        ->and($game->stopped)->toBeTrue()
        ->and($game->winner)->toBeNull()
        ->and($game->dry())->toBeFalse()
        ->and($game->overMs)->toBe($ended)
        ->and($game->ply)->toBe(5)
        ->and($game->sheet())->toBeNull()
        ->and($game->turn())->toBeNull()
        ->and(dominoPairs(dominoHandOne(8), $ended - 1, endedMs: $ended)->phase)->toBe(RoomDominoPhase::Play);
});

it('ends the game without a result at ended_ms: in the pause, the last sheet stays (ADR 038 decision 27)', function (): void {
    $ended = DOMINO_HAND_ONE_ENDS + 3_000;
    $game = dominoPairs(dominoHandOne(), $ended + 60_000, endedMs: $ended);

    expect($game->phase)->toBe(RoomDominoPhase::Over)
        ->and($game->stopped)->toBeTrue()
        ->and($game->hands)->toHaveCount(1)
        ->and($game->sheet()?->number)->toBe(1)
        ->and($game->untilMs())->toBeNull()
        ->and($game->next())->toBeNull();
});

it('ends the game without a result at ended_ms in the countdown, with no hand (ADR 038 decision 27)', function (): void {
    $game = dominoPairs([], Domino::STARTS + 60_000, endedMs: Domino::STARTS - 1_000);

    expect($game->phase)->toBe(RoomDominoPhase::Over)
        ->and($game->stopped)->toBeTrue()
        ->and($game->hand())->toBeNull()
        ->and($game->sheet())->toBeNull();
});

it('makes a hand void, counts nothing and leaves the opener to the next deal (ADR 038 R5, R8)', function (): void {
    $deals = Domino::source([
        1 => Domino::deal(RoomTable::Pairs, [
            ['1-1', '1-0', '2-1', '6-5', '6-4', '5-4', '6-3'],
            ['0-0', '2-0', '3-0', '2-2', '3-2', '4-2', '6-6'],
            ['3-1', '4-1', '5-1', '6-1', '3-3', '4-4', '6-2'],
            ['4-0', '5-0', '6-0', '5-5', '5-2', '5-3', '4-3'],
        ]),
        2 => Domino::deal(RoomTable::Pairs, [
            ['0-0', '2-0', '3-0', '2-2', '3-2', '4-2', '6-6'],
            ['1-1', '6-5', '6-4', '5-4', '6-3', '5-3', '4-3'],
            ['4-0', '5-0', '6-0', '5-5', '5-2', '1-0', '6-1'],
            ['2-1', '3-1', '4-1', '5-1', '3-3', '4-4', '6-2'],
        ]),
    ]);
    $acts = [DominoAct::play(0, ['1-1'], Domino::STARTS + 4_000)];
    $sheet = Domino::game(RoomTable::Pairs, $deals, $acts, Domino::STARTS + 4_100);
    $next = Domino::game(RoomTable::Pairs, $deals, $acts, Domino::STARTS + 4_000 + Domino::REVEAL);

    expect($sheet->phase)->toBe(RoomDominoPhase::Sheet)
        ->and($sheet->sheet()?->ending)->toBe(RoomHandEnding::Void)
        ->and($sheet->sheet()?->by)->toBe(0)
        ->and($sheet->lines[1])->toBe([])
        ->and($sheet->ledger->sides)->toBe((new Domino101)->ledger(2)->sides)
        ->and($sheet->untilMs())->toBe(Domino::STARTS + 4_000 + Domino::REVEAL)
        ->and($sheet->next())->toBe([null, RoomOpenerWhy::LowestDouble])
        ->and($sheet->ply)->toBe(1)
        ->and($next->hand()?->number)->toBe(2)
        ->and($next->turn())->toBe(1)
        ->and($next->hand()?->why)->toBe(RoomOpenerWhy::LowestDouble);
});

/**
 * Every game played out at a table keeps the tiles, ends at 101 and never
 * leaves a hand in play with nothing to play.
 */
it('plays seeded games to 101 at every table (ADR 038 R1–R26)', function (RoomTable $table): void {
    Config::set('app.key', 'base64:'.base64_encode(str_repeat('d', 32)));

    foreach ([7, 8] as $seed) {
        [$game, $acts] = Domino::playOut($table, DominoDeal::source($table, $seed));

        expect($game->phase)->toBe(RoomDominoPhase::Over)
            ->and($game->winner)->not->toBeNull()
            ->and($game->ledger->sides[$game->winner ?? 0]['balance'])->toBeGreaterThanOrEqual(101)
            ->and($game->ply)->toBe(count($acts))
            ->and($game->overMs)->toBe($acts[count($acts) - 1]->actedMs);

        foreach ($game->hands as $hand) {
            $held = array_sum(array_map(count(...), $hand->tiles));

            expect($held + count($hand->boneyard) + count($hand->line))->toBe(28)
                ->and($hand->over())->toBeTrue();

            if ($hand->ending === RoomHandEnding::Finished) {
                $winner = $table->sideOf($hand->by ?? 0);
                $others = array_sum(array_filter($hand->count['left'] ?? [], static fn (int $seat): bool => $table->sideOf($seat) !== $winner, ARRAY_FILTER_USE_KEY));

                expect($hand->count['gain'] ?? null)->toBe($others);
            }

            if (in_array($hand->ending, [RoomHandEnding::Blocked, RoomHandEnding::Tied], true)) {
                expect($hand->drawable())->toBe(0);

                foreach ($hand->tiles as $tiles) {
                    expect(DominoRules::fits($tiles, $hand->ends()))->toBeFalse();
                }
            }
        }
    }
})->with(RoomTable::cases());

/*
 * The oracle's games (`games.json`, ADR 038 decision 58): whole games to
 * 101 at each table — deals R4 threw before a hand, every play, every
 * hand's end and the account after it. Each hand is walked turn by turn
 * through the judge, and the game is replayed from its acts at every
 * hand's opening and end, a second a play and the pause between hands.
 */

/**
 * Each game's index in `games.json`, named by the game and its number of
 * hands: a test loads its entry, so the run does not hold the fixture.
 *
 * @return array<string, array{0: int}>
 */
function dominoFixtureGames(): array
{
    $games = [];

    foreach (Domino::fixture('games')['games'] as $index => $game) {
        $games["{$game['game']}: ".count($game['hands']).' hands'] = [$index];
    }

    return $games;
}

/** A deal at a table that R4 throws away: seat 0 holds five doubles. */
function dominoFixtureThrown(RoomTable $table): DominoDeal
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
 * A game of `games.json` as a room would hold it: each hand's tries — a
 * deal R4 throws for each the oracle threw, then its deal —, its acts a
 * second apart from the hand's opening, and when each hand opened and
 * ended.
 *
 * @param  array<string, mixed>  $game
 * @return array{deals: Closure(int, int): DominoDeal, acts: list<DominoAct>, opens: list<int>, ends: list<int>}
 */
function dominoFixtureGame(array $game): array
{
    $table = RoomTable::from($game['table']);
    $tries = [];
    $acts = [];
    $opens = [];
    $ends = [];
    $at = Domino::STARTS;

    foreach ($game['hands'] as $hand) {
        $tries[$hand['hand']] = [
            ...array_fill(0, count($hand['thrown']), dominoFixtureThrown($table)),
            Domino::dealOf($table, $hand['deal']),
        ];
        $opens[] = $at;

        foreach ($hand['turns'] as $index => $turn) {
            $actedMs = $at + ($index + 1) * 1000;
            $acts[] = $turn['act'][0] === 'yield'
                ? DominoAct::yield(count($acts), $actedMs)
                : DominoAct::play(count($acts), array_slice($turn['act'], 1), $actedMs);
        }

        $ends[] = $at + count($hand['turns']) * 1000;
        $at = $ends[count($ends) - 1] + Domino::REVEAL;
    }

    return ['deals' => Domino::source($tries), 'acts' => $acts, 'opens' => $opens, 'ends' => $ends];
}

/*
 * A hand walked on its own knows nothing of the game after it, so who opens
 * the next hand is the replay's to check below: on a game's last hand it
 * is null (ADR 038 decision 66).
 */
it('plays every hand of the oracle\'s game as the oracle does, turn by turn, to the same end (ADR 038 R1–R19)', function (int $index): void {
    $game = Domino::fixture('games')['games'][$index];

    foreach ($game['hands'] as $hand) {
        $cite = "games.json {$game['game']} · hand {$hand['hand']}";
        $walk = Domino::walk([...$hand, 'table' => $game['table']], $hand['hand']);

        foreach ($walk['steps'] as $step) {
            expect(Domino::canon($step['actual']))->toBe(Domino::canon($step['expected']), "{$cite} · turn {$step['turn']}");
        }

        $end = Domino::endOf($walk['hand'], $hand['open']);
        unset($hand['end']['next']);

        expect(['seat' => $walk['hand']->opener, 'why' => $walk['hand']->why->value])->toBe($hand['opener'], "{$cite} · the opener")
            ->and(Domino::canon($end === null ? null : Domino::only($end, $hand['end'])))->toBe(Domino::canon($hand['end']), "{$cite} · the end");
    }
})->with(dominoFixtureGames());

it('replays the oracle\'s game from its acts: the deal R4 keeps, the opener, every hand\'s end, the account after it and the winner (ADR 038 decisions 20, 24, R4–R26)', function (int $index): void {
    $game = Domino::fixture('games')['games'][$index];
    $table = RoomTable::from($game['table']);
    ['deals' => $deals, 'acts' => $acts, 'opens' => $opens, 'ends' => $ends] = dominoFixtureGame($game);
    $last = count($game['hands']) - 1;

    foreach ($game['hands'] as $index => $hand) {
        $cite = "games.json {$game['game']} · hand {$hand['hand']}";
        $opened = Domino::game($table, $deals, $acts, $opens[$index]);
        $first = $opened->hand() ?? throw new RuntimeException("{$cite}: not dealt.");

        expect($opened->phase)->toBe(RoomDominoPhase::Play, "{$cite} · opened")
            ->and($first->number)->toBe($hand['hand'], "{$cite} · its number")
            ->and(Domino::dealShape($first->deal))->toBe($hand['deal'], "{$cite} · the deal R4 keeps, after ".count($hand['thrown']).' thrown')
            ->and(array_column($opened->ledger->sides, 'open'))->toBe($hand['open'], "{$cite} · the accounts open")
            ->and(['seat' => $first->opener, 'why' => $first->why->value])->toBe($hand['right'] ?? $hand['opener'], "{$cite} · who has the right");

        $ended = Domino::game($table, $deals, $acts, $ends[$index]);
        $played = $ended->hand() ?? throw new RuntimeException("{$cite}: no hand.");
        $count = $played->count ?? throw new RuntimeException("{$cite}: not over.");
        [$seat, $why] = $ended->next() ?? [null, null];
        $end = [
            'ending' => $played->ending?->value,
            'by' => $played->by,
            'winner' => $count['winner'],
            'left' => array_map(static fn (int $seat): array => ['seat' => $seat, 'tiles' => DominoTile::names($played->tiles[$seat]), 'pips' => $count['left'][$seat]], array_keys($played->tiles)),
            'counts' => array_map(static fn (int $side): array => ['side' => $side, 'pips' => $count['counts'][$side]], array_keys($count['counts'])),
            'gain' => $count['gain'],
            'next' => $why === null ? null : ['seat' => $seat, 'why' => $why->value],
            'line' => Domino::lineOf($played),
        ];

        expect($ended->phase)->toBe($index === $last ? RoomDominoPhase::Over : RoomDominoPhase::Sheet, "{$cite} · the phase at its end")
            ->and($ended->sheet())->toBe($played, "{$cite} · its sheet")
            ->and(['seat' => $played->opener, 'why' => $played->why->value])->toBe($hand['opener'], "{$cite} · the opener")
            ->and(Domino::canon($end))->toBe(Domino::canon($hand['end']), "{$cite} · the end")
            ->and(Domino::canon(Domino::account($ended->ledger)))->toBe(Domino::canon($hand['account']), "{$cite} · the account")
            ->and($ended->lines[$hand['hand']] ?? null)->toBe($ended->ledger->lines, "{$cite} · the hand's lines");
    }

    $over = Domino::game($table, $deals, $acts, $ends[$last] + Domino::REVEAL);

    expect($over->phase)->toBe(RoomDominoPhase::Over)
        ->and($over->overMs)->toBe($ends[$last])
        ->and($over->winner)->toBe($game['winner'])
        ->and($over->dry())->toBe($game['dry'])
        ->and($over->ply)->toBe(count($acts))
        ->and(count($over->hands))->toBe(count($game['hands']));
})->with(dominoFixtureGames());

it('holds games at every table, thrown deals, gives, every ending and dry wins (ADR 038 decision 58)', function (): void {
    $games = Domino::fixture('games')['games'];
    $hands = array_merge(...array_map(static fn (array $game): array => $game['hands'], $games));
    $tables = array_unique(array_column($games, 'table'));
    $endings = array_unique(array_map(static fn (array $hand): string => $hand['end']['ending'], $hands));
    $turns = array_merge(...array_map(static fn (array $hand): array => $hand['turns'], $hands));

    sort($tables);
    sort($endings);

    expect($tables)->toBe(['four', 'pairs', 'three', 'two'])
        ->and($endings)->toBe(['blocked', 'finished', 'tied', 'void'])
        ->and(array_filter($hands, static fn (array $hand): bool => $hand['thrown'] !== []))->not->toBeEmpty()
        ->and(array_filter($turns, static fn (array $turn): bool => $turn['act'] === ['yield']))->not->toBeEmpty()
        ->and(array_filter($games, static fn (array $game): bool => $game['dry']))->not->toBeEmpty();
});

/*
 * A game taken by hand (Y13, docs/architecture.md §12 "Tiles taken face
 * down", ADR 038 decisions 108–140): the deal and its flag, a deal that
 * stands and the opener found from it, a deal R4 throws and its next try,
 * the server's takes, a draw's since_ms, away over a deal, a draw and a
 * play, and every take or draw the server would not have taken passed
 * over. The pairs game above, its tiles taken in the deal's order.
 */

/**
 * The pairs game above taken by hand at a moment.
 *
 * @param  list<DominoAct>  $acts
 * @param  list<RoomSeatStanding>|null  $presence
 */
function dominoPicked(array $acts, int $nowMs, ?array $presence = null, ?int $endedMs = null, ?Closure $deals = null): DominoGame
{
    return Domino::byHand(RoomTable::Pairs, $deals ?? dominoPairsDeals(), $acts, $nowMs, $presence, $endedMs);
}

/** The last take of hand 1's deal, the seats taking a tenth of a second apart. */
const DOMINO_PICKED_STANDS = Domino::STARTS + 27 * 10;

/**
 * Hand 1 taken, then its first `$count` plays a second apart.
 *
 * @return list<DominoAct>
 */
function dominoPickedOne(int $count = 19, array $stoodIn = []): array
{
    return [...Domino::takes(RoomTable::Pairs, 0, Domino::STARTS, 10, $stoodIn), ...Domino::acts(array_slice(DOMINO_HAND_ONE, 0, $count), 28, DOMINO_PICKED_STANDS)];
}

/**
 * A game at `$table` taken by hand from a seeded source and played by the
 * first legal play until a seat is to draw.
 *
 * @return array{acts: list<DominoAct>, game: DominoGame, at: int}
 */
function dominoPickedToDraw(RoomTable $table, int $seed): array
{
    $acts = Domino::takes($table, 0, Domino::STARTS);
    $at = Domino::STARTS + 1_000;

    foreach (range(1, 60) as $step) {
        $game = Domino::byHand($table, DominoDeal::source($table, $seed), $acts, $at);

        if ($game->drawing() !== null) {
            return ['acts' => $acts, 'game' => $game, 'at' => $at];
        }

        $play = $game->legal()[0] ?? throw new LogicException('A seat to move that is not to draw has a play.');
        $acts[] = DominoAct::play($game->ply, $play['ends'] === [] ? [$play['tile']->name()] : [$play['tile']->name(), $play['ends'][0]], $at);
        $at += 1_000;
    }

    throw new LogicException("No draw in seed {$seed}.");
}

describe('a game taken by hand (Y13)', function (): void {
    it('lays the first pile at started_ms, face down: a deal with nothing to play and a flag deal_ms later (ADR 038 decisions 108–113, 133, 139)', function (): void {
        $game = dominoPicked([], Domino::STARTS);
        $pile = $game->dealing();

        expect($game->phase)->toBe(RoomDominoPhase::Deal)
            ->and($game->byHand())->toBeTrue()
            ->and($pile?->hand)->toBe(1)
            ->and($pile?->try)->toBe(0)
            ->and($pile?->laidMs)->toBe(Domino::STARTS)
            ->and($pile?->free())->toBe(range(1, 28))
            ->and($game->dealUntilMs())->toBe(Domino::STARTS + Domino::DEAL)
            ->and($game->dealOpener())->toBe([null, RoomOpenerWhy::LowestDouble])
            ->and($game->dealOpensMs())->toBe(Domino::STARTS)
            ->and($game->hand())->toBeNull()
            ->and([$game->turn(), $game->sinceMs(), $game->flagMs(), $game->legal(), $game->mayGive(), $game->sheet()])->toBe([null, null, null, [], false, null])
            ->and($game->pileOpen())->toBeFalse()
            ->and($game->serverPlaysFrom(1_000))->toBeNull()
            // Every seat a present player: nobody takes for them before the flag.
            ->and($game->serverTakesFrom(1_000))->toBe(Domino::STARTS + Domino::DEAL)
            ->and($game->serverTakes(Domino::STARTS + Domino::DEAL - 1, 1_000))->toBe([])
            ->and($game->serverTakes(Domino::STARTS + Domino::DEAL, 1_000))->toBe([7, 7, 7, 7]);

        $view = $game->view(1);

        expect([$view->hand, $view->turn, $view->tiles, $view->line, $view->held, $view->boneyard, $view->events, $view->legal])->toBe([1, null, [], [], [0, 0, 0, 0], 0, [], []])
            ->and(dominoPicked([], Domino::STARTS - 1)->phase)->toBe(RoomDominoPhase::Countdown)
            ->and(dominoPicked([], Domino::STARTS - 1)->pile)->toBeNull();
    });

    it('counts each take, the places public, the tiles not; the deal stands at the last take and the opener is found from it (ADR 038 decisions 110, 111, 121, 133)', function (): void {
        $takes = Domino::takes(RoomTable::Pairs, 0, Domino::STARTS);
        $taking = dominoPicked(array_slice($takes, 0, 10), Domino::STARTS + 95);

        expect($taking->phase)->toBe(RoomDominoPhase::Deal)
            ->and($taking->ply)->toBe(10)
            ->and(array_map($taking->held(...), [0, 1, 2, 3]))->toBe([3, 3, 2, 2])
            ->and($taking->dealing()?->by)->toBe([1 => 0, 8 => 1, 15 => 2, 22 => 3, 2 => 0, 9 => 1, 16 => 2, 23 => 3, 3 => 0, 10 => 1])
            ->and($taking->view(0)->tiles)->toBe([]);

        $stood = dominoPicked($takes, DOMINO_PICKED_STANDS);
        $hand = $stood->hand();

        // The deal as the taps made it is the deal itself, so seat 2 opens with `1-1` (R6), its turn from the last take.
        expect($stood->phase)->toBe(RoomDominoPhase::Play)
            ->and($stood->ply)->toBe(28)
            ->and($stood->dealing())->toBeNull()
            ->and($hand?->number)->toBe(1)
            ->and($hand?->opensMs)->toBe(Domino::STARTS)
            ->and($hand?->taken)->toBeTrue()
            ->and([$stood->turn(), $hand?->why])->toBe([2, RoomOpenerWhy::LowestDouble])
            ->and($stood->sinceMs())->toBe(DOMINO_PICKED_STANDS)
            ->and($stood->flagMs())->toBe(DOMINO_PICKED_STANDS + Domino::TURN)
            ->and(array_map(DominoTile::names(...), $hand->tiles ?? []))->toBe(array_map(DominoTile::names(...), dominoPairsDeals()(1, 0)->hands))
            ->and($stood->pileOpen())->toBeFalse()
            ->and($stood->dealUntilMs())->toBeNull();

        // Hand 1 played on, as dealt: the same end, the same account.
        $played = dominoPicked(dominoPickedOne(), DOMINO_PICKED_STANDS + 19_500);
        $dealt = dominoPairs(dominoHandOne(), DOMINO_HAND_ONE_ENDS + 500);

        expect($played->phase)->toBe(RoomDominoPhase::Sheet)
            ->and($played->ply)->toBe(28 + 19)
            ->and([$played->hand()?->ending, $played->hand()?->by, $played->hand()?->count])->toBe([$dealt->hand()?->ending, $dealt->hand()?->by, $dealt->hand()?->count])
            ->and($played->ledger)->toEqual($dealt->ledger)
            ->and($played->pileOpen())->toBeTrue()
            ->and($played->untilMs())->toBe(DOMINO_PICKED_STANDS + 19_000 + Domino::REVEAL);
    });

    it('lays the next hand\'s pile after the sheet, its opener the one the hand before gave the right to (ADR 038 decisions 108, 133; R8 a)', function (): void {
        $next = DOMINO_PICKED_STANDS + 19_000 + Domino::REVEAL;
        $game = dominoPicked(dominoPickedOne(), $next);

        expect($game->phase)->toBe(RoomDominoPhase::Deal)
            ->and($game->dealing()?->hand)->toBe(2)
            ->and($game->dealing()?->laidPly)->toBe(47)
            ->and($game->dealOpener())->toBe([2, RoomOpenerWhy::Finished])
            ->and($game->dealOpensMs())->toBe($next)
            ->and($game->sheet())->toBeNull()
            ->and($game->hand()?->number)->toBe(1)
            ->and($game->pileOpen())->toBeFalse();
    });

    it('passes over a take the server would not have taken (ADR 038 decisions 112, 121)', function (DominoAct $act): void {
        $game = dominoPicked([...array_slice(Domino::takes(RoomTable::Pairs, 0, Domino::STARTS), 0, 7), $act], Domino::STARTS + Domino::DEAL + 10_000);

        expect($game->ply)->toBe(7)
            ->and(array_sum(array_map($game->held(...), [0, 1, 2, 3])))->toBe(7);
    })->with([
        'a place taken' => [fn (): DominoAct => DominoAct::take(7, 1, 3, Domino::STARTS + 500)],
        'a stale ply' => [fn (): DominoAct => DominoAct::take(6, 28, 3, Domino::STARTS + 500)],
        'a ply ahead' => [fn (): DominoAct => DominoAct::take(8, 28, 3, Domino::STARTS + 500)],
        'at the flag' => [fn (): DominoAct => DominoAct::take(7, 28, 3, Domino::STARTS + Domino::DEAL)],
        'no place' => [fn (): DominoAct => DominoAct::take(7, 29, 3, Domino::STARTS + 500)],
        'no seat of the table' => [fn (): DominoAct => DominoAct::take(7, 28, 4, Domino::STARTS + 500)],
    ]);

    it('passes over an eighth take, and a take or a draw in a game dealt by the server (ADR 038 decisions 110, 120)', function (): void {
        $eighth = [...array_map(static fn (int $nth): DominoAct => DominoAct::take($nth, $nth + 1, 0, Domino::STARTS + $nth), range(0, 6)), DominoAct::take(7, 20, 0, Domino::STARTS + 100)];
        $dealt = dominoPairs([DominoAct::take(0, 1, 0, Domino::STARTS + 10), DominoAct::draw(0, [2], Domino::STARTS + 20), ...dominoHandOne(1)], Domino::STARTS + 1_500);

        expect(dominoPicked($eighth, Domino::STARTS + 200)->ply)->toBe(7)
            ->and(dominoPicked($eighth, Domino::STARTS + 200)->held(0))->toBe(7)
            ->and($dealt->ply)->toBe(1)
            ->and($dealt->pile)->toBeNull()
            ->and($dealt->byHand())->toBeFalse();
    });

    it('takes the server\'s places at or after the flag, and counts a deal it finished as a turn played for the seat (ADR 038 decisions 113, 138)', function (): void {
        // Every seat took six, places 7s + 1 … 7s + 6: places 7, 14, 21 and 28 are left.
        $own = array_slice(Domino::takes(RoomTable::Pairs, 0, Domino::STARTS), 0, 24);
        $flag = Domino::STARTS + Domino::DEAL;
        $server = [DominoAct::take(24, 7, 0, $flag + 5, true), DominoAct::take(25, 14, 1, $flag + 5, true), DominoAct::take(26, 21, 2, $flag + 5, true), DominoAct::take(27, 28, 3, $flag + 5, true)];
        $short = dominoPicked($own, $flag);

        expect($short->serverTakesFrom(1_000))->toBe($flag)
            ->and($short->serverTakes($flag - 1, 1_000))->toBe([])
            ->and($short->serverTakes($flag, 1_000))->toBe([1, 1, 1, 1])
            // A seat's own tap at the flag is late.
            ->and(dominoPicked([...$own, DominoAct::take(24, 28, 3, $flag)], $flag + 10)->ply)->toBe(24);

        $game = dominoPicked([...$own, ...$server], $flag + 10);

        expect($game->phase)->toBe(RoomDominoPhase::Play)
            ->and($game->ply)->toBe(28)
            ->and($game->sinceMs())->toBe($flag + 5)
            ->and($game->pile?->stoodIn)->toBe([7 => true, 14 => true, 21 => true, 28 => true])
            ->and(array_map($game->away(...), [0, 1, 2, 3]))->toBe([false, false, false, false]);
    });

    it('takes for a seat the server plays once the players are done — the players choose first — and at the flag (ADR 038 decisions 113, 136)', function (): void {
        $presence = [RoomSeatStanding::Playing, RoomSeatStanding::Computer, RoomSeatStanding::Left, RoomSeatStanding::Playing];
        $players = array_values(array_filter(Domino::takes(RoomTable::Pairs, 0, Domino::STARTS), static fn (DominoAct $act): bool => in_array($act->seat, [0, 3], true)));
        $players = array_map(static fn (int $nth, DominoAct $act): DominoAct => DominoAct::take($nth, $act->places[0], (int) $act->seat, Domino::STARTS + 100 * $nth), array_keys($players), $players);
        $waiting = dominoPicked(array_slice($players, 0, 13), Domino::STARTS + 1_300, $presence);
        $done = dominoPicked($players, Domino::STARTS + 1_400, $presence);

        expect($waiting->serverTakesFrom(1_000))->toBe(Domino::STARTS + Domino::DEAL)
            ->and($waiting->serverTakes(Domino::STARTS + 1_300, 1_000))->toBe([])
            ->and($done->serverTakesFrom(1_000))->toBe(Domino::STARTS + 1_300 + 1_000)
            ->and($done->serverTakes(Domino::STARTS + 2_299, 1_000))->toBe([])
            ->and($done->serverTakes(Domino::STARTS + 2_300, 1_000))->toBe([1 => 7, 2 => 7]);

        // A table of one player: from the laying, the computer waits only for it.
        $alone = dominoPicked([], Domino::STARTS, [RoomSeatStanding::Playing, RoomSeatStanding::Computer, RoomSeatStanding::Computer, RoomSeatStanding::Computer]);

        expect($alone->serverTakesFrom(1_000))->toBe(Domino::STARTS + Domino::DEAL);
    });

    it('throws a deal R4 throws, opens its pile for half the pause, and lays the next try, taken again (ADR 038 decisions 114, 140; R4)', function (): void {
        $deals = Domino::source([1 => [
            Domino::deal(RoomTable::Pairs, [['0-0', '1-1', '2-2', '3-3', '4-4', '6-5', '6-4'], ['5-5', '1-0', '2-0', '3-1', '4-2', '5-3', '6-3'], ['6-6', '3-0', '4-0', '2-1', '4-1', '5-2', '5-4'], ['5-0', '6-0', '5-1', '6-1', '3-2', '6-2', '4-3']]),
            dominoPairsDeals()(1, 0),
        ]]);
        $first = Domino::takes(RoomTable::Pairs, 0, Domino::STARTS);
        $thrown = dominoPicked($first, DOMINO_PICKED_STANDS, deals: $deals);
        $until = DOMINO_PICKED_STANDS + intdiv(Domino::REVEAL, 2);

        expect($thrown->phase)->toBe(RoomDominoPhase::Deal)
            ->and($thrown->dealing()?->thrown)->toBe([['seat' => 0, 'doubles' => 5]])
            ->and($thrown->pileOpen())->toBeTrue()
            ->and($thrown->thrownUntilMs())->toBe($until)
            ->and($thrown->dealUntilMs())->toBeNull()
            ->and($thrown->hand())->toBeNull()
            ->and($thrown->ply)->toBe(28)
            ->and($thrown->serverTakesFrom(1_000))->toBeNull();

        $again = dominoPicked($first, $until, deals: $deals);

        expect($again->dealing()?->try)->toBe(1)
            ->and($again->dealing()?->laidMs)->toBe($until)
            ->and($again->dealing()?->laidPly)->toBe(28)
            ->and($again->dealing()?->free())->toBe(range(1, 28))
            ->and($again->dealUntilMs())->toBe($until + Domino::DEAL)
            ->and($again->dealOpensMs())->toBe(Domino::STARTS)
            ->and($again->pileOpen())->toBeFalse();

        // A take sent to the thrown pile before the next is laid is passed over; the next try's taken again stands.
        $second = Domino::takes(RoomTable::Pairs, 28, $until + 100);
        $stood = dominoPicked([...$first, DominoAct::take(28, 1, 0, $until - 1), ...$second], $until + 100 + 27 * 10, deals: $deals);

        expect($stood->phase)->toBe(RoomDominoPhase::Play)
            ->and($stood->ply)->toBe(56)
            ->and($stood->hand()?->opensMs)->toBe(Domino::STARTS)
            ->and($stood->turn())->toBe(2);
    });

    it('makes the seat that holds no play draw by its own act, each draw a whole turn\'s time again (ADR 038 decisions 115, 117)', function (RoomTable $table, int $seed): void {
        ['acts' => $acts, 'game' => $game, 'at' => $at] = dominoPickedToDraw($table, $seed);
        $drawing = $game->drawing() ?? throw new LogicException('A seat to draw.');
        $hand = $game->hand();
        $free = $game->pile?->free() ?? [];

        expect($drawing['seat'])->toBe($game->turn())
            ->and($drawing['take'])->toBe(min(2, count($hand->boneyard ?? []) - 2))
            ->and($game->legal())->toBe([])
            ->and($game->serverPlaysFrom(1_000))->toBe($game->sinceMs() + Domino::TURN)
            ->and(count($free))->toBe(count($hand->boneyard ?? []));

        $places = array_slice($free, -$drawing['take']);
        $tiles = array_map(static fn (int $place): string => $game->pile->tileAt($place)->name(), $places);
        $after = Domino::byHand($table, DominoDeal::source($table, $seed), [...$acts, DominoAct::draw($game->ply, $places, $at + 500)], $at + 600);

        expect($after->ply)->toBe($game->ply + 1)
            ->and(array_slice(DominoTile::names($after->hand()->tiles[$drawing['seat']] ?? []), -$drawing['take']))->toBe($tiles)
            ->and(DominoTile::names($after->hand()->drawn[$drawing['seat']] ?? []))->toBe($tiles)
            ->and(array_map(static fn (int $place): ?int => $after->pile?->by[$place] ?? null, $places))->toBe(array_fill(0, $drawing['take'], $drawing['seat']))
            ->and($after->turn() === $drawing['seat'] ? $after->sinceMs() : $at + 500)->toBe($at + 500)
            ->and($after->hand()?->last['then'][0] ?? null)->toMatchArray(['seat' => $drawing['seat'], 'drew' => $drawing['take']]);

        // Passed over: places not free, too few, too many, twice the same, another ply, after the flag; the server's at its flag stands.
        foreach ([
            DominoAct::draw($game->ply, [1], $at + 500),
            DominoAct::draw($game->ply, array_slice($free, 0, $drawing['take'] - 1) ?: [], $at + 500),
            DominoAct::draw($game->ply, array_slice($free, 0, $drawing['take'] + 1), $at + 500),
            DominoAct::draw($game->ply, array_fill(0, 2, $free[0]), $at + 500),
            DominoAct::draw($game->ply - 1, array_slice($free, 0, $drawing['take']), $at + 500),
            DominoAct::draw($game->ply, array_slice($free, 0, $drawing['take']), (int) $game->sinceMs() + Domino::TURN),
            DominoAct::play($game->ply, [DominoTile::names($hand->tiles[$drawing['seat']] ?? [])[0], 'left'], $at + 500),
        ] as $index => $wrong) {
            expect(Domino::byHand($table, DominoDeal::source($table, $seed), [...$acts, $wrong], $at + Domino::TURN * 2)->ply)->toBe($game->ply, "wrong {$index}");
        }

        $server = Domino::byHand($table, DominoDeal::source($table, $seed), [...$acts, DominoAct::draw($game->ply, array_slice($free, 0, $drawing['take']), (int) $game->sinceMs() + Domino::TURN + 5, true)], $at + Domino::TURN * 2);

        expect($server->ply)->toBe($game->ply + 1)
            ->and($server->pile?->stoodIn)->toHaveKey(array_slice($free, 0, 1)[0]);
    })->with([
        '«101» at two' => [RoomTable::Two, 1],
        '«101» at three' => [RoomTable::Three, 7],
    ]);

    it('draws one place at «Bazar» where only one is above the reserve (ADR 038 R12, decision 115)', function (): void {
        ['game' => $game, 'acts' => $acts, 'at' => $at] = Domino::pickedTo(new Domino101, RoomTable::Three, 1, 43);
        $drawing = $game->drawing();
        $free = $game->pile?->free() ?? [];

        expect($drawing['take'] ?? null)->toBe(1)
            ->and(count($game->hand()->boneyard ?? []))->toBe(Domino101::RESERVE + 1)
            ->and($free)->toHaveCount(Domino101::RESERVE + 1);

        $two = Domino::byHand(RoomTable::Three, DominoDeal::source(RoomTable::Three, 1), [...$acts, DominoAct::draw($game->ply, array_slice($free, 0, 2), $at + 100)], $at + 200);
        $one = Domino::byHand(RoomTable::Three, DominoDeal::source(RoomTable::Three, 1), [...$acts, DominoAct::draw($game->ply, [$free[2]], $at + 100)], $at + 200);

        expect($two->ply)->toBe($game->ply)
            ->and($one->ply)->toBe($game->ply + 1)
            ->and(count($one->hand()->boneyard ?? []))->toBe(Domino101::RESERVE)
            ->and($one->pile?->free())->toBe(array_slice($free, 0, 2))
            ->and($one->drawing())->toBeNull();
    });

    it('passes a seat without a play by itself once the boneyard is down to the reserve: nobody draws (ADR 038 R12, R14, decision 115)', function (): void {
        ['game' => $game] = Domino::pickedTo(new Domino101, RoomTable::Two, 10, 42);
        $hand = $game->hand();

        expect(count($hand->boneyard ?? []))->toBe(Domino101::RESERVE)
            ->and($hand?->closed())->toBeFalse()
            ->and($hand?->drawable())->toBe(0)
            ->and(array_filter($hand->last['then'] ?? [], static fn (array $then): bool => $then['passed'] && $then['drew'] === 0))->not->toBe([])
            ->and($game->drawing())->toBeNull()
            ->and($game->legal())->not->toBe([]);
    });

    it('passes a seat without a play by itself at a shut line, though tiles above the reserve lie face down (ADR 038 R13, decision 115)', function (): void {
        ['game' => $game, 'at' => $at] = Domino::pickedTo(new Domino101, RoomTable::Two, 23, 30);
        $hand = $game->hand();
        $passed = array_values(array_filter($hand->last['then'] ?? [], static fn (array $then): bool => $then['passed'] && $then['drew'] === 0));

        expect($hand?->closed())->toBeTrue()
            ->and(count($hand->boneyard ?? []))->toBeGreaterThan(Domino101::RESERVE)
            ->and($passed)->not->toBe([])
            ->and($game->drawing())->toBeNull()
            // Nothing of the boneyard was taken after the line shut: its places are as free as before.
            ->and(count($game->pile?->free() ?? []))->toBe(count($hand->boneyard ?? []));
    });

    it('counts a draw the server made for a seat as a turn played for it, and the seat\'s own draw ends the row (ADR 038 decision 117)', function (): void {
        ['acts' => $acts, 'game' => $game] = dominoPickedToDraw(RoomTable::Two, 1);
        $seat = (int) $game->turn();
        $source = DominoDeal::source(RoomTable::Two, 1);
        $flag = (int) $game->sinceMs() + Domino::TURN;
        $places = array_slice($game->pile?->free() ?? [], 0, $game->drawing()['take'] ?? 0);
        $server = Domino::byHand(RoomTable::Two, $source, [...$acts, DominoAct::draw($game->ply, $places, $flag + 5, true)], $flag + 10);
        $own = Domino::byHand(RoomTable::Two, $source, [...$acts, DominoAct::draw($game->ply, $places, $flag - 5)], $flag + 10);
        // Then one more act the server makes for the seat — its next draw or its play — and it is away.
        $next = $server->drawing() !== null
            ? DominoAct::draw($server->ply, array_slice($server->pile?->free() ?? [], 0, $server->drawing()['take']), $flag + 20, true)
            : (static function () use ($server, $flag): DominoAct {
                $play = $server->legal()[0];

                return DominoAct::play($server->ply, $play['ends'] === [] ? [$play['tile']->name()] : [$play['tile']->name(), $play['ends'][0]], $flag + 20, true);
            })();
        $twice = Domino::byHand(RoomTable::Two, $source, [...$acts, DominoAct::draw($game->ply, $places, $flag + 5, true), $next], $flag + 30);

        expect($server->ply)->toBe($game->ply + 1)
            ->and($server->turn() === $seat ? $server->away($seat) : false)->toBeFalse()
            ->and($own->away($seat))->toBeFalse()
            ->and($twice->ply)->toBe($game->ply + 2)
            ->and($twice->away($seat))->toBeTrue();
    });

    it('makes a seat away over a deal, a draw and a play the server made for it, and its own take ends the row (ADR 038 decisions 117, 138)', function (): void {
        // Seat 3's seven are the server's at the flag; then its first turn of hand 1 is the server's too.
        $flag = Domino::STARTS + Domino::DEAL;
        $own = array_values(array_filter(Domino::takes(RoomTable::Pairs, 0, Domino::STARTS), static fn (DominoAct $act): bool => $act->seat !== 3));
        $own = array_map(static fn (int $nth, DominoAct $act): DominoAct => DominoAct::take($nth, $act->places[0], (int) $act->seat, $act->actedMs), array_keys($own), $own);
        $server = array_map(static fn (int $nth): DominoAct => DominoAct::take(21 + $nth, 22 + $nth, 3, $flag + 1, true), range(0, 6));
        $dealt = dominoPicked([...$own, ...$server], $flag + 2);

        expect($dealt->away(3))->toBeFalse()
            ->and($dealt->phase)->toBe(RoomDominoPhase::Play);

        // Hand 1's plays, seat 3's (the fifth, `3-3 right`) by the server: two in a row for it.
        $plays = Domino::acts(array_slice(DOMINO_HAND_ONE, 0, 5), 28, $flag + 1);
        $plays[4] = new DominoAct($plays[4]->kind, $plays[4]->ply, $plays[4]->path, null, true, $plays[4]->actedMs);
        $away = dominoPicked([...$own, ...$server, ...$plays], $flag + 6_000);

        expect($away->away(3))->toBeTrue()
            ->and($away->standing(3))->toBe(RoomSeatStanding::Away);

        // The same play for it after a deal it took itself: one turn in its row, so not away.
        $taken = Domino::takes(RoomTable::Pairs, 0, Domino::STARTS);
        $itself = dominoPicked([...$taken, ...Domino::acts(array_slice(DOMINO_HAND_ONE, 0, 4), 28, $flag + 1), $plays[4]], $flag + 6_000);

        expect($itself->away(3))->toBeFalse()
            ->and($itself->ply)->toBe(33);
    });

    it('ends a game stopped in a deal inside the hand being dealt: no sheet, its counts, its pile open (ADR 038 decision 134)', function (): void {
        $takes = array_slice(Domino::takes(RoomTable::Pairs, 0, Domino::STARTS), 0, 9);
        $game = dominoPicked($takes, Domino::STARTS + 5_000, endedMs: Domino::STARTS + 1_000);

        expect($game->phase)->toBe(RoomDominoPhase::Over)
            ->and($game->stopped)->toBeTrue()
            ->and($game->dealing()?->hand)->toBe(1)
            ->and(array_map($game->held(...), [0, 1, 2, 3]))->toBe([3, 2, 2, 2])
            ->and($game->sheet())->toBeNull()
            ->and($game->pileOpen())->toBeTrue()
            ->and($game->dealUntilMs())->toBeNull()
            ->and($game->winner)->toBeNull();
    });
});
