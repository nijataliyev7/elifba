<?php

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomAct;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Domain\Rooms\Support\RoomClock;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\DominoRooms;
use Tests\Support\Rooms;

/*
 * A domino game whose tiles are taken by hand, through the room's own
 * routes (docs/architecture.md §12 "Tiles taken face down", ADR 038
 * decisions 108–140; decision 131's row of `RoomDominoPickTest`): a start
 * writes `deal_ms`; four seats take at once; two taps on one place; the
 * takes that are `late`; the server's takes after a response, stored once;
 * R4's thrown pile, opened and taken again; a draw only by the seat to
 * move when it is to draw, every other one refused with one answer; the
 * reserve and a shut boneyard passing by themselves; the server's draw at
 * a flag; «Telefon 365»'s draws of one; an act once by its `event_id`;
 * and 28 takes in two seconds read after every signal, without a 429.
 *
 * A seat's places are chosen here knowing the layout (`DominoRooms::
 * truth()`, never sent anywhere), so a test can make the deal it needs —
 * as a seat's device never can.
 */

beforeEach(function (): void {
    DominoRooms::on();
    DominoRooms::$byHand = true;
    // The server's takes and plays wait on the test's clock, not the wall's.
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo('2026-12-06 10:00:00');
    [$this->resad, $this->aygun, $this->tural, $this->leyla, $this->kamal] = User::factory()->player()->count(5)->create()->all();
});

/**
 * Each seat's player's account, by seat.
 *
 * @param  list<User>  $accounts
 * @return array<int, User>
 */
function pickSeats(RoomGame $game, array $accounts): array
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
 * The domino part as `$account` reads it by the route — the read that may
 * hand the server's takes, draws and plays to `defer()`.
 *
 * @return array<string, mixed>
 */
function pickRead(User $account, Room $room, bool $screen = false): array
{
    return DominoRooms::state($account, $room, $screen)['domino'];
}

/**
 * A take of `$place` posted by `$account`'s device, naming the ply it last
 * saw — the game's now, unless given.
 *
 * @return TestResponse<Response>
 */
function pickTake(User $account, RoomGame $game, mixed $place, ?int $ply = null, ?string $eventId = null): TestResponse
{
    return test()->actingAs($account)->postJson(route('rooms.acts.store', $game->room), [
        'event_id' => $eventId ?? strtolower((string) Str::ulid()),
        'game_id' => $game->id,
        'kind' => 'take',
        'ply' => $ply ?? DominoRooms::peek($account, $game->room)['ply'],
        'path' => is_array($place) ? $place : [$place],
    ]);
}

/**
 * A draw of `$places` posted by `$account`'s device.
 *
 * @param  list<mixed>  $places
 * @return TestResponse<Response>
 */
function pickDraw(User $account, RoomGame $game, array $places, ?int $ply = null, ?string $eventId = null): TestResponse
{
    return test()->actingAs($account)->postJson(route('rooms.acts.store', $game->room), [
        'event_id' => $eventId ?? strtolower((string) Str::ulid()),
        'game_id' => $game->id,
        'kind' => 'draw',
        'ply' => $ply ?? DominoRooms::peek($account, $game->room)['ply'],
        'path' => $places,
    ]);
}

/** The pile being dealt, as the server knows it — its layout too —, for a test to choose places. */
function pickPile(RoomGame $game): DominoPile
{
    $truth = DominoRooms::truth($game);

    return $truth->dealing() ?? $truth->pile ?? throw new RuntimeException('No pile.');
}

/**
 * Every seat takes its seven through the route, seat `s` the places
 * `7s + 1` … `7s + 7` in turn, a tenth of a second apart — the deal the
 * server would have dealt (decision 109).
 *
 * @param  array<int, User>  $bySeat
 */
function pickDealAll(RoomGame $game, array $bySeat): void
{
    foreach (range(1, RoomTable::HAND) as $nth) {
        foreach ($bySeat as $seat => $account) {
            test()->travel(100)->milliseconds();
            pickTake($account, $game, $seat * RoomTable::HAND + $nth)->assertOk()->assertJsonPath('status', 'accepted');
        }
    }
}

/**
 * Plays on from a deal taken by `pickDealAll()` through the route, the
 * policy of `Domino::pickedTo()` — the first legal play, a draw of the
 * first free places —, a second after each turn began, until the game's
 * acts number `$count`: the state the seat to move then reads.
 *
 * @param  array<int, User>  $bySeat
 * @return array<string, mixed>
 */
