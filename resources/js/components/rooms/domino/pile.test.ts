import { describe, expect, it } from 'vite-plus/test';
import { RoomState } from '@/rooms/contract';
import type { RoomDomino, RoomDominoPile } from '@/rooms/contract';
import { domino101 } from '@/components/rooms/domino/variant';
import {
    BONEYARD_ROWS_PX,
    browserDigest,
    checkSeal,
    dealCalls,
    dealPlaces,
    dealing,
    drawTake,
    firstLetter,
    freePlaces,
    listCell,
    openedText,
    pileArrival,
    PILE_ACROSS,
    PILE_PX,
    PLACE_GAP_PX,
    PLACE_PX,
    placeCell,
    placesLeft,
    sealShort,
    servedFor,
    stillPending,
    stillToTake,
    tapDraw,
    tapTake,
    thrownSeats,
    thrownWords,
} from './pile';
import { chainBox, PHONE_CHIP_ROW, phoneTable } from './stage';

/*
 * Tiles taken face down, the pure part (docs/frontend.md rule 15 "Domino"
 * → "Tiles taken face down", ADR 038 decisions 125–128, 131's
 * `pile.test.ts`): which places are buttons and how many more a seat may
 * tap, a tap pending, taken by the viewer or lost to another, a draw's two
 * taps and a place put back, the places a pile lost between two states,
 * and the opened text and the seal's check against a known vector — held
 * on the `state.domino.pick.*` fixtures the server built from rows.
 */
const fixtures = import.meta.glob<unknown>(
    '../../../../../tests/Fixtures/rooms/state.domino.pick.*.json',
    { eager: true, import: 'default' },
);

function state(name: string) {
    return RoomState.parse(
        fixtures[
            `../../../../../tests/Fixtures/rooms/state.domino.pick.${name}.json`
        ],
    );
}

function domino(name: string): RoomDomino {
    const found = domino101(state(name));

    if (found === null) {
        throw new Error(`${name} has no domino`);
    }

    return found;
}

function pile(name: string): RoomDominoPile {
    const found = domino(name).pile;

    if (found === null) {
        throw new Error(`${name} has no pile`);
    }

    return found;
}

/** The fixture with the places named freed: the state a page drew before they were taken. */
function freed(source: RoomDominoPile, places: number[]): RoomDominoPile {
    return {
        ...source,
        places: source.places.map((one) =>
            places.includes(one.place)
                ? { ...one, by: null, stood_in: false }
                : one,
        ),
    };
}

describe('where a place stands', () => {
    it('lays the 28 places seven to a row from the top left, the same on every device', () => {
        expect(placeCell(1)).toEqual({ row: 1, column: 1 });
        expect(placeCell(7)).toEqual({ row: 1, column: 7 });
        expect(placeCell(8)).toEqual({ row: 2, column: 1 });
        expect(placeCell(28)).toEqual({ row: 4, column: 7 });
        expect(listCell(0)).toEqual({ row: 1, column: 1 });
        expect(listCell(9)).toEqual({ row: 2, column: 3 });
    });

    it('fits the pile of 44px places inside the felt at 375 × 667 and 647, and «Bazar»’s panel in two rows', () => {
        // Decision 125: 28 places of 44px, 4px apart, and the seal's 11px line under them, between the chips'
        // rows of the felt the table draws (`chainBox()`, 359px wide at 375) — taken from the table's own geometry.
        expect(PILE_PX).toEqual({ width: 332, height: 188 });
        const SEAL_LINE_PX = 11;

        for (const height of [667, 647]) {
            const area = chainBox(359, phoneTable(height), [], false);

            expect(area.top, `${height}`).toBe(PHONE_CHIP_ROW);
            expect(area.width, `${height}`).toBeGreaterThanOrEqual(
                PILE_PX.width,
            );
            expect(area.height, `${height}`).toBeGreaterThanOrEqual(
                PILE_PX.height + PLACE_GAP_PX + SEAL_LINE_PX,
            );
        }

        // «Bazar» holds at most the 14 places a table of two leaves: two rows of seven (decision 126), and its
        // panel — 8px, the rows, 4px, the seal's line and 6px — leaves the top chips' row clear at 647.
        expect(Math.ceil((28 - 2 * 7) / PILE_ACROSS)).toBe(2);
        expect(BONEYARD_ROWS_PX).toBe(2 * PLACE_PX + PLACE_GAP_PX);
        expect(8 + BONEYARD_ROWS_PX + 4 + SEAL_LINE_PX + 6).toBeLessThanOrEqual(
            phoneTable(647) - PHONE_CHIP_ROW,
        );
    });
});

