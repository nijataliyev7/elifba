<?php

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Actions\ChooseRoomGame;
use App\Domain\Rooms\Actions\StartRoomGame;
use App\Domain\Rooms\Data\RoomGameSetupData;
use App\Domain\Rooms\Data\RoomStateData;
use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomAct;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Domain\Rooms\Support\Domino\DominoTile;
use App\Domain\Rooms\Support\RoomClock;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\ExpectationFailedException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Tests\Support\DominoRooms;
use Tests\Support\Rooms;

/*
 * Hidden hands (docs/architecture.md §12 "Hidden hands", ADR 038 decisions
 * 5–9): scripted games played through the room's own routes — four seats
 * at `pairs` with a watcher, a host who does not sit and the screen, then
 * `two` and `three` with a boneyard and a host who sits — and after every
 * act, every viewer's whole state, the `rooms/show` and `rooms/screen`
 * props, «Keçmiş oyunlar», the act's receipt, refused acts' answers, what
 * the channel was sent and the log are read whole. In each, every tile
 * named anywhere must be one its viewer may know: on the table, its own
 * seat's (a seat's player only — never the screen, though it reads with the
 * host's account), and in the phases `sheet` and `over` the tiles the sheet
 * shows left; never a tile of the boneyard, never the seed, and never a
 * tile at all in the channel or the log. A play of a tile another seat
 * holds, of a tile in the boneyard and of a tile already played get one
 * and the same refusal.
 *
 * From Y10 (ADR 039 decision 26's row) the same for games of «Telefon 365»:
 * the table is the row and the telephone's arms, a seat's own part holds
 * its plays of several doubles and its barred ends — made of the table and
 * its own tiles alone —, the seat to move lays doubles together when it
 * may, and a barred tile and doubles out of order get the one refusal too.
 */

beforeEach(function (): void {
    DominoRooms::on();
    // Every viewer reads after every act, more often than a phone does: the limits are not what is tested here.
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->travelTo('2026-11-24 10:00:00');
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message): void {
        $exception = $message->context['exception'] ?? null;
        $this->logged[] = $message->message.' '.json_encode($message->context).($exception instanceof Throwable ? ' '.$exception : '');
    });
    // What went out of the app beside the responses: the channel and the log.
    $this->outside = fn (): array => [...array_map(json_encode(...), $this->reverb->sent), ...$this->logged];
});

/**
 * Every whole JSON string that names a tile, as a list of names.
 *
 * @return list<string>
 */
function secrecyTilesIn(string $json): array
{
    preg_match_all('/"([0-6])-([0-6])"/', $json, $matches, PREG_SET_ORDER);

    return array_values(array_unique(array_map(static fn (array $match): string => $match[1].'-'.$match[2], $matches)));
}

/** Whether a text names a tile anywhere, inside a longer string too. */
function secrecyNamesATile(string $text): bool
{
    return preg_match('/(?<![0-9])[0-6]-[0-6](?![0-9])/', $text) === 1;
}

/**
 * What a viewer may know now (decisions 6–8): the line, its own seat's
 * tiles for a seat's player, and every tile left once a hand is over.
 *
 * @return list<string>
 */
function secrecyAllowed(DominoGame $truth, ?int $seat): array
{
    // A hand being dealt shows no tile — but every tile of a pile R4 threw, open to everyone (ADR 038 decisions 111, 114).
    if ($truth->dealing() !== null) {
        return $truth->pileOpen() ? secrecyPileTiles($truth) : [];
    }

    $hand = $truth->hand();

    if ($hand === null) {
        return [];
    }

    $allowed = array_map(static fn (array $placed): string => $placed['tile']->name(), $hand->line);

    foreach ($hand->arms as $arm) {
        array_push($allowed, ...array_map(static fn (array $armed): string => $armed['tile']->name(), $arm));
    }

    if ($seat !== null) {
        array_push($allowed, ...DominoTile::names($hand->tiles[$seat]));
    }

    if ($truth->phase === RoomDominoPhase::Sheet || ($truth->phase === RoomDominoPhase::Over && $truth->sheet() !== null)) {
        foreach ($hand->tiles as $tiles) {
            array_push($allowed, ...DominoTile::names($tiles));
        }
    }

    // A pile open once its hand is over shows every place's tile, the boneyard's too (decision 119).
    if ($truth->pileOpen()) {
        array_push($allowed, ...secrecyPileTiles($truth));
    }

    return $allowed;
}

/**
 * The tiles of the pile the state shows — the one being dealt, else the
 * latest hand's —, in the order of its places; none in a dealt game.
 *
 * @return list<string>
 */
function secrecyPileTiles(DominoGame $truth): array
{
    $pile = $truth->dealing() ?? $truth->pile;

    return $pile === null ? [] : array_map(static fn (int $place): string => $pile->tileAt($place)->name(), range(1, DominoPile::PLACES));
}

/**
 * What one payload may hold (decisions 6–8, 111, 118, 119): no tile but the
 * allowed, no tile of the boneyard, and none of the secrets — the seed and,
 * while its pile lies face down, the pile's salt.
 *
 * @param  list<string>  $allowed
 * @param  list<string>  $boneyard
 * @param  list<string>  $secrets
 */
