<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomTable;
use LogicException;

/**
 * One hand of domino folded from its deal and its turn acts (docs/
 * architecture.md §12 "Domino", ADR 038 decisions 4, 18, 38; ADR 039
 * decision 12): the line and its ends — the row and, in a game that has
 * one, the telephone and its arms —, each seat's tiles, the boneyard, the
 * seat to move and since when, what followed the latest act by itself,
 * what each side's plays scored, and once it is over how it ended and how
 * it counts. Immutable: a play or a give is a new hand, or null when the
 * judge does not take it. Nothing of it is stored, and it holds tiles no
 * device may see: what a seat may know of it is `DominoView`'s.
 *
 * @phpstan-import-type Placed from DominoRules
 * @phpstan-import-type Arms from DominoRules
 * @phpstan-import-type Play from DominoRules
 * @phpstan-import-type Pair from DominoRules
 * @phpstan-import-type Then from DominoRules
 * @phpstan-import-type Draw from DominoRules
 * @phpstan-import-type Count from DominoVariant
 * @phpstan-import-type Laid from DominoVariant
 *
 * @phpstan-type Event array{seat: int, kind: 'play'|'yield'|'draw'|'pass', tile: DominoTile|null, end: string|null, count: int}
 * @phpstan-type Last array{seat: int, kind: 'play'|'yield', tile: DominoTile|null, end: string|null, stoodIn: bool, then: list<Then>}
 * @phpstan-type Scoring array{pairs: list<Pair>, points: int, lined: bool}
 * @phpstan-type Barred array{tile: DominoTile, end: string, why: string}
 */
final class DominoHand
{
    /** @var list<list<DominoTile>> each seat's tiles, in the order dealt and drawn */
    public private(set) array $tiles;

    /** @var list<DominoTile> the tiles nobody holds, in the order they are drawn */
    public private(set) array $boneyard;

    /** @var list<Placed> the row, from the left end to the right, each tile as it lies */
    public private(set) array $line = [];

    /** The index in `line` of the hand's first tile; null before it. */
    public private(set) ?int $first = null;

    /** The index in `line` of the telephone (ADR 039 T8); null while the hand has none, and in «101» for ever. */
    public private(set) ?int $phone = null;

    /** @var Arms the telephone's arms, `up` and `down`, each from the telephone outwards; empty while the hand has no telephone */
    public private(set) array $arms = [];

    /** The seat that opens: the seat with the right, or its partner after «Sən aç». */
    public private(set) int $opener;

    public private(set) RoomOpenerWhy $why;

    /** The seat to move; null once the hand is over. */
    public private(set) ?int $turn;

    /** When the seat to move began its turn: the act before, or the hand's opening. */
    public private(set) int $sinceMs;

    /** @var list<Event> every play — a tile each —, give, draw and pass of the hand, in order */
    public private(set) array $events = [];

    /** @var Last|null the latest turn act and what followed it by itself */
    public private(set) ?array $last = null;

    /**
     * @var Scoring|null the latest play's tiles at their ends, in the order of the ends, and what it scored —
     *                   as written, once the account has written it; null before the first play and after a give.
     *                   ADR 039 decision 12 has `last` gain the points; `last` keeps «101»'s shape, which two of its
     *                   tests compare whole and decision 13 holds, so they stand here beside it.
     */
    public private(set) ?array $laid = null;

    /**
     * @var array<int, int> each side's points from the plays of the hand, by side, as written (ADR 039 T10); all 0 in
     *                      «101». Decision 18 says «from the ends»: a `5-5` opening is a line of one double's sum, and is among them.
     */
    public private(set) array $scored;

    /** @var array<int, list<DominoTile>> the tiles each seat drew after the latest turn act */
    public private(set) array $drawn = [];

    /**
     * @var Draw|null in a hand taken by hand, while the seat to move holds no play and may draw: how
     *                many places its draw takes, and where what follows the latest play stands
     *                (ADR 038 decision 115); null at every other moment, and always in a dealt hand
     */
    public private(set) ?array $draw = null;

    public private(set) ?RoomHandEnding $ending = null;

