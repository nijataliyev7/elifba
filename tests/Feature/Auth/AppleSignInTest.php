<?php

use App\Domain\Rooms\Support\RoomJoinLink;
use App\Enums\Role;
use App\Models\User;
use App\Support\AppleProvider;
use App\Support\AppleSignIn;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Auth\SessionGuard;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\Support\FakeApple;
use Tests\Support\Rooms;
use Tests\TestCase;

/*
 * Sign in with Apple (docs/architecture.md §7 "Apple sign-in", ADR 040).
 * Apple itself is FakeApple: Socialite's state check and the provider's
 * checks of the `id_token` run, and nothing leaves the machine. Apple's
 * answer arrives as Apple's page posts it — without the session — and the
 * GET it hops to carries the session.
 */

const APPLE_SUB = '001234.0a1b2c3d4e5f60718293a4b5c6d7e8f9.1234';

beforeEach(function (): void {
    $this->apple = FakeApple::install();
});

/**
 * Starts a round trip at $start, has Apple post its answer — a code and the
 * state the redirect sent, plus $answer (`error`, `state`, `user`) — and
 * follows the hop to the GET.
 *
 * @param  array<string, string>  $answer
 * @param  array<string, int>  $query  the start link's query (`remember`, ADR 017)
 */
function throughApple(TestCase $test, string $start = 'apple.redirect', array $answer = [], array $query = []): TestResponse
{
    $location = (string) $test->get(route($start, $query))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $hop = $test->post(route('apple.answer'), ['code' => 'c.test-code', 'state' => $query['state'], ...$answer])
        ->assertStatus(303);

    return $test->get((string) $hop->headers->get('Location'));
}

/** Apple's `user` field on the first authorisation. */
function appleUser(string $first = 'Aygün', string $last = 'Məmmədova', string $email = 'aygun@icloud.com'): string
{
    return (string) json_encode(['name' => ['firstName' => $first, 'lastName' => $last], 'email' => $email]);
}

it('sends the person to Apple asking for the name and the address, with the answer posted, and the state', function (): void {
    $location = (string) $this->get(route('apple.redirect'))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect(strtok($location, '?'))->toBe('https://appleid.apple.com/auth/authorize')
        ->and($location)->toContain('scope=name%20email')
        ->and($query)->toMatchArray([
            'client_id' => FakeApple::CLIENT_ID,
            'redirect_uri' => url('/auth/apple/callback'),
            'scope' => 'name email',
            'response_type' => 'code',
            'response_mode' => 'form_post',
        ])
        ->and($query)->not->toHaveKey('code_challenge')
        ->and($query['state'])->toHaveLength(40)
        ->and(session('state'))->toBe($query['state'])
        ->and(session(AppleSignIn::INTENT))->toBe(['for' => 'login', 'remember' => false]);
});

it('keeps the page\'s «Məni xatırla» box in the intent', function (array $query, bool $remember): void {
    $this->get(route('apple.redirect', $query))->assertRedirect();

    expect(session(AppleSignIn::INTENT))->toBe(['for' => 'login', 'remember' => $remember]);
})->with([
    'ticked' => [['remember' => 1], true],
    'unticked' => [['remember' => 0], false],
    'no parameter' => [[], false],
]);

it('takes Apple\'s posted answer without a session, a cookie or a CSRF token, and hops to the GET with a key alone', function (): void {
    $route = Route::getRoutes()->getByName('apple.answer');
    expect($route?->methods())->toContain('POST')
        ->and($route?->excludedMiddleware())->toContain('web');

    $response = $this->post(route('apple.answer'), [
        'code' => 'c.test-code',
        'state' => 'some-state',
        'user' => appleUser(),
        'other' => 'ignored',
    ]);

    $response->assertStatus(303);
    expect($response->headers->getCookies())->toBe([]);

    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect(strtok($location, '?'))->toBe(route('apple.callback'))
        ->and(array_keys($query))->toBe(['answer'])
        ->and($query['answer'])->toMatch('/^[A-Za-z0-9]{40}$/')
        ->and($location)->not->toContain('c.test-code')->not->toContain('aygun')->not->toContain('some-state');

    // Kept encrypted, and given once, without the field it was not asked for.
    $kept = Cache::get('apple.answer.'.$query['answer']);
    expect($kept)->toBeString()->not->toContain('aygun')->not->toContain('c.test-code')
        ->and(AppleSignIn::pullAnswer($query['answer']))->toBe(['code' => 'c.test-code', 'state' => 'some-state', 'user' => appleUser()])
        ->and(AppleSignIn::pullAnswer($query['answer']))->toBeNull();
});

