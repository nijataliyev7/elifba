<?php

namespace App\Domain\Play\Support;

use App\Domain\Classroom\Models\Student;
use App\Domain\Content\Data\PackData;
use App\Domain\Content\Data\WordData;
use App\Domain\Content\Support\Avatars;
use App\Domain\Content\Support\ContentAssets;
use App\Domain\Content\Support\ContentRepository;
use App\Domain\Family\Models\Child;
use App\Domain\Language\Support\Az;
use App\Domain\Play\Data\GamePlayers;
use App\Domain\Play\Models\GameRound;
use App\Domain\Play\Models\GameSession;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;

/**
 * What a board draws around the rounds (docs/architecture.md §4), built in
 * one place for every board: the teacher board's page props
 * (`GET /games/{game}/board`), the guest board's JSON
 * (`GET /guest-boards/{board}`, which cannot make an Inertia visit with its
 * bearer) and the remote's page. It carries the game (with the points of
 * the rounds already solved, for the result screen), the class, the pack's
 * look with its sound URLs (the owner's choice where it made one,
 * `BoardSounds`), what the board says besides the prompts (`voice`, the
 * owner's choice, `BoardVoice`), and the class's active students for "who
 * is at the board". A home game (ADR 011, §4 "At home") has no class and no
 * students: `child` is the child it was set up for, at the board until the
 * board says another, and `family` the parent's children who may be at it
 * (ADR 011 as amended 2026-12-05) — in the parent's own order, never by
 * stars — each with `stars`, that child's total before this game (the
 * rounds of the child's other games still stored), for the result screen;
 * `game.solvers` says which child each solved round of this game went to.
 * Every student and every child carry
 * `name_audio` (ADR 016): the URL the board fetches the clip of their
 * first name from, `/games/{game}/players/{player}/voice` — ids only,
 * never a name or a hash — or null when the board does not say the name
 * (off the name list, no clip yet, names or praise off; `PlayerVoice`). The rounds come from
 * `GET /games/{game}/state` after the board has claimed the game.
 * `roundLimits` are `elifba.rounds.min` and `.max`: the board's round count
 * under «Başla» offers every multiple of 5 between them (§4 "Round count").
 *
 * A pack whose items stand in front of pictures (`animal`, `fruit`; §2
 * "Figures") also sends them: `pictures`, the pictures that show a content
 * key — a built-in word's own (`word:dəvəquşu` → the ostrich); for a letter
 * those of the pack's words that begin with it (`letter:a` → the horse, the
 * bear, the bee); for a syllable those of the words it begins
 * (`syllable:al` → the apple, the sour cherries, the plums), or when none
 * does, of the words it is a later syllable of (`syllable:ruz` → the
 * rooster). A letter or syllable that is not listed stands alone. `style.figures` are the pictures for the words without one
 * of their own (a sentence's other words, a teacher's word), each with the
 * content keys of the words it shows, so none of them stands in front of a
 * picture of its round's words. Both are empty for the other styles.
 *
 * @phpstan-type FigureArray array{url: string, words: list<string>}
 * @phpstan-type StudentArray array{id: string, display_name: string, avatar: array{key: string, url: string|null}, name_audio: string|null}
 * @phpstan-type ChildArray array{id: string, display_name: string, avatar: array{key: string, url: string|null}, stars: int, name_audio: string|null}
 *
 * @phpstan-import-type BoardVoiceArray from BoardVoice
 *
 * @phpstan-type BoardPropsArray array{
 *     game: array{id: string, status: string, board_epoch: int, mechanic: string, level: string, letter_case: string, rounds: int, points: object, solvers: object},
 *     schoolClass: array{id: string, name: string}|null,
 *     child: ChildArray|null,
 *     family: list<ChildArray>,
 *     pack: array{key: string, title: string, style: array{item: string, slot: string, effect: string, palette: list<string>, backdrop: string|null, sounds: array<string, string|null>, figures: list<FigureArray>}, pictures: object},
 *     students: list<StudentArray>,
 *     voice: BoardVoiceArray,
 *     roundLimits: array{min: int, max: int},
 * }
 */
