import { viewerSeat } from '@/components/rooms/domino/turn';
import type {
    RoomDomino,
    RoomDomino365,
    RoomDominoPile,
    RoomDominoThrownWhy,
} from '@/rooms/contract';

/*
 * Tiles taken face down (docs/frontend.md rule 15 "Domino" → "Tiles taken
 * face down", ADR 038 decisions 108–131), the part that is pure: where a
 * place stands, which places a seat may tap and how many more, a tap at
 * the deal and at «Bazar», what a thrown deal says, which places a pile
 * lost between two states the page drew, and the seal's check — the one
 * hash a domino page computes (decision 127). Nothing here knows a tile
 * under a place that is not open, counts the pile beyond the state's
 * numbers or chooses a place: which places are free, whose a taken one
 * is, how many a seat takes (`seats[].tiles`, `pile.each`) and how many a
 * draw takes (`mine.draw.take`) are the state's.
 */

/** Either game's state, as the pile's parts read it: what the two shapes share. */
type PileDomino = RoomDomino | RoomDomino365;

/** A pile's places to a row (decision 108): place 1 at the top left, the same on every device. */
export const PILE_ACROSS = 7;

/** A place on a phone: a 44 × 44px button, 4px between (decision 125). */
export const PLACE_PX = 44;
export const PLACE_GAP_PX = 4;

/** The pile on a phone at 375 × 667: 28 places, seven to a row — 332 × 188px. */
export const PILE_PX = {
    width: PILE_ACROSS * PLACE_PX + (PILE_ACROSS - 1) * PLACE_GAP_PX,
    height: 4 * PLACE_PX + 3 * PLACE_GAP_PX,
} as const;

/** «Bazar»'s panel at its fullest: two rows of places (decision 126) — 92px. */
export const BONEYARD_ROWS_PX = 2 * PLACE_PX + PLACE_GAP_PX;

/** A place's row and column, each from 1: seven to a row, in the order of the numbers. */
export function placeCell(place: number): { row: number; column: number } {
    return {
        row: Math.floor((place - 1) / PILE_ACROSS) + 1,
        column: ((place - 1) % PILE_ACROSS) + 1,
    };
}

/** A list's cell, from 1, seven to a row: «Bazar»'s free places stand in the order of their numbers. */
export function listCell(index: number): { row: number; column: number } {
    return placeCell(index + 1);
}

/** Whether the pile lies to be taken from: the phase `deal`, before its flag and not thrown. */
export function dealing(domino: PileDomino): boolean {
    const pile = domino.pile;

    return (
        domino.phase === 'deal' &&
        pile !== null &&
        pile.until_ms !== null &&
        pile.thrown === null
    );
}

/**
 * How many more places the seat takes at the deal: `pile.each` less the
 * count the state gives it (`seats[].tiles`); 0 outside a deal that lies,
 * and for a viewer without a seat.
 */
export function stillToTake(domino: PileDomino, seat: number | null): number {
    const pile = domino.pile;

    if (seat === null || pile === null || !dealing(domino)) {
        return 0;
    }

    return Math.max(0, pile.each - (domino.seats[seat]?.tiles ?? pile.each));
}

/** The places posted at the deal that the state still shows free: the rest have been answered. */
export function stillPending(
    pile: Pick<RoomDominoPile, 'places'> | null,
    pending: readonly number[],
): number[] {
    if (pile === null) {
        return [];
    }

    return pending.filter((place) => pile.places[place - 1]?.by === null);
}

/** A place of the pile as a seat's phone draws it at the deal. */
export type DealPlace =
    | { place: number; kind: 'free'; tap: boolean }
    /** Posted, until the state answers: a `primary` ring. */
    | { place: number; kind: 'lifted' }
    | { place: number; kind: 'yours' }
    | { place: number; kind: 'taken'; by: number };

/**
 * The 28 places as the viewer's phone draws them at the deal (decision
 * 125): a free place a button while the seat may take more — never more
 * than it still needs, counting the places it posted —, a posted place
 * lifted until the state answers, its own a slot with `Check`, another
 * seat's a slot with that seat's letter. A watcher and the screen
 * (`seat` null) tap nothing.
 */