it('makes the client secret per token request from the operator\'s key, for five minutes', function (): void {
    User::factory()->create(['apple_id' => APPLE_SUB]);

    throughApple($this)->assertRedirect(route('start', absolute: false));

    $fields = $this->apple->tokenRequest();
    expect($fields)->toMatchArray([
        'grant_type' => 'authorization_code',
        'client_id' => FakeApple::CLIENT_ID,
        'code' => 'c.test-code',
        'redirect_uri' => url('/auth/apple/callback'),
    ]);

    $secret = (string) $fields['client_secret'];
    // php-jwt fills the headers only into an object it is given.
    $headers = new stdClass;
    $claims = (array) JWT::decode($secret, new Key(FakeApple::operatorPublicPem(), 'ES256'), $headers);
    expect($headers->kid ?? null)->toBe(FakeApple::KEY_ID)
        ->and($claims)->toMatchArray([
            'iss' => FakeApple::TEAM_ID,
            'sub' => FakeApple::CLIENT_ID,
            'aud' => 'https://appleid.apple.com',
        ])
        ->and($claims['exp'] - $claims['iat'])->toBe(AppleProvider::SECRET_SECONDS);
});

it('takes the operator\'s key whole or as its body on one line', function (): void {
    $pem = FakeApple::operatorPem();
    $body = (string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);

    foreach ([$pem, $body, str_replace("\n", '\n', $pem)] as $written) {
        expect(openssl_pkey_get_private(AppleProvider::pem($written)))->not->toBeFalse();
    }
});

it('signs in the account linked to the Apple ID, remembered only when the box was ticked', function (int $remember): void {
    $this->freezeTime();
    $account = User::factory()->create(['apple_id' => APPLE_SUB, 'email' => 'changed@example.com']);
    $guard = Auth::guard('web');
    assert($guard instanceof SessionGuard);

    $response = throughApple($this, query: ['remember' => $remember])
        ->assertRedirect(route('start', absolute: false));

    if ($remember === 1) {
        expect($response->getCookie($guard->getRecallerName(), decrypt: false)?->getExpiresTime())
            ->toEqualWithDelta(now()->addDays(30)->getTimestamp(), 60);
    } else {
        $response->assertCookieMissing($guard->getRecallerName());
    }

    $this->assertAuthenticatedAs($account);
})->with(['remember=1' => 1, 'remember=0' => 0]);

it('asks a new person for the name and the privacy-note agreement, with the name Apple sent the first time', function (): void {
    Notification::fake();

    throughApple($this, answer: ['user' => appleUser()])->assertRedirect(route('apple.register'));

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);

    $this->get(route('apple.register'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/complete-sign-up')
            ->where('provider', 'apple')
            ->where('email', 'aygun@icloud.com')
            ->where('name', 'Aygün Məmmədova')
            ->where('player', false)
            ->where('relay', false));

    $this->post(route('apple.register.store'), ['name' => 'Aygün Məmmədova'])
        ->assertSessionHasErrors(['terms' => __('auth.register.terms_required')]);
    expect(User::query()->count())->toBe(0);

    $this->post(route('apple.register.store'), ['name' => 'Aygün müəllimə', 'terms' => '1'])
        ->assertRedirect(route('start', absolute: false));

    $account = User::query()->sole();
    $this->assertAuthenticatedAs($account);
    expect($account->name)->toBe('Aygün müəllimə')
        ->and($account->email)->toBe('aygun@icloud.com')
        ->and($account->apple_id)->toBe(APPLE_SUB)
        ->and($account->google_id)->toBeNull()
        ->and($account->password)->toBeNull()
        ->and($account->email_verified_at)->not->toBeNull()
        ->and($account->terms_accepted_at)->not->toBeNull()
        ->and($account->roleList())->toBe([])
        ->and(session(AppleSignIn::PENDING))->toBeNull();
    Notification::assertNothingSent();

    // The next time Apple sends no name, and signs her straight in.
    Auth::logout();
    throughApple($this)->assertRedirect(route('start', absolute: false));
    $this->assertAuthenticatedAs($account);
});