    /** Who finished; who made the last play of a blocked or tied hand; a void hand's opener. */
    public private(set) ?int $by = null;

    /** The moment of the hand's last act; null while it is open. */
    public private(set) ?int $endedMs = null;

    /** @var Count|null how the hand counts, once it is over */
    public private(set) ?array $count = null;

    /**
     * @param  DominoVariant<DominoAccount>  $variant
     * @param  int  $number  the hand's number in the game, from 1
     * @param  int  $entitled  the seat that had the right to open, before any «Sən aç»
     * @param  bool  $taken  the tiles are taken by hand: a seat that holds no play draws by its own act (ADR 038 decision 115)
     */
    private function __construct(
        private readonly DominoVariant $variant,
        public readonly RoomTable $table,
        public readonly int $number,
        public readonly DominoDeal $deal,
        public readonly int $entitled,
        public readonly int $opensMs,
        RoomOpenerWhy $why,
        int $sinceMs,
        public readonly bool $taken,
    ) {
        $this->tiles = $deal->hands;
        $this->boneyard = $deal->boneyard;
        $this->opener = $entitled;
        $this->why = $why;
        $this->turn = $entitled;
        $this->sinceMs = $sinceMs;
        $this->scored = array_fill(0, $table->sides(), 0);
    }

    /**
     * A hand dealt and opened at `$opensMs`, its opener asked of the
     * variant (R6–R8): the seat with the right the hand before gave, or
     * the deal's.
     *
     * In a hand taken by hand (`$taken`, ADR 038 decisions 111, 133) the
     * deal is the one the taps made, and the opener's turn begins when it
     * stood (`$sinceMs`), after the hand opened with its first pile.
     *
     * @param  DominoVariant<DominoAccount>  $variant
     * @param  array{0: int|null, 1: RoomOpenerWhy}|null  $right  the hand before's `next()`; null for a game's first hand
     * @param  int|null  $sinceMs  when the opener's turn begins: the opening, unless the deal stood later
     */
    public static function open(DominoVariant $variant, DominoDeal $deal, int $number, ?array $right, int $opensMs, ?int $sinceMs = null, bool $taken = false): self
    {
        [$seat, $why] = $variant->opener($deal, $right);

        return new self($variant, $deal->table, $number, $deal, $seat, $opensMs, $why, $sinceMs ?? $opensMs, $taken);
    }

    /**
     * The number open at each end, by name, in the order of the ends; none
     * before the first tile.
     *
     * @return array<string, int>
     */
    public function ends(): array
    {
        return DominoRules::ends($this->line, $this->phone, $this->arms);
    }

    /**
     * What each end counts, by name (ADR 039 T9).
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        return DominoRules::counts($this->line, $this->phone, $this->arms);
    }

    /** The ends' sum as the line stands (ADR 039 T9). */
    public function sum(): int
    {
        return DominoRules::sum($this->line, $this->phone, $this->arms);
    }

    /**
     * The plays of the seat to move, in the order it holds its tiles — one
     * tile each, at each end listed for it that the variant allows; none
     * once the hand is over.
     *
     * @return list<Play>
     */
    public function legal(): array
    {
        if ($this->turn === null) {
            return [];
        }

        return $this->playsFor($this->tiles[$this->turn]);
    }

    /**
     * The ends each tile of the seat to move fits and may not go to, and
     * why (ADR 039 T13, T14): in the order it holds its tiles, then of the
     * ends; none once the hand is over, and none in «101».
     *
     * @return list<Barred>
     */
    public function barred(): array
    {
        $ends = $this->ends();

        if ($this->turn === null || $ends === []) {
            return [];
        }

        $held = $this->tiles[$this->turn];
        $barred = [];

        foreach (DominoRules::plays($held, $ends, [], $this->marks()) as $play) {
            foreach ($play['ends'] as $end) {
                $why = $this->variant->allows($this->line, $this->phone, $this->arms, count($held), $play['tile'], $end);

                if ($why !== true) {
                    $barred[] = ['tile' => $play['tile'], 'end' => $end, 'why' => $why];
                }
            }
        }

        return $barred;
    }

