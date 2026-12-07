<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Enums\RoomTable;
use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * A game of domino replayed from its start facts and its acts at a moment
 * (docs/architecture.md §12 "Domino", ADR 038 decisions 20, 23–27): every
 * hand's deal, line, ends and count, each seat's tiles, the seat to move
 * and since when, what followed each act by itself, the phase, the account,
 * who opens, the outcome. Pure — nothing it says is stored, and every
 * reader goes through it.
 *
 * Time: the first hand opens at `started_ms` — until then the phase is
 * `countdown` —, each later one `reveal_ms` after the last act of the hand
 * before — until then `sheet` —, or sooner, at the `next` («Növbəti əl»)
 * that completed the seats the pause waits for (ADR 038 decision 148) —,
 * and a hand that brings a side to the
 * target ends the game at that act, with no pause. The seat to move began
 * its turn at `since_ms` and its flag is `since_ms + turn_ms`; nothing is
 * lost at the flag, where the server plays the turn for the seat. The host's
 * end (`ended_ms`) ends the game without a result.
 *
 * An act the server would not have taken is passed over, so a replay never
 * depends on its input having been checked: a turn act outside the phase
 * `play` or at another ply; one a device sent at or after the flag; a play
 * the judge does not take; a give that is not the seat's to make or that
 * no device sent; a `back` for a seat that is not away. A play the server
 * made is taken whenever it came: its writer checked it under the room's
 * lock against the presence of that moment, which the replay is not given.
 *
 * Points (ADR 039 decision 12): a play that scores is written to its
 * side's account at once (`DominoAccount::scored()`), and after every turn
 * act the account is asked whether the game is won — a play that wins it
 * there wins it before its hand is counted (T26), and the game then has no
 * sheet; in «101», whose plays score nothing, only a hand's end does.
 *
 * Away (decision 26): a present player's seat is away while its last
 * `$awayAfter` turns were all played for it and no `back` came after them.
 * The turns are counted over the whole game, across hands, as `ply` is,
 * and a `back` is taken in any phase of a live game (ADR 038 decision 72).
 *
 * Taken by hand (Y13, ADR 038 decisions 108–140; `$dealMs` set): a hand
 * opens with its pile laid face down (`DominoPile`) and the phase `deal`,
 * in which the seats take their seven by `take` acts until the deal's flag
 * (`$dealMs` after the laying; the server's takes whenever they came); a
 * deal R4 throws is open for half the pause between hands, and the next
 * try's pile is laid; a deal that stands opens the hand at the last take,
 * its opener found from the hands as taken. In the play a seat that holds
 * no play and may draw is to draw (`DominoHand::$draw`) and draws by a
 * `draw` act naming free places. `ply` counts every act that moved the game
 * — takes, draws, plays and gives (decision 121). A dealt game (`$dealMs`
 * null) takes no take and no draw, and replays as it always did.
 *
 * @template TAccount of DominoAccount = DominoLedger
 *
 * @phpstan-import-type Play from DominoRules
 * @phpstan-import-type Line from DominoAccount
 * @phpstan-import-type Laid from DominoVariant
 * @phpstan-import-type Barred from DominoHand
 */
final class DominoGame
{
    /** How many deals of one hand R4 may throw before the source is taken for broken. */
    private const int TRIES = 1000;

    /** @var list<DominoHand> every hand dealt so far, in order; the last is open or was last */
    public private(set) array $hands = [];

    /** @var array<int, list<Line>> each ended hand's lines of the account, by the hand's number */
    public private(set) array $lines = [];

    /** @var TAccount */
    public private(set) DominoAccount $ledger;

    /** The acts that moved the game over its whole length: plays and gives, and in a game taken by hand takes and draws. */
    public private(set) int $ply = 0;

    /** The latest pile laid, in a game taken by hand: the one being taken from, or the last hand's (decision 108); null before the first and in a dealt game. */
    public private(set) ?DominoPile $pile = null;

    /** When the hand being dealt laid its first pile: its `opens_ms` (decision 133). */
    private int $dealOpensMs = 0;

    public private(set) RoomDominoPhase $phase = RoomDominoPhase::Countdown;

    /** The side that has won; null without one. */
    public private(set) ?int $winner = null;

    /** The game was won by a play, before its hand was counted (ADR 039 T26, reading 19): it has no sheet. */
    public private(set) bool $knockout = false;

    /** The host ended the game, or the room closed under it: over without a result. */
    public private(set) bool $stopped = false;

    /** When the game ended; null while it is live. */
    public private(set) ?int $overMs = null;

    /** @var array<int, int> each seat's turns played for it since its player's own last turn or `back` */
    private array $streaks;

    /** @var array<int, true> the seats that said «Növbəti əl» in the pause after the hand that ended (decision 148) */
    private array $goneOn = [];

    /** When the seats the pause waited for had all said «Növbəti əl»: the next hand opens then; null otherwise. */
    private ?int $goneOnMs = null;

    /**
     * @param  DominoVariant<TAccount>  $variant
     * @param  Closure(int, int): DominoDeal  $deals
     * @param  list<RoomSeatStanding>  $presence
     * @param  (Closure(int, int): string)|null  $salts
     */
    private function __construct(
        private readonly DominoVariant $variant,
        public readonly RoomTable $table,
        private readonly Closure $deals,
        private readonly array $presence,
        /** When the first hand opens: the end of the countdown. */
        public readonly int $startsMs,
        public readonly int $turnMs,
        public readonly int $revealMs,
        private readonly int $awayAfter,
        /** A deal's time in a game taken by hand; null: the game is dealt by the server (ADR 038 decision 120). */
        public readonly ?int $dealMs,
        private readonly ?Closure $salts,
    ) {
        $this->ledger = $variant->ledger($table->sides());
        $this->streaks = array_fill(0, $table->seats(), 0);
    }

    /**
     * @template T of DominoAccount
     *
     * @param  DominoVariant<T>  $variant
     * @param  Closure(int, int): DominoDeal  $deals  the deal of a hand (numbered from 1) at a try (from 0): `DominoDeal::source()` for a game's seed, or set by hand in a test
     * @param  list<RoomSeatStanding>  $presence  each seat's presence now: `playing` (a present player), `left` (its player left or was removed) or `computer` (nobody holds it)
     * @param  int  $startedMs  when the first hand opens
     * @param  int  $turnMs  a turn's time, the game's level
     * @param  int  $revealMs  the pause between hands
     * @param  int  $awayAfter  the turns played for a seat in a row that make it away
     * @param  int|null  $endedMs  the host ended the game, or the room closed under it
     * @param  list<DominoAct>  $acts  in the order they were received
     * @param  int|null  $dealMs  a deal's time: the game's tiles are taken by hand (ADR 038 decision 120); null: dealt by the server
     * @param  (Closure(int, int): string)|null  $salts  each pile's salt, by hand and try (`DominoPile::salts()`), for a game taken by hand
     * @return self<T>
     */
    public static function replay(
        DominoVariant $variant,
        RoomTable $table,
        Closure $deals,
        array $presence,
        int $startedMs,
        int $turnMs,
        int $revealMs,
        int $awayAfter,
        ?int $endedMs,
        array $acts,
        int $nowMs,
        ?int $dealMs = null,
        ?Closure $salts = null,
    ): self {
        if (count($presence) !== $table->seats() || in_array(RoomSeatStanding::Away, $presence, true)) {
            throw new InvalidArgumentException('A presence for each seat: playing, left or computer.');
        }

        if ($dealMs !== null && $salts === null) {
            throw new InvalidArgumentException('A game taken by hand salts its piles.');
        }

        $game = new self($variant, $table, $deals, $presence, $startedMs, $turnMs, $revealMs, $awayAfter, $dealMs, $salts);

        foreach ($acts as $act) {
            if ($act->actedMs > $nowMs || ($endedMs !== null && $endedMs < $act->actedMs)) {
                break;
            }

            $game->advance($act->actedMs);
            $game->take($act);

            if ($game->overMs !== null) {
                break;
            }
        }

        if ($game->overMs === null) {
            if ($endedMs !== null && $endedMs <= $nowMs) {
                $game->advance($endedMs);
                $game->stopped = true;
                $game->overMs = $endedMs;
            } else {
                $game->advance($nowMs);
            }
        }

        $hand = $game->hand();
        $game->phase = match (true) {
            $game->overMs !== null => RoomDominoPhase::Over,
            $game->dealing() !== null => RoomDominoPhase::Deal,
            $hand === null => RoomDominoPhase::Countdown,
            $hand->over() => RoomDominoPhase::Sheet,
            default => RoomDominoPhase::Play,
        };

        return $game;
    }

    /** The hand that is open, or was last; null before the first opens. In the phase `deal`, the hand before the one being dealt. */
    public function hand(): ?DominoHand
    {
        return $this->hands === [] ? null : $this->hands[count($this->hands) - 1];
    }

    /** Whether the game's tiles are taken by hand (ADR 038 decision 120). */
    public function byHand(): bool
    {
        return $this->dealMs !== null;
    }

    /**
     * The pile of the hand being dealt — while its seats take, and in the
     * pause after a deal R4 threw —; null once its deal stood, and in a
     * dealt game. Also at the end of a game stopped in a deal (decision 134).
     */
    public function dealing(): ?DominoPile
    {
        return $this->pile !== null && $this->pile->hand > count($this->hands) ? $this->pile : null;
    }

    /**
     * Whether the latest pile is open — every place's tile and the salt
     * sent to every viewer (decision 119): its hand is over, R4 threw its
     * deal, or the game is over.
     */
    public function pileOpen(): bool
    {
        $pile = $this->pile;

        if ($pile === null) {
            return false;
        }

        return $pile->thrown !== null || $this->overMs !== null || ($this->dealing() === null && $this->hand()?->over() === true);
    }

    /** The deal's flag while its seats take (decision 113): when the pile was laid, and the deal's time; null otherwise. */
    public function dealUntilMs(): ?int
    {
        $pile = $this->phase === RoomDominoPhase::Deal ? $this->dealing() : null;

        return $pile === null || $pile->complete() ? null : $pile->laidMs + (int) $this->dealMs;
    }

    /** When the next try's pile is laid after a deal R4 threw (decision 140) — or would have been, in a game stopped in that pause; null otherwise. */
    public function thrownUntilMs(): ?int
    {
        $pile = $this->dealing();

        return $pile?->thrown === null ? null : (int) $pile->completeMs + intdiv($this->revealMs, 2);
    }

    /**
     * Who opens the hand being dealt, as far as the rules know before its
     * deal stands (decision 133): the seat the hand before gave the right
     * to, and why — or null and the rule the deal is asked first.
     *
     * @return array{0: int|null, 1: RoomOpenerWhy}
     */
    public function dealOpener(): array
    {
        $before = $this->hand();
        $right = $before === null ? null : $this->variant->next($before, $this->ledger->anyOpen());

        return $right ?? [null, $this->variant->askedFirst()];
    }

    /** When the hand being dealt laid its first pile (decision 133). */
    public function dealOpensMs(): int
    {
        return $this->dealOpensMs;
    }

    /** How many tiles a seat holds: in a deal, the places it took. */
    public function held(int $seat): int
    {
        $dealing = $this->dealing();

        return $dealing !== null ? $dealing->held($seat) : count($this->hand()->tiles[$seat] ?? []);
    }

    /**
     * The seat to move and how many places its draw takes, while it is to
     * draw (decisions 115, 132); null otherwise.
     *
     * @return array{seat: int, take: int}|null
     */
    public function drawing(): ?array
    {
        $seat = $this->turn();
        $draw = $seat === null ? null : $this->hand()?->draw;

        return $seat === null || $draw === null ? null : ['seat' => $seat, 'take' => $draw['take']];
    }

    /**
     * When the server is to take places at the deal (decisions 113, 136):
     * `$thinkMs` after the last present seat that is not away took its
     * seventh — after the laying, when no seat is one — while a seat it
     * plays is short, and the deal's flag while any seat is; null outside
     * the phase `deal`, after a deal is complete and in a dealt game.
     */
    public function serverTakesFrom(int $thinkMs): ?int
    {
        $pile = $this->phase === RoomDominoPhase::Deal ? $this->dealing() : null;
        $flag = $this->dealUntilMs();

        if ($pile === null || $flag === null) {
            return null;
        }

        $players = $this->playersFirst($pile);

        return $players === null ? $flag : min($flag, $players + $thinkMs);
    }

    /**
     * How many places the server takes for each seat at `$atMs` in the
     * phase `deal` (decision 136): for the seats it plays once the players
     * are done, and at the flag for every seat short; by seat, in the order
     * of the seats.
     *
     * @return array<int, int>
     */
    public function serverTakes(int $atMs, int $thinkMs): array
    {
        $pile = $this->phase === RoomDominoPhase::Deal ? $this->dealing() : null;
        $flag = $this->dealUntilMs();

        if ($pile === null || $flag === null) {
            return [];
        }

        $players = $this->playersFirst($pile);
        $takes = [];

        foreach (array_keys($this->presence) as $seat) {
            $short = RoomTable::HAND - $pile->held($seat);
            $served = $this->standing($seat) !== RoomSeatStanding::Playing && $players !== null && $atMs >= $players + $thinkMs;

            if ($short > 0 && ($atMs >= $flag || $served)) {
                $takes[$seat] = $short;
            }
        }

        return $takes;
    }

    /**
     * When the players of a deal were done, while a seat the server plays is
     * still short: the moment the last present seat that is not away took
     * its seventh — the laying, when no seat is one —; null while such a
     * seat is short, or no seat the server plays is.
     */
    private function playersFirst(DominoPile $pile): ?int
    {
        $done = $pile->laidMs;
        $waiting = false;

        foreach (array_keys($this->presence) as $seat) {
            $short = $pile->held($seat) < RoomTable::HAND;

            if ($this->standing($seat) === RoomSeatStanding::Playing) {
                if ($short) {
                    return null;
                }

                $done = max($done, $pile->doneMs[$seat] ?? $done);
            } elseif ($short) {
                $waiting = true;
            }
        }

        return $waiting ? $done : null;
    }

    /** The seat to move while a hand is played; null otherwise. */
    public function turn(): ?int
    {
        return $this->phase === RoomDominoPhase::Play ? $this->hand()?->turn : null;
    }

    /** When the seat to move began its turn; null outside the phase `play`. */
    public function sinceMs(): ?int
    {
        return $this->phase === RoomDominoPhase::Play ? $this->hand()?->sinceMs : null;
    }

    /** When the seat to move's time runs out (decision 23); null outside the phase `play`. */
    public function flagMs(): ?int
    {
        $since = $this->sinceMs();

        return $since === null ? null : $since + $this->turnMs;
    }

    /**
     * The plays of the seat to move while a hand is played; none otherwise.
     *
     * @return list<Play>
     */
    public function legal(): array
    {
        return $this->phase === RoomDominoPhase::Play ? ($this->hand()?->legal() ?? []) : [];
    }

    /**
     * The plays of several doubles the seat to move may make while a hand
     * is played (ADR 039 T12); none otherwise.
     *
     * @return list<list<Laid>>
     */
    public function together(): array
    {
        return $this->phase === RoomDominoPhase::Play ? ($this->hand()?->together() ?? []) : [];
    }

    /**
     * The ends the seat to move's tiles fit and may not go to, and why,
     * while a hand is played (ADR 039 T13, T14); none otherwise.
     *
     * @return list<Barred>
     */
    public function barred(): array
    {
        return $this->phase === RoomDominoPhase::Play ? ($this->hand()?->barred() ?? []) : [];
    }

    /** Whether the seat to move may give the opening to its partner now (R9). */
    public function mayGive(): bool
    {
        return $this->phase === RoomDominoPhase::Play && $this->hand()?->mayGive() === true;
    }

    /** Whether a seat is away (decision 26). */
    public function away(int $seat): bool
    {
        return $this->presence[$seat] === RoomSeatStanding::Playing && $this->streaks[$seat] >= $this->awayAfter;
    }

    /** How a seat stands: its presence, or away. */
    public function standing(int $seat): RoomSeatStanding
    {
        return $this->away($seat) ? RoomSeatStanding::Away : $this->presence[$seat];
    }

    /**
     * When the server is to play the seat to move's turn (decision 28): a
     * computer's seat, a seat whose player left and an away seat `$thinkMs`
     * after the turn began, any other at its flag; null outside the phase
     * `play`.
     */
    public function serverPlaysFrom(int $thinkMs): ?int
    {
        $seat = $this->turn();
        $since = $this->sinceMs();

        if ($seat === null || $since === null) {
            return null;
        }

        return $this->standing($seat) === RoomSeatStanding::Playing ? $since + $this->turnMs : $since + $thinkMs;
    }

    /**
     * The hand whose sheet is shown — the one that just ended — in the
     * phases `sheet` and `over`; null when the game was stopped inside a
     * hand or before the first, and when a play won it before its hand was
     * counted (ADR 039 reading 19).
     */
    public function sheet(): ?DominoHand
    {
        $hand = $this->hand();

        return ! $this->knockout && $this->phase !== RoomDominoPhase::Play && $this->dealing() === null && $hand !== null && $hand->over() ? $hand : null;
    }

    /** When the next hand opens, in the phase `sheet`; null otherwise. */
    public function untilMs(): ?int
    {
        $hand = $this->phase === RoomDominoPhase::Sheet ? $this->hand() : null;

        return $hand === null ? null : $this->opensAfter($hand);
    }

    /** When the hand after `$hand`, which is over, opens: the end of the pause, or the `next` that ended it sooner (decision 148). */
    private function opensAfter(DominoHand $hand): ?int
    {
        return $hand->endedMs === null ? null : ($this->goneOnMs ?? $hand->endedMs + $this->revealMs);
    }

    /**
     * The seats the pause after a hand waits for, in the order of the
     * seats (decision 148): every seat a player holds — whether or not it is
     * present now, which a replay is not given for a past moment — that is
     * not away by its own turns; never a computer's.
     *
     * @return list<int>
     */
    public function awaited(): array
    {
        return array_values(array_filter(
            array_keys($this->presence),
            fn (int $seat): bool => $this->presence[$seat] !== RoomSeatStanding::Computer && $this->streaks[$seat] < $this->awayAfter,
        ));
    }

    /**
     * «Növbəti əl» in the pause after a hand that another follows: the
     * seats that said it and the seats the pause waits for; null at every
     * other moment.
     *
     * @return array{by: list<int>, awaited: list<int>}|null
     */
    public function goingOn(): ?array
    {
        if ($this->next() === null) {
            return null;
        }

        $by = array_keys($this->goneOn);
        sort($by);

        return ['by' => $by, 'awaited' => $this->awaited()];
    }

    /** Whether a seat may say «Növbəti əl» now, naming `$ply` (decision 148). */
    public function mayGoOn(int $seat, ?int $ply): bool
    {
        return $this->next() !== null && $ply === $this->ply && ! isset($this->goneOn[$seat]) && in_array($seat, $this->awaited(), true);
    }

    /**
     * Who opens the next hand, in the phase `sheet`: a seat, or null while
     * the next deal decides it, and why (R6–R8); null otherwise — and so
     * null on the sheet of a game that is over, which no hand follows (ADR
     * 038 decision 66).
     *
     * @return array{0: int|null, 1: RoomOpenerWhy}|null
     */
    public function next(): ?array
    {
        $hand = $this->hand();

        return $this->phase === RoomDominoPhase::Sheet && $hand !== null ? $this->variant->next($hand, $this->ledger->anyOpen()) : null;
    }

    /** A dry win (R26); in «Telefon 365» a double win (ADR 039 T28). */
    public function dry(): bool
    {
        return $this->winner !== null && $this->ledger->dry();
    }

    /** The tiles of the boneyard that are never drawn. */
    public function reserve(): int
    {
        return $this->variant->reserve();
    }

    public function target(): int
    {
        return $this->variant->target();
    }

    /**
     * What one seat has seen of the hand open or last (decision 54): its
     * own tiles, the line with its telephone and arms, every seat's count
     * of tiles and the boneyard's, every play, give, draw and pass by seat,
     * its own plays in its turn, the account and the game's rules — and no
     * tile it has not seen.
     */
    public function view(int $seat): DominoView
    {
        if (! isset($this->presence[$seat])) {
            throw new InvalidArgumentException("No seat {$seat}.");
        }

        $dealing = $this->dealing();

        if ($dealing !== null) {
            // Decision 139: the hand being dealt — its own tiles lie face down.
            [$opener, $why] = $this->dealOpener();

            return new DominoView(
                seat: $seat, table: $this->table, hand: $dealing->hand, opener: $opener, why: $why, turn: null,
                tiles: [], line: [], ends: [], held: array_map($dealing->held(...), array_keys($this->presence)),
                boneyard: 0, drawable: 0, closed: false, events: [], legal: [], sides: $this->ledger->sides,
                bank: $this->ledger->bank, phone: null, arms: [], sum: 0, together: [], rules: $this->variant,
            );
        }

        $hand = $this->hand();
        $turn = $this->turn();

        return new DominoView(
            seat: $seat,
            table: $this->table,
            hand: $hand === null ? 0 : $hand->number,
            opener: $hand?->opener,
            why: $hand?->why,
            turn: $turn,
            tiles: $hand === null ? [] : $hand->tiles[$seat],
            line: $hand === null ? [] : $hand->line,
            ends: $hand === null ? [] : $hand->ends(),
            held: $hand === null ? array_fill(0, $this->table->seats(), 0) : array_map(count(...), $hand->tiles),
            boneyard: $hand === null ? 0 : count($hand->boneyard),
            drawable: $hand === null ? 0 : $hand->drawable(),
            closed: $hand !== null && $hand->closed(),
            events: $hand === null ? [] : $hand->events,
            legal: $turn === $seat ? $this->legal() : [],
            sides: $this->ledger->sides,
            bank: $this->ledger->bank,
            phone: $hand?->phone,
            arms: $hand === null ? [] : $hand->arms,
            sum: $hand === null ? 0 : $hand->sum(),
            together: $turn === $seat ? $this->together() : [],
            rules: $this->variant,
        );
    }

    /** Deal every hand whose opening has come by `$atMs`. */
    private function advance(int $atMs): void
    {
        if ($this->overMs !== null) {
            return;
        }

        if ($this->dealMs !== null) {
            $this->advanceByHand($atMs);

            return;
        }

        $hand = $this->hand();

        if ($hand === null) {
            if ($atMs >= $this->startsMs) {
                $this->deal($this->startsMs, null);
            }

            return;
        }

        $opens = $this->opensAfter($hand);

        if ($opens !== null && $atMs >= $opens) {
            $this->deal($opens, $hand);
        }
    }

    /**
     * Open the next hand: its deal is the first try R4 does not throw away
     * (ADR 038 decision 34, reading R4: dealt again before anyone sees it).
     * Hands are numbered from 1 and tries from 0, as `RoomSeed::deal()` is
     * keyed; a void hand is a hand of its own — its sheet names it — so the
     * deal after it is the next hand's, not another try of the void one
     * (ADR 038 decision 71).
     */
    private function deal(int $opensMs, ?DominoHand $before): void
    {
        $number = count($this->hands) + 1;
        $this->goneOn = [];
        $this->goneOnMs = null;

        foreach (range(0, self::TRIES - 1) as $try) {
            $deal = ($this->deals)($number, $try);

            if ($deal->table !== $this->table) {
                throw new LogicException('A deal for another table.');
            }

            if (! $deal->thrown()) {
                $right = $before === null ? null : $this->variant->next($before, $this->ledger->anyOpen());
                $this->hands[] = DominoHand::open($this->variant, $deal, $number, $right, $opensMs);

                return;
            }
        }

        throw new LogicException("Hand {$number} has no deal R4 keeps.");
    }

    /**
     * In a game taken by hand, lay every pile whose moment has come by
     * `$atMs`: a game's first at its start, a hand's first at the end of
     * the sheet's pause, and the next try's at the end of a thrown deal's
     * (decisions 108, 114, 140). A pile's seats take by acts, so nothing
     * else is derived from time — not even at the deal's flag.
     */
    private function advanceByHand(int $atMs): void
    {
        $dealing = $this->dealing();

        if ($dealing !== null) {
            $at = $dealing->thrown === null ? null : (int) $dealing->completeMs + intdiv($this->revealMs, 2);

            if ($at !== null && $atMs >= $at) {
                $this->lay($dealing->hand, $dealing->try + 1, $at);
            }

            return;
        }

        $hand = $this->hand();

        if ($hand === null) {
            if ($atMs >= $this->startsMs) {
                $this->lay(1, 0, $this->startsMs);
            }

            return;
        }

        $opens = $this->opensAfter($hand);

        if ($opens !== null && $atMs >= $opens) {
            $this->lay($hand->number + 1, 0, $opens);
        }
    }

    /** Lay the `$try`-th pile of hand `$number` at `$atMs`, at the game's ply (decisions 109, 118). */
    private function lay(int $number, int $try, int $atMs): void
    {
        if ($try >= self::TRIES) {
            throw new LogicException("Hand {$number} has no deal R4 keeps.");
        }

        $deal = ($this->deals)($number, $try);
        $salts = $this->salts ?? throw new LogicException('A game taken by hand salts its piles.');

        if ($deal->table !== $this->table) {
            throw new LogicException('A deal for another table.');
        }

        if ($try === 0) {
            $this->dealOpensMs = $atMs;
            $this->goneOn = [];
            $this->goneOnMs = null;
        }

        $this->pile = DominoPile::laid($deal, $salts($number, $try), $number, $try, $atMs, $this->ply);
    }

    /**
     * «Növbəti əl» in a pause (decision 148): taken from a seat the pause
     * waits for, at the game's ply, before the pause's end and once; the
     * one that completes the seats it waits for ends the pause at its
     * moment, and the next hand opens then.
     */
    private function goOn(DominoAct $act): void
    {
        $hand = $this->hand();
        $seat = $act->seat;

        if ($hand === null || $seat === null || $this->dealing() !== null || ! $hand->over() || $this->goneOnMs !== null) {
            return;
        }

        $opens = $this->opensAfter($hand);

        if ($opens === null || $this->overMs !== null || $act->actedMs >= $opens || ! $this->mayGoOnAt($seat, $act->ply)) {
            return;
        }

        $this->goneOn[$seat] = true;

        if (array_diff($this->awaited(), array_keys($this->goneOn)) === []) {
            $this->goneOnMs = $act->actedMs;
        }
    }

    /** `mayGoOn()` but for the phase, which a replay sets only at its end. */
    private function mayGoOnAt(int $seat, int $ply): bool
    {
        return $ply === $this->ply && ! isset($this->goneOn[$seat]) && in_array($seat, $this->awaited(), true);
    }

    /**
     * A place taken at the deal (decisions 110–114): the pile being dealt,
     * its deal not complete, at the game's ply; a free place, for a seat
     * that holds fewer than seven; a device's before the deal's flag, the
     * server's whenever it came. The take that completes the deal judges
     * it: R4 (T2) throws it — the pile is open with its reasons — or the
     * hand opens at that moment with the deal the taps made.
     */
    private function takePlace(DominoAct $act): void
    {
        $pile = $this->dealing();
        $place = $act->places[0] ?? null;
        $seat = $act->seat;

        if ($pile === null || $pile->complete() || $act->ply !== $this->ply || $place === null || $seat === null || ! isset($this->presence[$seat])) {
            return;
        }

        if (! $pile->isFree($place) || $pile->held($seat) >= RoomTable::HAND || (! $act->stoodIn && $act->actedMs >= $pile->laidMs + (int) $this->dealMs)) {
            return;
        }

        $next = $pile->took($place, $seat, $act->stoodIn, $act->actedMs, true);
        $this->ply++;

        // Decision 138: a seat's own take ends its row; a deal the server finished for it is one turn played for it.
        if (! $act->stoodIn) {
            $this->streaks[$seat] = 0;
        } elseif ($next->held($seat) === RoomTable::HAND) {
            $this->streaks[$seat]++;
        }

        if ($next->complete()) {
            $deal = $next->deal();

            if ($deal->thrown()) {
                $next = $next->threw($deal->reasons());
            } else {
                $before = $this->hand();
                $right = $before === null ? null : $this->variant->next($before, $this->ledger->anyOpen());
                $this->hands[] = DominoHand::open($this->variant, $deal, $next->hand, $right, $this->dealOpensMs, $act->actedMs, true);
            }
        }

        $this->pile = $next;
    }

    /**
     * The seat to move's draw (decisions 115–116): free places of the pile,
     * as many as its draw takes, each once — their tiles to the hand, the
     * places to the seat. Null when the judge does not take it.
     */
    private function drawn(DominoHand $hand, DominoAct $act): ?DominoHand
    {
        $pile = $this->pile;
        $seat = $hand->turn;

        if ($pile === null || $seat === null || $hand->draw === null || $act->places === [] || count(array_unique($act->places)) !== count($act->places)) {
            return null;
        }

        foreach ($act->places as $place) {
            if (! $pile->isFree($place)) {
                return null;
            }
        }

        $next = $hand->drew(array_map($pile->tileAt(...), $act->places), $act->actedMs);

        if ($next === null) {
            return null;
        }

        foreach ($act->places as $place) {
            $pile = $pile->took($place, $seat, $act->stoodIn, $act->actedMs, false);
        }

        $this->pile = $pile;

        return $next;
    }

    private function take(DominoAct $act): void
    {
        if ($act->kind === DominoAct::BACK) {
            if ($act->seat !== null && ($this->streaks[$act->seat] ?? 0) >= $this->awayAfter) {
                $this->streaks[$act->seat] = 0;
            }

            return;
        }

        if ($act->kind === DominoAct::TAKE) {
            if ($this->dealMs !== null) {
                $this->takePlace($act);
            }

            return;
        }

        if ($act->kind === DominoAct::NEXT) {
            $this->goOn($act);

            return;
        }

        $hand = $this->hand();
        $seat = $hand?->turn;

        if ($hand === null || $seat === null || $act->ply !== $this->ply || $this->dealing() !== null) {
            return;
        }

        if (! $act->stoodIn && $act->actedMs >= $hand->sinceMs + $this->turnMs) {
            return;
        }

        $next = match ($act->kind) {
            DominoAct::PLAY => self::played($hand, $act),
            DominoAct::YIELD => $act->stoodIn ? null : $hand->give($act->actedMs),
            DominoAct::DRAW => $this->dealMs === null ? null : $this->drawn($hand, $act),
        };

        if ($next === null) {
            return;
        }

        $this->ply++;
        $this->streaks[$seat] = $act->stoodIn ? $this->streaks[$seat] + 1 : 0;
        $points = $act->kind === DominoAct::PLAY ? ($next->laid['points'] ?? 0) : 0;

        if ($points > 0) {
            [$this->ledger, $written] = $this->ledger->scored($this->table->sideOf($seat), $points, $next->laid['lined'] ?? false);

            if ($written !== $points) {
                $next = $next->written($written);
            }
        }

        $hands = $this->hands;
        array_pop($hands);
        $hands[] = $next;
        $this->hands = $hands;

        // ADR 039 T26: a play that wins the game wins it before its hand is
        // counted, whether or not it was the hand's last (reading 19).
        $this->winner = $this->ledger->winner();

        if ($this->winner !== null) {
            $this->knockout = true;
            $this->overMs = $act->actedMs;

            return;
        }

        if ($next->count === null || $next->ending === null) {
            return;
        }

        $this->ledger = $this->ledger->after(
            $next->ending,
            $next->count['winner'],
            $next->ending === RoomHandEnding::Tied ? $next->count['bank'] : $next->count['gain'],
        );
        $this->lines[$next->number] = $this->ledger->lines;
        $this->winner = $this->ledger->winner();

        if ($this->winner !== null) {
            $this->overMs = $act->actedMs;
        }
    }

    /**
     * A play as stored, folded into the hand; null when the judge does not
     * take it. Its `path` is `[tile]` for a hand's first tile, `[tile, end]`
     * for a tile at an end, and for several doubles the pairs one after
     * another (ADR 039 decision 9): anything else is refused. The one reading
     * of a stored `path`: the oracle's fixtures are read through it too.
     */
    public static function played(DominoHand $hand, DominoAct $act): ?DominoHand
    {
        $path = $act->path ?? [];

        if ($hand->line === []) {
            $tile = count($path) === 1 ? DominoTile::tryOf($path[0]) : null;

            return $tile === null ? null : $hand->play($tile, null, $act->actedMs, $act->stoodIn);
        }

        if ($path === [] || count($path) % 2 !== 0 || count($path) > 2 * count(DominoTile::ENDS)) {
            return null;
        }

        $pairs = [];

        foreach (array_chunk($path, 2) as [$name, $end]) {
            $tile = DominoTile::tryOf($name);

            if ($tile === null || ! DominoTile::isAnyEnd($end)) {
                return null;
            }

            $pairs[] = ['tile' => $tile, 'end' => $end];
        }

        return $hand->lay($pairs, $act->actedMs, $act->stoodIn);
    }
}
