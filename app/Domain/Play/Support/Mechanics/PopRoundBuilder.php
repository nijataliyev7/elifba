<?php

namespace App\Domain\Play\Support\Mechanics;

use App\Domain\Content\Data\LevelData;
use App\Domain\Content\Data\PackData;
use App\Domain\Content\Data\PromptTemplateData;
use App\Domain\Content\Enums\Mechanic;
use App\Domain\Content\Enums\Unit;
use App\Domain\Language\Support\Az;
use App\Domain\Play\Data\GameSetupData;
use App\Domain\Play\Data\PromptData;
use App\Domain\Play\Data\RoundData;
use App\Domain\Play\Data\RoundItemData;
use App\Domain\Play\Data\SolutionData;
use App\Domain\Play\Enums\SolutionOrder;
use App\Domain\Play\Support\Playable;
use Illuminate\Support\Str;
use Random\Randomizer;

/**
 * Rounds of `pop` («Oxu və vur», for beginners; docs/architecture.md §2,
 * "The pop builder"): a `find` round whose solution is every item. The
 * child reads any item aloud and hits it; it bursts, the rest stay, and the
 * round is solved when the last one goes. There is no wrong item, so a
 * solved round never has a miss.
 *
 * `AnyRoundBuilder` picks the items exactly as for `find` (same pool, deck,
 * decoys and shortages), so the same seed shows the same items. The prompt
 * names no target: its template takes no text and has no picture.
 *
 * One round is its own: a teacher's own words at a syllable level in a pack
 * whose items couple (the train; ADR 007 as amended 2026-12-17). It is one
 * word, its wagons the word's syllables in order, «Bi» «lal», and the word
 * itself is `prompt.show` — which no other `pop` round has, so the board
 * knows the items belong together: a hit wagon stays, and the train leaves
 * once every wagon is hit.
 */
final readonly class PopRoundBuilder extends AnyRoundBuilder
{
    protected function mechanic(): Mechanic
    {
        return Mechanic::Pop;
    }

    protected function solution(array $items, RoundItemData $target): array
    {
        return self::everyItem($items);
    }

    protected function prompt(PromptTemplateData $template, RoundItemData $target, ?string $audio): PromptData
    {
        return new PromptData(text: $template->text, show: null, image: null, count: null, audio: $audio, tail: null);
    }

    /**
     * A train of one word's wagons needs two words to alternate with, as any
     * deck does; the level's `items` play no part.
     */
    public function shortage(PackData $pack, LevelData $level, array $learned, ?array $letters = null): ?string
    {
        if (! self::couples($pack, $level)) {
            return parent::shortage($pack, $level, $learned, $letters);
        }

        $found = count($level->splitWordsFrom($pack, $learned));

        return $found < RoundParts::MIN_TARGETS
            ? Playable::message('too_few_words', ['count' => RoundParts::MIN_TARGETS, 'found' => $found])
            : null;
    }

    public function build(GameSetupData $setup, PackData $pack, array $learned, Randomizer $random): array
    {
        $level = $this->content->level($setup->level);

        return self::couples($pack, $level)
            ? $this->coupled($setup, $pack, $level, $this->poolFor($setup, $pack, $level, $learned), $random)
            : parent::build($setup, $pack, $learned, $random);
    }

    /**
     * Whether a round is one word's wagons: a teacher's own words at a
     * syllable level, in a pack whose items couple.
     */
    private static function couples(PackData $pack, LevelData $level): bool
    {
        return $pack->style->item->couples() && self::splits($pack, $level);
    }

    /**
     * A round per word of the deck: its syllables as written, in order, one
     * item each (`nə-nə` is two wagons), and every one of them to hit.
     *
     * @param  list<string>  $words  content keys
     * @return list<RoundData>
     */
    private function coupled(GameSetupData $setup, PackData $pack, LevelData $level, array $words, Randomizer $random): array
    {
        $template = $this->content->prompt(Mechanic::Pop, Unit::Syllable);
        $audio = $this->voice->url($template, null, $pack);
        $rounds = [];

        foreach (RoundParts::deck($words, $setup->rounds, $random) as $index => $target) {
            $word = self::word($target, $pack);
            $items = [];

            foreach ($word->syllables as $position => $syllable) {
                $items[] = new RoundItemData(
                    RoundParts::itemId($position),
                    $setup->letter_case->apply($syllable),
                    null,
                    'syllable:'.Az::lower($syllable),
                );
            }

            $rounds[] = new RoundData(
                id: (string) Str::ulid(),
                index: $index,
                total: $setup->rounds,
                mechanic: Mechanic::Pop,
                unit: Unit::Syllable,
                pack: $pack->key,
                level: $level->key,
                prompt: new PromptData(
                    text: $template->text,
                    show: $setup->letter_case->apply($word->text),
                    image: null,
                    count: null,
                    audio: $audio,
                    tail: null,
                ),
                items: $items,
                slots: 0,
                solution: new SolutionData(SolutionOrder::Any, self::everyItem($items)),
                effect: $pack->style->effect,
            );
        }

        return $rounds;
    }

    /**
     * @param  list<RoundItemData>  $items
     * @return list<string>
     */
    private static function everyItem(array $items): array
    {
        return array_map(static fn (RoundItemData $item): string => $item->id, $items);
    }
}