export function dealPlaces(
    domino: PileDomino,
    seat: number | null,
    pending: readonly number[],
): DealPlace[] {
    const pile = domino.pile;

    if (pile === null) {
        return [];
    }

    const waiting = stillPending(pile, pending);
    const room = stillToTake(domino, seat) - waiting.length;

    return pile.places.map((one): DealPlace => {
        if (one.by === null) {
            return waiting.includes(one.place)
                ? { place: one.place, kind: 'lifted' }
                : { place: one.place, kind: 'free', tap: room > 0 };
        }

        return one.by === seat
            ? { place: one.place, kind: 'yours' }
            : { place: one.place, kind: 'taken', by: one.by };
    });
}

/**
 * A tap on a place at the deal (decision 125): the place to post — a free
 * place, not posted already, while the seat may take more — or null.
 */
export function tapTake(
    domino: PileDomino,
    seat: number | null,
    pending: readonly number[],
    place: number,
): number | null {
    const drawn = dealPlaces(domino, seat, pending).find(
        (one) => one.place === place,
    );

    return drawn !== undefined && drawn.kind === 'free' && drawn.tap
        ? place
        : null;
}

/** Whether the deal calls the viewer (decision 125): its seat, played by its player, takes from the pile that lies. */
export function dealCalls(domino: PileDomino, viewer: string | null): boolean {
    const seat = viewerSeat(domino, viewer);

    return (
        seat !== null &&
        domino.seats[seat]?.standing === 'playing' &&
        stillToTake(domino, seat) > 0
    );
}

/** Whether the server took a place for the viewer's seat in the pile that lies (decision 113): «Vaxt bitdi — …». */
export function servedFor(domino: PileDomino, seat: number | null): boolean {
    return (
        seat !== null &&
        domino.pile !== null &&
        domino.pile.open === null &&
        domino.pile.places.some((one) => one.by === seat && one.stood_in)
    );
}

/** «Bazar»'s free places, in the order of their numbers: the places nobody took. */
export function freePlaces(pile: Pick<RoomDominoPile, 'places'>): number[] {
    return pile.places.filter((one) => one.by === null).map((one) => one.place);
}

/** How many places the viewer's draw takes (`mine.draw.take`), or null: it is not to draw. */
export function drawTake(domino: PileDomino): number | null {
    return domino.phase === 'play' ? (domino.mine?.draw?.take ?? null) : null;
}

/** What a tap in «Bazar»'s panel did: the place lifted, the places to post, the page's own sound. */
export type DrawTap = {
    lifted: number | null;
    send: number[] | null;
    sound: 'undo' | null;
};

/**
 * A tap on a place in «Bazar»'s panel (decision 126): where a draw takes
 * one, a free place posts; where it takes two, the first lifts it, a
 * second tap on it puts it back with `undo`, and another free place posts
 * both in the order tapped. A place that is not free does nothing.
 */
export function tapDraw(
    take: number | null,
    free: readonly number[],
    lifted: number | null,
    place: number,
): DrawTap {
    const still = lifted !== null && free.includes(lifted) ? lifted : null;

    if (take === null || !free.includes(place)) {
        return { lifted: still, send: null, sound: null };
    }

    if (take === 1) {
        return { lifted: null, send: [place], sound: null };
    }

    if (still === null) {
        return { lifted: place, send: null, sound: null };
    }

    if (still === place) {
        return { lifted: null, send: null, sound: 'undo' };
    }

    return { lifted: null, send: [still, place], sound: null };
}

/** What a seat's letter on a place is: the first letter of its name, as the name is written — never re-cased. */
export function firstLetter(name: string): string {
    return Array.from(name.trim())[0] ?? '';
}

/** One sentence of a thrown deal (decision 114), as a key and its values. */
export type ThrownWords = {
    key: string;
    params: Record<string, string | number>;
};

/** Why R4 (T2) threw the deal, a sentence a reason, each naming its seat. */
export function thrownWords(
    why: readonly RoomDominoThrownWhy[],
    nameOf: (seat: number) => string,
): ThrownWords[] {
    return why.map((one) =>
        'number' in one
            ? {
                  key: 'rooms.domino.pick.thrown_number',
                  params: { name: nameOf(one.seat), count: one.tiles },
              }
            : {
                  key: 'rooms.domino.pick.thrown_doubles',
                  params: { name: nameOf(one.seat), count: one.doubles },
              },
    );
}

/** The seats R4 names in a thrown deal: their places are lifted on the opened pile. */
export function thrownSeats(pile: RoomDominoPile | null): Set<number> {
    return new Set((pile?.thrown?.why ?? []).map((one) => one.seat));
}

