<?php

use App\Domain\Content\Support\ContentRepository;
use App\Domain\Content\Support\RoomWords;
use App\Domain\Rooms\Data\RoomActData;
use App\Domain\Rooms\Data\RoomActReceiptData;
use App\Domain\Rooms\Data\RoomAnswerData;
use App\Domain\Rooms\Data\RoomAnswerReceiptData;
use App\Domain\Rooms\Data\RoomAskData;
use App\Domain\Rooms\Data\RoomLetterData;
use App\Domain\Rooms\Data\RoomLetterReceiptData;
use App\Domain\Rooms\Data\RoomLettersData;
use App\Domain\Rooms\Data\RoomStateData;
use App\Domain\Rooms\Data\RoomTauntData;
use App\Domain\Rooms\Data\RoomTauntReceiptData;
use App\Domain\Rooms\Support\Mechanics\AnagramOrders;
use Illuminate\Validation\ValidationException;

/*
 * The room's contract on the PHP side (docs/architecture.md §12 "Room
 * games", "The state"): every fixture of tests/Fixtures/rooms — the ones
 * resources/js/rooms/contract.test.ts parses with the zod schemas — goes
 * through its DTO and comes back byte for byte, and the DTOs refuse what
 * the zod schemas refuse: a key of the reveal, the material or the
 * question in a phase that may not serve it. judge.json is the judge's
 * (RoomJudgeTest), not a payload. From D3 (ADR 034 decision 17) a board
 * game's match in each of its phases, a seat's act and its receipt. From
 * ADR 037 an anagram's question with its clue and its orders (`v: 9`,
 * after ADR 036's `v: 8`),
 * and from its part 2 a buyer's letters, a purchase and its receipt.
 * From Y5 (ADR 038 decisions 38–39, `v: 10`) a domino game's state in each
 * of its phases and views, its three acts, and the keys it refuses out of
 * its phase.
 */

const ROOM_FIXTURES = __DIR__.'/../../Fixtures/rooms';

/**
 * @return array<string, mixed>
 */
function roomFixture(string $name): array
{
    $decoded = json_decode((string) file_get_contents(ROOM_FIXTURES."/{$name}.json"), true, 64, JSON_THROW_ON_ERROR);

    return is_array($decoded) ? $decoded : throw new RuntimeException("{$name} is not an object.");
}

/**
 * Every fixture a device receives or sends, by name.
 *
 * @return array<string, string>
 */
function roomPayloads(): array
{
    $names = array_map(static fn (string $path): string => basename($path, '.json'), glob(ROOM_FIXTURES.'/*.json') ?: []);
    $names = array_values(array_filter($names, static fn (string $name): bool => $name !== 'judge'));

    return array_combine($names, $names);
}

it('round-trips every fixture', function (string $name): void {
    $fixture = roomFixture($name);

    $again = match (strstr($name, '.', true) ?: $name) {
        'state' => RoomStateData::fromArray($fixture)->toArray(),
        'answer' => RoomAnswerData::fromArray($fixture)->toArray(),
        'receipt' => RoomAnswerReceiptData::fromArray($fixture)->toArray(),
        'taunt' => RoomTauntData::fromArray($fixture)->toArray(),
        'taunt-receipt' => RoomTauntReceiptData::fromArray($fixture)->toArray(),
        'act' => RoomActData::fromArray($fixture)->toArray(),
        'act-receipt' => RoomActReceiptData::fromArray($fixture)->toArray(),
        'letter' => RoomLetterData::fromArray($fixture)->toArray(),
        'letter-receipt' => RoomLetterReceiptData::fromArray($fixture)->toArray(),
    };

    expect($again)->toBe($fixture);
})->with(roomPayloads());

it('has every phase\'s fixture, the answer and the receipt', function (): void {
    expect(array_keys(roomPayloads()))->toEqualCanonicalizing([
        'state.lobby', 'state.countdown', 'state.study', 'state.answer', 'state.reveal', 'state.over', 'answer', 'receipt',
        // B4: a grid of cells to study, answer and reveal, and a row of shapes.
        'state.study.cells', 'state.answer.cells', 'state.reveal.cells', 'state.study.shapes',
        // B5: a row to continue and an odd one to find, asked and revealed.
        'state.answer.sequence', 'state.reveal.sequence', 'state.answer.odd', 'state.reveal.odd',
        // B6: each word game's question, answer and reveal.
        'state.answer.anagram', 'answer.anagram', 'state.reveal.anagram',
        'state.answer.spelling', 'answer.spelling', 'state.reveal.spelling',
        // G2: a game over and another chosen.
        'state.chosen',
        // T2: a target's phone and the screen with taunts, a taunt and its receipt.
        'state.taunted', 'state.screen-taunted', 'taunt', 'taunt-receipt',
        // C3: the start screen with the voice on, a player of each standing; the host's view with it off.
        'state.voice', 'state.voice.off',
        // D3: a board game chosen, its countdown, the seat to move with a capture to make, a watcher, a draw offered, its end; an act and its receipt.
        'state.match.chosen', 'state.match.countdown', 'state.match.play', 'state.match.watch', 'state.match.offer', 'state.match.over', 'act', 'act-receipt',
        // K3 (ADR 036): a match against the computer, and the choice of one.
        'state.match.computer', 'state.match.computer.chosen',
        // ADR 037 part 2: a buyer's question after one letter, a purchase and its receipt.
        'state.answer.anagram.bought', 'letter', 'letter-receipt',
        // Y5 (ADR 038 decision 39): a domino game chosen, its countdown, the seat to move, the seat that may give the opening,
        // a seat that drew, a watcher, the screen, an away seat, each ending's sheet, its end and its stop; its three acts.
        'state.domino.chosen', 'state.domino.countdown', 'state.domino.play', 'state.domino.opener', 'state.domino.drew',
        'state.domino.watch', 'state.domino.screen', 'state.domino.away',
        'state.domino.sheet.finished', 'state.domino.sheet.blocked', 'state.domino.sheet.tied', 'state.domino.sheet.void',
        'state.domino.over', 'state.domino.stopped', 'act.play', 'act.yield', 'act.back',
        // Y15 (ADR 038 decision 148): «Növbəti əl».
        'act.next',
        // Y10 (ADR 039 decision 18): «Telefon 365» chosen, its countdown, a seat that may lay two doubles, two doubles
        // laid, a one-armed telephone to a watcher and the screen, a barred tile, a finished, a capped and a tied
        // sheet, its end at 365, a double win, a knockout and its stop.
        'state.domino365.chosen', 'state.domino365.countdown', 'state.domino365.play', 'state.domino365.doubles',
        'state.domino365.watch', 'state.domino365.screen', 'state.domino365.barred',
        'state.domino365.sheet.finished', 'state.domino365.sheet.capped', 'state.domino365.sheet.tied',
        'state.domino365.over', 'state.domino365.double', 'state.domino365.knockout', 'state.domino365.stopped',
        // ADR 025 as amended 2026-12-04: a room's second race over — the game's own winner trails the room's standing.
        'state.over.second',
        // Y13 (ADR 038 decision 122): a game taken by hand — its deal to a seat, a watcher and the screen, a seat done while
        // others take, a deal R4 threw, the seat to move, to draw and after it, a sheet, a stop inside a deal — and
        // «Telefon 365»'s draw and sheet; a take and a draw.
        'state.domino.pick.deal', 'state.domino.pick.deal.watch', 'state.domino.pick.deal.screen', 'state.domino.pick.deal.done',
        'state.domino.pick.thrown', 'state.domino.pick.play', 'state.domino.pick.drawing', 'state.domino.pick.drawing.watch',
        'state.domino.pick.drew', 'state.domino.pick.sheet', 'state.domino.pick.stopped',
        'state.domino365.pick.drawing', 'state.domino365.pick.sheet', 'act.take', 'act.draw',
    ]);
});