function pickPlayTo(RoomGame $game, array $bySeat, int $count): array
{
    while (true) {
        $domino = DominoRooms::peek($bySeat[0], $game->room);

        if (RoomAct::query()->where('room_game_id', $game->id)->count() >= $count) {
            return pickRead($bySeat[(int) $domino['turn']], $game->room);
        }

        expect($domino['phase'])->toBe('play');
        $account = $bySeat[(int) $domino['turn']];
        $mine = DominoRooms::peek($account, $game->room)['mine'];
        test()->travelTo(RoomClock::at($domino['since_ms'] + 1_000));

        if ($mine['draw'] !== null) {
            $free = array_values(array_filter($domino['pile']['places'], static fn (array $place): bool => $place['by'] === null));
            pickDraw($account, $game, array_slice(array_column($free, 'place'), 0, $mine['draw']['take']))->assertOk()->assertJsonPath('status', 'accepted');
        } else {
            DominoRooms::play($account, $game)->assertOk()->assertJsonPath('status', 'accepted');
        }
    }
}

/**
 * The game's acts as stored.
 *
 * @return list<array{kind: string, ply: int, by: string|null, path: list<int|string>|null, at: int}>
 */
function pickRows(RoomGame $game): array
{
    return RoomAct::query()->where('room_game_id', $game->id)->orderBy('id')->get()
        ->map(static fn (RoomAct $act): array => ['kind' => $act->kind->value, 'ply' => $act->ply, 'by' => $act->room_player_id, 'path' => $act->path, 'at' => $act->acted_ms])->values()->all();
}

/** Whether a text names a tile anywhere. */
function pickNamesATile(string $text): bool
{
    return preg_match('/(?<![0-9])[0-6]-[0-6](?![0-9])/', $text) === 1;
}

it('starts every game taken by hand — deal_ms written, the pile laid face down at the start, its seal sent — and plays one started before Y14 dealt (ADR 038 decisions 113, 118, 120)', function (): void {
    $game = DominoRooms::start($this->resad, [$this->aygun, $this->tural, $this->leyla], RoomTable::Pairs);
    $state = DominoRooms::state($this->resad, $game->room);

    expect($game->deal_ms)->toBe(20_000)
        ->and($state['game']['deal_ms'])->toBe(20_000)
        ->and($state['domino']['phase'])->toBe('countdown')
        ->and($state['domino']['pile'])->toBeNull();

    $this->travelTo(RoomClock::at($game->started_ms));
    $domino = pickRead($this->aygun, $game->room);
    $pile = pickPile($game);

    expect($domino['phase'])->toBe('deal')
        ->and(array_diff_key($domino['pile'], ['places' => true]))->toBe([
            'hand' => 1, 'try' => 0, 'seal' => $pile->seal(), 'each' => 7, 'until_ms' => $game->started_ms + 20_000, 'thrown' => null, 'open' => null, 'draw' => null,
        ])
        ->and($domino['pile']['places'])->toBe(array_map(static fn (int $place): array => ['place' => $place, 'by' => null, 'stood_in' => false, 'tile' => null], range(1, 28)))
        ->and([$domino['turn'], $domino['since_ms'], $domino['flag_ms'], $domino['line'], $domino['boneyard']['tiles']])->toBe([null, null, null, [], 0])
        ->and($domino['hand']['opener'])->toBeNull()
        ->and([$domino['mine']['tiles'], $domino['mine']['legal'], $domino['mine']['draw']])->toBe([[], null, null])
        ->and(collect($domino['seats'])->pluck('tiles')->all())->toBe([0, 0, 0, 0]);

    // Every start is taken by hand (decision 120, from Y14); a game started before it, `deal_ms` null, is dealt by the server.
    DominoRooms::$byHand = false;
    $dealt = DominoRooms::start($this->kamal, [], RoomTable::Two, plays: true);

    expect($dealt->deal_ms)->toBeNull();

    $this->travelTo(RoomClock::at($dealt->started_ms));
    $read = DominoRooms::state($this->kamal, $dealt->room);

    expect($read['game']['deal_ms'])->toBeNull()
        ->and($read['domino']['phase'])->toBe('play')
        ->and($read['domino']['pile'])->toBeNull()
        ->and($read['domino']['mine']['tiles'])->toHaveCount(7);
});

