<?php

namespace App\Domain\Play\Support\Mechanics;

use App\Domain\Content\Data\LevelData;
use App\Domain\Content\Data\PackData;
use App\Domain\Content\Data\PromptTemplateData;
use App\Domain\Content\Data\WordData;
use App\Domain\Content\Enums\Mechanic;
use App\Domain\Content\Support\ContentAssets;
use App\Domain\Language\Support\Az;
use App\Domain\Play\Data\PromptData;
use App\Domain\Play\Enums\LetterCase;
use LogicException;

/**
 * Rounds of `build_word` («Sözü yığ»; docs/architecture.md §2, "The build
 * builders"): the prompt asks for a word, the child builds it from syllable
 * tiles — the wagons of the train. A word with a picture is asked by its
 * picture, which never says the word; a teacher's own word has none (ADR
 * 007), so it is asked by the word written in the picture's place (ADR 007
 * as amended 2026-12-08: «Bi-lal», two wagons).
 *
 * - Targets: the level's words of two or more syllables, a teacher's word
 *   among them.
 * - Tiles: the word's syllables as split from the word as written (its
 *   override when it has one), so «Bakı» gives «Ba», «kı» in lower case;
 *   `nə-nə` is one `nə` tile, used twice.
 * - Decoys: syllables of the level's other words, written lowercase — but
 *   none for a word asked by itself: its round is its own syllables alone,
 *   «Bi» and «lal» in two wagons, laid out as the word is written, never
 *   shuffled (ADR 007 as amended 2026-12-08).
 *
 * @phpstan-import-type Tile from BuildRoundBuilder
 */
final readonly class BuildWordRoundBuilder extends BuildRoundBuilder
{
    protected function mechanic(): Mechanic
    {
        return Mechanic::BuildWord;
    }

    protected function tooFew(): string
    {
        return 'too_few_words';
    }

    protected function candidates(PackData $pack, LevelData $level, array $learned): array
    {
        return array_values(array_filter(
            $level->keysFrom($pack, $learned),
            static fn (string $key): bool => count(self::word($key, $pack)->syllables) >= 2,
        ));
    }

    protected function answer(string $target, PackData $pack): array
    {
        return array_map(self::syllable(...), self::word($target, $pack)->syllables);
    }

    protected function decoys(string $target, PackData $pack, LevelData $level, array $learned): array
    {
        $decoys = [];

        foreach ($level->keysFrom($pack, $learned) as $key) {
            if ($key !== $target) {
                foreach (self::word($key, $pack)->syllables as $syllable) {
                    $decoys[] = self::syllable(Az::lower($syllable));
                }
            }
        }

        return [$decoys];
    }

    protected function decoyCount(string $target, PackData $pack, LevelData $level): int
    {
        return self::word($target, $pack)->image === null ? 0 : parent::decoyCount($target, $pack, $level);
    }

    protected function shuffles(string $target, PackData $pack): bool
    {
        return self::word($target, $pack)->image !== null;
    }

    protected function prompt(string $target, PackData $pack, LetterCase $case, PromptTemplateData $template, ?string $audio): PromptData
    {
        $word = self::word($target, $pack);

        // The template takes no text: with a picture the board shows only the
        // picture; without one the word itself stands in the picture's frame.
        return new PromptData(
            text: $template->text,
            show: $word->image === null ? $case->apply($word->text) : null,
            image: $word->image === null ? null : ContentAssets::url($word->image, $pack->version),
            count: null,
            audio: $audio,
            tail: null,
        );
    }

    /**
     * @return Tile
     */
    private static function syllable(string $written): array
    {
        return ['key' => 'syllable:'.Az::lower($written), 'text' => $written];
    }

    private static function word(string $key, PackData $pack): WordData
    {
        // The key's text stays out of the message: a teacher's word may be a child's name.
        return $pack->word(RoundParts::value($key)) ?? throw new LogicException("The pack \"{$pack->key}\" has no such word.");
    }
}
