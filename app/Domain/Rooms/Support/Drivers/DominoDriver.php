<?php

namespace App\Domain\Rooms\Support\Drivers;

use App\Domain\Content\Enums\RoomMechanic;
use App\Domain\Content\Support\ContentRepository;
use App\Domain\Rankings\Support\DenseRank;
use App\Domain\Rooms\Actions\PlayComputerMove;
use App\Domain\Rooms\Data\RoomActData;
use App\Domain\Rooms\Data\RoomDomino365Data;
use App\Domain\Rooms\Data\RoomDomino365LastData;
use App\Domain\Rooms\Data\RoomDomino365MineData;
use App\Domain\Rooms\Data\RoomDomino365ResultData;
use App\Domain\Rooms\Data\RoomDomino365SheetData;
use App\Domain\Rooms\Data\RoomDomino365SideData;
use App\Domain\Rooms\Data\RoomDominoData;
use App\Domain\Rooms\Data\RoomDominoHandData;
use App\Domain\Rooms\Data\RoomDominoLastData;
use App\Domain\Rooms\Data\RoomDominoMineData;
use App\Domain\Rooms\Data\RoomDominoPileData;
use App\Domain\Rooms\Data\RoomDominoResultData;
use App\Domain\Rooms\Data\RoomDominoSeatData;
use App\Domain\Rooms\Data\RoomDominoSheetData;
use App\Domain\Rooms\Data\RoomDominoSideData;
use App\Domain\Rooms\Data\RoomGameSetupData;
use App\Domain\Rooms\Data\RoomSpentData;
use App\Domain\Rooms\Enums\RoomActKind;
use App\Domain\Rooms\Enums\RoomActStatus;
use App\Domain\Rooms\Enums\RoomComputerLevel;
use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Models\RoomAct;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Models\RoomPlayer;
use App\Domain\Rooms\Support\Domino\Domino101;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAccount;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoEngine;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\Domino\DominoLedger;
use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Domain\Rooms\Support\Domino\DominoPlaces;
use App\Domain\Rooms\Support\Domino\DominoTally;
use App\Domain\Rooms\Support\Domino\DominoTile;
use App\Domain\Rooms\Support\Domino\DominoVariant;
use App\Domain\Rooms\Support\RoomPointsRule;
use App\Domain\Rooms\Support\RoomRanking;
use App\Domain\Rooms\Support\RoomSeats;
use App\Domain\Rooms\Support\RoomSeed;
use App\Domain\Rooms\Support\RoomTableSeats;
use App\Domain\Rooms\Support\RoomTauntCost;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use WeakMap;

/**
 * A domino game (docs/architecture.md §12 "Domino", ADR 038): two to four
 * seats, each holding tiles nobody else sees, play hands to a target while
 * the rest of the room watches.
 *
 * - The choice is a level — a turn's time —, a table, its seats and the
 *   computer's level (`RoomTableSeats`); the start seats the table, copies
 *   the turn's time and the pause between hands, draws the seed, and
 *   refuses a table nobody sits at. The seats never change during a game,
 *   nor at «Yenidən oyna».
 * - Everything else — every hand's deal, line and count, each seat's
 *   tiles, the seat to move and its flag, the account, the outcome — is
 *   replayed from the game's start facts, its acts and the seed
 *   (`DominoGame`), never stored; a replay is remembered within one request
 *   at most, for the same game, moment, presence and acts. Which rules the
 *   game plays by — «101» or «Telefon 365» — and which shape its part of
 *   the state has are asked here alone, by its mechanic (`variantOf()`,
 *   `shapeOf()`; ADR 039 decisions 1, 46).
 * - It has one close, its end: each player of the side that won earns
 *   `MATCH_WIN`, `DRY_WIN` after a dry win of «101» or a double win of
 *   «Telefon 365» — a knockout is a win like any other —, present or not;
 *   a game stopped by the host or a close gives nothing (ADR 039 decision
 *   15).
 * - A seat's player taunts a player of another side, from the start of the
 *   countdown to the end, paying from what the game would give: `MATCH_WIN`.
 * - Its part of the state is built for its viewer: a seat's own tiles reach
 *   that seat's player alone — never a watcher, a host who does not sit, or
 *   the screen —, every other seat's tiles are a count, the boneyard is a
 *   count, and a tile is named only on the table, in the latest play, and
 *   on a hand's sheet once the hand is over (decisions 5–8).
 * - An act of a seat: `play` and `yield` from the seat to move, in its
 *   turn, at the game's ply and before its flag — `late` otherwise —, a
 *   play the judge does not take refused with one answer whatever was
 *   wrong with it (422, `rooms.domino.illegal`) — its `path` one tile or
 *   several doubles at the ends, read as the replay reads a stored one
 *   (`DominoGame::played()`); `back` from a seat that is away.
 * - A presence that changed never ends the game: a seat whose player left
 *   is played for by the server, and a player who comes back while away is
 *   back (a `back` written for it).
 * - The server plays a turn (`computerTurn()`, `computerChoice()`) for a
 *   seat without a player, a seat whose player left or was removed and an
 *   away seat `elifba.rooms.domino.think_ms` after the turn began, and for
 *   any other seat at its flag: a play `DominoEngine` chooses from that
 *   seat's `DominoView` alone, at the game's level for a computer's seat
 *   and at «Orta» for a player's.
 * - From Y14 (§12 "Tiles taken face down", ADR 038 decisions 108–142)
 *   every game started is taken by hand — one started before it, with a
 *   null `deal_ms`, is dealt and replays as it did (decision 120): its `deal_ms` is copied at the start, each hand's tiles lie face
 *   down in a pile (`DominoPile`) — its layout and salt derived, read here
 *   and in `DominoGame` alone, and never sent before the pile is open —,
 *   a seat takes its seven by `take` acts and draws by a `draw` act; the
 *   server takes for a seat it plays once the players are done and for
 *   every seat short at the deal's flag, places chosen from their numbers
 *   and a source alone (`DominoPlaces`), and draws for a seat as it plays
 *   for it. A game dealt by the server (`deal_ms` null) takes no take and
 *   no draw — both `late` — and replays as it always did.
 */
