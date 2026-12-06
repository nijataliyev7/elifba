<?php

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Data\RoomActData;
use App\Domain\Rooms\Data\RoomStateData;
use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Models\RoomPlayer;
use App\Domain\Rooms\Support\Domino\Domino101;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DominoRooms;

/*
 * The `v: 13` fixtures of a game taken by hand (ADR 038 decision 122; its
 * test in decision 131), built from rows as the domino fixtures are: the
 * same room and people, a game with `deal_ms`, its takes, plays and draws
 * made by a simple rule — each seat its seven in turn, seat `s` the places
 * `7s + 1` … `7s + 7`, the first legal play a second into each turn, a draw
 * of the first free places — and read through the room's route. Each is a
 * deal to a seat, a watcher and the screen; a seat done while others take;
 * a deal R4 threw, its pile open; the seat to move, to draw and after it;
 * a sheet with its pile open; a game the host stopped inside a deal; and
 * «Telefon 365»'s draw and sheet. RoomContractTest and contract.test.ts
 * read the same files; `ELIFBA_WRITE_PICK_FIXTURES=1` writes them anew.
 */

const PICK_ROOM = '01kaqrx1zd7w4n5v6b8c9defgh';
const PICK_GAME = '01kaqs0a1b2c3d4e5f6g7h8j9k';
const PICK_STARTED = 1_795_534_802_000;

/** @var array<string, string> each person's `room_players.id` */
const PICK_ROWS = [
    'resad' => '01kaqrx2ab3c4d5e6f7g8h9jkm',
    'aygun' => '01kaqrx3mn4p5q6r7s8t9vwxyz',
    'tural' => '01kaqrx4bc5d6e7f8g9h0jkmnp',
    'leyla' => '01kaqrx5cd6e7f8g9h0jkmnpqr',
    'kamal' => '01kaqrx6de7f8g9h0jkmnpqrst',
];

/**
 * Each fixture: its file, game, table, seed, who sits, who reads — a
 * person, the seat to move (`mover`), the seat that drew last (`drawer`) or
 * the screen —, how many acts or until which phase, and what else is true.
 *
 * @return array<string, array{file: string, mechanic: RoomMechanic, table: RoomTable, seed: int, seats: list<string>, viewer: string, screen?: bool, acts?: int, until?: RoomDominoPhase, order?: list<int>, thrown?: bool, ended?: bool}>
 */
function pickScenarios(): array
{
    $four = ['resad', 'aygun', 'tural', 'leyla'];
    $two = ['resad', 'aygun'];
    $hundred = ['mechanic' => RoomMechanic::Domino101];
    $telefon = ['mechanic' => RoomMechanic::Domino365];

    return [
        'deal' => ['file' => 'state.domino.pick.deal', ...$hundred, 'table' => RoomTable::Pairs, 'seed' => 1, 'seats' => $four, 'viewer' => 'aygun', 'acts' => 10],
        'deal.watch' => ['file' => 'state.domino.pick.deal.watch', ...$hundred, 'table' => RoomTable::Pairs, 'seed' => 1, 'seats' => $four, 'viewer' => 'kamal', 'acts' => 10],
        'deal.screen' => ['file' => 'state.domino.pick.deal.screen', ...$hundred, 'table' => RoomTable::Pairs, 'seed' => 1, 'seats' => $four, 'viewer' => 'resad', 'screen' => true, 'acts' => 10],
        // Aygün took her seven first; Rəşad has three.
        'deal.done' => ['file' => 'state.domino.pick.deal.done', ...$hundred, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 10, 'order' => [1, 1, 1, 1, 1, 1, 1, 0, 0, 0]],
        'thrown' => ['file' => 'state.domino.pick.thrown', ...$hundred, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 14, 'thrown' => true],
        'play' => ['file' => 'state.domino.pick.play', ...$hundred, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'mover', 'acts' => 16],
        'drawing' => ['file' => 'state.domino.pick.drawing', ...$hundred, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'mover', 'acts' => 29],
        'drawing.watch' => ['file' => 'state.domino.pick.drawing.watch', ...$hundred, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'kamal', 'acts' => 29],
        'drew' => ['file' => 'state.domino.pick.drew', ...$hundred, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'drawer', 'acts' => 30],
        'sheet' => ['file' => 'state.domino.pick.sheet', ...$hundred, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'aygun', 'until' => RoomDominoPhase::Sheet],
        'stopped' => ['file' => 'state.domino.pick.stopped', ...$hundred, 'table' => RoomTable::Pairs, 'seed' => 1, 'seats' => $four, 'viewer' => 'aygun', 'acts' => 10, 'ended' => true],
        '365.drawing' => ['file' => 'state.domino365.pick.drawing', ...$telefon, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'mover', 'acts' => 28],
        '365.sheet' => ['file' => 'state.domino365.pick.sheet', ...$telefon, 'table' => RoomTable::Two, 'seed' => 1, 'seats' => $two, 'viewer' => 'aygun', 'until' => RoomDominoPhase::Sheet],
    ];
}

