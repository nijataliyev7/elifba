<?php

namespace App\Domain\Play\Support;

use App\Domain\Family\Models\Child;
use App\Domain\Play\Models\GameSession;
use App\Models\User;

/**
 * The child a parent's games open for (docs/architecture.md §2 "Game
 * setup", ADR 011 as amended 2026-12-05): the child the parent's latest
 * home game was set up for, otherwise the first in the parent's own order;
 * null for a parent without a child. Derived on every read and never
 * stored — no "current child" on the account — and never read from stars.
 */
final class PlayingChild
{
    public static function of(User $parent): ?Child
    {
        $latest = GameSession::query()
            ->where('user_id', $parent->id)
            ->whereNotNull('child_id')
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->value('child_id');

        $child = is_string($latest) ? Child::query()->ownedBy($parent)->whereKey($latest)->first() : null;

        return $child ?? Child::query()->ownedBy($parent)->ordered()->first();
    }
}
