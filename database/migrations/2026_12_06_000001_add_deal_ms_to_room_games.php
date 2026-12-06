<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tiles taken face down (docs/architecture.md §1 "Tables", §12 "Tiles taken
 * face down", ADR 038 decisions 120 and 124), additive and nullable: a
 * domino game's `deal_ms` — the time its seats have to take a hand's
 * tiles, copied at the start, and the fact that its tiles are taken by
 * hand; null for a game dealt by the server, which every domino game
 * started before is and replays as it did. `room_acts` does not change:
 * its `kind` takes `take` and `draw`, its `path` a place or two. No column
 * holds a pile, its layout, its salt or the tile under a place: they are
 * derived from the seed (`DominoPile`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_games', function (Blueprint $table) {
            $table->unsignedInteger('deal_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_games', function (Blueprint $table) {
            $table->dropColumn('deal_ms');
        });
    }
};
