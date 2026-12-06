<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Rooms\Enums\RoomActKind;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomAct;
use App\Domain\Rooms\Support\Drivers\RoomGameDriver;
use App\Domain\Rooms\Support\RoomClock;
use App\Domain\Rooms\Support\RoomLock;
use App\Domain\Rooms\Support\RoomSignal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * The only writer of the computer's move in a board game
 * (docs/architecture.md §12 "The computer's seat", ADR 036 decisions
 * 8–10): an act without a player, of the kind `move` alone — the computer
 * never offers a draw, accepts one or resigns, and an offer made to it is
 * declined by its reply. From Y5 (§12 "Domino" → "Time", ADR 038 decisions
 * 25–28) also the one writer of every play nobody's device sent in a domino
 * game — a computer's seat's, and a seat's whose player is out of time,
 * away or gone —: an act of the kind its driver gives (`play`), never a
 * give or a return. `RoomActController` after an accepted act and
 * `RoomStateController` after a read hand it to `defer()`, so it runs
 * after a response and never inside one; nothing queues or schedules it.
 *
 * 1. Outside any lock it asks the game's driver whether the computer is to
 *    move (`RoomGameDriver::computerTurn()`); a race, a match of two
 *    players, a match that is over and a move due more than
 *    `PATIENCE_MS` from now — a countdown just begun — are left alone, the
 *    last to a later read.
 * 2. One search per game and ply at a time (`Cache::lock`): a second read
 *    that finds the same turn does nothing.
 * 3. It chooses (`computerChoice()`: one of the judge's moves) and waits
 *    until the move is due — `elifba.rooms.computer.think_ms` after the
 *    computer's turn began — so a page draws the player's own move first;
 *    and, when the driver asks it (`least_ms`, a domino game's), no
 *    sooner than that long after the search began, so the moment it stores
 *    never tells how long the search took (ADR 038 decision 7). A turn
 *    the driver marks `locked` — a domino deal's takes (Y13, ADR 038
 *    decision 136) — is chosen at step 4 instead, under the lock.
 * 4. In one transaction under the room row's lock (`RoomLock`) it asks
 *    again, and stores the acts only if the running game is the same and
 *    still stands at that ply with the computer to move and its move due —
 *    the first at that ply and each after it at the next, a domino deal's
 *    takes several at once —: timed by the server's moment under the lock,
 *    as every act is; the room is active, its revision rises once and
 *    `room.changed` goes out after the commit. Anything else writes
 *    nothing.
 */
final readonly class PlayComputerMove
{
    /** A move due later than this is left to a later read. */
    public const int PATIENCE_MS = 5_000;

    /** How long one search holds its game and ply. */
    private const int HELD_SECONDS = 10;

    public function handle(Room $room): void
    {
        $nowMs = RoomClock::nowMs();
        $room = $room->fresh();
        $game = $room !== null && $room->isOpen() ? $room->runningGame($nowMs) : null;

        if ($room === null || $game === null) {
            return;
        }

        $driver = RoomGameDriver::of($game->mechanic);
        $turn = $driver->computerTurn($game, $nowMs);

        if ($turn === null || $turn['due_ms'] - $nowMs > self::PATIENCE_MS) {
            return;
        }

        $held = Cache::lock('room-computer:'.$game->id.':'.$turn['ply'], self::HELD_SECONDS);

        if (! $held->get()) {
            return;
        }

        try {
            // A choice made under the lock is made at the store (ADR 038 decision 136).
            $locked = $turn['locked'] ?? false;
            $choice = $locked ? null : $driver->computerChoice($game, $nowMs);
            // Never sooner than `least_ms` after the search began: its time is not the store's (ADR 038 decision 7).
            $waitMs = max($turn['due_ms'], $nowMs + ($turn['least_ms'] ?? 0)) - RoomClock::nowMs();

            if (! $locked && $choice === null) {
                return;
            }

            if ($waitMs > 0) {
                Sleep::for($waitMs)->milliseconds();
            }

            self::store($room, $game->id, $turn['ply'], $choice);
        } finally {
            $held->release();
        }
    }

    /**
     * @param  non-empty-list<array{kind: RoomActKind, path: list<int|string>|null}>|null  $choice  null: chosen here, under the lock
     */
    private static function store(Room $room, string $gameId, int $ply, ?array $choice): void
    {
        DB::transaction(static function () use ($room, $gameId, $ply, $choice): void {
            $locked = RoomLock::room($room);
            $nowMs = RoomClock::nowMs();
            $game = $locked !== null && $locked->isOpen() ? $locked->runningGame($nowMs) : null;

            if ($locked === null || $game === null || $game->id !== $gameId) {
                return;
            }

            $driver = RoomGameDriver::of($game->mechanic);
            $turn = $driver->computerTurn($game, $nowMs);

            if ($turn === null || $turn['ply'] !== $ply || $nowMs < $turn['due_ms']) {
                return;
            }

            $acts = $choice ?? $driver->computerChoice($game, $nowMs);

            if ($acts === null) {
                return;
            }

            foreach ($acts as $index => $act) {
                $stored = new RoomAct;
                $stored->room_game_id = $game->id;
                $stored->room_player_id = null;
                $stored->kind = $act['kind'];
                $stored->ply = $ply + $index;
                $stored->path = $act['path'];
                $stored->acted_ms = $nowMs;
                $stored->save();
            }

            $locked->last_activity_at = now();
            RoomSignal::raise($locked);
        });
    }
}
