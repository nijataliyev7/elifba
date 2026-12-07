<?php

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Actions\CloseRoom;
use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Models\RoomPlayer;
use App\Domain\Rooms\Support\RoomList;
use App\Domain\Rooms\Support\RoomResults;
use App\Domain\Rooms\Support\RoomState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DominoRooms;

/*
 * A game dealt by the server replays as it did (ADR 038 decision 120, its
 * test of decision 131): whole games of «101» and «Telefon 365» started
 * the old way — no `deal_ms`, their rows as the commit before Y13 wrote
 * them (tests/Fixtures/rooms/dealt/*.json, recorded at that commit) — give
 * every viewer, after every act, the state that commit gave, but for `v`
 * and the keys a dealt game gains (`game.deal_ms`, `domino.pile`,
 * `domino.mine.draw`, all null); and the same final, points, «Keçmiş
 * oyunlar» and a closed room's results. A take and a draw sent to such a
 * game are `late`, and the oracles' fixtures are byte for byte as they were.
 */

const DEALT_ROOM = '01kaqrx1zd7w4n5v6b8c9defgh';
const DEALT_GAME = '01kaqs0a1b2c3d4e5f6g7h8j9k';
const DEALT_STARTED_MS = 1_795_534_802_000;

/** @var array<string, string> each person's `room_players.id` */
const DEALT_ROWS = [
    'resad' => '01kaqrx2ab3c4d5e6f7g8h9jkm',
    'aygun' => '01kaqrx3mn4p5q6r7s8t9vwxyz',
    'tural' => '01kaqrx4bc5d6e7f8g9h0jkmnp',
    'leyla' => '01kaqrx5cd6e7f8g9h0jkmnpqr',
    'kamal' => '01kaqrx6de7f8g9h0jkmnpqrst',
];

/**
 * Each recorded game: its mechanic, table, seed, who sits, the seats the
 * server played for, the sides at «Orta», how many acts, and whether the
 * host ended it.
 *
 * @return array<string, array{mechanic: RoomMechanic, table: RoomTable, seed: int, seats: list<string|null>, acts: int, stood_in?: list<int>, greedy?: list<int>, ended?: bool}>
 */
function dealtScenarios(): array
{
    $four = ['resad', 'aygun', 'tural', 'leyla'];

    return [
        // «101» at `two` to its dry win: draws, passes, five hands.
        'h101-two' => ['mechanic' => RoomMechanic::Domino101, 'table' => RoomTable::Two, 'seed' => DominoRooms::DRY['two'], 'seats' => ['resad', 'aygun'], 'acts' => 1_000],
        // «101» at `three` with the computer's seat, to its end.
        'h101-three' => ['mechanic' => RoomMechanic::Domino101, 'table' => RoomTable::Three, 'seed' => DominoRooms::DRY['three'], 'seats' => ['resad', 'aygun', null], 'acts' => 1_000, 'stood_in' => [2]],
        // «101» at `two`, a present player's seat played for by the server until it is away.
        'h101-away' => ['mechanic' => RoomMechanic::Domino101, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => ['resad', 'aygun'], 'acts' => 30, 'stood_in' => [1]],
        // «101» at `pairs`, ended by the host inside a hand.
        'h101-stopped' => ['mechanic' => RoomMechanic::Domino101, 'table' => RoomTable::Pairs, 'seed' => 1, 'seats' => $four, 'acts' => 5, 'ended' => true],
        // «Telefon 365» at `pairs`, a double win, side 0 at «Orta».
        'h365-pairs' => ['mechanic' => RoomMechanic::Domino365, 'table' => RoomTable::Pairs, 'seed' => 24, 'seats' => $four, 'acts' => 1_000, 'greedy' => [0]],
        // «Telefon 365» at `pairs`, a knockout inside the first hand.
        'h365-knockout' => ['mechanic' => RoomMechanic::Domino365, 'table' => RoomTable::Pairs, 'seed' => 214, 'seats' => $four, 'acts' => 1_000, 'greedy' => [0, 1]],
    ];
}

/**
 * A state as the commit before Y13 drew it: `v: 12`, without the keys a
 * dealt game gains in `v: 13`, each null for it (ADR 038 decision 122),
 * and without its sheet's `go_on` of `v: 14` (decision 148), which says
 * «Növbəti əl» — said by nobody in these recordings, so a pause lasts as
 * it always did.
 *
 * @param  array<string, mixed>  $state
 * @return array<string, mixed>
 */
function dealtAsBefore(array $state): array
{
    expect($state['game']['deal_ms'] ?? null)->toBeNull()
        ->and($state['domino']['pile'] ?? null)->toBeNull()
        ->and($state['domino']['mine']['draw'] ?? null)->toBeNull();

    $state['v'] = 12;
    unset($state['game']['deal_ms'], $state['domino']['pile']);

    if (is_array($state['domino']['mine'] ?? null)) {
        unset($state['domino']['mine']['draw']);
    }

    if (is_array($state['domino']['sheet'] ?? null)) {
        expect($state['domino']['sheet']['go_on'] === null ? [] : $state['domino']['sheet']['go_on']['by'])->toBe([]);
        unset($state['domino']['sheet']['go_on']);
    }

    return $state;
}

