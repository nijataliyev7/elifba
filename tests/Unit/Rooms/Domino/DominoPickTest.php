<?php

use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomSeatStanding;
use App\Domain\Rooms\Enums\RoomTable;
use App\Domain\Rooms\Support\Domino\Domino101;
use App\Domain\Rooms\Support\Domino\Domino365;
use App\Domain\Rooms\Support\Domino\DominoAccount;
use App\Domain\Rooms\Support\Domino\DominoAct;
use App\Domain\Rooms\Support\Domino\DominoDeal;
use App\Domain\Rooms\Support\Domino\DominoGame;
use App\Domain\Rooms\Support\Domino\DominoPile;
use App\Domain\Rooms\Support\Domino\DominoPlaces;
use App\Domain\Rooms\Support\Domino\DominoTile;
use App\Domain\Rooms\Support\Domino\DominoVariant;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Tests\Support\Domino;
use Tests\Support\TelefonOracle;

/*
 * Decision 116 of ADR 038 (its test in decision 131): a hand taken by hand
 * is the hand the judge runs through over the deal its taps made. For
 * random games at every table of both variants — every seat taking at
 * once in a random order of places, draws of random places, random plays
 * —, let each hand's deal be each seat's tiles in the order it took them
 * and, as the boneyard, the tiles drawn in the order their places were
 * named and then the tiles never drawn in the order of their places; the
 * same plays over those deals, dealt by the server, give the same view to
 * the seat to move before every play — its tiles, the line, every count,
 * every event, its plays —, the same `then`, line, ending, count, sheet
 * and lines of the account. And every hand of both games' `hands.json`,
 * taken by hand in the fixture's order, gives the fixture's answers.
 */

const PICK_STARTS_MS = 1_795_534_800_000;
const PICK_DEAL_MS = 20_000;
const PICK_TURN_MS = 30_000;
const PICK_REVEAL_MS = 10_000;

/**
 * A game taken by hand, played by a random source from its first pile to
 * the end of its `$hands`-th hand or the game's: every seat takes at once,
 * each tap a random short seat and a random free place; a seat to draw
 * draws random free places; a seat to move plays one of its plays — of
 * one tile or, in «Telefon 365», of several doubles — or, now and then,
 * gives the opening. What it drew, by hand, in the order named.
 *
 * @param  DominoVariant<DominoAccount>  $rules
 * @return array{acts: list<DominoAct>, drawn: array<int, list<string>>, game: DominoGame<DominoAccount>, draws: int, thrown: int}
 */
function pickPlayed(DominoVariant $rules, RoomTable $table, int $seed, int $hands): array
{
    $random = new Randomizer(new Xoshiro256StarStar($seed));
    $seats = range(0, $table->seats() - 1);
    $acts = [];
    $drawn = [];
    $draws = 0;
    $thrown = 0;
    $nowMs = PICK_STARTS_MS;

    foreach (range(1, 3_000) as $step) {
        $game = pickReplay($rules, $table, $seed, $acts, $nowMs);
        $last = $game->hand();

        if ($game->phase === RoomDominoPhase::Over || ($game->dealing() === null && count($game->hands) >= $hands && $last?->over() === true)) {
            return ['acts' => $acts, 'drawn' => $drawn, 'game' => $game, 'draws' => $draws, 'thrown' => $thrown];
        }

        $nowMs += 100;

        if ($game->phase === RoomDominoPhase::Sheet) {
            $nowMs = (int) $game->untilMs();

            continue;
        }

        if ($game->phase === RoomDominoPhase::Deal) {
            $pile = $game->dealing() ?? throw new LogicException('A deal has its pile.');

            if ($pile->thrown !== null) {
                $thrown++;
                $nowMs = (int) $game->thrownUntilMs();

                continue;
            }

            $short = array_values(array_filter($seats, static fn (int $seat): bool => $pile->held($seat) < RoomTable::HAND));
            $free = $pile->free();
            $acts[] = DominoAct::take($game->ply, $free[$random->getInt(0, count($free) - 1)], $short[$random->getInt(0, count($short) - 1)], $nowMs);

            continue;
        }

        $hand = $game->hand() ?? throw new LogicException('A hand is played.');
        $drawing = $game->drawing();

        if ($drawing !== null) {
            $places = DominoPlaces::chosen(($game->pile ?? throw new LogicException('A hand taken by hand has its pile.'))->free(), $drawing['take'], $random);
            $drawn[$hand->number] = [...$drawn[$hand->number] ?? [], ...array_map(static fn (int $place): string => $game->pile->tileAt($place)->name(), $places)];
            $acts[] = DominoAct::draw($game->ply, $places, $nowMs);
            $draws++;

            continue;
        }

        if ($game->mayGive() && $random->getInt(0, 2) === 0) {
            $acts[] = DominoAct::yield($game->ply, $nowMs);

            continue;
        }

        $plays = [
            ...array_map(static fn (array $play): array => $play['ends'] === [] ? [$play['tile']->name()] : [$play['tile']->name(), $play['ends'][0]], $game->legal()),
            ...array_map(static fn (array $play): array => array_merge(...array_map(static fn (array $pair): array => [$pair['tile']->name(), (string) $pair['end']], $play)), $game->together()),
        ];
        $acts[] = DominoAct::play($game->ply, $plays[$random->getInt(0, count($plays) - 1)], $nowMs);
    }

    throw new LogicException('A game that did not end.');
}

