<?php

namespace App\Domain\Rooms\Support\Domino;

use InvalidArgumentException;
use Random\Randomizer;

/**
 * The places the server takes for a seat (docs/architecture.md §12 "Tiles
 * taken face down", ADR 038 decisions 113, 117 and 136): at a deal, for a
 * seat it plays or one still short at the flag; at «Bazar», for a seat at
 * its flag or one it plays. It is given the free places' numbers and a
 * source, and nothing else — no layout, no hand, no `DominoView` —, so its
 * choice can tell nothing of a tile, and where every face-down place is
 * alike there is nothing for an engine to weigh.
 */
final class DominoPlaces
{
    /**
     * `$count` of the free places, drawn by the source, in the order drawn.
     *
     * @param  list<int>  $free
     * @return list<int>
     */
    public static function chosen(array $free, int $count, Randomizer $random): array
    {
        if ($count < 0 || $count > count($free)) {
            throw new InvalidArgumentException('The server takes at most the places that are free.');
        }

        if ($count === 0) {
            return [];
        }

        /** @var list<int> $order */
        $order = $random->shuffleArray($free);

        return array_slice($order, 0, $count);
    }
}
