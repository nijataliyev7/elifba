<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Domain\Rooms\Support\Domino\DominoTile;
use InvalidArgumentException;

/**
 * The face-down pile of a domino game taken by hand, in the state (docs/
 * architecture.md §12 "Tiles taken face down", ADR 038 decisions 108–122
 * and 132; zod `RoomDominoPile`): whose pile it is — the hand and the try
 * —, its seal, how many tiles a seat takes, the deal's flag while seats
 * take, every place — who took it, whether the server took it for that
 * seat, and its tile only once the pile is open —, R4's reasons when it
 * threw the deal, the salt once the pile is open, and the seat to move and
 * how many places it takes while it is to draw. Nothing of it differs by
 * viewer: every key is public, or opened to everyone at once.
 *
 * @phpstan-type RoomDominoPlaceArray array{place: int, by: int|null, stood_in: bool, tile: string|null}
 * @phpstan-type RoomDominoThrownReasonArray array{seat: int, doubles: int}|array{seat: int, number: int, tiles: int}
 * @phpstan-type RoomDominoThrownArray array{why: list<RoomDominoThrownReasonArray>, until_ms: int}
 * @phpstan-type RoomDominoPileDrawArray array{seat: int, take: int}
 * @phpstan-type RoomDominoPileArray array{hand: int, try: int, seal: string, each: int, until_ms: int|null, places: list<RoomDominoPlaceArray>, thrown: RoomDominoThrownArray|null, open: array{salt: string}|null, draw: RoomDominoPileDrawArray|null}
 */
final readonly class RoomDominoPileData
{
    /**
     * @param  list<RoomDominoPlaceArray>  $places  all 28, in the order of the places
     * @param  RoomDominoThrownArray|null  $thrown
     * @param  array{salt: string}|null  $open
     * @param  RoomDominoPileDrawArray|null  $draw
     */
    public function __construct(
        public int $hand,
        public int $try,
        public string $seal,
        public int $each,
        public ?int $until_ms,
        public array $places,
        public ?array $thrown,
        public ?array $open,
        public ?array $draw,
    ) {
        $tiles = array_values(array_filter(array_column($places, 'tile'), static fn (?string $tile): bool => $tile !== null));

        $wrong = match (true) {
            $hand < 1 || $try < 0 => 'A pile is of a hand, from 1, at a try, from 0.',
            preg_match('/^[0-9a-f]{64}$/', $seal) !== 1 => 'A seal is a SHA-256 in lowercase hexadecimal.',
            array_column($places, 'place') !== range(1, DominoPile::PLACES) => 'A pile has its 28 places, in their order.',
            array_filter($places, static fn (array $place): bool => $place['by'] === null && $place['stood_in']) !== [] => 'Only a taken place was taken by the server.',
            ($open === null) !== ($tiles === []) || ($open !== null && count($tiles) !== DominoPile::PLACES) => 'A pile shows every tile once it is open, and none before.',
            array_filter($tiles, static fn (string $tile): bool => DominoTile::tryOf($tile) === null) !== [] || count(array_unique($tiles)) !== count($tiles) => 'A tile is named as one of the 28, and lies once.',
            $open !== null && preg_match('/^[0-9a-f]{64}$/', $open['salt']) !== 1 => 'A salt is 32 bytes in lowercase hexadecimal.',
            $thrown !== null && ($open === null || $until_ms !== null || $thrown['why'] === []) => 'A thrown deal is open, has its reasons, and is taken from no more.',
            $draw !== null && ($until_ms !== null || $thrown !== null || $draw['take'] < 1 || $draw['take'] > 2) => 'A seat draws one place or two, after the deal.',
            $until_ms !== null && $open !== null => 'An open pile is taken from no more.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
    }

    /**
     * @param  RoomDominoPileArray  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['hand'], $data['try'], $data['seal'], $data['each'], $data['until_ms'], $data['places'], $data['thrown'], $data['open'], $data['draw']);
    }

    /**
     * @return RoomDominoPileArray
     */
    public function toArray(): array
    {
        return [
            'hand' => $this->hand,
            'try' => $this->try,
            'seal' => $this->seal,
            'each' => $this->each,
            'until_ms' => $this->until_ms,
            'places' => array_map(static fn (array $place): array => ['place' => $place['place'], 'by' => $place['by'], 'stood_in' => $place['stood_in'], 'tile' => $place['tile']], $this->places),
            'thrown' => $this->thrown === null ? null : [
                'why' => array_map(static fn (array $reason): array => isset($reason['doubles']) ? ['seat' => $reason['seat'], 'doubles' => $reason['doubles']] : ['seat' => $reason['seat'], 'number' => $reason['number'], 'tiles' => $reason['tiles']], $this->thrown['why']),
                'until_ms' => $this->thrown['until_ms'],
            ],
            'open' => $this->open === null ? null : ['salt' => $this->open['salt']],
            'draw' => $this->draw === null ? null : ['seat' => $this->draw['seat'], 'take' => $this->draw['take']],
        ];
    }
}
