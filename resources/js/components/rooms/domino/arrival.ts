import { useState } from 'react';
import type { DominoArrival } from '@/components/rooms/domino/domino-table';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { useArrival } from '@/components/rooms/use-arrival';

/**
 * The latest act of a domino game as a page draws it arriving: a play
 * flies from its seat — in «Telefon 365» every tile it laid, the doubles
 * of a play of several together —, a «Sən aç» moves nothing; null before
 * the hand's first act.
 */
export function arrivalOf(
    game: string,
    drawn: DominoDrawn,
): DominoArrival | null {
    const { domino, classic, phoned } = drawn;
    const key = `${game}:${domino.ply}`;

    if (phoned !== null) {
        const last = phoned.last;

        if (last === null) {
            return null;
        }

        const tiles = last.laid.map((one) => one.tile);

        return {
            seat: last.seat,
            tile: last.kind === 'play' ? (tiles[0] ?? null) : null,
            key,
            tiles,
        };
    }

    const last = classic.last;

    return last === null
        ? null
        : {
              seat: last.seat,
              tile: last.kind === 'play' ? last.tile : null,
              key,
          };
}

/**
 * The act a page saw arrive at the game's ply (the rooms' one
 * `useArrival()`): null on a page opened on the position, a state more
 * than one ply ahead and a state fetched again. `seen`: a part drawn for
 * a moment the page is known to have seen begin — a knockout's stage,
 * which mounts with it (ADR 039 decision 54) — takes the latest act as
 * arriving.
 */
export function useDominoArrival(
    game: string,
    drawn: DominoDrawn,
    seen = false,
): DominoArrival | null {
    const arrived = useArrival(game, drawn.domino.ply, null, () =>
        arrivalOf(game, drawn),
    );
    const [first] = useState(() => (seen ? arrivalOf(game, drawn) : null));

    return seen ? first : arrived;
}

/** Whether the page saw the hand it shows open: its number one more than the hand it drew (the deal). */
export function useDealt(game: string, drawn: DominoDrawn): boolean {
    return (
        useArrival(game, drawn.domino.hand?.number ?? 0, null, () => true) ===
        true
    );
}