final class DominoDriver extends RoomGameDriver
{
    /** The level a seat played for its player is played at (ADR 038 decision 55). */
    public const RoomComputerLevel STAND_IN = RoomComputerLevel::Medium;

    /** @var WeakMap<RoomGame, array{key: string, game: DominoGame<DominoAccount>}>|null */
    private ?WeakMap $replays = null;

    /**
     * Which rules a domino game plays by (ADR 038 decision 2, ADR 039
     * decision 1): by its mechanic.
     *
     * @return DominoVariant<DominoAccount>
     */
    public static function variantOf(RoomGame $game): DominoVariant
    {
        return self::rulesOf($game->mechanic)[0];
    }

    /**
     * The class of the state's `domino` for a game of this mechanic (ADR
     * 039 decisions 18, 46): «101»'s shape, or «Telefon 365»'s.
     *
     * @return class-string<RoomDominoData|RoomDomino365Data>
     */
    public static function shapeOf(RoomMechanic $mechanic): string
    {
        return self::rulesOf($mechanic)[1];
    }

    /**
     * The state's `domino` of a game of this mechanic, from an array.
     *
     * @param  array<string, mixed>  $data
     */
    public static function dominoFromArray(RoomMechanic $mechanic, array $data): RoomDominoData|RoomDomino365Data
    {
        return self::shapeOf($mechanic) === RoomDomino365Data::class ? RoomDomino365Data::fromArray($data) : RoomDominoData::fromArray($data);
    }

    /**
     * A domino mechanic's rules and the shape of its state, the one place
     * that tells the two games apart.
     *
     * @return array{0: DominoVariant<DominoAccount>, 1: class-string<RoomDominoData|RoomDomino365Data>}
     */
    private static function rulesOf(RoomMechanic $mechanic): array
    {
        return match ($mechanic) {
            RoomMechanic::Domino101 => [new Domino101, RoomDominoData::class],
            RoomMechanic::Domino365 => [new Domino365, RoomDomino365Data::class],
            default => throw new InvalidArgumentException("{$mechanic->value} is no domino game."),
        };
    }

    public function choiceRules(bool $kept = false): array
    {
        // Absent, each is the room's stand (`RoomGameSetupData::validate()`, `ChooseRoomGame`); a table null leaves it to the number of players.
        return [
            'table' => ['sometimes', 'nullable', 'string', Rule::enum(RoomTable::class)],
            'seats' => ['sometimes', 'array', 'list', 'min:2', 'max:4'],
            'seats.*' => ['present', 'nullable', 'string', 'ulid'],
            'computer' => ['nullable', 'integer', Rule::enum(RoomComputerLevel::class)],
        ];
    }

    /**
     * The room's seated choice (`Room::setup()`): its table, its seats and
     * the computer's level are copied to the game's row with the level's
     * turn and the pause between hands, and a fresh seed is drawn.
     */
    public function start(Room $locked, RoomGame $game, RoomGameSetupData $setup): void
    {
        $seats = $setup->seats ?? [];

        if ($setup->table === null || count($seats) !== $setup->table->seats() || array_filter($seats, static fn (?string $seat): bool => $seat !== null) === []) {
            throw ValidationException::withMessages(['setup' => __('rooms.errors.needs_one')]);
        }

        $game->seed = RoomSeed::fresh();
        $game->reveal_ms = Config::integer('elifba.rooms.domino.sheet_ms');
        $game->setDominoTable($setup->table);
        $game->seats = $seats;
        $game->computer = in_array(null, $seats, true) ? ($setup->computer ?? RoomSeats::ALONE) : null;
        $game->turn_ms = (int) app(ContentRepository::class)->roomLevel($setup->mechanic, $setup->difficulty)->turnMs;
        // ADR 038 decision 120: from Y14 every game is taken by hand; a null `deal_ms` is a game started before it.
        $game->deal_ms = Config::integer('elifba.rooms.domino.deal_ms');
        $game->save();
    }

    public function isOver(RoomGame $game, int $nowMs): bool
    {
        return $this->replay($game, $nowMs)->phase === RoomDominoPhase::Over;
    }

    public function earned(RoomGame $game, int $nowMs): array
    {
        return self::outcomePoints($game, $this->replay($game, $nowMs));
    }

    /** Every taunt of the game counts at its one close, its end. */
    public function tauntCounts(RoomGame $game, int $nowMs): Closure
    {
        $over = $this->isOver($game, $nowMs);

        return static fn (int $sentMs): bool => $over;
    }

    /** The live game, its countdown and its pauses included (ADR 038 decision 32). */
    public function tauntsOpen(RoomGame $game, int $nowMs): bool
    {
        return ! $this->isOver($game, $nowMs);
    }

    /** A seat's player, while a player sits on another side. */
    public function mayThrow(RoomGame $game, RoomPlayer $thrower): bool
    {
        $seat = self::seatOf($game, $thrower->id);
        $table = self::table($game);

        if ($seat === null) {
            return false;
        }

        foreach (self::seats($game) as $other => $player) {
            if ($player !== null && $table->sideOf($other) !== $table->sideOf($seat)) {
                return true;
            }
        }

        return false;
    }

    /** At a player who holds a seat of another side: never a partner, a computer or a watcher. */
    public function mayAim(RoomGame $game, RoomPlayer $thrower, string $targetId): bool
    {
        $seat = self::seatOf($game, $thrower->id);
        $target = self::seatOf($game, $targetId);
        $table = self::table($game);

        return $seat !== null && $target !== null && $table->sideOf($seat) !== $table->sideOf($target);
    }