/**
 * The same game dealt by the server: each hand's deal built from the taps
 * (decision 116), its plays and gives one after another.
 *
 * @param  DominoVariant<DominoAccount>  $rules
 * @param  array{acts: list<DominoAct>, drawn: array<int, list<string>>, game: DominoGame<DominoAccount>}  $played
 * @return array{deals: array<int, DominoDeal>, acts: list<DominoAct>, plies: array<int, int>}
 */
function pickDealt(DominoVariant $rules, RoomTable $table, array $played): array
{
    $deals = [];

    foreach ($played['game']->hands as $hand) {
        $deals[$hand->number] = DominoDeal::set(
            $table,
            array_map(DominoTile::names(...), $hand->deal->hands),
            [...$played['drawn'][$hand->number] ?? [], ...DominoTile::names($hand->boneyard)],
        );
    }

    $acts = [];
    $plies = [];

    foreach ($played['acts'] as $index => $act) {
        if ($act->kind === DominoAct::PLAY || $act->kind === DominoAct::YIELD) {
            $plies[$index] = count($acts);
            $acts[] = new DominoAct($act->kind, count($acts), $act->path, null, false, $act->actedMs);
        }
    }

    return ['deals' => $deals, 'acts' => $acts, 'plies' => $plies];
}

/**
 * @param  DominoVariant<DominoAccount>  $rules
 * @param  list<DominoAct>  $acts
 * @param  array<int, DominoDeal>  $deals
 * @return DominoGame<DominoAccount>
 */
function pickReplay(DominoVariant $rules, RoomTable $table, int $seed, array $acts, int $atMs, ?array $deals = null): DominoGame
{
    $presence = array_fill(0, $table->seats(), RoomSeatStanding::Playing);

    return $deals === null
        ? DominoGame::replay($rules, $table, DominoDeal::source($table, $seed), $presence, PICK_STARTS_MS, PICK_TURN_MS, PICK_REVEAL_MS, 2, null, $acts, $atMs, PICK_DEAL_MS, DominoPile::salts($seed))
        : DominoGame::replay($rules, $table, static fn (int $hand, int $try): DominoDeal => $deals[$hand] ?? throw new LogicException("No deal of hand {$hand}."), $presence, PICK_STARTS_MS, PICK_TURN_MS, PICK_REVEAL_MS, 2, null, $acts, $atMs);
}

/**
 * What a hand shows: every seat's tiles, the line, the ends, the boneyard's
 * count and whether it is shut, the latest act and what followed it, and
 * once it is over its ending, who ended it and its count.
 *
 * @param  DominoGame<DominoAccount>  $game
 * @return array<string, mixed>
 */
function pickShown(DominoGame $game): array
{
    $hand = $game->hand() ?? throw new LogicException('A hand is open.');

    return [
        'number' => $hand->number,
        'opener' => [$hand->opener, $hand->why],
        'tiles' => array_map(DominoTile::names(...), $hand->tiles),
        'line' => Domino::lineOf($hand),
        'ends' => $hand->ends(),
        'boneyard' => count($hand->boneyard),
        'closed' => $hand->closed(),
        'last' => $hand->last === null ? null : [...$hand->last, 'tile' => $hand->last['tile']?->name()],
        'drawn' => array_map(DominoTile::names(...), $hand->drawn),
        'events' => array_map(static fn (array $event): array => [...$event, 'tile' => $event['tile']?->name()], $hand->events),
        'ending' => [$hand->ending, $hand->by, $hand->count],
        'scored' => $hand->scored,
    ];
}

/**
 * Every hand of an oracle's `hands.json`, by its index.
 *
 * @return array<string, array{0: int}>
 */
function pickFixtureHands(bool $telefon): array
{
    $hands = [];

    foreach (($telefon ? TelefonOracle::fixture('hands') : Domino::fixture('hands'))['hands'] as $index => $entry) {
        $hands[$entry['id']] = [$index];
    }

    return $hands;
}

/**
 * @return array<string, array{0: DominoVariant<DominoAccount>, 1: RoomTable, 2: int}>
 */
function pickGames(): array
{
    $games = [];

    foreach ([new Domino101, new Domino365] as $rules) {
        foreach ([RoomTable::Two, RoomTable::Three, RoomTable::Four, RoomTable::Pairs] as $table) {
            foreach ([3, 17, 58, 404] as $seed) {
                $games[$rules->computer().' '.$table->value.' '.$seed] = [$rules, $table, $seed];
            }
        }

        // A first deal R4 throws, as the taps made it, and the next try taken again (decision 114).
        $games[$rules->computer().' four 2 (thrown)'] = [$rules, RoomTable::Four, 2];
    }

    return $games;
}

