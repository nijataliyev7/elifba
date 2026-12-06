<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Support\Domino\DominoTile;
use InvalidArgumentException;

/**
 * A domino game in the room's state, as one viewer may see it (docs/
 * architecture.md §12 "Hidden hands", "The state's domino", ADR 038
 * decisions 6–8 and 38; zod `RoomDomino`, a strict union by phase): the
 * latest game of the room when it is a domino game, live or over. Built
 * for its viewer by `DominoDriver::part()`: every seat's tiles are a count,
 * the boneyard is a count, and a seat's own tiles — `mine` — reach that
 * seat's player alone; a watcher, a host who does not sit and the screen
 * get none. Tiles are named only where they are public: the line, the
 * latest play, and from the moment a hand is over every seat's tiles left
 * (`sheet.left`). Everything is replayed from the acts and the seed
 * (`DominoGame`), and the seed is never in it.
 *
 * From Y13 (`v: 13`, ADR 038 decisions 119, 122 and 132) a game taken by
 * hand has its `pile` — public, the same for every viewer, a tile under a
 * place only once the pile is open — and its seat to move, while it is to
 * draw, `mine.draw`; a game dealt by the server has `pile` null.
 *
 * The constructor holds the shape of each phase, as the zod union does:
 *
 * - `countdown` (before the first hand opens at `starts_ms`): no hand, no
 *   turn, an empty line, no act, no sheet, no result;
 * - `deal` (Y13, ADR 038 decisions 110–114 and 133, a game taken by hand
 *   alone): the hand being dealt and its pile, every seat's count the
 *   places it took, the viewer's tiles face down — none in `mine` —; no
 *   turn, an empty line, no act, no sheet, no result;
 * - `play`: the hand that is open, the seat to move, since when and its
 *   flag; no sheet, no result;
 * - `sheet` (the pause after a hand): the hand that ended and its sheet,
 *   with who opens next and when; no turn, no result;
 * - `over`: no turn, the result, and the last hand's sheet when the game
 *   ended at a hand's end — none when it was stopped inside one.
 *
 * @phpstan-import-type RoomDominoSeatArray from RoomDominoSeatData
 * @phpstan-import-type RoomDominoSideArray from RoomDominoSideData
 * @phpstan-import-type RoomDominoHandArray from RoomDominoHandData
 * @phpstan-import-type RoomDominoPileArray from RoomDominoPileData
 * @phpstan-import-type RoomDominoLastArray from RoomDominoLastData
 * @phpstan-import-type RoomDominoMineArray from RoomDominoMineData
 * @phpstan-import-type RoomDominoSheetArray from RoomDominoSheetData
 * @phpstan-import-type RoomDominoResultArray from RoomDominoResultData
 *
 * @phpstan-type RoomDominoPlacedArray array{tile: string, left: int, right: int}
 * @phpstan-type RoomDominoEndArray array{end: string, number: int}
 * @phpstan-type RoomDominoBoneyardArray array{tiles: int, reserve: int, closed: bool}
 * @phpstan-type RoomDominoArray array{phase: string, starts_ms: int, seats: list<RoomDominoSeatArray>, sides: list<RoomDominoSideArray>, bank: int, hand: RoomDominoHandArray|null, ply: int, turn: int|null, since_ms: int|null, flag_ms: int|null, line: list<RoomDominoPlacedArray>, first: int|null, ends: list<RoomDominoEndArray>, boneyard: RoomDominoBoneyardArray, pile: RoomDominoPileArray|null, last: RoomDominoLastArray|null, mine: RoomDominoMineArray|null, sheet: RoomDominoSheetArray|null, result: RoomDominoResultArray|null}
 */
