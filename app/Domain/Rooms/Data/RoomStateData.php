<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Content\Enums\RoomGameKind;
use App\Domain\Rooms\Enums\RoomDominoPhase;
use App\Domain\Rooms\Enums\RoomGamePhase;
use App\Domain\Rooms\Enums\RoomMatchPhase;
use App\Domain\Rooms\Enums\RoomStatus;
use App\Domain\Rooms\Support\Drivers\DominoDriver;
use InvalidArgumentException;

/**
 * A room's state (docs/architecture.md §12 "The state"; zod `RoomState` in
 * resources/js/rooms/contract.ts, fixtures tests/Fixtures/rooms/state.*.json):
 * the one thing a room page reads after its first props, from
 * `GET /rooms/{room}/state`, and the `state` of those props. Names reach a
 * page only here and in the page's props, in authenticated HTTP; a player
 * is known by `room_players.id`.
 *
 * Three shapes, which the constructor holds to: no game yet (`game` and
 * `round` null, the room's ranking); a live game with its current round
 * (the game's ranking over its closed rounds); a game that is over (no
 * round, the room's standing). What a round serves in each phase is
 * `RoomRoundData`'s rule. An open room also has `setup`, the host's
 * choice of the next game (G2, ADR 026 decision 11; version 2); a closed
 * one has none. A live game also has its taunts (`taunts`, T2, ADR 029
 * decision 15; version 3) as the viewer may see them; nothing else has.
 * Version 4 adds `room.screen` (ADR 028 as amended 2026-11-19).
 * An open room's state says its live voice while the instance's voice is
 * on (`voice`, C3, ADR 031 "The state"; version 5) — whether the host has
 * it on and whether the viewer agreed — and each player's standing in it
 * while it is on, for the host's row and the present players' only; a
 * closed room, and every room while the instance's voice is off, has none.
 *
 * Version 6 (D3, ADR 034 decision 17) has a game's kind: `game` and `setup`
 * are shaped by it (`RoomGameData`, `RoomSetupData`), and a board game —
 * live or over — has its `match` where a live race has its `round`. A
 * match is over exactly when its game is; a live game of either kind has
 * its taunts.
 *
 * Version 7 (ADR 035 decision 6) has each player's `ready`: whether their
 * «Hazıram» between games counts.
 * Version 8 (ADR 037 decision 21) has an anagram question's `clue` and
 * `orders` (`RoomAskData`).
 *
 * Version 10 (Y5, ADR 038 decision 38) has a third kind: a domino game —
 * live or over — has its `domino` where a race has its `round` and a match
 * its `match`, built for its viewer (`RoomDominoData`); `domino` is over
 * exactly when its game is. Every other state has `domino: null`.
 *
 * Version 11 (Y10, ADR 039 decision 18) has a second domino game: a game
 * of «Telefon 365» has its `domino` in a shape of its own
 * (`RoomDomino365Data`), a game of «101» `RoomDominoData` as version 10
 * had it; which shape a game's is, the driver says (`DominoDriver::
 * shapeOf()`, ADR 039 decision 46).
 *
 * Version 12 (ADR 025 as amended 2026-12-04) has `final`: an ended race's
 * own ranking — its points over its closed rounds less its taunts, in
 * dense places —, so that its final says who won that game while
 * `ranking` stays the room's standing over every game. Null while a game
 * is live, without a game, and for a board game and a domino game, whose
 * result has a standing of its own.
 *
 * Version 13 (ADR 038 decision 122, as amended in Y13: decisions 132–133)
 * has a domino game's tiles taken by hand: `game.deal_ms`, a domino
 * game's phase `deal`, a hand being dealt whose opener may be null,
 * `domino.pile` — the face-down pile, its seal, who took which place, the
 * seat to move while it is to draw, every tile and the salt once it is
 * open — and `domino.mine.draw`. A game dealt by the server has them null
 * and is otherwise as in version 12.
 *
 * Version 14 (ADR 038 decision 148, Y15) has a domino sheet's `go_on`:
 * «Növbəti əl» — the seats that said it in the pause after a hand and the
 * seats the pause waits for —, null once the game is over.
 *
 * @phpstan-import-type RoomSummaryArray from RoomSummaryData
 * @phpstan-import-type RoomViewerArray from RoomViewerData
 * @phpstan-import-type RoomPlayerArray from RoomPlayerData
 * @phpstan-import-type RoomGameArray from RoomGameData
 * @phpstan-import-type RoomRoundArray from RoomRoundData
 * @phpstan-import-type RoomMatchArray from RoomMatchData
 * @phpstan-import-type RoomRankedPlayerArray from RoomRankedPlayerData
 * @phpstan-import-type RoomSetupArray from RoomSetupData
 * @phpstan-import-type RoomTauntsArray from RoomTauntsData
 * @phpstan-import-type RoomVoiceArray from RoomVoiceData
 *
 * @phpstan-type RoomStateArray array{v: int, revision: int, server_ms: int, room: RoomSummaryArray, me: RoomViewerArray, players: list<RoomPlayerArray>, game: RoomGameArray|null, round: RoomRoundArray|null, match: RoomMatchArray|null, domino: array<string, mixed>|null, ranking: list<RoomRankedPlayerArray>, final: list<RoomRankedPlayerArray>|null, setup: RoomSetupArray|null, taunts: RoomTauntsArray|null, voice: RoomVoiceArray|null}
 */