function secrecyHold(string $json, array $allowed, array $boneyard, array $secrets, string $what): void
{
    $named = secrecyTilesIn($json);

    expect(array_values(array_diff($named, $allowed)))->toBe([], "{$what} names a tile it may not know")
        ->and(array_values(array_intersect($named, $boneyard)))->toBe([], "{$what} names a boneyard tile");

    foreach ($secrets as $secret) {
        expect(str_contains($json, $secret))->toBeFalse("{$what} holds a secret");
    }
}

/**
 * The secrets of a game now: its seed, and the salt of a pile that lies.
 *
 * @return list<string>
 */
function secrecySecrets(RoomGame $game, DominoGame $truth): array
{
    $pile = $truth->dealing() ?? $truth->pile;

    return [(string) $game->seed, ...($pile !== null && ! $truth->pileOpen() ? [$pile->saltHex()] : [])];
}

/**
 * A seat's own part exactly as the truth gives that seat (decision 6): these
 * fields and no other, its own tiles in the order dealt and drawn, the
 * tiles it drew after the latest turn act — among its own —, its plays in
 * its own turn and none otherwise, whether it may give the opening, and
 * whether it is away. Held to the value, not to the names in it, so no
 * other seat's tile reaches a seat in an encoding a name does not show.
 *
 * In «Telefon 365» also its plays of several doubles and its barred ends,
 * in its own turn alone (ADR 039 decision 18).
 *
 * @return array<string, mixed>
 */
function secrecyMine(DominoGame $truth, int $seat, bool $telefon = false): array
{
    // A hand being dealt shows its seat nothing: its tiles lie face down (ADR 038 decision 111).
    $hand = $truth->dealing() === null ? $truth->hand() : null;
    $turn = $truth->turn() === $seat;
    $drawing = $truth->drawing();
    $legal = $turn ? $truth->legal() : [];
    $together = $turn ? $truth->together() : [];
    $barred = $turn ? $truth->barred() : [];

    return [
        'seat' => $seat,
        'tiles' => $hand === null ? [] : DominoTile::names($hand->tiles[$seat]),
        'drawn' => $hand === null ? [] : DominoTile::names($hand->drawn[$seat] ?? []),
        'legal' => $legal === [] ? null : array_map(static fn (array $play): array => ['tile' => $play['tile']->name(), 'ends' => $play['ends']], $legal),
        ...($telefon ? [
            'together' => $together === [] ? null : array_map(static fn (array $play): array => array_map(static fn (array $pair): array => ['tile' => $pair['tile']->name(), 'end' => $pair['end']], $play), $together),
            'barred' => $barred === [] ? null : array_map(static fn (array $bar): array => ['tile' => $bar['tile']->name(), 'end' => $bar['end'], 'why' => $bar['why']], $barred),
        ] : []),
        'may_yield' => $turn && $truth->mayGive(),
        'away' => $truth->away($seat),
        'draw' => $drawing !== null && $drawing['seat'] === $seat ? ['take' => $drawing['take']] : null,
    ];
}

/**
 * A scripted game's viewers: each seat's player, a watcher, the host —
 * who may or may not sit — and the screen, reading with the host's account.
 *
 * @param  list<User>  $seated  in the order of the seats
 * @return array{game: RoomGame, viewers: list<array{name: string, account: User, seat: int|null, screen: bool}>}
 */
function secrecyGame(RoomTable $table, User $host, bool $hostSits, array $seated, User $watcher, int $seed, RoomMechanic $mechanic = RoomMechanic::Domino101): array
{
    $room = Rooms::open($host, plays: $hostSits, mechanic: $mechanic);

    foreach ([...$seated, $watcher] as $account) {
        if ($account->isNot($host)) {
            test()->travel(1)->seconds();
            Rooms::join($room, $account);
        }
    }

    $seats = array_map(static fn (User $account): string => $room->rowOf($account)->id, $seated);
    app(ChooseRoomGame::class)->handle($room, new RoomGameSetupData($mechanic, 2, null, null, null, null, $table, $seats));
    $game = app(StartRoomGame::class)->handle($room->refresh());
    $game->forceFill(['seed' => $seed])->save();
    DominoRooms::dealtUnlessByHand($game);
    $viewers = [];

    foreach ($seated as $index => $account) {
        $viewers[] = ['name' => "seat {$index}", 'account' => $account, 'seat' => $index, 'screen' => false];
    }

    $viewers[] = ['name' => 'the watcher', 'account' => $watcher, 'seat' => null, 'screen' => false];

    if (! $hostSits) {
        $viewers[] = ['name' => 'the host who does not sit', 'account' => $host, 'seat' => null, 'screen' => false];
    }

    $viewers[] = ['name' => 'the screen', 'account' => $host, 'seat' => null, 'screen' => true];

    return ['game' => $game->refresh(), 'viewers' => $viewers];
}

/**
 * Reads everything every viewer is sent now and holds it to what each may
 * know; also the receipt and refusals of the act that led here, the channel
 * and the log.
 *
 * @param  list<array{name: string, account: User, seat: int|null, screen: bool}>  $viewers
 * @param  list<TestResponse>  $answers  the act's receipt and the refusals since the last check
 */