it('has no solution in any state before the reveal', function (): void {
    $reveal = roomFixture('state.reveal');
    $study = roomFixture('state.study');
    $answer = roomFixture('state.answer');

    foreach (['state.lobby', 'state.countdown', 'state.study', 'state.answer', 'state.over', 'state.chosen'] as $name) {
        $wire = (string) json_encode(roomFixture($name));

        expect($wire)->not->toMatch('/"(solution|accept|correct|mine|results|picked|elapsed_ms|seed)"/', $name)
            ->and($wire)->not->toContain(json_encode($reveal['round']['reveal']['solution']), $name);
    }

    // A grid: neither the study's ids nor the solution's order are in the question before the reveal.
    $cells = roomFixture('state.reveal.cells');

    foreach (['state.study.cells', 'state.answer.cells', 'state.study.shapes'] as $name) {
        $wire = (string) json_encode(roomFixture($name));

        expect($wire)->not->toMatch('/"(solution|accept|correct|mine|results|picked|elapsed_ms|seed)"/', $name)
            ->and($wire)->not->toContain(json_encode($cells['round']['reveal']['solution']), $name);
    }

    // A word game: the word only in the reveal; an anagram's tiles never in the order of a word they spell.
    foreach (['anagram', 'spelling'] as $game) {
        $revealed = roomFixture("state.reveal.{$game}")['round']['reveal'];
        $wire = (string) json_encode(roomFixture("state.answer.{$game}"), JSON_UNESCAPED_UNICODE);

        expect($revealed['word'])->not->toBeNull()
            ->and($wire)->not->toMatch('/"(solution|accept|correct|mine|results|picked|elapsed_ms|seed|word)":/', $game)
            ->and($wire)->not->toContain(json_encode($revealed['solution']));
    }

    expect(implode('', array_column(roomFixture('state.answer.anagram')['round']['ask']['items'], 'text')))->not->toBe('ALMA')
        ->and(array_column(roomFixture('state.answer.spelling')['round']['ask']['items'], 'text'))->toContain('kitab');

    $studied = array_column(roomFixture('state.study.cells')['round']['study']['items'], 'id');
    $asked = roomFixture('state.answer.cells')['round']['ask']['items'];

    expect(array_intersect($studied, array_column($asked, 'id')))->toBe([])
        ->and(array_column($asked, 'cell'))->toBe([[0, 0], [1, 0], [2, 0], [0, 1], [1, 1], [2, 1], [0, 2], [1, 2], [2, 2]]);

    // The DTOs refuse a key of a later or an earlier phase, as the zod schemas do.
    $refused = static function (array $state, array $round, string $why): void {
        expect(fn () => RoomStateData::fromArray([...$state, 'round' => [...$state['round'], ...$round]]))
            ->toThrow(InvalidArgumentException::class, $why);
    };

    foreach (['state.countdown', 'state.study', 'state.answer'] as $name) {
        $state = roomFixture($name);
        $refused($state, ['reveal' => $reveal['round']['reveal']], 'reveal');
        $refused($state, ['closes_ms' => $reveal['round']['closes_ms'], 'next_ms' => $reveal['round']['next_ms']], 'close');
    }

    $refused($answer, ['study' => $study['round']['study']], 'studied');
    $refused($study, ['ask' => $answer['round']['ask']], 'question');
    $refused(roomFixture('state.countdown'), ['ask' => $answer['round']['ask']], 'question');
    $refused($study, ['answered' => true, 'answered_count' => 1], 'Nobody answers');
    $refused($reveal, ['reveal' => null], 'reveal');

    // A round only while a game is live.
    expect(fn () => RoomStateData::fromArray([...roomFixture('state.over'), 'round' => $answer['round']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray([...$answer, 'game' => null]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray([...$answer, 'round' => null]))->toThrow(InvalidArgumentException::class);
});

it('says the choice of the next game in every open room\'s state, and nothing else in it', function (): void {
    // A domino game's choice has its own test below (Y5).
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.') && ! str_starts_with($name, 'state.domino')) as $name) {
        $state = roomFixture($name);
        $setup = $state['setup'];
        $game = $state['game'];
        $board = $setup['kind'] === 'board';

        expect($state['v'])->toBe(RoomStateData::VERSION)
            ->and(array_keys($setup))->toBe($board ? ['kind', 'mechanic', 'difficulty', 'clock', 'white', 'black', 'computer', 'played'] : ['kind', 'mechanic', 'difficulty', 'rounds', 'played'], $name)
            // Played only once the game is over and was this very choice: a race's rounds, a board game's two players in either colour.
            ->and($setup['played'])->toBe($game !== null && $game['phase'] === 'over'
                && [$game['mechanic'], $game['difficulty']] === [$setup['mechanic'], $setup['difficulty']]
                && ($board
                    ? array_diff([$setup['white'], $setup['black']], array_column($state['match']['sides'], 'player_id')) === []
                    : $game['rounds'] === $setup['rounds']), $name);
    }

    expect(roomFixture('state.over')['setup']['played'])->toBeTrue()
        ->and(roomFixture('state.chosen')['setup'])->toBe(['kind' => 'race', 'mechanic' => 'anagram', 'difficulty' => 2, 'rounds' => 5, 'played' => false])
        ->and(roomFixture('state.match.over')['setup']['played'])->toBeTrue();

    // An open room has a choice and a closed one none; a state of another version is refused.
    $lobby = roomFixture('state.lobby');
    $closed = [...$lobby, 'room' => [...$lobby['room'], 'status' => 'closed', 'code' => null]];

    expect(fn () => RoomStateData::fromArray([...$lobby, 'setup' => null]))->toThrow(InvalidArgumentException::class, 'choice')
        ->and(fn () => RoomStateData::fromArray($closed))->toThrow(InvalidArgumentException::class, 'choice')
        ->and(RoomStateData::fromArray([...$closed, 'setup' => null])->setup)->toBeNull()
        ->and(fn () => RoomStateData::fromArray([...$lobby, 'v' => 1]))->toThrow(InvalidArgumentException::class, 'version');
});

it('carries a live game\'s taunts, and nothing of them anywhere else', function (): void {
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.')) as $name) {
        $state = roomFixture($name);
        $live = $state['game'] !== null && $state['game']['phase'] === 'live';

        expect(array_keys($state['room']))->toBe(['id', 'status', 'locked', 'code', 'taunts', 'screen'], $name)
            ->and($state['taunts'] === null)->toBe(! $live, $name);

        if ($live) {
            expect(array_keys($state['taunts']))->toBe(['open', 'balance', 'ready_ms', 'received', 'shown'], $name);

            // The target's own list never names a target; only the screen's does.
            foreach ($state['taunts']['received'] as $taunt) {
                expect(array_keys($taunt))->toBe(['id', 'from', 'taunt', 'sent_ms'], $name);
            }

            foreach ($state['taunts']['shown'] ?? [] as $taunt) {
                expect(array_keys($taunt))->toBe(['id', 'from', 'to', 'taunt', 'sent_ms'], $name);
            }
        }

        // The cost of a close only in its reveal.
        if ($state['round'] !== null && $state['round']['reveal'] !== null) {
            expect(array_keys($state['round']['reveal']))->toBe(['solution', 'word', 'mine', 'results', 'spent'], $name);
        }
    }

    expect(roomFixture('state.taunted')['taunts']['received'])->toHaveCount(1)
        ->and(roomFixture('state.screen-taunted')['taunts']['shown'])->toHaveCount(2)
        ->and(roomFixture('state.reveal')['round']['reveal']['spent'])->toBe([['player_id' => '01kaqrx2ab3c4d5e6f7g8h9jkm', 'count' => 1]]);

    // A live game has its taunts and nothing else has; a received taunt never names its target, a shown one always does.
    $answer = roomFixture('state.answer');
    $taunted = roomFixture('state.taunted');
    $screen = roomFixture('state.screen-taunted');

    expect(fn () => RoomStateData::fromArray([...$answer, 'taunts' => null]))->toThrow(InvalidArgumentException::class, 'taunts')
        ->and(fn () => RoomStateData::fromArray([...roomFixture('state.over'), 'taunts' => $answer['taunts']]))->toThrow(InvalidArgumentException::class, 'taunts')
        ->and(fn () => RoomStateData::fromArray([...$answer, 'taunts' => [...$taunted['taunts'], 'received' => $screen['taunts']['shown']]]))->toThrow(InvalidArgumentException::class, 'target')
        ->and(fn () => RoomStateData::fromArray([...$answer, 'taunts' => [...$screen['taunts'], 'shown' => $taunted['taunts']['received']]]))->toThrow(InvalidArgumentException::class, 'target')
        ->and(fn () => RoomStateData::fromArray([...$answer, 'taunts' => [...$answer['taunts'], 'balance' => -1]]))->toThrow(InvalidArgumentException::class, 'below 0');
});

it('says each player\'s «Hazıram» at v 7: never the host\'s, an absent player\'s, in a closed room or while a game is live', function (): void {
    // ADR 035 decision 6: `ready` is derived; a fixture never says it where it cannot count.
    $marked = [];

    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.')) as $name) {
        $state = roomFixture($name);

        foreach ($state['players'] as $player) {
            expect($player['ready'])->toBeBool();

            if ($player['ready']) {
                expect($player['host'])->toBeFalse($name)
                    ->and($player['present'])->toBeTrue($name)
                    ->and($state['room']['status'])->toBe('open', $name)
                    ->and($state['game']['phase'] ?? null)->not->toBe('live', $name);
                $marked[] = $name;
            }
        }
    }

    expect($marked)->toBe(['state.lobby', 'state.over', 'state.over.second']);
});

