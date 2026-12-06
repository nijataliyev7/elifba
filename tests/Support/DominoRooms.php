<?php

namespace Tests\Support;

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Rooms\Actions\ChooseRoomGame;
use App\Domain\Rooms\Actions\StartRoomGame;
use App\Domain\Rooms\Data\RoomGameSetupData;
use App\Domain\Rooms\Data\RoomStateData;
use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Models\RoomPlayer;
use App\Domain\Rooms\Support\Domino\DominoAccount;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoEngine;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Domain\Rooms\Support\Domino\DominoVariant;
use App\Domain\Rooms\Support\Domino\DominoView;
use App\Domain\Rooms\Support\Drivers\DominoDriver;
use App\Domain\Rooms\Support\RoomClock;
use App\Domain\Rooms\Support\RoomState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Domino in a room — «101» and «Telefon 365» —, for feature tests (docs/
 * architecture.md §12 "Domino", "Telefon 365"; ADR 038, ADR 039). `on()`
 * turns the rooms area on with a fixed key, which keys the deals.
 * A game is chosen through `ChooseRoomGame` and started through
 * `StartRoomGame`, as a host's requests would, and then given a known
 * seed, so its deals are the same on every run. A seat plays through the
 * room's own route, `POST /rooms/{room}/acts`, choosing among the plays
 * its own state offers (`mine.legal`) — what its device knows, never more.
 */
final class DominoRooms
{
    /** The seed every game of these tests is dealt from, unless a test names another. */
    public const int SEED = 20_261_126;

    /**
     * Seeds whose games, played by `playOut()`, end in a dry win: at `two`
     * after 5 hands, `three` after 3, `four` after 2 and `pairs` after 4 —
     * under `on()`'s key.
     */
    public const array DRY = ['two' => 5, 'three' => 13, 'four' => 24, 'pairs' => 19];

    /** A seed whose game at `two`, played by `playOut()`, lasts 15 hands (278 turn acts). */
    public const int LONG = 41;

    /**
     * Turns the rooms area on. The deals are keyed by the
     * instance's `app.key` (ADR 038 decision 5), so the tests fix one: the
     * same seed deals the same hands on every machine.
     */
    /**
     * Whether `start()` leaves the game taken by hand, as every start is
     * from Y14 (ADR 038 decision 120); off, a test's game is one started
     * before Y14 — dealt by the server, `deal_ms` null —, which is how the
     * tests written before Y13 play.
     */
    public static bool $byHand = false;

    public static function on(): void
    {
        self::$byHand = false;
        Rooms::on();
        Config::set('app.key', 'base64:'.base64_encode(str_repeat('d', 32)));
    }

    /**
     * A room hosted by `$host` — who sits when `$plays` — that `$players`
     * join in order, its choice of the domino game — «101» unless another
     * is named — made with the given table, seats and computer, and the
     * game started from `$seed`: dealt by the server, as a game started
     * before Y14, unless `$byHand` is on.
     *
     * @param  list<User>  $players
     * @param  list<string|null>|null  $seats
     */
    public static function start(User $host, array $players, ?RoomTable $table = null, ?array $seats = null, ?RoomComputerLevel $computer = null, int $difficulty = 2, bool $plays = true, int $seed = self::SEED, RoomMechanic $mechanic = RoomMechanic::Domino101): RoomGame
    {
        $room = Rooms::open($host, plays: $plays, mechanic: $mechanic);

        foreach ($players as $player) {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
            Rooms::join($room, $player);
        }

        app(ChooseRoomGame::class)->handle($room, new RoomGameSetupData($mechanic, $difficulty, null, null, null, $computer, $table, $seats));
        $game = app(StartRoomGame::class)->handle($room->refresh());
        $game->forceFill(['seed' => $seed])->save();

        return self::dealtUnlessByHand($game)->refresh();
    }

    /**
     * The game as one started before Y14 — dealt by the server, `deal_ms`
     * null (ADR 038 decision 120) — unless `$byHand` is on.
     */
    public static function dealtUnlessByHand(RoomGame $game): RoomGame
    {
        if (! self::$byHand) {
            $game->forceFill(['deal_ms' => null])->save();
        }

        return $game;
    }

    /**
     * The game as the server knows it — every hand and the boneyard —,
     * replayed here as `DominoDriver` replays it, for a test to know what
     * no device may: never sent anywhere.
     *
     * @return DominoGame<DominoAccount>
     */
    public static function truth(RoomGame $game): DominoGame
    {
        $game = $game->fresh() ?? throw new RuntimeException('The game is gone.');
        $table = $game->dominoTable() ?? throw new RuntimeException('Not a domino game.');
        $seats = $game->seats ?? [];
        $presence = array_map(static fn (?string $player): RoomSeatStanding => match (true) {
            $player === null => RoomSeatStanding::Computer,
            RoomPlayer::query()->find($player)?->isPresent() === true => RoomSeatStanding::Playing,
            default => RoomSeatStanding::Left,
        }, $seats);

        return DominoGame::replay(
            DominoDriver::variantOf($game),
            $table,
            DominoDeal::source($table, $game->seed),
            $presence,
            $game->started_ms,
            (int) $game->turn_ms,
            $game->reveal_ms,
            Config::integer('elifba.rooms.domino.away_after'),
            $game->ended_ms,
            DominoDriver::actsOf($game),
            RoomClock::nowMs(),
            $game->deal_ms,
            $game->deal_ms === null ? null : DominoPile::salts($game->seed),
        );
    }

