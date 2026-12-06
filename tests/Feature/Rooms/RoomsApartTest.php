<?php

use App\Domain\Classroom\Models\SchoolClass;
use App\Domain\Classroom\Models\Student;
use App\Domain\Content\Support\ContentRepository;
use App\Domain\Content\Support\TauntVoices;
use App\Domain\Family\Models\Child;
use App\Domain\Rooms\Enums\RoomPhase;
use App\Domain\Rooms\Models\RoomAnswer;
use App\Domain\Rooms\Models\RoomGame;
use App\Domain\Rooms\Support\Domino\DominoPlaces;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeVoiceServer;
use Tests\Support\Games;
use Tests\Support\GuestBoards;
use Tests\Support\Rooms;

/*
 * Rooms stay apart from the children's side (docs/architecture.md §12 "The
 * area and the switch", "Guard tests", ADR 019 decision 5, ADR 023 decision
 * 1), with the switch on: no class, child, ranking, words, setup, board,
 * remote, pult or guest board page hears of a room; no room route takes a
 * class, a student, a child, a game or a word; and the domains keep their
 * order — `Rooms` last, using only `Language`, `Content` and `DenseRank`,
 * and used by none; and a whole room game writes nothing of a class or a
 * child's game.
 */

const DOMAIN_ORDER = ['Language', 'Content', 'Classroom', 'Family', 'Play', 'Rankings', 'Rooms'];

/**
 * What `Rooms` may name of the app besides itself.
 */
const ROOMS_MAY_USE = [
    'App\\Domain\\Language\\',
    'App\\Domain\\Content\\',
    'App\\Domain\\Rankings\\Support\\DenseRank',
    'App\\Models\\User',
    'App\\Enums\\Role',
];

/**
 * Every `App\…` class a PHP file names, in code or in a docblock.
 *
 * @return list<string>
 */
function appNamesIn(string $path): array
{
    preg_match_all('/\\\\?(App\\\\[A-Za-z0-9_\\\\]+)/', (string) file_get_contents($path), $matches);

    return array_values(array_unique($matches[1]));
}

/**
 * @return list<string>
 */
function phpFilesUnder(string $directory): array
{
    return array_values(array_map(
        static fn ($file): string => $file->getPathname(),
        array_filter(File::allFiles($directory), static fn ($file): bool => $file->getExtension() === 'php'),
    ));
}

it('sends nothing about rooms to a class, child, ranking, words, setup, board, remote, pult or guest board page', function (): void {
    Rooms::on();
    $this->travelTo('2026-11-24 10:00:00');
    $account = User::factory()->teacherAndParent()->create(['player_agreed_at' => now()]);
    $class = SchoolClass::factory()->for($account, 'teacher')->create();
    $student = Student::factory()->for($class)->create(['display_name' => 'Aysel']);
    $child = Child::factory()->for($account, 'parent')->create(['display_name' => 'Firuzə']);
    $game = Games::start($class, seed: 1);
    $home = Games::start($child, seed: 2);
    $board = GuestBoards::showing($game);
    $room = Rooms::open($account);
    $member = Rooms::join($room, User::factory()->player()->create(['name' => 'Aygün Məmmədova']));
    $secrets = [$room->id, $member->id, (string) $room->code, 'Aygün', '/rooms', '/otaq', 'room.changed', 'private-room'];
    $silent = static function (string $wire, string $where) use ($secrets): void {
        foreach ($secrets as $secret) {
            expect($wire)->not->toContain($secret, $where);
        }
    };

    $this->actingAs($account);

    foreach ([
        route('classes.index'),
        route('classes.show', $class),
        route('classes.rankings', $class),
        route('classes.podium', $class),
        route('words.index'),
        route('classes.games.create', $class),
        route('children.index'),
        route('children.show', $child),
        route('children.games.create', $child),
        route('games.board', $game),
        route('games.remote', $game),
        route('games.board', $home),
        route('pult', ['list' => 1]),
        route('play-settings.edit'),
        route('guest-boards.game.edit', $board['board']),
    ] as $url) {
        $this->get($url)
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($url, $silent): void {
                $props = $page->toArray()['props'];
                // The interface's translations name every page; the role list
                // names «player» for the user menu's switch, and nothing else does.
                unset($props['translations'], $props['auth']['roles']);

                $silent((string) json_encode($props, JSON_UNESCAPED_UNICODE), $url);
            });
    }

    // The board's own requests, by the session and by the guest board's bearer.
    $silent((string) $this->getJson(route('games.state', $game))->assertOk()->getContent(), 'games.state');
    $this->app['auth']->guard('web')->forgetUser();
    $bearer = GuestBoards::bearer($board['token']);
    $silent((string) $this->getJson(route('games.state', $game), $bearer)->assertOk()->getContent(), 'games.state (bearer)');
    $silent((string) $this->getJson(route('guest-boards.show', $board['board']), $bearer)->assertOk()->getContent(), 'guest-boards.show');
    $this->get(route('lovhe'))->assertOk()->assertInertia(function (Assert $page) use ($silent): void {
        $props = $page->toArray()['props'];
        unset($props['translations']);
        $silent((string) json_encode($props, JSON_UNESCAPED_UNICODE), 'lovhe');
    });

    expect($student->refresh()->display_name)->toBe('Aysel');
});

