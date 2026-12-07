<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomLedgerLine;
use App\Domain\Rooms\Enums\RoomOpenerWhy;
use App\Domain\Rooms\Support\Domino\DominoTile;
use InvalidArgumentException;

/**
 * The sheet of the hand of «Telefon 365» that just ended, in the state
 * (docs/architecture.md §12 "Telefon 365", ADR 039 decisions 18, 37 and
 * 45): how it ended and by whom, the winning side, every seat's tiles left
 * with their pips (T19), each side's count, the bonus before the 300 line
 * (`gain`) and the pips it — or a tied hand's pot — was rounded up from
 * (`pips`), what each side was written from the ends in the hand, every
 * line of the account in the order it changed — `gained`, `bank_taken`,
 * `capped`; `bank_added` —, who opens the next hand and why, and when.
 * `next` and `until_ms` are null when the game is over; while it goes on
 * `next.seat` is always a seat; `go_on` is «Növbəti əl» (ADR 038 decision
 * 148), null when the game is over. A knockout has no sheet (decision 28).
 *
 * @phpstan-import-type RoomDominoLeftArray from RoomDominoSheetData
 * @phpstan-import-type RoomDominoCountArray from RoomDominoSheetData
 * @phpstan-import-type RoomDominoLineArray from RoomDominoSheetData
 * @phpstan-import-type RoomDominoGoOnArray from RoomDominoSheetData
 *
 * @phpstan-type RoomDomino365ScoredArray array{side: int, points: int}
 * @phpstan-type RoomDomino365NextArray array{seat: int, why: string}
 * @phpstan-type RoomDomino365SheetArray array{hand: int, ending: string, by: int, winner: int|null, left: list<RoomDominoLeftArray>, counts: list<RoomDominoCountArray>, gain: int, pips: int, scored: list<RoomDomino365ScoredArray>, lines: list<RoomDominoLineArray>, next: RoomDomino365NextArray|null, until_ms: int|null, go_on: RoomDominoGoOnArray|null}
 */
final readonly class RoomDomino365SheetData
{
    /** The lines a hand of «Telefon 365» writes (ADR 039 decision 18). */
    private const array LINES = [RoomLedgerLine::Gained, RoomLedgerLine::BankTaken, RoomLedgerLine::BankAdded, RoomLedgerLine::Capped];

    /**
     * @param  list<RoomDominoLeftArray>  $left
     * @param  list<RoomDominoCountArray>  $counts
     * @param  list<RoomDomino365ScoredArray>  $scored
     * @param  list<array{side: int|null, line: RoomLedgerLine, points: int}>  $lines
     * @param  array{seat: int, why: RoomOpenerWhy}|null  $next
     * @param  RoomDominoGoOnArray|null  $go_on
     */
    public function __construct(
        public int $hand,
        public RoomHandEnding $ending,
        public int $by,
        public ?int $winner,
        public array $left,
        public array $counts,
        public int $gain,
        public int $pips,
        public array $scored,
        public array $lines,
        public ?array $next,
        public ?int $until_ms,
        public ?array $go_on,
    ) {
        $named = array_merge([], ...array_map(static fn (array $seat): array => $seat['tiles'], $left));
        $won = $ending === RoomHandEnding::Finished || $ending === RoomHandEnding::Blocked;

        $wrong = match (true) {
            array_filter($named, static fn (string $tile): bool => DominoTile::tryOf($tile) === null) !== [] => 'A tile is named as one of the 28.',
            $won !== ($winner !== null) => 'A finished or blocked hand has its winner, a tied or void hand none.',
            ($next === null) !== ($until_ms === null) => 'The next hand is named exactly while one follows.',
            ($next === null) !== ($go_on === null) => '«Növbəti əl» is said exactly while a next hand follows.',
            array_filter($lines, static fn (array $line): bool => ! in_array($line['line'], self::LINES, true)) !== [] => 'A hand of «Telefon 365» writes its bonus, the pot and what the 300 line kept.',
            $next !== null && ! $next['why']->in365() => 'A hand of «Telefon 365» opens for its own reasons, never by the fewest pips.',
            $ending === RoomHandEnding::Void && ($gain !== 0 || $pips !== 0 || $lines !== []) => 'A void hand counts nothing.',
            ! $won && $gain !== 0 => 'Only a won hand has a bonus.',
            $won && ($gain % 5 !== 0 || $gain < $pips || $gain - $pips >= 5) => 'The bonus is the pips rounded up to five.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
    }

    /**
     * @param  RoomDomino365SheetArray  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            hand: $data['hand'],
            ending: RoomHandEnding::from($data['ending']),
            by: $data['by'],
            winner: $data['winner'],
            left: $data['left'],
            counts: $data['counts'],
            gain: $data['gain'],
            pips: $data['pips'],
            scored: $data['scored'],
            lines: array_map(static fn (array $line): array => ['side' => $line['side'], 'line' => RoomLedgerLine::from($line['line']), 'points' => $line['points']], $data['lines']),
            next: $data['next'] === null ? null : ['seat' => $data['next']['seat'], 'why' => RoomOpenerWhy::from($data['next']['why'])],
            until_ms: $data['until_ms'],
            go_on: $data['go_on'],
        );
    }

    /**
     * @return RoomDomino365SheetArray
     */
    public function toArray(): array
    {
        return [
            'hand' => $this->hand,
            'ending' => $this->ending->value,
            'by' => $this->by,
            'winner' => $this->winner,
            'left' => array_map(static fn (array $seat): array => ['seat' => $seat['seat'], 'tiles' => $seat['tiles'], 'pips' => $seat['pips']], $this->left),
            'counts' => array_map(static fn (array $count): array => ['side' => $count['side'], 'pips' => $count['pips']], $this->counts),
            'gain' => $this->gain,
            'pips' => $this->pips,
            'scored' => array_map(static fn (array $row): array => ['side' => $row['side'], 'points' => $row['points']], $this->scored),
            'lines' => array_map(static fn (array $line): array => ['side' => $line['side'], 'line' => $line['line']->value, 'points' => $line['points']], $this->lines),
            'next' => $this->next === null ? null : ['seat' => $this->next['seat'], 'why' => $this->next['why']->value],
            'until_ms' => $this->until_ms,
            'go_on' => $this->go_on,
        ];
    }
}