    /** The state as `$account` reads it, by the room's own route. */
    public static function state(User $account, Room $room, bool $screen = false): array
    {
        $state = test()->actingAs($account)->getJson(route('rooms.state', [$room, ...($screen ? ['for' => 'screen'] : [])]))->assertOk()->json();

        expect(RoomStateData::fromArray($state)->toArray())->toBe($state);

        return $state;
    }

    /**
     * The domino part of the state as `$account` reads it, without the
     * route — for the tests that only choose a play.
     *
     * @return array<string, mixed>
     */
    public static function peek(User $account, Room $room): array
    {
        $domino = RoomState::for($room->refresh(), $account)->domino?->toArray();

        return $domino ?? throw new RuntimeException('No domino game in the room.');
    }

    /**
     * A play of `$account`'s seat posted by the room's route: `$path` as
     * given, or the first of its own legal plays at its first end.
     *
     * @param  list<string>|null  $path
     * @return TestResponse<Response>
     */
    public static function play(User $account, RoomGame $game, ?array $path = null, ?int $ply = null, ?string $eventId = null): TestResponse
    {
        $room = $game->room;
        $domino = self::peek($account, $room);

        if ($path === null) {
            $legal = $domino['mine']['legal'][0] ?? throw new RuntimeException('The seat has no play.');
            $path = $legal['ends'] === [] ? [$legal['tile']] : [$legal['tile'], $legal['ends'][0]];
        }

        return test()->actingAs($account)->postJson(route('rooms.acts.store', $room), [
            'event_id' => $eventId ?? strtolower((string) Str::ulid()),
            'game_id' => $game->id,
            'kind' => 'play',
            'ply' => $ply ?? $domino['ply'],
            'path' => $path,
        ]);
    }

