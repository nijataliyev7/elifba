<?php

/*
 * The oracle's fixtures in the domino tests' datasets: Pest keeps every
 * dataset for the whole run, so a dataset of the fixtures names their
 * entries — an index, with the entry's name as the case's — and each test
 * loads its own entry (`Domino::fixture()`, «Telefon 365»'s through
 * `TelefonOracle::fixture()`), as `DominoEngineTest` walks
 * its positions again for each test: the run never holds a fixture whole.
 */

it('names the oracle\'s entries in a dataset and holds none of them', function (string $dataset, array $arguments): void {
    if (! function_exists($dataset)) {
        $this->markTestSkipped("{$dataset}() is a test file's that this run did not collect: run tests/Unit/Rooms/Domino.");
    }

    $rows = $dataset(...$arguments);

    expect($rows)->not->toBeEmpty();

    foreach ($rows as $name => $row) {
        expect(array_filter($row, static fn (mixed $value): bool => ! is_int($value) && ! is_string($value)))->toBe([], "{$dataset}() · {$name}: a name or an index, never the entry");
    }
})->with([
    'the deals of hands.json' => ['dominoFixtureDeals', []],
    'the hands of hands.json' => ['dominoFixtureHands', []],
    'the games of games.json' => ['dominoFixtureGames', []],
    'the cases of cases.json' => ['dominoFixtureCases', [array_map(static fn (int $rule): string => "R{$rule}", range(1, 26))]],
    'the sequences of ledger.json' => ['dominoFixtureSequences', []],
    'the results of study.json' => ['dominoFixtureStudyResults', []],
    'the hands of study.json' => ['dominoFixtureStudyHands', []],
    'the cases of «Telefon 365»\'s cases.json' => ['telefonFixtureCases', []],
    'the deals of «Telefon 365»\'s hands.json' => ['telefonFixtureDeals', []],
    'the hands of «Telefon 365»\'s hands.json' => ['telefonFixtureHands', []],
    'the hands of «Telefon 365»\'s study.json' => ['telefonFixtureStudyHands', []],
    'the scores of «Telefon 365»\'s study.json' => ['telefonFixtureStudyScores', []],
    'the sequences of «Telefon 365»\'s account.json' => ['telefonFixtureSequences', []],
    'the games of «Telefon 365»\'s games.json' => ['telefonFixtureGames', []],
]);