// Live voice (C3, ADR 031 decision 33): a class game, a home game, a board,
// a student and a child never get voice, and nothing of a room's voice
// reaches their pages — with the voice switch on, a room talking and the
// account's own agreement stamped.
it('sends nothing about voice to a class, child, ranking, words, setup, board, remote, pult or guest board page', function (): void {
    $voice = Rooms::voiceOn();
    $this->travelTo('2026-11-24 10:00:00');
    $account = User::factory()->teacherAndParent()->create(['player_agreed_at' => now(), 'voice_agreed_at' => now()]);
    $class = SchoolClass::factory()->for($account, 'teacher')->create();
    $student = Student::factory()->for($class)->create(['display_name' => 'Aysel']);
    $child = Child::factory()->for($account, 'parent')->create(['display_name' => 'Firuzə']);
    $game = Games::start($class, seed: 1);
    $home = Games::start($child, seed: 2);
    $board = GuestBoards::showing($game);
    $room = Rooms::open($account);
    $member = Rooms::join($room, User::factory()->player()->create(['name' => 'Aygün Məmmədova']));
    $this->actingAs($account)->putJson(route('rooms.voice.update', $room), ['on' => true])->assertNoContent();
    $this->actingAs($account)->putJson(route('rooms.members.voice.update', ['room' => $room, 'member' => $member]), ['standing' => 'muted'])->assertNoContent();
    $this->actingAs($account)->postJson(route('rooms.voice.tickets.store', $room))->assertOk();
    $calls = count($voice->sent);
    $secrets = [
        $room->id, $member->id, $room->refresh()->voiceRoom(), 'Aygün',
        'voice_at', 'voice_epoch', 'voice_agreed_at', 'voice_admitted_at', 'voice_muted_at',
        'voice/tickets', '"agreed"', 'canPublish', 'livekit', 'Canlı səs',
        FakeVoiceServer::URL, FakeVoiceServer::API_URL, FakeVoiceServer::KEY, FakeVoiceServer::SECRET,
    ];
    $silent = static function (string $wire, string $where) use ($secrets): void {
        foreach ($secrets as $secret) {
            expect($wire)->not->toContain($secret, $where);
        }
    };

    $this->actingAs($account);

    foreach ([
        route('classes.index'),
        route('classes.show', $class),
        route('classes.rankings', $class),
        route('classes.podium', $class),
        route('words.index'),
        route('classes.games.create', $class),
        route('children.index'),
        route('children.show', $child),
        route('children.games.create', $child),
        route('games.board', $game),
        route('games.remote', $game),
        route('games.board', $home),
        route('pult', ['list' => 1]),
        route('play-settings.edit'),
        route('guest-boards.game.edit', $board['board']),
    ] as $url) {
        $this->get($url)
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($url, $silent): void {
                $props = $page->toArray()['props'];
                unset($props['translations']);

                $silent((string) json_encode($props, JSON_UNESCAPED_UNICODE), $url);
            });
    }

    $silent((string) $this->getJson(route('games.state', $game))->assertOk()->getContent(), 'games.state');
    $this->app['auth']->guard('web')->forgetUser();
    $bearer = GuestBoards::bearer($board['token']);
    $silent((string) $this->getJson(route('games.state', $game), $bearer)->assertOk()->getContent(), 'games.state (bearer)');
    $silent((string) $this->getJson(route('guest-boards.show', $board['board']), $bearer)->assertOk()->getContent(), 'guest-boards.show');
    // A guest board's bearer gets no ticket either: it is a visitor to every room route.
    $this->postJson(route('rooms.voice.tickets.store', $room), ['agree' => true], $bearer)->assertUnauthorized();

    expect($voice->sent)->toHaveCount($calls)
        ->and($student->refresh()->display_name)->toBe('Aysel');
});

it('leaves the game tables untouched by a whole room game', function (): void {
    Rooms::on();
    $this->travelTo('2026-11-24 10:00:00');
    $account = User::factory()->teacherAndParent()->create(['player_agreed_at' => now()]);
    $class = SchoolClass::factory()->for($account, 'teacher')->create();
    Student::factory()->for($class)->create(['display_name' => 'Aysel']);
    $child = Child::factory()->for($account, 'parent')->create(['display_name' => 'Firuzə']);
    Games::start($class, seed: 1);
    Games::start($child, seed: 2);
    GuestBoards::showing(Games::start($class, seed: 3));
    $tables = ['game_sessions', 'game_rounds', 'game_answers', 'guest_boards', 'school_classes', 'students', 'children', 'setup_choices'];
    $children = static fn (): array => array_combine($tables, array_map(
        static fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        $tables,
    ));
    $before = $children();

    // The account hosts a room and plays a whole game in it over HTTP with a friend.
    $room = Rooms::open($account);
    $friend = User::factory()->player()->create();
    Rooms::join($room, $friend);
    $this->actingAs($account)->putJson(route('rooms.setup.update', $room), ['mechanic' => 'recall_order', 'difficulty' => 2, 'rounds' => 5])->assertNoContent();
    $this->actingAs($account)->postJson(route('rooms.games.store', $room))->assertNoContent();
    $game = RoomGame::query()->sole();

    foreach (range(0, 4) as $index) {
        $round = Rooms::round($game, $index);
        $this->travelTo(Rooms::at($game, RoomPhase::Answer, $index));
        $this->actingAs($account)->getJson(route('rooms.state', $room))->assertJsonPath('round.phase', 'answer');
        $this->actingAs($friend)->getJson(route('rooms.state', $room))->assertJsonPath('round.phase', 'answer');
        $this->actingAs($account)->postJson(route('rooms.answers.store', $room), Rooms::answer($round, Rooms::right($round)))->assertJsonPath('status', 'accepted');
        $this->actingAs($friend)->postJson(route('rooms.answers.store', $room), Rooms::answer($round, Rooms::wrong($round)))->assertJsonPath('status', 'accepted');
        $this->actingAs($friend)->getJson(route('rooms.state', $room))->assertJsonPath('round.phase', 'reveal');
    }

    $this->travelTo(Rooms::at($game, RoomPhase::Over));
    $this->actingAs($account)->getJson(route('rooms.state', $room))->assertJsonPath('game.phase', 'over');
    $this->post(route('rooms.close', $room))->assertRedirect();

    expect(RoomAnswer::query()->count())->toBe(10)
        ->and($children())->toBe($before);
});

it('takes no class, student, child, game or word in any room route', function (): void {
    $children = ['class', 'student', 'child', 'game', 'word', 'player', 'board'];
    $rooms = Rooms::routes();

    expect($rooms)->not->toBeEmpty();

    foreach ($rooms as $key => $route) {
        expect(array_intersect($route->parameterNames(), $children))->toBe([], $key)
            ->and($route->uri())->toMatch('#^(rooms|oyun|otaq)(/|$)#', $key);
    }

    // …and no other route takes a room or one of its players.
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (array_intersect($route->parameterNames(), ['room', 'member']) !== []) {
            expect(in_array('rooms.enabled', $route->gatherMiddleware(), true))->toBeTrue($route->uri())
                ->and($route->gatherMiddleware())->toContain(Role::middleware(Role::Player));
        }
    }
});

it('keeps the domains apart', function (): void {
    $wrong = [];

    foreach (DOMAIN_ORDER as $position => $domain) {
        $later = array_slice(DOMAIN_ORDER, $position + 1);

        foreach (phpFilesUnder(app_path('Domain/'.$domain)) as $path) {
            $file = str_replace(base_path().'/', '', $path);

            foreach (appNamesIn($path) as $name) {
                if (! str_starts_with($name, 'App\\Domain\\')) {
                    // Rooms names nothing of the app outside its list.
                    if ($domain === 'Rooms' && ! array_any(ROOMS_MAY_USE, static fn (string $allowed): bool => str_starts_with($name, $allowed))) {
                        $wrong[$file][] = $name;
                    }

                    continue;
                }

                $used = explode('\\', $name)[2] ?? '';

                // A domain uses the ones before it, never the ones after.
                if (in_array($used, $later, true)) {
                    $wrong[$file][] = $name;
                }

                // Rooms, stricter: Language, Content and DenseRank only.
                if ($domain === 'Rooms' && $used !== 'Rooms' && ! array_any(ROOMS_MAY_USE, static fn (string $allowed): bool => str_starts_with($name, $allowed))) {
                    $wrong[$file][] = $name;
                }
            }
        }
    }

    // Nothing of the app uses Rooms but its own wiring: its controllers.
    foreach (phpFilesUnder(app_path()) as $path) {
        $file = str_replace(base_path().'/', '', $path);

        if (str_starts_with($file, 'app/Domain/Rooms/') || str_starts_with($file, 'app/Http/Controllers/Rooms/')) {
            continue;
        }

        foreach (appNamesIn($path) as $name) {
            if (str_starts_with($name, 'App\\Domain\\Rooms') || str_starts_with($name, 'App\\Http\\Controllers\\Rooms')) {
                $wrong[$file][] = $name;
            }
        }
    }

    expect($wrong)->toBe([], 'docs/architecture.md §1: Language → Content → Classroom → Family → Play → Rankings → Rooms; Rooms uses only Language, Content and DenseRank.')
        ->and(File::isDirectory(app_path('Domain/Rooms')))->toBeTrue();
});

