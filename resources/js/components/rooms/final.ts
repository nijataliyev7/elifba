import { computerNumbers, seatKey } from '@/components/rooms/computer';
import { KNOCKOUT_MS, knockoutOf } from '@/components/rooms/domino/points';
import { domino365 } from '@/components/rooms/domino/variant';
import type { StandingGroup } from '@/components/rooms/standing-groups';
import type { RoomRankedPlayer, RoomSpent, RoomState } from '@/rooms/contract';

/*
 * The final of a room game (docs/frontend.md rule 15 "The final", ADR
 * 025): the order and the moments in which its places open. The places
 * are the server's (`standingGroups()` of the state's ranking), so players
 * who share a place are one group: they open together and are emphasised
 * together. Nothing here ranks or adds up.
 */

/**
 * The rows a game's final opens (ADR 034 decision 25), the one place the
 * final looks at the game's kind — always the game's own result, never the
 * room's standing over other games: a race's are its own ranking once it
 * is over (the state's `final`, ADR 025 as amended 2026-12-04) — none when
 * nobody won a point in it, as after a race stopped before a round closed
 * —, and the state's ranking while it is live; a board game's are its
 * match's own two places, the winner first or both first in a draw, by the
 * outcome; a domino game's are its own standing — the winning side's
 * players first, each with the points the game gave it, the others placed
 * by their side's balance (ADR 038 decision 50); a match or a domino game
 * stopped without a result opens none. A seat the computer played has no
 * player (ADR 036 decision 11): its row is keyed `COMPUTER_SEAT`
 * (`seatKey()`, with its seat in a domino game), nobody's own.
 */
export function finalRows(
    state: Pick<RoomState, 'ranking' | 'match'> & {
        domino?: RoomState['domino'];
        final?: RoomState['final'];
    },
): RoomRankedPlayer[] {
    const domino = state.domino ?? null;

    if (domino !== null && domino.phase === 'over') {
        return domino.result.ending === 'stopped'
            ? []
            : domino.result.standing.map((row) => ({
                  player_id: seatKey(row.player_id, row.seat),
                  points: row.points,
                  place: row.place,
              }));
    }

    if (state.match === null || state.match.phase !== 'over') {
        const own = state.final ?? null;

        if (own === null) {
            return state.ranking;
        }

        return own.some((row) => row.place !== null) ? own : [];
    }

    return state.match.result.outcome === 'none'
        ? []
        : state.match.result.standing.map((row) => ({
              ...row,
              player_id: seatKey(row.player_id),
          }));
}

/**
 * The taunts a game's final counts beside its rows: a match's and a
 * domino game's, all counted at its end (`result.spent`, ADR 034 decision
 * 22, ADR 038 decision 32); none for a race, whose reveals told them round
 * by round.
 */
export function finalSpent(
    state: Pick<RoomState, 'match'> & { domino?: RoomState['domino'] },
): RoomSpent[] {
    if (state.domino?.phase === 'over') {
        return state.domino.result.spent;
    }

    return state.match !== null && state.match.phase === 'over'
        ? state.match.result.spent
        : [];
}

/**
 * The score a domino game's final draws on each row, by the row's key (as
 * `finalRows()` keys it): its side's balance in the game — the number the
 * strip and every sheet showed —, so a row says «131» where the game was
 * played to 101 and the points the room took from it stand beside it as
 * «+3 xal» (ADR 038 decision 50 as amended 2026-12-04). Null for a race
 * and a match, whose rows carry their points alone, and for a game
 * stopped without a result. Read from the state: nothing is added up.
 */
export function finalScores(state: {
    domino?: RoomState['domino'];
}): ReadonlyMap<string, number> | null {
    const domino = state.domino ?? null;

    if (
        domino === null ||
        domino.phase !== 'over' ||
        domino.result.ending === 'stopped'
    ) {
        return null;
    }

    const balances = new Map<number, number>(
        domino.sides.map((side) => [side.side, side.balance]),
    );

    return new Map(
        domino.result.standing.map((row) => [
            seatKey(row.player_id, row.seat),
            balances.get(row.side) ?? 0,
        ]),
    );
}

/**
 * The numbers of the computer's seats in the final's rows, by their keys
 * (`computerNumbers()`): a domino game's where the computer played several
 * seats, so two rows are never one name; none otherwise.
 */