/**
 * A scenario's game replayed at a moment, as the driver replays it.
 *
 * @param  list<DominoAct>  $acts
 */
function pickReplayed(array $scenario, array $acts, int $atMs): DominoGame
{
    $rules = $scenario['mechanic'] === RoomMechanic::Domino365 ? new Domino365 : new Domino101;
    $presence = array_fill(0, $scenario['table']->seats(), RoomSeatStanding::Playing);

    return DominoGame::replay($rules, $scenario['table'], DominoDeal::source($scenario['table'], $scenario['seed']), $presence, PICK_STARTED, 30_000, 10_000, 2, null, $acts, $atMs, 20_000, DominoPile::salts($scenario['seed']));
}

/**
 * A scenario's acts by the rule above, and the seat each was made by.
 *
 * @return array{acts: list<DominoAct>, seats: list<int>, last_ms: int}
 */
function pickScenarioScript(array $scenario): array
{
    $acts = [];
    $seats = [];
    $nowMs = PICK_STARTED;
    $count = $scenario['acts'] ?? 1_000;
    $tables = $scenario['table']->seats();

    while (count($acts) < $count) {
        $game = pickReplayed($scenario, $acts, $nowMs);

        if ($game->phase === RoomDominoPhase::Over || (isset($scenario['until']) && $game->phase === $scenario['until'])) {
            break;
        }

        $pile = $game->dealing();

        if ($pile !== null) {
            $nth = count($acts);
            $seat = $scenario['order'][$nth] ?? $nth % $tables;
            $place = $seat * RoomTable::HAND + $pile->held($seat) + 1;

            // R4's case: Rəşad reaches for five doubles, and every other take is of a tile that is none.
            if ($scenario['thrown'] ?? false) {
                $doubles = array_values(array_filter($pile->free(), static fn (int $free): bool => $pile->tileAt($free)->isDouble()));
                $others = array_values(array_diff($pile->free(), $doubles));
                $place = $seat === 0 && $pile->held(0) < 5 ? $doubles[0] : $others[0];
            }

            $nowMs += 100;
            $acts[] = DominoAct::take($game->ply, $place, $seat, $nowMs);
            $seats[] = $seat;

            continue;
        }

        $seat = (int) $game->turn();
        $nowMs = (int) $game->sinceMs() + 1_000;
        $drawing = $game->drawing();

        if ($drawing !== null) {
            $acts[] = DominoAct::draw($game->ply, array_slice(($game->pile ?? throw new RuntimeException('A pile.'))->free(), 0, $drawing['take']), $nowMs);
        } else {
            $play = $game->legal()[0];
            $acts[] = DominoAct::play($game->ply, $play['ends'] === [] ? [$play['tile']->name()] : [$play['tile']->name(), $play['ends'][0]], $nowMs);
        }

        $seats[] = $seat;
    }

    return ['acts' => $acts, 'seats' => $seats, 'last_ms' => $nowMs];
}

/**
 * The state of a scenario, read through the room's route as its viewer.
 *
 * @return array<string, mixed>
 */