final class BoardProps
{
    /**
     * @return BoardPropsArray
     */
    public static function of(GameSession $game): array
    {
        $pack = app(ContentRepository::class)->pack($game->pack);
        $style = $pack->style;
        $class = $game->schoolClass;
        $child = $game->child;
        $avatars = Avatars::images();
        $avatar = static fn (string $key): array => [
            'key' => $key,
            'url' => isset($avatars[$key]) ? ContentAssets::url($avatars[$key]) : null,
        ];
        $sounds = BoardSounds::of($pack, $game->owner);
        $voice = app(PlayerVoice::class);
        $rounds = GameRound::query()->where('game_session_id', $game->id)->get(['id', 'solved_at', 'points', 'child_id']);
        $solved = $rounds->filter(static fn (GameRound $round): bool => $round->solved_at !== null);
        $family = GamePlayers::of($game)->family();
        $before = self::starsBefore($game, $family);
        $one = static fn (Child $one): array => [
            'id' => $one->id,
            'display_name' => $one->display_name,
            'avatar' => $avatar($one->avatar),
            'stars' => $before[$one->id] ?? 0,
            'name_audio' => $voice->url($game, $one->id, $one->display_name),
        ];

        return [
            'game' => [
                'id' => $game->id,
                'status' => $game->status->value,
                'board_epoch' => $game->board_epoch,
                'mechanic' => $game->mechanic->value,
                'level' => $game->level,
                'letter_case' => $game->letter_case->value,
                'rounds' => $rounds->count(),
                // The stars of the rounds solved so far, as stored; the board
                // adds what `/sync` returns after it loads.
                'points' => (object) $solved
                    ->mapWithKeys(static fn (GameRound $round): array => [$round->id => $round->points])
                    ->all(),
                // Which child each solved round of a home game went to; empty for a class.
                'solvers' => (object) $solved
                    ->filter(static fn (GameRound $round): bool => $round->child_id !== null)
                    ->mapWithKeys(static fn (GameRound $round): array => [$round->id => $round->child_id])
                    ->all(),
            ],
            'schoolClass' => $class === null ? null : ['id' => $class->id, 'name' => $class->name],
            'child' => $child === null ? null : $one($child),
            'family' => array_values($family->map($one)->all()),
            'pack' => [
                'key' => $pack->key,
                'title' => $pack->title->in(app()->getLocale()),
                'style' => [
                    'item' => $style->item->value,
                    'slot' => $style->slot->value,
                    'effect' => $style->effect->value,
                    'palette' => $style->palette,
                    'backdrop' => $style->backdrop === null ? null : ContentAssets::url($style->backdrop, $pack->version),
                    'sounds' => $sounds,
                    'figures' => $style->item->hasFigures() ? self::figures($pack) : [],
                ],
                'pictures' => (object) ($style->item->hasFigures() ? self::pictures($pack) : []),
            ],
            // A home game has no students: who may be at its board is `family`.
            'students' => $class === null ? [] : array_values($class->students()->active()->ordered()->get()
                ->map(static fn (Student $student): array => [
                    'id' => $student->id,
                    'display_name' => $student->display_name,
                    'avatar' => $avatar($student->avatar),
                    'name_audio' => $voice->url($game, $student->id, $student->display_name),
                ])
                ->all()),
            // Public content files: a guest board's bearer reaches nothing more (§4).
            'voice' => app(BoardVoice::class)->of($game->owner),
            'roundLimits' => [
                'min' => Config::integer('elifba.rounds.min'),
                'max' => Config::integer('elifba.rounds.max'),
            ],
        ];
    }

    /**
     * The stars of each child's other games, as stored, by child id: what
     * the result screen adds a child's stars of this game to. One grouped
     * query; a child without any is absent. Derived on every read, never
     * stored (§5), and never ordered.
     *
     * @param  Collection<int, Child>  $family
     * @return array<string, int>
     */
    private static function starsBefore(GameSession $game, Collection $family): array
    {
        if ($family->isEmpty()) {
            return [];
        }

        $sums = GameRound::query()
            ->toBase()
            ->whereIn('child_id', $family->modelKeys())
            ->where('game_session_id', '!=', $game->id)
            ->groupBy('child_id')
            ->select('child_id')
            ->selectRaw('sum(points) as total')
            ->pluck('total', 'child_id')
            ->all();

        $stars = [];

        // An int or a numeric string, depending on the engine.
        foreach ($sums as $childId => $total) {
            $stars[(string) $childId] = is_numeric($total) ? (int) $total : 0;
        }

        return $stars;
    }

    /**
     * The pictures that show a content key, versioned, in pack order: a
     * built-in word's own; for a letter those of the words it begins; for a
     * syllable those of the words whose first syllable it is (`al` is
     * `alma`'s, `a` is `ananas`'s, not `alma`'s), or when there are none, of
     * the words it is a later syllable of (`ruz` of `xoruz`). A teacher's own
     * words have none.
     *
     * @return array<string, list<string>>
     */
    private static function pictures(PackData $pack): array
    {
        $pictures = [];
        $later = [];

        foreach ($pack->words as $word) {
            if ($word->image === null) {
                continue;
            }

            $url = ContentAssets::url($word->image, $pack->version);

            $pictures[$word->key()] = [$url];
            $pictures['letter:'.mb_substr(Az::lower($word->text), 0, 1)][] = $url;

            foreach ($word->syllables as $index => $syllable) {
                if ($index === 0) {
                    $pictures['syllable:'.Az::lower($syllable)][] = $url;
                } else {
                    $later['syllable:'.Az::lower($syllable)][] = $url;
                }
            }
        }

        foreach ($later as $key => $urls) {
            $pictures[$key] ??= array_values(array_unique($urls));
        }

        return $pictures;
    }

    /**
     * The pack's figures as the board loads them: a versioned URL, and the
     * content keys of the built-in words whose picture it is (a teacher's own
     * words have none).
     *
     * @return list<FigureArray>
     */
    private static function figures(PackData $pack): array
    {
        return array_map(
            static fn (string $path): array => [
                'url' => ContentAssets::url($path, $pack->version),
                'words' => array_values(array_map(
                    static fn (WordData $word): string => $word->key(),
                    array_filter($pack->words, static fn (WordData $word): bool => $word->image === $path),
                )),
            ],
            $pack->style->figures,
        );
    }
}
