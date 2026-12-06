<?php

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Enums\RoomActKind;
use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomAct;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAccount;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\RoomClock;
use App\Domain\Rooms\Support\RoomPointsRule;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\DominoRooms;
use Tests\Support\Rooms;

/*
 * «Telefon 365» through the room's own routes (docs/architecture.md §12
 * "Telefon 365", ADR 039 decision 26's row of `RoomDomino365Test`): a room
 * chosen for it starts at each table; a play of one tile and a play of
 * several doubles are each one act, stored once; every play the judge
 * does not take — a barred tile, doubles out of the order of the ends, an
 * end not listed for its alikeness — gets «101»'s one answer, byte for
 * byte; a game to 365, a knockout, a double win's 6, a leaver, an away
 * seat and the server's play. Where a test needs a moment a game reaches
 * only after many plays, the game's acts up to it are written as rows by a
 * script (`DominoRooms::script()`), and the moment itself is played
 * through the route.
 */

/** A script (`DominoRooms::firstPlay()`) at `two` whose seat to move may lay two doubles after its first act, and has a tile barred after act 211. */
const TELEFON_SEED = 5;

/** A script at `pairs`, every seat at «Orta», whose 11th act scores 35 (T26). */
const TELEFON_KNOCKOUT = 214;

/** A script at `pairs`, side 0 at «Orta», whose game ends in a double win (T28). */
const TELEFON_DOUBLE = 24;

beforeEach(function (): void {
    DominoRooms::on();
    // A turn the server plays waits on the test's clock, not the wall's.
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo('2026-11-29 10:00:00');
    $this->resad = User::factory()->player()->create(['name' => 'Rəşad Quliyev']);
    $this->aygun = User::factory()->player()->create(['name' => 'Aygün Məmmədova']);
    $this->tural = User::factory()->player()->create(['name' => 'Tural Əliyev']);
    $this->leyla = User::factory()->player()->create(['name' => 'Leyla Həsənova']);
    $this->kamal = User::factory()->player()->create(['name' => 'Kamal Səfərov']);
});

/**
 * A game of «Telefon 365» started in a room of `$host` and `$players`.
 *
 * @param  list<User>  $players
 */
function telefonStart(User $host, array $players, RoomTable $table, int $seed = DominoRooms::SEED): RoomGame
{
    return DominoRooms::start($host, $players, $table, seed: $seed, mechanic: RoomMechanic::Domino365);
}

/**
 * A game started and its first `$count` scripted acts written as rows,
 * the clock at the moment after the last.
 *
 * @param  list<User>  $players
 * @param  list<int>  $greedy  the sides that play as «Orta»
 * @return array{game: RoomGame, script: array{acts: list<DominoAct>, movers: list<int>, last_ms: int, game: DominoGame<DominoAccount>}}
 */
function telefonScripted(User $host, array $players, RoomTable $table, int $seed, int $count, array $greedy = []): array
{
    $game = telefonStart($host, $players, $table, $seed);
    $rules = new Domino365;
    $script = DominoRooms::script($rules, $table, $seed, $count, $game->started_ms, $greedy === [] ? null : DominoRooms::greedy($rules, $greedy));
    DominoRooms::write($game, $script);
    test()->travelTo(RoomClock::at($script['last_ms'] + 500));

    return ['game' => $game->refresh(), 'script' => $script];
}

/** The account of the seat to move. */
function telefonMover(RoomGame $game, User $watcher, array $accounts): User
{
    $domino = DominoRooms::peek($watcher, $game->room);

    return $accounts[$domino['seats'][$domino['turn']]['player_id'] ?? throw new RuntimeException('The computer is to move.')];
}

/**
 * Each seat's player's account, by `room_players.id`.
 *
 * @param  list<User>  $accounts
 * @return array<string, User>
 */
function telefonAccounts(RoomGame $game, array $accounts): array
{
    $byId = [];

    foreach ($accounts as $account) {
        $row = $game->room->rowOf($account);

        if ($row !== null) {
            $byId[$row->id] = $account;
        }
    }

    return $byId;
}

/** The game's acts as stored: kind, ply, path and whether a device sent it. */
function telefonActs(RoomGame $game): array
{
    return RoomAct::query()->where('room_game_id', $game->id)->orderBy('id')->get()
        ->map(static fn (RoomAct $act): array => [$act->kind->value, $act->ply, $act->path, $act->room_player_id !== null])->all();
}

