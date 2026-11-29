<?php

namespace App\Domain\Rooms\Support\Domino;

use App\Domain\Rankings\Support\DenseRank;
use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomLedgerLine;
use InvalidArgumentException;

/**
 * The account of a game of «Telefon 365» (docs/architecture.md §12
 * "Telefon 365", ADR 039 T23–T28), a fold of its plays' points and its
 * hands' results: each side's balance and whether it stands at the 300
 * line, the pot («seka», the account's `bank`), and who has won. Pure and
 * immutable — each play that scores and each hand gives a new account.
 *
 * A play's points go to the mover's side whole, at once (T23) — but the
 * `5-5` opening's only as far as the 300 line (T24) —, and a play that
 * scores exactly 35 wins the game there (T26, reading 19). A hand's lines
 * come in the order the account changed (ADR 039 decision 18): a won
 * hand's `gained` with its bonus as written, then `bank_taken` with the
 * pot as written — each only when it is above zero (reading 18); a tied
 * hand's `bank_added`; a void hand's none. A play writes no line.
 *
 * What the 300 line kept of a won hand's bonus and pot is the third line,
 * `capped`, with the winner's side, after the other two — written to
 * nobody (ADR 039 decisions 18, 35; until Y10 an amount of its own).
 *
 * @phpstan-import-type Line from DominoAccount
 *
 * @phpstan-type Side array{balance: int, lined: bool}
 */
