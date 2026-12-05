<?php

namespace App\Http\Controllers\Play;

use App\Domain\Play\Support\PlayingChild;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * «Oyna», the parent area's home (`GET /children/play`, docs/architecture.md
 * §1 "Accounts and roles", §2 "Game setup", ADR 011 as amended 2026-12-05):
 * the games of the child who played last (`PlayingChild`), where «Kim
 * oynayır?» leads to any other child's. A parent without a child is sent to
 * «Uşaqlarım» to add one. It only redirects: a child's games stay at the
 * child's own URL, behind `{child}`'s binding and policy.
 */
final class HomeGamesController extends Controller
{
    public function __invoke(#[CurrentUser] User $parent): RedirectResponse
    {
        $child = PlayingChild::of($parent);

        return $child === null ? to_route('children.index') : to_route('children.games.create', $child);
    }
}
