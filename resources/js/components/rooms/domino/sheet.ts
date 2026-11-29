import type {
    RoomDomino,
    RoomDomino365,
    RoomDomino365LedgerLine,
    RoomLedgerLine,
} from '@/rooms/contract';

/*
 * A hand's sheet on a page (docs/frontend.md rule 15 "Domino" → "The
 * sheet", ADR 038 decision 49), the part that is pure: the sheet's
 * sentences as keys and the state's numbers, in its order. Nothing here
 * counts a pip, a line of the account or a balance: each number is the
 * sheet's or the side's, and a page writes none of its own — but how far
 * a balance stands from the target.
 */

/** A sentence of the sheet: its key and what fills it. */
export type SheetWords = {
    key: string;
    params: Record<string, string | number>;
};

/** A line of the account, as the sheet says it: beside its side's mark, burnt in words with `Flame`. */
export type SheetLine = SheetWords & {
    side: number | null;
    line: RoomLedgerLine;
    burnt: boolean;
};

export type SheetView = {
    hand: number;
    /** How the hand ended: «Əli :name bitirdi», «Əl bağlandı», «Əl bərabər bağlandı», «Cavab yoxdur — …». */
    how: SheetWords;
    /** Every seat's tiles left, face up, and their count by R16, as the sheet has them. */
    left: { seat: number; tiles: string[]; pips: number; loneBlank: boolean }[];
    /** Each side's count, in a blocked or tied hand; null otherwise. */
    counts: { side: number; pips: number }[] | null;
    /** Why a blocked hand was won: «Az xal qalan tərəf udur: 24 < 36». */
    lower: SheetWords | null;
    lines: SheetLine[];
    /** Who opens the next hand and why; null once the game is over (ADR 038 decision 66). */
    next: SheetWords | null;
    /** When the next hand is dealt; null once the game is over. */
    until: number | null;
};

/** The lines that say an amount burnt: in words, never a colour alone. */
const BURNT: ReadonlySet<RoomLedgerLine> = new Set([
    'burnt_rival',
    'burnt_third',
    'bank_burnt',
]);

/** What the sheets of both games share, as the parts of either read it. */
type SharedSheet = {
    hand: number;
    ending: NonNullable<RoomDomino['sheet']>['ending'];
    by: number;
    winner: number | null;
    left: { seat: number; tiles: string[]; pips: number }[];
    counts: { side: number; pips: number }[];
    next: { seat: number | null; why: string } | null;
    until_ms: number | null;
};

/** The parts of a sheet both games draw: how the hand ended, the tiles left, a blocked hand's counts and why it was won, who opens next. */
function sheetParts(
    sheet: SharedSheet,
    nameOf: (seat: number) => string,
): Omit<SheetView, 'lines'> {
    const how: SheetWords =
        sheet.ending === 'finished'
            ? {
                  key: 'rooms.domino.sheet.finished',
                  params: { name: nameOf(sheet.by) },
              }
            : { key: `rooms.domino.sheet.${sheet.ending}`, params: {} };
    const counted = sheet.ending === 'blocked' || sheet.ending === 'tied';
    const winner =
        sheet.winner === null
            ? undefined
            : sheet.counts.find((count) => count.side === sheet.winner);
    const others = sheet.counts.filter((count) => count.side !== sheet.winner);
    const lower =
        sheet.ending === 'blocked' && winner !== undefined && others.length > 0
            ? {
                  key: 'rooms.domino.sheet.lower',
                  params: {
                      low: winner.pips,
                      high: Math.min(...others.map((count) => count.pips)),
                  },
              }
            : null;

    return {
        hand: sheet.hand,
        how,
        left: sheet.left.map((seat) => ({
            ...seat,
            loneBlank: seat.tiles.length === 1 && seat.tiles[0] === '0-0',
        })),
        counts: counted ? sheet.counts : null,
        lower,
        next:
            sheet.next === null
                ? null
                : sheet.next.seat === null
                  ? { key: 'rooms.domino.sheet.next_double', params: {} }
                  : {
                        key: 'rooms.domino.sheet.next',
                        params: {
                            name: nameOf(sheet.next.seat),
                            why: `rooms.domino.sheet.why.${sheet.next.why}`,
                        },
                    },
        until: sheet.until_ms,
    };
}