it('takes four seats\' places at once, each named at the ply its device last saw, each stored at the game\'s ply (ADR 038 decisions 110, 111, 121)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun, $this->tural, $this->leyla], RoomTable::Pairs);
    $bySeat = pickSeats($game, [$this->resad, $this->aygun, $this->tural, $this->leyla]);
    $this->travelTo(RoomClock::at($game->started_ms));
    $seal = pickRead($this->resad, $game->room)['pile']['seal'];
    $layout = pickPile($game);

    // Every device read ply 0 and taps on without reading again.
    $tapped = [];

    foreach (range(1, 7) as $nth) {
        foreach ($bySeat as $seat => $account) {
            $place = 28 - ($nth - 1) * 4 - $seat;
            $tapped[$seat][] = $place;
            $this->travel(50)->milliseconds();
            pickTake($account, $game, $place, 0)->assertOk()->assertExactJson(['status' => 'accepted', 'revision' => $game->room->refresh()->revision]);
        }
    }

    $rows = pickRows($game);
    $state = DominoRooms::state($this->aygun, $game->room);
    $domino = $state['domino'];

    expect(array_column($rows, 'ply'))->toBe(range(0, 27))
        ->and(array_unique(array_column($rows, 'kind')))->toBe(['take'])
        ->and($rows[1]['by'])->toBe($game->room->rowOf($this->aygun)->id)
        ->and($rows[1]['path'])->toBe([27])
        ->and($domino['phase'])->toBe('play')
        ->and($domino['ply'])->toBe(28)
        ->and($domino['pile']['seal'])->toBe($seal)
        ->and($domino['pile']['open'])->toBeNull()
        ->and(array_column($domino['pile']['places'], 'tile'))->toBe(array_fill(0, 28, null))
        ->and(array_column($domino['pile']['places'], 'by'))->toBe(array_map(static fn (int $place): int => (28 - $place) % 4, range(1, 28)))
        // Aygün's seven, face up now, in the order its thumb took them.
        ->and($domino['mine']['tiles'])->toBe(array_map(static fn (int $place): string => $layout->tileAt($place)->name(), $tapped[1]))
        ->and($domino['since_ms'])->toBe(RoomClock::nowMs())
        ->and($domino['hand']['opener'])->toBeInt();
});

it('gives a place to the first take the server receives: a second tap on it, by another seat or the same thumb, is late with no words (ADR 038 decision 112)', function (): void {
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two);
    $this->travelTo(RoomClock::at($game->started_ms + 500));

    $first = pickTake($this->resad, $game, 5, 0)->assertOk();
    $other = pickTake($this->aygun, $game, 5, 0)->assertOk();
    $again = pickTake($this->resad, $game, 5, 1)->assertOk();

    expect($first->json())->toBe(['status' => 'accepted', 'revision' => $first->json('revision')])
        ->and($other->json())->toBe(['status' => 'late', 'revision' => $first->json('revision')])
        ->and($again->getContent())->toBe($other->getContent())
        ->and(pickRows($game))->toHaveCount(1)
        ->and(pickRead($this->aygun, $game->room)['pile']['places'][4])->toBe(['place' => 5, 'by' => 0, 'stood_in' => false, 'tile' => null]);
});

it('takes no eighth tile, nothing at or after the deal\'s flag, no ply ahead of the game, and refuses a path that is not one place (ADR 038 decisions 110, 113, 121)', function (): void {
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two);
    $flag = $game->started_ms + 20_000;
    $this->travelTo(RoomClock::at($game->started_ms + 100));

    foreach (range(1, 7) as $place) {
        pickTake($this->resad, $game, $place)->assertOk()->assertJsonPath('status', 'accepted');
    }

    pickTake($this->resad, $game, 8)->assertOk()->assertJsonPath('status', 'late');
    pickTake($this->aygun, $game, 9, 8)->assertOk()->assertJsonPath('status', 'late');

    // Refused by the act's rules, with the judge's one answer (decision 135).
    $answers = [];

    foreach (['two places' => [8, 9], 'none' => [], 'a tile' => ['6-6'], 'place 0' => [0], 'place 29' => [29], 'a string' => ['8'], 'a fraction' => [8.5]] as $what => $path) {
        $answers[] = $answer = pickTake($this->aygun, $game, $path);

        expect($answer->status())->toBe(422, $what);
    }

    expect(array_unique(array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), $answers)))->toBe([json_encode(['message' => __('rooms.domino.illegal'), 'errors' => ['path' => [__('rooms.domino.illegal')]]])]);

    $this->travelTo(RoomClock::at($flag - 1));
    pickTake($this->aygun, $game, 9)->assertOk()->assertJsonPath('status', 'accepted');
    $this->travelTo(RoomClock::at($flag));
    pickTake($this->aygun, $game, 10)->assertOk()->assertJsonPath('status', 'late');

    // The take just before the flag armed the server's: Aygün's six other places, taken for her at the flag.
    $rows = pickRows($game);

    expect(array_map(static fn (array $row): array => $row['path'], array_slice($rows, 0, 8)))->toBe([[1], [2], [3], [4], [5], [6], [7], [9]])
        ->and(array_slice($rows, 8))->toHaveCount(6)
        ->and(array_unique(array_map(static fn (array $row): string => $row['path'][1].' '.$row['at'].' '.($row['by'] ?? 'server'), array_slice($rows, 8))))->toBe(['1 '.$flag.' server']);
});

