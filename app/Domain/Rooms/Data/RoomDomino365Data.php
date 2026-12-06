<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Support\Domino\DominoTile;
use InvalidArgumentException;

/**
 * A game of «Telefon 365» in the room's state, as one viewer may see it
 * (docs/architecture.md §12 "Telefon 365" → "The state's domino", ADR 039
 * decisions 18 and 45; zod `RoomDomino365`, a strict union by phase): the
 * shape `domino` has for a game of `domino_365`, beside «101»'s
 * `RoomDominoData`. Built for its viewer by `DominoDriver::part()` as
 * «101»'s is (ADR 038 decisions 6–8): every seat's tiles are a count, the
 * boneyard is a count, a seat's own tiles — `mine`, with its plays, its
 * plays of several doubles and its barred ends — reach that seat's player
 * alone, and a tile is named only on the table, in the latest play and on
 * a hand's sheet once the hand is over.
 *
 * Beside «101»'s: each side's balance with whether it stands at the 300
 * line; the pot (`bank`); the row with the telephone's place in it and its
 * two arms, always both, empty until a tile lies there; the ends, up to
 * four in the one order, each with what it counts, and their sum; what
 * each side was written from the ends in the hand; the latest play's tiles
 * and points. A game a play of 35 won is `over` with the hand it stopped
 * and no sheet (ADR 039 decision 28).
 *
 * @phpstan-import-type RoomDominoSeatArray from RoomDominoSeatData
 * @phpstan-import-type RoomDomino365SideArray from RoomDomino365SideData
 * @phpstan-import-type RoomDominoHandArray from RoomDominoHandData
 * @phpstan-import-type RoomDominoPileArray from RoomDominoPileData
 * @phpstan-import-type RoomDominoPlacedArray from RoomDominoData
 * @phpstan-import-type RoomDominoBoneyardArray from RoomDominoData
 * @phpstan-import-type RoomDomino365LastArray from RoomDomino365LastData
 * @phpstan-import-type RoomDomino365MineArray from RoomDomino365MineData
 * @phpstan-import-type RoomDomino365SheetArray from RoomDomino365SheetData
 * @phpstan-import-type RoomDomino365ScoredArray from RoomDomino365SheetData
 * @phpstan-import-type RoomDomino365ResultArray from RoomDomino365ResultData
 *
 * @phpstan-type RoomDomino365ArmedArray array{tile: string, near: int, far: int}
 * @phpstan-type RoomDomino365ArmsArray array{up: list<RoomDomino365ArmedArray>, down: list<RoomDomino365ArmedArray>}
 * @phpstan-type RoomDomino365EndArray array{end: string, number: int, counts: int}
 * @phpstan-type RoomDomino365Array array{phase: string, starts_ms: int, seats: list<RoomDominoSeatArray>, sides: list<RoomDomino365SideArray>, bank: int, hand: RoomDominoHandArray|null, ply: int, turn: int|null, since_ms: int|null, flag_ms: int|null, line: list<RoomDominoPlacedArray>, first: int|null, phone: int|null, arms: RoomDomino365ArmsArray, ends: list<RoomDomino365EndArray>, sum: int, scored: list<RoomDomino365ScoredArray>, boneyard: RoomDominoBoneyardArray, pile: RoomDominoPileArray|null, last: RoomDomino365LastArray|null, mine: RoomDomino365MineArray|null, sheet: RoomDomino365SheetArray|null, result: RoomDomino365ResultArray|null}
 */
