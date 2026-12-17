<?php

use App\Domain\Classroom\Models\SchoolClass;
use App\Domain\Content\Actions\AddCustomWord;
use App\Domain\Content\Actions\HideWord;
use App\Domain\Content\Actions\ShowWord;
use App\Domain\Content\Data\CustomWordData;
use App\Domain\Content\Data\HiddenWordData;
use App\Domain\Content\Enums\Mechanic;
use App\Domain\Content\Enums\Unit;
use App\Domain\Content\Support\ContentAssets;
use App\Domain\Content\Support\ContentRepository;
use App\Domain\Language\Support\Az;
use App\Domain\Language\Support\Syllabifier;
use App\Domain\Play\Data\GamePlayers;
use App\Domain\Play\Data\GameSetupData;
use App\Domain\Play\Enums\LetterCase;
use App\Domain\Play\Models\GameRound;
use App\Domain\Play\Models\GameSession;
use App\Domain\Play\Support\GameSetupOptions;
use App\Domain\Play\Support\Playable;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\Support\Games;

/*
 * Teacher words in games (docs/architecture.md §2, §3 "Teacher words",
 * ADR 007, ADR 009): a teacher's own words play in every pack of that
 * teacher's find, pop, syllable and build_word games — in build_word asked by
 * the word itself, as it has no picture (ADR 007 as amended 2026-12-08); a
 * hidden built-in word leaves only that
 * teacher's games; the setup options, GameSetupData::rules() and StartGame
 * see the same words, so hiding too much gives the usual shortage reason.
 * «Only my words» (`own_words`) plays a pack's teacher words and nothing
 * built in, where teacher words play. At a syllable level every word, built
 * in or the teacher's, is whole, split into its syllables, and in the train's
 * pop one word a round, a wagon a syllable (ADR 007 as amended 2026-12-17).
 */

beforeEach(function (): void {
    $this->teacher = User::factory()->create();
    $this->class = SchoolClass::factory()->for($this->teacher, 'teacher')->create();
    $this->other = User::factory()->create();
    $this->otherClass = SchoolClass::factory()->for($this->other, 'teacher')->create();
});

/**
 * Every content key on the board in the game: targets and decoys.
 *
 * @return list<string>
 */
function boardKeys(GameSession $game): array
{
    $keys = [];

    foreach (Games::rounds($game) as $round) {
        array_push($keys, ...array_column($round->payload['items'], 'content_key'));
    }

    return array_values(array_unique($keys));
}

/**
 * The content key of each round's target (the first tile of a build round).
 *
 * @return list<string>
 */
function targetKeysOf(GameSession $game): array
{
    return array_map(static function (GameRound $round): string {
        $items = array_column($round->payload['items'], 'content_key', 'id');

        return $items[$round->payload['solution']['item_ids'][0]];
    }, Games::rounds($game));
}

/**
 * @return list<array<string, mixed>>
 */
function payloadsOf(GameSession $game): array
{
    return array_map(static fn (GameRound $round): array => $round->payload, Games::rounds($game));
}

function addTeacherWord(User $teacher, string $text): void
{
    app(AddCustomWord::class)->handle($teacher, CustomWordData::validate(['text' => $text]));
}

function hideBuiltIn(User $teacher, string $pack, string $word): void
{
    app(HideWord::class)->handle($teacher, HiddenWordData::validate(['pack' => $pack, 'word' => $word]));
}

/**
 * @return array{mechanic: string, pack: string, level: string, drawable: bool, startable: bool, reason: string|null, own: array{startable: bool, reason: string|null}|null}
 */
function optionFor(SchoolClass $class, string $mechanic, string $pack, string $level): array
{
    foreach (GameSetupOptions::for(GamePlayers::forClass($class))['options'] as $option) {
        if ($option['mechanic'] === $mechanic && $option['pack'] === $pack && $option['level'] === $level) {
            return $option;
        }
    }

    throw new RuntimeException("No option {$mechanic} × {$pack} × {$level}.");
}

/**
 * The errors GameSetupData::rules() gives for a setup, by field.
 *
 * @param  array<string, mixed>  $setup
 * @return array<string, list<string>>
 */
function setupErrors(SchoolClass $class, array $setup): array
{
    try {
        GameSetupData::validate($setup, GamePlayers::forClass($class));
    } catch (ValidationException $exception) {
        /** @var array<string, list<string>> $errors */
        $errors = $exception->errors();

        return $errors;
    }

    return [];
}