describe('the deal on a seat’s phone', () => {
    it('makes every free place a button while the seat may take more, its own and another’s a slot', () => {
        const deal = domino('deal');
        const seat = deal.mine?.seat ?? null;
        const places = dealPlaces(deal, seat, []);

        expect(seat).toBe(1);
        expect(dealing(deal)).toBe(true);
        expect(stillToTake(deal, seat)).toBe(4);
        expect(places).toHaveLength(28);
        expect(
            places
                .filter((one) => one.kind === 'yours')
                .map((one) => one.place),
        ).toEqual([8, 9, 10]);
        expect(places.find((one) => one.place === 1)).toEqual({
            place: 1,
            kind: 'taken',
            by: 0,
        });
        expect(
            places.filter((one) => one.kind === 'free' && one.tap),
        ).toHaveLength(18);
        expect(
            dealCalls(
                deal,
                deal.mine === null ? null : state('deal').me.player_id,
            ),
        ).toBe(true);
    });

    it('lets a seat tap no more places than it still needs, counting those it posted', () => {
        const deal = domino('deal');
        const pending = [4, 5, 6, 7];
        const places = dealPlaces(deal, 1, pending);

        expect(
            places
                .filter((one) => one.kind === 'lifted')
                .map((one) => one.place),
        ).toEqual(pending);
        expect(places.some((one) => one.kind === 'free' && one.tap)).toBe(
            false,
        );
        expect(tapTake(deal, 1, pending, 11)).toBeNull();
        expect(tapTake(deal, 1, [4, 5, 6], 11)).toBe(11);
        // A place posted already, taken, the viewer's own or out of the pile posts nothing.
        expect(tapTake(deal, 1, [4], 4)).toBeNull();
        expect(tapTake(deal, 1, [], 1)).toBeNull();
        expect(tapTake(deal, 1, [], 8)).toBeNull();
        expect(tapTake(deal, 1, [], 29)).toBeNull();
    });

    it('drops a posted place once the state answers: taken by the viewer, or lost to another seat', () => {
        const deal = domino('deal');

        // 8 is the viewer's now, 1 another seat's — the slot shows whose, and nothing is said; 4 still waits.
        expect(stillPending(deal.pile, [8, 1, 4])).toEqual([4]);
        expect(
            dealPlaces(deal, 1, [8, 1, 4]).find((one) => one.place === 1),
        ).toEqual({ place: 1, kind: 'taken', by: 0 });
        expect(stillPending(null, [4])).toEqual([]);
    });

    it('taps nothing for a seat with its seven, a watcher or the screen, and calls only a seat still short', () => {
        const done = domino('deal.done');

        expect(stillToTake(done, 1)).toBe(0);
        expect(
            dealPlaces(done, 1, []).some(
                (one) => one.kind === 'free' && one.tap,
            ),
        ).toBe(false);
        expect(dealCalls(done, state('deal.done').me.player_id)).toBe(false);

        const watch = domino('deal.watch');

        expect(watch.mine).toBeNull();
        expect(
            dealPlaces(watch, null, []).some(
                (one) => one.kind === 'free' && one.tap,
            ),
        ).toBe(false);
        expect(dealCalls(watch, state('deal.watch').me.player_id)).toBe(false);
        expect(stillToTake(domino('play'), 0)).toBe(0);
    });

    it('says the server finished a seat’s deal only while its pile lies, from the state’s `stood_in`', () => {
        const deal = domino('deal');
        const served = {
            ...deal,
            pile: {
                ...pile('deal'),
                places: pile('deal').places.map((one) =>
                    one.place === 10 ? { ...one, stood_in: true } : one,
                ),
            },
        } as RoomDomino;

        expect(servedFor(deal, 1)).toBe(false);
        expect(servedFor(served, 1)).toBe(true);
        expect(servedFor(served, 0)).toBe(false);
        expect(servedFor(served, null)).toBe(false);
    });

    it('draws no tile of a place: a tile put in a free place by mistake never reaches what a page draws', () => {
        const deal = domino('deal');
        const leaked = {
            ...deal,
            pile: {
                ...pile('deal'),
                places: pile('deal').places.map((one) =>
                    one.by === null ? { ...one, tile: '6-6' } : one,
                ),
            },
        } as RoomDomino;

        expect(JSON.stringify(dealPlaces(leaked, 1, [4]))).not.toContain('6-6');
    });
});

