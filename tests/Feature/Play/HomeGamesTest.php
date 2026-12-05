<?php

use App\Domain\Classroom\Models\SchoolClass;
use App\Domain\Content\Support\Avatars;
use App\Domain\Family\Models\Child;
use App\Domain\Play\Support\PlayingChild;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Games;

/*
 * The parent's home is the games (ADR 011 as amended 2026-12-05,
 * docs/architecture.md §2 "Game setup"): «Oyna» (`GET /children/play`) only
 * leads on to the catalog of the child who played last — derived from the
 * parent's home games, never a stored "current child" — and the catalog
 * says «Kim oynayır?» with every child of the parent, a name and an avatar
 * each and never a star.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'UTC'));
    $this->parent = User::factory()->parent()->create();
    $this->actingAs($this->parent);
});

it('leads a parent without a child to «Uşaqlarım», where the first child is added', function (): void {
    expect(PlayingChild::of($this->parent))->toBeNull();

    $this->get(route('children.play'))->assertRedirect(route('children.index'));
});

it('opens the catalog of the first child in the parent\'s order until a game was played', function (): void {
    $second = Child::factory()->for($this->parent, 'parent')->create(['position' => 2]);
    $first = Child::factory()->for($this->parent, 'parent')->create(['position' => 1]);

    expect(PlayingChild::of($this->parent)?->id)->toBe($first->id)
        ->and($second->id)->not->toBe($first->id);

    $this->get(route('children.play'))->assertRedirect(route('children.games.create', $first));
});

it('opens the catalog of the child whose home game was started last', function (): void {
    $first = Child::factory()->for($this->parent, 'parent')->create(['position' => 1]);
    $second = Child::factory()->for($this->parent, 'parent')->create(['position' => 2]);

    Games::start($second, seed: 1);
    $this->get(route('children.play'))->assertRedirect(route('children.games.create', $second));

    $this->travel(5)->minutes();
    Games::start($first, seed: 2);
    $this->get(route('children.play'))->assertRedirect(route('children.games.create', $first));

    // A game is the child's it was set up for, whoever stood at its board.
    $this->travel(5)->minutes();
    Games::start($second, seed: 3);
    expect(PlayingChild::of($this->parent)?->id)->toBe($second->id);
});

it('never follows another account\'s game or a class game', function (): void {
    $both = User::factory()->teacherAndParent()->create();
    $mine = Child::factory()->for($both, 'parent')->create();
    $class = SchoolClass::factory()->for($both, 'teacher')->create();
    $foreign = Child::factory()->for($this->parent, 'parent')->create();

    $this->travel(5)->minutes();
    // Later than anything of `$both`: another parent's home game, and the account's own class game.
    Games::start($foreign);
    Games::start($class);

    expect(PlayingChild::of($both)?->id)->toBe($mine->id);
    $this->actingAs($both)->put(route('area.update'), ['area' => 'parent']);
    $this->get(route('children.play'))->assertRedirect(route('children.games.create', $mine));
});

it('is the parent area\'s home and nobody else\'s', function (): void {
    $this->get(route('start'))->assertRedirect(route('children.play'));

    $teacher = User::factory()->create();
    $this->actingAs($teacher)->get(route('children.play'))->assertRedirect(route('start'));
    $this->actingAs($teacher)->getJson(route('children.play'))->assertForbidden();

    auth()->logout();
    $this->get(route('children.play'))->assertRedirect(route('login'));
});

it('says «Kim oynayır?» on the catalog with every child of the parent, a name and an avatar each', function (): void {
    Config::set('elifba.children.max', 4);
    $second = Child::factory()->for($this->parent, 'parent')->create(['display_name' => 'Əli', 'position' => 2]);
    $first = Child::factory()->for($this->parent, 'parent')->create(['display_name' => 'Aysel', 'position' => 1]);
    Child::factory()->for(User::factory()->parent()->create(), 'parent')->create(['display_name' => 'Tural']);
    // Stars exist, and never reach the row: no order or comparison by them.
    $game = Games::start($second);
    $round = Games::round($game);
    $this->postJson(route('games.sync', $game), ['board_epoch' => 0, 'events' => [Games::hit($round, Games::target($round))]])->assertOk();

    $this->get(route('children.games.create', $second))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('games/setup')
            ->where('child.id', $second->id)
            ->where('family', [
                ['id' => $first->id, 'display_name' => 'Aysel', 'avatar' => $first->avatar],
                ['id' => $second->id, 'display_name' => 'Əli', 'avatar' => $second->avatar],
            ])
            // The avatars and the limit «+» needs to add a child from here.
            ->where('avatars', Avatars::all())
            ->where('limits', ['max' => 4]));
});

it('sends a class\'s setup page no family', function (): void {
    $both = User::factory()->teacherAndParent()->create();
    Child::factory()->for($both, 'parent')->create();
    $class = SchoolClass::factory()->for($both, 'teacher')->create();

    $this->actingAs($both)->put(route('area.update'), ['area' => 'teacher']);
    $this->get(route('classes.games.create', $class))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('games/setup')
            ->missing('family')
            ->missing('avatars')
            ->missing('limits'));
});
