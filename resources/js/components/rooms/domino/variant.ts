import type { RoomDomino, RoomDomino365, RoomState } from '@/rooms/contract';

/**
 * Which domino game a state holds (ADR 039 decisions 18, 46): its game's
 * mechanic, with the state's `domino` in that game's shape — «101»'s, or
 * «Telefon 365»'s.
 */
export type DominoGameOf =
    | { mechanic: 'domino_101'; domino: RoomDomino }
    | { mechanic: 'domino_365'; domino: RoomDomino365 };

/** What a reader of a domino game has of the state: its game and its `domino`. */
type DominoState = {
    game?: RoomState['game'];
    domino?: RoomState['domino'];
};

/**
 * The state's domino game, narrowed by `game.mechanic` — the one place the
 * pages ask which domino game a state plays (ADR 039 decision 46). The
 * contract ties the shape to the mechanic on both sides, so a `domino` of
 * the other game's shape is no game here; null without a domino game.
 */
export function dominoOf(state: DominoState): DominoGameOf | null {
    const { game, domino } = state;

    if (game?.kind !== 'domino' || domino === null || domino === undefined) {
        return null;
    }

    if (game.mechanic === 'domino_365') {
        return 'phone' in domino ? { mechanic: 'domino_365', domino } : null;
    }

    return 'phone' in domino ? null : { mechanic: 'domino_101', domino };
}

/**
 * The state's domino of a game of «101», else null. The components draw
 * «101»'s alone until Y10P's second session draws «Telefon 365» (ADR 039
 * decisions 47 and 56): `kinds.ts` hands them this.
 */
export function domino101(state: DominoState): RoomDomino | null {
    const game = dominoOf(state);

    return game?.mechanic === 'domino_101' ? game.domino : null;
}

/** The state's domino of a game of «Telefon 365», else null (ADR 039 decision 56). */
export function domino365(state: DominoState): RoomDomino365 | null {
    const game = dominoOf(state);

    return game?.mechanic === 'domino_365' ? game.domino : null;
}

/**
 * The state's domino of either game, for what the two shapes share — the
 * phase, the seats, the sides with their balances and places, the turn,
 * the hand, the steps of `last.then`, the result —, else null. What only
 * one game has is read through `domino101()` or `domino365()`.
 */
export function eitherDomino(
    state: DominoState,
): RoomDomino | RoomDomino365 | null {
    return dominoOf(state)?.domino ?? null;
}