/**
 * A play posted by the route with a given event id.
 *
 * @param  list<string|null>  $path
 * @return TestResponse<Response>
 */
function telefonPost(User $account, RoomGame $game, array $path, int $ply, string $eventId): TestResponse
{
    return test()->actingAs($account)->postJson(route('rooms.acts.store', $game->room), [
        'event_id' => $eventId, 'game_id' => $game->id, 'kind' => 'play', 'ply' => $ply, 'path' => $path,
    ]);
}

/**
 * A tile of the seat to move at an end it fits that the judge does not list
 * for it — alike with an earlier end (ADR 039 decision 10) — and does not
 * bar; null when there is none.
 *
 * @return list<string>|null
 */
function telefonAlike(DominoHand $hand): ?array
{
    $barred = array_map(static fn (array $bar): string => "{$bar['tile']->name()} {$bar['end']}", $hand->barred());

    foreach ($hand->legal() as $play) {
        foreach ($hand->ends() as $end => $number) {
            if ($play['ends'] !== [] && ! in_array($end, $play['ends'], true) && $play['tile']->has($number) && ! in_array("{$play['tile']->name()} {$end}", $barred, true)) {
                return [$play['tile']->name(), $end];
            }
        }
    }

    return null;
}

/** «101»'s one answer to every play its judge does not take (ADR 038 decisions 7, 78). */
function telefonRefusal(): string
{
    return json_encode(['message' => __('rooms.domino.illegal'), 'errors' => ['path' => [__('rooms.domino.illegal')]]]) ?: '';
}

it('starts a room chosen for «Telefon 365» at each table, its seats the present players in the order they joined', function (RoomTable $table, int $players): void {
    $everyone = [$this->resad, $this->aygun, $this->tural, $this->leyla];
    $game = telefonStart($this->resad, array_slice($everyone, 1, $players - 1), $table);
    $state = DominoRooms::state($this->resad, $game->room);
    $domino = $state['domino'];

    expect([$game->mechanic, $game->difficulty, $game->dominoTable(), $game->turn_ms, $game->reveal_ms, $game->computer])
        ->toBe([RoomMechanic::Domino365, 2, $table, 30_000, 10_000, null])
        ->and($state['game'])->toMatchArray(['kind' => 'domino', 'mechanic' => 'domino_365', 'table' => $table->value, 'target' => 365, 'phase' => 'live'])
        ->and([$domino['phase'], $domino['phone'], $domino['arms'], $domino['sum'], $domino['bank']])->toBe(['countdown', null, ['up' => [], 'down' => []], 0, 0])
        ->and(array_column($domino['scored'], 'points'))->toBe(array_fill(0, $table->sides(), 0))
        ->and(array_column($domino['sides'], 'lined'))->toBe(array_fill(0, $table->sides(), false))
        ->and($domino['boneyard'])->toBe(['tiles' => 0, 'reserve' => 1, 'closed' => false])
        ->and($domino['mine'])->toMatchArray(['seat' => 0, 'legal' => null, 'together' => null, 'barred' => null]);

    // The first hand opens with `3-2`, or the lowest double, or `0-0`, or the lowest tile (T3).
    $this->travelTo(RoomClock::at($game->started_ms));
    $opened = DominoRooms::state($this->resad, $game->room)['domino'];

    expect($opened['phase'])->toBe('play')
        ->and($opened['hand']['why'])->toBeIn(['three_two', 'lowest_double', 'blank_double', 'lowest_tile'])
        ->and($opened['boneyard']['tiles'])->toBe($table->boneyard());
})->with([
    'two' => [RoomTable::Two, 2],
    'three' => [RoomTable::Three, 3],
    'four' => [RoomTable::Four, 4],
    'pairs' => [RoomTable::Pairs, 4],
]);