function secrecyCheck(RoomGame $game, array $viewers, array $answers, string $when): void
{
    $truth = DominoRooms::truth($game);
    $room = $game->room;
    $hand = $truth->hand();
    $boneyard = $hand === null || $truth->dealing() !== null || $truth->pileOpen() ? [] : DominoTile::names($hand->boneyard);
    $secrets = secrecySecrets($game, $truth);
    $pile = $truth->dealing() ?? $truth->pile;

    $tables = [];

    foreach ($viewers as $viewer) {
        $allowed = secrecyAllowed($truth, $viewer['seat']);
        $payloads = [];

        // The whole state, by the route the page reads, through its DTO and back.
        $state = test()->actingAs($viewer['account'])->getJson(route('rooms.state', [$room, ...($viewer['screen'] ? ['for' => 'screen'] : [])]))->assertOk()->json();
        $payloads['state'] = json_encode($state, JSON_THROW_ON_ERROR);
        // Whatever the encoding, the table is everyone's: the domino but `mine` is the same for every viewer.
        $tables[$viewer['name']] = json_encode(array_diff_key($state['domino'], ['mine' => true]), JSON_THROW_ON_ERROR);

        expect(RoomStateData::fromArray($state)->toArray())->toBe($state, "{$viewer['name']} {$when}: the DTO")
            // A pile's seal is its own from its laying to its opening: the SHA-256 of the layout and the salt the server holds.
            ->and($state['domino']['pile']['seal'] ?? null)->toBe($pile?->seal(), "{$viewer['name']} {$when}: the seal");

        expect($state['domino']['mine'] === null)->toBe($viewer['seat'] === null, "{$viewer['name']} {$when}: mine");

        if ($viewer['seat'] !== null) {
            $mine = $state['domino']['mine'];

            expect(array_values(array_diff($mine['drawn'], $mine['tiles'])))->toBe([], "{$viewer['name']} {$when}: mine draws only its own tiles")
                ->and($mine)->toBe(secrecyMine($truth, $viewer['seat'], $game->mechanic === RoomMechanic::Domino365), "{$viewer['name']} {$when}: mine is its seat's own part, and nothing more");
        }

        // The page's props: the screen's page, or the room's page.
        $page = test()->actingAs($viewer['account'])->get($viewer['screen'] ? route('rooms.screen', $room) : route('rooms.show', $room))->assertOk();
        $payloads['props'] = json_encode($page->viewData('page')['props'], JSON_THROW_ON_ERROR);

        // «Keçmiş oyunlar».
        if (! $viewer['screen']) {
            $past = test()->actingAs($viewer['account'])->get(route('rooms.past'))->assertOk();
            $payloads['past'] = json_encode($past->viewData('page')['props'], JSON_THROW_ON_ERROR);
        }

        foreach ($payloads as $what => $json) {
            secrecyHold($json, $allowed, $boneyard, $secrets, "{$viewer['name']} {$when}: {$what}");
        }
    }

    expect(array_values(array_unique($tables)))->toHaveCount(1, "{$when}: the viewers' tables differ beyond their own tiles");

    foreach ($answers as $answer) {
        $body = $answer->getContent() ?: '';

        expect(secrecyNamesATile($body))->toBeFalse("{$when}: an answer names a tile: {$body}");
        secrecyHold($body, [], [], $secrets, "{$when}: an answer");
    }

    foreach ((test()->outside)() as $line) {
        expect(secrecyNamesATile((string) $line))->toBeFalse("{$when}: the channel or the log names a tile: {$line}");
        secrecyHold((string) $line, [], [], $secrets, "{$when}: the channel or the log");
    }
}

/**
 * The seat to move tries three plays the judge does not take — a tile
 * another seat holds, a tile in the boneyard, a tile already played — and
 * gets one answer for all three.
 *
 * @param  array<int, User>  $bySeat
 * @return list<TestResponse>
 */
function secrecyRefusals(RoomGame $game, DominoGame $truth, array $bySeat): array
{
    $hand = $truth->hand();
    $seat = $truth->turn();

    if ($hand === null || $seat === null) {
        return [];
    }

    $other = DominoTile::names($hand->tiles[($seat + 1) % count($hand->tiles)])[0] ?? null;
    $tries = array_filter([
        $other,
        DominoTile::names($hand->boneyard)[0] ?? null,
        $hand->line === [] ? null : $hand->line[0]['tile']->name(),
    ]);
    $answers = [];

    $paths = array_map(static fn (string $tile): array => $hand->line === [] ? [$tile] : [$tile, 'left'], $tries);

    // «Telefon 365»: a barred tile at its end, and doubles laid out of the order of the ends.
    foreach (array_slice($truth->barred(), 0, 1) as $bar) {
        $paths[] = [$bar['tile']->name(), $bar['end']];
    }

    foreach (array_slice($truth->together(), 0, 1) as $play) {
        $paths[] = array_merge(...array_map(static fn (array $pair): array => [$pair['tile']->name(), $pair['end']], array_reverse($play)));
    }

    foreach ($paths as $path) {
        $answers[] = test()->actingAs($bySeat[$seat])->postJson(route('rooms.acts.store', $game->room), [
            'event_id' => strtolower((string) Str::ulid()), 'game_id' => $game->id, 'kind' => 'play', 'ply' => $truth->ply,
            'path' => $path,
        ])->assertUnprocessable();
    }

    expect(array_values(array_unique(array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), $answers))))->toHaveCount($answers === [] ? 0 : 1);

    return $answers;
}

