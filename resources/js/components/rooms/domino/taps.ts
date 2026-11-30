import type {
    RoomAct,
    RoomDomino365End,
    RoomDomino365Mine,
    RoomDominoEnd,
    RoomDominoLegal,
} from '@/rooms/contract';

/*
 * A seat's taps in a domino game (docs/frontend.md rule 15 "Domino" →
 * "Taps", ADR 038 decisions 46 and 88), the part that is pure: which tiles
 * are lit, which ends a tile may take and what a tap does — over
 * `mine.legal` alone, which is the server's. Nothing here judges a play:
 * a tile the state does not offer does nothing, and the server answers
 * every play it is sent.
 *
 * «Telefon 365» (docs/frontend.md rule 15 "Telefon 365", ADR 039 decisions
 * 21, 51 and 52) taps over `mine.legal`, `mine.together` and `mine.barred`
 * alone: a tile at up to four ends, a tile that fits and may not go there
 * («qıfıl»), and several doubles ticked and sent as one play («düymə»).
 */

/** A play as it is posted: a hand's first tile alone, or a tile and its end. */
export type PlayPath = [string] | [string, RoomDominoEnd];

/** What a tap did: the tile lifted now (null: none), the play to post (null: none) and the phone's own sound. */
export type DominoTap = {
    picked: string | null;
    send: PlayPath | null;
    sound: 'undo' | null;
};

/** The tiles `legal` offers: lit, raised and strong; every other tile is dimmed and no button. */
export function litTiles(legal: RoomDominoLegal[] | null): Set<string> {
    return new Set((legal ?? []).map((play) => play.tile));
}

/** The ends a tile may take: none for a hand's first tile, one or both; null for a tile `legal` does not offer. */
export function endsOf(
    legal: RoomDominoLegal[] | null,
    tile: string,
): RoomDominoEnd[] | null {
    return legal?.find((play) => play.tile === tile)?.ends ?? null;
}

/**
 * A tap on a tile of the hand: a lit tile that fits one end — or opens the
 * hand — is posted at once; a lit tile that fits both ends lifts, and the
 * line's two targets ask for its end; a tap on another lit tile starts
 * again with it; a tile `legal` does not offer does nothing.
 */
export function tapTile(
    legal: RoomDominoLegal[] | null,
    picked: string | null,
    tile: string,
): DominoTap {
    const ends = endsOf(legal, tile);

    if (ends === null) {
        return { picked, send: null, sound: null };
    }

    if (ends.length === 0) {
        return { picked: null, send: [tile], sound: null };
    }

    if (ends.length === 1) {
        return { picked: null, send: [tile, ends[0]], sound: null };
    }

    return { picked: tile, send: null, sound: null };
}

/** A tap on an end's target while a tile is lifted: the tile at that end, when it fits there. */
export function tapTarget(
    legal: RoomDominoLegal[] | null,
    picked: string | null,
    end: RoomDominoEnd,
): DominoTap {
    if (picked === null || !(endsOf(legal, picked) ?? []).includes(end)) {
        return { picked, send: null, sound: null };
    }

    return { picked: null, send: [picked, end], sound: null };
}

/** «Geri»: the lifted tile goes back, with the phone's `undo`. */
export function putBack(picked: string | null): DominoTap {
    return { picked: null, send: null, sound: picked === null ? null : 'undo' };
}

/** The targets a lifted tile lights on the line: both ends, or none. */
export function targetsOf(
    legal: RoomDominoLegal[] | null,
    picked: string | null,
): RoomDominoEnd[] {
    const ends = picked === null ? null : endsOf(legal, picked);

    return ends !== null && ends.length === 2 ? ends : [];
}

/** What a page of «Telefon 365» reads of a seat's own part: what it may play, together, and may not. */
export type Mine365 = Pick<RoomDomino365Mine, 'legal' | 'together' | 'barred'>;

/** A play of «Telefon 365» as it is posted (ADR 039 decision 9): `[tile]`, `[tile, end]`, or two to four doubles `[tile, end, tile, end …]` — the act schema's own path, never written by hand. */
export type PlayPath365 = Extract<RoomAct, { kind: 'play' }>['path'];

/** Why the tiles a seat holds may not go to an end they fit: one reason, or both at two ends. */
export type BarredWhy = 'five' | 'closing' | 'both';

/** What a tap did in «Telefon 365»: as `DominoTap`, and the tile whose barred end the line says why of (null: none). */
export type DominoTap365 = {
    picked: string | null;
    send: PlayPath365 | null;
    sound: 'undo' | null;
    reason: string | null;
};

/** A double ticked in the choice of several, at the end the listed play names for it. */
export type TickedDouble = { tile: string; end: RoomDomino365End };

/** The tiles `legal` offers in «Telefon 365»: lit, raised and strong. */
export function litTiles365(mine: Mine365 | null): Set<string> {
    return new Set((mine?.legal ?? []).map((play) => play.tile));
}

/** The ends a tile may take in «Telefon 365»: none for a hand's first tile, one to four; null for a tile `legal` does not offer. */
export function endsOf365(
    mine: Mine365 | null,
    tile: string,
): RoomDomino365End[] | null {
    return mine?.legal?.find((play) => play.tile === tile)?.ends ?? null;
}

/**
 * The tiles locked («qıfıl», ADR 039 decision 51): `barred` at every end
 * they fit, so `legal` offers them none. They stand unlit with a lock, and
 * a tap on one says why.
 */