it('throws a deal R4 throws, opens its pile to everyone for half the pause, and lays the next try, a take for the thrown pile late (ADR 038 decisions 114, 118, 119, 140)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two);
    $this->travelTo(RoomClock::at($game->started_ms));
    $pile = pickPile($game);
    $doubles = array_values(array_filter(range(1, 28), static fn (int $place): bool => $pile->tileAt($place)->isDouble()));
    $others = array_values(array_diff(range(1, 28), $doubles));
    // Rəşad takes five doubles and two others; Aygün the next seven.
    $resad = [...array_slice($doubles, 0, 5), ...array_slice($others, 0, 2)];
    $aygun = array_slice(array_values(array_diff(range(1, 28), $resad)), 0, 7);

    foreach (range(0, 6) as $nth) {
        $this->travel(100)->milliseconds();
        pickTake($this->resad, $game, $resad[$nth])->assertOk()->assertJsonPath('status', 'accepted');
        $this->travel(100)->milliseconds();
        pickTake($this->aygun, $game, $aygun[$nth])->assertOk()->assertJsonPath('status', 'accepted');
    }

    $completed = RoomClock::nowMs();
    $thrown = pickRead($this->aygun, $game->room);
    $screen = pickRead($this->resad, $game->room, true);
    $text = $thrown['pile']['open']['salt'].' '.implode(' ', array_column($thrown['pile']['places'], 'tile'));

    expect($thrown['phase'])->toBe('deal')
        ->and($thrown['pile']['thrown']['why'])->toContain(['seat' => 0, 'doubles' => 5])
        ->and($thrown['pile']['thrown']['until_ms'])->toBe($completed + intdiv($game->reveal_ms, 2))
        ->and($thrown['pile']['until_ms'])->toBeNull()
        ->and(array_column($thrown['pile']['places'], 'tile'))->toBe(array_map(static fn (int $place): string => $pile->tileAt($place)->name(), range(1, 28)))
        // The seal sent at the laying is the SHA-256 of what the open pile shows.
        ->and(hash('sha256', $text))->toBe($pile->seal())
        ->and($thrown['pile']['seal'])->toBe($pile->seal())
        ->and($thrown['pile']['open']['salt'])->toBe($pile->saltHex())
        // Nobody holds or plays a tile of it.
        ->and([$thrown['mine']['tiles'], $thrown['line'], $thrown['turn']])->toBe([[], [], null])
        ->and(array_diff_key($screen, ['mine' => true]))->toBe(array_diff_key($thrown, ['mine' => true]));

    pickTake($this->aygun, $game, $others[10])->assertOk()->assertJsonPath('status', 'late');

    $this->travelTo(RoomClock::at($thrown['pile']['thrown']['until_ms']));
    $again = pickRead($this->resad, $game->room);

    expect($again['pile']['try'])->toBe(1)
        ->and($again['pile']['seal'])->not->toBe($pile->seal())
        ->and([$again['pile']['open'], $again['pile']['thrown']])->toBe([null, null])
        ->and($again['pile']['until_ms'])->toBe($thrown['pile']['thrown']['until_ms'] + 20_000)
        ->and(array_column($again['pile']['places'], 'by'))->toBe(array_fill(0, 28, null))
        ->and(array_column($again['pile']['places'], 'tile'))->toBe(array_fill(0, 28, null));

    // A tap its device sent for the thrown pile — at a ply before the next was laid — is late; the next is taken again.
    pickTake($this->resad, $game, 1, 13)->assertOk()->assertJsonPath('status', 'late');
    pickDealAll($game, [0 => $this->resad, 1 => $this->aygun]);

    expect(pickRead($this->resad, $game->room)['phase'])->toBe('play')
        ->and(pickRows($game))->toHaveCount(28);
});