it('takes a play of one tile and a play of several doubles each as one act, stored once (ADR 039 T12, decision 9)', function (): void {
    $game = telefonStart($this->resad, [$this->aygun], RoomTable::Two, TELEFON_SEED);
    $accounts = telefonAccounts($game, [$this->resad, $this->aygun]);
    $this->travelTo(RoomClock::at($game->started_ms + 1_000));

    // The first tile, one item: stored once, a second sending a duplicate.
    $mover = telefonMover($game, $this->resad, $accounts);
    $first = DominoRooms::peek($mover, $game->room)['mine']['legal'][0]['tile'];
    $event = strtolower((string) Str::ulid());
    telefonPost($mover, $game, [$first], 0, $event)->assertOk()->assertJsonPath('status', 'accepted');
    telefonPost($mover, $game, [$first], 0, $event)->assertOk()->assertJsonPath('status', 'duplicate');

    expect(telefonActs($game))->toBe([['play', 0, [$first], true]]);

    // On to the play where the seat to move may lay two doubles.
    for ($step = 1; $step < 40; $step++) {
        $domino = DominoRooms::peek($this->resad, $game->room);
        $mover = $accounts[$domino['seats'][$domino['turn']]['player_id']];
        $mine = DominoRooms::peek($mover, $game->room)['mine'];

        if ($mine['together'] !== null) {
            break;
        }

        $this->travelTo(RoomClock::at($domino['since_ms'] + 1_000));
        DominoRooms::play($mover, $game)->assertOk()->assertJsonPath('status', 'accepted');
    }

    $ply = DominoRooms::peek($mover, $game->room)['ply'];
    $pairs = $mine['together'][0];
    $path = array_merge(...array_map(static fn (array $pair): array => [$pair['tile'], $pair['end']], $pairs));
    $event = strtolower((string) Str::ulid());
    telefonPost($mover, $game, $path, $ply, $event)->assertOk()->assertJsonPath('status', 'accepted');
    telefonPost($mover, $game, $path, $ply, $event)->assertOk()->assertJsonPath('status', 'duplicate');
    $after = DominoRooms::state($this->resad, $game->room)['domino'];

    expect(count($pairs))->toBeGreaterThanOrEqual(2)
        ->and(array_slice(telefonActs($game), -1))->toBe([['play', $ply, $path, true]])
        ->and(RoomAct::query()->where('room_game_id', $game->id)->count())->toBe($ply + 1)
        ->and($after['ply'])->toBe($ply + 1)
        ->and($after['last']['laid'])->toBe($pairs)
        ->and($after['last']['points'] % 5)->toBe(0)
        ->and($after['last']['points'])->toBeGreaterThan(0);
});

it('refuses every play the judge does not take with «101»\'s one answer, byte for byte, and stores none (ADR 039 decisions 9, 10, T13, T14)', function (): void {
    ['game' => $game] = telefonScripted($this->resad, [$this->aygun], RoomTable::Two, TELEFON_SEED, 1);
    $accounts = telefonAccounts($game, [$this->resad, $this->aygun]);
    $mover = telefonMover($game, $this->resad, $accounts);
    $domino = DominoRooms::peek($mover, $game->room);
    $mine = $domino['mine'];
    $pairs = $mine['together'][0] ?? throw new RuntimeException('Two doubles to lay together.');
    $single = collect($mine['legal'])->first(static fn (array $play): bool => $play['tile'][0] !== $play['tile'][2]);
    $refusals = [];

    $bad = [
        'doubles out of the order of the ends' => array_merge(...array_map(static fn (array $pair): array => [$pair['tile'], $pair['end']], array_reverse($pairs))),
        'one end twice' => [$pairs[0]['tile'], $pairs[0]['end'], $pairs[1]['tile'], $pairs[0]['end']],
        'a double with a tile that is none' => [$pairs[0]['tile'], $pairs[0]['end'], ...($single === null ? ['6-5', 'up'] : [$single['tile'], $single['ends'][0]])],
        'five doubles' => ['6-6', 'left', '5-5', 'right', '4-4', 'up', '3-3', 'down', '2-2', 'left'],
        'an arm of a line without a telephone' => [$mine['legal'][0]['tile'], $domino['phone'] === null ? 'up' : 'middle'],
    ];

    foreach ($bad as $why => $path) {
        $refusals[$why] = DominoRooms::play($mover, $game, $path)->assertUnprocessable()->getContent();
    }

    expect(array_values(array_unique($refusals)))->toBe([telefonRefusal()])
        ->and(RoomAct::query()->where('room_game_id', $game->id)->count())->toBe(1);

    // And the same answer from a game of «101» to a path only «Telefon 365» plays.
    $hundredOne = DominoRooms::start($this->kamal, [$this->resad], RoomTable::Two);
    $this->travelTo(RoomClock::at($hundredOne->started_ms + 1_000));
    $opener = collect([$this->kamal, $this->resad])->first(fn (User $account): bool => DominoRooms::peek($account, $hundredOne->room)['mine']['legal'] !== null);
    $tile = DominoRooms::peek($opener, $hundredOne->room)['mine']['legal'][0]['tile'];
    DominoRooms::play($opener, $hundredOne)->assertOk();
    $next = collect([$this->kamal, $this->resad])->first(fn (User $account): bool => $account->isNot($opener));
    $theirs = DominoRooms::peek($next, $hundredOne->room)['mine']['tiles'][0];

    expect(DominoRooms::play($next, $hundredOne, [$theirs, 'up'])->assertUnprocessable()->getContent())->toBe(telefonRefusal())
        ->and(DominoRooms::play($next, $hundredOne, [$theirs, 'left', $tile, 'right'])->assertUnprocessable()->getContent())->toBe(telefonRefusal());
});

