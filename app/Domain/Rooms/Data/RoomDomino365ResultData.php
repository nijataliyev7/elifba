<?php

namespace App\Domain\Rooms\Data;

use InvalidArgumentException;

/**
 * How a game of «Telefon 365» ended, in the state of its phase `over`
 * (docs/architecture.md §12 "Telefon 365", ADR 039 decisions 15, 18 and
 * 45): at its target — a finished hand left one side alone at the top at
 * 365 or more (T27) —, by a knockout — a play of exactly 35 (T26) —, or
 * stopped by the host or a close without a result; the winning side and
 * whether the win is double (T28); each seat's row — its player, null for
 * the computer's, its side, the points the game gave it less its counted
 * taunts, and its side's place, null without a result — the winning side
 * first, then by place and seat; and the taunts counted.
 *
 * @phpstan-import-type RoomSpentArray from RoomSpentData
 * @phpstan-import-type RoomDominoStandingArray from RoomDominoResultData
 *
 * @phpstan-type RoomDomino365ResultArray array{ending: string, winner: int|null, double: bool, standing: list<RoomDominoStandingArray>, spent: list<RoomSpentArray>}
 */
final readonly class RoomDomino365ResultData
{
    public const string TARGET = 'target';

    public const string KNOCKOUT = 'knockout';

    public const string STOPPED = 'stopped';

    /**
     * @param  string  $ending  `target`, `knockout` or `stopped`
     * @param  list<RoomDominoStandingArray>  $standing
     * @param  list<RoomSpentData>  $spent
     */
    public function __construct(
        public string $ending,
        public ?int $winner,
        public bool $double,
        public array $standing,
        public array $spent,
    ) {
        $won = $ending !== self::STOPPED;

        $wrong = match (true) {
            ! in_array($ending, [self::TARGET, self::KNOCKOUT, self::STOPPED], true) => 'A game of «Telefon 365» ends at its target, by a knockout or stopped.',
            $won !== ($winner !== null) || ($double && ! $won) => 'A game won has its winner, and only it may be double.',
            ! $won && array_filter($standing, static fn (array $row): bool => $row['place'] !== null || $row['points'] !== 0) !== [] => 'A stopped game places nobody and gives nothing.',
            array_filter($standing, static fn (array $row): bool => $row['player_id'] === null && $row['points'] !== 0) !== [] => 'The computer earns nothing.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
    }

    /**
     * @param  RoomDomino365ResultArray  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['ending'], $data['winner'], $data['double'], $data['standing'], array_map(RoomSpentData::fromArray(...), $data['spent']));
    }

    /**
     * @return RoomDomino365ResultArray
     */
    public function toArray(): array
    {
        return [
            'ending' => $this->ending,
            'winner' => $this->winner,
            'double' => $this->double,
            'standing' => array_map(static fn (array $row): array => ['player_id' => $row['player_id'], 'seat' => $row['seat'], 'side' => $row['side'], 'points' => $row['points'], 'place' => $row['place']], $this->standing),
            'spent' => array_map(static fn (RoomSpentData $spent): array => $spent->toArray(), $this->spent),
        ];
    }
}