it('takes for a computer\'s seat only once the players are done, after a response, all its places in one bunch stored once (ADR 038 decisions 113, 136)', function (): void {
    $room = Rooms::open($this->resad, mechanic: RoomMechanic::Domino101);
    $this->actingAs($this->resad)->postJson(route('rooms.games.store', $room))->assertSuccessful();
    $game = $room->games()->sole();
    $game->forceFill(['seed' => DominoRooms::SEED])->save();
    $think = Config::integer('elifba.rooms.domino.think_ms');

    expect($game->seats)->toBe([$room->rowOf($this->resad)->id, null])
        ->and($game->deal_ms)->toBe(20_000);

    $this->travelTo(RoomClock::at($game->started_ms));

    foreach (range(1, 6) as $place) {
        $this->travel(300)->milliseconds();
        pickTake($this->resad, $game, $place)->assertOk()->assertJsonPath('status', 'accepted');
        pickRead($this->resad, $room);
    }

    $this->travel($think + 500)->milliseconds();
    pickRead($this->resad, $room);

    // Rəşad still chooses: the computer waits for him.
    expect(collect(pickRows($game))->whereNull('by'))->toBeEmpty();

    $this->travel(300)->milliseconds();
    $done = RoomClock::nowMs();
    pickTake($this->resad, $game, 7)->assertOk()->assertJsonPath('status', 'accepted');
    pickRead($this->resad, $room);
    pickRead($this->resad, $room);
    $server = collect(pickRows($game))->whereNull('by')->where('kind', 'take')->values();

    expect($server)->toHaveCount(7)
        ->and($server->pluck('ply')->all())->toBe(range(7, 13))
        ->and($server->pluck('at')->unique()->all())->toBe([$done + $think])
        ->and($server->every(static fn (array $row): bool => count($row['path'] ?? []) === 2 && $row['path'][1] === 1 && is_int($row['path'][0]) && $row['path'][0] > 7))->toBeTrue()
        ->and(count(array_unique($server->pluck('path')->map(static fn (array $path): int => $path[0])->all())))->toBe(7);

    $domino = pickRead($this->resad, $room);

    // The deal stands — or, about once in a hundred game ids, the computer's random seven make R4 throw it,
    // and the thrown pile shows the same places (decision 114).
    expect($domino['phase'] === 'play' || ($domino['phase'] === 'deal' && $domino['pile']['thrown'] !== null))->toBeTrue()
        ->and(collect($domino['pile']['places'])->where('by', 1)->pluck('stood_in')->all())->toBe(array_fill(0, 7, true));
});

it('takes the places a present seat left at the deal\'s flag, after a read near it, and its own tap from the flag is late (ADR 038 decisions 113, 123)', function (): void {
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two);
    $flag = $game->started_ms + 20_000;
    $this->travelTo(RoomClock::at($game->started_ms + 100));

    foreach (range(1, 7) as $place) {
        pickTake($this->resad, $game, $place)->assertOk();
    }

    foreach (range(8, 10) as $place) {
        pickTake($this->aygun, $game, $place)->assertOk();
    }

    $this->travelTo(RoomClock::at($flag - 6_000));
    pickRead($this->resad, $game->room);

    expect(pickRows($game))->toHaveCount(10);

    $this->travelTo(RoomClock::at($flag - 4_000));
    pickRead($this->resad, $game->room);
    $server = collect(pickRows($game))->whereNull('by')->values();

    expect($server)->toHaveCount(4)
        ->and($server->pluck('at')->unique()->all())->toBe([$flag])
        ->and($server->pluck('ply')->all())->toBe([10, 11, 12, 13]);

    pickTake($this->aygun, $game, 20, 10)->assertOk()->assertJsonPath('status', 'late');
    pickRead($this->aygun, $game->room);
    $domino = pickRead($this->aygun, $game->room);

    expect(pickRows($game))->toHaveCount(14)
        ->and($domino['phase'])->toBe('play')
        ->and(collect($domino['pile']['places'])->where('stood_in', true)->pluck('by')->unique()->all())->toBe([1])
        ->and($domino['mine']['tiles'])->toHaveCount(7);
});

it('takes for a seat whose player left once the others are done, at a computer\'s pace (ADR 038 decisions 27, 113)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun, $this->tural, $this->leyla], RoomTable::Pairs);
    $bySeat = pickSeats($game, [$this->resad, $this->aygun, $this->tural, $this->leyla]);
    $this->travelTo(RoomClock::at($game->started_ms + 100));
    $this->actingAs($bySeat[3])->post(route('rooms.leave', $game->room))->assertRedirect();
    unset($bySeat[3]);
    pickDealAll($game, $bySeat);
    // The last take's moment: the server's takes followed its response, and the test's clock with them.
    $done = max(array_column(array_filter(pickRows($game), static fn (array $row): bool => $row['by'] !== null), 'at'));
    pickRead($this->resad, $game->room);
    $server = collect(pickRows($game))->whereNull('by')->values();

    expect($server)->toHaveCount(7)
        ->and($server->pluck('at')->unique()->all())->toBe([$done + Config::integer('elifba.rooms.domino.think_ms')])
        ->and($server->pluck('path')->map(static fn (array $path): int => $path[1])->unique()->all())->toBe([3])
        ->and(pickRead($this->resad, $game->room)['phase'])->toBe('play');
});