it('carries an anagram\'s clue and its orders at v 8, and in every other question none', function (): void {
    // ADR 037 decision 21: `clue` and `orders` last in every question; null and [] but in an anagram.
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.')) as $name) {
        $ask = roomFixture($name)['round']['ask'] ?? null;

        if ($ask === null) {
            continue;
        }

        expect(array_keys($ask))->toBe(['shape', 'pick', 'layout', 'grid', 'shown', 'items', 'clue', 'orders'], $name);

        if (! str_contains($name, '.anagram')) {
            expect($ask['clue'])->toBeNull($name)
                ->and($ask['orders'])->toBe([], $name);
        }
    }

    $ask = roomFixture('state.answer.anagram')['round']['ask'];
    $says = array_column($ask['items'], 'text', 'id');
    $readings = array_map(static fn (array $order): string => implode('', array_map(static fn (string $id): string => $says[$id], $order)), $ask['orders']);

    // «alma»: twelve orders, two of them words — a third of them, four, none a word.
    expect($ask['clue'])->toBe(app(ContentRepository::class)->roomClues()->of('alma'))
        ->and($ask['orders'][0])->toBe(array_column($ask['items'], 'id'))
        ->and($readings)->toBe(['MALA', 'LAMA', 'AMLA', 'LMAA'])
        ->and(count($ask['orders']))->toBe(AnagramOrders::count(RoomWords::arrangements('alma'), 2));

    // A question stored before ADR 037 reads with no clue and no orders.
    $older = array_diff_key($ask, ['clue' => true, 'orders' => true]);

    expect(RoomAskData::fromArray($older)->toArray())->toBe([...$older, 'clue' => null, 'orders' => []]);

    // The DTO refuses what zod refuses: not the items' order first, an item missing or twice, two orders reading alike, more than six.
    [$first, $second] = $ask['orders'];

    foreach ([
        [$second, $first],
        [$first, array_slice($second, 1)],
        [$first, [$first[0], $first[0], $first[2], $first[3]]],
        [$first, [$first[0], $first[3], $first[2], $first[1]]],
        array_fill(0, AnagramOrders::MAX + 1, $first),
    ] as $orders) {
        expect(fn () => RoomAskData::fromArray([...$ask, 'orders' => $orders]))->toThrow(InvalidArgumentException::class);
    }
});