/**
 * Plays a scripted game through the room's routes — the seat to move plays
 * its first play a second into its turn, a pause is waited out — checking
 * everything after the start, after every act and at a pause's last
 * moment, until `$stop` says so.
 *
 * @param  list<array{name: string, account: User, seat: int|null, screen: bool}>  $viewers
 * @param  callable(DominoGame): bool  $stop
 */
function secrecyPlay(RoomGame $game, array $viewers, callable $stop): DominoGame
{
    $bySeat = [];

    foreach ($viewers as $viewer) {
        if ($viewer['seat'] !== null) {
            $bySeat[$viewer['seat']] = $viewer['account'];
        }
    }

    secrecyCheck($game, $viewers, [], 'in the countdown');
    $acts = 0;

    while (true) {
        $truth = DominoRooms::truth($game);

        if ($truth->phase === RoomDominoPhase::Over || $stop($truth)) {
            return $truth;
        }

        if ($truth->phase === RoomDominoPhase::Countdown) {
            test()->travelTo(RoomClock::at($truth->startsMs));

            continue;
        }

        if ($truth->phase === RoomDominoPhase::Sheet) {
            // The pause's last moment, when a read arms the server's play of the next hand's opener (decision 83).
            test()->travelTo(RoomClock::at((int) $truth->untilMs() - 1));
            secrecyCheck($game, $viewers, [], "as the pause after hand {$truth->hand()?->number} ends");
            test()->travelTo(RoomClock::at((int) $truth->untilMs()));
            secrecyCheck($game, $viewers, [], "as hand {$truth->hand()?->number} opens");

            continue;
        }

        test()->travelTo(RoomClock::at((int) $truth->sinceMs() + 1_000));
        $refusals = secrecyRefusals($game, $truth, $bySeat);
        // The seat to move lays doubles together when its own part offers it a play of several.
        $together = DominoRooms::peek($bySeat[(int) $truth->turn()], $game->room)['mine']['together'][0] ?? null;
        $path = $together === null ? null : array_merge(...array_map(static fn (array $pair): array => [$pair['tile'], $pair['end']], $together));
        $receipt = DominoRooms::play($bySeat[(int) $truth->turn()], $game, $path)->assertOk()->assertJsonPath('status', 'accepted');
        $acts++;

        expect(array_keys($receipt->json()))->toBe(['status', 'revision']);
        secrecyCheck($game, $viewers, [$receipt, ...$refusals], "after act {$acts}");
    }
}

it('sends no viewer a tile it may not know at four seats, to a watcher, a host who does not sit and the screen', function (): void {
    [$resad, $aygun, $tural, $leyla, $kamal, $nigar] = User::factory()->player()->count(6)->create()->all();
    ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Pairs, $nigar, false, [$resad, $aygun, $tural, $leyla], $kamal, 1_357_924_680);

    $truth = secrecyPlay($game, $viewers, static fn (DominoGame $truth): bool => $truth->hand()?->number === 2 && count($truth->hand()->line) >= 3);

    // The host ends it inside a hand: over without a sheet, the tiles still in the hands never shown.
    test()->actingAs($nigar)->deleteJson(route('rooms.game.destroy', $game->room))->assertNoContent();
    secrecyCheck($game, $viewers, [], 'once the host ended it');

    expect($truth->hands)->toHaveCount(2)
        ->and(DominoRooms::truth($game)->sheet())->toBeNull();
});

it('sends no viewer a tile it may not know at two seats with a boneyard, the host sitting, to the end at 101', function (): void {
    [$resad, $aygun, $tural] = User::factory()->player()->count(3)->create()->all();
    ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Two, $resad, true, [$resad, $aygun], $tural, 1_468_035_791);

    $truth = secrecyPlay($game, $viewers, static fn (DominoGame $truth): bool => false);

    expect($truth->phase)->toBe(RoomDominoPhase::Over)
        ->and($truth->winner)->not->toBeNull()
        ->and(collect($truth->hands)->sum(static fn ($hand): int => collect($hand->events)->where('kind', 'draw')->count()))->toBeGreaterThan(0);
});

it('sends no viewer a tile it may not know at three seats with a boneyard, through a hand\'s sheet', function (): void {
    [$resad, $aygun, $tural, $leyla] = User::factory()->player()->count(4)->create()->all();
    ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Three, $resad, true, [$resad, $aygun, $tural], $leyla, 1_579_146_802);

    $truth = secrecyPlay($game, $viewers, static fn (DominoGame $truth): bool => $truth->hand()?->number === 3);

    expect($truth->hands)->toHaveCount(3);
});

it('keeps the log and the channel free of tiles when a play is refused or comes late', function (): void {
    Log::shareContext([]);
    [$resad, $aygun] = User::factory()->player()->count(2)->create()->all();
    $game = DominoRooms::start($resad, [$aygun], RoomTable::Two, seed: 1_691_257_913);
    test()->travelTo(RoomClock::at($game->started_ms));
    $truth = DominoRooms::truth($game);
    $mover = $truth->turn() === 0 ? $resad : $aygun;
    $other = $truth->turn() === 0 ? $aygun : $resad;
    $tile = DominoTile::names($truth->hand()?->tiles[(int) $truth->turn()] ?? [])[0];

    $answers = [
        DominoRooms::play($other, $game, [$tile])->assertOk(),
        DominoRooms::play($mover, $game, ['9-9'])->assertUnprocessable(),
        DominoRooms::play($mover, $game, [$tile, 'middle'])->assertUnprocessable(),
        DominoRooms::play($mover, $game, [$tile], ply: 7)->assertOk(),
    ];

    foreach ($answers as $answer) {
        expect(secrecyNamesATile((string) $answer->getContent()))->toBeFalse();
    }

    expect(array_filter(($this->outside)(), secrecyNamesATile(...)))->toBe([]);
});