    /**
     * The plays of several tiles at once the seat to move may make (ADR 039
     * T12), each its tiles at their ends in the order of the ends; none
     * once the hand is over, and none in «101».
     *
     * @return list<list<Laid>>
     */
    public function together(): array
    {
        return $this->turn === null ? [] : $this->variant->together($this->line, $this->phone, $this->arms, $this->legal());
    }

    /** Whether the seat to move may give the opening to its partner (R9). */
    public function mayGive(): bool
    {
        return $this->turn !== null && $this->variant->mayGive($this);
    }

    /** Whether the boneyard is shut by the line (R13). */
    public function closed(): bool
    {
        return $this->variant->closed($this->table, $this->line, $this->phone, $this->arms);
    }

    /** The tiles in the boneyard that may still be drawn (R12). */
    public function drawable(): int
    {
        return $this->closed() ? 0 : max(0, count($this->boneyard) - $this->variant->reserve());
    }

    /** The pips a seat's tiles count (R16). */
    public function pips(int $seat): int
    {
        return $this->variant->pips($this->tiles[$seat]);
    }

    /**
     * The seat to move puts a tile at an end: `$end` null for the hand's
     * first tile. Null when the judge does not take it — no turn, a tile
     * the seat does not hold, an end it does not fit, an end named for the
     * first tile or none for a later one. Then the hand is finished (R15),
     * void (R5), or what follows by itself is folded in (decision 18).
     */
    public function play(DominoTile $tile, ?string $end, int $atMs, bool $stoodIn): ?self
    {
        return $this->lay([['tile' => $tile, 'end' => $end]], $atMs, $stoodIn);
    }

    /**
     * The seat to move makes a play: one tile at an end (`play()`), or
     * several doubles at their ends as one play (ADR 039 T12, decision 9)
     * — exactly one of `together()`, its tiles in the order of the ends.
     * Null when the judge does not take it. Each tile goes to the line in
     * the order given, the telephone named at the play that covers a
     * double's second side (T8); the play's points are asked of the
     * variant (T10, T11), counted once, after the last tile; then the hand
     * is void, stops at a play that wins the game — nothing follows it and
     * nobody is to move, its last tile or not (T26, ADR 039 decision 28) —,
     * is finished, or what follows by itself is folded in.
     *
     * @param  list<Pair>  $pairs
     */
    public function lay(array $pairs, int $atMs, bool $stoodIn): ?self
    {
        $seat = $this->turn;

        if ($seat === null || $pairs === []) {
            return null;
        }

        if (count($pairs) === 1) {
            ['tile' => $tile, 'end' => $end] = $pairs[0];
            $play = null;

            foreach ($this->legal() as $legal) {
                if ($legal['tile'] === $tile) {
                    $play = $legal;
                }
            }

            if ($play === null || ($play['ends'] === [] ? $end !== null : ! in_array($end, $play['ends'], true))) {
                return null;
            }
        } elseif (! in_array($pairs, $this->together(), true)) {
            return null;
        }

        $next = clone $this;
        $laid = [];

        foreach ($pairs as ['tile' => $tile, 'end' => $end]) {
            $next->first = $next->line === [] ? 0 : ($end === DominoTile::LEFT ? (int) $next->first + 1 : $next->first);
            ['line' => $next->line, 'phone' => $next->phone, 'arms' => $next->arms] = DominoRules::lay($next->line, $next->phone, $next->arms, $tile, $end, $this->variant->arms());
            $next->events[] = ['seat' => $seat, 'kind' => 'play', 'tile' => $tile, 'end' => $end, 'count' => 1];
            $laid[] = $tile;
        }

        $next->tiles[$seat] = array_values(array_filter($this->tiles[$seat], static fn (DominoTile $held): bool => ! in_array($held, $laid, true)));
        $next->sinceMs = $atMs;
        $next->drawn = [];
        $then = [];

        if ($next->tiles[$seat] !== [] && $this->line === [] && $this->variant->void($this->table, $next->opener, $next->line[0]['tile'], $next->tiles)) {
            $next->finish(RoomHandEnding::Void, $seat, $atMs);
        }

        $score = $this->variant->points($next->line, $next->phone, $next->arms, $next->number, $next->ending === RoomHandEnding::Void);

        if ($next->ending !== null) {
            // Void: nothing follows.
        } elseif ($score['wins']) {
            // ADR 039 T26, reading 19, as amended (Y9): the play ends the game at
            // once — nothing follows it by itself, nobody is to move, and the hand
            // is neither finished nor counted, though it was the seat's last tile.
            $next->turn = null;
        } elseif ($next->tiles[$seat] === []) {
            $next->finish(RoomHandEnding::Finished, $seat, $atMs);
        } else {
            $follow = DominoRules::follow(
                $next->tiles,
                $next->boneyard,
                $next->ends(),
                $next->closed(),
                $seat,
                $this->variant->drawSize(),
                $this->variant->reserve(),
                static fn (array $held): bool => $next->playsFor($held) !== [],
                $this->taken,
            );
            $next->tiles = $follow['tiles'];
            $next->boneyard = $follow['boneyard'];
            $next->drawn = $follow['drawn'];
            $next->draw = $follow['draw'];
            $then = $follow['then'];

            foreach ($then as $step) {
                if ($step['drew'] > 0) {
                    $next->events[] = ['seat' => $step['seat'], 'kind' => 'draw', 'tile' => null, 'end' => null, 'count' => $step['drew']];
                }

                if ($step['passed']) {
                    $next->events[] = ['seat' => $step['seat'], 'kind' => 'pass', 'tile' => null, 'end' => null, 'count' => 0];
                }
            }

            $next->turn = $follow['turn'];

            if ($follow['turn'] === null) {
                $next->finish(RoomHandEnding::Blocked, $seat, $atMs);
            }
        }

        $next->scored[$this->table->sideOf($seat)] += $score['points'];
        $next->laid = ['pairs' => $pairs, 'points' => $score['points'], 'lined' => $score['lined']];
        $next->last = ['seat' => $seat, 'kind' => 'play', 'tile' => $pairs[0]['tile'], 'end' => $pairs[0]['end'], 'stoodIn' => $stoodIn, 'then' => $then];

        return $next;
    }