/**
 * How the server compares a mechanic with a board or a domino game's, or
 * looks at which driver it got (ADR 034 decision 3, ADR 038 decision 2): the
 * case beside `==`, `===`, `!=`, `!==`, a match arm's `=>` or `,`, or in a
 * list `in_array()` reads, by its short name or in full
 * (`\App\…\RoomMechanic::Domino365`); its value compared quoted
 * (`->value === 'draughts'`); `instanceof` a driver; a driver's `::class`.
 */
const SERVER_KIND_COMPARE = '/[=!]==?\s*(?:\\\\?(?:\w+\\\\)*)?RoomMechanic::(Draughts|Domino101|Domino365)\b|RoomMechanic::(Draughts|Domino101|Domino365)\s*([=!]==?|=>|,\s*(?:\\\\?(?:\w+\\\\)*)?RoomMechanic::\w+\s*=>)|\bin_array\([^;]*RoomMechanic::(Draughts|Domino101|Domino365)\b|->value\s*[=!]==?\s*[\'"](draughts|domino_101|domino_365)[\'"]|instanceof\s+(?:\\\\?(?:\w+\\\\)*)?(RaceDriver|BoardDriver|DominoDriver)\b|\b(RaceDriver|BoardDriver|DominoDriver)::class/';

/**
 * A domino game's mechanic named on the server however it is asked — its
 * case, by any operator, in a list or in full, or its value in either quote
 * (`->value === 'domino_365'`, `RoomMechanic::from('domino_101')`) — and
 * either game's rules by their class (not after `::`, the case).
 */
const SERVER_DOMINO_MECHANIC = '/\bRoomMechanic::Domino(101|365)\b|[\'"]domino_(101|365)[\'"]/';

it('asks for a game\'s kind in one place on the server', function (): void {
    // ADR 034 decision 3: the kind is read by `RoomGameDriver::of()` and by the
    // data classes that hold a shape by kind; nothing else in Rooms asks for it,
    // compares a mechanic with a board or domino game's or looks at which driver
    // it got (ADR 038 decision 2: three drivers) — but the domino driver, which
    // gives each domino mechanic its rules and its shape (ADR 039 decision 46).
    $readers = [];
    $compares = [];

    foreach ([...phpFilesUnder(app_path('Domain/Rooms')), ...phpFilesUnder(app_path('Http/Controllers/Rooms'))] as $path) {
        $file = str_replace(base_path().'/', '', $path);
        $code = (string) file_get_contents($path);

        // The game's kind, by its enum or a mechanic's `kind()` (an item's kind is another thing).
        if (preg_match('/\bRoomGameKind\b|mechanic\??->kind\(\)/i', $code) === 1) {
            $readers[] = $file;
        }

        if ($file !== 'app/Domain/Rooms/Support/Drivers/DominoDriver.php' && preg_match(SERVER_KIND_COMPARE, $code) === 1) {
            $compares[] = $file;
        }
    }

    sort($readers);

    expect($readers)->toBe([
        'app/Domain/Rooms/Data/RoomGameData.php',
        'app/Domain/Rooms/Data/RoomGameSetupData.php',
        'app/Domain/Rooms/Data/RoomSetupData.php',
        'app/Domain/Rooms/Data/RoomStateData.php',
        'app/Domain/Rooms/Support/Drivers/RoomGameDriver.php',
    ])->and($compares)->toBe([]);
});

it('asks which rules a domino game plays by in one place, its driver', function (): void {
    // ADR 038 decision 2, ADR 039 decision 46: `DominoDriver::variantOf()` gives the game's
    // `DominoVariant` and `shapeOf()` its state's shape; nothing else in Rooms but the rules
    // themselves names «101»'s or «Telefon 365»'s, nor either shape's class by the mechanic.
    // The mechanic itself is named where it is offered (`RoomPlayable`), by the driver, and by
    // «Telefon 365»'s rules for its computer's seed — however it is asked, nowhere else.
    $names = [];
    $mechanics = [];

    foreach ([...phpFilesUnder(app_path('Domain/Rooms')), ...phpFilesUnder(app_path('Http/Controllers/Rooms'))] as $path) {
        $file = str_replace(base_path().'/', '', $path);
        $code = (string) file_get_contents($path);

        if (! str_starts_with($file, 'app/Domain/Rooms/Support/Domino/') && preg_match('/(?<!::)\bDomino(101|365)\b/', $code) === 1) {
            $names[] = $file;
        }

        if (preg_match(SERVER_DOMINO_MECHANIC, $code) === 1) {
            $mechanics[] = $file;
        }
    }

    sort($mechanics);

    expect($names)->toBe(['app/Domain/Rooms/Support/Drivers/DominoDriver.php'])
        ->and($mechanics)->toBe([
            'app/Domain/Rooms/Support/Domino/Domino365.php',
            'app/Domain/Rooms/Support/Drivers/DominoDriver.php',
            'app/Domain/Rooms/Support/RoomPlayable.php',
        ])
        ->and((string) file_get_contents(app_path('Domain/Rooms/Data/RoomStateData.php')))->toContain('DominoDriver::shapeOf(')->toContain('DominoDriver::dominoFromArray(');
});

it('sells a letter by the round\'s question, never by the mechanic\'s name', function (): void {
    // ADR 037 decision 10: a round sells letters when its question has orders (`RoomLetters::sells()`);
    // the anagram is named only where a mechanic is given its builder.
    $named = [];

    foreach ([...phpFilesUnder(app_path('Domain/Rooms')), ...phpFilesUnder(app_path('Http/Controllers/Rooms'))] as $path) {
        if (preg_match('/RoomMechanic::Anagram\b|[\'"]anagram[\'"]/', (string) file_get_contents($path)) === 1) {
            $named[] = str_replace(base_path().'/', '', $path);
        }
    }

    expect($named)->toBe(['app/Domain/Rooms/Support/RoomPlayable.php'])
        ->and((string) file_get_contents(app_path('Domain/Rooms/Support/RoomLetters.php')))->toContain('->orders !== []');
});