final readonly class RoomDominoData
{
    /**
     * @param  list<RoomDominoSeatData>  $seats  in the order of the turns
     * @param  list<RoomDominoSideData>  $sides  in the server's order
     * @param  list<RoomDominoPlacedArray>  $line  from the left end to the right
     * @param  list<RoomDominoEndArray>  $ends  empty before the first tile
     * @param  RoomDominoBoneyardArray  $boneyard
     */
    public function __construct(
        public RoomDominoPhase $phase,
        public int $starts_ms,
        public array $seats,
        public array $sides,
        public int $bank,
        public ?RoomDominoHandData $hand,
        public int $ply,
        public ?int $turn,
        public ?int $since_ms,
        public ?int $flag_ms,
        public array $line,
        public ?int $first,
        public array $ends,
        public array $boneyard,
        public ?RoomDominoPileData $pile,
        public ?RoomDominoLastData $last,
        public ?RoomDominoMineData $mine,
        public ?RoomDominoSheetData $sheet,
        public ?RoomDominoResultData $result,
    ) {
        $playing = $phase === RoomDominoPhase::Play;
        $over = $phase === RoomDominoPhase::Over;
        $deal = $phase === RoomDominoPhase::Deal;

        $wrong = match (true) {
            array_map(static fn (RoomDominoSeatData $seat): int => $seat->seat, $seats) !== range(0, max(0, count($seats) - 1)) || count($seats) < 2 => 'A table has two to four seats, in the order of the turns.',
            array_filter($line, static fn (array $placed): bool => DominoTile::tryOf($placed['tile']) === null) !== [] => 'A tile is named as one of the 28.',
            ($line === []) !== ($first === null) || ($line === []) !== ($ends === []) => 'A line has its first tile and its two ends once a tile lies.',
            $playing !== ($turn !== null) || $playing !== ($since_ms !== null) || $playing !== ($flag_ms !== null) => 'Only a hand being played has a seat to move, since when and its flag.',
            $phase === RoomDominoPhase::Countdown && ($hand !== null || $line !== [] || $last !== null) => 'Before the first hand nothing is dealt or played.',
            $phase !== RoomDominoPhase::Countdown && ! $over && $hand === null => 'A hand is open, or was last.',
            $hand !== null && ! $hand->why->in101() => 'A hand of «101» opens for its own reasons.',
            ($phase === RoomDominoPhase::Countdown || $playing) && $sheet !== null => 'A sheet shows only between hands and at the end.',
            $phase === RoomDominoPhase::Sheet && $sheet?->until_ms === null => 'The pause between hands has the sheet of the hand that ended, and the next opening.',
            $over && $sheet?->until_ms !== null => 'No hand follows a game that is over.',
            $over !== ($result !== null) => 'A domino game has its result once it is over, and only then.',
            $mine?->legal !== null && ! ($playing && $mine->seat === $turn) => 'Plays are offered to the seat to move alone, in its turn.',
            $mine !== null && $mine->may_yield && ! ($playing && $mine->seat === $turn) => 'Only the seat to move may give the opening.',
            $deal && ($hand === null || $hand->number !== $pile?->hand || $line !== [] || $last !== null || $sheet !== null || $result !== null) => 'A deal is of the hand it lays, before anything of it is played.',
            $deal && $mine !== null && ($mine->tiles !== [] || $mine->drawn !== [] || $mine->legal !== null || $mine->may_yield) => 'A tile taken at the deal stays face down until the deal stands.',
            $pile?->until_ms !== null && ! $deal => 'Only a deal being taken has its flag.',
            $pile?->thrown !== null && ! $deal && ! $over => 'A deal R4 threw is taken again before anything is played.',
            $pile?->draw !== null && ! ($playing && $pile->draw['seat'] === $turn) => 'Only the seat to move is to draw, in its turn.',
            $mine?->draw !== null && ($pile?->draw === null || $pile->draw['seat'] !== $mine->seat) => 'A seat is told its draw only while it is to draw.',
            $hand !== null && $hand->opener === null && ! $deal && ! $over => 'A hand has its opener once its deal stands.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
    }

    /**
     * Whether the server may be to play a turn now or soon — a seat without
     * a player, a seat whose player left or is away, a flag within
     * `$withinMs` of `$nowMs`, or a hand that opens within it, whose opener
     * may be one the server plays for: what a controller asks before it
     * hands `PlayComputerMove` to `defer()`, which decides (ADR 038
     * decisions 25, 76 and 83). In a deal (decision 123): a seat the server
     * plays is short while every player's seat holds its seven, the deal's
     * flag is within `$withinMs`, or a thrown deal's next pile is laid
     * within it.
     */
    public function serverToPlay(int $nowMs, int $withinMs): bool
    {
        return self::serverPlays($this->phase, $this->starts_ms, $this->sheet?->until_ms, $this->turn, $this->flag_ms, $this->seats, $nowMs, $withinMs, $this->pile);
    }

    /**
     * `serverToPlay()` of a domino game of either shape, from what it says
     * of its phase, its next opening, its seat to move and that seat's flag.
     *
     * @param  list<RoomDominoSeatData>  $seats
     */
    public static function serverPlays(RoomDominoPhase $phase, int $startsMs, ?int $untilMs, ?int $turn, ?int $flagMs, array $seats, int $nowMs, int $withinMs, ?RoomDominoPileData $pile = null): bool
    {
        if ($phase === RoomDominoPhase::Deal && $pile !== null) {
            $at = $pile->thrown['until_ms'] ?? $pile->until_ms;

            if ($at !== null && $at - $nowMs <= $withinMs) {
                return true;
            }

            $short = array_filter($seats, static fn (RoomDominoSeatData $seat): bool => $seat->tiles < $pile->each);
            $players = array_filter($short, static fn (RoomDominoSeatData $seat): bool => $seat->standing === RoomSeatStanding::Playing);

            return $pile->until_ms !== null && $short !== [] && $players === [];
        }

        $opens = match ($phase) {
            RoomDominoPhase::Countdown => $startsMs,
            RoomDominoPhase::Sheet => $untilMs,
            default => null,
        };

        if ($opens !== null) {
            return $opens - $nowMs <= $withinMs;
        }

        if ($phase !== RoomDominoPhase::Play || $turn === null || $flagMs === null) {
            return false;
        }

        $seat = $seats[$turn] ?? null;

        return $seat === null || $seat->standing !== RoomSeatStanding::Playing || $flagMs - $nowMs <= $withinMs;
    }

    /**
     * @param  array<string, mixed>  $data  a `RoomDominoArray`, as the state's own `fromArray()` passes it
     */
    public static function fromArray(array $data): self
    {
        /** @var RoomDominoArray $data */
        return new self(
            phase: RoomDominoPhase::from($data['phase']),
            starts_ms: $data['starts_ms'],
            seats: array_map(RoomDominoSeatData::fromArray(...), $data['seats']),
            sides: array_map(RoomDominoSideData::fromArray(...), $data['sides']),
            bank: $data['bank'],
            hand: $data['hand'] === null ? null : RoomDominoHandData::fromArray($data['hand']),
            ply: $data['ply'],
            turn: $data['turn'],
            since_ms: $data['since_ms'],
            flag_ms: $data['flag_ms'],
            line: $data['line'],
            first: $data['first'],
            ends: $data['ends'],
            boneyard: $data['boneyard'],
            pile: $data['pile'] === null ? null : RoomDominoPileData::fromArray($data['pile']),
            last: $data['last'] === null ? null : RoomDominoLastData::fromArray($data['last']),
            mine: $data['mine'] === null ? null : RoomDominoMineData::fromArray($data['mine']),
            sheet: $data['sheet'] === null ? null : RoomDominoSheetData::fromArray($data['sheet']),
            result: $data['result'] === null ? null : RoomDominoResultData::fromArray($data['result']),
        );
    }

    /**
     * @return RoomDominoArray
     */
    public function toArray(): array
    {
        return [
            'phase' => $this->phase->value,
            'starts_ms' => $this->starts_ms,
            'seats' => array_map(static fn (RoomDominoSeatData $seat): array => $seat->toArray(), $this->seats),
            'sides' => array_map(static fn (RoomDominoSideData $side): array => $side->toArray(), $this->sides),
            'bank' => $this->bank,
            'hand' => $this->hand?->toArray(),
            'ply' => $this->ply,
            'turn' => $this->turn,
            'since_ms' => $this->since_ms,
            'flag_ms' => $this->flag_ms,
            'line' => array_map(static fn (array $placed): array => ['tile' => $placed['tile'], 'left' => $placed['left'], 'right' => $placed['right']], $this->line),
            'first' => $this->first,
            'ends' => array_map(static fn (array $end): array => ['end' => $end['end'], 'number' => $end['number']], $this->ends),
            'boneyard' => ['tiles' => $this->boneyard['tiles'], 'reserve' => $this->boneyard['reserve'], 'closed' => $this->boneyard['closed']],
            'pile' => $this->pile?->toArray(),
            'last' => $this->last?->toArray(),
            'mine' => $this->mine?->toArray(),
            'sheet' => $this->sheet?->toArray(),
            'result' => $this->result?->toArray(),
        ];
    }
}
