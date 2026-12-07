<?php

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\RoomAct;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Support\RoomClock;
use App\Models\User;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DominoRooms;
use Tests\Support\Rooms;

/*
 * «Növbəti əl» (docs/architecture.md §12 "Domino", ADR 038 decision 148):
 * in the pause after a hand a seat's player may say it, once, at the
 * game's ply; once every seat the pause waits for — each seat a player
 * holds that is not away — said it, the next hand opens at that moment,
 * dealt or laid face down; a game against computers opens it at one tap.
 * Outside a pause, at another ply and a second time it is late, and a
 * watcher has no seat to say it from.
 */

beforeEach(function (): void {
    DominoRooms::on();
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo('2026-12-07 10:00:00');
    [$this->resad, $this->aygun, $this->kamal] = User::factory()->player()->count(3)->create()->all();
});

/**
 * Each seat's player's account, by seat.
 *
 * @param  list<User>  $accounts
 * @return array<int, User>
 */
function nextSeats(RoomGame $game, array $accounts): array
{
    $bySeat = [];

    foreach ($game->seats ?? [] as $seat => $player) {
        foreach ($accounts as $account) {
            if ($player !== null && $game->room->rowOf($account)?->id === $player) {
                $bySeat[$seat] = $account;
            }
        }
    }

    return $bySeat;
}

/**
 * Plays through the route until the phase is `$phase`: a seat of
 * `$bySeat` takes the first free places at the deal, draws the first free
 * places or plays its first play a second into its turn; a computer's seat
 * is played by the server on the reads. The domino part `$watcher` reads.
 *
 * @param  array<int, User>  $bySeat
 * @return array<string, mixed>
 */
function nextPlayTo(RoomGame $game, array $bySeat, User $watcher, string $phase): array
{
    for ($step = 0; $step < 2_000; $step++) {
        // Through the route: the read hands the computer's turn to `defer()`.
        $domino = DominoRooms::state($watcher, $game->room)['domino'];

        if ($domino['phase'] === $phase) {
            return $domino;
        }

        if ($domino['phase'] === 'countdown') {
            test()->travelTo(RoomClock::at($domino['starts_ms']));

            continue;
        }

        if ($domino['phase'] === 'deal') {
            if ($domino['pile']['thrown'] !== null) {
                test()->travelTo(RoomClock::at($domino['pile']['thrown']['until_ms']));

                continue;
            }

            foreach ($bySeat as $seat => $account) {
                $free = array_values(array_filter($domino['pile']['places'], static fn (array $place): bool => $place['by'] === null));
                $held = count(array_filter($domino['pile']['places'], static fn (array $place): bool => $place['by'] === $seat));

                if ($held < RoomTable::HAND && $free !== []) {
                    test()->travel(100)->milliseconds();
                    nextAct($account, $game, 'take', $domino['ply'], [$free[0]['place']])->assertOk();
                    $domino = DominoRooms::peek($watcher, $game->room);
                }
            }

            continue;
        }

        $account = $bySeat[$domino['turn']] ?? null;

        if ($domino['phase'] !== 'play' || $account === null) {
            test()->travel(1)->seconds();

            continue;
        }

        test()->travelTo(RoomClock::at($domino['since_ms'] + 1_000));
        $draw = DominoRooms::peek($account, $game->room)['mine']['draw'];

        if ($draw !== null) {
            $free = array_values(array_filter($domino['pile']['places'], static fn (array $place): bool => $place['by'] === null));
            nextAct($account, $game, 'draw', $domino['ply'], array_slice(array_column($free, 'place'), 0, $draw['take']))->assertOk()->assertJsonPath('status', 'accepted');
        } else {
            DominoRooms::play($account, $game)->assertOk()->assertJsonPath('status', 'accepted');
        }
    }

    throw new RuntimeException("The game never reached {$phase}.");
}

/**
 * An act posted by `$account`'s device.
 *
 * @param  list<int|string>|null  $path
 */
function nextAct(User $account, RoomGame $game, string $kind, ?int $ply, ?array $path = null): TestResponse
{
    return test()->actingAs($account)->postJson(route('rooms.acts.store', $game->room), array_filter([
        'event_id' => strtolower((string) Str::ulid()),
        'game_id' => $game->id,
        'kind' => $kind,
        'ply' => $ply,
        'path' => $path,
    ], static fn (mixed $value): bool => $value !== null));
}

/** The game's «Növbəti əl» rows: ply and who sent it. */
function nextRows(RoomGame $game): array
{
    return RoomAct::query()->where('room_game_id', $game->id)->where('kind', 'next')->orderBy('id')->get()
        ->map(static fn (RoomAct $act): array => [$act->ply, $act->room_player_id])->all();
}

