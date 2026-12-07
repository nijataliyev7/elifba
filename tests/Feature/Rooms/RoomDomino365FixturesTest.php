<?php

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Data\RoomStateData;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Models\RoomPlayer;
use App\Domain\Rooms\Models\RoomTaunt;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAccount;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\Support\DominoRooms;

/*
 * The fixtures of «Telefon 365» in tests/Fixtures/rooms (ADR 039 decisions
 * 18 and 45), built from rows as «101»'s are: Rəşad hosts and sits, Aygün,
 * Tural and Leyla sit, Kamal watches; each fixture is what one of them —
 * or the screen — reads at one moment of one scripted game. A script's
 * seat to move plays its first play of several doubles, else its first
 * tile at its first end, a second into its turn — or, where a scenario
 * says so, some sides play as «Orta». RoomContractTest and contract.test.ts
 * read the same files.
 */

const TELEFON_ROOM = '01kaqrx1zd7w4n5v6b8c9defgh';
const TELEFON_GAME = '01kaqs0a1b2c3d4e5f6g7h8j9k';
const TELEFON_STARTED_MS = 1_795_534_802_000;

/** @var array<string, string> each person's `room_players.id` */
const TELEFON_ROWS = [
    'resad' => '01kaqrx2ab3c4d5e6f7g8h9jkm',
    'aygun' => '01kaqrx3mn4p5q6r7s8t9vwxyz',
    'tural' => '01kaqrx4bc5d6e7f8g9h0jkmnp',
    'leyla' => '01kaqrx5cd6e7f8g9h0jkmnpqr',
    'kamal' => '01kaqrx6de7f8g9h0jkmnpqrst',
];

/**
 * Each fixture: its table, the seed, who sits, who reads (a person, the
 * seat to move, or the screen), how many acts were made, the sides that
 * play as «Orta», and what else is true. The comment says what it shows.
 *
 * @return array<string, array{table: RoomTable, seed: int, seats: list<string|null>, viewer: string, screen?: bool, acts: int, greedy?: list<int>, after_ms?: int, ended?: bool, taunt?: bool, started?: bool, watcher?: bool}>
 */
function telefonScenarios(): array
{
    $two = ['resad', 'aygun'];
    $four = ['resad', 'aygun', 'tural', 'leyla'];

    return [
        // The choice, the computer in a seat, nothing started.
        'chosen' => ['table' => RoomTable::Pairs, 'seed' => 1, 'seats' => ['resad', 'aygun', 'tural', null], 'viewer' => 'aygun', 'acts' => 0, 'started' => false, 'watcher' => false],
        'countdown' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 0, 'after_ms' => -1_500],
        // The seat to move may lay two doubles in one play (T12).
        'play' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'mover', 'acts' => 1],
        // The latest play laid two doubles, and scored.
        'doubles' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 2],
        // A telephone with one arm, to a watcher and to the screen.
        'watch' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'kamal', 'acts' => 11],
        'screen' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'resad', 'screen' => true, 'acts' => 11],
        'sheet.finished' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 12],
        // A side at the 300 line, and a sheet whose bonus the line cut (`capped`).
        'sheet.capped' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 180],
        // A tile the seat to move holds fits an end and may not go there (T14).
        'barred' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'mover', 'acts' => 211],
        // A tied hand: its pips to the pot («seka», T22).
        'sheet.tied' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 259],
        'over' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 1_000, 'taunt' => true],
        // A double win (T28) at pairs, side 0 at «Orta».
        'double' => ['table' => RoomTable::Pairs, 'seed' => 24, 'seats' => $four, 'viewer' => 'aygun', 'acts' => 1_000, 'greedy' => [0]],
        // A play of exactly 35 ends the game inside its first hand (T26), every seat at «Orta»: no sheet.
        'knockout' => ['table' => RoomTable::Pairs, 'seed' => 214, 'seats' => $four, 'viewer' => 'tural', 'acts' => 1_000, 'greedy' => [0, 1]],
        'stopped' => ['table' => RoomTable::Two, 'seed' => 5, 'seats' => $two, 'viewer' => 'aygun', 'acts' => 8, 'ended' => true],
    ];
}