it('plays a teacher word in that teacher\'s find-word games only', function (): void {
    addTeacherWord($this->teacher, 'pomidor');
    $setup = ['mechanic' => 'find', 'pack' => 'fruit', 'level' => 'words-long', 'rounds' => 30];

    $mine = Games::start($this->class, $setup, seed: 11);
    $theirs = Games::start($this->otherClass, $setup, seed: 11);
    $round = collect(Games::rounds($mine))->first(fn (GameRound $round): bool => targetKeysOf($mine)[$round->position] === 'word:pomidor');

    expect(targetKeysOf($mine))->toContain('word:pomidor')
        ->and($round?->payload['prompt']['show'])->toBe('pomidor')
        ->and(collect($round?->payload['items'])->firstWhere('content_key', 'word:pomidor')['image'])->toBeNull()
        ->and(boardKeys($theirs))->not->toContain('word:pomidor');
});

it('plays a teacher word in that teacher\'s pop games only, as one more item to read', function (): void {
    addTeacherWord($this->teacher, 'pomidor');
    $setup = ['mechanic' => 'pop', 'pack' => 'fruit', 'level' => 'words-long', 'rounds' => 30];

    $mine = Games::start($this->class, $setup, seed: 11);
    $round = collect(Games::rounds($mine))->first(fn (GameRound $round): bool => in_array('word:pomidor', array_column($round->payload['items'], 'content_key'), true));
    $item = collect($round?->payload['items'])->firstWhere('content_key', 'word:pomidor');

    expect($item)->toBeArray()
        ->and($item['image'])->toBeNull()
        ->and($round?->payload['solution']['item_ids'])->toContain($item['id'])
        ->and(boardKeys(Games::start($this->otherClass, $setup, seed: 11)))->not->toContain('word:pomidor');
});

it('gives a teacher word to that teacher\'s syllable games only, whole at a find level and as syllables to build', function (): void {
    addTeacherWord($this->teacher, 'pomidor');
    // Few letters keep the pools under 30, so every target comes up.
    $learned = ['a', 'd', 'i', 'l', 'm', 'n', 'o', 'p', 'r', 't', 'u'];
    $this->class->update(['learned_letters' => $learned]);
    $this->otherClass->update(['learned_letters' => $learned]);
    $open = ['mechanic' => 'find', 'pack' => 'fruit', 'level' => 'syllables-open', 'rounds' => 30];
    $closed = ['mechanic' => 'build_syllable', 'pack' => 'fruit', 'level' => 'syllables-closed', 'rounds' => 30];

    $game = Games::start($this->class, $open, seed: 3);
    $items = array_merge(...array_map(static fn (GameRound $round): array => $round->payload['items'], Games::rounds($game)));

    expect(targetKeysOf($game))->toContain('word:pomidor')
        ->and(array_column($items, 'text'))->toContain('po-mi-dor')
        ->and(boardKeys(Games::start($this->otherClass, $open, seed: 3)))->not->toContain('word:pomidor');

    // build_syllable builds the closed syllable from its letters.
    $mine = Games::start($this->class, $closed, seed: 3);
    $built = array_map(
        static fn (GameRound $round): string => implode('', array_map(
            static fn (string $id): string => collect($round->payload['items'])->firstWhere('id', $id)['text'],
            $round->payload['solution']['item_ids'],
        )),
        Games::rounds($mine),
    );

    expect($built)->toContain('dor')
        ->and(array_map(static fn (GameRound $round): ?string => $round->payload['prompt']['show'], Games::rounds(Games::start($this->otherClass, $closed, seed: 3))))->not->toContain('dor');
});