final readonly class RoomDomino365Data
{
    /**
     * @param  list<RoomDominoSeatData>  $seats  in the order of the turns
     * @param  list<RoomDomino365SideData>  $sides  in the server's order
     * @param  list<RoomDominoPlacedArray>  $line  the row, from its left end to its right
     * @param  RoomDomino365ArmsArray  $arms  from the telephone outwards
     * @param  list<RoomDomino365EndArray>  $ends  in the one order of the ends; empty before the first tile
     * @param  list<RoomDomino365ScoredArray>  $scored  in the order of the sides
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
        public ?int $phone,
        public array $arms,
        public array $ends,
        public int $sum,
        public array $scored,
        public array $boneyard,
        public ?RoomDominoPileData $pile,
        public ?RoomDomino365LastData $last,
        public ?RoomDomino365MineData $mine,
        public ?RoomDomino365SheetData $sheet,
        public ?RoomDomino365ResultData $result,
    ) {
        $playing = $phase === RoomDominoPhase::Play;
        $over = $phase === RoomDominoPhase::Over;
        $deal = $phase === RoomDominoPhase::Deal;
        $armed = [...$arms['up'], ...$arms['down']];
        $names = [...array_column($line, 'tile'), ...array_column($armed, 'tile')];
        $sideCount = count($sides);

        $wrong = match (true) {
            array_map(static fn (RoomDominoSeatData $seat): int => $seat->seat, $seats) !== range(0, max(0, count($seats) - 1)) || count($seats) < 2 => 'A table has two to four seats, in the order of the turns.',
            array_filter($names, static fn (string $tile): bool => DominoTile::tryOf($tile) === null) !== [] || count($names) !== count(array_unique($names)) => 'A tile is named as one of the 28, and lies once.',
            ($line === []) !== ($first === null) || ($line === []) !== ($ends === []) => 'A line has its first tile and its ends once a tile lies.',
            $phone !== null && (! isset($line[$phone]) || DominoTile::tryOf($line[$phone]['tile'])?->isDouble() !== true) => 'The telephone is a double of the row.',
            $phone === null && $armed !== [] => 'Only a telephone has arms.',
            $ends !== [] && array_column($ends, 'end') !== ($phone === null ? [DominoTile::LEFT, DominoTile::RIGHT] : DominoTile::ENDS) => 'The ends are the row\'s two, and the arms\' two once the telephone lies, in the one order.',
            $sum !== array_sum(array_column($ends, 'counts')) => 'The sum is the total of what the ends count.',
            array_column($scored, 'side') !== range(0, max(0, $sideCount - 1)) => 'Each side has its points of the hand, in the order of the sides.',
            $boneyard['reserve'] !== 1 || $boneyard['closed'] => 'The last tile of the boneyard is never drawn, and the boneyard is never closed.',
            $playing !== ($turn !== null) || $playing !== ($since_ms !== null) || $playing !== ($flag_ms !== null) => 'Only a hand being played has a seat to move, since when and its flag.',
            $phase === RoomDominoPhase::Countdown && ($hand !== null || $line !== [] || $last !== null) => 'Before the first hand nothing is dealt or played.',
            $phase !== RoomDominoPhase::Countdown && ! $over && $hand === null => 'A hand is open, or was last.',
            $hand !== null && ! $hand->why->in365() => 'A hand of «Telefon 365» opens for its own reasons, never by the fewest pips.',
            ($phase === RoomDominoPhase::Countdown || $playing) && $sheet !== null => 'A sheet shows only between hands and at the end.',
            $phase === RoomDominoPhase::Sheet && $sheet?->until_ms === null => 'The pause between hands has the sheet of the hand that ended, and the next opening.',
            $over && $sheet?->until_ms !== null => 'No hand follows a game that is over.',
            $over !== ($result !== null) => 'A game has its result once it is over, and only then.',
            $result?->ending === RoomDomino365ResultData::KNOCKOUT && ($sheet !== null || $hand === null || $last?->kind !== RoomDominoLastData::PLAY) => 'A knockout ends the game at its play: the hand it stopped, no sheet.',
            $mine !== null && ($mine->legal !== null || $mine->together !== null || $mine->barred !== null) && ! ($playing && $mine->seat === $turn) => 'Plays are offered to the seat to move alone, in its turn.',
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
     * Whether the server may be to play a turn now or soon, as
     * `RoomDominoData::serverToPlay()` says of a game of «101».
     */
    public function serverToPlay(int $nowMs, int $withinMs): bool
    {
        return RoomDominoData::serverPlays($this->phase, $this->starts_ms, $this->sheet?->until_ms, $this->turn, $this->flag_ms, $this->seats, $nowMs, $withinMs, $this->pile);
    }

    /**
     * @param  array<string, mixed>  $data  a `RoomDomino365Array`, as the state's own `fromArray()` passes it
     */
    public static function fromArray(array $data): self
    {
        /** @var RoomDomino365Array $data */
        return new self(
            phase: RoomDominoPhase::from($data['phase']),
            starts_ms: $data['starts_ms'],
            seats: array_map(RoomDominoSeatData::fromArray(...), $data['seats']),
            sides: array_map(RoomDomino365SideData::fromArray(...), $data['sides']),
            bank: $data['bank'],
            hand: $data['hand'] === null ? null : RoomDominoHandData::fromArray($data['hand']),
            ply: $data['ply'],
            turn: $data['turn'],
            since_ms: $data['since_ms'],
            flag_ms: $data['flag_ms'],
            line: $data['line'],
            first: $data['first'],
            phone: $data['phone'],
            arms: $data['arms'],
            ends: $data['ends'],
            sum: $data['sum'],
            scored: $data['scored'],
            boneyard: $data['boneyard'],
            pile: $data['pile'] === null ? null : RoomDominoPileData::fromArray($data['pile']),
            last: $data['last'] === null ? null : RoomDomino365LastData::fromArray($data['last']),
            mine: $data['mine'] === null ? null : RoomDomino365MineData::fromArray($data['mine']),
            sheet: $data['sheet'] === null ? null : RoomDomino365SheetData::fromArray($data['sheet']),
            result: $data['result'] === null ? null : RoomDomino365ResultData::fromArray($data['result']),
        );
    }

    /**
     * @return RoomDomino365Array
     */
    public function toArray(): array
    {
        return [
            'phase' => $this->phase->value,
            'starts_ms' => $this->starts_ms,
            'seats' => array_map(static fn (RoomDominoSeatData $seat): array => $seat->toArray(), $this->seats),
            'sides' => array_map(static fn (RoomDomino365SideData $side): array => $side->toArray(), $this->sides),
            'bank' => $this->bank,
            'hand' => $this->hand?->toArray(),
            'ply' => $this->ply,
            'turn' => $this->turn,
            'since_ms' => $this->since_ms,
            'flag_ms' => $this->flag_ms,
            'line' => array_map(static fn (array $placed): array => ['tile' => $placed['tile'], 'left' => $placed['left'], 'right' => $placed['right']], $this->line),
            'first' => $this->first,
            'phone' => $this->phone,
            'arms' => ['up' => self::armed($this->arms['up']), 'down' => self::armed($this->arms['down'])],
            'ends' => array_map(static fn (array $end): array => ['end' => $end['end'], 'number' => $end['number'], 'counts' => $end['counts']], $this->ends),
            'sum' => $this->sum,
            'scored' => array_map(static fn (array $row): array => ['side' => $row['side'], 'points' => $row['points']], $this->scored),
            'boneyard' => ['tiles' => $this->boneyard['tiles'], 'reserve' => $this->boneyard['reserve'], 'closed' => $this->boneyard['closed']],
            'pile' => $this->pile?->toArray(),
            'last' => $this->last?->toArray(),
            'mine' => $this->mine?->toArray(),
            'sheet' => $this->sheet?->toArray(),
            'result' => $this->result?->toArray(),
        ];
    }

    /**
     * @param  list<RoomDomino365ArmedArray>  $branch
     * @return list<RoomDomino365ArmedArray>
     */
    private static function armed(array $branch): array
    {
        return array_map(static fn (array $armed): array => ['tile' => $armed['tile'], 'near' => $armed['near'], 'far' => $armed['far']], $branch);
    }
}