    /** What the game can pay a seat's player: a win; a watcher nothing. */
    public function tauntBudget(RoomGame $game, RoomPlayer $row, int $nowMs): int
    {
        return self::seatOf($game, $row->id) === null ? 0 : RoomPointsRule::MATCH_WIN;
    }

    /**
     * The game as its viewer may see it — in a room that is not open, ended
     * at the moment read, as its close will end it. The viewer's own tiles
     * only for the player who holds a seat, never the screen's read.
     */
    public function part(Room $room, RoomGame $game, Collection $rows, ?RoomPlayer $mine, int $nowMs, bool $screen = false): array
    {
        $domino = $this->replay($game, $nowMs, $room->isOpen() ? null : $nowMs);
        $own = $screen || $mine === null ? null : self::seatOf($game, $mine->id);
        $over = $domino->phase === RoomDominoPhase::Over;
        $result = $over ? $this->result($game, $domino, $nowMs) : null;

        return ['live' => ! $over, 'round' => null, 'match' => null, 'domino' => self::shapeOf($game->mechanic) === RoomDomino365Data::class
            ? self::telefon($game, $domino, $own, $result)
            : self::hundredOne($game, $domino, $own, $result),
        ];
    }

    /**
     * A game of «101» as its viewer may see it (ADR 038 decision 38), as
     * `v: 10` had it.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @param  array{ending: string, winner: int|null, dry: bool, standing: list<array{player_id: string|null, seat: int, side: int, points: int, place: int|null}>, spent: list<RoomSpentData>}|null  $result
     */
    private static function hundredOne(RoomGame $game, DominoGame $domino, ?int $own, ?array $result): RoomDominoData
    {
        $ledger = $domino->ledger instanceof DominoLedger ? $domino->ledger : throw new LogicException('A game of «101» keeps a ledger.');
        $table = $domino->table;
        $hand = self::shown($domino);

        return new RoomDominoData(
            phase: $domino->phase,
            starts_ms: $domino->startsMs,
            seats: self::seatsOf($game, $domino),
            sides: array_map(static function (array $place) use ($ledger, $table): RoomDominoSideData {
                $side = $ledger->sides[$place['side']];

                return new RoomDominoSideData($place['side'], $table->seatsOf($place['side']), $side['balance'], $side['open'], $side['waiting'], $side['tries'], $place['place']);
            }, $ledger->standing()),
            bank: $ledger->bank,
            hand: self::handOf($domino, $hand),
            ply: $domino->ply,
            turn: $domino->turn(),
            since_ms: $domino->sinceMs(),
            flag_ms: $domino->flagMs(),
            line: self::lineOf($hand),
            first: $hand?->first,
            ends: $hand === null ? [] : array_map(static fn (string $end, int $number): array => ['end' => $end, 'number' => $number], array_keys($hand->ends()), array_values($hand->ends())),
            boneyard: self::boneyardOf($domino, $hand),
            pile: self::pileOf($domino),
            last: $hand?->last === null ? null : new RoomDominoLastData(
                $hand->last['seat'],
                $hand->last['kind'],
                $hand->last['tile']?->name(),
                $hand->last['end'],
                $hand->last['stoodIn'],
                $hand->last['then'],
            ),
            mine: $own === null ? null : self::mine($domino, $own),
            sheet: self::sheet($domino),
            result: $result === null ? null : new RoomDominoResultData($result['ending'], $result['winner'], $result['dry'], $result['standing'], $result['spent']),
        );
    }

    /**
     * A game of «Telefon 365» as its viewer may see it (ADR 039 decisions
     * 18, 45): «101»'s parts, with the sides at the 300 line, the
     * telephone and its arms, what each end counts and their sum, what
     * each side was written from the ends in the hand, the latest play's
     * tiles and points, the seat's plays of several doubles and its barred
     * ends.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @param  array{ending: string, winner: int|null, dry: bool, standing: list<array{player_id: string|null, seat: int, side: int, points: int, place: int|null}>, spent: list<RoomSpentData>}|null  $result
     */
    private static function telefon(RoomGame $game, DominoGame $domino, ?int $own, ?array $result): RoomDomino365Data
    {
        $tally = $domino->ledger instanceof DominoTally ? $domino->ledger : throw new LogicException('A game of «Telefon 365» keeps a tally.');
        $table = $domino->table;
        $hand = self::shown($domino);
        $counts = $hand?->counts() ?? [];
        $armed = static fn (string $arm): array => array_map(static fn (array $armed): array => ['tile' => $armed['tile']->name(), 'near' => $armed['near'], 'far' => $armed['far']], $hand?->arms[$arm] ?? []);

        return new RoomDomino365Data(
            phase: $domino->phase,
            starts_ms: $domino->startsMs,
            seats: self::seatsOf($game, $domino),
            sides: array_map(static function (array $place) use ($tally, $table): RoomDomino365SideData {
                $side = $tally->sides[$place['side']];

                return new RoomDomino365SideData($place['side'], $table->seatsOf($place['side']), $side['balance'], $side['lined'], $place['place']);
            }, $tally->standing()),
            bank: $tally->bank,
            hand: self::handOf($domino, $hand),
            ply: $domino->ply,
            turn: $domino->turn(),
            since_ms: $domino->sinceMs(),
            flag_ms: $domino->flagMs(),
            line: self::lineOf($hand),
            first: $hand?->first,
            phone: $hand?->phone,
            arms: [DominoTile::UP => $armed(DominoTile::UP), DominoTile::DOWN => $armed(DominoTile::DOWN)],
            ends: $hand === null ? [] : array_map(static fn (string $end, int $number): array => ['end' => $end, 'number' => $number, 'counts' => $counts[$end] ?? 0], array_keys($hand->ends()), array_values($hand->ends())),
            sum: $hand?->sum() ?? 0,
            scored: self::scoredOf($table, $hand),
            boneyard: self::boneyardOf($domino, $hand),
            pile: self::pileOf($domino),
            last: $hand?->last === null ? null : new RoomDomino365LastData(
                $hand->last['seat'],
                $hand->last['kind'],
                array_map(static fn (array $pair): array => ['tile' => $pair['tile']->name(), 'end' => $pair['end']], $hand->laid['pairs'] ?? []),
                $hand->laid['points'] ?? 0,
                $hand->last['stoodIn'],
                $hand->last['then'],
            ),
            mine: $own === null ? null : self::telefonMine($domino, $own),
            sheet: self::telefonSheet($domino),
            result: $result === null ? null : new RoomDomino365ResultData(
                $domino->knockout ? RoomDomino365ResultData::KNOCKOUT : ($result['winner'] === null ? RoomDomino365ResultData::STOPPED : RoomDomino365ResultData::TARGET),
                $result['winner'],
                $result['dry'],
                $result['standing'],
                $result['spent'],
            ),
        );
    }