/**
 * How a page looks at a game's kind (ADR 034 decision 27, ADR 038 decision
 * 44): a kind compared — after a dot or not, either way round, or as a
 * `switch` case — or written as one; `kindOf()`; one kind's mechanic schema
 * asked (`RoomDominoMechanic.safeParse()`, `.options`); the state's match or
 * domino, or a field of either, however reached; and a board or domino
 * game's mechanic by name, in any quotes. A translation key
 * (`rooms.domino.…`, `rooms.match.…`) is no field.
 */
const PAGE_KIND_PATTERN = '/\bkind\s*[!=]==?\s*[\'"`](race|board|domino)[\'"`]|[\'"`](race|board|domino)[\'"`]\s*[!=]==?\s*[\w$.?]*\bkind\b'
    .'|\bcase\s+[\'"`](race|board|domino)[\'"`]\s*:|\bkind:\s*[\'"`](race|board|domino)[\'"`]|\bkindOf\(|\bRoom(Race|Board|Domino)Mechanic\.(safeParse|parse|options|enum|Enum|extract|exclude)\b'
    .'|\bstate\??\.(match|domino)\b|(?<![\w$])(?<!rooms\.)match\??\.(phase|ply|sides|position|legal|offer|can_offer|result|last|moves|turn|since_ms|flag_ms|starts_ms)\b'
    .'|(?<![\w$])(?<!rooms\.)domino\??\.(phase|ply|sides|seats|hand|turn|since_ms|flag_ms|starts_ms|line|first|ends|boneyard|last|mine|sheet|result|bank)\b'
    .'|[\'"`](draughts|domino_101|domino_365)[\'"`]/';

/**
 * The page files under `$js` that look at a game's kind (`PAGE_KIND_PATTERN`):
 * every `.ts` and `.tsx` but the tests and the draughts and domino parts,
 * which are where those games are drawn.
 *
 * @return list<string>
 */
function pageKindReaders(string $js): array
{
    $readers = [];

    foreach (File::allFiles($js) as $file) {
        $path = str_replace($js.'/', '', $file->getPathname());

        if (! in_array($file->getExtension(), ['ts', 'tsx'], true)
            || str_ends_with($path, '.test.ts')
            || str_starts_with($path, 'components/rooms/draughts/')
            || str_starts_with($path, 'components/rooms/domino/')) {
            continue;
        }

        if (preg_match(PAGE_KIND_PATTERN, (string) file_get_contents($file->getPathname())) === 1) {
            $readers[] = $path;
        }
    }

    sort($readers);

    return $readers;
}

it('asks for a game\'s kind in one place per concern on the page side', function (): void {
    // ADR 034 decision 27, ADR 038 decision 44: a page looks at the kind of a
    // game through one function per concern — `roomMoment()`, `phaseEnds()`
    // and `waitsForOthers()`, `roomCues()`, `stripRows()`, `finalRows()`,
    // `GAME_VIEWS` and `choiceParts()` — and the draughts and domino parts
    // themselves; no other file compares a kind or a mechanic with a board or
    // a domino game's, or reads the state's match or domino (a game's drawing
    // has a case per mechanic).
    expect(pageKindReaders(resource_path('js')))->toBe([
        'components/rooms/catalog.ts',
        'components/rooms/final.ts',
        'components/rooms/game-drawing.tsx',
        'components/rooms/kinds.ts',
        'components/rooms/motion.ts',
        'components/rooms/rivalry.ts',
        'components/rooms/sound-cues.ts',
        'rooms/clock.ts',
        'rooms/contract.ts',
    ]);
});

/**
 * A domino game's mechanic named on a page however it is asked: the bare
 * token, quoted or not (`'domino_365'`, `RoomDominoMechanic.enum.domino_365`,
 * `mechanics['domino_101']`) — but inside a translation key
 * (`rooms.mechanics.domino_365.name`).
 */
const PAGE_DOMINO_MECHANIC = '/(?<!mechanics\.)\bdomino_(101|365)\b/';

/**
 * The domino mechanics' schema taken apart — its values, its cases, a part
 * of it — which only the contract does; asking it (`safeParse`) is the
 * kind's own check (`kindOf()`).
 */
const PAGE_DOMINO_ENUM = '/\bRoomDominoMechanic\s*\.\s*(enum|Enum|options|extract|exclude)\b/';

/**
 * The keys of the state's `domino` that one game's shape has and the
 * other's has not, at any depth, read from the contract's fixtures — what a
 * page would narrow the shape by (`'lined' in side`, `'tries' in mine`).
 *
 * @return list<string>
 */
function dominoShapeOnlyKeys(): array
{
    $keys = static function (string $pattern): array {
        $found = [];
        $walk = static function (mixed $value) use (&$walk, &$found): void {
            if (! is_array($value)) {
                return;
            }

            foreach ($value as $key => $inner) {
                if (is_string($key)) {
                    $found[$key] = true;
                }

                $walk($inner);
            }
        };

        foreach (glob(base_path("tests/Fixtures/rooms/{$pattern}")) ?: [] as $fixture) {
            $walk(json_decode((string) file_get_contents($fixture), true)['domino'] ?? null);
        }

        return array_keys($found);
    };
    $hundred = $keys('state.domino.*.json');
    $telefon = $keys('state.domino365.*.json');
    $only = [...array_diff($telefon, $hundred), ...array_diff($hundred, $telefon)];
    sort($only);

    return $only;
}

/**
 * A page that narrows the state's `domino` itself, by a key only one shape
 * has (`dominoShapeOnlyKeys()`, read once by a caller that scans many files)
 * — in an `in` check in any quotes, `Object.hasOwn()`, or the key compared
 * with `undefined` — in its code, not in a comment.
 *
 * @param  list<string>|null  $keys
 */
function narrowsDominoShape(string $code, ?array $keys = null): bool
{
    $code = (string) preg_replace(['#^\s*(?:/\*|\*|//).*$#m', '#\s//.*$#m'], '', $code);
    $keys = implode('|', array_map(static fn (string $key): string => preg_quote($key, '/'), $keys ?? dominoShapeOnlyKeys()));

    return preg_match('/([\'"`])('.$keys.')\1\s+in\s+[\w$(!]/', $code) === 1
        || preg_match('/\bObject\.hasOwn\(\s*[^,()]+,\s*([\'"`])('.$keys.')\1\s*\)/', $code) === 1
        || preg_match('/\??\.('.$keys.')\s*[!=]==?\s*undefined\b|\bundefined\s*[!=]==?\s*[\w$]+(?:\??\.[\w$]+)*\??\.('.$keys.')\b/', $code) === 1;
}