it('refuses a barred tile at its end with the same one answer, and stores nothing (ADR 039 T13, T14, decision 30)', function (): void {
    ['game' => $game] = telefonScripted($this->resad, [$this->aygun], RoomTable::Two, TELEFON_SEED, 211);
    $holder = telefonMover($game, $this->resad, telefonAccounts($game, [$this->resad, $this->aygun]));
    $bar = DominoRooms::peek($holder, $game->room)['mine']['barred'][0] ?? throw new RuntimeException('A barred tile.');

    expect(DominoRooms::play($holder, $game, [$bar['tile'], $bar['end']])->assertUnprocessable()->getContent())->toBe(telefonRefusal())
        ->and(RoomAct::query()->where('room_game_id', $game->id)->count())->toBe(211);
});

it('refuses a tile at an end the judge does not list for its alikeness with the same one answer (ADR 039 decisions 10, 31)', function (): void {
    // An end not listed for its alikeness (decision 10): the first moment of the script where a seat's
    // tile fits an end that shows the number of an earlier one alike with it — both arms empty, or
    // two plain ends of one number — and is not barred there.
    $at = null;
    $plays = 0;
    DominoRooms::script(new Domino365, RoomTable::Two, TELEFON_SEED, 200, 0, static function (DominoHand $hand) use (&$at, &$plays): array {
        $at ??= telefonAlike($hand) === null ? null : $plays;
        $plays++;

        return DominoRooms::firstPlay($hand);
    });
    ['game' => $alike] = telefonScripted($this->resad, [$this->aygun], RoomTable::Two, TELEFON_SEED, $at ?? throw new RuntimeException('No alike end in the script.'));
    $seat = telefonMover($alike, $this->resad, telefonAccounts($alike, [$this->resad, $this->aygun]));
    $refused = DominoRooms::play($seat, $alike, telefonAlike(DominoRooms::truth($alike)->hand() ?? throw new RuntimeException('A hand.')) ?? [])->assertUnprocessable()->getContent();

    expect($refused)->toBe(telefonRefusal())
        ->and(RoomAct::query()->where('room_game_id', $alike->id)->count())->toBe($at);
});

it('plays a game to 365 through the room\'s own routes, the winning side earning 3 each, or 6 after a double win (ADR 039 T27, T28, decision 15)', function (): void {
    $game = telefonStart($this->resad, [$this->aygun], RoomTable::Two);
    $accounts = telefonAccounts($game, [$this->resad, $this->aygun]);

    $over = DominoRooms::playOut($game, $this->resad, $accounts);
    $state = DominoRooms::state($this->resad, $game->room);
    $winner = $over['result']['winner'];
    $double = collect($over['sides'])->where('side', '!=', $winner)->every(static fn (array $side): bool => $side['balance'] <= Domino365::DOUBLE);
    $points = $double ? RoomPointsRule::DRY_WIN : RoomPointsRule::MATCH_WIN;
    $won = collect($over['seats'])->where('side', $winner)->pluck('player_id')->all();

    expect([$over['result']['ending'], $over['result']['double']])->toBe(['target', $double])
        ->and($over['sides'][0])->toMatchArray(['side' => $winner, 'place' => 1])
        ->and($over['sides'][0]['balance'])->toBeGreaterThanOrEqual(Domino365::TARGET)
        ->and($over['sides'][1]['balance'])->toBeLessThan($over['sides'][0]['balance'])
        ->and($over['sheet']['ending'])->toBe('finished')
        ->and([$over['sheet']['next'], $over['sheet']['until_ms']])->toBe([null, null])
        ->and(collect($state['ranking'])->where('points', $points)->pluck('player_id')->all())->toBe($won)
        ->and(collect($state['ranking'])->sum('points'))->toBe($points * count($won))
        ->and($state['setup']['played'])->toBeTrue();

});