it('plays a teacher word in build_word, asked by the word itself and built from its syllables', function (LetterCase $case, array $built): void {
    addTeacherWord($this->teacher, 'Bi-lal');
    addTeacherWord($this->teacher, 'Aysel');
    $template = app(ContentRepository::class)->prompt(Mechanic::BuildWord, Unit::Word)->text;
    $setup = ['mechanic' => 'build_word', 'pack' => 'train', 'level' => 'words-short', 'letter_case' => $case->value, 'rounds' => 6, 'own_words' => true];

    expect(optionFor($this->class, 'build_word', 'train', 'words-short')['own'])->toMatchArray(['startable' => true, 'reason' => null])
        ->and(optionFor($this->otherClass, 'build_word', 'train', 'words-short')['own'])->toMatchArray(['startable' => false]);

    $rounds = Games::rounds(Games::start($this->class, $setup, seed: 4));
    $shows = [];

    foreach ($rounds as $round) {
        $payload = $round->payload;
        $show = $payload['prompt']['show'];
        $shows[] = $show;

        // Two wagons to fill and nothing else: no decoy for a word asked by
        // itself, and its syllables stand as the word is written, «Bi» «lal».
        expect($payload['prompt'])->toMatchArray(['text' => $template, 'image' => null])
            ->and($built)->toHaveKey($show)
            ->and(array_column($payload['items'], 'text'))->toBe($built[$show])
            ->and($payload['solution']['item_ids'])->toBe(['a', 'b'])
            ->and($payload['slots'])->toBe(2);
    }

    expect(array_count_values($shows))->toEqual(array_fill_keys(array_keys($built), 3));
})->with([
    'lower case' => [LetterCase::Lower, ['Bilal' => ['Bi', 'lal'], 'Aysel' => ['Ay', 'sel']]],
    'upper case' => [LetterCase::Upper, ['BİLAL' => ['Bİ', 'LAL'], 'AYSEL' => ['AY', 'SEL']]],
]);

it('plays a teacher word among the pictures of that teacher\'s build_word games only', function (): void {
    addTeacherWord($this->teacher, 'Bi-lal');
    $setup = ['mechanic' => 'build_word', 'pack' => 'fruit', 'level' => 'words-short', 'rounds' => 30];
    $shows = static fn (GameSession $game): array => array_values(array_filter(array_map(static fn (GameRound $round): ?string => $round->payload['prompt']['show'], Games::rounds($game))));

    $mine = Games::rounds(Games::start($this->class, $setup, seed: 5));
    $asked = array_values(array_filter($mine, static fn (GameRound $round): bool => $round->payload['prompt']['show'] === 'Bilal'));

    // A picture round still shows its picture, never the word, and keeps its
    // decoy; «Bilal» has its two syllables alone.
    foreach ($mine as $round) {
        $asksBilal = $round->payload['prompt']['show'] === 'Bilal';

        expect($round->payload['prompt']['image'] === null)->toBe($asksBilal)
            ->and($round->payload['items'])->toHaveCount($round->payload['slots'] + ($asksBilal ? 0 : 1));
    }

    expect($asked)->not->toBe([])
        ->and($shows(Games::start($this->otherClass, $setup, seed: 5)))->toBe([]);
});

it('leaves a hidden built-in word out of that teacher\'s games until it is shown again', function (): void {
    $setup = ['mechanic' => 'find', 'pack' => 'fruit', 'level' => 'words-short', 'rounds' => 30];
    hideBuiltIn($this->teacher, 'fruit', 'alma');

    expect(boardKeys(Games::start($this->class, $setup, seed: 9)))->not->toContain('word:alma')
        ->and(targetKeysOf(Games::start($this->otherClass, $setup, seed: 9)))->toContain('word:alma');

    // build_word does not ask for it either: its picture never shows.
    $fruit = app(ContentRepository::class)->pack('fruit');
    $picture = ContentAssets::url((string) $fruit->word('alma')?->image, $fruit->version);
    $pictures = static fn (GameSession $game): array => array_map(static fn (GameRound $round): ?string => $round->payload['prompt']['image'], Games::rounds($game));
    $build = ['mechanic' => 'build_word', 'pack' => 'fruit', 'level' => 'words-short', 'rounds' => 30];

    expect($pictures(Games::start($this->class, $build, seed: 9)))->not->toContain($picture)
        ->and($pictures(Games::start($this->otherClass, $build, seed: 9)))->toContain($picture);

    app(ShowWord::class)->handle($this->teacher, HiddenWordData::validate(['pack' => 'fruit', 'word' => 'alma']));

    expect(targetKeysOf(Games::start($this->class, $setup, seed: 9)))->toContain('word:alma')
        ->and(payloadsOf(Games::start($this->class, $setup, seed: 9)))->toBe(payloadsOf(Games::start($this->otherClass, $setup, seed: 9)));
});