it('asks which domino game a state holds in one function of the pages, and names neither domino mechanic elsewhere (ADR 039 decision 46)', function (): void {
    // `dominoOf()` narrows the state's `domino` by `game.mechanic`; `domino101()` and `domino365()`
    // are each game's, `eitherDomino()` what the two shapes share (ADR 039 decision 56). The contract
    // names the mechanics, and a game's drawing has a case per mechanic; nothing else names either —
    // quoted, by the schema's case or taken from the schema — or narrows the shape itself, in the
    // domino parts too.
    $js = resource_path('js');
    $named = [];
    $enum = [];
    $narrowed = [];
    $keys = dominoShapeOnlyKeys();

    foreach (File::allFiles($js) as $file) {
        $path = str_replace($js.'/', '', $file->getPathname());

        if (! in_array($file->getExtension(), ['ts', 'tsx'], true) || str_ends_with($path, '.test.ts')) {
            continue;
        }

        $code = (string) file_get_contents($file->getPathname());

        if (preg_match(PAGE_DOMINO_MECHANIC, $code) === 1) {
            $named[] = $path;
        }

        if (preg_match(PAGE_DOMINO_ENUM, $code) === 1) {
            $enum[] = $path;
        }

        if (narrowsDominoShape($code, $keys)) {
            $narrowed[] = $path;
        }
    }

    sort($named);

    expect($named)->toBe(['components/rooms/domino/variant.ts', 'components/rooms/game-drawing.tsx', 'rooms/contract.ts'])
        ->and($enum)->toBe(['rooms/contract.ts'])
        ->and($narrowed)->toBe(['components/rooms/domino/variant.ts'])
        // The keys come from both shapes: «Telefon 365»'s own and «101»'s own.
        ->and(dominoShapeOnlyKeys())->toContain('phone', 'scored', 'sum', 'arms', 'lined', 'together', 'barred', 'laid', 'tries', 'dry')
        ->and((string) file_get_contents("{$js}/components/rooms/domino/variant.ts"))->toContain('export function dominoOf(')->toContain('game.mechanic')
        ->toContain('export function domino101(')->toContain('export function domino365(')->toContain('export function eitherDomino(');
});

it('sees a page look at a game\'s kind in every form it may be written, and not in a translation key', function (): void {
    foreach ([
        "if (game.kind === 'domino') {}",
        "switch (live.kind) {\n    case 'domino':\n        return null;\n}",
        "const { kind } = game;\nif (kind !== 'board') {}",
        "if ('race' === game.kind) {}",
        'const parts = { kind: `domino` };',
        'if (RoomDominoMechanic.safeParse(game.mechanic).success) {}',
        'if (RoomBoardMechanic.options.includes(choice.mechanic)) {}',
        'if (state.domino !== null) {}',
        "if (live.domino.phase === 'play') {}",
        'const sides = match?.sides;',
        'if (game.mechanic === `domino_101`) {}',
        "if (game.mechanic === 'domino_365') {}",
        'if (game.mechanic === "draughts") {}',
        'const kind = kindOf(mechanic);',
    ] as $code) {
        expect(preg_match(PAGE_KIND_PATTERN, $code))->toBe(1, $code);
    }

    foreach ([
        "t('rooms.domino.sheet.title')",
        "t('rooms.match.illegal')",
        "if (item.kind === 'letter') {}",
        "const mechanic = 'anagram';",
    ] as $code) {
        expect(preg_match(PAGE_KIND_PATTERN, $code))->toBe(0, $code);
    }
});

it('sees a domino game\'s mechanic or shape asked in every form it may be written, on the server and the pages', function (): void {
    // On the server: the case compared in a driver that is not the domino one, its value, a list, the full name.
    foreach ([
        'return $game->mechanic === RoomMechanic::Domino365;',
        'return $game->mechanic !== \\App\\Domain\\Content\\Enums\\RoomMechanic::Domino101;',
        'RoomMechanic::Draughts => new BoardDriver,',
        'if ($driver instanceof DominoDriver) {}',
        'return in_array($m, [RoomMechanic::Draughts], true);',
        "return \$m->value === 'draughts';",
        'return $m == RoomMechanic::Draughts;',
        'RoomMechanic::Draughts, RoomMechanic::Domino101 => new BoardDriver,',
    ] as $code) {
        expect(preg_match(SERVER_KIND_COMPARE, $code))->toBe(1, $code);
    }

    foreach ([
        'return $game->mechanic === RoomMechanic::Domino365;',
        "return \$game->mechanic->value === 'domino_365';",
        'return in_array($game->mechanic, [RoomMechanic::Domino365], true);',
        'return $game->mechanic === \\App\\Domain\\Content\\Enums\\RoomMechanic::Domino101;',
        'RoomMechanic::from("domino_101")',
    ] as $code) {
        expect(preg_match(SERVER_DOMINO_MECHANIC, $code))->toBe(1, $code);
    }

    expect(preg_match(SERVER_DOMINO_MECHANIC, 'final class Domino365 implements DominoVariant'))->toBe(0)
        ->and(preg_match(SERVER_KIND_COMPARE, 'RoomMechanic::Spelling => new RaceDriver,'))->toBe(0);

    // On the pages: the mechanic by the schema's case or a key, the schema taken apart, the shape narrowed.
    foreach ([
        'const y11 = game.mechanic === RoomDominoMechanic.enum.domino_365;',
        "if (game.mechanic === 'domino_101') {}",
        'const drawn = views[`domino_365`];',
    ] as $code) {
        expect(preg_match(PAGE_DOMINO_MECHANIC, $code))->toBe(1, $code);
    }

    foreach (['RoomDominoMechanic.enum.domino_365', 'RoomDominoMechanic.options', 'RoomDominoMechanic.extract([\'domino_101\'])'] as $code) {
        expect(preg_match(PAGE_DOMINO_ENUM, $code))->toBe(1, $code);
    }

    foreach (["domino.sides.some((side) => 'lined' in side)", "if ('together' in mine) {}", "const laid = 'laid' in last;", "if (!('tries' in mine)) {}", 'return "phone" in domino;', "Object.hasOwn(domino, 'arms')", 'if (domino.phone !== undefined) {}', 'return mine?.together === undefined;', 'if (undefined !== state.domino.arms) {}', "const x = 'sum' in d; // read the sum"] as $code) {
        expect(narrowsDominoShape($code))->toBeTrue($code);
    }

    foreach (["t('rooms.mechanics.domino_365.name')", 't(`rooms.mechanics.${mechanic}.line`)'] as $code) {
        expect(preg_match(PAGE_DOMINO_MECHANIC, $code))->toBe(0, $code);
    }

    foreach (["const burnt = 'burnt' in line && line.burnt;", " * An upright tile's face — `near` in the upper half", "if ('reason' in result) {}", 'RoomDominoMechanic.safeParse(mechanic)', "const end = 1; // 'phone' in domino, once", 'if (result.reason !== undefined) {}'] as $code) {
        expect(narrowsDominoShape($code))->toBeFalse($code)
            ->and(preg_match(PAGE_DOMINO_ENUM, $code))->toBe(0, $code);
    }
});