/**
 * The places a pile lost between the state the page drew before and the
 * one it draws now (decision 128): free then and taken now, in the order
 * of their numbers, with who took them — however many acts lie between
 * the two; none from another pile, or without the one before.
 */
export function placesLeft(
    before: RoomDominoPile | null,
    now: RoomDominoPile | null,
): { place: number; by: number }[] {
    if (
        before === null ||
        now === null ||
        before.hand !== now.hand ||
        before.try !== now.try
    ) {
        return [];
    }

    return now.places.flatMap((one) => {
        const then = before.places[one.place - 1];

        return one.by !== null && then !== undefined && then.by === null
            ? [{ place: one.place, by: one.by }]
            : [];
    });
}

/** The seal as a page shows it while its pile lies: its first eight characters (decision 127). */
export function sealShort(seal: string): string {
    return seal.slice(0, 8);
}

/**
 * The opened text of an open pile (decision 118): the salt, then the 28
 * tiles in the order of the places, single spaces between, no line end.
 * Null while the pile lies.
 */
export function openedText(
    pile: Pick<RoomDominoPile, 'open' | 'places'> | null,
): string | null {
    if (pile === null || pile.open === null) {
        return null;
    }

    const tiles = pile.places.map((one) => one.tile);

    return tiles.some((tile) => tile === null)
        ? null
        : [pile.open.salt, ...tiles].join(' ');
}

/** What the device found of the seal: the same code, another, or nothing checked (no `crypto.subtle`). */
export type SealCheck = 'same' | 'differs' | 'unchecked';

/** A SHA-256 of a text as 64 lowercase hexadecimal characters. */
export type Digest = (text: string) => Promise<string>;

/**
 * The browser's SHA-256 of a text's UTF-8 bytes, as lowercase hex — or
 * null where the page has no `crypto.subtle` (a page opened without TLS on
 * a LAN), which then shows the code alone.
 */
export function browserDigest(): Digest | null {
    const subtle = globalThis.crypto?.subtle;

    if (subtle === undefined) {
        return null;
    }

    return async (text) => {
        const bytes = await subtle.digest(
            'SHA-256',
            new TextEncoder().encode(text),
        );

        return Array.from(new Uint8Array(bytes), (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
    };
}

/**
 * The seal's check (decision 127): the SHA-256 of the opened text the
 * device was sent, compared with the seal it was sent — the one thing a
 * domino page computes besides «101-ə qədər». `unchecked` without a
 * digest or an open pile; a digest that fails checks nothing.
 */
export async function checkSeal(
    pile: Pick<RoomDominoPile, 'open' | 'places' | 'seal'> | null,
    digest: Digest | null,
): Promise<SealCheck> {
    const text = openedText(pile);

    if (pile === null || text === null || digest === null) {
        return 'unchecked';
    }

    try {
        return (await digest(text)) === pile.seal ? 'same' : 'differs';
    } catch {
        return 'unchecked';
    }
}

/** What a page drew of a pile, to tell what changed in the next state it draws. */
export type PileSeen = {
    ply: number;
    phase: PileDomino['phase'];
    pile: RoomDominoPile | null;
};

/** What a page saw happen to the pile (decision 128): the places that left, and whether the deal stood. */
export type PileArrival = {
    /** One key a change, so a state drawn again flies nothing again. */
    key: string;
    leaving: { place: number; by: number }[];
    /** The deal the page drew stands now: the viewer's tiles turn face up. */
    stood: boolean;
};

/**
 * What the page saw happen to the pile between the state it drew before
 * and the one it draws now (decision 128): the places that left — however
 * many plies lie between, since takes come in bunches — and whether the
 * deal it drew stands now; null for a page opened on it, a state fetched
 * again, another pile or nothing that changed.
 */
export function pileArrival(
    before: PileSeen | null,
    now: PileSeen,
): PileArrival | null {
    if (
        before === null ||
        before.pile === null ||
        now.pile === null ||
        now.ply <= before.ply ||
        before.pile.hand !== now.pile.hand ||
        before.pile.try !== now.pile.try
    ) {
        return null;
    }

    const leaving = placesLeft(before.pile, now.pile);
    const stood = before.phase === 'deal' && now.phase !== 'deal';

    return leaving.length === 0 && !stood
        ? null
        : {
              key: `${now.pile.hand}.${now.pile.try}:${now.ply}`,
              leaving,
              stood,
          };
}