it('ends a game by a knockout at its play — no draw, no sheet — and gives its side the win (ADR 039 T26, decisions 15, 28)', function (): void {
    $players = [$this->aygun, $this->tural, $this->leyla];
    ['game' => $game] = telefonScripted($this->resad, $players, RoomTable::Pairs, TELEFON_KNOCKOUT, 10, [0, 1]);
    $accounts = telefonAccounts($game, [$this->resad, ...$players]);
    $whole = DominoRooms::script(new Domino365, RoomTable::Pairs, TELEFON_KNOCKOUT, 1_000, $game->started_ms, DominoRooms::greedy(new Domino365, [0, 1]));
    $knock = $whole['acts'][10] ?? throw new RuntimeException('The script\'s 11th act.');
    $mover = telefonMover($game, $this->resad, $accounts);

    expect($whole['acts'])->toHaveCount(11)
        ->and($whole['game']->knockout)->toBeTrue();

    $this->travelTo(RoomClock::at(DominoRooms::peek($this->resad, $game->room)['since_ms'] + 1_000));
    DominoRooms::play($mover, $game, $knock->path)->assertOk()->assertJsonPath('status', 'accepted');
    $state = DominoRooms::state($this->resad, $game->room);
    $domino = $state['domino'];
    $winner = $domino['result']['winner'];
    $points = $domino['result']['double'] ? RoomPointsRule::DRY_WIN : RoomPointsRule::MATCH_WIN;

    expect($state['game']['phase'])->toBe('over')
        ->and($domino['result']['ending'])->toBe('knockout')
        ->and($winner)->toBe($game->dominoTable()?->sideOf($domino['last']['seat']))
        ->and([$domino['sheet'], $domino['turn'], $domino['last']['points'], $domino['last']['then']])->toBe([null, null, Domino365::KNOCKOUT, []])
        ->and($domino['hand']['number'])->toBe(1)
        ->and(collect($state['ranking'])->where('points', $points)->pluck('player_id')->sort()->values()->all())
        ->toBe(collect($domino['seats'])->where('side', $winner)->pluck('player_id')->sort()->values()->all());
});

it('places a trailing side first when it wins Telefon 365 by knockout', function (): void {
    $players = [$this->aygun, $this->tural, $this->leyla];
    ['game' => $game] = telefonScripted($this->resad, $players, RoomTable::Pairs, 70, 87, [0]);
    $accounts = telefonAccounts($game, [$this->resad, ...$players]);
    $whole = DominoRooms::script(new Domino365, RoomTable::Pairs, 70, 1_000, $game->started_ms, DominoRooms::greedy(new Domino365, [0]));
    $knock = $whole['acts'][87] ?? throw new RuntimeException('The script\'s 88th act.');
    $mover = telefonMover($game, $this->resad, $accounts);

    $this->travelTo(RoomClock::at(DominoRooms::peek($this->resad, $game->room)['since_ms'] + 1_000));
    DominoRooms::play($mover, $game, $knock->path)->assertOk()->assertJsonPath('status', 'accepted');

    $state = DominoRooms::state($this->resad, $game->room);
    $domino = $state['domino'];
    $standing = collect($domino['result']['standing']);

    expect($state['game']['phase'])->toBe('over')
        ->and($domino['result']['ending'])->toBe('knockout')
        ->and($domino['result']['winner'])->toBe(1)
        ->and(collect($domino['sides'])->pluck('balance', 'side')->all())->toBe([0 => 240, 1 => 150])
        ->and($standing->where('side', 1)->pluck('place')->unique()->values()->all())->toBe([1])
        ->and($standing->where('side', 0)->pluck('place')->unique()->values()->all())->toBe([2]);
});