it('carries a buyer\'s letters at v 8 only while the round takes answers, and the reveal how many', function (): void {
    // ADR 037 decisions 14 and 19: `letters` last in every round, null but in a buyer's question; `mine.letters` a count.
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.')) as $name) {
        $round = roomFixture($name)['round'];

        if ($round === null) {
            continue;
        }

        expect(array_key_last($round))->toBe('letters', $name);

        if (! str_starts_with($name, 'state.answer.anagram')) {
            expect($round['letters'])->toBeNull($name);
        }

        if (($round['reveal']['mine'] ?? null) !== null) {
            expect(array_keys($round['reveal']['mine']))->toBe(['picked', 'correct', 'points', 'elapsed_ms', 'letters'], $name);
        }
    }

    $bought = roomFixture('state.answer.anagram.bought');
    $says = array_column($bought['round']['ask']['items'], 'text', 'id');
    $letters = $bought['round']['letters'];
    $read = static fn (array $order): string => implode('', array_map(static fn (string $id): string => $says[$id], $order));

    expect(roomFixture('state.answer.anagram')['round']['letters'])->toBe(['bought' => [], 'orders' => [], 'price' => 'half'])
        ->and(array_map($read, [$letters['bought']]))->toBe(['A'])
        ->and(array_map($read, $letters['orders']))->toBe(['ALM', 'MLA'])
        ->and($letters['price'])->toBe('rest')
        ->and(roomFixture('state.reveal.anagram')['round']['reveal']['mine'])->toMatchArray(['letters' => 1, 'points' => 9]);

    // Only in the answer phase; never orders before a purchase, nor a bought tile back in the tray.
    $reveal = roomFixture('state.reveal.anagram');

    expect(fn () => RoomStateData::fromArray([...$reveal, 'round' => [...$reveal['round'], 'letters' => $letters]]))
        ->toThrow(InvalidArgumentException::class, 'Bought letters')
        ->and(fn () => RoomLettersData::fromArray(['bought' => [], 'orders' => $letters['orders'], 'price' => 'half']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomLettersData::fromArray(['bought' => [], 'orders' => [], 'price' => 'rest']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomLettersData::fromArray([...$letters, 'orders' => [[...$letters['orders'][0], $letters['bought'][0]]]]))->toThrow(InvalidArgumentException::class);
});

it('gives a race that is over its own ranking at v 12, and nothing else one', function (): void {
    // ADR 025 as amended 2026-12-04: the final says who won that game; `ranking` stays the room's standing.
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.')) as $name) {
        $state = roomFixture($name);
        $ended = ($state['game']['kind'] ?? null) === 'race' && $state['game']['phase'] === 'over';

        expect(array_key_exists('final', $state))->toBeTrue($name)
            ->and($state['final'] !== null)->toBe($ended, $name);

        if ($ended) {
            // The same rows as the room's standing — every player not removed —, placed by this game alone.
            expect(array_column($state['final'], 'player_id'))->toEqualCanonicalizing(array_column($state['ranking'], 'player_id'), $name);
        }
    }

    // A room's second game: its winner is not the room's leader, and each row has no more than the room gave it.
    $second = roomFixture('state.over.second');
    $room = array_column($second['ranking'], 'points', 'player_id');

    expect($second['final'][0]['place'])->toBe(1)
        ->and($second['final'][0]['player_id'])->not->toBe($second['ranking'][0]['player_id']);

    foreach ($second['final'] as $row) {
        expect($row['points'])->toBeLessThanOrEqual($room[$row['player_id']]);
    }

    $over = roomFixture('state.over');
    $answer = roomFixture('state.answer');

    expect(fn () => RoomStateData::fromArray([...$over, 'final' => null]))->toThrow(InvalidArgumentException::class, 'own ranking')
        ->and(fn () => RoomStateData::fromArray([...$answer, 'final' => $over['final']]))->toThrow(InvalidArgumentException::class, 'own ranking')
        ->and(fn () => RoomStateData::fromArray([...roomFixture('state.lobby'), 'final' => []]))->toThrow(InvalidArgumentException::class, 'own ranking')
        ->and(fn () => RoomStateData::fromArray([...roomFixture('state.match.over'), 'final' => []]))->toThrow(InvalidArgumentException::class, 'own ranking')
        ->and(fn () => RoomStateData::fromArray([...roomFixture('state.domino.over'), 'final' => []]))->toThrow(InvalidArgumentException::class, 'own ranking');
});