/**
 * The sheet of the hand that ended, or null outside a pause and an end
 * with its last hand's sheet. `nameOf` names a seat — a player, or the
 * computer — as the page names it.
 */
export function sheetView(
    domino: Pick<RoomDomino, 'sheet'>,
    nameOf: (seat: number) => string,
): SheetView | null {
    const sheet = domino.sheet;

    if (sheet === null) {
        return null;
    }

    return {
        ...sheetParts(sheet, nameOf),
        lines: sheet.lines.map((line) => ({
            key: `rooms.domino.sheet.line.${line.line}`,
            params: { count: line.points },
            side: line.side,
            line: line.line,
            burnt: BURNT.has(line.line),
        })),
    };
}

/** How far a side's balance stands from the target: «101-ə qədər: :count», never below 0. */
export function toTarget(balance: number, target: number): number {
    return Math.max(0, target - balance);
}

/** A line of «Telefon 365»'s account, as the sheet says it, beside its side's mark — or none, for the pot. */
export type SheetLine365 = SheetWords & {
    side: number | null;
    line: RoomDomino365LedgerLine;
};

export type SheetView365 = Omit<SheetView, 'lines'> & {
    /** What each side was written from the ends in the hand, in the order of the sides: «Yerdən: 35 : 20». */
    scored: SheetWords;
    /** The bonus and the pips it was rounded up from: «Əldən: 12 → 15»; null for a tied or a void hand, or a bonus of 0. */
    bonus: SheetWords | null;
    lines: SheetLine365[];
};

/**
 * The sheet of a hand of «Telefon 365» that ended (docs/frontend.md rule
 * 15 "Telefon 365" → "The sheet", ADR 039 decisions 18, 45 and 56), or null
 * outside a pause and an end with its last hand's sheet — a knockout has
 * none. «101»'s parts — how it ended, every seat's tiles left, a blocked
 * hand's counts and why it was won, who opens next — and its own: each
 * side's points from the ends, the bonus with its rounding in the state's
 * numbers (`pips` → `gain`, decision 45: a page sums nothing), and the
 * account's lines — the bonus written, the pot taken or added, what the
 * 300 line kept. With `sideNameOf` each side's points from the ends are
 * said with its name («Yerdən: Rəşad 35 · Aygün 20»), so three and four
 * sides are told apart.
 */
export function sheetView365(
    domino: Pick<RoomDomino365, 'sheet'>,
    nameOf: (seat: number) => string,
    sideNameOf?: (side: number) => string,
): SheetView365 | null {
    const sheet = domino.sheet;

    if (sheet === null) {
        return null;
    }

    const won = sheet.ending === 'finished' || sheet.ending === 'blocked';

    return {
        ...sheetParts(sheet, nameOf),
        scored: {
            key: 'rooms.domino.sheet.scored',
            params: {
                counts:
                    sideNameOf === undefined
                        ? sheet.scored.map((row) => row.points).join(' : ')
                        : sheet.scored
                              .map(
                                  (row) =>
                                      `${sideNameOf(row.side)} ${row.points}`,
                              )
                              .join(' · '),
            },
        },
        bonus:
            won && sheet.gain > 0
                ? {
                      key: 'rooms.domino.sheet.bonus',
                      params: { pips: sheet.pips, gain: sheet.gain },
                  }
                : null,
        lines: sheet.lines.map((line) => ({
            key: `rooms.domino.sheet.line_365.${line.line}`,
            params: { count: line.points },
            side: line.side,
            line: line.line,
        })),
    };
}
