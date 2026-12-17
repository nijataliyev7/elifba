<?php

namespace App\Domain\Content\Enums;

/**
 * How a pack draws its items (docs/architecture.md §2). Each style is code
 * in `resources/js/game/styles/`; a pack only names one.
 */
enum ItemStyle: string
{
    case Balloon = 'balloon';
    case Wagon = 'wagon';
    case Card = 'card';
    case Bubble = 'bubble';

    /** An animal standing behind a plate with the item's text. */
    case Animal = 'animal';

    /** A fruit hanging behind a plate with the item's text. */
    case Fruit = 'fruit';

    /**
     * A rounded tile in a palette colour filled with the item's picture, or
     * its text when it has none (R5, ADR 012). Every round of the picture
     * unit is drawn in it, whatever the pack's own style.
     */
    case Picture = 'picture';

    /** A dinosaur standing behind a spotted plate with the item's text. */
    case Dino = 'dino';

    /**
     * Whether each item stands in front of a picture from the pack's
     * `style.figures` (§2 "Figures"): the pack must list them, and no other
     * style may.
     */
    public function hasFigures(): bool
    {
        return match ($this) {
            self::Animal, self::Fruit, self::Dino => true,
            self::Balloon, self::Wagon, self::Card, self::Bubble, self::Picture => false,
        };
    }

    /**
     * Whether items of this style make one thing side by side, as a train's
     * wagons do: a word in its syllables is then one item per syllable,
     * coupled in order, where any other style writes it whole on one item
     * (`PopRoundBuilder`, ADR 007 as amended 2026-12-17).
     */
    public function couples(): bool
    {
        return $this === self::Wagon;
    }
}