it('opens the next hand of a dealt game once both seats said «Növbəti əl», at that moment, each once and at the game\'s ply (ADR 038 decision 148)', function (): void {
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two);
    $bySeat = nextSeats($game, [$this->resad, $this->aygun]);
    Rooms::join($game->room, $this->kamal);

    // Before a hand is over there is nothing to go on to.
    DominoRooms::act($this->resad, $game, 'next', 0)->assertOk()->assertJsonPath('status', 'late');

    $sheet = nextPlayTo($game, $bySeat, $this->resad, 'sheet');
    $ply = $sheet['ply'];
    $until = $sheet['sheet']['until_ms'];
    [$first, $second] = [$bySeat[0], $bySeat[1]];

    expect($sheet['sheet']['go_on'])->toBe(['by' => [], 'awaited' => [0, 1]]);

    // A watcher has no seat; another ply is late.
    DominoRooms::act($this->kamal, $game, 'next', $ply)->assertForbidden();
    DominoRooms::act($first, $game, 'next', $ply - 1)->assertOk()->assertJsonPath('status', 'late');

    $this->travel(1)->seconds();
    DominoRooms::act($first, $game, 'next', $ply)->assertOk()->assertJsonPath('status', 'accepted');
    DominoRooms::act($first, $game, 'next', $ply)->assertOk()->assertJsonPath('status', 'late');
    $waiting = DominoRooms::peek($second, $game->room);

    expect([$waiting['phase'], $waiting['sheet']['go_on'], $waiting['sheet']['until_ms']])->toBe(['sheet', ['by' => [0], 'awaited' => [0, 1]], $until]);

    $this->travel(1)->seconds();
    $at = RoomClock::nowMs();
    DominoRooms::act($second, $game, 'next', $ply)->assertOk()->assertJsonPath('status', 'accepted');
    $opened = DominoRooms::peek($first, $game->room);

    expect($at)->toBeLessThan($until)
        ->and([$opened['phase'], $opened['hand']['number'], $opened['hand']['opens_ms'], $opened['sheet']])->toBe(['play', $sheet['hand']['number'] + 1, $at, null])
        ->and(nextRows($game))->toBe([[$ply, $game->seats[0]], [$ply, $game->seats[1]]]);

    // The pause is over: a late press is late.
    DominoRooms::act($first, $game, 'next', $opened['ply'])->assertOk()->assertJsonPath('status', 'late');
});

it('opens the next hand at one tap of the one player against the computer (ADR 038 decision 148)', function (): void {
    $game = DominoRooms::start($this->resad, [], RoomTable::Two);
    $bySeat = nextSeats($game, [$this->resad]);

    expect($game->seats[1])->toBeNull();

    $sheet = nextPlayTo($game, $bySeat, $this->resad, 'sheet');

    expect($sheet['sheet']['go_on'])->toBe(['by' => [], 'awaited' => [0]]);

    $this->travel(1)->seconds();
    $at = RoomClock::nowMs();
    DominoRooms::act($this->resad, $game, 'next', $sheet['ply'])->assertOk()->assertJsonPath('status', 'accepted');
    $opened = DominoRooms::peek($this->resad, $game->room);

    expect([$opened['phase'] === 'sheet', $opened['hand']['number'], $opened['hand']['opens_ms']])->toBe([false, $sheet['hand']['number'] + 1, $at]);
});

it('lays the next pile of a game taken by hand once both seats said «Növbəti əl», with the deal\'s whole time (ADR 038 decision 148)', function (): void {
    DominoRooms::$byHand = true;
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two, mechanic: RoomMechanic::Domino365);
    $bySeat = nextSeats($game, [$this->resad, $this->aygun]);

    expect($game->deal_ms)->not->toBeNull();

    $sheet = nextPlayTo($game, $bySeat, $this->resad, 'sheet');

    expect($sheet['sheet']['go_on'])->toBe(['by' => [], 'awaited' => [0, 1]]);

    $this->travel(1)->seconds();
    DominoRooms::act($bySeat[1], $game, 'next', $sheet['ply'])->assertOk()->assertJsonPath('status', 'accepted');
    $this->travel(1)->seconds();
    $at = RoomClock::nowMs();
    DominoRooms::act($bySeat[0], $game, 'next', $sheet['ply'])->assertOk()->assertJsonPath('status', 'accepted');
    $laid = DominoRooms::peek($bySeat[0], $game->room);

    expect([$laid['phase'], $laid['pile']['hand'], $laid['pile']['try'], $laid['pile']['until_ms'], $laid['sheet']])
        ->toBe(['deal', $sheet['hand']['number'] + 1, 0, $at + $game->deal_ms, null]);
});
