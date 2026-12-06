<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Rooms\Support\Domino\DominoTile;
use InvalidArgumentException;

/**
 * A seat's own part of a game of «Telefon 365», for that seat's player
 * alone (docs/architecture.md §12 "Telefon 365", ADR 039 decisions 18 and
 * 45): the tiles it holds, those it drew after the latest turn act, and —
 * only in its own turn — its plays: each tile with the ends it may go to,
 * the plays of several doubles, and each end a tile fits and may not go
 * to, with why (T13 `five`, T14 `closing`), all made of the table and the
 * seat's own tiles; whether it may give the opening, and whether it is
 * away. Never in a watcher's state, a host's who does not sit, or the
 * screen's. A list with nothing in it is null.
 *
 * @phpstan-import-type RoomDominoLegalArray from RoomDominoMineData
 *
 * @phpstan-type RoomDomino365PairArray array{tile: string, end: string}
 * @phpstan-type RoomDomino365BarredArray array{tile: string, end: string, why: string}
 * @phpstan-type RoomDomino365MineArray array{seat: int, tiles: list<string>, drawn: list<string>, legal: list<RoomDominoLegalArray>|null, together: list<list<RoomDomino365PairArray>>|null, barred: list<RoomDomino365BarredArray>|null, may_yield: bool, away: bool, draw: array{take: int}|null}
 */
final readonly class RoomDomino365MineData
{
    /** Why a tile may not go to an end it fits: T13 and T14, as the judge names them. */
    private const array WHY = ['five', 'closing'];

    /**
     * @param  array{take: int}|null  $draw  in its own turn while it is to draw (ADR 038 decision 115): how many places its draw takes; null otherwise
     * @param  list<string>  $tiles
     * @param  list<string>  $drawn
     * @param  list<RoomDominoLegalArray>|null  $legal
     * @param  list<list<RoomDomino365PairArray>>|null  $together
     * @param  list<RoomDomino365BarredArray>|null  $barred
     */
    public function __construct(
        public int $seat,
        public array $tiles,
        public array $drawn,
        public ?array $legal,
        public ?array $together,
        public ?array $barred,
        public bool $may_yield,
        public bool $away,
        public ?array $draw = null,
    ) {
        $played = [
            ...array_map(static fn (array $play): string => $play['tile'], $legal ?? []),
            ...array_map(static fn (array $pair): string => $pair['tile'], array_merge([], ...($together ?? []))),
            ...array_map(static fn (array $bar): string => $bar['tile'], $barred ?? []),
        ];
        $ends = [
            ...array_merge([], ...array_map(static fn (array $play): array => $play['ends'], $legal ?? [])),
            ...array_map(static fn (array $pair): string => $pair['end'], array_merge([], ...($together ?? []))),
            ...array_map(static fn (array $bar): string => $bar['end'], $barred ?? []),
        ];

        $wrong = match (true) {
            array_filter([...$tiles, ...$played], static fn (string $tile): bool => DominoTile::tryOf($tile) === null) !== [] => 'A tile is named as one of the 28.',
            array_filter($ends, static fn (string $end): bool => ! DominoTile::isAnyEnd($end)) !== [] => 'An end is one of the four.',
            array_diff($drawn, $tiles) !== [] || array_diff($played, $tiles) !== [] => 'A seat draws and plays only tiles it holds.',
            $legal === [] || $together === [] || $barred === [] => 'A list with nothing in it is null.',
            $draw !== null && ($legal !== null || $draw['take'] !== 1) => 'A seat that is to draw has no play, and draws one place (T16).',
            $together !== null && $legal === null => 'Doubles go together only when each is a play.',
            array_filter($together ?? [], static fn (array $play): bool => count($play) < 2 || array_filter($play, static fn (array $pair): bool => DominoTile::tryOf($pair['tile'])?->isDouble() !== true) !== []) !== [] => 'A play of several tiles is two to four doubles.',
            array_filter($barred ?? [], static fn (array $bar): bool => ! in_array($bar['why'], self::WHY, true)) !== [] => 'A tile is barred for covering an open 5-5 or closing without points.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
    }

    /**
     * @param  RoomDomino365MineArray  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['seat'], $data['tiles'], $data['drawn'], $data['legal'], $data['together'], $data['barred'], $data['may_yield'], $data['away'], $data['draw']);
    }

    /**
     * @return RoomDomino365MineArray
     */
    public function toArray(): array
    {
        return [
            'seat' => $this->seat,
            'tiles' => $this->tiles,
            'drawn' => $this->drawn,
            'legal' => $this->legal === null ? null : array_map(static fn (array $play): array => ['tile' => $play['tile'], 'ends' => $play['ends']], $this->legal),
            'together' => $this->together === null ? null : array_map(static fn (array $play): array => array_map(static fn (array $pair): array => ['tile' => $pair['tile'], 'end' => $pair['end']], $play), $this->together),
            'barred' => $this->barred === null ? null : array_map(static fn (array $bar): array => ['tile' => $bar['tile'], 'end' => $bar['end'], 'why' => $bar['why']], $this->barred),
            'may_yield' => $this->may_yield,
            'away' => $this->away,
            'draw' => $this->draw === null ? null : ['take' => $this->draw['take']],
        ];
    }
}