    /**
     * Every seat of the game: its player, side, how many tiles it holds
     * and how it stands.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @return list<RoomDominoSeatData>
     */
    private static function seatsOf(RoomGame $game, DominoGame $domino): array
    {
        $seats = self::seats($game);

        return array_map(static fn (int $seat): RoomDominoSeatData => new RoomDominoSeatData(
            $seat,
            $seats[$seat],
            $domino->table->sideOf($seat),
            $domino->held($seat),
            $domino->standing($seat),
        ), array_keys($seats));
    }

    /**
     * The hand the state shows: the one open or last — none while a hand's
     * tiles are being taken, or the game stopped in a deal, whose hand is
     * the one being dealt (ADR 038 decisions 133, 134).
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function shown(DominoGame $domino): ?DominoHand
    {
        return $domino->dealing() === null ? $domino->hand() : null;
    }

    /**
     * The hand's number, when it opened, who opens it and why — of the hand
     * being dealt in a deal: when its first pile was laid, and its opener as
     * far as the rules know before the deal stands (decision 133).
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function handOf(DominoGame $domino, ?DominoHand $hand): ?RoomDominoHandData
    {
        $dealing = $domino->dealing();

        if ($dealing !== null) {
            [$opener, $why] = $domino->dealOpener();

            return new RoomDominoHandData($dealing->hand, $domino->dealOpensMs(), $opener, $why);
        }

        return $hand === null ? null : new RoomDominoHandData($hand->number, $hand->opensMs, $hand->opener, $hand->why);
    }

    /**
     * The pile of a game taken by hand as every viewer sees it (ADR 038
     * decisions 110, 118–119, 122, 132): its seal, who took each place and
     * whether the server took it, the deal's flag while seats take, R4's
     * reasons and the next try's moment for a thrown deal, the seat to move
     * while it is to draw — and a place's tile and the salt only once the
     * pile is open. Null for a game dealt by the server, and before its
     * first pile.
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function pileOf(DominoGame $domino): ?RoomDominoPileData
    {
        $pile = $domino->pile;

        if ($pile === null) {
            return null;
        }

        $open = $domino->pileOpen();

        return new RoomDominoPileData(
            hand: $pile->hand,
            try: $pile->try,
            seal: $pile->seal(),
            each: RoomTable::HAND,
            until_ms: $domino->dealUntilMs(),
            places: array_map(static fn (int $place): array => [
                'place' => $place,
                'by' => $pile->by[$place] ?? null,
                'stood_in' => isset($pile->stoodIn[$place]),
                'tile' => $open ? $pile->tileAt($place)->name() : null,
            ], range(1, DominoPile::PLACES)),
            thrown: $pile->thrown === null ? null : ['why' => $pile->thrown, 'until_ms' => (int) $domino->thrownUntilMs()],
            open: $open ? ['salt' => $pile->saltHex()] : null,
            draw: $domino->drawing(),
        );
    }

    /**
     * The row, from its left end to its right.
     *
     * @return list<array{tile: string, left: int, right: int}>
     */
    private static function lineOf(?DominoHand $hand): array
    {
        return $hand === null ? [] : array_map(static fn (array $placed): array => ['tile' => $placed['tile']->name(), 'left' => $placed['left'], 'right' => $placed['right']], $hand->line);
    }

    /**
     * @param  DominoGame<DominoAccount>  $domino
     * @return array{tiles: int, reserve: int, closed: bool}
     */
    private static function boneyardOf(DominoGame $domino, ?DominoHand $hand): array
    {
        return [
            'tiles' => $hand === null ? 0 : count($hand->boneyard),
            'reserve' => $domino->reserve(),
            'closed' => $hand !== null && $hand->closed(),
        ];
    }

    /**
     * What each side was written from the ends in the hand, in the order of
     * the sides — every side 0 before a hand (ADR 039 decision 45).
     *
     * @return list<array{side: int, points: int}>
     */
    private static function scoredOf(RoomTable $table, ?DominoHand $hand): array
    {
        return array_map(static fn (int $side): array => ['side' => $side, 'points' => $hand === null ? 0 : $hand->scored[$side]], range(0, $table->sides() - 1));
    }