it('gives each player of the winning side 6 after a double win (ADR 039 T28, decision 15)', function (): void {
    $players = [$this->aygun, $this->tural, $this->leyla];
    $whole = DominoRooms::script(new Domino365, RoomTable::Pairs, TELEFON_DOUBLE, 2_000, 0, DominoRooms::greedy(new Domino365, [0]));
    ['game' => $game] = telefonScripted($this->resad, $players, RoomTable::Pairs, TELEFON_DOUBLE, count($whole['acts']) - 1, [0]);
    $accounts = telefonAccounts($game, [$this->resad, ...$players]);
    $last = end($whole['acts']) ?: throw new RuntimeException('A game has acts.');

    $this->travelTo(RoomClock::at(DominoRooms::peek($this->resad, $game->room)['since_ms'] + 1_000));
    DominoRooms::play(telefonMover($game, $this->resad, $accounts), $game, $last->path)->assertOk()->assertJsonPath('status', 'accepted');
    $state = DominoRooms::state($this->resad, $game->room);
    $domino = $state['domino'];
    $winner = $domino['result']['winner'];

    expect([$domino['result']['ending'], $domino['result']['double']])->toBe(['target', true])
        ->and(collect($domino['sides'])->where('side', '!=', $winner)->pluck('balance')->every(static fn (int $balance): bool => $balance <= Domino365::DOUBLE))->toBeTrue()
        ->and(collect($state['ranking'])->where('points', RoomPointsRule::DRY_WIN)->pluck('player_id')->sort()->values()->all())
        ->toBe(collect($domino['seats'])->where('side', $winner)->pluck('player_id')->sort()->values()->all())
        ->and(collect($state['ranking'])->sum('points'))->toBe(2 * RoomPointsRule::DRY_WIN);
});

it('plays for a seat whose player left, at a computer\'s pace and at «Orta», and lists the game in «Keçmiş oyunlar» (ADR 039 decision 16)', function (): void {
    $game = telefonStart($this->resad, [$this->aygun], RoomTable::Two);
    $aygun = $game->room->rowOf($this->aygun)->id;
    $aygunSeat = array_search($aygun, $game->seats, true);
    $this->travelTo(RoomClock::at($game->started_ms));
    $this->actingAs($this->aygun)->post(route('rooms.leave', $game->room))->assertRedirect();
    $stoodIn = 0;

    while ($stoodIn < 3) {
        $domino = DominoRooms::state($this->resad, $game->room)['domino'];

        if ($domino['phase'] === 'sheet') {
            $this->travelTo(RoomClock::at($domino['sheet']['until_ms']));

            continue;
        }

        if ($domino['turn'] === $aygunSeat) {
            expect($domino['seats'][$aygunSeat]['standing'])->toBe('left');
            $this->travelTo(RoomClock::at($domino['since_ms']));
            DominoRooms::state($this->resad, $game->room);
            $act = RoomAct::query()->where('room_game_id', $game->id)->orderByDesc('id')->firstOrFail();

            expect([$act->room_player_id, $act->acted_ms])->toBe([null, $domino['since_ms'] + Config::integer('elifba.rooms.domino.think_ms')]);
            $stoodIn++;
        } else {
            $this->travelTo(RoomClock::at($domino['since_ms'] + 1_000));
            DominoRooms::play($this->resad, $game)->assertOk()->assertJsonPath('status', 'accepted');
        }
    }

    $past = $this->actingAs($this->aygun)->get(route('rooms.past'))->assertOk()->viewData('page')['props']['past'];

    expect($past[0]['games'])->toBe([[
        'mechanic' => 'domino_365', 'difficulty' => 2, 'turn_ms' => 30_000, 'table' => 'two', 'computer' => null,
        'balances' => DominoRooms::truth($game)->ledger->balances(),
    ]]);
});

it('makes a seat away after two turns played for it at its flag, and takes it back at «Oyuna qayıt» (ADR 039 decision 16)', function (): void {
    $game = telefonStart($this->resad, [$this->aygun], RoomTable::Two);
    $aygunSeat = array_search($game->room->rowOf($this->aygun)->id, $game->seats, true);
    $this->travelTo(RoomClock::at($game->started_ms));
    $timedOut = 0;

    while ($timedOut < 2) {
        $domino = DominoRooms::state($this->resad, $game->room)['domino'];

        if ($domino['phase'] === 'sheet') {
            $this->travelTo(RoomClock::at($domino['sheet']['until_ms']));

            continue;
        }

        if ($domino['turn'] === $aygunSeat) {
            $this->travelTo(RoomClock::at($domino['flag_ms']));
            DominoRooms::state($this->resad, $game->room);
            $timedOut++;
        } else {
            $this->travelTo(RoomClock::at($domino['since_ms'] + 1_000));
            DominoRooms::play($this->resad, $game)->assertOk();
        }
    }

    $domino = DominoRooms::state($this->aygun, $game->room)['domino'];

    expect($domino['seats'][$aygunSeat]['standing'])->toBe('away')
        ->and($domino['mine']['away'])->toBeTrue();

    DominoRooms::act($this->aygun, $game, 'back')->assertOk()->assertJsonPath('status', 'accepted');

    expect(DominoRooms::state($this->aygun, $game->room)['domino']['seats'][$aygunSeat]['standing'])->toBe('playing');
});

