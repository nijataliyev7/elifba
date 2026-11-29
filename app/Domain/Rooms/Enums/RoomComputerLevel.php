<?php

namespace App\Domain\Rooms\Enums;

use Illuminate\Support\Facades\Config;

/**
 * How strong the computer plays a board game (docs/architecture.md §12
 * "The computer's seat", ADR 036 decisions 4–6): «Asan», «Orta», «Çətin»
 * (`rooms.computer.level.*`). It is the computer's own level and never the
 * game's difficulty, which in a board game is its clock (ADR 034 decision
 * 6) and in domino a turn's time (ADR 038 decision 22). What a level means
 * to the search — how far it looks, how many positions it may look at and
 * how far below the best a move it takes may be — is
 * `elifba.rooms.computer.levels`, and in domino the deals it looks at
 * `elifba.rooms.computer.domino` and `.domino_365`, read here alone.
 */
enum RoomComputerLevel: int
{
    case Easy = 1;
    case Medium = 2;
    case Hard = 3;

    /** The plies the search looks ahead at most. */
    public function depth(): int
    {
        return Config::integer("elifba.rooms.computer.levels.{$this->value}.depth");
    }

    /** The positions the search looks at at most. */
    public function nodes(): int
    {
        return Config::integer("elifba.rooms.computer.levels.{$this->value}.nodes");
    }

    /** How far below the best a move may be and still be taken. */
    public function margin(): int
    {
        return Config::integer("elifba.rooms.computer.levels.{$this->value}.margin");
    }

    /**
     * In domino (ADR 038 decision 55, ADR 039 decision 44), the deals of
     * the tiles it has not seen that it plays each of its plays out in —
     * none below «Çətin» (`DominoEngine`) —, under the key the game's rules
     * name (`DominoVariant::computer()`): `domino` for «101», `domino_365`
     * for «Telefon 365».
     */
    public function deals(string $game = 'domino'): int
    {
        return Config::integer("elifba.rooms.computer.{$game}.{$this->value}.deals", 0);
    }
}