final readonly class RoomStateData
{
    public const int VERSION = 14;

    /**
     * @param  list<RoomPlayerData>  $players
     * @param  list<RoomRankedPlayerData>  $ranking
     * @param  list<RoomRankedPlayerData>|null  $final
     */
    public function __construct(
        public int $revision,
        public int $server_ms,
        public RoomSummaryData $room,
        public RoomViewerData $me,
        public array $players,
        public ?RoomGameData $game = null,
        public ?RoomRoundData $round = null,
        public ?RoomMatchData $match = null,
        public array $ranking = [],
        public ?RoomSetupData $setup = null,
        public ?RoomTauntsData $taunts = null,
        public ?RoomVoiceData $voice = null,
        public RoomDominoData|RoomDomino365Data|null $domino = null,
        public ?array $final = null,
    ) {
        $live = $game?->phase === RoomGamePhase::Live;
        $board = $game?->kind() === RoomGameKind::Board;
        $race = $game?->kind() === RoomGameKind::Race;

        if (($room->status === RoomStatus::Open) !== ($setup !== null)) {
            throw new InvalidArgumentException('An open room has its choice of the next game, and a closed one has none.');
        }

        if (($live && $race) !== ($round !== null)) {
            throw new InvalidArgumentException('A live race has its current round, and nothing else has one.');
        }

        if ($board !== ($match !== null)) {
            throw new InvalidArgumentException('A board game has its match, and nothing else has one.');
        }

        if ($match !== null && $live === ($match->phase === RoomMatchPhase::Over)) {
            throw new InvalidArgumentException('A match is over exactly when its game is.');
        }

        if (($game?->kind() === RoomGameKind::Domino) !== ($domino !== null)) {
            throw new InvalidArgumentException('A domino game has its domino, and nothing else has one.');
        }

        if ($game !== null && $domino !== null && ! is_a($domino, DominoDriver::shapeOf($game->mechanic))) {
            throw new InvalidArgumentException('A domino game has the shape of the game it plays.');
        }

        if ($domino !== null && $live === ($domino->phase === RoomDominoPhase::Over)) {
            throw new InvalidArgumentException('A domino game is over exactly when its game is.');
        }

        // ADR 038 decisions 120, 122, 142: a dealt game has no pile; one taken by hand has its pile from the first laying
        // — none in its countdown, and none in a game ended before it.
        if ($domino !== null && $game !== null && ($game->deal_ms === null
            ? $domino->pile !== null
            : ($domino->pile === null && ! in_array($domino->phase, [RoomDominoPhase::Countdown, RoomDominoPhase::Over], true)) || ($domino->pile !== null && $domino->phase === RoomDominoPhase::Countdown))) {
            throw new InvalidArgumentException('A dealt game has no pile, and a game taken by hand has one from its first laying.');
        }

        if (($race && ! $live) !== ($final !== null)) {
            throw new InvalidArgumentException('A race that is over has its own ranking, and nothing else has one.');
        }

        if ($live !== ($taunts !== null)) {
            throw new InvalidArgumentException('A live game has its taunts, and nothing else has any.');
        }

        if ($round !== null && $round->total !== $game?->rounds) {
            throw new InvalidArgumentException('The round counts another game\'s rounds.');
        }

        if ($room->status === RoomStatus::Closed && $voice !== null) {
            throw new InvalidArgumentException('A closed room has no voice.');
        }

        foreach ($players as $player) {
            if (($voice?->on === true && ($player->host || $player->present)) !== ($player->voice !== null)) {
                throw new InvalidArgumentException('A player has a voice standing exactly while the room\'s voice is on, for the host and the present players.');
            }
        }
    }

    /**
     * Whether the server is to play a turn now or soon — the computer to
     * move in a match (ADR 036 decision 9), or in a domino game a seat the
     * server plays for or a flag within `$withinMs` (ADR 038 decision 25):
     * what `RoomStateController` asks before it hands `PlayComputerMove` to
     * `defer()`.
     */
    public function serverToPlay(int $withinMs): bool
    {
        return $this->match?->computerToMove() === true || $this->domino?->serverToPlay($this->server_ms, $withinMs) === true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (($data['v'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException('A room state of another version.');
        }

        /** @var RoomStateArray $data */
        $game = $data['game'] === null ? null : RoomGameData::fromArray($data['game']);

        return new self(
            revision: $data['revision'],
            server_ms: $data['server_ms'],
            room: RoomSummaryData::fromArray($data['room']),
            me: RoomViewerData::fromArray($data['me']),
            players: array_map(RoomPlayerData::fromArray(...), $data['players']),
            game: $game,
            round: $data['round'] === null ? null : RoomRoundData::fromArray($data['round']),
            match: $data['match'] === null ? null : RoomMatchData::fromArray($data['match']),
            ranking: array_map(RoomRankedPlayerData::fromArray(...), $data['ranking']),
            setup: $data['setup'] === null ? null : RoomSetupData::fromArray($data['setup']),
            taunts: $data['taunts'] === null ? null : RoomTauntsData::fromArray($data['taunts']),
            voice: $data['voice'] === null ? null : RoomVoiceData::fromArray($data['voice']),
            domino: $data['domino'] === null ? null : DominoDriver::dominoFromArray(($game ?? throw new InvalidArgumentException('A domino game has its game.'))->mechanic, $data['domino']),
            final: $data['final'] === null ? null : array_map(RoomRankedPlayerData::fromArray(...), $data['final']),
        );
    }

    /**
     * @return RoomStateArray
     */
    public function toArray(): array
    {
        return [
            'v' => self::VERSION,
            'revision' => $this->revision,
            'server_ms' => $this->server_ms,
            'room' => $this->room->toArray(),
            'me' => $this->me->toArray(),
            'players' => array_map(static fn (RoomPlayerData $player): array => $player->toArray(), $this->players),
            'game' => $this->game?->toArray(),
            'round' => $this->round?->toArray(),
            'match' => $this->match?->toArray(),
            'domino' => $this->domino?->toArray(),
            'ranking' => array_map(static fn (RoomRankedPlayerData $row): array => $row->toArray(), $this->ranking),
            'final' => $this->final === null ? null : array_map(static fn (RoomRankedPlayerData $row): array => $row->toArray(), $this->final),
            'setup' => $this->setup?->toArray(),
            'taunts' => $this->taunts?->toArray(),
            'voice' => $this->voice?->toArray(),
        ];
    }
}