it('takes no rules library and names no checkers on the server or the pages', function (): void {
    // ADR 034 decisions 2 and 32: the oracle's library runs only in its script;
    // the game is draughts, on the server and on the pages (D4).
    $wrong = [];
    $roots = [app_path(), base_path('routes'), base_path('database'), config_path(), base_path('tests'), resource_path('js'), base_path('lang')];

    foreach ($roots as $root) {
        foreach (File::allFiles($root) as $file) {
            $path = str_replace(base_path().'/', '', $file->getPathname());

            if ($path === 'tests/Feature/Rooms/RoomsApartTest.php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if ($file->getExtension() === 'py' || preg_match('/^\s*(import|from)\s+(py)?draughts\b/m', $code) === 1 || stripos($code, 'checkers') !== false) {
                $wrong[] = $path;
            }
        }
    }

    foreach (['composer.json', 'package.json', 'Dockerfile'] as $manifest) {
        if (stripos((string) file_get_contents(base_path($manifest)), 'pydraughts') !== false) {
            $wrong[] = $manifest;
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps the room pages apart from the children\'s on the page side', function (): void {
    $wrong = [];
    $js = resource_path('js');

    foreach (File::allFiles($js) as $file) {
        if (! in_array($file->getExtension(), ['ts', 'tsx'], true)) {
            continue;
        }

        $path = str_replace($js.'/', '', $file->getPathname());
        preg_match_all("/from '([^']+)'/", $file->getContents(), $matches);
        $inRooms = str_starts_with($path, 'rooms/') || str_starts_with($path, 'pages/rooms/') || str_starts_with($path, 'components/rooms/');

        foreach ($matches[1] as $import) {
            $roomModule = preg_match('#^@/(rooms|components/rooms)(/|$)#', $import) === 1;
            $childrenModule = preg_match('#^@/(game|components/(games|children|classes|students|rankings|share|words))(/|$)#', $import) === 1;

            if (($inRooms && $childrenModule) || (! $inRooms && $roomModule)) {
                $wrong[$path][] = $import;
            }
        }
    }

    expect($wrong)->toBe([])
        // The invitation's door and the share row's rules are walked too (ADR 033).
        ->and(File::exists("{$js}/pages/rooms/invited.tsx"))->toBeTrue()
        ->and(File::exists("{$js}/rooms/share.ts"))->toBeTrue();
});

it('keeps the invitation away from classes, children and games, and from the room\'s own rows', function (): void {
    // ADR 033 decision 8: the invitation holds a code and a tag and reads no room —
    // a visitor learns nothing from it — and nothing of a class, a child or a game.
    foreach (['Support/RoomInvitation.php', 'Http/Middleware/RememberRoomInvitation.php', 'Actions/Fortify/CreateInvitedPlayer.php'] as $file) {
        $names = appNamesIn(app_path($file));

        expect(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'App\\Domain\\')))->toBe([], $file);
    }

    // The door's controller renders the page from no room either.
    $door = (string) file_get_contents(app_path('Http/Controllers/Rooms/RoomInvitedController.php'));
    expect(appNamesIn(app_path('Http/Controllers/Rooms/RoomInvitedController.php')))->not->toContain('App\\Domain\\Rooms\\Models\\Room')
        ->and($door)->not->toContain('RoomCode::');
});

it('takes the taunts\' images from the room\'s own list, never from the children\'s catalog', function (): void {
    $wrong = [];
    // What the children's games are drawn from: packs, their words and pictures, levels, prompts, avatars.
    $catalog = ['Content\\Data\\PackData', 'Content\\Data\\WordData', 'Content\\Data\\LevelData', 'Content\\Data\\PromptTemplateData', 'Content\\Support\\Avatars', 'Content\\Support\\TeacherPacks', 'Content\\Enums\\Mechanic'];

    foreach ([...phpFilesUnder(app_path('Domain/Rooms')), ...phpFilesUnder(app_path('Http/Controllers/Rooms'))] as $path) {
        $file = str_replace(base_path().'/', '', $path);
        $source = (string) file_get_contents($path);

        foreach (appNamesIn($path) as $name) {
            if (array_any($catalog, static fn (string $part): bool => str_ends_with($name, $part))) {
                $wrong[$file][] = $name;
            }
        }

        if (preg_match('/->(packs?|levels?|prompts?)\(/', $source) === 1) {
            $wrong[$file][] = 'a pack, a level or a prompt of the children\'s content';
        }
    }

    // A room page gets every emoji, and from T4 every taunt's clip (ADR 029 decision 54), by the URL of
    // its prop, never by a path of its own.
    foreach (['rooms', 'pages/rooms', 'components/rooms'] as $folder) {
        foreach (File::allFiles(resource_path("js/{$folder}")) as $file) {
            // A test's URL is a fixture, not a path the page builds.
            foreach (str_ends_with($file->getFilename(), '.test.ts') ? ['fluent/'] : ['fluent/', 'rooms/taunts/'] as $path) {
                if (str_contains($file->getContents(), $path)) {
                    $wrong[str_replace(base_path().'/', '', $file->getPathname())][] = $path;
                }
            }
        }
    }

    // And the list names only the Fluent set, its clips only the taunts' own folder.
    foreach (app(ContentRepository::class)->roomTaunts() as $taunt) {
        expect($taunt->image)->toStartWith('fluent/')
            ->and(app(TauntVoices::class)->url($taunt))->toStartWith(asset('content/rooms/taunts').'/');
    }

    expect($wrong)->toBe([]);
});

/**
 * Every module a TypeScript file names — static, type-only and dynamic
 * imports and re-exports, in any of the three quotes and after a comment
 *
 * such as `/* @vite-ignore *\/` — resolved to a path under resources/js,
 * or left as the package's name.
 *
 * @return list<string>
 */
function jsImportsOf(string $js, string $path): array
{
    preg_match_all('/(?:\\bfrom|\\bimport)\\s*\\(?\\s*(?:\\/\\*.*?\\*\\/\\s*)*([\'"`])([^\'"`]+)\\1/s', (string) file_get_contents("{$js}/{$path}"), $matches);
    $resolved = [];

    foreach ($matches[2] as $import) {
        $base = match (true) {
            str_starts_with($import, '@/') => substr($import, 2),
            str_starts_with($import, '.') => dirname($path).'/'.$import,
            default => null,
        };

        if ($base === null) {
            $resolved[] = $import;

            continue;
        }

        $parts = [];

        foreach (explode('/', $base) as $part) {
            match ($part) {
                '', '.' => null,
                '..' => array_pop($parts),
                default => $parts[] = $part,
            };
        }

        $base = implode('/', $parts);

        foreach (['', '.ts', '.tsx', '/index.ts', '/index.tsx'] as $suffix) {
            if (is_file("{$js}/{$base}{$suffix}")) {
                $resolved[] = $base.$suffix;

                break;
            }
        }
    }

    return array_values(array_unique($resolved));
}

it('keeps the voice library inside the room\'s voice module', function (): void {
    $js = resource_path('js');
    $files = array_values(array_filter(
        array_map(static fn ($file): string => str_replace($js.'/', '', $file->getPathname()), File::allFiles($js)),
        static fn (string $path): bool => preg_match('/\.tsx?$/', $path) === 1,
    ));
    $importers = [];
    $ticketCallers = [];

    foreach ($files as $path) {
        $imports = jsImportsOf($js, $path);

        // The library by any of its entry points, or its protocol package.
        if (array_filter($imports, static fn (string $import): bool => preg_match('#^(livekit-client($|/)|@livekit/)#', $import) === 1) !== []) {
            $importers[] = $path;
        }

        // Wayfinder's own files (`routes/`, `actions/`) name each other; a page's file names the route to call it.
        $generated = preg_match('#^(routes|actions|wayfinder)/#', $path) === 1;
        $ticketRoute = array_filter($imports, static fn (string $import): bool => str_contains($import, 'rooms/voice/tickets') || str_contains($import, 'RoomVoiceTicketController'));

        if (! $generated && $ticketRoute !== []) {
            $ticketCallers[] = $path;
        }
    }

    // `livekit-client` is imported by one file, and there only when the page first joins the voice — by itself for an agreed account, or on the tap of «Səsə qoşul» (ADR 031 as amended 2026-11-19) — or as a type.
    expect($importers)->toBe(['rooms/voice.ts']);
    $voice = (string) file_get_contents("{$js}/rooms/voice.ts");
    expect(preg_match("/^\\s*import\\s+(?!type\\b)[^;]*?from\\s+'livekit-client'/m", $voice))->toBe(0)
        ->and(preg_match("/^\\s*export\\s+[^;]*?from\\s+'livekit-client'/m", $voice))->toBe(0)
        ->and(substr_count($voice, "import('livekit-client')"))->toBe(1);

    // Only the page's voice asks for a ticket.
    expect($ticketCallers)->toBe(['components/rooms/use-room-voice.ts']);

    // The big screen reaches no voice module: no connection, no ticket, no library — only the state's facts.
    $connection = ['livekit-client', 'rooms/voice.ts', 'components/rooms/use-room-voice.ts', 'components/rooms/voice-bar.tsx'];
    $reached = [];
    $queue = ['pages/rooms/screen.tsx'];

    while ($queue !== []) {
        $path = array_shift($queue);

        if (isset($reached[$path])) {
            continue;
        }

        $reached[$path] = true;

        if (is_file("{$js}/{$path}")) {
            array_push($queue, ...jsImportsOf($js, $path));
        }
    }

    expect(array_values(array_intersect($connection, array_keys($reached))))->toBe([])
        ->and($reached)->toHaveKey('rooms/voice-view.ts');

    // And no file it reaches imports what the walk cannot read: a glob, or an `import()` of a name.
    $unread = array_values(array_filter(array_keys($reached), static fn (string $path): bool => is_file("{$js}/{$path}")
        && preg_match('/import\\.meta\\.glob\\s*\\(|\\bimport\\s*\\(\\s*(?:\\/\\*.*?\\*\\/\\s*)*[^\'"`\\s\\/]/s', (string) file_get_contents("{$js}/{$path}")) === 1));
    expect($unread)->toBe([]);
});

/**
 * The app the domino games' rules were studied in (ADR 038's status line, and
 * docs/, record where they came from) is named by nothing that ships or tests
 * them (ADR 038 decision 59, ADR 039 decisions 26–27) — and this file names it
 * nowhere either, not even in parts: the SHA-256 of its one word, lowercased
 * with «İ», «I» and «ı» as «i».
 */
const STUDIED_APP_WORD = 'e71d66b2b94578ddd09e7de20889ac9c4c3775b1aa774f986e3940eea44df575';

/**
 * The repository's own text that is not docs/: the code, its tests, the
 * content and the scripts that make it, and the README files.
 *
 * @return list<string>
 */
function shippedTextFiles(): array
{
    $binary = ['mp3', 'ogg', 'wav', 'webm', 'webp', 'png', 'jpg', 'jpeg', 'gif', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'pdf', 'zip', 'gz'];
    $files = [];

    // Made on a machine and never committed: the build, the dev server's mark, the framework's cache.
    $made = [base_path('public/build').'/', base_path('public/hot'), base_path('bootstrap/cache').'/'];

    foreach (['app', 'bootstrap', 'config', 'content', 'database', 'docker', 'lang', 'public', 'resources', 'routes', 'scripts', 'tests', '.github'] as $root) {
        if (! is_dir(base_path($root))) {
            continue;
        }

        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root), FilesystemIterator::SKIP_DOTS));

        foreach ($walk as $file) {
            $path = $file instanceof SplFileInfo ? $file->getPathname() : '';

            if ($path !== '' && ! $file->isLink() && $file->isFile() && ! in_array(strtolower($file->getExtension()), $binary, true)
                && array_filter($made, static fn (string $prefix): bool => str_starts_with($path, $prefix)) === []) {
                $files[] = $path;
            }
        }
    }

    // The root's own files — the README files, the Dockerfile, the manifests, the examples of `.env` —
    // but `.env` itself, which is this machine's and never committed.
    foreach (glob(base_path('{,.}*'), GLOB_BRACE) ?: [] as $file) {
        if (is_file($file) && ! is_link($file) && basename($file) !== '.env' && ! in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), $binary, true)) {
            $files[] = $file;
        }
    }

    sort($files);

    return $files;
}