/**
 * A scenario's script.
 *
 * @param  array{table: RoomTable, seed: int, acts: int, greedy?: list<int>}  $scenario
 * @return array{acts: list<DominoAct>, movers: list<int>, last_ms: int, game: DominoGame<DominoAccount>}
 */
function telefonScript(array $scenario): array
{
    $rules = new Domino365;

    return DominoRooms::script($rules, $scenario['table'], $scenario['seed'], $scenario['acts'], TELEFON_STARTED_MS, isset($scenario['greedy']) ? DominoRooms::greedy($rules, $scenario['greedy']) : null);
}

/**
 * The state of a scenario, read through the room's route as its viewer.
 *
 * @return array<string, mixed>
 */
function telefonScenarioState(string $name, int $revision): array
{
    $scenario = telefonScenarios()[$name];
    test()->travelTo(CarbonImmutable::createFromTimestampMs(TELEFON_STARTED_MS - 600_000));

    $people = [
        'resad' => User::factory()->player()->create(['name' => 'Rəşad Quliyev']),
        'aygun' => User::factory()->player()->create(['name' => 'Aygün Məmmədova']),
        'tural' => User::factory()->player()->create(['name' => 'Tural Əliyev']),
        'leyla' => User::factory()->player()->create(['name' => 'Leyla Həsənova']),
        'kamal' => User::factory()->player()->create(['name' => 'Kamal Səfərov']),
    ];
    $present = array_values(array_unique([...array_filter($scenario['seats']), ...(($scenario['watcher'] ?? true) ? ['kamal'] : [])]));
    $room = Room::factory()->for($people['resad'], 'host')->create([
        'id' => TELEFON_ROOM, 'code' => '482913', 'revision' => $revision,
        'setup_mechanic' => RoomMechanic::Domino365, 'setup_difficulty' => 2, 'setup_rounds' => 10,
        'setup_table' => $scenario['table'], 'setup_seats' => array_map(static fn (?string $person): ?string => $person === null ? null : TELEFON_ROWS[$person], $scenario['seats']),
    ]);

    foreach (array_keys(TELEFON_ROWS) as $order => $person) {
        if (in_array($person, $present, true)) {
            RoomPlayer::factory()->for($room)->for($people[$person])->create(['id' => TELEFON_ROWS[$person], 'joined_at' => CarbonImmutable::now()->addMinutes($order)]);
        }
    }

    $script = ['acts' => [], 'movers' => [], 'last_ms' => TELEFON_STARTED_MS];
    $mover = null;

    if ($scenario['started'] ?? true) {
        $seats = array_map(static fn (?string $person): ?string => $person === null ? null : TELEFON_ROWS[$person], $scenario['seats']);
        $game = RoomGame::factory()->for($room)->create([
            'id' => TELEFON_GAME, 'mechanic' => RoomMechanic::Domino365, 'difficulty' => 2, 'started_ms' => TELEFON_STARTED_MS,
            'seed' => $scenario['seed'], 'reveal_ms' => 10_000, 'seats' => $seats, 'turn_ms' => 30_000,
        ]);
        $game->setDominoTable($scenario['table']);
        $game->save();
        $script = telefonScript($scenario);
        DominoRooms::write($game, $script);
        $mover = $script['game']->turn();

        if ($scenario['taunt'] ?? false) {
            RoomTaunt::factory()->create(['room_game_id' => TELEFON_GAME, 'room_player_id' => TELEFON_ROWS['aygun'], 'target_player_id' => TELEFON_ROWS['resad'], 'taunt' => 'turtle', 'sent_ms' => TELEFON_STARTED_MS + 7_000]);
        }

        if ($scenario['ended'] ?? false) {
            $game->forceFill(['ended_ms' => $script['last_ms'] + 4_000])->save();
        }
    }

    $readMs = $script['last_ms'] + ($scenario['after_ms'] ?? 500) + ($scenario['ended'] ?? false ? 5_000 : 0);
    test()->travelTo(CarbonImmutable::createFromTimestampMs($readMs));
    $viewer = $scenario['viewer'] === 'mover'
        ? ($scenario['seats'][$mover ?? throw new RuntimeException("{$name}: nobody to move.")] ?? throw new RuntimeException("{$name}: the computer is to move."))
        : $scenario['viewer'];

    return test()->actingAs($people[$viewer])
        ->getJson(route('rooms.state', [$room, ...(($scenario['screen'] ?? false) ? ['for' => 'screen'] : [])]))
        ->assertOk()
        ->json();
}

