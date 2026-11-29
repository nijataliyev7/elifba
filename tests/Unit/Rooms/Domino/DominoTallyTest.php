<?php

use App\Domain\Rooms\Enums\RoomHandEnding;
use App\Domain\Rooms\Enums\RoomLedgerLine;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoTally;
use Tests\Support\Domino;
use Tests\Support\Telefon;
use Tests\Support\TelefonOracle;

/*
 * The account of a game of «Telefon 365» (docs/architecture.md §12
 * "Telefon 365", ADR 039 T23–T28, decision 5 readings 18–21, decision 18's
 * lines): a play's points written at once, a hand's bonus and the pot
 * through the 300 line, the knockout, the end at 365 and the double win.
 * Each case names its rule; the sequences are written by hand, and the
 * oracle's `account.json` and the study's score are read at the end.
 */

/**
 * An account of `count($balances)` sides at these balances, reached by
 * plays of the ends' points — never one of 35, which would end the game.
 *
 * @param  list<int>  $balances
 */
function telefonTally(array $balances): DominoTally
{
    $tally = (new Domino365)->ledger(count($balances));

    foreach ($balances as $side => $balance) {
        for ($left = $balance; $left > 0; $left -= min(30, $left)) {
            [$tally] = $tally->scored($side, min(30, $left), false);
        }
    }

    return $tally;
}

/**
 * A hand's lines as `line side points`.
 *
 * @return list<string>
 */
function telefonLines(DominoTally $tally): array
{
    return array_map(static fn (array $line): string => "{$line['line']->value} ".($line['side'] ?? '-')." {$line['points']}", $tally->lines);
}

test('ADR 039 T23 — every side begins at 0 and the pot empty; a play\'s points go to the mover\'s side whole, at once, wherever its balance stands', function (): void {
    $tally = (new Domino365)->ledger(3);
    [$scored, $written] = $tally->scored(1, 15, false);
    [$past, $whole] = telefonTally([295, 0])->scored(0, 20, false);

    expect($tally->sides)->toBe(array_fill(0, 3, ['balance' => 0, 'lined' => false]))
        ->and($tally->bank)->toBe(0)
        ->and($tally->lines)->toBe([])
        ->and([$written, Telefon::balances($scored)])->toBe([15, [0, 15, 0]])
        ->and($scored->lines)->toBe([])
        ->and($scored->winner())->toBeNull()
        // The ends' points pass the 300 line.
        ->and([$whole, Telefon::balances($past)])->toBe([20, [315, 0]])
        ->and($past->sides[0]['lined'])->toBeTrue()
        ->and($past->toTarget(0))->toBe(50);
});

test('ADR 039 T24 — a hand\'s bonus, the pot and the 5-5 opening never take a balance above 300', function (): void {
    $short = telefonTally([290, 40])->after(RoomHandEnding::Finished, 0, 25);
    $lined = telefonTally([300, 40])->after(RoomHandEnding::Blocked, 0, 25);
    [$opening, $five] = telefonTally([295, 0])->scored(0, Domino365::OPENING, true);
    [$none, $zero] = telefonTally([300, 0])->scored(0, Domino365::OPENING, true);

    expect(Telefon::balances($short))->toBe([300, 40])
        ->and(telefonLines($short))->toBe(['gained 0 10'])
        ->and($short->capped)->toBe(15)
        ->and($short->sides[0]['lined'])->toBeTrue()
        ->and(Telefon::balances($lined))->toBe([300, 40])
        ->and(telefonLines($lined))->toBe([])
        ->and($lined->capped)->toBe(25)
        ->and([$five, Telefon::balances($opening)])->toBe([5, [300, 0]])
        ->and([$zero, Telefon::balances($none)])->toBe([0, [300, 0]]);
});

test('ADR 039 T25 — the pot goes to the winner of the next hand that has one, after its bonus, and is then empty; a tied hand adds to it, a void hand leaves it', function (): void {
    $tied = telefonTally([20, 30])->after(RoomHandEnding::Tied, null, 75);
    $again = $tied->after(RoomHandEnding::Tied, null, 40);
    $void = $again->after(RoomHandEnding::Void, null, 0);
    $won = $void->after(RoomHandEnding::Blocked, 1, 15);

    expect([$tied->bank, telefonLines($tied), Telefon::balances($tied)])->toBe([75, ['bank_added - 75'], [20, 30]])
        ->and($again->bank)->toBe(115)
        ->and([$void->bank, $void->lines])->toBe([115, []])
        ->and(telefonLines($won))->toBe(['gained 1 15', 'bank_taken 1 115'])
        ->and(Telefon::balances($won))->toBe([20, 160])
        ->and($won->bank)->toBe(0)
        ->and($won->capped)->toBe(0);
});

