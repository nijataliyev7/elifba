import {
    dealing,
    servedFor,
    stillToTake,
} from '@/components/rooms/domino/pile';
import { PHONE_PX } from '@/components/rooms/domino/stage';
import {
    turnSteps,
    viewerSeat,
    yourPlay,
} from '@/components/rooms/domino/turn';
import type { BarredWhy } from '@/components/rooms/domino/taps';
import type { StepsSince } from '@/components/rooms/domino/turn';
import type { RoomDomino, RoomDomino365 } from '@/rooms/contract';

/*
 * The line under a domino table (docs/frontend.md rule 15 "Domino" → "The
 * line under the table", "What happened by itself", "Whose turn it is"),
 * the part that is pure: its parts as keys with their icon, in the order
 * they are said. It reads the state alone — who is to move, who passed or
 * drew, a turn the server played — and the page's own taps; it judges
 * nothing.
 */

export type LineIcon =
    | 'hand'
    | 'hourglass'
    | 'bot'
    | 'eye'
    | 'flag'
    | 'alert'
    | 'lock';

export type LinePart = {
    /** What a new part is: a new one pops in. */
    id: string;
    key: string;
    params: Record<string, string | number>;
    icon: LineIcon;
    /** The seat's own turn: the band in the left side's deep colour. */
    band?: boolean;
    /** A play not taken: the wrong colour. */
    wrong?: boolean;
    /** The deal's seconds, drawn after the words: the wrong colour with `Timer` in the last five. */
    seconds?: number;
};

/** What the line reads beside the state: the page's taps and how it names a seat. */
export type LineInput = {
    viewer: string | null;
    /** A tile that fits both ends is lifted: «Ucu seçin…». */
    picking: boolean;
    /** The viewer's play was not taken. */
    failed: boolean;
    /** The server's seconds to the game's start, for the countdown. */
    seconds: number;
    /** The screen: nobody's device, so no «Oyunu izləyirsiniz». */
    screen?: boolean;
    nameOf: (seat: number) => string;
    /** «Telefon 365»: a tile the line says why of — a locked tile tapped, or a lifted tile with a barred end (`tapTile365()`, `barredWhy()`). */
    reason?: { tile: string; why: BarredWhy } | null;
    /** «Telefon 365»: how many doubles are ticked while several are chosen; null outside the choice. */
    ticked?: number | null;
    /** The server's seconds to the deal's flag (`pile.until_ms`), for the deal's band. */
    dealSeconds?: number;
    /** «Bazar»'s panel is open on the viewer's phone (ADR 038 decision 126). */
    boneyardOpen?: boolean;
};

/**
 * A line of words in the band on a phone when it holds two parts, in px:
 * the part said small (`text-xs`, `leading-[15px]`) — what the seat drew,
 * why a tile may not go to an end, a turn the server played — and the
 * band's own words (`text-sm`, `leading-4`).
 */
export const PHONE_LINE_PX = { small: 15, large: 16 } as const;

/**
 * How far the band grows over the felt on a phone when it holds two parts:
 * the part said small in two lines and the band's own words in one, less
 * the line's 44px — within the room under the viewer's chip's ring
 * (`PHONE_CHIP_PX.edge − PHONE_CHIP_PX.ring`), so it covers nothing of a
 * chip, its ring, a tile or a target.
 */
export const PHONE_BAND_GROWS_PX =
    2 * PHONE_LINE_PX.small + PHONE_LINE_PX.large - PHONE_PX.line;

/** How a phone draws the line's parts: each part's most lines, whether the band grows, and by how many px. */
export type PhoneLineRows = {
    parts: (1 | 2)[];
    grows: boolean;
    growth: number;
};

/**
 * How a phone draws the parts it shows (the last two; docs/frontend.md
 * rule 15 "Domino" → "The line under the table", "Telefon 365" → "Taps";
 * ADR 039 decision 51): one part in up to two lines, inside the line's
 * 44px; two parts in the seat's band — what it drew, why a tile may not go
 * to an end, a turn the server played, before the band's own words — the
 * part said small in up to two lines — never cut short beside «Geri» or
 * with the row to itself; beside a wider button («Qoşaları birlikdə qoy»,
 * «Tərəfdaşım açsın») it may still be —, the band's own words («Ucu
 * seçin…», «Sizin növbənizdir») in one, the band growing upward
 * from the line's bottom by `growth` px over the felt's bottom edge, short
 * of the viewer's chip and its ring, so the line keeps its 44px and the
 * table never moves; two parts outside the band (another seat's turn) one
 * line each, a long name cut.
 */