it('sends no viewer a tile it may not know through a computer\'s seat, flags, an away seat, a back, a leaver and a close', function (): void {
    // The server's wait does not move the test's clock: every read of a check is at one moment, and only the test moves it.
    Sleep::fake();
    [$resad, $aygun] = User::factory()->player()->count(2)->create()->all();
    $room = Rooms::open($resad, mechanic: RoomMechanic::Domino101);
    $this->travel(1)->seconds();
    Rooms::join($room, $aygun);
    $rows = [$room->rowOf($resad)->id, $room->rowOf($aygun)->id];
    app(ChooseRoomGame::class)->handle($room, new RoomGameSetupData(RoomMechanic::Domino101, 2, null, null, null, RoomComputerLevel::Hard, RoomTable::Three, [...$rows, null]));
    $game = app(StartRoomGame::class)->handle($room->refresh());
    $game->forceFill(['seed' => 1_802_368_024])->save();
    DominoRooms::dealtUnlessByHand($game);
    $game->refresh();
    $viewers = [
        ['name' => 'seat 0, the host', 'account' => $resad, 'seat' => 0, 'screen' => false],
        ['name' => 'seat 1', 'account' => $aygun, 'seat' => 1, 'screen' => false],
        ['name' => 'the screen', 'account' => $resad, 'seat' => null, 'screen' => true],
    ];
    $read = fn (): array => DominoRooms::peek($resad, $room);
    $acts = static fn (): int => RoomAct::query()->where('room_game_id', $game->id)->count();
    $flags = 0;
    $back = false;
    $left = false;

    secrecyCheck($game, $viewers, [], 'in the countdown');

    for ($step = 0; $acts() < 30 && $step < 400; $step++) {
        $domino = $read();

        if ($domino['phase'] === 'over') {
            break;
        }

        if ($domino['phase'] !== 'play') {
            $this->travelTo(RoomClock::at($domino['phase'] === 'countdown' ? $domino['starts_ms'] : $domino['sheet']['until_ms']));

            continue;
        }

        $before = $acts();
        $answers = [];

        match (true) {
            // Rəşad plays his own turns.
            $domino['turn'] === 0 => [$this->travelTo(RoomClock::at($domino['since_ms'] + 1_000)), $answers[] = DominoRooms::play($resad, $game)->assertOk()],
            // Aygün's first two turns run out at the flag: the server plays them, and she is away.
            $domino['turn'] === 1 && $flags < 2 && ! $left => [$this->travelTo(RoomClock::at($domino['flag_ms'])), DominoRooms::state($resad, $room), $flags++],
            // Then she comes back and plays once herself, and leaves: the server plays for her from then on.
            $domino['turn'] === 1 && ! $back => [$answers[] = DominoRooms::act($aygun, $game, 'back')->assertOk()->assertJsonPath('status', 'accepted'), $back = true],
            $domino['turn'] === 1 && ! $left => [
                $this->travelTo(RoomClock::at($domino['since_ms'] + 1_000)),
                $answers[] = DominoRooms::play($aygun, $game)->assertOk(),
                $this->actingAs($aygun)->post(route('rooms.leave', $room)),
                $left = true,
            ],
            // A seat played for — the computer's, and Aygün's once she left — by a read once its play is due.
            default => [$this->travelTo(RoomClock::at($domino['since_ms'] + Config::integer('elifba.rooms.domino.think_ms'))), DominoRooms::state($resad, $room)],
        };

        if ($left) {
            $viewers = array_values(array_filter($viewers, static fn (array $viewer): bool => $viewer['account']->isNot($aygun)));
        }

        if ($acts() !== $before || $answers !== []) {
            secrecyCheck($game, $viewers, $answers, "after act {$acts()}");
        }
    }

    expect([$flags, $back, $left])->toBe([2, true, true])
        ->and(RoomAct::query()->where('room_game_id', $game->id)->whereNull('room_player_id')->count())->toBeGreaterThan(4);

    // The host closes the room: its page and «Keçmiş oyunlar» say the game's numbers, never a tile but those on the table.
    $this->actingAs($resad)->post(route('rooms.close', $room))->assertRedirect();
    $truth = DominoRooms::truth($game);
    $allowed = secrecyAllowed($truth, 0);

    foreach ([[$resad, route('rooms.show', $room)], [$resad, route('rooms.past')], [$aygun, route('rooms.past')]] as [$account, $url]) {
        $json = json_encode($this->actingAs($account)->get($url)->assertOk()->viewData('page')['props'], JSON_THROW_ON_ERROR);

        expect(array_values(array_diff(secrecyTilesIn($json), $allowed)))->toBe([], "{$url} names a tile")
            ->and(str_contains($json, (string) $game->seed))->toBeFalse();
    }

    $past = $this->actingAs($aygun)->get(route('rooms.past'))->viewData('page')['props']['past'];

    expect($past[0]['games'][0])->toMatchArray(['mechanic' => 'domino_101', 'table' => 'three', 'computer' => 3])
        ->and($past[0]['games'][0]['balances'])->toHaveCount(3);
});