test('ADR 039 T26 — a play that scores exactly 35 ends the game at once: its side has won', function (): void {
    [$knocked, $written] = telefonTally([290, 50])->scored(1, Domino365::KNOCKOUT, false);
    [$thirty] = telefonTally([290, 50])->scored(1, 30, false);

    expect($written)->toBe(35)
        ->and(Telefon::balances($knocked))->toBe([290, 85])
        ->and($knocked->winner())->toBe(1)
        ->and($thirty->winner())->toBeNull();
});

test('ADR 039 T27 — at 365 the hand is played out; after a hand a seat finished, the one side alone at the highest balance, at 365 or more, has won; otherwise the game goes on', function (): void {
    $finished = telefonTally([360, 200])->scored(0, 10, false)[0]->after(RoomHandEnding::Finished, 0, 15);
    $during = telefonTally([360, 200])->scored(0, 10, false)[0];
    $blocked = telefonTally([370, 200])->after(RoomHandEnding::Blocked, 0, 30);
    $tied = telefonTally([370, 200])->after(RoomHandEnding::Tied, null, 30);
    $void = telefonTally([370, 200])->after(RoomHandEnding::Void, null, 0);
    $shared = telefonTally([370, 370])->after(RoomHandEnding::Finished, 1, 20);

    expect($during->winner())->toBeNull()
        ->and(Telefon::balances($finished))->toBe([370, 200])
        ->and($finished->winner())->toBe(0)
        ->and($blocked->winner())->toBeNull()
        ->and($tied->winner())->toBeNull()
        ->and($void->winner())->toBeNull()
        ->and($shared->winner())->toBeNull()
        // Then a finished hand of the other side's, its ends' points taking it past: it has won.
        ->and($shared->scored(1, 10, false)[0]->after(RoomHandEnding::Finished, 1, 5)->winner())->toBe(1);
});

test('ADR 039 T28 — a double win: at the end every other side\'s balance is 225 or less', function (): void {
    $at = telefonTally([370, 225])->after(RoomHandEnding::Finished, 0, 10);
    $over = telefonTally([370, 230])->after(RoomHandEnding::Finished, 0, 10);
    $live = telefonTally([200, 100]);

    expect([$at->winner(), $at->dry()])->toBe([0, true])
        ->and([$over->winner(), $over->dry()])->toBe([0, false])
        ->and($live->dry())->toBeFalse();
});

test('ADR 039 reading 18 — the bonus is written first, then the pot, each as far as 300; what the line holds back goes to nobody, and the pot is empty after all the same', function (): void {
    $won = telefonTally([280, 100])->after(RoomHandEnding::Tied, null, 30)->after(RoomHandEnding::Finished, 0, 15);

    expect(telefonLines($won))->toBe(['gained 0 15', 'bank_taken 0 5'])
        ->and($won->capped)->toBe(25)
        ->and(Telefon::balances($won))->toBe([300, 100])
        ->and($won->bank)->toBe(0)
        ->and(array_sum(Telefon::balances($won)))->toBe(400);
});

test('ADR 039 reading 20 — at three sides too one side alone at the top wins, though it be neither the finisher nor the first past 365', function (): void {
    // Side 0 passes 365 first, side 1 after it, and side 0 finishes the hand.
    $tally = telefonTally([370, 380, 0]);
    $finished = $tally->after(RoomHandEnding::Finished, 0, 20);

    expect(Telefon::balances($finished))->toBe([370, 380, 0])
        ->and($finished->winner())->toBe(1)
        ->and(telefonTally([370, 370, 300])->after(RoomHandEnding::Finished, 2, 40)->winner())->toBeNull();
});

test('ADR 039 reading 21 — at three sides every other side at 225 or less is a double win; after a knockout on the balances as the 35 left them', function (): void {
    $three = telefonTally([370, 225, 100])->after(RoomHandEnding::Finished, 0, 15);
    [$knocked] = telefonTally([200, 240, 190])->scored(2, Domino365::KNOCKOUT, false);
    [$clean] = telefonTally([200, 225, 190])->scored(2, Domino365::KNOCKOUT, false);

    expect([$three->winner(), $three->dry()])->toBe([0, true])
        ->and([$knocked->winner(), $knocked->dry()])->toBe([2, false])
        ->and(Telefon::balances($clean))->toBe([200, 225, 225])
        ->and([$clean->winner(), $clean->dry()])->toBe([2, true]);
});

