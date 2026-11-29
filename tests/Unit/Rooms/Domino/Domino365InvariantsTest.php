<?php

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomLedgerLine;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoHand;
use App\Domain\Rooms\Support\Domino\DominoTile;
use Tests\Support\Domino;
use Tests\Support\Telefon;

/*
 * Decision 25's invariants of «Telefon 365» (docs/architecture.md §12
 * "Telefon 365", ADR 039 decisions 25–26), held on whole games the judge
 * plays with itself from seeded deals — each turn one of the plays it lists,
 * one tile or several doubles, picked by a seeded source: the 28 tiles,
 * every play's points, the telephone, the boneyard's last tile, no seat
 * drawing while it holds a play, the account in fives and through the 300
 * line, and the way a game ends. The deals follow from the app's key, so
 * the games differ between machines; what they hold does not.
 */

it('keeps decision 25\'s invariants after every act of a seeded game (ADR 039 decision 25)', function (RoomTable $table, int $seed): void {
    $plays = 0;

    [$game, $acts] = Telefon::playOut($table, $seed, 1500, function (DominoHand $before, DominoHand $after, string $play) use (&$plays): void {
        $plays++;
        $lying = [...array_column($after->line, 'tile'), ...array_merge(...array_map(static fn (array $arm): array => array_column($arm, 'tile'), array_values($after->arms)))];
        $all = DominoTile::names([...$lying, ...array_merge(...$after->tiles), ...$after->boneyard]);
        $laid = $after->laid ?? throw new RuntimeException('A play has its points.');

        // The 28 tiles, each once, across the row, the arms, the hands and the boneyard.
        expect($all)->toHaveCount(28)
            ->and(array_unique($all))->toHaveCount(28)
            // Every play's points 0 or a multiple of five, and at most 35.
            ->and($laid['points'] % Domino365::STEP)->toBe(0, $play)
            ->and($laid['points'])->toBeLessThanOrEqual(Domino365::KNOCKOUT)
            ->and($laid['points'] === 0 || $laid['lined'] || $laid['points'] === $after->sum())->toBeTrue($play);

        // A play of several tiles: doubles only, and it scores.
        if (count($laid['pairs']) > 1) {
            expect(array_filter($laid['pairs'], static fn (array $pair): bool => ! $pair['tile']->isDouble()))->toBe([], $play)
                ->and($laid['points'])->toBeGreaterThan(0);
        }

        // At most one telephone, for the rest of the hand: the first double closed on both its sides.
        if ($before->phone !== null) {
            expect($after->line[$after->phone ?? -1]['tile'] ?? null)->toBe($before->line[$before->phone]['tile']);
        } elseif ($after->phone !== null) {
            $inside = array_slice($before->line, 1, max(0, count($before->line) - 2));

            expect($after->line[$after->phone]['tile']->isDouble())->toBeTrue()
                ->and($after->phone)->toBeGreaterThan(0)
                ->and($after->phone)->toBeLessThan(count($after->line) - 1)
                ->and(array_filter($inside, static fn (array $placed): bool => $placed['tile']->isDouble()))->toBe([]);
        } else {
            expect(array_filter(array_slice($after->line, 1, max(0, count($after->line) - 2)), static fn (array $placed): bool => $placed['tile']->isDouble()))->toBe([]);
        }

        // The boneyard's last tile is never drawn, and no seat draws or passes while it holds an allowed play.
        if ($after->table->boneyard() > 0) {
            expect($after->boneyard)->not->toBeEmpty();
        }

        foreach ($after->last['then'] ?? [] as $step) {
            $held = $after->tiles[$step['seat']];
            $drawn = count($after->drawn[$step['seat']] ?? []);

            for ($took = 0; $took < $drawn; $took++) {
                expect($after->playsFor(array_slice($held, 0, count($held) - $drawn + $took)))->toBe([], "{$play}: seat {$step['seat']} drew while it held a play");
            }

            expect($after->playsFor($held) === [])->toBe($step['passed'], "{$play}: seat {$step['seat']}");
        }
    });

    $over = $game->hands[count($game->hands) - 1];

    expect($game->overMs)->not->toBeNull("{$table->value} · {$seed}: over within 1500 turns")
        ->and($plays)->toBe(count($acts));

    // Every hand's account in fives and through the 300 line; the game over at the first hand T26 or T27 ends.
    foreach ($game->hands as $hand) {
        // A knockout ends the game before its hand is counted, on its last tile too (reading 19).
        if ($hand === $over && $game->knockout) {
            continue;
        }

        if ($hand->endedMs === null || $hand->count === null || $hand->ending === null) {
            throw new RuntimeException("{$table->value} · {$seed}: hand {$hand->number} never ended.");
        }

        $at = Telefon::game($table, DominoDeal::source($table, $seed), $acts, $hand->endedMs);
        $balances = Telefon::balances($at->ledger);
        $lines = $at->lines[$hand->number] ?? [];
        $written = [];

        foreach ($lines as $line) {
            expect($line['points'] % Domino365::STEP)->toBe(0)
                ->and($line['line'])->toBeIn([RoomLedgerLine::Gained, RoomLedgerLine::BankTaken, RoomLedgerLine::BankAdded, RoomLedgerLine::Capped]);

            // `capped` is what the 300 line kept: written to nobody (ADR 039 decision 35).
            if ($line['side'] !== null && $line['line'] !== RoomLedgerLine::BankAdded && $line['line'] !== RoomLedgerLine::Capped) {
                $written[$line['side']] = ($written[$line['side']] ?? 0) + $line['points'];
            }
        }

        foreach ($written as $side => $points) {
            $before = $balances[$side] - $points;

            expect($before)->toBeLessThan(Domino365::LINE)
                ->and($balances[$side])->toBeLessThanOrEqual(Domino365::LINE);
        }

        expect(array_map(static fn (int $balance): int => $balance % Domino365::STEP, $balances))->toBe(array_fill(0, count($balances), 0))
            ->and($at->ledger->bank % Domino365::STEP)->toBe(0)
            ->and(($hand->count['gain'] + $hand->count['bank']) % Domino365::STEP)->toBe(0);

        $top = max($balances);
        $ends = $hand->ending === RoomHandEnding::Finished && $top >= Domino365::TARGET && count(array_keys($balances, $top, true)) === 1;

        expect($ends)->toBe($hand === $over && ! $game->knockout, "{$table->value} · {$seed} · hand {$hand->number}")
            ->and($at->winner)->toBe($ends ? array_search($top, $balances, true) : null);
    }

    if ($game->knockout) {
        expect($over->laid['points'] ?? null)->toBe(Domino365::KNOCKOUT);
    }
})->with([
    'two · 1' => [RoomTable::Two, 1],
    'two · 2' => [RoomTable::Two, 2],
    'three · 1' => [RoomTable::Three, 1],
    'three · 2' => [RoomTable::Three, 2],
    'four · 1' => [RoomTable::Four, 1],
    'four · 2' => [RoomTable::Four, 2],
    'pairs · 1' => [RoomTable::Pairs, 1],
    'pairs · 2' => [RoomTable::Pairs, 2],
]);

it('replays a seeded game\'s acts as the judge played them, hand by hand (ADR 039 decision 26)', function (): void {
    [$game, $acts] = Telefon::playOut(RoomTable::Two, 3);
    $again = Telefon::game(RoomTable::Two, DominoDeal::source(RoomTable::Two, 3), $acts, Domino::STARTS + 10_000_000);

    expect($again->ply)->toBe(count($acts))
        ->and($again->winner)->toBe($game->winner)
        ->and(Telefon::balances($again->ledger))->toBe(Telefon::balances($game->ledger))
        ->and(count($again->hands))->toBe(count($game->hands));
});