describe('«Bazar»', () => {
    it('takes as many places as the state says, from the free ones in the order of their numbers', () => {
        const drawing = domino('drawing');

        expect(drawTake(drawing)).toBe(2);
        expect(drawTake(domino('drawing.watch'))).toBeNull();
        expect(drawTake(domino('deal'))).toBeNull();
        expect(drawTake(domino('drew'))).toBeNull();
        expect(freePlaces(pile('drawing'))).toEqual([
            19, 20, 21, 22, 23, 24, 25, 26, 27, 28,
        ]);
        expect(freePlaces(pile('drawing'))).toHaveLength(
            drawing.boneyard.tiles,
        );
    });

    it('lifts the first of two, puts it back with `undo` when tapped again, and posts both in the order tapped', () => {
        const free = freePlaces(pile('drawing'));

        expect(tapDraw(2, free, null, 23)).toEqual({
            lifted: 23,
            send: null,
            sound: null,
        });
        expect(tapDraw(2, free, 23, 23)).toEqual({
            lifted: null,
            send: null,
            sound: 'undo',
        });
        expect(tapDraw(2, free, 23, 20)).toEqual({
            lifted: null,
            send: [23, 20],
            sound: null,
        });
    });

    it('posts one place at once where a draw takes one, and does nothing for a place that is not free', () => {
        const free = freePlaces(pile('drawing'));

        expect(tapDraw(1, free, null, 28)).toEqual({
            lifted: null,
            send: [28],
            sound: null,
        });
        expect(tapDraw(2, free, 23, 5)).toEqual({
            lifted: 23,
            send: null,
            sound: null,
        });
        expect(tapDraw(null, free, null, 23)).toEqual({
            lifted: null,
            send: null,
            sound: null,
        });
        // A lifted place another seat took meanwhile is lifted no more.
        expect(tapDraw(2, [20, 21], 23, 5).lifted).toBeNull();
    });
});

describe('a thrown deal', () => {
    it('names the seat R4 names, with its doubles or its tiles of one number, and lifts its places', () => {
        const thrown = pile('thrown');
        const nameOf = (seat: number) => `seat${seat}`;

        expect(dealing(domino('thrown'))).toBe(false);
        expect(thrownWords(thrown.thrown?.why ?? [], nameOf)).toEqual([
            {
                key: 'rooms.domino.pick.thrown_doubles',
                params: { name: 'seat0', count: 5 },
            },
        ]);
        expect(thrownWords([{ seat: 1, number: 4, tiles: 6 }], nameOf)).toEqual(
            [
                {
                    key: 'rooms.domino.pick.thrown_number',
                    params: { name: 'seat1', count: 6 },
                },
            ],
        );
        expect([...thrownSeats(thrown)]).toEqual([0]);
        expect(thrownSeats(null).size).toBe(0);
    });
});