it('takes for an away seat at the next deal once the players are done, and counts it one turn more played for it (ADR 038 decisions 113, 138)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two);
    $think = Config::integer('elifba.rooms.domino.think_ms');
    $room = $game->room;
    $this->travelTo(RoomClock::at($game->started_ms + 100));

    // Aygün takes nothing and never acts: the server finishes her deal at the flag and plays her turns.
    for ($step = 0; $step < 400; $step++) {
        $domino = DominoRooms::peek($this->resad, $room);

        if ($domino['phase'] === 'deal' && $domino['pile']['hand'] === 2) {
            break;
        }

        if ($domino['phase'] === 'deal' && $domino['pile']['thrown'] !== null) {
            // R4 threw the deal the server finished: the next try is laid at its moment (decision 114).
            $this->travelTo(RoomClock::at($domino['pile']['thrown']['until_ms']));
            pickRead($this->resad, $room);

            continue;
        }

        if ($domino['phase'] === 'deal') {
            // Strictly seat 0: a free place's `by` is null, which a loose `where('by', 0)` counts too.
            $mine = collect($domino['pile']['places'])->whereStrict('by', 0)->count();

            if ($mine < 7) {
                $free = collect($domino['pile']['places'])->whereNull('by')->first();
                pickTake($this->resad, $game, $free['place'])->assertOk()->assertJsonPath('status', 'accepted');
            } else {
                $this->travelTo(RoomClock::at($domino['pile']['until_ms'] - 1_000));
                pickRead($this->resad, $room);
            }

            continue;
        }

        if ($domino['phase'] === 'sheet') {
            $this->travelTo(RoomClock::at($domino['sheet']['until_ms']));
            pickRead($this->resad, $room);

            continue;
        }

        expect($domino['phase'])->toBe('play');

        if ($domino['turn'] === 1) {
            $this->travelTo(RoomClock::at($domino['seats'][1]['standing'] === 'away' ? $domino['since_ms'] + $think : $domino['flag_ms'] - 1_000));
            pickRead($this->resad, $room);

            continue;
        }

        $this->travelTo(RoomClock::at($domino['since_ms'] + 1_000));
        $mine = DominoRooms::peek($this->resad, $room)['mine'];

        if ($mine['draw'] !== null) {
            pickDraw($this->resad, $game, array_slice(collect($domino['pile']['places'])->whereNull('by')->pluck('place')->all(), 0, $mine['draw']['take']))->assertOk()->assertJsonPath('status', 'accepted');
        } else {
            DominoRooms::play($this->resad, $game)->assertOk()->assertJsonPath('status', 'accepted');
        }
    }

    expect($domino['phase'])->toBe('deal')
        ->and($domino['seats'][1]['standing'])->toBe('away');

    $before = count(pickRows($game));

    foreach (range(1, 7) as $nth) {
        $this->travel(200)->milliseconds();
        pickTake($this->resad, $game, $nth)->assertOk()->assertJsonPath('status', 'accepted');
    }

    $done = pickRows($game)[$before + 6]['at'];
    pickRead($this->resad, $room);
    // Its seven takes; a play of its own may follow, when it opens hand 2.
    $server = array_slice(pickRows($game), $before + 7, 7);

    expect($server)->toHaveCount(7)
        ->and(array_unique(array_column($server, 'kind')))->toBe(['take'])
        ->and(array_unique(array_column($server, 'by')))->toBe([null])
        ->and(array_unique(array_column($server, 'at')))->toBe([$done + $think])
        ->and(array_unique(array_map(static fn (array $row): int => $row['path'][1], $server)))->toBe([1])
        ->and(pickRead($this->resad, $room)['seats'][1]['standing'])->toBe('away');
});