export function phoneLineRows(parts: readonly LinePart[]): PhoneLineRows {
    if (parts.length < 2) {
        return { parts: parts.map(() => 2), grows: false, growth: 0 };
    }

    if (!parts.some((part) => part.band === true)) {
        return { parts: parts.map(() => 1), grows: false, growth: 0 };
    }

    const lines = parts.map((part): 1 | 2 => (part.band === true ? 1 : 2));
    const tall = parts.reduce(
        (sum, part, index) =>
            sum +
            lines[index] *
                (part.band === true
                    ? PHONE_LINE_PX.large
                    : PHONE_LINE_PX.small),
        0,
    );

    return {
        parts: lines,
        grows: true,
        growth: Math.max(0, tall - PHONE_PX.line),
    };
}

/** Either game's state, as the line reads it: what the two shapes share. */
type LineDomino = RoomDomino | RoomDomino365;

/**
 * The line's parts, the most important last — a phone shows the last two:
 * in the countdown «Oyun :seconds saniyəyə başlayır»; for a watcher «Oyunu
 * izləyirsiniz» first; a turn the server played for a player; the viewer's
 * own pass; and whose turn it is — for the seat to move the band
 * «Sizin növbənizdir» (or at a hand's first tile «:tile ilə açın», «İstədiyiniz
 * daşla açın»), with what it drew or what its partner gave it before it;
 * «Ucu seçin…» while a tile is lifted; a play not taken in the wrong
 * colour. In «Telefon 365» also, before the band, why a tile may not go
 * to an end it fits, the tile named — with `Lock` —, and while several
 * doubles are chosen the band says how many are ticked.
 */
export function lineParts(domino: LineDomino, input: LineInput): LinePart[] {
    const seat = viewerSeat(domino, input.viewer);
    const parts: LinePart[] = [];

    if (seat === null && input.screen !== true) {
        parts.push({
            id: 'watching',
            key: 'rooms.domino.watching',
            params: {},
            icon: 'eye',
        });
    }

    if (domino.phase === 'countdown') {
        parts.push({
            id: 'starts',
            key: 'rooms.domino.starts_in',
            params: { seconds: input.seconds },
            icon: 'hourglass',
        });

        return parts;
    }

    if (domino.phase === 'deal') {
        return [...parts, ...dealParts(domino, seat, input)];
    }

    if (domino.phase !== 'play') {
        return parts;
    }

    const last = domino.last;

    // The server finished the viewer's deal at its flag: said until the hand's first act (ADR 038 decision 125).
    if (last === null && servedFor(domino, seat)) {
        parts.push({
            id: `for_you:${domino.hand.number}`,
            key: 'rooms.domino.pick.for_you',
            params: {},
            icon: 'bot',
        });
    }
    const lastPlayer =
        last === null ? null : (domino.seats[last.seat]?.player_id ?? null);

    if (last !== null && last.stood_in && lastPlayer !== null) {
        parts.push({
            id: `stood:${domino.ply}`,
            key: 'rooms.domino.stood_in',
            params: { name: input.nameOf(last.seat) },
            icon: 'bot',
        });
    }

    if (
        seat !== null &&
        last !== null &&
        last.then.some((step) => step.seat === seat && step.passed)
    ) {
        parts.push({
            id: `pass:${domino.ply}`,
            key: 'rooms.domino.pass_own',
            params: {},
            icon: 'flag',
        });
    }

    if (yourPlay(domino, input.viewer)) {
        const drew =
            last?.then.find((step) => step.seat === seat && step.drew > 0)
                ?.drew ?? 0;
        const take = domino.mine?.draw?.take ?? null;

        // To draw (ADR 038 decision 126): «Bazar» lit, then its places; a seat sent back again says so.
        if (take !== null) {
            parts.push({
                id: `draw:${domino.ply}`,
                key:
                    input.boneyardOpen !== true
                        ? 'rooms.domino.draw.open'
                        : drew > 0
                          ? 'rooms.domino.draw.more'
                          : 'rooms.domino.draw.pick',
                params: { count: take },
                icon: 'hand',
                band: true,
            });

            return parts;
        }

        if (drew > 0) {
            parts.push({
                id: `drew:${domino.ply}`,
                key: 'rooms.domino.drew_own',
                params: { count: drew },
                icon: 'hand',
            });
        } else if (last?.kind === 'yield') {
            parts.push({
                id: `yielded:${domino.ply}`,
                key: 'rooms.domino.yielded',
                params: {},
                icon: 'hand',
            });
        }

        if (input.reason !== undefined && input.reason !== null) {
            parts.push({
                id: `barred:${domino.ply}:${input.reason.tile}`,
                key: `rooms.domino.barred.${input.reason.why}`,
                params: { tile: input.reason.tile },
                icon: 'lock',
            });
        }

        const ticked = input.ticked ?? null;

        parts.push(
            input.failed
                ? {
                      id: `failed:${domino.ply}`,
                      key: 'rooms.domino.play_failed',
                      params: {},
                      icon: 'alert',
                      wrong: true,
                  }
                : ticked !== null
                  ? {
                        id: `ticked:${domino.ply}`,
                        key: 'rooms.domino.together.chosen',
                        params: { count: ticked },
                        icon: 'hand',
                        band: true,
                    }
                  : input.picking
                    ? {
                          id: `pick:${domino.ply}`,
                          key: 'rooms.domino.pick_end',
                          params: {},
                          icon: 'hand',
                          band: true,
                      }
                    : { ...yourTurnWords(domino), id: `turn:${domino.ply}` },
        );

        return parts;
    }

    const mover = domino.seats[domino.turn];

    // Another seat is to draw: every device says so while its hand reaches for «Bazar» (decisions 126, 132).
    if (domino.pile?.draw?.seat === domino.turn) {
        parts.push({
            id: `their_draw:${domino.turn}`,
            key: 'rooms.domino.draw.their',
            params: { name: input.nameOf(domino.turn) },
            icon:
                mover === undefined || mover.standing === 'playing'
                    ? 'hourglass'
                    : 'bot',
        });

        return parts;
    }

    parts.push({
        id: `their:${domino.turn}`,
        key: 'rooms.domino.their_turn',
        params: { name: input.nameOf(domino.turn) },
        icon:
            mover === undefined || mover.standing === 'playing'
                ? 'hourglass'
                : 'bot',
    });

    return parts;
}