it('says the room\'s voice at v 5, each player\'s standing only while it is on, and nothing of it in a closed room', function (): void {
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.')) as $name) {
        $state = roomFixture($name);

        expect($state['v'])->toBe(14, $name)
            ->and(RoomStateData::VERSION)->toBe(14)
            ->and(array_key_last($state))->toBe('voice', $name);

        foreach ($state['players'] as $player) {
            // A standing, never whether they are in the voice, their microphone or whether they speak.
            expect(array_keys($player))->toBe(['id', 'name', 'present', 'host', 'voice', 'ready'], $name)
                ->and($player['voice'] !== null)->toBe(($state['voice']['on'] ?? false) && ($player['host'] || $player['present']), $name);
        }

        if ($state['voice'] !== null) {
            expect(array_keys($state['voice']))->toBe(['on', 'agreed'], $name)
                ->and($state['room']['status'])->toBe('open', $name);
        }
    }

    $voice = roomFixture('state.voice');
    $off = roomFixture('state.voice.off');

    expect($voice['voice'])->toBe(['on' => true, 'agreed' => true])
        ->and(array_column($voice['players'], 'voice'))->toBe(['open', 'open', 'muted', null, 'waiting'])
        ->and($off['voice'])->toBe(['on' => false, 'agreed' => false])
        ->and($off['me']['host'])->toBeTrue()
        ->and(array_unique(array_column($off['players'], 'voice')))->toBe([null]);

    // A key of voice in a closed room fails, as does a standing while the voice is off, or none while it is on.
    $closed = [...$voice, 'room' => [...$voice['room'], 'status' => 'closed', 'code' => null], 'setup' => null];
    $quiet = static fn (array $state): array => [...$state, 'players' => array_map(static fn (array $player): array => [...$player, 'voice' => null], $state['players'])];

    expect(fn () => RoomStateData::fromArray($quiet($closed)))->toThrow(InvalidArgumentException::class, 'closed room has no voice')
        ->and(fn () => RoomStateData::fromArray([...$quiet($closed), 'voice' => null])->voice)->not->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray([...$voice, 'voice' => ['on' => false, 'agreed' => true]]))->toThrow(InvalidArgumentException::class, 'voice standing')
        ->and(fn () => RoomStateData::fromArray([...$voice, 'voice' => null]))->toThrow(InvalidArgumentException::class, 'voice standing')
        ->and(fn () => RoomStateData::fromArray($quiet($voice)))->toThrow(InvalidArgumentException::class, 'voice standing')
        ->and(fn () => RoomStateData::fromArray([...$voice, 'v' => 4]))->toThrow(InvalidArgumentException::class, 'version')
        ->and(fn () => RoomStateData::fromArray([...$voice, 'players' => [...array_slice($voice['players'], 0, 3), [...$voice['players'][3], 'voice' => 'open'], $voice['players'][4]]]))->toThrow(InvalidArgumentException::class, 'voice standing');
});