it('gives a hand taken by hand the hand the judge runs through over the deal its taps made (ADR 038 decision 116)', function (DominoVariant $rules, RoomTable $table, int $seed): void {
    $played = pickPlayed($rules, $table, $seed, 3);
    $dealt = pickDealt($rules, $table, $played);

    foreach ($played['acts'] as $index => $act) {
        if (! isset($dealt['plies'][$index])) {
            continue;
        }

        // Before each play or give: the same seat to move sees the same hand and has the same plays.
        $byHand = pickReplay($rules, $table, $seed, $played['acts'], $act->actedMs - 1);
        $server = pickReplay($rules, $table, $seed, $dealt['acts'], $act->actedMs - 1, $dealt['deals']);
        $seat = $byHand->turn();
        $cite = "{$rules->computer()} {$table->value} {$seed} · act {$index}";

        expect($byHand->phase)->toBe(RoomDominoPhase::Play, $cite)
            ->and($server->phase)->toBe(RoomDominoPhase::Play, $cite)
            ->and($server->turn())->toBe($seat, $cite)
            ->and($byHand->drawing())->toBeNull($cite)
            ->and(pickShown($byHand))->toEqual(pickShown($server), $cite)
            ->and($byHand->view((int) $seat))->toEqual($server->view((int) $seat), "{$cite}: the view")
            ->and(Domino::legalSet($byHand->hand()))->toBe(Domino::legalSet($server->hand()), $cite)
            ->and($byHand->together())->toEqual($server->together(), $cite)
            ->and($byHand->barred())->toEqual($server->barred(), $cite)
            ->and($byHand->mayGive())->toBe($server->mayGive(), $cite);
    }

    // At the end: every hand's ending, count and lines of the account, and the account itself.
    $lastMs = $played['acts'][count($played['acts']) - 1]->actedMs + 1;
    $byHand = pickReplay($rules, $table, $seed, $played['acts'], $lastMs);
    $server = pickReplay($rules, $table, $seed, $dealt['acts'], $lastMs, $dealt['deals']);

    expect(count($byHand->hands))->toBe(count($server->hands));

    foreach ($byHand->hands as $number => $hand) {
        $other = $server->hands[$number];

        expect([$hand->ending, $hand->by, $hand->count, Domino::lineOf($hand), array_map(DominoTile::names(...), $hand->tiles), $hand->scored])
            ->toEqual([$other->ending, $other->by, $other->count, Domino::lineOf($other), array_map(DominoTile::names(...), $other->tiles), $other->scored], "hand {$hand->number}");
    }

    expect($byHand->lines)->toEqual($server->lines)
        ->and($byHand->ledger)->toEqual($server->ledger)
        ->and($byHand->winner)->toBe($server->winner)
        ->and($byHand->knockout)->toBe($server->knockout);
})->with(pickGames());

it('meets draws, a thrown deal and every table in the games it compares, so the comparison is not empty', function (): void {
    $draws = 0;
    $thrown = 0;

    foreach (pickGames() as [$rules, $table, $seed]) {
        $played = pickPlayed($rules, $table, $seed, 3);
        $draws += $played['draws'];
        $thrown += $played['thrown'];
    }

    expect($draws)->toBeGreaterThan(50)
        ->and($thrown)->toBeGreaterThan(0);
});

describe('the oracles\' hands, taken by hand in the fixture\'s order', function (): void {
    it('plays every hand of «101»\'s hands.json as the oracle does', function (int $index): void {
        $entry = Domino::fixture('hands')['hands'][$index];
        $cite = "hands.json {$entry['id']}";
        $walk = Domino::walk($entry, 1, true);

        foreach ($walk['steps'] as $step) {
            expect(Domino::canon($step['actual']))->toBe(Domino::canon($step['expected']), "{$cite} · turn {$step['turn']}");
        }

        $hand = $walk['hand'];
        $end = Domino::endOf($hand, $entry['open']);

        expect($hand->taken)->toBeTrue()
            ->and(['seat' => $hand->opener, 'why' => $hand->why->value])->toBe($entry['opener'], "{$cite} · the opener")
            ->and(Domino::canon($end === null ? null : Domino::only($end, $entry['end'])))->toBe(Domino::canon($entry['end']), "{$cite} · the end");
    })->with(pickFixtureHands(false));

    it('plays every hand of «Telefon 365»\'s hands.json as the oracle does', function (int $index): void {
        $entry = TelefonOracle::fixture('hands')['hands'][$index];
        $cite = "hands.json {$entry['id']}";
        $walk = TelefonOracle::walk($entry, true);

        foreach ($walk['steps'] as $step) {
            expect(Domino::canon($step['actual']))->toBe(Domino::canon($step['expected']), "{$cite} · turn {$step['turn']}");
        }

        $hand = $walk['hand'];

        expect($hand->taken)->toBeTrue()
            ->and(['seat' => $hand->opener, 'why' => $hand->why->value])->toBe($entry['opener'], "{$cite} · the opener")
            ->and(Domino::canon(TelefonOracle::endOf($hand)))->toBe(Domino::canon($entry['end']), "{$cite} · the end");
    })->with(pickFixtureHands(true));
});