/**
 * The line in a deal taken by hand (ADR 038 decision 125): for a seat
 * still short the band «Daş seçin (:count/:total)» with the deal's
 * seconds — both numbers the state's —; with its seven «Daşlarınız
 * hazırdır — başqaları seçir»; a watcher and the screen «Oyunçular daş
 * seçir»; after the flag «Vaxt bitdi — …» on the phone of a seat the
 * server finished for. A thrown deal says its reasons on the table.
 */
function dealParts(
    domino: Extract<LineDomino, { phase: 'deal' }>,
    seat: number | null,
    input: LineInput,
): LinePart[] {
    const pile = domino.pile;
    const key = `${pile.hand}.${pile.try}`;

    if (!dealing(domino)) {
        return [];
    }

    if (seat === null) {
        return [
            {
                id: `watching:${key}`,
                key: 'rooms.domino.pick.watching',
                params: {},
                icon: 'hourglass',
            },
        ];
    }

    const parts: LinePart[] = servedFor(domino, seat)
        ? [
              {
                  id: `for_you:${key}`,
                  key: 'rooms.domino.pick.for_you',
                  params: {},
                  icon: 'bot',
              },
          ]
        : [];

    if (stillToTake(domino, seat) > 0) {
        parts.push({
            id: `take:${key}`,
            key: 'rooms.domino.pick.take',
            params: {
                count: domino.seats[seat]?.tiles ?? 0,
                total: pile.each,
            },
            icon: 'hand',
            band: true,
            seconds: input.dealSeconds ?? 0,
        });

        return parts;
    }

    parts.push({
        id: `done:${key}`,
        key: 'rooms.domino.pick.done',
        params: {},
        icon: 'hourglass',
    });

    return parts;
}

/**
 * The band's words: «Sizin növbənizdir», and at a hand's first tile the
 * tile R6 or R7 opens with — the one play offered, when the hand opened
 * so — or «İstədiyiniz daşla açın» for a seat with the right (R8, R9).
 */
function yourTurnWords(
    domino: Extract<LineDomino, { phase: 'play' }>,
): Omit<LinePart, 'id'> {
    const legal = domino.mine?.legal ?? null;
    const first = domino.line.length === 0;
    // R6, R7; and in «Telefon 365» T3's `3-2` and `0-0` too (ADR 039 decision 18).
    const forced =
        domino.hand.why === 'lowest_double' ||
        domino.hand.why === 'lowest_tile' ||
        domino.hand.why === 'three_two' ||
        domino.hand.why === 'blank_double';

    if (first && forced && legal !== null && legal.length === 1) {
        return {
            key: 'rooms.domino.open_with',
            params: { tile: legal[0].tile },
            icon: 'hand',
            band: true,
        };
    }

    return {
        key: first ? 'rooms.domino.open_any' : 'rooms.domino.your_turn',
        params: {},
        icon: 'hand',
        band: true,
    };
}

/**
 * When the seat to move's turn begins, ms after its moment began: after
 * the steps that came before it (`turnSteps()`), so the band pops in, as
 * `turn` sounds, when the last step ends.
 */
export function turnBeginsAt(
    domino: Pick<RoomDomino, 'last'> &
        Partial<Pick<RoomDomino, 'ply' | 'hand'>>,
    since: StepsSince | null = null,
): number {
    return turnSteps(domino, since).ends;
}