it('takes a draw only from the seat to move when it is to draw, of as many free places as the state says, with one refusal for every other (ADR 038 decisions 115, 117, 121)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two, seed: 1);
    $bySeat = [0 => $this->resad, 1 => $this->aygun];
    $this->travelTo(RoomClock::at($game->started_ms));
    pickDealAll($game, $bySeat);
    $domino = pickPlayTo($game, $bySeat, 29);
    $seat = (int) $domino['turn'];
    $mover = $bySeat[$seat];
    $other = $bySeat[1 - $seat];
    $free = collect($domino['pile']['places'])->whereNull('by')->pluck('place')->all();
    $taken = collect($domino['pile']['places'])->whereNotNull('by')->pluck('place')->all();
    $layout = pickPile($game);

    expect($domino['mine']['draw'])->toBe(['take' => 2])
        ->and($domino['mine']['legal'])->toBeNull()
        ->and($domino['pile']['draw'])->toBe(['seat' => $seat, 'take' => 2])
        ->and(pickRead($other, $game->room)['mine']['draw'])->toBeNull();

    $this->travelTo(RoomClock::at($domino['since_ms'] + 2_000));

    // Out of turn, at another ply: late.
    pickDraw($other, $game, array_slice($free, 0, 2))->assertOk()->assertJsonPath('status', 'late');
    pickDraw($mover, $game, array_slice($free, 0, 2), $domino['ply'] - 1)->assertOk()->assertJsonPath('status', 'late');

    // Everything else the judge would not take: one answer, byte for byte.
    $refusals = [
        pickDraw($mover, $game, [$free[0]]),
        pickDraw($mover, $game, [$free[0], $free[0]]),
        pickDraw($mover, $game, [$free[0], $taken[0]]),
        pickDraw($mover, $game, [$taken[0], $taken[1]]),
        DominoRooms::play($mover, $game, [$domino['mine']['tiles'][0], 'left']),
    ];

    foreach ($refusals as $refusal) {
        $refusal->assertUnprocessable()->assertJsonValidationErrors('path');
    }

    expect(array_unique(array_map(static fn (TestResponse $refusal): string => (string) $refusal->getContent(), $refusals)))->toHaveCount(1)
        ->and(pickNamesATile((string) $refusals[0]->getContent()))->toBeFalse();

    // A path that is no draw's form is refused by the act's rules — with the judge's one answer (decision 135).
    foreach ([[$free[0], $free[1], $free[2]], [], ['6-6'], [29], [(string) $free[0]]] as $path) {
        expect(pickDraw($mover, $game, $path)->assertUnprocessable()->getContent())->toBe($refusals[0]->getContent());
    }

    $eventId = strtolower((string) Str::ulid());
    $places = [$free[3], $free[1]];
    $at = RoomClock::nowMs();
    pickDraw($mover, $game, $places, eventId: $eventId)->assertOk()->assertJsonPath('status', 'accepted');
    pickDraw($mover, $game, $places, $domino['ply'], $eventId)->assertOk()->assertJsonPath('status', 'duplicate');
    $after = pickRead($mover, $game->room);
    $drawn = array_map(static fn (int $place): string => $layout->tileAt($place)->name(), $places);

    expect(array_slice($after['mine']['tiles'], -2))->toBe($drawn)
        ->and($after['mine']['drawn'])->toBe($drawn)
        ->and($after['ply'])->toBe($domino['ply'] + 1)
        ->and($after['boneyard']['tiles'])->toBe($domino['boneyard']['tiles'] - 2)
        ->and($after['pile']['places'][$free[3] - 1])->toBe(['place' => $free[3], 'by' => $seat, 'stood_in' => false, 'tile' => null])
        ->and($after['turn'] === $seat ? $after['since_ms'] : $at)->toBe($at)
        ->and(array_slice(pickRows($game), -1)[0])->toMatchArray(['kind' => 'draw', 'ply' => $domino['ply'], 'path' => $places]);
});

it('draws one place where only one is above the reserve, then passes by itself at the reserve (ADR 038 R12, decision 115)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun, $this->tural], RoomTable::Three, seed: 1);
    $bySeat = [0 => $this->resad, 1 => $this->aygun, 2 => $this->tural];
    $this->travelTo(RoomClock::at($game->started_ms));
    pickDealAll($game, $bySeat);
    $one = pickPlayTo($game, $bySeat, 24);

    expect($one['mine']['draw'])->toBe(['take' => 1])
        ->and($one['boneyard']['tiles'])->toBe(3);

    $free = collect($one['pile']['places'])->whereNull('by')->pluck('place')->all();
    $this->travelTo(RoomClock::at($one['since_ms'] + 1_000));
    pickDraw($bySeat[$one['turn']], $game, array_slice($free, 0, 2))->assertUnprocessable();
    pickDraw($bySeat[$one['turn']], $game, [$free[0]])->assertOk()->assertJsonPath('status', 'accepted');

    $passed = pickPlayTo($game, $bySeat, 41);

    expect($passed['boneyard']['tiles'])->toBe(2)
        ->and($passed['pile']['draw'])->toBeNull()
        ->and(collect($passed['last']['then'])->contains(static fn (array $then): bool => $then['passed'] && $then['drew'] === 0))->toBeTrue();
});

it('passes a seat without a play by itself at a shut boneyard, though places above the reserve lie face down (ADR 038 R13, decision 115)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two, seed: 803);
    $bySeat = [0 => $this->resad, 1 => $this->aygun];
    $this->travelTo(RoomClock::at($game->started_ms));
    pickDealAll($game, $bySeat);
    $domino = pickPlayTo($game, $bySeat, 39);

    expect($domino['boneyard']['closed'])->toBeTrue()
        ->and($domino['boneyard']['tiles'])->toBeGreaterThan(2)
        ->and($domino['pile']['draw'])->toBeNull()
        ->and(collect($domino['last']['then'])->contains(static fn (array $then): bool => $then['passed'] && $then['drew'] === 0))->toBeTrue()
        ->and(collect($domino['pile']['places'])->whereNull('by')->count())->toBe($domino['boneyard']['tiles']);
});