    /**
     * In the order of §12 "An act", step 3: a seat only (403 otherwise); a
     * `play` or a `yield` in the phase `play`, of the seat to move, at the
     * game's ply and before its flag — late otherwise —; a play the judge
     * takes (422 otherwise, one answer for every refusal); a `yield` the
     * seat may make; a `back` from a seat that is away, at the ply the game
     * stands at.
     *
     * In a game taken by hand (ADR 038 decisions 112, 121, 135) a `take` in
     * the phase `deal`, before its flag, by a seat holding fewer than seven,
     * of a free place, naming a ply from the pile's laying to the game's —
     * `late` otherwise, a lost race included —; a `draw` of the seat to
     * move in its turn at the game's ply before its flag — `late`
     * otherwise — while it is to draw, of as many free places as it takes,
     * none twice — the one 422 otherwise. A take or a draw sent to a game
     * dealt by the server is `late`. Every accepted act is stored at the
     * game's ply.
     */
    public function act(RoomGame $game, RoomPlayer $row, RoomActData $act, int $nowMs): array
    {
        $seat = self::seatOf($game, $row->id) ?? throw new AuthorizationException;
        $domino = $this->replay($game, $nowMs);
        $late = [RoomActStatus::Late, null];

        if ($domino->phase === RoomDominoPhase::Over) {
            return $late;
        }

        if ($act->kind === RoomActKind::Back) {
            return $domino->away($seat) ? [RoomActStatus::Accepted, $domino->ply] : $late;
        }

        if ($act->kind === RoomActKind::Take) {
            return self::mayTake($domino, $seat, $act, $nowMs) ? [RoomActStatus::Accepted, $domino->ply] : $late;
        }

        if ($act->kind === RoomActKind::Next) {
            // Decision 148: in the pause after a hand another follows, once, from a seat the pause waits for.
            return $domino->mayGoOn($seat, $act->ply) ? [RoomActStatus::Accepted, $domino->ply] : $late;
        }

        $flag = $domino->flagMs();
        $mine = $domino->turn() === $seat && $act->ply === $domino->ply && $flag !== null && $nowMs < $flag;

        return match ($act->kind) {
            RoomActKind::Play => $mine ? (self::takes($domino, $act->names() ?? [], $nowMs) ? [RoomActStatus::Accepted, $domino->ply] : throw ValidationException::withMessages(['path' => __('rooms.domino.illegal')])) : $late,
            RoomActKind::Yield => $mine && $domino->mayGive() ? [RoomActStatus::Accepted, $domino->ply] : $late,
            RoomActKind::Draw => $mine && $domino->byHand() ? (self::mayDraw($domino, $act->path ?? []) ? [RoomActStatus::Accepted, $domino->ply] : throw ValidationException::withMessages(['path' => __('rooms.domino.illegal')])) : $late,
            default => $late,
        };
    }