    /**
     * The seat to move, to draw, takes the tiles under the places it tapped
     * (ADR 038 decisions 115–116): they go to the front of the boneyard in
     * the order named, the judge takes its own step — exactly them —, and
     * what follows the latest play goes on from that seat: it plays, is to
     * draw again, or passes, and so round the table to a seat that can
     * play, one that is to draw, or the end of a blocked hand (decision
     * 137). Null when the judge does not take it: the seat is not to draw,
     * or the tiles are not as many as its draw takes, distinct and of the
     * boneyard. A turn's draws are one `draw` event, as a dealt hand's
     * (decision 139).
     *
     * @param  list<DominoTile>  $tiles  in the order their places were named
     */
    public function drew(array $tiles, int $atMs): ?self
    {
        $seat = $this->turn;
        $draw = $this->draw;
        $last = $this->last;

        if ($seat === null || $draw === null || $last === null || count($tiles) !== $draw['take'] || count(array_unique(DominoTile::names($tiles))) !== count($tiles)) {
            return null;
        }

        foreach ($tiles as $tile) {
            if (! in_array($tile, $this->boneyard, true)) {
                return null;
            }
        }

        $next = clone $this;
        $follow = DominoRules::drew(
            $this->tiles,
            [...$tiles, ...array_values(array_filter($this->boneyard, static fn (DominoTile $tile): bool => ! in_array($tile, $tiles, true)))],
            $this->ends(),
            $this->closed(),
            $seat,
            $draw,
            $this->variant->drawSize(),
            $this->variant->reserve(),
            static fn (array $held): bool => $next->playsFor($held) !== [],
        );
        $next->tiles = $follow['tiles'];
        $next->boneyard = $follow['boneyard'];
        $next->drawn = $follow['drawn'];
        $next->draw = $follow['draw'];
        $next->turn = $follow['turn'];
        $next->sinceMs = $atMs;

        $events = $next->events;
        $latest = $events[count($events) - 1] ?? null;

        if ($latest !== null && $latest['kind'] === 'draw' && $latest['seat'] === $seat) {
            $events[count($events) - 1] = [...$latest, 'count' => $latest['count'] + count($tiles)];
        } else {
            $events[] = ['seat' => $seat, 'kind' => 'draw', 'tile' => null, 'end' => null, 'count' => count($tiles)];
        }

        foreach (array_slice($follow['then'], count($draw['then'])) as $step) {
            if ($step['passed']) {
                $events[] = ['seat' => $step['seat'], 'kind' => 'pass', 'tile' => null, 'end' => null, 'count' => 0];
            }
        }

        $next->events = $events;
        $next->last = [...$last, 'then' => $follow['then']];

        if ($follow['turn'] === null) {
            $next->finish(RoomHandEnding::Blocked, $last['seat'], $atMs);
        }

        return $next;
    }