it('gives the shortage reason, on the setup page and in the rules, when hiding leaves a level short', function (): void {
    $content = app(ContentRepository::class);
    $long = $content->level('words-long')->keysFrom($content->pack('fruit'));
    $setup = ['mechanic' => 'find', 'pack' => 'fruit', 'level' => 'words-long'];

    // Leave three long words: find shows four items.
    foreach (array_slice($long, 3) as $key) {
        hideBuiltIn($this->teacher, 'fruit', explode(':', $key, 2)[1]);
    }

    $reason = Playable::message('too_few_words', ['count' => 4, 'found' => 3]);

    expect(optionFor($this->class, 'find', 'fruit', 'words-long'))->toMatchArray(['drawable' => true, 'startable' => false, 'reason' => $reason])
        ->and(setupErrors($this->class, $setup))->toBe(['level' => [$reason]])
        ->and(optionFor($this->otherClass, 'find', 'fruit', 'words-long')['startable'])->toBeTrue()
        ->and(setupErrors($this->otherClass, $setup))->toBe([])
        // build_word needs two targets, so three words still play.
        ->and(optionFor($this->class, 'build_word', 'fruit', 'words-long')['startable'])->toBeTrue()
        ->and(optionFor($this->class, 'find', 'animals', 'words-long')['startable'])->toBeTrue();

    // A teacher word brings the level back.
    addTeacherWord($this->teacher, 'pomidor');

    expect(optionFor($this->class, 'find', 'fruit', 'words-long')['startable'])->toBeTrue()
        ->and(setupErrors($this->class, $setup))->toBe([])
        ->and(targetKeysOf(Games::start($this->class, [...$setup, 'rounds' => 8], seed: 2)))->toContain('word:pomidor');
});

it('answers with reasons, never an error, when a teacher hides every word of a pack', function (): void {
    foreach (app(ContentRepository::class)->pack('fruit')->words as $word) {
        hideBuiltIn($this->teacher, 'fruit', $word->text);
    }

    $fruit = array_values(array_filter(GameSetupOptions::for(GamePlayers::forClass($this->class))['options'], static fn (array $option): bool => $option['pack'] === 'fruit'));
    $startable = array_values(array_filter($fruit, static fn (array $option): bool => $option['startable']));

    // A number level takes nothing from the pack; a picture or count round takes its pictures.
    expect($fruit)->toHaveCount(18 + 10)
        ->and(array_map(static fn (array $option): string => "{$option['mechanic']} × {$option['level']}", $startable))->toBe([
            'pop × letters', 'find × letters', 'build_sentence × sentences',
            'pop × numbers-5', 'find × numbers-5', 'pop × numbers-10', 'find × numbers-10',
        ])
        ->and(optionFor($this->class, 'find', 'fruit', 'pictures')['reason'])->toBe(Playable::message('too_few_pictures', ['count' => 4, 'found' => 0]))
        ->and(optionFor($this->class, 'count', 'fruit', 'numbers-5')['reason'])->toBe(Playable::message('too_few_pictures', ['count' => 2, 'found' => 0]))
        ->and(optionFor($this->class, 'find', 'fruit', 'syllables-open')['reason'])->toBe(Playable::message('too_few_words', ['count' => 4, 'found' => 0]))
        ->and(optionFor($this->class, 'pop', 'fruit', 'words-short')['reason'])->toBe(Playable::message('too_few_words', ['count' => 4, 'found' => 0]))
        ->and(optionFor($this->class, 'build_syllable', 'fruit', 'syllables-closed')['reason'])->toBe(Playable::message('too_few_syllables', ['count' => 2, 'found' => 0]))
        ->and(optionFor($this->class, 'build_word', 'fruit', 'words-short')['reason'])->toBe(Playable::message('too_few_words', ['count' => 2, 'found' => 0]))
        ->and(setupErrors($this->class, ['mechanic' => 'build_word', 'pack' => 'fruit', 'level' => 'words-long']))->toHaveKey('level')
        ->and(Games::start($this->class, ['mechanic' => 'build_sentence', 'pack' => 'fruit', 'level' => 'sentences'])->pack)->toBe('fruit');
});

it('offers every mechanic of every level in every pack of the teacher that lists the level\'s unit', function (): void {
    addTeacherWord($this->teacher, 'pomidor');
    hideBuiltIn($this->teacher, 'fruit', 'alma');
    $content = app(ContentRepository::class);
    $expected = 0;

    foreach ($content->levels() as $level) {
        $expected += count($level->mechanics) * count(array_filter($content->packs(), static fn ($pack): bool => $pack->lists($level->unit)));
    }

    expect(Playable::options($this->teacher, GameSetupData::learned(GamePlayers::forClass($this->class))))->toHaveCount($expected)
        ->and(array_filter(GameSetupOptions::for(GamePlayers::forClass($this->class))['options'], static fn (array $option): bool => ! $option['startable']))->toBe([]);
});

