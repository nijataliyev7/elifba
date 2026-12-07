<?php

namespace App\Domain\Rooms\Support\Domino;

/**
 * One act of a domino game as `DominoGame` replays it (docs/architecture.md
 * §12 "Domino", ADR 038 decisions 16–17): a `room_acts` row of kind
 * `play`, `yield` or `back` — what was done, at which ply, a play's tile
 * and end as stored, and when the server received it.
 *
 * A turn act names no seat: whose it is follows from the game — the seat
 * to move at its ply (decision 17). What the replay needs of its sender is
 * whether a device sent it or the server played it (`stoodIn`: a row
 * without a player). A `back` is no turn: it names the seat whose player
 * came back. Passing is never an act; neither is a presence — a seat whose
 * player left, or the computer's — which the replay is given beside the
 * acts.
 *
 * From Y13, in a game taken by hand (§12 "Tiles taken face down", ADR 038
 * decisions 110, 115, 121), a `take` — a place of the pile at the deal,
 * naming its seat: the sender's, or the one a server's row names — and a
 * `draw` — the places the seat to move tapped, in the order tapped; whose
 * draw it is follows from the game, as a play's does. Drawing is an act
 * only there: in a dealt game it follows by itself.
 */
final readonly class DominoAct
{
    public const string PLAY = 'play';

    public const string YIELD = 'yield';

    public const string BACK = 'back';

    public const string TAKE = 'take';

    public const string DRAW = 'draw';

    /** «Növbəti əl»: a seat says it in the pause after a hand (ADR 038 decision 148). */
    public const string NEXT = 'next';

    /**
     * @param  'play'|'yield'|'back'|'take'|'draw'|'next'  $kind
     * @param  int  $ply  the acts that moved the game before it (ADR 038 decision 121); for a `back`, the game's ply then
     * @param  list<string>|null  $path  a play's `[tile]` for a hand's first tile, else `[tile, end]` — in «Telefon 365» or the pairs of several doubles one after another (ADR 039 decision 9) —, as stored; null for the other kinds
     * @param  int|null  $seat  a `back`'s seat, a `take`'s, a `next`'s; null for a turn act
     * @param  bool  $stoodIn  a turn act or a take the server made: no device sent it
     * @param  list<int>  $places  a `take`'s place, a `draw`'s places in the order named; none for the other kinds
     */
    public function __construct(
        public string $kind,
        public int $ply,
        public ?array $path,
        public ?int $seat,
        public bool $stoodIn,
        public int $actedMs,
        public array $places = [],
    ) {}

    /**
     * A play as stored, from a device, or the server's for the seat to move.
     *
     * @param  list<string>  $path
     */
    public static function play(int $ply, array $path, int $actedMs, bool $stoodIn = false): self
    {
        return new self(self::PLAY, $ply, $path, null, $stoodIn, $actedMs);
    }

    /** «Sən aç», from the device of the seat with the right. */
    public static function yield(int $ply, int $actedMs): self
    {
        return new self(self::YIELD, $ply, null, null, false, $actedMs);
    }

    /** A place of the pile taken at the deal for a seat, by its device or by the server. */
    public static function take(int $ply, int $place, int $seat, int $actedMs, bool $stoodIn = false): self
    {
        return new self(self::TAKE, $ply, null, $seat, $stoodIn, $actedMs, [$place]);
    }

    /**
     * The places of «Bazar» the seat to move draws, by its device or by the server.
     *
     * @param  list<int>  $places
     */
    public static function draw(int $ply, array $places, int $actedMs, bool $stoodIn = false): self
    {
        return new self(self::DRAW, $ply, null, null, $stoodIn, $actedMs, $places);
    }

    /** «Oyuna qayıt», for a seat that was away. */
    /** A seat's «Növbəti əl» in the pause after a hand, at the game's ply (ADR 038 decision 148). */
    public static function next(int $seat, int $ply, int $actedMs): self
    {
        return new self(self::NEXT, $ply, null, $seat, false, $actedMs);
    }

    public static function back(int $seat, int $ply, int $actedMs): self
    {
        return new self(self::BACK, $ply, null, $seat, false, $actedMs);
    }
}
