import { useState } from 'react';
import type { DominoArrival } from '@/components/rooms/domino/domino-table';
import { pileArrival } from '@/components/rooms/domino/pile';
import type { PileArrival, PileSeen } from '@/components/rooms/domino/pile';
import { drewSince } from '@/components/rooms/domino/turn';
import type { StepsSince } from '@/components/rooms/domino/turn';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { useArrival } from '@/components/rooms/use-arrival';

/**
 * The latest act of a domino game as a page draws it arriving: a play
 * flies from its seat — in «Telefon 365» every tile it laid, the doubles
 * of a play of several together —, a «Sən aç» moves nothing; null before
 * the hand's first act. A draw by a seat's own tap (ADR 038 decisions 115,
 * 128) is an act of its own: after `before`, the state the page drew one
 * ply before, when nothing was played since (`drewSince()`), nothing flies
 * and the steps are those since `before` (`since`).
 */
export function arrivalOf(
    game: string,
    drawn: DominoDrawn,
    before: StepsSince | null = null,
): DominoArrival | null {
    const { domino, classic, phoned } = drawn;
    const key = `${game}:${domino.ply}`;

    if (domino.last !== null && drewSince(before, domino)) {
        return { seat: domino.last.seat, tile: null, key, since: before };
    }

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
    const arrived = useArrival<StepsSince, DominoArrival>(
        game,
        drawn.domino.ply,
        drawn.domino,
        (before) => arrivalOf(game, drawn, before),
    );
    const [first] = useState(() => (seen ? arrivalOf(game, drawn) : null));

    return seen ? first : arrived;
}

/** Whether the page saw the hand it shows open: its number one more than the hand it drew (the deal). */
/**
 * What the page saw happen to a pile taken by hand (`pileArrival()`): its
 * places that left and a deal that stood, kept while the state the page
 * draws stays the same; null on a page opened on it.
 */
export function usePileArrival(
    game: string,
    drawn: DominoDrawn,
): PileArrival | null {
    const { domino } = drawn;
    const seen: PileSeen = {
        ply: domino.ply,
        phase: domino.phase,
        pile: domino.pile,
    };
    const [shown, setShown] = useState<{
        game: string;
        seen: PileSeen;
        arrival: PileArrival | null;
    }>(() => ({ game, seen, arrival: null }));

    if (shown.game === game && shown.seen.ply === seen.ply) {
        return shown.arrival;
    }

    const next = {
        game,
        seen,
        arrival: shown.game === game ? pileArrival(shown.seen, seen) : null,
    };

    setShown(next);

    return next.arrival;
}

export function useDealt(game: string, drawn: DominoDrawn): boolean {
    return (
        useArrival(game, drawn.domino.hand?.number ?? 0, null, () => true) ===
        true
    );
}