it('plays a player\'s game against three computers at «Çətin», each of their plays one of the judge\'s, and earns the computers nothing (ADR 039 decisions 20, 44)', function (): void {
    $room = Rooms::open($this->resad, mechanic: RoomMechanic::Domino365);
    $this->actingAs($this->resad)->putJson(route('rooms.setup.update', $room), ['mechanic' => 'domino_365', 'difficulty' => 2, 'table' => 'pairs', 'computer' => 3])->assertNoContent();
    $this->actingAs($this->resad)->postJson(route('rooms.games.store', $room))->assertSuccessful();
    $game = $room->games()->sole();
    $game->forceFill(['seed' => DominoRooms::SEED])->save();
    // A game as one started before Y14, dealt by the server (ADR 038 decision 120).
    DominoRooms::dealtUnlessByHand($game);
    // A game as one started before Y14, dealt by the server (ADR 038 decision 120).
    DominoRooms::dealtUnlessByHand($game);

    expect([$game->seats, $game->computer])->toBe([[$room->rowOf($this->resad)->id, null, null, null], RoomComputerLevel::Hard]);

    // One hand: the player plays its turns, the computers theirs after each response.
    for ($step = 0; $step < 400; $step++) {
        $domino = DominoRooms::state($this->resad, $room)['domino'];

        if (in_array($domino['phase'], ['sheet', 'over'], true)) {
            break;
        }

        match (true) {
            $domino['phase'] === 'countdown' => $this->travelTo(RoomClock::at($domino['starts_ms'])),
            $domino['turn'] === 0 => [$this->travelTo(RoomClock::at($domino['since_ms'] + 1_000)), DominoRooms::play($this->resad, $game)->assertOk()],
            default => $this->travelTo(RoomClock::at($domino['since_ms'] + Config::integer('elifba.rooms.domino.think_ms'))),
        };
    }

    $acts = RoomAct::query()->where('room_game_id', $game->id)->orderBy('id')->get();
    $state = DominoRooms::state($this->resad, $room);

    // Every stored act was taken by the replay: as many plies as acts, the computers' without a player.
    expect($domino['phase'])->toBeIn(['sheet', 'over'])
        ->and($acts->every(static fn (RoomAct $act): bool => $act->kind === RoomActKind::Play))->toBeTrue()
        ->and($acts->whereNull('room_player_id')->count())->toBeGreaterThan(3)
        ->and($state['domino']['ply'])->toBe($acts->count())
        ->and(collect($state['domino']['seats'])->pluck('standing')->all())->toBe(['playing', 'computer', 'computer', 'computer']);
});

it('takes a taunt only at a player of another side, paid from the win, as «101» does (ADR 039 decision 16)', function (): void {
    $game = telefonStart($this->resad, [$this->aygun, $this->tural, $this->leyla], RoomTable::Pairs);
    $rows = array_map(fn (User $account): string => $game->room->rowOf($account)->id, [$this->resad, $this->aygun, $this->tural, $this->leyla]);
    $this->travelTo(RoomClock::at($game->started_ms));
    $throw = fn (User $account, string $target) => $this->actingAs($account)->postJson(route('rooms.taunts.store', $game->room), [
        'event_id' => strtolower((string) Str::ulid()), 'target_id' => $target, 'taunt' => 'turtle',
    ]);

    // Rəşad (seat 0) and Tural (seat 2) are partners; Aygün and Leyla the other side.
    $throw($this->resad, $rows[2])->assertUnprocessable()->assertJsonValidationErrors('target_id');
    $throw($this->resad, $rows[1])->assertOk()->assertJsonPath('status', 'accepted');

    expect(DominoRooms::state($this->resad, $game->room)['taunts']['balance'])->toBe(RoomPointsRule::MATCH_WIN - RoomPointsRule::TAUNT_COST);
});