it('orders the sides by balance and gives each its dense place (ADR 038 decision 38)', function (): void {
    expect(telefonTally([120, 300, 120, 45])->standing())->toBe([
        ['side' => 1, 'place' => 1],
        ['side' => 0, 'place' => 2],
        ['side' => 2, 'place' => 2],
        ['side' => 3, 'place' => 3],
    ])->and(telefonTally([0, 0])->anyOpen())->toBeTrue()
        ->and(RoomLedgerLine::tryFrom('capped'))->toBeNull();
});

/*
 * The oracle's fixtures (ADR 039 decisions 25–26): `account.json`'s
 * sequences of plays' points and hands' results, written by
 * `scripts/domino-oracle/make365.py`, and the study's balances as the
 * frames show them — each folded through the account (`TelefonOracle`).
 */

/**
 * The sequences of `account.json`, each by its index there.
 *
 * @return array<string, array{0: int}>
 */
function telefonFixtureSequences(): array
{
    $sequences = [];

    foreach (TelefonOracle::fixture('account')['sequences'] as $index => $sequence) {
        $sequences["{$sequence['id']}: {$sequence['sides']} sides, ".count($sequence['events']).' events'] = [$index];
    }

    return $sequences;
}

/**
 * The study's hands that end or stop with a score, each by its game's
 * index in `study.json` and its own in that game.
 *
 * @return array<string, array{0: int, 1: int}>
 */
function telefonFixtureStudyScores(): array
{
    $hands = [];

    foreach (TelefonOracle::fixture('study')['games'] as $game => $entry) {
        foreach ($entry['hands'] as $index => $hand) {
            $hands[$hand['id']] = [$game, $index];
        }
    }

    return $hands;
}

it('folds the oracle\'s sequence to the same account after every event (ADR 039 T23–T28, readings 18–21, decision 18)', function (int $index): void {
    $sequence = TelefonOracle::fixture('account')['sequences'][$index];
    $tally = (new Domino365)->ledger($sequence['sides']);
    $winner = null;
    $ending = null;

    foreach ($sequence['events'] as $at => $event) {
        $won = $tally->winner();
        [$tally, $written] = TelefonOracle::fold($tally, $event);
        $winner = $event['hand']['winner'] ?? $winner;

        if ($won === null && $tally->winner() !== null) {
            $ending = isset($event['scored']) ? 'knockout' : 'target';
        }

        expect(Domino::canon([...TelefonOracle::account($tally, $winner, $ending), ...($written ?? [])]))
            ->toBe(Domino::canon($sequence['after'][$at]), "account.json {$sequence['id']} · after event ".($at + 1));
    }
})->with(telefonFixtureSequences());

it('folds the study\'s plays and bonuses to the score the frames show (ADR 039 decision 6, T10, T20, T23)', function (int $game, int $index): void {
    $study = TelefonOracle::fixture('study')['games'][$game];
    $tally = TelefonOracle::from($study['from']);

    foreach (array_slice($study['hands'], 0, $index + 1) as $entry) {
        foreach ($entry['rows'] as $row) {
            if (isset($row['points']) && $row['points'] > 0) {
                [$tally] = $tally->scored($row['seat'], $row['points'], false);
            }
        }

        if (isset($entry['end'])) {
            $tally = $tally->after(RoomHandEnding::from($entry['end']['ending']), $entry['end']['by'], $entry['end']['gain']);
        }
    }

    $entry = $study['hands'][$index];

    expect(Telefon::balances($tally))->toBe($entry['end']['score'] ?? $entry['score'], "study {$entry['id']}");
})->with(telefonFixtureStudyScores());

it('holds every line of the account, the pot added and taken, the 300 line, a knockout, an end put off and a double win in the oracle\'s sequences (ADR 039 decision 25)', function (): void {
    $sequences = TelefonOracle::fixture('account')['sequences'];
    $lines = [];
    $endings = [];
    $double = false;

    foreach ($sequences as $sequence) {
        foreach ($sequence['after'] as $after) {
            foreach ($after['lines'] as $line) {
                $lines[$line['line']] = true;
            }
        }

        $last = $sequence['after'][count($sequence['after']) - 1];
        $endings[$last['ending'] ?? 'none'] = true;
        $double = $double || $last['double'];
    }

    ksort($lines);
    ksort($endings);

    expect(array_keys($lines))->toBe(['bank_added', 'bank_taken', 'capped', 'gained'])
        ->and(array_keys($endings))->toBe(['knockout', 'target'])
        ->and($double)->toBeTrue()
        ->and(array_values(array_unique(array_map(static fn (array $sequence): int => $sequence['sides'], $sequences))))->toEqualCanonicalizing([2, 3, 4]);
});