it('sends no viewer of «Telefon 365» a tile it may not know at four seats, to a watcher, a host who does not sit and the screen', function (): void {
    [$resad, $aygun, $tural, $leyla, $kamal, $nigar] = User::factory()->player()->count(6)->create()->all();
    ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Pairs, $nigar, false, [$resad, $aygun, $tural, $leyla], $kamal, 1_357_924_680, RoomMechanic::Domino365);

    $truth = secrecyPlay($game, $viewers, static fn (DominoGame $truth): bool => $truth->hand()?->number === 2 && count($truth->hand()->line) >= 3);

    test()->actingAs($nigar)->deleteJson(route('rooms.game.destroy', $game->room))->assertNoContent();
    secrecyCheck($game, $viewers, [], 'once the host ended it');

    expect($truth->hands)->toHaveCount(2)
        ->and(collect($truth->hands)->contains(static fn ($hand): bool => $hand->phone !== null))->toBeTrue()
        ->and(DominoRooms::truth($game)->sheet())->toBeNull();
});

it('sends no viewer of «Telefon 365» a tile it may not know at two seats with a boneyard, the host sitting, through two doubles, barred tiles and three hands', function (): void {
    [$resad, $aygun, $tural] = User::factory()->player()->count(3)->create()->all();
    ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Two, $resad, true, [$resad, $aygun], $tural, 1_468_035_822, RoomMechanic::Domino365);
    $seen = ['together' => false, 'barred' => false];

    $truth = secrecyPlay($game, $viewers, static function (DominoGame $truth) use (&$seen): bool {
        $seen['together'] = $seen['together'] || $truth->together() !== [];
        $seen['barred'] = $seen['barred'] || $truth->barred() !== [];

        return $truth->hand()?->number === 4;
    });

    expect($truth->hands)->toHaveCount(4)
        ->and($seen)->toBe(['together' => true, 'barred' => true])
        ->and(collect($truth->hands)->sum(static fn ($hand): int => collect($hand->events)->where('kind', 'draw')->count()))->toBeGreaterThan(0);
});

it('sends no viewer of «Telefon 365» a tile it may not know when a knockout ends the game inside a hand', function (): void {
    [$resad, $aygun, $tural, $leyla, $kamal] = User::factory()->player()->count(5)->create()->all();
    ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Pairs, $resad, true, [$resad, $aygun, $tural, $leyla], $kamal, 214, RoomMechanic::Domino365);
    $rules = new Domino365;
    $whole = DominoRooms::script($rules, RoomTable::Pairs, 214, 1_000, $game->started_ms, DominoRooms::greedy($rules, [0, 1]));
    $knock = array_pop($whole['acts']);
    array_pop($whole['movers']);
    DominoRooms::write($game, $whole);
    $this->travelTo(RoomClock::at($whole['last_ms'] + 500));
    secrecyCheck($game, $viewers, [], 'before the 35');

    $truth = DominoRooms::truth($game);
    $bySeat = [$resad, $aygun, $tural, $leyla];
    $this->travelTo(RoomClock::at((int) $truth->sinceMs() + 1_000));
    $receipt = DominoRooms::play($bySeat[(int) $truth->turn()], $game, $knock?->path)->assertOk()->assertJsonPath('status', 'accepted');
    secrecyCheck($game, $viewers, [$receipt], 'after the 35');

    $over = DominoRooms::truth($game);

    expect([$over->phase, $over->knockout, $over->sheet()])->toBe([RoomDominoPhase::Over, true, null]);
});

/*
 * Games taken by hand (Y13, ADR 038 decisions 108–140; decision 131's row
 * of this test): the same reads after every take and every draw — in the
 * phase `deal` no tile's name anywhere unless the pile is thrown; never a
 * tile under a place of a pile that is not open, never a salt before its
 * pile opens, never the layout or the seed; a seal the same from its
 * pile's laying to its opening; refused takes alike byte for byte, and
 * refused draws; and three leaks put in on purpose, each caught.
 */

/**
 * A take of `$account`'s seat posted by the room's route.
 *
 * @param  list<int>  $path
 */
function secrecyAct(User $account, RoomGame $game, string $kind, array $path, int $ply): TestResponse
{
    return test()->actingAs($account)->postJson(route('rooms.acts.store', $game->room), [
        'event_id' => strtolower((string) Str::ulid()), 'game_id' => $game->id, 'kind' => $kind, 'ply' => $ply, 'path' => $path,
    ]);
}

/**
 * Plays a game taken by hand through the room's routes, checking after
 * every act as `secrecyPlay()` does: at the deal a random short seat takes
 * a random free place — or the place `$choose` gives it —, after trying a
 * place already taken and a ply ahead of the game, both `late` alike; a
 * seat to draw draws random free places after the draws the judge refuses
 * and the plays it refuses, all one answer; a thrown pile is checked while
 * it lies open and as the next try is laid.
 *
 * @param  list<array{name: string, account: User, seat: int|null, screen: bool}>  $viewers
 * @param  callable(DominoGame): bool  $stop
 * @param  (Closure(DominoPile, int): (int|null))|null  $choose  a seat's place in the deal, or null for a random one
 */