export function finalComputers(state: {
    domino?: RoomState['domino'];
}): ReadonlyMap<string, number> | undefined {
    const domino = state.domino ?? null;

    return domino === null ? undefined : computerNumbers(domino.seats);
}

/**
 * How long after the game's end a page that saw it begin opens the final,
 * in ms (ADR 039 decision 54): after a knockout of «Telefon 365» its stamp
 * stands on the table first («möhür», `KNOCKOUT_MS.final`); every other
 * final opens at once. The final's cues, and the call for «Hazıram» after
 * it, come that much later.
 */
export function finalDelay(state: {
    game?: RoomState['game'];
    domino?: RoomState['domino'];
}): number {
    const domino = domino365(state);

    return domino !== null && knockoutOf(domino) !== null
        ? KNOCKOUT_MS.final
        : 0;
}

/** How a place of the final stands out: the first three, by place. */
export type FinalTier = 'first' | 'second' | 'third' | null;

export function finalTier(place: number | null): FinalTier {
    switch (place) {
        case 1:
            return 'first';
        case 2:
            return 'second';
        case 3:
            return 'third';
        default:
            return null;
    }
}

/** When the final's places open, in ms from its start. */
export type FinalTimeline = {
    /** By the group's index in the shown order (the first place first). */
    opensAt: number[];
    /** When the first place opens: the confetti's moment; null when nobody holds it. */
    winnerAt: number | null;
    /** When the last place has opened. */
    endsAt: number;
};

/**
 * The screen is the show; a phone's final is the same, quicker. `rest` is
 * the most the places after the third may take together, `restStep` the
 * most between two of them; `third`, `second` and `first` are the pauses
 * before each of the first three.
 */
const PACE = {
    screen: {
        start: 600,
        rest: 1600,
        restStep: 280,
        third: 800,
        second: 1000,
        first: 1500,
    },
    phone: {
        start: 300,
        rest: 800,
        restStep: 160,
        third: 450,
        second: 550,
        first: 800,
    },
} as const;

/**
 * The places open from the last to the first: the players without points
 * first, the places after the third quickly (however many play, within
 * `rest`), then the third, the second and, after the longest pause, the
 * first. A group opens all at once.
 */
export function finalTimeline(
    groups: StandingGroup[],
    pace: keyof typeof PACE,
): FinalTimeline {
    const p = PACE[pace];
    const opensAt: number[] = groups.map(() => 0);
    // The shown order is the first place first: open it backwards.
    const order = groups.map((_, index) => index).reverse();
    const rest = order.filter(
        (index) => finalTier(groups[index].place) === null,
    );
    const top = order.filter(
        (index) => finalTier(groups[index].place) !== null,
    );
    const step =
        rest.length <= 1 ? 0 : Math.min(p.restStep, p.rest / (rest.length - 1));
    let at: number = p.start;
    let opened = false;

    for (const index of rest) {
        at = opened ? at + step : at;
        opensAt[index] = Math.round(at);
        opened = true;
    }

    let winnerAt: number | null = null;

    for (const index of top) {
        const tier = finalTier(groups[index].place);
        const pause =
            tier === 'first' ? p.first : tier === 'second' ? p.second : p.third;

        at = opened ? at + pause : at;
        opensAt[index] = Math.round(at);
        opened = true;

        if (tier === 'first') {
            winnerAt = opensAt[index];
        }
    }

    return {
        opensAt,
        winnerAt,
        endsAt: groups.length === 0 ? 0 : Math.round(at),
    };
}

/** Whether the viewer holds the first place, alone or shared: their phone's confetti. */
export function holdsFirst(
    ranking: RoomRankedPlayer[],
    me: string | null,
): boolean {
    return (
        me !== null &&
        ranking.some((row) => row.player_id === me && row.place === 1)
    );
}

/**
 * Whether the viewer played in the game and lost: the final has a first
 * place, the viewer has a row in it, and that row is not in first place.
 */
export function viewerLost(
    state: Pick<RoomState, 'ranking' | 'match'> & {
        domino?: RoomState['domino'];
        final?: RoomState['final'];
    },
    me: string | null,
): boolean {
    if (me === null) {
        return false;
    }

    const rows = finalRows(state);

    return (
        rows.some((row) => row.place === 1) &&
        rows.some((row) => row.player_id === me) &&
        !holdsFirst(rows, me)
    );
}
