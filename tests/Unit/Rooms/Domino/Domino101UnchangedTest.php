<?php

/*
 * «101» stays byte for byte (docs/architecture.md §12 "Telefon 365", ADR
 * 039 decisions 13 and 26): the oracle's fixtures of «101» and the cases
 * written by hand are the ones they were when «Telefon 365» joined the
 * core, so whatever a later step changes in `DominoRules`, `DominoHand` or
 * `DominoGame` is held to them unchanged — a new hash here is a change of
 * «101», never a refresh.
 */

it('keeps «101»\'s fixtures byte for byte (ADR 039 decision 13)', function (string $name, string $sha256): void {
    expect(hash_file('sha256', dirname(__DIR__, 3)."/Fixtures/rooms/domino/{$name}.json"))->toBe($sha256);
})->with([
    'hands.json' => ['hands', 'ae6c5959d6515401ad8000066e1a8097b18623dada3a038d35e9ac28e0920a8d'],
    'ledger.json' => ['ledger', 'e55b4346a04ac86087d0ac1669b0b3f946e13f020e8d2c9112ec7749b3c6fd32'],
    'games.json' => ['games', '2d6e2770de2e6f968412f5fcc2d1909adcc7d0b79c2eb5acad31b08a8c7140fd'],
    'cases.json' => ['cases', 'cc8d82705767e5cb861b1bdd318f1778770a39bceef1f8284479c1629c79a42d'],
    'study.json' => ['study', '5c292641b876d24fa8545eb1b0991ce07739b97120a84e369dfdb221db751c44'],
]);