function secrecyPlayByHand(RoomGame $game, array $viewers, callable $stop, Randomizer $random, ?Closure $choose = null): DominoGame
{
    $bySeat = [];

    foreach ($viewers as $viewer) {
        if ($viewer['seat'] !== null) {
            $bySeat[$viewer['seat']] = $viewer['account'];
        }
    }

    secrecyCheck($game, $viewers, [], 'in the countdown');
    $acts = 0;
    $thrown = 0;

    while (true) {
        $truth = DominoRooms::truth($game);

        if ($truth->phase === RoomDominoPhase::Over || $stop($truth)) {
            return $truth;
        }

        if ($truth->phase === RoomDominoPhase::Countdown) {
            test()->travelTo(RoomClock::at($truth->startsMs));
            secrecyCheck($game, $viewers, [], 'as the first pile is laid');

            continue;
        }

        if ($truth->phase === RoomDominoPhase::Sheet) {
            test()->travelTo(RoomClock::at((int) $truth->untilMs() - 1));
            secrecyCheck($game, $viewers, [], "as the pause after hand {$truth->hand()?->number} ends");
            test()->travelTo(RoomClock::at((int) $truth->untilMs()));
            secrecyCheck($game, $viewers, [], "as hand {$truth->hand()?->number}'s next pile is laid");

            continue;
        }

        $pile = $truth->dealing();

        if ($pile !== null && $pile->thrown !== null) {
            $thrown++;
            test()->travelTo(RoomClock::at((int) $truth->thrownUntilMs() - 1));
            secrecyCheck($game, $viewers, [], "while thrown pile {$thrown} lies open");
            test()->travelTo(RoomClock::at((int) $truth->thrownUntilMs()));
            secrecyCheck($game, $viewers, [], "as the try after thrown pile {$thrown} is laid");

            continue;
        }

        $acts++;

        if ($pile !== null) {
            $short = array_values(array_filter(array_keys($bySeat), static fn (int $seat): bool => $pile->held($seat) < RoomTable::HAND));
            $seat = $short[$random->getInt(0, count($short) - 1)];
            $free = $pile->free();
            $place = ($choose === null ? null : $choose($pile, $seat)) ?? $free[$random->getInt(0, count($free) - 1)];
            $taken = array_keys($pile->by);
            test()->travel(50)->milliseconds();
            $refusals = [
                ...($taken === [] ? [] : [secrecyAct($bySeat[$seat], $game, 'take', [$taken[0]], $truth->ply)->assertOk()]),
                secrecyAct($bySeat[$seat], $game, 'take', [$place], $truth->ply + 1)->assertOk(),
            ];

            expect(array_values(array_unique(array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), $refusals))))->toHaveCount(1)
                ->and($refusals[0]->json('status'))->toBe('late');

            $receipt = secrecyAct($bySeat[$seat], $game, 'take', [$place], $truth->ply)->assertOk()->assertJsonPath('status', 'accepted');
            secrecyCheck($game, $viewers, [$receipt, ...$refusals], "after take {$acts}");

            continue;
        }

        test()->travelTo(RoomClock::at((int) $truth->sinceMs() + 1_000));
        $mover = $bySeat[(int) $truth->turn()];
        $drawing = $truth->drawing();

        if ($drawing !== null) {
            $free = $truth->pile?->free() ?? [];
            $taken = array_keys($truth->pile->by ?? []);
            $refusals = [
                ...secrecyRefusals($game, $truth, $bySeat),
                secrecyAct($mover, $game, 'draw', array_slice($free, 0, $drawing['take'] === 1 ? 2 : 1), $truth->ply)->assertUnprocessable(),
                secrecyAct($mover, $game, 'draw', array_fill(0, $drawing['take'], $taken[0]), $truth->ply)->assertUnprocessable(),
                secrecyAct($mover, $game, 'draw', [$free[0], $free[0]], $truth->ply)->assertUnprocessable(),
            ];

            expect(array_values(array_unique(array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), $refusals))))->toHaveCount(1);

            $places = array_slice($random->shuffleArray($free), 0, $drawing['take']);
            $receipt = secrecyAct($mover, $game, 'draw', $places, $truth->ply)->assertOk()->assertJsonPath('status', 'accepted');
            secrecyCheck($game, $viewers, [$receipt, ...$refusals], "after act {$acts}, a draw");

            continue;
        }

        $refusals = secrecyRefusals($game, $truth, $bySeat);
        $together = DominoRooms::peek($mover, $game->room)['mine']['together'][0] ?? null;
        $path = $together === null ? null : array_merge(...array_map(static fn (array $pair): array => [$pair['tile'], $pair['end']], $together));
        $receipt = DominoRooms::play($mover, $game, $path)->assertOk()->assertJsonPath('status', 'accepted');
        secrecyCheck($game, $viewers, [$receipt, ...$refusals], "after act {$acts}");
    }
}