it('draws for a seat at its flag after a read near it, places from their numbers, a whole turn\'s time again after it (ADR 038 decisions 117, 136)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two, seed: 1);
    $bySeat = [0 => $this->resad, 1 => $this->aygun];
    $this->travelTo(RoomClock::at($game->started_ms));
    pickDealAll($game, $bySeat);
    $domino = pickPlayTo($game, $bySeat, 29);
    $seat = (int) $domino['turn'];
    $before = count(pickRows($game));

    $this->travelTo(RoomClock::at($domino['flag_ms'] - 4_000));
    pickRead($bySeat[1 - $seat], $game->room);
    $rows = array_slice(pickRows($game), $before);
    $after = pickRead($bySeat[$seat], $game->room);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['kind'])->toBe('draw')
        ->and($rows[0]['by'])->toBeNull()
        ->and($rows[0]['ply'])->toBe($domino['ply'])
        ->and($rows[0]['at'])->toBe($domino['flag_ms'])
        ->and($rows[0]['path'])->toHaveCount(2)
        ->and(array_diff($rows[0]['path'], collect($domino['pile']['places'])->whereNull('by')->pluck('place')->all()))->toBe([])
        ->and(collect($after['pile']['places'])->whereIn('place', $rows[0]['path'])->pluck('stood_in')->unique()->all())->toBe([true])
        ->and($after['mine']['drawn'])->toHaveCount(2);
});

it('draws one place at a time in «Telefon 365», each its own act (ADR 039 T16, decision 76)', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two, seed: 1, mechanic: RoomMechanic::Domino365);
    $bySeat = [0 => $this->resad, 1 => $this->aygun];
    $this->travelTo(RoomClock::at($game->started_ms));
    pickDealAll($game, $bySeat);
    $domino = pickPlayTo($game, $bySeat, 28);

    expect($domino['mine']['draw'])->toBe(['take' => 1])
        ->and($domino['mine']['legal'])->toBeNull();

    $free = collect($domino['pile']['places'])->whereNull('by')->pluck('place')->all();
    $mover = $bySeat[$domino['turn']];
    $this->travelTo(RoomClock::at($domino['since_ms'] + 1_000));

    pickDraw($mover, $game, array_slice($free, 0, 2))->assertUnprocessable()->assertJsonValidationErrors('path');
    pickDraw($mover, $game, [$free[0]])->assertOk()->assertJsonPath('status', 'accepted');

    $after = pickRead($mover, $game->room);

    expect($after['mine']['drawn'])->toHaveCount(1)
        ->and($after['ply'])->toBe($domino['ply'] + 1)
        ->and($after['pile']['draw'] === null || $after['pile']['draw'] === ['seat' => $domino['turn'], 'take' => 1])->toBeTrue();
});

it('stores a take once by its event_id: the same act again is a duplicate (ADR 038 decision 121)', function (): void {
    $game = DominoRooms::start($this->resad, [$this->aygun], RoomTable::Two);
    $this->travelTo(RoomClock::at($game->started_ms + 100));
    $eventId = strtolower((string) Str::ulid());

    pickTake($this->resad, $game, 3, 0, $eventId)->assertOk()->assertJsonPath('status', 'accepted');
    pickTake($this->resad, $game, 3, 0, $eventId)->assertOk()->assertJsonPath('status', 'duplicate');
    pickTake($this->resad, $game, 4, 1, $eventId)->assertOk()->assertJsonPath('status', 'duplicate');

    expect(pickRows($game))->toHaveCount(1);
});

it('takes 28 places from four accounts within two seconds, each reading after every signal, with no 429 (ADR 038 decision 123)', function (): void {
    $game = DominoRooms::start($this->resad, [$this->aygun, $this->tural, $this->leyla], RoomTable::Pairs);
    $bySeat = pickSeats($game, [$this->resad, $this->aygun, $this->tural, $this->leyla]);
    $this->travelTo(RoomClock::at($game->started_ms));
    $starts = RoomClock::nowMs();
    $answers = [];
    $seen = [];

    foreach ($bySeat as $seat => $account) {
        $seen[$seat] = pickRead($account, $game->room)['ply'];
    }

    foreach (range(1, 7) as $nth) {
        foreach ($bySeat as $seat => $account) {
            $this->travel(70)->milliseconds();
            $signals = count($this->reverb->sent);
            $answers[] = $receipt = pickTake($account, $game, $seat * 7 + $nth, $seen[$seat]);

            // Every page reads once for each signal its socket heard.
            foreach (range(1, count($this->reverb->sent) - $signals) as $signal) {
                foreach ($bySeat as $reader => $device) {
                    $answers[] = $read = test()->actingAs($device)->getJson(route('rooms.state', $game->room));
                    $seen[$reader] = $read->json('domino.ply') ?? $seen[$reader];
                }
            }

            $receipt->assertOk()->assertJsonPath('status', 'accepted');
        }
    }

    expect(RoomClock::nowMs() - $starts)->toBeLessThanOrEqual(2_000)
        ->and(array_filter($answers, static fn (TestResponse $answer): bool => $answer->status() === 429))->toBe([])
        ->and(pickRows($game))->toHaveCount(28)
        ->and(DominoRooms::state($this->resad, $game->room)['domino']['phase'])->toBe('play');
});