/**
 * Whether `$text` writes, before «domino» in any case, a word whose hash is
 * one of `$hashes`: apart («X Domino», «X-Domino») or glued to it inside one
 * token, as a package id writes it («az.xdomino.app», «somexdomino») — so the
 * word's every ending is weighed, not the whole run of letters alone.
 *
 * @param  list<string>  $hashes
 */
function namesBeforeDomino(string $text, array $hashes): bool
{
    // «İ» and «ı» as «i» first: a caseless match takes neither for it («DOMİNO»).
    $text = strtr($text, ['İ' => 'i', 'ı' => 'i']);

    // A file that is not UTF-8 is read byte by byte, its letters the Latin ones.
    // Between the word and «domino» at most a few marks, a URL's escape or an HTML entity:
    // «X Domino», «X» Domino, X: Domino, X — Domino, X/Domino, X%20Domino, X&nbsp;Domino.
    if (preg_match_all('/(\p{L}+)(?:[^\p{L}\p{N}]|%[0-9a-f]{2}|&#?\w+;){0,6}domino/iu', $text, $matches) === false) {
        preg_match_all('/([a-z]+)(?:[^a-z0-9]|%[0-9a-f]{2}|&#?\w+;){0,6}domino/i', $text, $matches);
    }

    foreach ($matches[1] as $run) {
        $word = mb_strtolower($run);

        foreach (range(0, max(0, mb_strlen($word) - 1)) as $start) {
            if (in_array(hash('sha256', mb_substr($word, $start)), $hashes, true)) {
                return true;
            }
        }
    }

    return false;
}