describe('only my words', function (): void {
    beforeEach(function (): void {
        $this->own = ['Aysel', 'Orxan', 'Nərmin', 'Elvin'];

        foreach ($this->own as $word) {
            addTeacherWord($this->teacher, $word);
        }
    });

    it('plays the teacher\'s own words of the pack and no built-in word', function (string $mechanic): void {
        $game = Games::start($this->class, ['mechanic' => $mechanic, 'pack' => 'fruit', 'level' => 'words-short', 'rounds' => 20, 'own_words' => true], seed: 4);

        expect(boardKeys($game))->toEqualCanonicalizing(['word:aysel', 'word:orxan', 'word:nərmin', 'word:elvin'])
            ->and(boardKeys(Games::start($this->class, ['mechanic' => $mechanic, 'pack' => 'fruit', 'level' => 'words-short', 'rounds' => 20], seed: 4)))->toContain('word:alma');
    })->with(['find', 'pop']);

    it('plays a syllable level with each word whole, split into its syllables, never torn apart', function (string $mechanic, string $pack): void {
        $game = Games::start($this->class, ['mechanic' => $mechanic, 'pack' => $pack, 'level' => 'syllables-closed', 'rounds' => 12, 'own_words' => '1', 'letter_case' => 'lower'], seed: 6);
        $template = app(ContentRepository::class)->prompt(Mechanic::from($mechanic), Unit::Word);

        foreach (Games::rounds($game) as $round) {
            $payload = $round->payload;

            expect($payload['unit'])->toBe('word')
                ->and($payload['items'])->toHaveCount(4)
                ->and(array_column($payload['items'], 'text'))->toEqualCanonicalizing(['Ay-sel', 'Or-xan', 'Nər-min', 'El-vin'])
                ->and($payload['prompt']['text'])->toBe($template->takesText() ? $template->fill((string) $payload['prompt']['show']) : $template->text);
        }

        expect(boardKeys($game))->toEqualCanonicalizing(['word:aysel', 'word:orxan', 'word:nərmin', 'word:elvin']);
    })->with([['find', 'balloons'], ['find', 'train'], ['pop', 'balloons'], ['pop', 'fruit']]);

    it('runs one word a round in the train\'s pop, a wagon a syllable as the word is written', function (LetterCase $case, array $trains): void {
        $game = Games::start($this->class, ['mechanic' => 'pop', 'pack' => 'train', 'level' => 'syllables-closed', 'rounds' => 8, 'own_words' => true, 'letter_case' => $case->value], seed: 2);
        $template = app(ContentRepository::class)->prompt(Mechanic::Pop, Unit::Syllable)->text;
        $shows = [];

        foreach (Games::rounds($game) as $round) {
            $payload = $round->payload;
            $show = $payload['prompt']['show'];
            $shows[] = $show;
            $ids = array_column($payload['items'], 'id');

            expect($trains)->toHaveKey($show)
                ->and(array_column($payload['items'], 'text'))->toBe($trains[$show])
                ->and($ids)->toBe(['a', 'b'])
                ->and($payload['solution'])->toBe(['order' => 'any', 'item_ids' => $ids])
                ->and($payload['unit'])->toBe('syllable')
                ->and($payload['prompt'])->toMatchArray(['text' => $template, 'image' => null]);
        }

        expect(array_count_values($shows))->toEqual(array_fill_keys(array_keys($trains), 2));
    })->with([
        'lower case' => [LetterCase::Lower, ['Aysel' => ['Ay', 'sel'], 'Orxan' => ['Or', 'xan'], 'Nərmin' => ['Nər', 'min'], 'Elvin' => ['El', 'vin']]],
        'upper case' => [LetterCase::Upper, ['AYSEL' => ['AY', 'SEL'], 'ORXAN' => ['OR', 'XAN'], 'NƏRMİN' => ['NƏR', 'MİN'], 'ELVİN' => ['EL', 'VİN']]],
    ]);

    it('still builds a syllable from its letters, and keeps built-in words whole too when they play', function (): void {
        $syllables = array_merge(...array_map(
            static fn (string $word): array => array_map(static fn (string $part): string => 'syllable:'.Az::lower($part), Syllabifier::split($word)),
            $this->own,
        ));
        $build = Games::start($this->class, ['mechanic' => 'build_syllable', 'pack' => 'fruit', 'level' => 'syllables-closed', 'rounds' => 20, 'own_words' => true], seed: 6);
        $shown = array_map(static fn (GameRound $round): string => 'syllable:'.Az::lower((string) $round->payload['prompt']['show']), Games::rounds($build));
        $all = Games::start($this->class, ['mechanic' => 'pop', 'pack' => 'train', 'level' => 'syllables-closed', 'rounds' => 30], seed: 6);

        $shows = array_map(static fn (GameRound $round): string => (string) $round->payload['prompt']['show'], Games::rounds($all));

        // Built-in words and the teacher's alike, one word's wagons a round.
        expect(array_diff($shown, $syllables))->toBe([])
            ->and(collect(Games::rounds($all))->every(static fn (GameRound $round): bool => implode('', array_column($round->payload['items'], 'text')) === $round->payload['prompt']['show']))->toBeTrue()
            ->and(array_diff($shows, $this->own))->not->toBe([]);
    });

    it('needs two words for a train of wagons, and a round\'s items elsewhere', function (): void {
        addTeacherWord($this->other, 'Bi-lal');
        $own = static fn (string $pack): array => ['mechanic' => 'pop', 'pack' => $pack, 'level' => 'syllables-closed', 'own_words' => true];

        expect(setupErrors($this->otherClass, $own('train')))->toBe(['level' => [Playable::message('too_few_words', ['count' => 2, 'found' => 1])]])
            ->and(setupErrors($this->otherClass, $own('balloons')))->toBe(['level' => [Playable::message('too_few_words', ['count' => 4, 'found' => 1])]]);

        addTeacherWord($this->other, 'Saman');

        expect(setupErrors($this->otherClass, $own('train')))->toBe([])
            ->and(optionFor($this->otherClass, 'pop', 'train', 'syllables-closed')['own'])->toMatchArray(['startable' => true])
            ->and(optionFor($this->otherClass, 'pop', 'balloons', 'syllables-closed')['own'])->toMatchArray(['startable' => false, 'code' => 'too_few_words']);
    });

    it('offers the choice only where teacher words play, with the reason it cannot start', function (): void {
        expect(optionFor($this->class, 'find', 'fruit', 'words-short')['own'])->toBe(['startable' => true, 'reason' => null, 'code' => null])
            ->and(optionFor($this->class, 'build_syllable', 'fruit', 'syllables-closed')['own'])->toBe(['startable' => true, 'reason' => null, 'code' => null])
            // Ay, Or, El: three words with an open syllable, find shows four.
            ->and(optionFor($this->class, 'find', 'fruit', 'syllables-open')['own'])->toBe(['startable' => false, 'reason' => Playable::message('too_few_words', ['count' => 4, 'found' => 3]), 'code' => 'too_few_words'])
            // The teacher's words play in every pack.
            ->and(optionFor($this->class, 'find', 'animals', 'words-short')['own'])->toBe(['startable' => true, 'reason' => null, 'code' => null])
            ->and(optionFor($this->class, 'find', 'fruit', 'letters')['own'])->toBeNull()
            ->and(optionFor($this->class, 'read_word', 'fruit', 'words-short')['own'])->toBeNull()
            ->and(optionFor($this->class, 'build_sentence', 'fruit', 'sentences')['own'])->toBeNull()
            ->and(optionFor($this->otherClass, 'find', 'fruit', 'words-short')['own'])->toBe(['startable' => false, 'reason' => Playable::message('no_own_words'), 'code' => 'no_own_words']);
    });

    it('refuses own words where they do not play, or are missing or too few', function (): void {
        $own = static fn (string $mechanic, string $pack, string $level): array => ['mechanic' => $mechanic, 'pack' => $pack, 'level' => $level, 'own_words' => true];

        expect(setupErrors($this->class, $own('find', 'fruit', 'letters')))->toBe(['level' => [Playable::message('own_words_level')]])
            ->and(setupErrors($this->class, $own('read_word', 'fruit', 'words-short')))->toBe(['level' => [Playable::message('own_words_level')]])
            ->and(setupErrors($this->class, $own('build_sentence', 'fruit', 'sentences')))->toBe(['level' => [Playable::message('own_words_level')]])
            ->and(setupErrors($this->otherClass, $own('find', 'animals', 'words-short')))->toBe(['level' => [Playable::message('no_own_words')]])
            ->and(setupErrors($this->class, $own('find', 'fruit', 'words-long')))->toBe(['level' => [Playable::message('too_few_words', ['count' => 4, 'found' => 0])]])
            ->and(setupErrors($this->class, [...$own('find', 'fruit', 'words-short'), 'own_words' => 'maybe']))->toHaveKey('own_words')
            ->and(setupErrors($this->class, [...$own('find', 'fruit', 'letters'), 'own_words' => false]))->toBe([]);
    });
});