function dealtHash(array $state): string
{
    return hash('sha256', json_encode(dealtAsBefore($state), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/**
 * The room, its players and its game as rows, the game's acts from the
 * recording; and the accounts by name.
 *
 * @param  array<string, mixed>  $recorded
 * @return array{room: Room, people: array<string, User>, game: RoomGame}
 */
function dealtRows(array $recorded): array
{
    $scenario = dealtScenarios()[$recorded['name']];
    test()->travelTo(CarbonImmutable::createFromTimestampMs(DEALT_STARTED_MS - 600_000));

    $people = [
        'resad' => User::factory()->player()->create(['name' => 'Rəşad Quliyev']),
        'aygun' => User::factory()->player()->create(['name' => 'Aygün Məmmədova']),
        'tural' => User::factory()->player()->create(['name' => 'Tural Əliyev']),
        'leyla' => User::factory()->player()->create(['name' => 'Leyla Həsənova']),
        'kamal' => User::factory()->player()->create(['name' => 'Kamal Səfərov']),
    ];
    $present = array_values(array_unique([...array_filter($scenario['seats']), 'kamal']));
    $seats = array_map(static fn (?string $person): ?string => $person === null ? null : DEALT_ROWS[$person], $scenario['seats']);
    $room = Room::factory()->for($people['resad'], 'host')->create([
        'id' => DEALT_ROOM, 'code' => '482913', 'revision' => 1,
        'setup_mechanic' => $scenario['mechanic'], 'setup_difficulty' => 2, 'setup_rounds' => 10,
        'setup_table' => $scenario['table'], 'setup_seats' => $seats,
    ]);

    foreach (array_keys(DEALT_ROWS) as $order => $person) {
        if (in_array($person, $present, true)) {
            RoomPlayer::factory()->for($room)->for($people[$person])->create(['id' => DEALT_ROWS[$person], 'joined_at' => CarbonImmutable::now()->addMinutes($order)]);
        }
    }

    $game = RoomGame::factory()->for($room)->create([
        'id' => DEALT_GAME, 'mechanic' => $scenario['mechanic'], 'difficulty' => 2, 'started_ms' => DEALT_STARTED_MS,
        'seed' => $scenario['seed'], 'reveal_ms' => 10_000, 'seats' => $seats, 'turn_ms' => 30_000,
        'computer' => in_array(null, $seats, true) ? RoomComputerLevel::Medium : null,
    ]);
    $game->setDominoTable($scenario['table']);
    $game->save();

    foreach ($recorded['acts'] as $index => $act) {
        DB::table('room_acts')->insert([
            'event_id' => $act['event_id'], 'room_game_id' => DEALT_GAME, 'room_player_id' => $act['player'],
            'kind' => $act['kind'], 'ply' => $act['ply'], 'path' => json_encode($act['path']), 'acted_ms' => $act['acted_ms'],
        ]);
    }

    if ($recorded['ended_ms'] !== null) {
        $game->forceFill(['ended_ms' => $recorded['ended_ms']])->save();
    }

    return ['room' => $room, 'people' => $people, 'game' => $game->refresh()];
}

/**
 * Who reads the game: each seat's player, the watcher and the screen.
 *
 * @return list<array{0: string, 1: bool}>
 */
function dealtViewers(array $scenario): array
{
    return [...array_map(static fn (string $person): array => [$person, false], array_values(array_filter($scenario['seats']))), ['kamal', false], ['resad', true]];
}

/**
 * What a recorded game shows: every viewer's state a moment after every
 * act (a hash of it as it was, `dealtAsBefore()`), every viewer's whole
 * state at the end, the room closed — its results — and each person's
 * «Keçmiş oyunlar».
 *
 * @param  array<string, mixed>  $recorded
 * @return array{reads: list<array{at_ms: int, viewer: string, screen: bool, sha256: string}>, final: array<string, mixed>, results: list<mixed>, past: array<string, mixed>}
 */
function dealtShown(array $recorded): array
{
    $scenario = dealtScenarios()[$recorded['name']];
    ['room' => $room, 'people' => $people] = dealtRows($recorded);
    $moments = [DEALT_STARTED_MS - 1_000, ...array_map(static fn (array $act): int => $act['acted_ms'] + 1, $recorded['acts'])];
    $reads = [];

    foreach ($moments as $atMs) {
        test()->travelTo(CarbonImmutable::createFromTimestampMs($atMs));

        foreach (dealtViewers($scenario) as [$person, $screen]) {
            $reads[] = ['at_ms' => $atMs, 'viewer' => $person, 'screen' => $screen, 'sha256' => dealtHash(RoomState::for($room->refresh(), $people[$person], $screen)->toArray())];
        }
    }

    $lastMs = max($recorded['ended_ms'] ?? 0, $moments[count($moments) - 1]) + 15_000;
    test()->travelTo(CarbonImmutable::createFromTimestampMs($lastMs));
    $final = [];

    foreach (dealtViewers($scenario) as [$person, $screen]) {
        $final[$person.($screen ? ':screen' : '')] = dealtAsBefore(RoomState::for($room->refresh(), $people[$person], $screen)->toArray());
    }

    app(CloseRoom::class)->handle($room->refresh());
    test()->travelTo(CarbonImmutable::createFromTimestampMs($lastMs + 60_000));
    $past = [];

    foreach (array_keys($people) as $person) {
        $past[$person] = RoomList::past($people[$person], 'az');
    }

    return ['reads' => $reads, 'final' => $final, 'results' => RoomResults::games($room->refresh(), $lastMs + 60_000), 'past' => $past];
}

beforeEach(function (): void {
    DominoRooms::on();
});

it('replays a dealt game as the commit before Y13 did', function (string $name): void {
    $recorded = json_decode((string) file_get_contents(__DIR__."/../../Fixtures/rooms/dealt/{$name}.json"), true, 512, JSON_THROW_ON_ERROR);

    $shown = dealtShown($recorded);

    expect($shown['reads'])->toBe($recorded['reads'])
        ->and($shown['final'])->toBe($recorded['final'])
        ->and($shown['results'])->toBe($recorded['results'])
        ->and($shown['past'])->toBe($recorded['past']);
})->with(array_keys(dealtScenarios()));

it('passes over a take and a draw sent to a dealt game: late, nothing stored (ADR 038 decision 120)', function (): void {
    $recorded = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/rooms/dealt/h101-two.json'), true, 512, JSON_THROW_ON_ERROR);
    ['room' => $room, 'people' => $people, 'game' => $game] = dealtRows(['acts' => array_slice($recorded['acts'], 0, 3), 'ended_ms' => null, 'name' => 'h101-two']);
    test()->travelTo(CarbonImmutable::createFromTimestampMs($recorded['acts'][2]['acted_ms'] + 500));
    $domino = DominoRooms::peek($people['resad'], $room);
    $mover = $people[$domino['seats'][$domino['turn']]['player_id'] === DEALT_ROWS['resad'] ? 'resad' : 'aygun'];
    $post = static fn (string $kind, array $path): array => test()->actingAs($mover)->postJson(route('rooms.acts.store', $room), [
        'event_id' => strtolower((string) Str::ulid()), 'game_id' => $game->id, 'kind' => $kind, 'ply' => $domino['ply'], 'path' => $path,
    ])->assertOk()->json();

    expect($post('take', [5]))->toBe(['status' => 'late', 'revision' => $room->refresh()->revision])
        ->and($post('draw', [5, 6]))->toBe(['status' => 'late', 'revision' => $room->refresh()->revision])
        ->and($post('draw', [5]))->toBe(['status' => 'late', 'revision' => $room->refresh()->revision])
        ->and(DB::table('room_acts')->where('room_game_id', $game->id)->count())->toBe(3)
        ->and(DominoRooms::peek($people['resad'], $room))->toBe($domino);
});

it('keeps the oracles\' fixtures byte for byte as they were before Y13 (ADR 038 decision 116)', function (): void {
    $before = [
        'domino/cases.json' => 'cc8d82705767e5cb861b1bdd318f1778770a39bceef1f8284479c1629c79a42d',
        'domino/games.json' => '2d6e2770de2e6f968412f5fcc2d1909adcc7d0b79c2eb5acad31b08a8c7140fd',
        'domino/hands.json' => 'ae6c5959d6515401ad8000066e1a8097b18623dada3a038d35e9ac28e0920a8d',
        'domino/ledger.json' => 'e55b4346a04ac86087d0ac1669b0b3f946e13f020e8d2c9112ec7749b3c6fd32',
        'domino/study.json' => '5c292641b876d24fa8545eb1b0991ce07739b97120a84e369dfdb221db751c44',
        'domino365/account.json' => '38be69f21649f31d510269d2d428e9da142a8d666828687fdf7deb6b30a238ee',
        'domino365/cases.json' => 'b8a312c7b4530464446e48b60a0f565ab86b0207a19152b031bdb95ba1d5275a',
        'domino365/games.json' => '850cebabd6ab18c629198d3a570db7ae545339a37ab31609f4ed070a13be8011',
        'domino365/hands.json' => '21a06f090ca5a90b6f5cb4d6c1c307a65ddb731b1c37db9a1fed555c5e2ef181',
        'domino365/study.json' => '50f7b10e74ac33ef1e82a761123d4c6b269f753131966a013e1efcbab9037221',
    ];
    $now = [];

    foreach ([...glob(__DIR__.'/../../Fixtures/rooms/domino/*') ?: [], ...glob(__DIR__.'/../../Fixtures/rooms/domino365/*') ?: []] as $path) {
        $now[basename(dirname($path)).'/'.basename($path)] = hash_file('sha256', $path);
    }

    ksort($now);

    expect($now)->toBe($before);
});