final readonly class DominoTally implements DominoAccount
{
    /**
     * @param  list<Side>  $sides  in the order of the sides
     * @param  list<Line>  $lines  what the last hand changed, in order
     * @param  int|null  $won  the side that has won the game
     */
    private function __construct(
        public array $sides,
        public int $bank,
        public array $lines,
        private ?int $won,
        private int $target,
        private int $line,
        private int $knockout,
        private int $double,
    ) {}

    /**
     * Every side at 0 and the pot empty (T23).
     *
     * @param  int  $target  the balance a finished hand ends the game at (T27: 365)
     * @param  int  $line  the line past which a bonus, the pot and the opening write nothing (T24: 300)
     * @param  int  $knockout  the points of one play that win the game (T26: 35)
     * @param  int  $double  the balance every other side stays at or under for a double win (T28: 225)
     */
    public static function start(int $sides, int $target, int $line, int $knockout, int $double): self
    {
        return new self(array_fill(0, $sides, ['balance' => 0, 'lined' => false]), 0, [], null, $target, $line, $knockout, $double);
    }

    /**
     * The account as a seat's view has it — each side's balance and the pot
     * —, with nobody to have won: what the computer's «Çətin» writes a hand
     * it plays out to (ADR 039 decision 44).
     *
     * @param  list<int>  $balances  each side's, in the order of the sides
     */
    public static function resume(array $balances, int $bank, int $target, int $line, int $knockout, int $double): self
    {
        $start = self::start(count($balances), $target, $line, $knockout, $double);

        return $start->with(array_map($start->side(...), $balances), $bank, [], null);
    }

    /**
     * A play scored `$points` for a side (T23): written whole, at once,
     * wherever the balance stands — or, `$lined`, only as far as the 300
     * line (T24: the `5-5` opening). A play of exactly 35 wins the game
     * for its side, whatever the balances (T26, reading 19).
     *
     * @return array{0: self, 1: int}
     */
    public function scored(int $side, int $points, bool $lined): array
    {
        // What the 300 line keeps of a `5-5` opening is no line (ADR 039
        // decision 34): the hand's `laid` says what was written.
        $balance = $this->balance($side);
        $written = $lined ? min($points, $this->room($balance)) : $points;
        $sides = $this->sides;
        $sides[$side] = $this->side($balance + $written);
        $won = $this->won ?? ($points === $this->knockout ? $side : null);

        return [$this->with($sides, $this->bank, [], $won), $written];
    }

    /**
     * The account after a hand (T20–T22, T25, T27): a won hand's bonus, a
     * tied hand's pips to the pot, a void hand nothing — the pot left as it
     * is (T25).
     */
    public function after(RoomHandEnding $ending, ?int $winner, int $points): self
    {
        return match ($ending) {
            RoomHandEnding::Finished, RoomHandEnding::Blocked => $this->win($winner ?? throw new InvalidArgumentException('A won hand has a winner.'), $points, $ending === RoomHandEnding::Finished),
            RoomHandEnding::Tied => $this->with($this->sides, $this->bank + $points, $points > 0 ? [['side' => null, 'line' => RoomLedgerLine::BankAdded, 'points' => $points]] : [], $this->won),
            RoomHandEnding::Void => $this->with($this->sides, $this->bank, [], $this->won),
        };
    }

    /**
     * «Telefon 365» has no 13: every side's points are written from its
     * first (ADR 039 context 5), so every account is open.
     */
    public function anyOpen(): bool
    {
        return true;
    }

    /** The side that has won (T26, T27); null while the game goes on. */
    public function winner(): ?int
    {
        return $this->won;
    }

    /**
     * A double win (T28): the game is won and every other side's balance
     * is 225 or less — at three and four sides every other side, after a
     * knockout on the balances as the 35 left them (reading 21).
     */
    public function dry(): bool
    {
        if ($this->won === null) {
            return false;
        }

        foreach ($this->sides as $index => $side) {
            if ($index !== $this->won && $side['balance'] > $this->double) {
                return false;
            }
        }

        return true;
    }

    /**
     * The sides in the server's order — by balance, the highest first,
     * then by side (ADR 038 decision 38) — each with its dense place.
     *
     * @return list<array{side: int, place: int}>
     */
    public function standing(): array
    {
        $balances = array_map(static fn (array $side): int => $side['balance'], $this->sides);
        $places = DenseRank::places($balances);
        $order = array_keys($balances);

        usort($order, static fn (int $a, int $b): int => [$balances[$b], $a] <=> [$balances[$a], $b]);

        return array_map(static fn (int $side): array => ['side' => $side, 'place' => $places[$side]], $order);
    }

    /** What the side still needs to reach 365. */
    public function toTarget(int $side): int
    {
        return max(0, $this->target - $this->balance($side));
    }

    public function balances(): array
    {
        return array_map(static fn (array $side): int => $side['balance'], $this->sides);
    }

    /**
     * A side won a hand with a bonus of `$gain` (T20, T21): the bonus is
     * written first, then the pot, each only as far as the 300 line, and
     * what the line kept of either is written to nobody — the `capped`
     * line, the winner's, after the other two —; the pot is empty
     * after it all the same (T24, T25, reading 18). After a hand a seat
     * finished, the game is over when some side stands at 365 or more and
     * one side alone has the highest balance (T27, reading 20); after a
     * blocked one it goes on.
     */
    private function win(int $side, int $gain, bool $finished): self
    {
        $balance = $this->balance($side);
        $bonus = min($gain, $this->room($balance));
        $balance += $bonus;
        $pot = min($this->bank, $this->room($balance));
        $balance += $pot;
        $kept = $gain - $bonus + $this->bank - $pot;
        $lines = [];

        foreach ([[RoomLedgerLine::Gained, $bonus], [RoomLedgerLine::BankTaken, $pot], [RoomLedgerLine::Capped, $kept]] as [$line, $points]) {
            if ($points > 0) {
                $lines[] = ['side' => $side, 'line' => $line, 'points' => $points];
            }
        }

        $sides = $this->sides;
        $sides[$side] = $this->side($balance);

        return $this->with($sides, 0, $lines, $finished ? $this->top($sides) : $this->won);
    }

    /**
     * The one side alone at the highest balance, when it stands at the
     * target or more (T27); null otherwise.
     *
     * @param  list<Side>  $sides
     */
    private function top(array $sides): ?int
    {
        $balances = array_map(static fn (array $side): int => $side['balance'], $sides);

        if ($balances === []) {
            return null;
        }

        $highest = max($balances);
        $at = array_keys($balances, $highest, true);

        return $highest >= $this->target && count($at) === 1 ? $at[0] : null;
    }

    /** What the 300 line still lets a balance take (T24). */
    private function room(int $balance): int
    {
        return max(0, $this->line - $balance);
    }

    private function balance(int $side): int
    {
        return ($this->sides[$side] ?? throw new InvalidArgumentException("No side {$side}."))['balance'];
    }

    /** @return Side */
    private function side(int $balance): array
    {
        return ['balance' => $balance, 'lined' => $balance >= $this->line];
    }

    /**
     * @param  list<Side>  $sides
     * @param  list<Line>  $lines
     */
    private function with(array $sides, int $bank, array $lines, ?int $won): self
    {
        return new self($sides, $bank, $lines, $won, $this->target, $this->line, $this->knockout, $this->double);
    }
}