describe('a game taken by hand', function (): void {
    beforeEach(function (): void {
        DominoRooms::$byHand = true;
    });

    it('sends no viewer a tile it may not know at four seats, to a watcher, a host who does not sit and the screen, through a deal, a hand and the host\'s end inside the next deal', function (): void {
        [$resad, $aygun, $tural, $leyla, $kamal, $nigar] = User::factory()->player()->count(6)->create()->all();
        ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Pairs, $nigar, false, [$resad, $aygun, $tural, $leyla], $kamal, 1_357_924_680);

        $truth = secrecyPlayByHand($game, $viewers, static fn (DominoGame $truth): bool => $truth->dealing()?->hand === 2 && array_sum(array_map($truth->held(...), [0, 1, 2, 3])) === 9, new Randomizer(new Xoshiro256StarStar(11)));

        // The host ends it inside a deal: the pile opens, no sheet.
        test()->actingAs($nigar)->deleteJson(route('rooms.game.destroy', $game->room))->assertNoContent();
        secrecyCheck($game, $viewers, [], 'once the host ended it inside a deal');

        $over = DominoRooms::truth($game);

        expect($truth->hands)->toHaveCount(1)
            ->and([$over->phase, $over->sheet(), $over->pileOpen()])->toBe([RoomDominoPhase::Over, null, true]);
    });

    it('sends no viewer a tile it may not know at two seats with a boneyard, the host sitting, through draws, three hands and their sheets', function (): void {
        [$resad, $aygun, $tural] = User::factory()->player()->count(3)->create()->all();
        ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Two, $resad, true, [$resad, $aygun], $tural, 1_468_035_791);

        $truth = secrecyPlayByHand($game, $viewers, static fn (DominoGame $truth): bool => $truth->dealing()?->hand === 4, new Randomizer(new Xoshiro256StarStar(12)));

        expect($truth->hands)->toHaveCount(3)
            ->and(RoomAct::query()->where('room_game_id', $game->id)->where('kind', 'draw')->count())->toBeGreaterThan(0);
    });

    it('sends no viewer a tile it may not know at three seats through a deal R4 throws, its open pile and the next try', function (): void {
        [$resad, $aygun, $tural, $leyla] = User::factory()->player()->count(4)->create()->all();
        ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Three, $resad, true, [$resad, $aygun, $tural], $leyla, 1_579_146_802);
        // At the first try seat 0 reaches for doubles while there are any — five of them, and R4 throws the deal.
        $choose = static function (DominoPile $pile, int $seat): ?int {
            if ($pile->try > 0 || $seat !== 0) {
                return null;
            }

            $doubles = array_values(array_filter($pile->free(), static fn (int $place): bool => $pile->tileAt($place)->isDouble()));

            return $doubles[0] ?? null;
        };

        $truth = secrecyPlayByHand($game, $viewers, static fn (DominoGame $truth): bool => $truth->hand()?->number === 1 && count($truth->hand()->line) >= 4, new Randomizer(new Xoshiro256StarStar(13)), $choose);

        expect($truth->pile?->try)->toBeGreaterThan(0);
    });

    it('sends no viewer of «Telefon 365» a tile it may not know at two seats, through draws of one and a hand\'s sheet', function (): void {
        [$resad, $aygun, $tural] = User::factory()->player()->count(3)->create()->all();
        ['game' => $game, 'viewers' => $viewers] = secrecyGame(RoomTable::Two, $resad, true, [$resad, $aygun], $tural, 1_468_035_822, RoomMechanic::Domino365);

        $truth = secrecyPlayByHand($game, $viewers, static fn (DominoGame $truth): bool => $truth->dealing()?->hand === 3, new Randomizer(new Xoshiro256StarStar(14)));

        expect($truth->hands)->toHaveCount(2)
            ->and(RoomAct::query()->where('room_game_id', $game->id)->where('kind', 'draw')->count())->toBeGreaterThan(0);
    });

    it('catches each of three leaks put in on purpose: a free place\'s tile, the salt of a pile that lies, a seat\'s tiles in the deal', function (): void {
        [$resad, $aygun] = User::factory()->player()->count(2)->create()->all();
        $game = DominoRooms::start($resad, [$aygun], RoomTable::Two, seed: 2_024);
        test()->travelTo(RoomClock::at($game->started_ms + 100));

        foreach ([3, 9, 14] as $place) {
            secrecyAct($resad, $game, 'take', [$place], DominoRooms::peek($resad, $game->room)['ply'])->assertOk()->assertJsonPath('status', 'accepted');
        }

        $truth = DominoRooms::truth($game);
        $pile = $truth->dealing() ?? throw new RuntimeException('A deal.');
        $state = DominoRooms::state($resad, $game->room);
        $hold = static fn (array $state): bool => (bool) secrecyHold(json_encode($state, JSON_THROW_ON_ERROR), secrecyAllowed($truth, 0), [], secrecySecrets($game, $truth), 'a leak') || true;

        // The state as sent holds.
        expect($hold($state))->toBeTrue();

        $free = $state;
        $free['domino']['pile']['places'][19]['tile'] = $pile->tileAt(20)->name();
        $salted = $state;
        $salted['domino']['pile']['open'] = ['salt' => $pile->saltHex()];
        $mine = $state;
        $mine['domino']['mine']['tiles'] = array_map(static fn (int $place): string => $pile->tileAt($place)->name(), [3, 9, 14]);

        expect(fn () => $hold($free))->toThrow(ExpectationFailedException::class)
            ->and(fn () => $hold($salted))->toThrow(ExpectationFailedException::class)
            ->and(fn () => $hold($mine))->toThrow(ExpectationFailedException::class);
    });
});