it('names nothing of the app studied in what ships or tests it (ADR 038 decision 59, ADR 039 decisions 26–27)', function (): void {
    $files = shippedTextFiles();
    $named = array_values(array_filter(
        $files,
        // A file's path too: nothing is named after the app either.
        static fn (string $path): bool => namesBeforeDomino(str_replace(base_path().'/', '', $path)."\n".file_get_contents($path), [STUDIED_APP_WORD]),
    ));

    expect(array_map(static fn (string $path): string => str_replace(base_path().'/', '', $path), $named))->toBe([])
        ->and($files)->toContain(lang_path('az.json'), base_path('README.az.md'), app_path('Domain/Rooms/Support/Domino/Domino365.php'), base_path('Dockerfile'), base_path('package.json'), base_path('.env.example'))
        ->not->toContain(base_path('docs/decisions/038-domino-101.md'), base_path('.env'));

    // The check holds: a planted word before «domino», in every form it may be written, is found
    // (the word's hash a test's own, so this file plants no name) — and the word alone is not.
    $planted = [hash('sha256', 'elifba')];

    foreach (['«Elifba Domino»', 'ELİFBA-DOMINO', 'ELİFBA DOMİNO', 'Elifba_domino', 'elifba  domino', 'ElifbaDomino', 'az.elifbadomino.app', 'com.someelifbadomino', '"rooms.mechanics.domino_365.line": "Elifba Domino kimi"', '«Elifba» Domino', '"Elifba" Domino', 'Elifba: Domino', 'Elifba — Domino', 'Elifba/Domino', 'Elifba%20Domino', 'Elifba&nbsp;Domino', "Elifba\nDomino", 'resources/js/elifba-domino.ts'] as $text) {
        expect(namesBeforeDomino($text, $planted))->toBeTrue($text);
    }

    foreach (['Elifba', 'Domino «101»', 'eitherDomino', 'Elifba oyunları: domino', 'Elifbadan domino'] as $text) {
        expect(namesBeforeDomino($text, $planted))->toBeFalse($text);
    }

    // The ordinary Azerbaijani word the name is made of («local», as in a local network) stays
    // free: README.az.md says it, and is not caught — but the same word before «domino» is.
    $readme = (string) file_get_contents(base_path('README.az.md'));
    preg_match_all('/\p{L}+/u', $readme, $words);
    $ordinary = array_values(array_filter(
        $words[0],
        static fn (string $word): bool => hash('sha256', mb_strtolower(strtr($word, ['İ' => 'i', 'I' => 'i', 'ı' => 'i']))) === STUDIED_APP_WORD,
    ));

    expect($ordinary)->not->toBeEmpty()
        ->and(namesBeforeDomino($readme, [STUDIED_APP_WORD]))->toBeFalse()
        ->and(namesBeforeDomino("{$ordinary[0]} Domino", [STUDIED_APP_WORD]))->toBeTrue()
        ->and(namesBeforeDomino('az.'.mb_strtolower($ordinary[0]).'domino.app', [STUDIED_APP_WORD]))->toBeTrue();
});

it('lets the domino computer read what its seat has seen and nothing else', function (): void {
    // ADR 038 decisions 9, 54: `DominoEngine`, and the deals it guesses, name no
    // game, hand, deal, act, seed, row or framework service — only the view, the
    // tiles, the judge's pure rules and the enums; and from Y10 (ADR 039 decisions
    // 42–44) no game's rules by name: they ask the view's, a `DominoVariant`.
    $domino = ['DominoEngine', 'DominoUnseen', 'DominoView', 'DominoTile', 'DominoRules', 'DominoVariant'];
    $enums = ['RoomComputerLevel', 'RoomHandEnding', 'RoomOpenerWhy', 'RoomTable'];

    foreach (['DominoEngine', 'DominoUnseen'] as $class) {
        $path = app_path("Domain/Rooms/Support/Domino/{$class}.php");
        preg_match_all('/\bDomino[A-Z0-9]\w*/', (string) file_get_contents($path), $named);

        expect(array_values(array_diff($named[0], $domino)))->toBe([], $class)
            ->and(array_values(array_diff(appNamesIn($path), ['App\\Domain\\Rooms\\Support\\Domino', ...array_map(static fn (string $enum): string => "App\\Domain\\Rooms\\Enums\\{$enum}", $enums)])))->toBe([], $class)
            ->and((string) file_get_contents($path))->not->toContain('Illuminate\\')->not->toContain('RoomSeed');
    }
});

it('lets only the driver and the game read a pile\'s layout, and the engine and its view name no pile (ADR 038 decisions 113, 119, 131; Y13)', function (): void {
    // What the computer reads names no pile: a place's tile is nowhere in its reach.
    foreach (['DominoEngine', 'DominoUnseen', 'DominoView'] as $class) {
        expect((string) file_get_contents(app_path("Domain/Rooms/Support/Domino/{$class}.php")))->not->toContain('DominoPile', $class);
    }

    // A layout leaves a pile only through `tileAt()`, `deal()` and the opened text (`text()`, `saltHex()`):
    // nothing but `DominoGame` and `DominoDriver` asks for them.
    $readers = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'DominoPile.php')) {
            continue;
        }

        $code = (string) file_get_contents($file->getPathname());

        if (preg_match('/->(tileAt|deal|text|saltHex)\(/', $code) === 1 && str_contains($code, 'DominoPile')) {
            $readers[] = $file->getFilename();
        }
    }

    sort($readers);

    expect($readers)->toBe(['DominoDriver.php', 'DominoGame.php']);

    // The server's places come from their numbers and a source alone.
    $chosen = new ReflectionMethod(DominoPlaces::class, 'chosen');

    $code = implode('', array_map(
        static fn (array|string $token): string => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
        token_get_all((string) file_get_contents(app_path('Domain/Rooms/Support/Domino/DominoPlaces.php'))),
    ));
    preg_match_all('/\bDomino[A-Z0-9]\w*/', $code, $named);

    expect(array_map(static fn (ReflectionParameter $parameter): string => (string) $parameter->getType(), $chosen->getParameters()))->toBe(['array', 'int', 'Random\\Randomizer'])
        ->and(array_values(array_unique($named[0])))->toBe(['DominoPlaces']);
});