it('carries a board game\'s match in its game\'s state, shaped by its phase, and refuses one out of place', function (): void {
    // A domino game's state has its own test below (Y5).
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.') && ! str_starts_with($name, 'state.domino')) as $name) {
        $state = roomFixture($name);
        $board = ($state['game']['kind'] ?? null) === 'board';

        expect($state['match'] !== null)->toBe($board, $name)
            ->and($state['round'] !== null)->toBe(! $board && ($state['game']['phase'] ?? null) === 'live', $name)
            ->and(array_keys($state['game'] ?? ['kind' => 'race']))->toContain('kind');

        if ($board) {
            expect(array_keys($state['match']))->toBe(['phase', 'starts_ms', 'sides', 'turn', 'ply', 'since_ms', 'flag_ms', 'position', 'last', 'moves', 'legal', 'offer', 'can_offer', 'result'], $name)
                ->and($state['match']['phase'] === 'over')->toBe($state['game']['phase'] === 'over', $name)
                ->and(array_column($state['match']['sides'], 'color'))->toBe(['white', 'black'], $name)
                ->and(count($state['match']['moves']))->toBe($state['match']['ply'], $name);
        }
    }

    $play = roomFixture('state.match.play');
    $watch = roomFixture('state.match.watch');
    $offer = roomFixture('state.match.offer');
    $over = roomFixture('state.match.over');

    // The seat to move is offered the compulsory capture; the watcher sees the same board and nothing to play.
    expect($play['match']['legal'])->toBe(['capture' => true, 'paths' => [['d4', 'f6']]])
        ->and($watch['match']['legal'])->toBeNull()
        ->and(array_diff_key($watch['match'], ['legal' => true]))->toBe(array_diff_key($play['match'], ['legal' => true]))
        ->and([$offer['match']['offer'], $offer['match']['can_offer']])->toBe(['black', false])
        ->and($over['match']['result']['ending'])->toBe('resigned')
        ->and(roomFixture('state.match.countdown')['match']['phase'])->toBe('countdown');

    // A key of a match in a phase that has none fails, as the zod schemas do.
    $refused = static function (array $state, array $match, string $why): void {
        expect(fn () => RoomStateData::fromArray([...$state, 'match' => [...$state['match'], ...$match]]))
            ->toThrow(InvalidArgumentException::class, $why);
    };

    $refused($play, ['result' => $over['match']['result']], 'result');
    $refused($over, ['legal' => $play['match']['legal']], 'Legal moves');
    $refused($over, ['turn' => 'white'], 'side to move');
    $refused(roomFixture('state.match.countdown'), ['offer' => 'black'], 'Before the clock starts');
    $refused(roomFixture('state.match.countdown'), ['can_offer' => true], 'draw');
    $refused($play, ['offer' => 'white'], 'just moved');
    $refused($play, ['moves' => ['c3-d4']], 'moves made');
    $refused($play, ['sides' => array_reverse($play['match']['sides'])], 'white and then black');

    // A match only for a board game, and over exactly when its game is.
    expect(fn () => RoomStateData::fromArray([...$play, 'match' => null]))->toThrow(InvalidArgumentException::class, 'match')
        ->and(fn () => RoomStateData::fromArray([...roomFixture('state.answer'), 'match' => $play['match']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray([...$over, 'game' => [...$over['game'], 'phase' => 'live'], 'taunts' => $play['taunts']]))->toThrow(InvalidArgumentException::class, 'over exactly')
        ->and(fn () => RoomStateData::fromArray([...$play, 'round' => roomFixture('state.answer')['round']]))->toThrow(InvalidArgumentException::class, 'round')
        ->and(fn () => RoomStateData::fromArray([...$play, 'game' => [...$play['game'], 'kind' => 'race']]))->toThrow(InvalidArgumentException::class, 'kind')
        ->and(fn () => RoomStateData::fromArray([...$play, 'setup' => [...$play['setup'], 'rounds' => 5]]))->toThrow(InvalidArgumentException::class);
});

it('ends a match by each of its endings, its places by the outcome', function (string $ending, string $outcome, array $places): void {
    $over = roomFixture('state.match.over');
    $standing = $over['match']['result']['standing'];
    $result = ['outcome' => $outcome, 'ending' => $ending, 'standing' => [[...$standing[0], 'place' => $places[0]], [...$standing[1], 'place' => $places[1]]], 'spent' => []];
    $state = [...$over, 'match' => [...$over['match'], 'result' => $result]];

    expect(RoomStateData::fromArray($state)->toArray())->toBe($state);

    // The places follow the outcome, never the points; only a stopped game has none; an ending has its kind of outcome.
    $wrongPlaces = $places === [1, 2] ? [2, 1] : [1, 2];
    $misplaced = [[...$standing[0], 'place' => $wrongPlaces[0]], [...$standing[1], 'place' => $wrongPlaces[1]]];

    foreach ([['standing' => $misplaced], ['outcome' => $outcome === 'none' ? 'white' : 'none'], ['outcome' => $outcome === 'draw' ? 'white' : 'draw']] as $wrong) {
        expect(fn () => RoomStateData::fromArray([...$state, 'match' => [...$state['match'], 'result' => [...$result, ...$wrong]]]))
            ->toThrow(InvalidArgumentException::class);
    }
})->with([
    'no_moves' => ['no_moves', 'white', [1, 2]],
    'resigned' => ['resigned', 'black', [1, 2]],
    'left' => ['left', 'white', [1, 2]],
    'time' => ['time', 'black', [1, 2]],
    'agreed' => ['agreed', 'draw', [1, 1]],
    'repetition' => ['repetition', 'draw', [1, 1]],
    'three_kings' => ['three_kings', 'draw', [1, 1]],
    'main_road' => ['main_road', 'draw', [1, 1]],
    'balance' => ['balance', 'draw', [1, 1]],
    'kings_only' => ['kings_only', 'draw', [1, 1]],
    'stopped' => ['stopped', 'none', [null, null]],
]);

it('takes an act of each kind as the device sends it, and never a leave', function (): void {
    $move = roomFixture('act');

    $named = ['event_id' => $move['event_id'], 'game_id' => $move['game_id']];

    expect(RoomActData::fromArray($move)->toArray())->toBe($move)
        ->and(RoomActData::fromArray([...$named, 'kind' => 'resign'])->toArray())->toBe([...$named, 'kind' => 'resign'])
        ->and(RoomActData::fromArray([...$named, 'kind' => 'offer', 'ply' => 3])->toArray())->toBe([...$named, 'kind' => 'offer', 'ply' => 3]);

    foreach ([['kind' => 'leave', 'ply' => 2], ['kind' => 'move', 'ply' => 2], ['kind' => 'resign', 'ply' => 2], ['kind' => 'offer'], ['kind' => 'decline', 'ply' => 2, 'path' => ['d4', 'f6']]] as $wrong) {
        expect(fn () => RoomActData::fromArray([...$named, ...$wrong]))->toThrow(InvalidArgumentException::class);
    }
});

it('carries a domino game\'s domino in its game\'s state, shaped by its phase, and refuses one out of place', function (): void {
    foreach (array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.')) as $name) {
        $state = roomFixture($name);
        $domino = ($state['game']['kind'] ?? null) === 'domino';

        expect($state['domino'] !== null)->toBe($domino, $name);

        expect(array_keys($state['setup']))->toBe($state['setup']['kind'] === 'domino' ? ['kind', 'mechanic', 'difficulty', 'turn_ms', 'table', 'seats', 'computer', 'played'] : array_keys($state['setup']), $name);

        if ($domino) {
            // Played once the game is over with this very choice: the table, the players in their seats, the computer.
            expect($state['setup']['played'])->toBe($state['game']['phase'] === 'over' && $state['setup']['table'] === $state['game']['table']
                && $state['setup']['seats'] === array_column($state['domino']['seats'], 'player_id') && $state['setup']['computer'] === $state['game']['computer'], $name);
            // «101»'s keys exactly as v 10 had them, and v 13's `pile`; «Telefon 365»'s its own (ADR 039 decisions 13, 18; ADR 038 decision 122).
            expect(array_keys($state['domino']))->toBe($state['game']['mechanic'] === 'domino_365'
                ? ['phase', 'starts_ms', 'seats', 'sides', 'bank', 'hand', 'ply', 'turn', 'since_ms', 'flag_ms', 'line', 'first', 'phone', 'arms', 'ends', 'sum', 'scored', 'boneyard', 'pile', 'last', 'mine', 'sheet', 'result']
                : ['phase', 'starts_ms', 'seats', 'sides', 'bank', 'hand', 'ply', 'turn', 'since_ms', 'flag_ms', 'line', 'first', 'ends', 'boneyard', 'pile', 'last', 'mine', 'sheet', 'result'], $name)
                ->and($state['domino']['phase'] === 'over')->toBe($state['game']['phase'] === 'over', $name)
                ->and([$state['round'], $state['match']])->toBe([null, null], $name);
        }
    }

    $play = roomFixture('state.domino.play');
    $watch = roomFixture('state.domino.watch');
    $screen = roomFixture('state.domino.screen');
    $sheet = roomFixture('state.domino.sheet.blocked');
    $over = roomFixture('state.domino.over');
    $countdown = roomFixture('state.domino.countdown');

    // The seat to move has its own tiles and plays; the watcher and the screen — the host sits — none, and the same table.
    expect($play['domino']['mine']['seat'])->toBe($play['domino']['turn'])
        ->and(collect($play['domino']['mine']['legal'])->contains(static fn (array $legal): bool => $legal['ends'] === ['left', 'right']))->toBeTrue()
        ->and([$watch['domino']['mine'], $screen['domino']['mine']])->toBe([null, null])
        ->and($screen['me']['host'])->toBeTrue()
        ->and(array_diff_key($watch['domino'], ['mine' => true]))->toBe(array_diff_key($play['domino'], ['mine' => true]))
        ->and(roomFixture('state.domino.opener')['domino']['mine']['may_yield'])->toBeTrue()
        ->and(roomFixture('state.domino.drew')['domino']['mine']['drawn'])->toHaveCount(4)
        ->and(roomFixture('state.domino.away')['domino']['mine']['away'])->toBeTrue()
        ->and([$over['domino']['result']['ending'], $over['domino']['result']['dry'], $over['domino']['sheet']['next']])->toBe(['target', true, null])
        ->and(roomFixture('state.domino.stopped')['domino']['result']['ending'])->toBe('stopped')
        ->and(roomFixture('state.domino.chosen')['setup'])->toMatchArray(['kind' => 'domino', 'table' => 'pairs', 'computer' => 2, 'played' => false])
        ->and(roomFixture('state.domino.chosen')['setup']['seats'][3])->toBeNull();

    // A key of a domino game in a phase that has none fails, as the zod schemas do.
    $refused = static function (array $state, array $domino, string $why): void {
        expect(fn () => RoomStateData::fromArray([...$state, 'domino' => [...$state['domino'], ...$domino]]))
            ->toThrow(InvalidArgumentException::class, $why);
    };

    $refused($play, ['sheet' => $sheet['domino']['sheet']], 'sheet');
    $refused($play, ['result' => $over['domino']['result']], 'result');
    $refused($sheet, ['result' => $over['domino']['result']], 'result');
    $refused($sheet, ['turn' => 0], 'seat to move');
    $refused($sheet, ['mine' => [...$sheet['domino']['mine'], 'legal' => [['tile' => $sheet['domino']['mine']['tiles'][0], 'ends' => ['left']]]]], 'Plays are offered');
    $refused($watch, ['mine' => [...$play['domino']['mine'], 'seat' => ($play['domino']['turn'] + 1) % 4]], 'Plays are offered');
    $refused($countdown, ['line' => $play['domino']['line'], 'first' => 0, 'ends' => $play['domino']['ends']], 'Before the first hand');
    $refused($over, ['sheet' => $sheet['domino']['sheet']], 'No hand follows');
    $refused($sheet, ['sheet' => [...$sheet['domino']['sheet'], 'until_ms' => null, 'next' => null, 'go_on' => null]], 'pause between hands');
    // «Növbəti əl» is said exactly while a next hand follows (ADR 038 decision 148).
    $refused($sheet, ['sheet' => [...$sheet['domino']['sheet'], 'go_on' => null]], 'Növbəti əl');
    $refused($over, ['sheet' => [...$over['domino']['sheet'], 'go_on' => ['by' => [], 'awaited' => [0]]]], 'Növbəti əl');
    $refused($play, ['line' => [['tile' => '7-1', 'left' => 7, 'right' => 1]]], 'one of the 28');
    $refused($play, ['seats' => array_reverse($play['domino']['seats'])], 'order of the turns');

    // A domino only for a domino game, and over exactly when its game is.
    expect(fn () => RoomStateData::fromArray([...$play, 'domino' => null]))->toThrow(InvalidArgumentException::class, 'domino')
        ->and(fn () => RoomStateData::fromArray([...roomFixture('state.answer'), 'domino' => $play['domino']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray([...$over, 'game' => [...$over['game'], 'phase' => 'live'], 'taunts' => $play['taunts']]))->toThrow(InvalidArgumentException::class, 'over exactly')
        ->and(fn () => RoomStateData::fromArray([...$play, 'game' => [...$play['game'], 'kind' => 'board']]))->toThrow(InvalidArgumentException::class, 'kind')
        ->and(fn () => RoomStateData::fromArray([...$play, 'game' => array_diff_key($play['game'], ['table' => true])]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray([...$play, 'setup' => [...$play['setup'], 'seats' => [null, null]]]))->toThrow(InvalidArgumentException::class);
});

it('carries a game of «Telefon 365» in a shape of its own, tied to its mechanic, and refuses a key of either shape in the other (ADR 039 decisions 18, 45, 46)', function (): void {
    $names = array_values(array_filter(array_keys(roomPayloads()), static fn (string $name): bool => str_starts_with($name, 'state.domino365.')));

    expect($names)->toHaveCount(16);

    foreach ($names as $name) {
        $state = roomFixture($name);

        expect(RoomStateData::fromArray($state)->toArray())->toBe($state, $name)
            ->and($state['setup']['mechanic'])->toBe('domino_365', $name)
            ->and($state['game']['mechanic'] ?? 'domino_365')->toBe('domino_365', $name)
            ->and($state['game']['target'] ?? 365)->toBe(365, $name);

        if ($state['domino'] !== null) {
            expect(array_keys($state['domino']['arms']))->toBe(['up', 'down'], $name)
                ->and(array_column($state['domino']['scored'], 'side'))->toBe(range(0, count($state['domino']['sides']) - 1), $name)
                ->and($state['domino']['sum'])->toBe(array_sum(array_column($state['domino']['ends'], 'counts')), $name)
                ->and($state['domino']['boneyard']['reserve'])->toBe(1, $name);
        }
    }

    $play = roomFixture('state.domino365.play');
    $sheet = roomFixture('state.domino365.sheet.capped');
    $hundred = roomFixture('state.domino.play');
    $roundTrips = static fn (array $state): bool => rescue(static fn (): bool => RoomStateData::fromArray($state)->toArray() === $state, false, false);

    // A key of one game's shape in the other's never comes back out: strict both ways.
    expect($roundTrips($play))->toBeTrue()
        ->and($roundTrips([...$play, 'domino' => [...$play['domino'], 'open' => true]]))->toBeFalse()
        ->and($roundTrips([...$hundred, 'domino' => [...$hundred['domino'], 'phone' => null]]))->toBeFalse()
        ->and($roundTrips([...$hundred, 'domino' => [...$hundred['domino'], 'sum' => 0]]))->toBeFalse()
        ->and($roundTrips([...$play, 'domino' => array_diff_key($play['domino'], ['scored' => true])]))->toBeFalse()
        // The mechanic says which shape: «101»'s with the other's mechanic, and the other way round, fails.
        ->and($roundTrips([...$hundred, 'game' => [...$hundred['game'], 'mechanic' => 'domino_365']]))->toBeFalse()
        ->and($roundTrips([...$play, 'game' => [...$play['game'], 'mechanic' => 'domino_101']]))->toBeFalse()
        // «101»'s values stay v 10's: no `capped` line, no opener `three_two`.
        ->and($roundTrips([...$sheet, 'domino' => [...$sheet['domino'], 'sheet' => [...$sheet['domino']['sheet'], 'lines' => [['side' => 0, 'line' => 'opened', 'points' => 13]]]]]))->toBeFalse()
        ->and(fn () => RoomStateData::fromArray([...$hundred, 'domino' => [...$hundred['domino'], 'last' => [...$hundred['domino']['last'], 'end' => 'up']]]))->toThrow(InvalidArgumentException::class);

    // …and refused as zod refuses them (decision 45): «101» writes no `capped` line and opens no hand by
    // `three_two` or `blank_double`; «Telefon 365» never by the fewest pips (`fewest`, T3–T5).
    $hundredSheet = roomFixture('state.domino.sheet.finished');
    $why = static fn (array $state, string $why): array => [...$state, 'domino' => [...$state['domino'], 'hand' => [...$state['domino']['hand'], 'why' => $why]]];
    $next = static fn (array $state, string $why): array => [...$state, 'domino' => [...$state['domino'], 'sheet' => [...$state['domino']['sheet'], 'next' => [...$state['domino']['sheet']['next'], 'why' => $why]]]];

    expect($roundTrips($hundredSheet))->toBeTrue()
        ->and($roundTrips($sheet))->toBeTrue()
        ->and($roundTrips([...$hundredSheet, 'domino' => [...$hundredSheet['domino'], 'sheet' => [...$hundredSheet['domino']['sheet'], 'lines' => [['side' => 0, 'line' => 'capped', 'points' => 5]]]]]))->toBeFalse()
        ->and($roundTrips($why($hundredSheet, 'three_two')))->toBeFalse()
        ->and($roundTrips($why($hundred, 'blank_double')))->toBeFalse()
        ->and($roundTrips($next($hundredSheet, 'three_two')))->toBeFalse()
        ->and($roundTrips($why($play, 'fewest')))->toBeFalse()
        ->and($roundTrips($next($sheet, 'fewest')))->toBeFalse()
        // Each game's own reasons still come back: «101»'s `fewest`, «Telefon 365»'s `blank_double`.
        ->and($roundTrips($why($hundred, 'fewest')))->toBeTrue()
        ->and($roundTrips($next($hundredSheet, 'fewest')))->toBeTrue()
        ->and($roundTrips($why($play, 'blank_double')))->toBeTrue()
        ->and($roundTrips($next($sheet, 'three_two')))->toBeTrue();

    // What the shape holds to, as the zod schemas do.
    $refused = static function (array $state, array $domino, string $why): void {
        expect(fn () => RoomStateData::fromArray([...$state, 'domino' => [...$state['domino'], ...$domino]]))
            ->toThrow(InvalidArgumentException::class, $why);
    };

    $refused($play, ['sum' => $play['domino']['sum'] + 5], 'sum');
    $refused($play, ['arms' => ['up' => [['tile' => '6-1', 'near' => 6, 'far' => 1]], 'down' => []]], 'Only a telephone has arms');
    $refused($play, ['boneyard' => [...$play['domino']['boneyard'], 'closed' => true]], 'never closed');
    $refused($play, ['scored' => array_reverse($play['domino']['scored'])], 'order of the sides');
    $refused($sheet, ['sheet' => [...$sheet['domino']['sheet'], 'gain' => $sheet['domino']['sheet']['pips'] + 5]], 'rounded up');
    $refused(roomFixture('state.domino365.knockout'), ['sheet' => $sheet['domino']['sheet']], 'No hand follows');
    $watch = roomFixture('state.domino365.watch');
    $refused($watch, ['mine' => [...$play['domino']['mine'], 'seat' => ($watch['domino']['turn'] + 1) % 2]], 'Plays are offered');
});

it('takes a domino act of each kind as the device sends it, and refuses one of another form', function (): void {
    foreach (['act.play', 'act.yield', 'act.back', 'act.next'] as $name) {
        $act = roomFixture($name);

        expect(RoomActData::fromArray($act)->toArray())->toBe($act, $name);
    }

    $named = ['event_id' => roomFixture('act.play')['event_id'], 'game_id' => roomFixture('act.play')['game_id']];

    foreach ([['kind' => 'play', 'ply' => 2], ['kind' => 'yield'], ['kind' => 'yield', 'ply' => 2, 'path' => ['6-5']], ['kind' => 'back', 'ply' => 2], ['kind' => 'back', 'path' => ['6-5']], ['kind' => 'next'], ['kind' => 'next', 'ply' => 2, 'path' => [1]]] as $wrong) {
        expect(fn () => RoomActData::fromArray([...$named, ...$wrong]))->toThrow(InvalidArgumentException::class);
    }

    // The form, never the judge: a tile not written the one way, an end of no name, a third item, a
    // pair without its end, five pairs (ADR 039 decision 46: an end is one of four, a play two to four pairs).
    foreach ([['6-5', 'left', 'right'], ['5-6'], ['6-5', 'middle'], ['7-1'], [], ['6-6', 'left', '5-5'], ['6-6', 'up', '5-5', null], ['6-6', 'left', '5-5', 'right', '4-4', 'up', '3-3', 'down', '2-2', 'left']] as $path) {
        expect(fn () => RoomActData::validate([...$named, 'kind' => 'play', 'ply' => 3, 'path' => $path]))->toThrow(ValidationException::class);
    }

    expect(RoomActData::validate([...$named, 'kind' => 'play', 'ply' => 3, 'path' => ['0-0']])->path)->toBe(['0-0'])
        ->and(RoomActData::validate([...$named, 'kind' => 'play', 'ply' => 3, 'path' => ['6-5', 'up']])->path)->toBe(['6-5', 'up'])
        ->and(RoomActData::validate([...$named, 'kind' => 'play', 'ply' => 3, 'path' => ['6-6', 'left', '5-5', 'down']])->path)->toBe(['6-6', 'left', '5-5', 'down']);
});

it('holds a game taken by hand to its pile: no tile under a place of a pile that is not open, no tile of a seat in the deal, no pile in a dealt game (ADR 038 decisions 111, 119, 120, 122)', function (): void {
    $deal = roomFixture('state.domino.pick.deal');
    $sheet = roomFixture('state.domino.pick.sheet');
    $play = roomFixture('state.domino.play');
    $with = static fn (array $state, array $domino): array => [...$state, 'domino' => [...$state['domino'], ...$domino]];
    $pile = $deal['domino']['pile'];
    $places = $pile['places'];
    $places[0]['tile'] = '6-6';

    expect(fn () => RoomStateData::fromArray($with($deal, ['pile' => [...$pile, 'places' => $places]])))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray($with($deal, ['pile' => [...$pile, 'open' => ['salt' => str_repeat('a', 64)]]])))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray($with($deal, ['mine' => [...$deal['domino']['mine'], 'tiles' => ['6-6', '5-5', '4-4']]])))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray($with($play, ['pile' => $sheet['domino']['pile']])))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RoomStateData::fromArray([...$deal, 'domino' => [...$deal['domino'], 'pile' => null]]))->toThrow(InvalidArgumentException::class);

    // Every fixture of a dealt game has the keys v 13 added, null; every game taken by hand its pile.
    foreach (array_keys(roomPayloads()) as $name) {
        $state = roomFixture($name);

        if (! str_starts_with($name, 'state.') || ($state['domino'] ?? null) === null) {
            continue;
        }

        $byHand = str_contains($name, '.pick.');

        expect($state['game']['deal_ms'])->toBe($byHand ? 20_000 : null, $name)
            ->and($state['domino']['pile'] === null)->toBe(! $byHand, $name)
            ->and($byHand || ($state['domino']['mine']['draw'] ?? null) === null)->toBeTrue($name);
    }
});