it('asks for the name when Apple sends none, as after the first authorisation', function (): void {
    throughApple($this)->assertRedirect(route('apple.register'));

    $this->get(route('apple.register'))
        ->assertInertia(fn (Assert $page) => $page->where('name', ''));

    $this->post(route('apple.register.store'), ['name' => '', 'terms' => '1'])
        ->assertSessionHasErrors('name');
    expect(User::query()->count())->toBe(0);
});

it('makes a «Hide My Email» relay address an account of its own, and the page says so', function (): void {
    $own = User::factory()->create(['email' => 'aygun@icloud.com']);
    $this->apple->answers(['email' => 'x7k2m9q4ab@privaterelay.appleid.com', 'is_private_email' => true]);

    throughApple($this)->assertRedirect(route('apple.register'));
    $this->get(route('apple.register'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('email', 'x7k2m9q4ab@privaterelay.appleid.com')
            ->where('relay', true));

    $this->post(route('apple.register.store'), ['name' => 'Aygün', 'terms' => '1'])->assertRedirect();

    expect(User::query()->count())->toBe(2)
        ->and($own->refresh()->apple_id)->toBeNull()
        ->and(User::query()->where('apple_id', APPLE_SUB)->sole()->email)->toBe('x7k2m9q4ab@privaterelay.appleid.com');
});

it('links an account whose address is confirmed, case-insensitively, and keeps the password', function (string $address): void {
    $account = User::factory()->create(['email' => $address]);
    $this->apple->answers(['email' => strtolower($address)]);

    throughApple($this)->assertRedirect(route('start', absolute: false));

    $this->assertAuthenticatedAs($account);
    $account->refresh();
    expect($account->apple_id)->toBe(APPLE_SUB)
        ->and(Hash::check('password', (string) $account->password))->toBeTrue();
})->with(['icloud.com' => 'Aygun@iCloud.com', 'me.com' => 'aygun@me.com', 'mac.com' => 'aygun@mac.com']);

it('trusts only addresses Apple holds: refuses an Apple ID on another mail', function (): void {
    $account = User::factory()->create(['email' => 'aygun@gmail.com']);
    $this->apple->answers(['email' => 'aygun@gmail.com']);

    throughApple($this)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.not_authoritative')]);

    $this->assertGuest();
    expect($account->refresh()->apple_id)->toBeNull()
        ->and(session(AppleSignIn::PENDING))->toBeNull();
});

it('reads Apple\'s verified flag as a boolean or the string "true", and refuses anything else', function (mixed $verified, bool $in): void {
    $this->apple->answers(['email_verified' => $verified]);

    $response = throughApple($this);

    if ($in) {
        $response->assertRedirect(route('apple.register'));
    } else {
        $response->assertRedirect(route('login'))->assertSessionHasErrors(['apple' => __('auth.apple.unverified')]);
    }
})->with([
    'true' => [true, true],
    '"true"' => ['true', true],
    'false' => [false, false],
    '"false"' => ['false', false],
    'missing' => [null, false],
]);

it('refuses an id_token that does not check, and logs only its class', function (string $case): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message.' '.json_encode($message->context);
    });
    User::factory()->create(['apple_id' => APPLE_SUB]);

    match ($case) {
        'forged' => $this->apple->forged = true,
        'another audience' => $this->apple->answers(['aud' => 'io.someone-else']),
        'another issuer' => $this->apple->answers(['iss' => 'https://appleid.example.com']),
        'expired' => $this->apple->answers(['iat' => time() - 3600, 'exp' => time() - 600]),
        'no id_token' => $this->apple->withoutIdToken = true,
        'a refused code' => $this->apple->rejectsCode = true,
        'Apple down' => $this->apple->down = true,
    };

    throughApple($this)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.failed')]);

    $this->assertGuest();
    expect(implode("\n", $logged))->toContain('Apple sign-in failed')
        ->not->toContain('aygun')->not->toContain('c.test-code')->not->toContain(APPLE_SUB);
})->with(['forged', 'another audience', 'another issuer', 'expired', 'no id_token', 'a refused code', 'Apple down']);