function pickScenarioState(string $name, int $revision): array
{
    $scenario = pickScenarios()[$name];
    test()->travelTo(CarbonImmutable::createFromTimestampMs(PICK_STARTED - 600_000));

    $people = [
        'resad' => User::factory()->player()->create(['name' => 'Rəşad Quliyev']),
        'aygun' => User::factory()->player()->create(['name' => 'Aygün Məmmədova']),
        'tural' => User::factory()->player()->create(['name' => 'Tural Əliyev']),
        'leyla' => User::factory()->player()->create(['name' => 'Leyla Həsənova']),
        'kamal' => User::factory()->player()->create(['name' => 'Kamal Səfərov']),
    ];
    $present = array_values(array_unique([...$scenario['seats'], 'kamal']));
    $seats = array_map(static fn (string $person): string => PICK_ROWS[$person], $scenario['seats']);
    $room = Room::factory()->for($people['resad'], 'host')->create([
        'id' => PICK_ROOM, 'code' => '482913', 'revision' => $revision,
        'setup_mechanic' => $scenario['mechanic'], 'setup_difficulty' => 2, 'setup_rounds' => 10,
        'setup_table' => $scenario['table'], 'setup_seats' => $seats,
    ]);

    foreach (array_keys(PICK_ROWS) as $order => $person) {
        if (in_array($person, $present, true)) {
            RoomPlayer::factory()->for($room)->for($people[$person])->create(['id' => PICK_ROWS[$person], 'joined_at' => CarbonImmutable::now()->addMinutes($order)]);
        }
    }

    $game = RoomGame::factory()->for($room)->create([
        'id' => PICK_GAME, 'mechanic' => $scenario['mechanic'], 'difficulty' => 2, 'started_ms' => PICK_STARTED,
        'seed' => $scenario['seed'], 'reveal_ms' => 10_000, 'seats' => $seats, 'turn_ms' => 30_000, 'deal_ms' => 20_000,
    ]);
    $game->setDominoTable($scenario['table']);
    $game->save();
    $script = pickScenarioScript($scenario);

    foreach ($script['acts'] as $index => $act) {
        DB::table('room_acts')->insert([
            'event_id' => Str::lower((string) Str::ulid()), 'room_game_id' => PICK_GAME, 'room_player_id' => $seats[$script['seats'][$index]],
            'kind' => $act->kind, 'ply' => $act->ply, 'path' => json_encode($act->kind === DominoAct::PLAY ? $act->path : $act->places), 'acted_ms' => $act->actedMs,
        ]);
    }

    if ($scenario['ended'] ?? false) {
        $game->forceFill(['ended_ms' => $script['last_ms'] + 400])->save();
    }

    $readMs = $script['last_ms'] + 500;
    test()->travelTo(CarbonImmutable::createFromTimestampMs($readMs));
    $viewer = match ($scenario['viewer']) {
        'mover' => $scenario['seats'][(int) pickReplayed($scenario, $script['acts'], $readMs)->turn()],
        'drawer' => $scenario['seats'][$script['seats'][array_key_last(array_filter($script['acts'], static fn (DominoAct $act): bool => $act->kind === DominoAct::DRAW))]],
        default => $scenario['viewer'],
    };

    return test()->actingAs($people[$viewer])
        ->getJson(route('rooms.state', [$room, ...(($scenario['screen'] ?? false) ? ['for' => 'screen'] : [])]))
        ->assertOk()
        ->json();
}

beforeEach(function (): void {
    DominoRooms::on();
});

it('builds the fixtures of a game taken by hand from rows, and the DTOs round-trip them', function (string $name): void {
    $path = __DIR__.'/../../Fixtures/rooms/'.pickScenarios()[$name]['file'].'.json';

    $writes = getenv('ELIFBA_WRITE_PICK_FIXTURES') === '1';
    $fixture = $writes ? null : json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    $state = pickScenarioState($name, $fixture['revision'] ?? 7);

    if ($writes) {
        file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        $fixture = $state;
    }

    expect($state)->toBe($fixture)
        ->and(RoomStateData::fromArray($fixture)->toArray())->toBe($fixture);
})->with(array_keys(pickScenarios()));

it('takes a take and a draw as the device sends them', function (string $kind): void {
    $fixture = json_decode((string) file_get_contents(__DIR__."/../../Fixtures/rooms/act.{$kind}.json"), true, 64, JSON_THROW_ON_ERROR);

    expect(RoomActData::validate($fixture)->toArray())->toBe($fixture)
        ->and(RoomActData::fromArray($fixture)->toArray())->toBe($fixture);
})->with(['take', 'draw']);