describe('what a page saw the pile lose', () => {
    it('gives the places taken between two states of one pile, however many plies lie between, with who took them', () => {
        const now = pile('deal');
        const before = freed(now, [3, 10, 23]);

        expect(placesLeft(before, now)).toEqual([
            { place: 3, by: 0 },
            { place: 10, by: 1 },
            { place: 23, by: 3 },
        ]);
        expect(
            pileArrival(
                { ply: 7, phase: 'deal', pile: before },
                { ply: 10, phase: 'deal', pile: now },
            ),
        ).toEqual({
            key: '1.0:10',
            leaving: [
                { place: 3, by: 0 },
                { place: 10, by: 1 },
                { place: 23, by: 3 },
            ],
            stood: false,
        });
    });

    it('sees nothing on a page opened on it, a state fetched again, another pile or another try', () => {
        const now = pile('deal');
        const before = freed(now, [3]);

        expect(
            pileArrival(null, { ply: 10, phase: 'deal', pile: now }),
        ).toBeNull();
        expect(
            pileArrival(
                { ply: 10, phase: 'deal', pile: before },
                { ply: 10, phase: 'deal', pile: now },
            ),
        ).toBeNull();
        expect(
            pileArrival(
                { ply: 9, phase: 'deal', pile: { ...before, try: 1 } },
                { ply: 10, phase: 'deal', pile: now },
            ),
        ).toBeNull();
        expect(placesLeft({ ...before, hand: 2 }, now)).toEqual([]);
        expect(
            pileArrival(
                { ply: 9, phase: 'deal', pile: now },
                { ply: 10, phase: 'deal', pile: now },
            ),
        ).toBeNull();
    });

    it('tells the deal that stood, and the places a draw took', () => {
        const play = pile('play');

        expect(
            pileArrival(
                { ply: 14, phase: 'deal', pile: freed(play, [7, 14]) },
                { ply: 16, phase: 'play', pile: play },
            ),
        ).toEqual({
            key: '1.0:16',
            leaving: [
                { place: 7, by: 0 },
                { place: 14, by: 1 },
            ],
            stood: true,
        });
        expect(
            pileArrival(
                { ply: 29, phase: 'play', pile: pile('drawing') },
                { ply: 30, phase: 'play', pile: pile('drew') },
            ),
        ).toEqual({
            key: '1.0:30',
            leaving: [
                { place: 19, by: 1 },
                { place: 20, by: 1 },
            ],
            stood: false,
        });
    });
});

describe('the seal and the opened pile', () => {
    it('shows the seal’s first eight characters while the pile lies', () => {
        expect(sealShort(pile('deal').seal)).toBe('f12d3a50');
    });

    it('opens the text as the salt, then the 28 tiles in the order of the places, single spaces, no line end', () => {
        const sheet = pile('sheet');
        const text = openedText(sheet);

        expect(text).not.toBeNull();
        expect(text?.split(' ')).toHaveLength(29);
        expect(text?.startsWith(`${sheet.open?.salt} 4-2 5-5 6-3`)).toBe(true);
        expect(text).not.toContain('\n');
        expect(openedText(pile('deal'))).toBeNull();
        expect(openedText(null)).toBeNull();
    });

    it('computes SHA-256 as the known vector, and finds the opened text to be the seal', async () => {
        const digest = browserDigest();

        expect(digest).not.toBeNull();
        expect(await digest?.('abc')).toBe(
            'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
        );
        expect(await checkSeal(pile('sheet'), digest)).toBe('same');
        expect(await checkSeal(pile('thrown'), digest)).toBe('same');
        expect(await checkSeal(pile('stopped'), digest)).toBe('same');
    });

    it('says the codes differ for a tile changed, and checks nothing without `crypto.subtle` or an open pile', async () => {
        const sheet = pile('sheet');
        const changed = {
            ...sheet,
            places: sheet.places.map((one) =>
                one.place === 1 ? { ...one, tile: '6-6' } : one,
            ),
        };

        expect(await checkSeal(changed, browserDigest())).toBe('differs');
        expect(await checkSeal(sheet, null)).toBe('unchecked');
        expect(await checkSeal(pile('deal'), browserDigest())).toBe(
            'unchecked',
        );
        expect(
            await checkSeal(sheet, () => Promise.reject(new Error('no'))),
        ).toBe('unchecked');
    });
});

describe('a seat’s letter', () => {
    it('is the first letter of the name as it is written, never re-cased', () => {
        expect(firstLetter('İlkin')).toBe('İ');
        expect(firstLetter('ılğım')).toBe('ı');
        expect(firstLetter(' Aygün')).toBe('A');
        expect(firstLetter('')).toBe('');
    });
});