it('says the person cancelled when Apple answers with an error, and forgets the state', function (): void {
    throughApple($this, answer: ['error' => 'user_cancelled_authorize'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.cancelled')]);

    expect(session('state'))->toBeNull();
    $this->assertGuest();
});

it('refuses an answer whose state is not this session\'s', function (): void {
    User::factory()->create(['apple_id' => APPLE_SUB]);

    throughApple($this, answer: ['state' => str_repeat('x', 40)])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.failed')]);

    $this->assertGuest();
    expect($this->apple->requests)->toBe([]);
});

it('reads only the kept answer: no answer, a used one or a code in the address finishes nothing', function (): void {
    User::factory()->create(['apple_id' => APPLE_SUB]);

    $location = (string) $this->get(route('apple.redirect'))->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    // The code and the state typed into the address, as Apple never sends them.
    $this->get(route('apple.callback', ['code' => 'c.test-code', 'state' => $query['state']]))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.failed')]);
    expect($this->apple->requests)->toBe([]);

    // An answer used twice: the second GET finds nothing.
    $location = (string) $this->get(route('apple.redirect'))->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $hop = (string) $this->post(route('apple.answer'), ['code' => 'c.test-code', 'state' => $query['state']])->headers->get('Location');
    $this->get($hop)->assertRedirect(route('start', absolute: false));
    Auth::logout();
    $this->get($hop)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.failed')]);
    $this->assertGuest();
});

it('sends an account with two-factor authentication to the challenge, never straight in', function (): void {
    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    $account = User::factory()->withTwoFactor()->create(['apple_id' => APPLE_SUB]);

    throughApple($this, query: ['remember' => 1])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', $account->id)
        ->assertSessionHas('login.remember', true);

    $this->assertGuest();
});

it('refuses an address whose account is linked to another Apple ID', function (): void {
    $account = User::factory()->create(['email' => 'aygun@icloud.com', 'apple_id' => 'another-apple-id']);

    throughApple($this)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.other_account')]);

    expect($account->refresh()->apple_id)->toBe('another-apple-id');
});

it('lets one account hold both Google and Apple', function (): void {
    $account = User::factory()->create(['email' => 'aygun@icloud.com', 'google_id' => 'a-google-sub']);

    throughApple($this)->assertRedirect(route('start', absolute: false));

    $account->refresh();
    expect($account->google_id)->toBe('a-google-sub')
        ->and($account->apple_id)->toBe(APPLE_SUB);
});

it('fails a bad key in the configuration as a failed sign-in, not an error page', function (): void {
    User::factory()->create(['apple_id' => APPLE_SUB]);
    config(['services.apple.private_key' => 'not-a-key']);

    throughApple($this)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.failed')]);
});

it('confirms an account without a password with its Apple ID, and only with that one', function (): void {
    $account = User::factory()->create(['apple_id' => APPLE_SUB, 'password' => null]);
    $this->actingAs($account);

    $this->get(route('password.confirm'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('hasPassword', false)
            ->where('canConfirmWithGoogle', false)
            ->where('canConfirmWithApple', true));

    $this->apple->answers(['sub' => 'someone-elses-apple-id']);
    throughApple($this, 'apple.confirm')
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.wrong_account')]);
    expect(session('auth.password_confirmed_at'))->toBeNull();

    $this->apple->answers(['sub' => APPLE_SUB]);
    throughApple($this, 'apple.confirm')->assertRedirect(route('profile.edit'));
    expect(session('auth.password_confirmed_at'))->not->toBeNull();

    // Now the account can be deleted without a password.
    $this->delete(route('profile.destroy'))->assertRedirect();
    expect(User::query()->find($account->id))->toBeNull();
});

it('keeps the password the proof for an account that has one', function (): void {
    $account = User::factory()->create(['apple_id' => APPLE_SUB]);

    $this->actingAs($account)->get(route('apple.confirm'))->assertRedirect(route('password.confirm'));
    expect(session(AppleSignIn::INTENT))->toBeNull();

    $unlinked = User::factory()->create();
    $this->actingAs($unlinked)->get(route('apple.confirm'))
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.not_linked')]);
});

it('asks an account without a password to confirm with Apple before deleting it or setting a password', function (): void {
    $account = User::factory()->create(['apple_id' => APPLE_SUB, 'password' => null]);

    $this->actingAs($account)->delete(route('profile.destroy'))
        ->assertSessionHasErrors(['password' => __('auth.apple.confirm_first')]);
    $this->put(route('user-password.update'), ['password' => 'a-new-password-1', 'password_confirmation' => 'a-new-password-1'])
        ->assertSessionHasErrors(['password' => __('auth.apple.confirm_first')]);

    expect(User::query()->find($account->id))->not->toBeNull();
});

it('unlinks Apple and Google when the address changes, and asks an Apple-only account to set a password first', function (): void {
    $linked = User::factory()->create(['apple_id' => APPLE_SUB, 'google_id' => 'a-google-sub']);

    $this->actingAs($linked)->patch(route('profile.update'), ['name' => $linked->name, 'email' => 'new@school.az'])
        ->assertSessionHasNoErrors();
    $linked->refresh();
    expect($linked->apple_id)->toBeNull()
        ->and($linked->google_id)->toBeNull()
        ->and($linked->email_changed_at)->not->toBeNull();

    $passwordless = User::factory()->create(['apple_id' => 'another-apple-id', 'password' => null]);
    $this->actingAs($passwordless)->patch(route('profile.update'), ['name' => $passwordless->name, 'email' => 'new2@school.az'])
        ->assertSessionHasErrors(['email' => __('settings.profile.set_password_first_apple')]);
    expect($passwordless->refresh()->apple_id)->toBe('another-apple-id');
});

it('forgets the pending profile when the person cancels, and sends an expired one back to the login', function (): void {
    throughApple($this)->assertRedirect(route('apple.register'));
    $this->delete(route('apple.register.destroy'))->assertRedirect(route('login'));
    expect(session(AppleSignIn::PENDING))->toBeNull();

    $this->get(route('apple.register'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['apple' => __('auth.apple.expired')]);
});

it('offers the player\'s sentence on the completion page while a room\'s link waits, and goes into the game', function (): void {
    Notification::fake();
    Rooms::on();
    $room = Rooms::open();
    $link = route('rooms.join', ['code' => (string) $room->code, 't' => RoomJoinLink::tag($room)]);
    $this->get($link, ['Sec-Fetch-Site' => 'none', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'])
        ->assertRedirect(route('rooms.invited'));

    $this->get(route('rooms.invited'))->assertInertia(fn (Assert $page) => $page->where('appleSignIn', true));

    throughApple($this, answer: ['user' => appleUser()])->assertRedirect(route('apple.register'));
    $this->get(route('apple.register'))->assertInertia(fn (Assert $page) => $page->where('player', true)->missing('room'));

    $this->post(route('apple.register.store'), ['name' => 'Aygün', 'terms' => '1'])
        ->assertSessionHasErrors('agreement');
    $this->post(route('apple.register.store'), ['name' => 'Aygün', 'terms' => '1', 'agreement' => '1'])
        ->assertRedirect($link);

    $player = User::query()->where('apple_id', APPLE_SUB)->sole();
    expect($player->roleList())->toBe([Role::Player])
        ->and($player->player_agreed_at)->not->toBeNull();

    // Apple vouched for the address: the link joins at once.
    $this->get($link)->assertRedirect(route('rooms.show', $room));
    Notification::assertNothingSent();
});

it('is not there unless configured: every route 404s and no page offers the button', function (): void {
    config(['services.apple.key_id' => null]);

    $this->get(route('apple.redirect'))->assertNotFound();
    $this->post(route('apple.answer'))->assertNotFound();
    $this->get(route('apple.callback'))->assertNotFound();
    $this->get(route('apple.register'))->assertNotFound();

    foreach (['login', 'register', 'privacy'] as $page) {
        $this->get(route($page))->assertInertia(fn (Assert $inertia) => $inertia->where('appleSignIn', false));
    }
});

it('offers the button on the login, the registration and the notice when configured', function (): void {
    foreach (['login', 'register', 'privacy'] as $page) {
        $this->get(route($page))->assertInertia(fn (Assert $inertia) => $inertia->where('appleSignIn', true));
    }
});

it('throttles every Apple route by address, as Google\'s', function (): void {
    foreach (['apple.redirect', 'apple.answer', 'apple.callback', 'apple.register', 'apple.confirm'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('throttle:apple');
    }
});
