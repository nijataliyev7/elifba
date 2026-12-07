import { PLAY_LANDS_MS } from '@/components/rooms/domino/turn';
import type { RoomDomino365 } from '@/rooms/contract';

/*
 * A play's points and a knockout on a page of «Telefon 365»
 * (docs/frontend.md rule 15 "Telefon 365", ADR 039 decisions 50 and 54),
 * the part that is pure: which play's points a page shows as it arrives,
 * whose they are and when the label rises, flies and lands — «uçan» —, and
 * the knockout's moment before the final — «möhür». Every number is the
 * state's: a page counts nothing and shows nothing before a play is made.
 * Whether the page saw the moment begin is the page's (`roomMoment()`);
 * a page that did not shows neither.
 */

/**
 * The label's moments, in ms from the play's moment («uçan», the variant
 * page's own): it rises 40 ms after the tile settles, flies to its side's
 * balance from `flies` and lands at `lands`, when the strip's balance
 * changes; under `prefers-reduced-motion` it stands still from `shown` to
 * `still` and the balance changes at `shown`.
 */
export const POINTS_MS = {
    shown: PLAY_LANDS_MS + 40,
    flies: PLAY_LANDS_MS + 920,
    lands: PLAY_LANDS_MS + 1420,
    still: PLAY_LANDS_MS + 3220,
} as const;

/**
 * The knockout's moments («möhür»): the felt dims and the stamp stands at
 * `stamp`, 180 ms after the play settles; the end and its final open at
 * `final`, 2520 ms after it. Under reduced motion the same moments, still.
 */
export const KNOCKOUT_MS = {
    stamp: PLAY_LANDS_MS + 180,
    final: PLAY_LANDS_MS + 2520,
} as const;

/** A play that scored, as its label shows it: who played it, their side, what it was written, the tile it stands over. */
export type ScoredPlay = {
    seat: number;
    side: number;
    points: number;
    /** The play's last tile — the last of its doubles —, over which the label rises. */
    tile: string;
    /** The play's moment: one label a play, whatever arrives again. */
    key: string;
};

type Scored = Pick<RoomDomino365, 'last' | 'seats' | 'ply' | 'hand' | 'result'>;

/**
 * The play whose points the label shows: the state's latest act when it is
 * a play written points above 0 — one label for a play of several doubles
 * —, never the knockout's, which the stamp says; else null.
 */
export function scoredPlay(domino: Scored): ScoredPlay | null {
    const last = domino.last;

    if (
        last === null ||
        last.kind !== 'play' ||
        last.points === 0 ||
        domino.result?.ending === 'knockout'
    ) {
        return null;
    }

    const seat = domino.seats[last.seat];
    const tile = last.laid[last.laid.length - 1]?.tile;

    if (seat === undefined || tile === undefined) {
        return null;
    }

    return {
        seat: last.seat,
        side: seat.side,
        points: last.points,
        tile,
        // Keyed by the play itself, not the ply: a draw after it moves the ply and is no new play (ADR 038 decision 144).
        key: `${domino.hand?.number ?? '-'}:${last.laid.map((one) => one.tile).join('+')}`,
    };
}

/**
 * When the strip's balances change in the moment a page saw begin, in ms
 * from its start: as a play's label lands — at once under reduced motion —
 * for a play that scored, the hand's last one included; for anything else
 * at the moment's start, as «101»'s strip moves at a hand's end.
 */
export function stripMovesAt(domino: Scored, reduced: boolean): number {
    if (scoredPlay(domino) === null) {
        return 0;
    }

    return reduced ? POINTS_MS.shown : POINTS_MS.lands;
}

/** A knockout as the stamp says it: who played the 35, their side and the points. */
export type Knockout = { seat: number; side: number; points: number };

/** The knockout that ended the game the state shows — `result.ending` `knockout`, its play the latest act —, else null. */
export function knockoutOf(
    domino: Pick<RoomDomino365, 'phase' | 'last' | 'seats' | 'result'>,
): Knockout | null {
    const last = domino.last;

    if (
        domino.phase !== 'over' ||
        domino.result?.ending !== 'knockout' ||
        last === null ||
        last.kind !== 'play'
    ) {
        return null;
    }

    const seat = domino.seats[last.seat];

    return seat === undefined
        ? null
        : { seat: last.seat, side: seat.side, points: last.points };
}

/** How near the viewport's edge a points label may stand, in px. */
export const LABEL_MARGIN_PX = 8;

/**
 * Where a play's points label stands (its centre, in px from the frame's
 * left, as `translate(-50%, …)` centres it): over its tile's `centre` (in
 * the viewport's px), moved in only as far as keeps the whole label 8px
 * inside the viewport, so a tile at the felt's edge never cuts its words or
 * widens the page; a label wider than the viewport stands in its middle.
 */
export function labelLeft({
    centre,
    width,
    frameLeft,
    viewport,
    margin = LABEL_MARGIN_PX,
}: {
    centre: number;
    width: number;
    frameLeft: number;
    viewport: number;
    margin?: number;
}): number {
    const from = margin + width / 2;
    const to = viewport - margin - width / 2;
    const x = from > to ? viewport / 2 : Math.min(Math.max(centre, from), to);

    return x - frameLeft;
}

/**
 * A play's points label as the page's words say it — «:name +:points
 * yerdən», `rooms.domino.points` or `points_own` translated with the
 * points replaced by `mark` — cut round the points, which the label draws
 * larger with the sign that stands right before them («+15»).
 */
export function pointsWords(
    said: string,
    mark: string,
    points: number,
): { before: string; number: string; after: string } {
    const at = said.indexOf(mark);

    if (at < 0) {
        return { before: said, number: '', after: '' };
    }

    const before = said.slice(0, at);
    const signed = before.endsWith('+');

    return {
        before: signed ? before.slice(0, -1) : before,
        number: `${signed ? '+' : ''}${points}`,
        after: said.slice(at + mark.length),
    };
}
