<?php

namespace App\Domain\Rooms\Data;

/**
 * One side of a game of «Telefon 365» in the state (docs/architecture.md
 * §12 "Telefon 365", ADR 039 decision 18): its seats, its balance, whether
 * it stands at the 300 line — from then on only the ends' points are
 * written to it (T24) — and its dense place by balance. Listed in the
 * server's order, by balance and then by side, so a page never sorts them.
 *
 * @phpstan-type RoomDomino365SideArray array{side: int, seats: list<int>, balance: int, lined: bool, place: int}
 */
final readonly class RoomDomino365SideData
{
    /**
     * @param  list<int>  $seats
     */
    public function __construct(
        public int $side,
        public array $seats,
        public int $balance,
        public bool $lined,
        public int $place,
    ) {}

    /**
     * @param  RoomDomino365SideArray  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['side'], $data['seats'], $data['balance'], $data['lined'], $data['place']);
    }

    /**
     * @return RoomDomino365SideArray
     */
    public function toArray(): array
    {
        return [
            'side' => $this->side,
            'seats' => $this->seats,
            'balance' => $this->balance,
            'lined' => $this->lined,
            'place' => $this->place,
        ];
    }
}