    /**
     * An act of another kind — `yield` or `back` — posted by the room's route.
     *
     * @return TestResponse<Response>
     */
    public static function act(User $account, RoomGame $game, string $kind, ?int $ply = null): TestResponse
    {
        return test()->actingAs($account)->postJson(route('rooms.acts.store', $game->room), array_filter([
            'event_id' => strtolower((string) Str::ulid()),
            'game_id' => $game->id,
            'kind' => $kind,
            'ply' => $ply,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * Plays the game through the room's routes until `$until` says stop or
     * it is over: the seat to move plays the first of its plays, a second
     * after the turn began; a pause between hands is waited out. Each act's
     * response goes to `$after` with the account that sent it.
     *
     * @param  array<string, User>  $accounts  each seat's player's account, by `room_players.id`
     * @param  (callable(array<string, mixed>): bool)|null  $until  given the domino part, true to stop
     * @param  (callable(TestResponse<Response>, User): void)|null  $after
     * @return array<string, mixed> the domino part where it stopped
     */
    public static function playOut(RoomGame $game, User $watcher, array $accounts, ?callable $until = null, ?callable $after = null, int $limit = 2_000): array
    {
        $room = $game->room;

        for ($step = 0; $step < $limit; $step++) {
            $domino = self::peek($watcher, $room);

            if ($domino['phase'] === 'over' || ($until !== null && $until($domino))) {
                return $domino;
            }

            if ($domino['phase'] === 'countdown') {
                test()->travelTo(RoomClock::at($domino['starts_ms']));

                continue;
            }

            if ($domino['phase'] === 'sheet') {
                test()->travelTo(RoomClock::at($domino['sheet']['until_ms']));

                continue;
            }

            $player = $domino['seats'][$domino['turn']]['player_id'] ?? throw new RuntimeException('A seat without a player is to move.');
            $account = $accounts[$player];
            test()->travelTo(RoomClock::at($domino['since_ms'] + 1_000));
            $response = self::play($account, $game)->assertOk()->assertJsonPath('status', 'accepted');

            if ($after !== null) {
                $after($response, $account);
            }
        }

        throw new RuntimeException('The game did not end.');
    }

    /**
     * A scripted game's acts, without a route: from the deal of `$seed`, the
     * seat to move plays what `$policy` gives it a second into its turn, the
     * first hand at `$startedMs` and each later one at its opening, for at
     * most `$count` acts or to the end. Each hand is stepped on its own
     * object and the game replayed once a hand, so a game to 365 is
     * scripted in a few replays.
     *
     * @param  DominoVariant<DominoAccount>  $rules
     * @param  (Closure(DominoHand): list<string>)|null  $policy  the seat to move's play as a `path`; `firstPlay()` when null
     * @param  list<int>  $stoodIn  seats whose turns the server plays
     * @return array{acts: list<DominoAct>, movers: list<int>, last_ms: int, game: DominoGame<DominoAccount>}
     */
    public static function script(DominoVariant $rules, RoomTable $table, int $seed, int $count, int $startedMs, ?Closure $policy = null, array $stoodIn = []): array
    {
        $policy ??= self::firstPlay(...);
        $acts = [];
        $movers = [];
        $nowMs = $startedMs;
        $presence = array_fill(0, $table->seats(), RoomSeatStanding::Playing);
        // By reference: each replay folds the acts scripted so far, at the moment reached.
        $replay = static function () use ($rules, $table, $seed, $presence, $startedMs, &$acts, &$nowMs): DominoGame {
            return DominoGame::replay($rules, $table, DominoDeal::source($table, $seed), $presence, $startedMs, 30_000, 10_000, 2, null, $acts, $nowMs);
        };
        $game = $replay();

        while ($game->phase !== RoomDominoPhase::Over && count($acts) < $count) {
            if ($game->phase !== RoomDominoPhase::Play) {
                $nowMs = $game->phase === RoomDominoPhase::Countdown ? $game->startsMs : (int) $game->untilMs();
                $game = $replay();

                continue;
            }

            $hand = $game->hand() ?? throw new RuntimeException('A hand in play.');

            while ($hand->turn !== null && count($acts) < $count) {
                $seat = $hand->turn;
                $path = $policy($hand);
                $nowMs = $hand->sinceMs + 1_000;
                $acts[] = DominoAct::play(count($acts), $path, $nowMs, in_array($seat, $stoodIn, true));
                $movers[] = $seat;
                $hand = DominoGame::played($hand, end($acts)) ?? throw new RuntimeException('The judge refused a scripted play: '.implode(' ', $path));
            }

            $game = $replay();
        }

        return ['acts' => $acts, 'movers' => $movers, 'last_ms' => $nowMs, 'game' => $game];
    }

    /**
     * The scripted play: the first play of several doubles the seat may
     * make, or else its first play at its first end.
     *
     * @return list<string>
     */
    public static function firstPlay(DominoHand $hand): array
    {
        $together = $hand->together();

        if ($together !== []) {
            return array_merge(...array_map(static fn (array $pair): array => [$pair['tile']->name(), $pair['end']], $together[0]));
        }

        $play = $hand->legal()[0] ?? throw new RuntimeException('The seat has no play.');

        return $play['ends'] === [] ? [$play['tile']->name()] : [$play['tile']->name(), $play['ends'][0]];
    }

    /**
     * A policy that plays `$sides` at «Orta» — the play that scores most
     * at once — and every other seat `firstPlay()`.
     *
     * @param  DominoVariant<DominoAccount>  $rules
     * @param  list<int>  $sides
     * @return Closure(DominoHand): list<string>
     */
    public static function greedy(DominoVariant $rules, array $sides): Closure
    {
        return static function (DominoHand $hand) use ($rules, $sides): array {
            $seat = $hand->turn ?? throw new RuntimeException('Nobody to move.');

            if (! in_array($hand->table->sideOf($seat), $sides, true)) {
                return self::firstPlay($hand);
            }

            return DominoEngine::path(DominoEngine::choose(self::viewOf($rules, $hand, $seat), RoomComputerLevel::Medium, new Randomizer(new Xoshiro256StarStar(1))));
        };
    }

    /**
     * What a seat of a hand has seen, its account fresh: what «Orta» reads.
     *
     * @param  DominoVariant<DominoAccount>  $rules
     */
    private static function viewOf(DominoVariant $rules, DominoHand $hand, int $seat): DominoView
    {
        return new DominoView(
            seat: $seat, table: $hand->table, hand: $hand->number, opener: $hand->opener, why: $hand->why, turn: $hand->turn,
            tiles: $hand->tiles[$seat], line: $hand->line, ends: $hand->ends(), held: array_map(count(...), $hand->tiles),
            boneyard: count($hand->boneyard), drawable: $hand->drawable(), closed: $hand->closed(), events: $hand->events,
            legal: $hand->turn === $seat ? $hand->legal() : [], sides: $rules->ledger($hand->table->sides())->sides, bank: 0,
            phone: $hand->phone, arms: $hand->arms, sum: $hand->sum(), together: $hand->turn === $seat ? $hand->together() : [], rules: $rules,
        );
    }

    /**
     * A script's acts written as the game's rows: each a device's with its
     * seat's player and an event id, or the server's for a seat it stood in
     * for.
     *
     * @param  array{acts: list<DominoAct>, movers: list<int>}  $script
     */
    public static function write(RoomGame $game, array $script): void
    {
        $seats = $game->seats ?? [];

        foreach ($script['acts'] as $index => $act) {
            DB::table('room_acts')->insert([
                'event_id' => $act->stoodIn ? null : Str::lower((string) Str::ulid()), 'room_game_id' => $game->id,
                'room_player_id' => $act->stoodIn ? null : $seats[$script['movers'][$index]],
                'kind' => 'play', 'ply' => $act->ply, 'path' => json_encode($act->path), 'acted_ms' => $act->actedMs,
            ]);
        }

        $game->unsetRelation('acts');
    }
}