    /**
     * A seat's take (decisions 110–112, 121): the pile being dealt, before
     * its flag; a ply from the pile's laying to the game's; a seat holding
     * fewer than seven; a free place.
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function mayTake(DominoGame $domino, int $seat, RoomActData $act, int $nowMs): bool
    {
        $pile = $domino->phase === RoomDominoPhase::Deal ? $domino->dealing() : null;
        $flag = $domino->dealUntilMs();
        $place = $act->path[0] ?? null;

        return $pile !== null && $flag !== null && $nowMs < $flag
            && $act->ply !== null && $act->ply >= $pile->laidPly && $act->ply <= $domino->ply
            && $pile->held($seat) < RoomTable::HAND
            && is_int($place) && $pile->isFree($place);
    }

    /**
     * Whether the seat to move, to draw, may draw these places (decisions
     * 115, 121): as many as its draw takes, free, none twice.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @param  list<int|string>  $path
     */
    private static function mayDraw(DominoGame $domino, array $path): bool
    {
        $drawing = $domino->drawing();
        $pile = $domino->pile;

        if ($drawing === null || $pile === null || count($path) !== $drawing['take'] || count(array_unique($path)) !== count($path)) {
            return false;
        }

        foreach ($path as $place) {
            if (! is_int($place) || ! $pile->isFree($place)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A player who comes back to the room while its seat is away is back
     * (ADR 038 decision 26): the server writes its `back` at the ply the
     * game stands at. A leave changes nothing written: the seat is played
     * for from then on, as the replay reads its presence.
     */
    public function whenPresenceChanges(Room $locked, RoomGame $game, RoomPlayer $row, int $nowMs): void
    {
        $seat = self::seatOf($game, $row->id);

        if ($seat === null || ! $row->isPresent()) {
            return;
        }

        $domino = $this->replay($game, $nowMs);

        if ($domino->phase === RoomDominoPhase::Over || ! $domino->away($seat)) {
            return;
        }

        $back = new RoomAct;
        $back->room_game_id = $game->id;
        $back->room_player_id = $row->id;
        $back->kind = RoomActKind::Back;
        $back->ply = $domino->ply;
        $back->acted_ms = $nowMs;
        $back->save();

        $game->unsetRelation('acts');
    }

    public function readCountsFrom(RoomGame $game, int $nowMs): ?int
    {
        return null;
    }

    /**
     * The server is to play the seat to move's turn (ADR 038 decision 28):
     * a seat without a player, a seat whose player left and an away seat
     * `think_ms` after its turn began, any other seat at its flag.
     */
    public function computerTurn(RoomGame $game, int $nowMs): ?array
    {
        $domino = $this->replay($game, $this->turnMoment($game, $nowMs));
        $thinkMs = Config::integer('elifba.rooms.domino.think_ms');

        if ($domino->phase === RoomDominoPhase::Deal) {
            // Decisions 113, 136: the places it owes, chosen under the lock and with no least time — nothing hidden is read.
            $due = $domino->serverTakesFrom($thinkMs);

            return $due === null ? null : ['ply' => $domino->ply, 'due_ms' => $due, 'least_ms' => 0, 'locked' => true];
        }

        $due = $domino->serverPlaysFrom($thinkMs);

        // Stored no sooner than think_ms after the search began, so its time never tells what the seat held (ADR 038 decision 7).
        return $due === null ? null : ['ply' => $domino->ply, 'due_ms' => $due, 'least_ms' => $thinkMs];
    }

    /**
     * A play `DominoEngine` chooses from the seat to move's own view alone —
     * at the game's level for a computer's seat, at «Orta» for a player's —
     * with the game's random source for that ply, so a play chosen twice is
     * the same play. It never gives the opening and never comes back.
     *
     * In a game taken by hand (decisions 113, 117, 136): in a deal, a
     * `take` of each place the server owes — for the seats it plays once
     * the players are done, and at the flag for every seat short —, seat by
     * seat in the order of the seats, `[place, seat]`; for a seat that is to
     * draw, its `draw`. Either way the places are drawn among the free ones
     * by the game's random source for that ply from their numbers alone
     * (`DominoPlaces`): no layout, no hand, no view.
     */
    public function computerChoice(RoomGame $game, int $nowMs): ?array
    {
        $domino = $this->replay($game, $this->turnMoment($game, $nowMs));
        $random = RoomSeed::computer($game->id, $domino->ply);

        if ($domino->phase === RoomDominoPhase::Deal) {
            $pile = $domino->dealing();
            $takes = $domino->serverTakes($nowMs, Config::integer('elifba.rooms.domino.think_ms'));

            if ($pile === null || $takes === []) {
                return null;
            }

            $places = DominoPlaces::chosen($pile->free(), array_sum($takes), $random);
            $acts = [];

            foreach ($takes as $seat => $count) {
                foreach (array_splice($places, 0, $count) as $place) {
                    $acts[] = ['kind' => RoomActKind::Take, 'path' => [$place, $seat]];
                }
            }

            return $acts === [] ? null : $acts;
        }

        $seat = $domino->turn();

        if ($seat === null) {
            return null;
        }

        $drawing = $domino->drawing();

        if ($drawing !== null && $domino->pile !== null) {
            return [['kind' => RoomActKind::Draw, 'path' => DominoPlaces::chosen($domino->pile->free(), $drawing['take'], $random)]];
        }

        $level = $domino->standing($seat) === RoomSeatStanding::Computer ? ($game->computer ?? RoomSeats::ALONE) : self::STAND_IN;
        $choice = DominoEngine::choose($domino->view($seat), $level, $random);

        return [['kind' => RoomActKind::Play, 'path' => DominoEngine::path($choice)]];
    }

    /** The turn's time, the table, the computer's level and the balances the game ended with, by side. */
    public function listed(RoomGame $game, int $nowMs, bool $rounds): array
    {
        $domino = $this->replay($game, $nowMs);

        return [
            'turn_ms' => (int) $game->turn_ms,
            'table' => self::table($game)->value,
            'computer' => $game->computer?->value,
            'balances' => $domino->ledger->balances(),
        ];
    }

    /**
     * The game replayed from its acts at `$nowMs` (`DominoGame`), with the
     * host's end — or `$endedMs`, an end the reader knows of before it is
     * written — and each seat's presence now, remembered for the same game,
     * moment, presence and acts.
     *
     * @return DominoGame<DominoAccount>
     */
    private function replay(RoomGame $game, int $nowMs, ?int $endedMs = null): DominoGame
    {
        $endedMs = $game->ended_ms ?? $endedMs;
        $seats = self::seats($game);
        $named = array_values(array_filter($seats, static fn (?string $seat): bool => $seat !== null));
        $present = $named === [] ? [] : RoomPlayer::query()->whereKey($named)->get()->filter(static fn (RoomPlayer $row): bool => $row->isPresent())->modelKeys();
        $presence = array_map(static fn (?string $player): RoomSeatStanding => match (true) {
            $player === null => RoomSeatStanding::Computer,
            in_array($player, $present, true) => RoomSeatStanding::Playing,
            default => RoomSeatStanding::Left,
        }, $seats);
        $acts = $game->acts;
        $key = $nowMs.'|'.$endedMs.'|'.$acts->count().'|'.($acts->last()->id ?? 0).'|'.implode(',', array_map(static fn (RoomSeatStanding $standing): string => $standing->value, $presence));
        $this->replays ??= new WeakMap;
        $known = $this->replays[$game] ?? null;

        if ($known !== null && $known['key'] === $key) {
            return $known['game'];
        }

        $table = self::table($game);
        $domino = DominoGame::replay(
            self::variantOf($game),
            $table,
            DominoDeal::source($table, $game->seed),
            $presence,
            $game->started_ms,
            (int) $game->turn_ms,
            $game->reveal_ms,
            max(1, Config::integer('elifba.rooms.domino.away_after')),
            $endedMs,
            self::actsOf($game),
            $nowMs,
            $game->deal_ms,
            $game->deal_ms === null ? null : DominoPile::salts($game->seed),
        );
        $this->replays[$game] = ['key' => $key, 'game' => $domino];

        return $domino;
    }

    /**
     * A domino game's acts as the replay reads them, in the order received
     * (decisions 121, 135): a play's tile names, a take's place and the
     * seat — the sender's, or the one a row the server wrote names —, a
     * draw's places; a kind the game does not know is not read.
     *
     * @return list<DominoAct>
     */
    public static function actsOf(RoomGame $game): array
    {
        return array_values(array_filter($game->acts->map(static function (RoomAct $act) use ($game): ?DominoAct {
            $places = $act->places();
            $stoodIn = $act->room_player_id === null;

            return match ($act->kind) {
                RoomActKind::Play => DominoAct::play($act->ply, $act->names() ?? [], $act->acted_ms, $stoodIn),
                RoomActKind::Yield => DominoAct::yield($act->ply, $act->acted_ms),
                RoomActKind::Back => ($seat = self::seatOf($game, $act->room_player_id)) === null ? null : DominoAct::back($seat, $act->ply, $act->acted_ms),
                RoomActKind::Take => ($seat = $stoodIn ? ($places[1] ?? null) : self::seatOf($game, $act->room_player_id)) === null || ! isset($places[0])
                    ? null
                    : DominoAct::take($act->ply, $places[0], $seat, $act->acted_ms, $stoodIn),
                RoomActKind::Draw => DominoAct::draw($act->ply, $places, $act->acted_ms, $stoodIn),
                RoomActKind::Next => ($seat = self::seatOf($game, $act->room_player_id)) === null ? null : DominoAct::next($seat, $act->ply, $act->acted_ms),
                default => null,
            };
        })->all()));
    }

    /**
     * The moment a turn the server may play is asked at: now — or, in the
     * countdown or a pause between hands that ends within
     * `PlayComputerMove::PATIENCE_MS`, the opening of the hand, so the read
     * a page sends just before it arms the opener's play (ADR 038 decision
     * 83). The play is stored, and checked again, only once that moment came.
     */
    private function turnMoment(RoomGame $game, int $nowMs): int
    {
        $domino = $this->replay($game, $nowMs);
        $opens = match ($domino->phase) {
            RoomDominoPhase::Countdown => $domino->startsMs,
            RoomDominoPhase::Sheet => $domino->untilMs(),
            default => null,
        };

        return $opens !== null && $opens - $nowMs <= PlayComputerMove::PATIENCE_MS ? $opens : $nowMs;
    }

    /**
     * Whether the judge takes a play of the seat to move as a device posted
     * it, read as the replay reads a stored one (`DominoGame::played()`):
     * `[tile]` for a hand's first tile, `[tile, end]` for a tile the seat
     * holds at an end listed for it, or two to four doubles at their ends,
     * one of the seat's plays of several (ADR 039 decision 9).
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @param  list<string>  $path
     */
    private static function takes(DominoGame $domino, array $path, int $nowMs): bool
    {
        $hand = $domino->hand();

        return $hand !== null && DominoGame::played($hand, DominoAct::play($domino->ply, $path, $nowMs, false)) !== null;
    }

    /**
     * A seat's own part: its tiles, what it drew, and its plays in its own turn.
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function mine(DominoGame $domino, int $seat): RoomDominoMineData
    {
        $hand = self::shown($domino);
        $turn = $domino->turn() === $seat;
        $legal = $turn ? $domino->legal() : [];

        return new RoomDominoMineData(
            seat: $seat,
            tiles: $hand === null ? [] : DominoTile::names($hand->tiles[$seat]),
            drawn: $hand === null ? [] : DominoTile::names($hand->drawn[$seat] ?? []),
            legal: $legal === [] ? null : array_map(static fn (array $play): array => ['tile' => $play['tile']->name(), 'ends' => $play['ends']], $legal),
            may_yield: $turn && $domino->mayGive(),
            away: $domino->away($seat),
            draw: self::drawOf($domino, $seat),
        );
    }

    /**
     * How many places a seat's draw takes, in its own turn while it is to
     * draw (decision 115); null otherwise.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @return array{take: int}|null
     */
    private static function drawOf(DominoGame $domino, int $seat): ?array
    {
        $drawing = $domino->drawing();

        return $drawing === null || $drawing['seat'] !== $seat ? null : ['take' => $drawing['take']];
    }

    /**
     * A seat's own part of a game of «Telefon 365»: its tiles, what it drew,
     * and in its own turn its plays — one tile at each end listed, the
     * plays of several doubles, each end a tile fits and may not go to —,
     * all of the table and its own tiles (ADR 039 decisions 18, 45).
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function telefonMine(DominoGame $domino, int $seat): RoomDomino365MineData
    {
        $hand = self::shown($domino);
        $turn = $domino->turn() === $seat;
        $legal = $turn ? $domino->legal() : [];
        $together = $turn ? $domino->together() : [];
        $barred = $turn ? $domino->barred() : [];

        return new RoomDomino365MineData(
            seat: $seat,
            tiles: $hand === null ? [] : DominoTile::names($hand->tiles[$seat]),
            drawn: $hand === null ? [] : DominoTile::names($hand->drawn[$seat] ?? []),
            legal: $legal === [] ? null : array_map(static fn (array $play): array => ['tile' => $play['tile']->name(), 'ends' => $play['ends']], $legal),
            together: $together === [] ? null : array_map(static fn (array $play): array => array_map(static fn (array $pair): array => ['tile' => $pair['tile']->name(), 'end' => $pair['end']], $play), $together),
            barred: $barred === [] ? null : array_map(static fn (array $bar): array => ['tile' => $bar['tile']->name(), 'end' => $bar['end'], 'why' => $bar['why']], $barred),
            may_yield: $turn && $domino->mayGive(),
            away: $domino->away($seat),
            draw: self::drawOf($domino, $seat),
        );
    }

    /**
     * The sheet of the hand of «Telefon 365» that just ended, in the phases
     * `sheet` and `over`: «101»'s, with what each side was written from the
     * ends in it and the pips its bonus — or a tied hand's pot — was
     * rounded up from (ADR 039 decisions 18, 45). A knockout has none.
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function telefonSheet(DominoGame $domino): ?RoomDomino365SheetData
    {
        $hand = $domino->sheet();

        if ($hand === null) {
            return null;
        }

        $count = $hand->count ?? throw new LogicException('A hand that is over has its count.');
        $next = $domino->next();
        $winner = $count['winner'];
        $pips = match (true) {
            $winner !== null => array_sum($count['counts']) - $count['counts'][$winner],
            $count['tied'] => array_sum($count['left']),
            default => 0,
        };

        return new RoomDomino365SheetData(
            hand: $hand->number,
            ending: $hand->ending ?? throw new LogicException('A hand that is over has its ending.'),
            by: $hand->by ?? throw new LogicException('A hand that is over has the seat that ended it.'),
            winner: $winner,
            left: array_map(static fn (int $seat): array => ['seat' => $seat, 'tiles' => DominoTile::names($hand->tiles[$seat]), 'pips' => $count['left'][$seat]], array_keys($hand->tiles)),
            counts: array_map(static fn (int $side, int $pips): array => ['side' => $side, 'pips' => $pips], array_keys($count['counts']), $count['counts']),
            gain: $count['gain'],
            pips: $pips,
            scored: self::scoredOf($domino->table, $hand),
            lines: $domino->lines[$hand->number] ?? [],
            next: $next === null ? null : ['seat' => $next[0] ?? throw new LogicException('A hand of «Telefon 365» always names its next opener.'), 'why' => $next[1]],
            until_ms: $domino->untilMs(),
            go_on: $domino->goingOn(),
        );
    }

    /**
     * The sheet of the hand that just ended, in the phases `sheet` and `over`.
     *
     * @param  DominoGame<DominoAccount>  $domino
     */
    private static function sheet(DominoGame $domino): ?RoomDominoSheetData
    {
        $hand = $domino->sheet();

        if ($hand === null) {
            return null;
        }

        $count = $hand->count ?? throw new LogicException('A hand that is over has its count.');
        $next = $domino->next();

        return new RoomDominoSheetData(
            hand: $hand->number,
            ending: $hand->ending ?? throw new LogicException('A hand that is over has its ending.'),
            by: $hand->by ?? throw new LogicException('A hand that is over has the seat that ended it.'),
            winner: $count['winner'],
            left: array_map(static fn (int $seat): array => ['seat' => $seat, 'tiles' => DominoTile::names($hand->tiles[$seat]), 'pips' => $count['left'][$seat]], array_keys($hand->tiles)),
            counts: array_map(static fn (int $side, int $pips): array => ['side' => $side, 'pips' => $pips], array_keys($count['counts']), $count['counts']),
            gain: $count['gain'],
            lines: $domino->lines[$hand->number] ?? [],
            next: $next === null ? null : ['seat' => $next[0], 'why' => $next[1]],
            until_ms: $domino->untilMs(),
            go_on: $domino->goingOn(),
        );
    }

    /**
     * A game's result: how it ended, each seat's row — its player, its
     * side, the points the game gave it less its counted taunts, never
     * below 0, and its side's place, none for a game stopped — the winning
     * side first, then by place and seat; and those taunts.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @return array{ending: string, winner: int|null, dry: bool, standing: list<array{player_id: string|null, seat: int, side: int, points: int, place: int|null}>, spent: list<RoomSpentData>}
     */
    private function result(RoomGame $game, DominoGame $domino, int $nowMs): array
    {
        $spent = RoomTauntCost::spent($game, $nowMs);
        $points = RoomRanking::net(self::outcomePoints($game, $domino), $spent);
        $table = $domino->table;
        $won = $domino->winner !== null;
        $places = self::resultPlaces($domino);
        $rows = array_map(static fn (?string $player, int $seat): array => [
            'player_id' => $player,
            'seat' => $seat,
            'side' => $table->sideOf($seat),
            'points' => $player === null ? 0 : ($points[$player] ?? 0),
            'place' => $won ? $places[$table->sideOf($seat)] : null,
        ], self::seats($game), array_keys(self::seats($game)));

        usort($rows, static fn (array $a, array $b): int => [$a['side'] !== $domino->winner, $a['place'] ?? 0, $a['seat']] <=> [$b['side'] !== $domino->winner, $b['place'] ?? 0, $b['seat']]);

        return [
            'ending' => $won ? RoomDominoResultData::TARGET : RoomDominoResultData::STOPPED,
            'winner' => $domino->winner,
            'dry' => $domino->dry(),
            'standing' => $rows,
            'spent' => array_values(array_map(
                static fn (string $player): RoomSpentData => new RoomSpentData($player, $spent[$player]),
                array_filter(self::seats($game), static fn (?string $player): bool => $player !== null && ($spent[$player] ?? 0) > 0),
            )),
        ];
    }

    /**
     * Each side's place in a finished game's result: the winning side is
     * first — even when a knockout ended the game while another side led
     * on points — and the other sides follow in dense rank by their balances.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @return array<int, int>
     */
    private static function resultPlaces(DominoGame $domino): array
    {
        if ($domino->winner === null) {
            return [];
        }

        $others = [];

        foreach ($domino->ledger->balances() as $side => $balance) {
            if ($side !== $domino->winner) {
                $others[$side] = $balance;
            }
        }

        $places = [$domino->winner => 1];

        foreach (DenseRank::places($others) as $side => $place) {
            $places[$side] = $place + 1;
        }

        return $places;
    }

    /**
     * What the game gives each player (ADR 038 decisions 30–31, ADR 039
     * decision 15): `MATCH_WIN` to each player of the side that won — by
     * the target or a knockout —, `DRY_WIN` after a dry or a double win;
     * nothing to anyone else, to a computer's seat or in a game without a
     * result.
     *
     * @param  DominoGame<DominoAccount>  $domino
     * @return array<string, int>
     */
    private static function outcomePoints(RoomGame $game, DominoGame $domino): array
    {
        if ($domino->phase !== RoomDominoPhase::Over || $domino->winner === null) {
            return [];
        }

        $table = $domino->table;
        $points = [];

        foreach (self::seats($game) as $seat => $player) {
            if ($player !== null && $table->sideOf($seat) === $domino->winner) {
                $points[$player] = $domino->dry() ? RoomPointsRule::DRY_WIN : RoomPointsRule::MATCH_WIN;
            }
        }

        return $points;
    }

    /**
     * The game's seats in the order of the turns, each a `room_players.id`
     * or null — the computer's.
     *
     * @return list<string|null>
     */
    private static function seats(RoomGame $game): array
    {
        return $game->seats ?? [];
    }

    private static function table(RoomGame $game): RoomTable
    {
        return $game->dominoTable() ?? throw new LogicException('A domino game has its table.');
    }

    /** The seat a row holds in the game, or null for a row with no seat. */
    private static function seatOf(RoomGame $game, ?string $playerId): ?int
    {
        $seat = $playerId === null ? false : array_search($playerId, self::seats($game), true);

        return $seat === false ? null : $seat;
    }
}