export function lockedTiles(mine: Mine365 | null): Set<string> {
    const lit = litTiles365(mine);

    return new Set(
        (mine?.barred ?? [])
            .map((bar) => bar.tile)
            .filter((tile) => !lit.has(tile)),
    );
}

/** Why a tile may not go to an end it fits — the state's reasons for it, one or both —, or null when none is barred. */
export function barredWhy(
    mine: Mine365 | null,
    tile: string,
): BarredWhy | null {
    const whys = new Set(
        (mine?.barred ?? [])
            .filter((bar) => bar.tile === tile)
            .map((bar) => bar.why),
    );

    if (whys.size === 0) {
        return null;
    }

    return whys.size > 1 ? 'both' : [...whys][0];
}

/**
 * A tap on a tile of the hand in «Telefon 365»: a lit tile that opens the
 * hand, or fits one end and has no end barred, is posted at once; a lit
 * tile with more ends, or with a barred one, lifts — its targets on the
 * line, and the line saying why of the barred end —; a locked tile posts
 * nothing and puts the lifted tile back, and the line says why; any other
 * tile does nothing.
 */
export function tapTile365(
    mine: Mine365 | null,
    picked: string | null,
    tile: string,
): DominoTap365 {
    const ends = endsOf365(mine, tile);
    const barred = barredWhy(mine, tile) !== null;

    if (ends === null) {
        return barred
            ? { picked: null, send: null, sound: null, reason: tile }
            : { picked, send: null, sound: null, reason: null };
    }

    if (ends.length === 0) {
        return { picked: null, send: [tile], sound: null, reason: null };
    }

    if (ends.length === 1 && !barred) {
        return {
            picked: null,
            send: [tile, ends[0]],
            sound: null,
            reason: null,
        };
    }

    return {
        picked: tile,
        send: null,
        sound: null,
        reason: barred ? tile : null,
    };
}

/** A tap on an end's target while a tile is lifted: the tile at that end, when `legal` offers it there. */
export function tapTarget365(
    mine: Mine365 | null,
    picked: string | null,
    end: RoomDomino365End,
): DominoTap365 {
    if (picked === null || !(endsOf365(mine, picked) ?? []).includes(end)) {
        return { picked, send: null, sound: null, reason: null };
    }

    return { picked: null, send: [picked, end], sound: null, reason: null };
}

/** The targets a lifted tile lights on the line in «Telefon 365»: every end `legal` offers it — one, when it also has a barred end. */
export function targetsOf365(
    mine: Mine365 | null,
    picked: string | null,
): RoomDomino365End[] {
    return picked === null ? [] : (endsOf365(mine, picked) ?? []);
}

/** Whether the seat may lay several doubles at once: «Qoşaları birlikdə qoy» stands in the line (ADR 039 decision 52). */
export function togetherOffered(mine: Mine365 | null): boolean {
    return (mine?.together ?? []).length > 0;
}

/** Whether a listed play holds every double ticked, each at its end. */
function holds(
    play: { tile: string; end: RoomDomino365End }[],
    ticked: readonly TickedDouble[],
): boolean {
    return ticked.every((one) =>
        play.some((pair) => pair.tile === one.tile && pair.end === one.end),
    );
}

/**
 * The doubles lit while several are chosen: those of every play
 * `together` lists that holds each double ticked so far, and the ticked
 * ones, to be unticked. Every other tile is dimmed.
 */
export function togetherLit(
    mine: Mine365 | null,
    ticked: readonly TickedDouble[],
): Set<string> {
    return new Set([
        ...ticked.map((one) => one.tile),
        ...(mine?.together ?? [])
            .filter((play) => holds(play, ticked))
            .flat()
            .map((pair) => pair.tile),
    ]);
}

/**
 * A tap on a double while several are chosen: a ticked one is unticked;
 * another is ticked at the end the first listed play that holds it with
 * every double ticked names for it; a tile no such play holds does nothing.
 */
export function toggleDouble(
    mine: Mine365 | null,
    ticked: readonly TickedDouble[],
    tile: string,
): TickedDouble[] {
    if (ticked.some((one) => one.tile === tile)) {
        return ticked.filter((one) => one.tile !== tile);
    }

    const pair = (mine?.together ?? [])
        .filter((play) => holds(play, ticked))
        .flat()
        .find((one) => one.tile === tile);

    return pair === undefined
        ? [...ticked]
        : [...ticked, { tile: pair.tile, end: pair.end }];
}

/** A play of several doubles as it is posted: its two to four pairs one after another; null for any other count, which `together` never lists. */
function pairsPath(pairs: readonly TickedDouble[]): PlayPath365 | null {
    const [a, b, c, d] = pairs;

    switch (pairs.length) {
        case 2:
            return [a.tile, a.end, b.tile, b.end];
        case 3:
            return [a.tile, a.end, b.tile, b.end, c.tile, c.end];
        case 4:
            return [a.tile, a.end, b.tile, b.end, c.tile, c.end, d.tile, d.end];
        default:
            return null;
    }
}

/**
 * What «Göndər» posts: the play `together` lists that is exactly the
 * doubles ticked — its pairs one after another, in the state's order —;
 * null while the ticks are no listed play, and «Göndər» is disabled.
 */
export function togetherPath(
    mine: Mine365 | null,
    ticked: readonly TickedDouble[],
): PlayPath365 | null {
    const play = (mine?.together ?? []).find(
        (one) => one.length === ticked.length && holds(one, ticked),
    );

    return play === undefined ? null : pairsPath(play);
}