beforeEach(function (): void {
    DominoRooms::on();
});

it('builds the fixtures of «Telefon 365» from rows, and the DTOs round-trip them', function (string $name): void {
    $path = __DIR__."/../../Fixtures/rooms/state.domino365.{$name}.json";
    $fixture = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);

    $state = telefonScenarioState($name, $fixture['revision']);

    // `ELIFBA_WRITE_DOMINO_FIXTURES=1` writes them anew, from the rows (as the pick fixtures' test does).
    if (getenv('ELIFBA_WRITE_DOMINO_FIXTURES') === '1') {
        file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        $fixture = $state;
    }

    expect($state)->toBe($fixture)
        ->and(RoomStateData::fromArray($fixture)->toArray())->toBe($fixture);
})->with(array_keys(telefonScenarios()));

it('shows in its fixtures each thing decision 18 names', function (): void {
    $fixture = static fn (string $name): array => json_decode((string) file_get_contents(__DIR__."/../../Fixtures/rooms/state.domino365.{$name}.json"), true, 64, JSON_THROW_ON_ERROR);
    $phases = array_map(static fn (string $name): string => $fixture($name)['domino']['phase'], array_values(array_diff(array_keys(telefonScenarios()), ['chosen'])));
    $doubles = $fixture('doubles')['domino'];
    $watch = $fixture('watch')['domino'];
    $capped = $fixture('sheet.capped')['domino'];

    expect(array_values(array_unique($phases)))->toEqualCanonicalizing(['countdown', 'play', 'sheet', 'over'])
        ->and($fixture('play')['domino']['mine']['together'])->not->toBeNull()
        ->and($doubles['last']['laid'])->toHaveCount(2)
        ->and($doubles['last']['points'])->toBeGreaterThan(0)
        ->and($watch['phone'])->not->toBeNull()
        ->and(count($watch['arms']['up']) + count($watch['arms']['down']))->toBeGreaterThan(0)
        ->and($watch['arms']['up'] === [] || $watch['arms']['down'] === [])->toBeTrue()
        ->and([$watch['mine'], $fixture('screen')['domino']['mine']])->toBe([null, null])
        ->and($fixture('barred')['domino']['mine']['barred'])->not->toBeNull()
        ->and(array_column($capped['sheet']['lines'], 'line'))->toContain('capped')
        ->and(array_column($capped['sides'], 'lined'))->toContain(true)
        ->and($fixture('sheet.finished')['domino']['sheet']['pips'])->toBeGreaterThan(0)
        ->and($fixture('sheet.tied')['domino']['sheet']['ending'])->toBe('tied')
        ->and(array_column($fixture('sheet.tied')['domino']['sheet']['lines'], 'line'))->toBe(['bank_added'])
        ->and([$fixture('over')['domino']['result']['ending'], $fixture('over')['domino']['result']['double']])->toBe(['target', false])
        ->and([$fixture('double')['domino']['result']['ending'], $fixture('double')['domino']['result']['double']])->toBe(['target', true])
        ->and($fixture('knockout')['domino']['result']['ending'])->toBe('knockout')
        ->and($fixture('knockout')['domino']['sheet'])->toBeNull()
        ->and($fixture('knockout')['domino']['last']['points'])->toBe(Domino365::KNOCKOUT)
        ->and($fixture('stopped')['domino']['result']['ending'])->toBe('stopped');
});