    /**
     * «Sən aç» (R9): the seat to move gives the opening to its partner, who
     * opens with any tile. Null when it may not.
     */
    public function give(int $atMs, bool $stoodIn = false): ?self
    {
        $seat = $this->turn;
        $partner = $seat === null ? null : $this->table->partnerOf($seat);

        if ($seat === null || $partner === null || ! $this->mayGive()) {
            return null;
        }

        $next = clone $this;
        $next->opener = $partner;
        $next->why = RoomOpenerWhy::Given;
        $next->turn = $partner;
        $next->sinceMs = $atMs;
        $next->drawn = [];
        $next->events[] = ['seat' => $seat, 'kind' => 'yield', 'tile' => null, 'end' => null, 'count' => 0];
        $next->last = ['seat' => $seat, 'kind' => 'yield', 'tile' => null, 'end' => null, 'stoodIn' => $stoodIn, 'then' => []];
        $next->laid = null;

        return $next;
    }

    /**
     * The hand with the latest play's points as the account wrote them —
     * the 300 line may write less of a `5-5` opening than it scored (ADR
     * 039 T24); `laid` and the side's `scored` then say what was written.
     */
    public function written(int $points): self
    {
        $laid = $this->laid ?? throw new LogicException('Only a play has points.');
        $side = $this->table->sideOf($this->last['seat'] ?? throw new LogicException('A play has a seat.'));
        $next = clone $this;
        $next->scored[$side] += $points - $laid['points'];
        $next->laid = [...$laid, 'points' => $points];

        return $next;
    }

    public function over(): bool
    {
        return $this->ending !== null;
    }

    /**
     * The plays a seat holding `$held` may make on this line, in the order
     * it holds them: the openings before the first tile, then each tile at
     * each end listed for it that the variant allows (ADR 039 decision 10,
     * T13, T14) — a seat whose every fitting tile is refused holds none
     * (reading 13). What follows a play asks it of each seat in turn.
     *
     * @param  list<DominoTile>  $held
     * @return list<Play>
     */
    public function playsFor(array $held): array
    {
        $ends = $this->ends();

        if ($ends === []) {
            return DominoRules::plays($held, [], $this->variant->openings($this));
        }

        $plays = [];

        foreach (DominoRules::plays($held, $ends, [], $this->marks()) as $play) {
            $allowed = array_values(array_filter($play['ends'], fn (string $end): bool => $this->variant->allows($this->line, $this->phone, $this->arms, count($held), $play['tile'], $end) === true));

            if ($allowed !== []) {
                $plays[] = ['tile' => $play['tile'], 'ends' => $allowed];
            }
        }

        return $plays;
    }

    /**
     * Each end's mark, by name (ADR 039 decision 10).
     *
     * @return array<string, int|string>
     */
    private function marks(): array
    {
        return $this->variant->marks($this->line, $this->phone, $this->arms);
    }

    private function finish(RoomHandEnding $ending, int $by, int $atMs): void
    {
        $this->turn = null;
        $this->by = $by;
        $this->endedMs = $atMs;
        $this->ending = $ending;
        $this->count = $this->variant->count($this->table, $ending, $by, $this->tiles);

        if ($this->count['tied']) {
            $this->ending = RoomHandEnding::Tied;
        }
    }
}
