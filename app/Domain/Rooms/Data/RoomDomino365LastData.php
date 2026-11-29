<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Rooms\Support\Domino\DominoTile;
use InvalidArgumentException;

/**
 * The latest turn act of a hand of «Telefon 365» and what followed it by
 * itself, in the state (docs/architecture.md §12 "Telefon 365", ADR 039
 * decisions 18 and 45): whose it was; a play's tiles at their ends — one
 * tile, or the doubles of one play in the order of the ends, the end null
 * only for a hand's first tile — and the points it was written (decision
 * 34), or a «Sən aç» with none; whether the server played it for the seat;
 * and each seat that then drew — how many, never which — or passed.
 *
 * @phpstan-import-type RoomDominoThenArray from RoomDominoLastData
 *
 * @phpstan-type RoomDomino365LaidArray array{tile: string, end: string|null}
 * @phpstan-type RoomDomino365LastArray array{seat: int, kind: string, laid: list<RoomDomino365LaidArray>, points: int, stood_in: bool, then: list<RoomDominoThenArray>}
 */
final readonly class RoomDomino365LastData
{
    /**
     * @param  string  $kind  `play` or `yield`
     * @param  list<RoomDomino365LaidArray>  $laid
     * @param  list<RoomDominoThenArray>  $then
     */
    public function __construct(
        public int $seat,
        public string $kind,
        public array $laid,
        public int $points,
        public bool $stood_in,
        public array $then,
    ) {
        $play = $kind === RoomDominoLastData::PLAY;
        $first = $laid !== [] && $laid[0]['end'] === null;

        $wrong = match (true) {
            ! in_array($kind, [RoomDominoLastData::PLAY, RoomDominoLastData::YIELD], true) => 'A turn act is a play or a give.',
            $play === ($laid === []) || count($laid) > count(DominoTile::ENDS) => 'A play lays one tile or up to four doubles, a give none.',
            array_filter($laid, static fn (array $pair): bool => DominoTile::tryOf($pair['tile']) === null || ($pair['end'] !== null && ! DominoTile::isAnyEnd($pair['end']))) !== [] => 'A tile is named as one of the 28, at one of the four ends.',
            $first && count($laid) > 1 => 'A hand\'s first play is one tile.',
            ! $first && array_filter($laid, static fn (array $pair): bool => $pair['end'] === null) !== [] => 'A tile after the first is laid at an end.',
            count($laid) > 1 && array_filter($laid, static fn (array $pair): bool => DominoTile::tryOf($pair['tile'])?->isDouble() !== true) !== [] => 'Only doubles go together.',
            $points < 0 || $points % 5 !== 0 || (! $play && $points !== 0) => 'A play is written a multiple of five, a give nothing.',
            ! $play && $then !== [] => 'Nothing follows a give by itself.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
    }

    /**
     * @param  RoomDomino365LastArray  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['seat'], $data['kind'], $data['laid'], $data['points'], $data['stood_in'], $data['then']);
    }

    /**
     * @return RoomDomino365LastArray
     */
    public function toArray(): array
    {
        return [
            'seat' => $this->seat,
            'kind' => $this->kind,
            'laid' => array_map(static fn (array $pair): array => ['tile' => $pair['tile'], 'end' => $pair['end']], $this->laid),
            'points' => $this->points,
            'stood_in' => $this->stood_in,
            'then' => array_map(static fn (array $step): array => ['seat' => $step['seat'], 'drew' => $step['drew'], 'passed' => $step['passed']], $this->then),
        ];
    }
}
