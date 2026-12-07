import { describe, expect, expectTypeOf, it } from 'vite-plus/test';
import { finalDelay, finalRows } from '@/components/rooms/final';
import {
    rivalPair,
    stripChange,
    stripMoment,
    stripRows,
    throwRows,
} from '@/components/rooms/rivalry';
import { readyCallAt, roomCues } from '@/components/rooms/sound-cues';
import type { RoomCue } from '@/components/rooms/sound-cues';
import { RoomAct, RoomState } from '@/rooms/contract';
import type { RoomDomino365, RoomState as State } from '@/rooms/contract';
import type { RoomSpeaker } from '@/rooms/sound';
import {
    lineParts,
    PHONE_BAND_GROWS_PX,
    PHONE_LINE_PX,
    phoneLineRows,
} from './line';
import type { LineInput } from './line';
import {
    KNOCKOUT_MS,
    knockoutOf,
    POINTS_MS,
    scoredPlay,
    stripMovesAt,
} from './points';
import { sheetView365 } from './sheet';
import { PHONE_CHIP_PX, PHONE_PX } from './stage';
import { balanceChanges365, sideKey } from './sides';
import {
    barredWhy,
    litTiles365,
    lockedTiles,
    putBack,
    tapTarget365,
    tapTile365,
    targetsOf365,
    togetherLit,
    togetherOffered,
    togetherPath,
    toggleDouble,
} from './taps';
import type { Mine365, PlayPath365, TickedDouble } from './taps';
import { PLAY_LANDS_MS, STEP_MS, stepCounts365, turnSteps365 } from './turn';
import { domino101, domino365, eitherDomino } from './variant';
import drawingFixture from '../../../../../tests/Fixtures/rooms/state.domino365.pick.drawing.json';

/*
 * «Telefon 365»'s pages, the part that is pure (docs/frontend.md rule 15
 * "Telefon 365", ADR 039 decisions 47–57), on all fourteen
 * `state.domino365.*` fixtures: the taps over `legal`, `together` and
 * `barred` alone, the lock and the choice of doubles; a play of several
 * doubles one step; the points' label and the knockout's stamp; the strip,
 * its change and its moment; the sheet in the state's numbers; the line's
 * parts; and the cues — «101»'s, and the owner's six at their moments
 * (ADR 039 decision 68; each of them in `sound-cues.test.ts`) —, the final
 * after a knockout's stamp. Nothing here sums, scores or judges.
 */

// A game taken by hand (`*.pick.*`, Y13) is drawn from Y14 (ADR 038 decision 131).
const fixtures = import.meta.glob<unknown>(
    [
        '../../../../../tests/Fixtures/rooms/state.domino365.*.json',
        '!../../../../../tests/Fixtures/rooms/state.domino365.pick.*.json',
    ],
    { eager: true, import: 'default' },
);

const NAMES = [
    'chosen',
    'countdown',
    'play',
    'doubles',
    'watch',
    'screen',
    'barred',
    'sheet.finished',
    'sheet.capped',
    'sheet.tied',
    'over',
    'double',
    'knockout',
    'stopped',
] as const;

type Name = (typeof NAMES)[number];

function state(name: Name): State {
    return RoomState.parse(
        fixtures[
            `../../../../../tests/Fixtures/rooms/state.domino365.${name}.json`
        ],
    );
}

function domino(name: Name): RoomDomino365 {
    const found = domino365(state(name));

    if (found === null) {
        throw new Error(`state.domino365.${name} holds no game`);
    }

    return found;
}

/** The fixtures that hold a game: all but the room's choice before its first. */
const GAMES = NAMES.filter((name) => name !== 'chosen');

const nameOf = (seat: number) => `seat ${seat}`;

describe('which domino game a state of «Telefon 365» holds', () => {
    it('is «Telefon 365» in each of the fourteen fixtures, never «101»', () => {
        expect(Object.keys(fixtures)).toHaveLength(14);

        for (const name of NAMES) {
            const parsed = state(name);

            expect(domino101(parsed), name).toBeNull();
            expect(eitherDomino(parsed), name).toBe(domino365(parsed));
            expect(domino365(parsed) === null, name).toBe(name === 'chosen');
        }
    });
});

describe('the taps of «Telefon 365» (ADR 039 decisions 51 and 52)', () => {
    it('lights what `legal` offers and nothing else, and does nothing outside the seat’s turn', () => {
        for (const name of GAMES) {
            const mine = domino(name).mine;
            const lit = litTiles365(mine);

            expect([...lit], name).toEqual(
                (mine?.legal ?? []).map((play) => play.tile),
            );

            for (const tile of mine?.tiles ?? []) {
                const tap = tapTile365(mine, null, tile);

                if (!lit.has(tile)) {
                    expect(tap.send, `${name} ${tile}`).toBeNull();
                    expect(tap.picked, `${name} ${tile}`).toBeNull();
                }

                if (tap.send !== null) {
                    // A tile posted at once is one `legal` offers, at its one end.
                    const ends = mine?.legal?.find(
                        (play) => play.tile === tile,
                    )?.ends;

                    expect(tap.send, `${name} ${tile}`).toEqual([
                        tile,
                        ...(ends ?? []),
                    ]);
                    expect(barredWhy(mine, tile), `${name} ${tile}`).toBeNull();
                }
            }
        }
    });

    it('posts a tile with one end at once, lifts one with several, and puts it back with `undo`', () => {
        const mine = domino('play').mine;

        // `5-3` may go to `left` alone.
        expect(tapTile365(mine, null, '5-3')).toEqual({
            picked: null,
            send: ['5-3', 'left'],
            sound: null,
            reason: null,
        });
        // `6-1` fits no end: nothing.
        expect(tapTile365(mine, null, '6-1')).toEqual({
            picked: null,
            send: null,
            sound: null,
            reason: null,
        });
        expect(putBack('5-3')).toEqual({
            picked: null,
            send: null,
            sound: 'undo',
        });
    });

    it('lifts a lit tile with a barred end, its targets at the ends it may take and the line saying why', () => {
        const mine = domino('barred').mine;

        // `6-5` may go `right` or `up` — `down` is `up`'s alike — and is barred at `left`: closing.
        expect(tapTile365(mine, null, '6-5')).toEqual({
            picked: '6-5',
            send: null,
            sound: null,
            reason: '6-5',
        });
        expect(targetsOf365(mine, '6-5')).toEqual(['right', 'up']);
        expect(barredWhy(mine, '6-5')).toBe('closing');
        expect(lockedTiles(mine)).toEqual(new Set());
        expect(tapTarget365(mine, '6-5', 'up')).toEqual({
            picked: null,
            send: ['6-5', 'up'],
            sound: null,
            reason: null,
        });
        // The barred end is no target.
        expect(tapTarget365(mine, '6-5', 'left').send).toBeNull();
        expect(tapTarget365(mine, '6-5', 'down').send).toBeNull();
        // Even with one end left, a tile with a barred end lifts.
        const one: Mine365 = {
            legal: [{ tile: '6-5', ends: ['right'] }],
            together: null,
            barred: [{ tile: '6-5', end: 'left', why: 'closing' }],
        };

        expect(tapTile365(one, null, '6-5')).toEqual({
            picked: '6-5',
            send: null,
            sound: null,
            reason: '6-5',
        });
        expect(targetsOf365(one, '6-5')).toEqual(['right']);
    });

    it('locks a tile barred at every end it fits: a tap posts nothing, puts a lifted tile back and says why', () => {
        const mine: Mine365 = {
            legal: [{ tile: '4-1', ends: ['right', 'up'] }],
            together: null,
            barred: [
                { tile: '6-5', end: 'left', why: 'five' },
                { tile: '6-5', end: 'right', why: 'closing' },
                { tile: '5-2', end: 'up', why: 'five' },
            ],
        };

        expect(lockedTiles(mine)).toEqual(new Set(['6-5', '5-2']));
        expect(litTiles365(mine)).toEqual(new Set(['4-1']));
        expect(barredWhy(mine, '6-5')).toBe('both');
        expect(barredWhy(mine, '5-2')).toBe('five');
        expect(barredWhy(mine, '4-1')).toBeNull();
        expect(tapTile365(mine, '4-1', '6-5')).toEqual({
            picked: null,
            send: null,
            sound: null,
            reason: '6-5',
        });
    });

    it('chooses doubles with ticks and sends only a play `together` lists, in the order of its ends', () => {
        const mine = domino('play').mine;

        expect(togetherOffered(mine)).toBe(true);
        expect(togetherLit(mine, [])).toEqual(new Set(['3-3', '2-2']));

        let ticked: TickedDouble[] = toggleDouble(mine, [], '2-2');

        expect(ticked).toEqual([{ tile: '2-2', end: 'right' }]);
        // One double is no play of several: «Göndər» waits.
        expect(togetherPath(mine, ticked)).toBeNull();

        ticked = toggleDouble(mine, ticked, '3-3');
        // Ticked in another order, sent in the state's: `left` before `right`.
        expect(togetherPath(mine, ticked)).toEqual([
            '3-3',
            'left',
            '2-2',
            'right',
        ]);
        // A tile no listed play holds does nothing; a ticked double unticks.
        expect(toggleDouble(mine, ticked, '5-3')).toEqual(ticked);
        expect(toggleDouble(mine, ticked, '2-2')).toEqual([
            { tile: '3-3', end: 'left' },
        ]);

        for (const name of GAMES) {
            const other = domino(name).mine;

            if (name !== 'play') {
                expect(togetherOffered(other), name).toBe(false);
                expect(togetherPath(other, []), name).toBeNull();
            }
        }
    });

    it('posts a path typed by the act’s schema, never by hand, and one the schema takes', () => {
        type Posted = Extract<RoomAct, { kind: 'play' }>['path'];

        expectTypeOf<PlayPath365>().toEqualTypeOf<Posted>();
        expectTypeOf(
            tapTile365(null, null, '6-6').send,
        ).toEqualTypeOf<Posted | null>();
        expectTypeOf(
            tapTarget365(null, null, 'up').send,
        ).toEqualTypeOf<Posted | null>();
        expectTypeOf(togetherPath(null, [])).toEqualTypeOf<Posted | null>();

        // @ts-expect-error — a tile, its end and a third item is no play.
        const odd: PlayPath365 = ['6-5', 'up', '6-5'];
        // @ts-expect-error — an end is one of four.
        const middle: PlayPath365 = ['6-5', 'middle'];

        expect([odd, middle]).toHaveLength(2);

        // Every path the taps build from the fixtures' own plays is an act the schema takes.
        const posted: Posted[] = [];

        for (const name of GAMES) {
            const mine = domino(name).mine;

            for (const play of mine?.legal ?? []) {
                const tap = tapTile365(mine, null, play.tile);

                if (tap.send !== null) {
                    posted.push(tap.send);
                }

                for (const end of targetsOf365(mine, tap.picked)) {
                    const send = tapTarget365(mine, tap.picked, end).send;

                    if (send !== null) {
                        posted.push(send);
                    }
                }
            }

            for (const play of mine?.together ?? []) {
                const send = togetherPath(
                    mine,
                    play.map((pair) => ({ tile: pair.tile, end: pair.end })),
                );

                if (send !== null) {
                    posted.push(send);
                }
            }
        }

        expect(posted.length).toBeGreaterThan(4);

        for (const path of posted) {
            expect(
                RoomAct.safeParse({
                    event_id: '01kaqs6m3n4p5q6r7s8t9vwxyz',
                    game_id: '01kaqs0a1b2c3d4e5f6g7h8j9k',
                    kind: 'play',
                    ply: 7,
                    path,
                }).success,
                path.join(' '),
            ).toBe(true);
        }
    });
});

describe('a turn of «Telefon 365» on its one timeline', () => {
    it('lands a play of several doubles as one step, at the moment a tile settles', () => {
        expect(turnSteps365(domino('doubles'))).toEqual({
            steps: [
                {
                    kind: 'play',
                    seat: 1,
                    laid: [
                        { tile: '3-3', end: 'left' },
                        { tile: '2-2', end: 'right' },
                    ],
                    at: 0,
                    lands: PLAY_LANDS_MS,
                },
            ],
            ends: PLAY_LANDS_MS,
        });
        expect(turnSteps365(domino('knockout')).steps).toHaveLength(1);
    });

    it('draws and passes after the play as «101» does', () => {
        expect(turnSteps365(domino('barred'))).toEqual({
            steps: [
                {
                    kind: 'play',
                    seat: 0,
                    laid: [{ tile: '5-2', end: 'left' }],
                    at: 0,
                    lands: PLAY_LANDS_MS,
                },
                { kind: 'draw', seat: 1, count: 2, at: PLAY_LANDS_MS },
            ],
            ends: PLAY_LANDS_MS + STEP_MS.draw,
        });
        expect(stepCounts365(domino('barred')).seats[1]).toEqual([
            { from: 0, value: 2 },
            { from: PLAY_LANDS_MS, value: 4 },
        ]);
        expect(turnSteps365(domino('sheet.tied')).ends).toBe(
            PLAY_LANDS_MS + 2 * STEP_MS.pass,
        );
        expect(turnSteps365(domino('countdown'))).toEqual({
            steps: [],
            ends: 0,
        });

        for (const name of GAMES) {
            const plays = turnSteps365(domino(name)).steps.filter(
                (step) => step.kind === 'play',
            );

            expect(plays.length, name).toBeLessThanOrEqual(1);
        }
    });
});

describe('a play’s points and a knockout (ADR 039 decisions 50 and 54)', () => {
    it('shows a play’s points once it arrived, one label for several doubles, never the knockout’s', () => {
        expect(scoredPlay(domino('doubles'))).toMatchObject({
            seat: 1,
            side: 1,
            points: 10,
            tile: '2-2',
        });
        expect(scoredPlay(domino('double'))).toMatchObject({
            seat: 3,
            side: 1,
            points: 15,
            tile: '5-0',
        });
        expect(scoredPlay(domino('knockout'))).toBeNull();

        for (const name of [
            'countdown',
            'play',
            'barred',
            'watch',
            'screen',
            'sheet.finished',
            'sheet.capped',
            'sheet.tied',
            'stopped',
        ] as const) {
            expect(scoredPlay(domino(name)), name).toBeNull();
        }

        expect(POINTS_MS).toEqual({
            shown: 550,
            flies: 1430,
            lands: 1930,
            still: 3730,
        });
        expect(stripMovesAt(domino('doubles'), false)).toBe(POINTS_MS.lands);
        expect(stripMovesAt(domino('doubles'), true)).toBe(POINTS_MS.shown);
        expect(stripMovesAt(domino('sheet.capped'), false)).toBe(0);
    });

    it('stamps a knockout before the final, and no other end', () => {
        expect(knockoutOf(domino('knockout'))).toEqual({
            seat: 0,
            side: 0,
            points: 35,
        });
        expect(KNOCKOUT_MS).toEqual({ stamp: 690, final: 3030 });
        expect(finalDelay(state('knockout'))).toBe(3030);

        for (const name of GAMES.filter((one) => one !== 'knockout')) {
            expect(knockoutOf(domino(name)), name).toBeNull();
            expect(finalDelay(state(name)), name).toBe(0);
        }
    });
});

describe('the strip of «Telefon 365»: the account, moving at a play that scored and a hand’s end', () => {
    it('draws every side’s balance and place, 👑 by neither while they are level', () => {
        for (const name of GAMES) {
            const d = domino(name);
            const strip = stripRows(state(name));
            const level = d.sides.every(
                (side) => side.balance === d.sides[0].balance,
            );

            expect(strip.seats, name).toBe(true);
            expect(strip.rows, name).toEqual(
                d.sides.map((side) => ({
                    player_id: sideKey(d, side),
                    points: side.balance,
                    place: level ? null : side.place,
                })),
            );
            expect(
                rivalPair(state(name), state(name).me.player_id),
                name,
            ).not.toBeNull();
        }
    });

    it('moves by a play’s points as it lands, and at a hand’s end by what the end wrote', () => {
        const key = (name: Name, side: number) =>
            sideKey(
                domino(name),
                domino(name).sides.find((one) => one.side === side)!,
            );

        // Two doubles for 10, to side 1.
        expect(stripChange(state('doubles')).results).toEqual([
            { player_id: key('doubles', 1), points: 10 },
            { player_id: key('doubles', 0), points: 0 },
        ]);
        // A hand finished: its bonus as written, the 300 line's `capped` written to nobody.
        expect(stripChange(state('sheet.capped')).results).toEqual([
            { player_id: key('sheet.capped', 1), points: 5 },
            { player_id: key('sheet.capped', 0), points: 0 },
        ]);
        // A tied hand: its pips go to the pot, no balance moves.
        expect(balanceChanges365(domino('sheet.tied'))).toEqual([
            { side: 1, points: 0 },
            { side: 0, points: 0 },
        ]);
        // The game's last play, 10 from the ends: the bonus the 300 line kept is nobody's.
        expect(balanceChanges365(domino('over'))).toEqual([
            { side: 1, points: 10 },
            { side: 0, points: 0 },
        ]);
        expect(balanceChanges365(domino('knockout'))).toEqual([
            { side: 0, points: 35 },
            { side: 1, points: 0 },
        ]);

        for (const name of [
            'countdown',
            'play',
            'barred',
            'watch',
            'screen',
            'stopped',
        ] as const) {
            expect(stripChange(state(name)).results, name).toBeNull();
        }
    });

    it('is a moment at every play, and moves only at one that scored and at a hand’s end', () => {
        const moves = Object.fromEntries(
            GAMES.map((name) => [name, stripMoment(state(name)).moves]),
        );

        expect(moves).toEqual({
            countdown: false,
            play: false,
            doubles: true,
            watch: false,
            screen: false,
            barred: false,
            'sheet.finished': true,
            'sheet.capped': true,
            'sheet.tied': true,
            over: true,
            double: true,
            knockout: true,
            stopped: true,
        });
        expect(stripMoment(state('doubles')).key).not.toBe(
            stripMoment(state('play')).key,
        );
    });

    it('throws only at a player of another side', () => {
        // At pairs the viewer sits at seat 2, on side 0: seats 1 and 3 across.
        const knockout = state('knockout');

        expect(throwRows(knockout)).toEqual(
            domino('knockout')
                .seats.filter((seat) => seat.side === 1)
                .map((seat) => seat.player_id),
        );
        expect(throwRows(state('watch'))).toEqual([]);
    });
});

describe('the sheet of «Telefon 365» in the state’s numbers (ADR 039 decision 45)', () => {
    it('says each side’s points from the ends, the bonus with its rounding, and the account’s lines', () => {
        const capped = sheetView365(domino('sheet.capped'), nameOf);

        expect(capped).toMatchObject({
            hand: 9,
            how: {
                key: 'rooms.domino.sheet.finished',
                params: { name: 'seat 1' },
            },
            scored: {
                key: 'rooms.domino.sheet.scored',
                params: { counts: '35 : 25' },
            },
            bonus: {
                key: 'rooms.domino.sheet.bonus',
                params: { pips: 12, gain: 15 },
            },
            lines: [
                {
                    key: 'rooms.domino.sheet.line_365.gained',
                    params: { count: 5 },
                    side: 1,
                    line: 'gained',
                },
                {
                    key: 'rooms.domino.sheet.line_365.capped',
                    params: { count: 10 },
                    side: 1,
                    line: 'capped',
                },
            ],
            next: {
                key: 'rooms.domino.sheet.next',
                params: {
                    name: 'seat 1',
                    why: 'rooms.domino.sheet.why.finished',
                },
            },
        });
        expect(capped?.left[0]).toEqual({
            seat: 0,
            tiles: ['6-6', '0-0'],
            pips: 12,
            loneBlank: false,
        });

        const tied = sheetView365(domino('sheet.tied'), nameOf);

        expect(tied).toMatchObject({
            how: { key: 'rooms.domino.sheet.tied' },
            counts: [
                { side: 0, pips: 12 },
                { side: 1, pips: 12 },
            ],
            bonus: null,
            lines: [
                {
                    key: 'rooms.domino.sheet.line_365.bank_added',
                    params: { count: 25 },
                    side: null,
                },
            ],
        });
        // The game's last hand: nobody opens next.
        expect(sheetView365(domino('over'), nameOf)?.next).toBeNull();
        expect(sheetView365(domino('double'), nameOf)?.bonus).toEqual({
            key: 'rooms.domino.sheet.bonus',
            params: { pips: 5, gain: 5 },
        });
    });

    it('has a sheet in a pause and at an end a hand made, and none after a knockout', () => {
        const sheets = GAMES.filter(
            (name) => sheetView365(domino(name), nameOf) !== null,
        );

        expect(sheets).toEqual([
            'sheet.finished',
            'sheet.capped',
            'sheet.tied',
            'over',
            'double',
        ]);
    });
});

describe('the line under the table of «Telefon 365»', () => {
    const input = (name: Name, more: Partial<LineInput> = {}): LineInput => ({
        viewer: state(name).me.player_id,
        picking: false,
        failed: false,
        seconds: 3,
        nameOf,
        ...more,
    });
    const keys = (name: Name, more: Partial<LineInput> = {}) =>
        lineParts(domino(name), input(name, more)).map((part) => [
            part.key,
            part.icon,
        ]);

    it('says whose turn it is, what the seat drew, and why a tile may not go to an end', () => {
        expect(keys('play')).toEqual([['rooms.domino.your_turn', 'hand']]);
        expect(keys('barred')).toEqual([
            ['rooms.domino.drew_own', 'hand'],
            ['rooms.domino.your_turn', 'hand'],
        ]);
        expect(
            keys('barred', {
                picking: true,
                reason: { tile: '6-5', why: 'closing' },
            }),
        ).toEqual([
            ['rooms.domino.drew_own', 'hand'],
            ['rooms.domino.barred.closing', 'lock'],
            ['rooms.domino.pick_end', 'hand'],
        ]);
        expect(
            lineParts(
                domino('barred'),
                input('barred', { reason: { tile: '6-5', why: 'both' } }),
            ).find((part) => part.icon === 'lock'),
        ).toMatchObject({
            key: 'rooms.domino.barred.both',
            params: { tile: '6-5' },
        });
        expect(keys('play', { ticked: 1 })).toEqual([
            ['rooms.domino.together.chosen', 'hand'],
        ]);
        expect(keys('watch')).toEqual([
            ['rooms.domino.watching', 'eye'],
            ['rooms.domino.their_turn', 'hourglass'],
        ]);
        expect(keys('countdown')).toEqual([
            ['rooms.domino.starts_in', 'hourglass'],
        ]);
    });

    it('draws a lifted tile’s reason on a phone in full beside «Ucu seçin…» on one line, the band clear of the viewer’s chip and its ring', () => {
        const lifted = lineParts(
            domino('barred'),
            input('barred', {
                picking: true,
                reason: { tile: '6-5', why: 'both' },
            }),
        ).slice(-2);

        expect(lifted.map((part) => part.band === true)).toEqual([false, true]);

        // Two parts in the band: the reason up to two lines, never cut short; «Ucu seçin…» one line, as decision 51 writes it.
        const rows = phoneLineRows(lifted);

        expect(rows.parts).toEqual([2, 1]);
        expect(rows.grows).toBe(true);
        // The band stands on the line's bottom and grows upward by what that needs — no further over the felt than
        // the room under the viewer's chip's ring: the chips' row stands its edge in, the ring reaches out its width.
        expect(rows.growth).toBe(
            2 * PHONE_LINE_PX.small + PHONE_LINE_PX.large - PHONE_PX.line,
        );
        expect(rows.growth).toBe(PHONE_BAND_GROWS_PX);
        expect(rows.growth).toBeGreaterThan(0);
        expect(rows.growth).toBeLessThanOrEqual(
            PHONE_CHIP_PX.edge - PHONE_CHIP_PX.ring,
        );

        // One part keeps its two lines inside the row; another seat's turn its one line a part, a name cut.
        expect(phoneLineRows(lifted.slice(-1))).toEqual({
            parts: [2],
            grows: false,
            growth: 0,
        });
        expect(
            phoneLineRows(lineParts(domino('watch'), input('watch'))),
        ).toEqual({ parts: [1, 1], grows: false, growth: 0 });
    });

    it('opens the first hand with `3-2` by its name, a later one with any tile', () => {
        const play = domino('play');

        if (play.phase !== 'play' || play.mine === null) {
            throw new Error('the seat to move is needed');
        }

        const opening: RoomDomino365 = {
            ...play,
            line: [],
            ends: [],
            sum: 0,
            last: null,
            mine: {
                ...play.mine,
                legal: [{ tile: '3-2', ends: [] }],
                together: null,
            },
        };

        expect(
            lineParts(opening, input('play')).map((part) => [
                part.key,
                part.params,
            ]),
        ).toEqual([['rooms.domino.open_with', { tile: '3-2' }]]);
        expect(
            lineParts(
                {
                    ...opening,
                    hand: { ...play.hand, why: 'finished' },
                    mine: {
                        ...opening.mine!,
                        legal: [{ tile: '6-6', ends: [] }],
                    },
                },
                input('play'),
            ).map((part) => part.key),
        ).toEqual(['rooms.domino.open_any']);
    });
});

describe('the cues of «Telefon 365»: «101»’s, and the owner’s six at their moments (ADR 039 decisions 55 and 68)', () => {
    /** The same state at another ply — or in play — as the page heard it before. */
    function before(source: State, ply: number, phase?: 'play'): State {
        const d = domino365(source);

        if (d === null) {
            throw new Error('a game of «Telefon 365» is needed');
        }

        return {
            ...source,
            domino: {
                ...d,
                ply,
                ...(phase === undefined
                    ? {}
                    : {
                          phase,
                          turn: null,
                          since_ms: d.starts_ms,
                          flag_ms: d.starts_ms + 30_000,
                          sheet: null,
                      }),
            },
        } as State;
    }

    function cues(
        previous: State,
        current: State,
        speaker: RoomSpeaker,
        screen = true,
    ): RoomCue[] {
        const room = (one: State) =>
            ({ ...one, room: { ...one.room, screen } }) as State;

        return roomCues(
            { state: room(previous), now: previous.server_ms },
            { state: room(current), now: current.server_ms },
            speaker,
        );
    }

    const sounds = (played: RoomCue[]) =>
        played.map((cue) => [cue.sound, cue.at]);

    it('plays one `tile` for a play of several doubles, and `doubles` after it; `draw` and `knock` at their steps; `pot` as a tied hand’s sheet rises', () => {
        const doubles = state('doubles');

        expect(sounds(cues(before(doubles, 1), doubles, 'screen'))).toEqual([
            ['tile', 510],
            ['doubles', 710],
        ]);
        expect(
            sounds(cues(before(state('barred'), 1), state('barred'), 'screen')),
        ).toEqual([
            ['tile', 510],
            ['draw', 510],
        ]);
        // The seat that drew feels its turn after its draw.
        expect(
            sounds(cues(before(state('barred'), 1), state('barred'), 'phone')),
        ).toEqual([
            ['turn', 1060],
            ['buzz', 1060],
        ]);

        const tied = state('sheet.tied');

        expect(sounds(cues(before(tied, 1, 'play'), tied, 'screen'))).toEqual([
            ['tile', 510],
            ['knock', 510],
            ['knock', 1410],
            ['pot', 2610],
        ]);
        expect(
            sounds(
                cues(before(state('countdown'), 0), state('play'), 'screen'),
            ),
        ).toEqual([['tile', 510]]);
    });

    it('closes a knockout with `knockout` after its tile and `close` with its final after the stamp, and plays nothing of a round or a match', () => {
        const knockout = state('knockout');
        // A game's end is heard after a live state of the game.
        const live = state('play');
        const played = cues(live, knockout, 'screen');

        expect(sounds(played).slice(0, 3)).toEqual([
            ['tile', 510],
            ['knockout', 710],
            ['close', KNOCKOUT_MS.final],
        ]);

        // The same end without the knockout: the final's cues 3030 ms sooner.
        const target = {
            ...knockout,
            domino: {
                ...domino('knockout'),
                result: { ...domino('knockout').result!, ending: 'target' },
            },
        } as State;
        const final = (list: RoomCue[]) =>
            list.filter(
                (cue) => !['tile', 'knockout', 'close'].includes(cue.sound),
            );
        const later = final(played).map((cue) => cue.at);
        const sooner = final(cues(live, target, 'screen')).map((cue) => cue.at);

        expect(later.length).toBeGreaterThan(0);
        expect(later).toEqual(sooner.map((at) => at + KNOCKOUT_MS.final));
        expect(readyCallAt(knockout, 'screen')).toBe(
            readyCallAt(target, 'screen') + KNOCKOUT_MS.final,
        );
        expect(finalRows(knockout).map((row) => row.points)).toEqual([
            6, 6, 0, 0,
        ]);

        expect(sounds(cues(live, state('stopped'), 'screen'))).toEqual([
            ['close', 0],
        ]);

        const never = new Set(['double', 'move', 'capture', 'crown']);

        for (const name of GAMES) {
            for (const speaker of ['screen', 'phone'] as const) {
                const heard = cues(
                    name === 'countdown'
                        ? state('chosen')
                        : state(name).game?.phase === 'over'
                          ? live
                          : before(state(name), 0, 'play'),
                    state(name),
                    speaker,
                    false,
                );

                expect(
                    heard.filter((cue) => never.has(cue.sound)),
                    `${name} ${speaker}`,
                ).toEqual([]);
            }
        }
    });
});

describe('a draw after a play that scored (ADR 038 decision 144)', () => {
    it('neither raises the play’s label again nor moves the strip again', () => {
        // A game taken by hand: seat 0 is to draw after seat 1's play; here that play scored 10.
        const drawing = RoomState.parse(drawingFixture) as State;
        const phoned = drawing.domino as RoomDomino365;
        const scoring = {
            ...drawing,
            domino: { ...phoned, last: { ...phoned.last!, points: 10 } },
        } as State;
        const drew = {
            ...scoring,
            domino: {
                ...(scoring.domino as RoomDomino365),
                ply: phoned.ply + 1,
                last: {
                    ...(scoring.domino as RoomDomino365).last!,
                    // oxlint-disable-next-line unicorn/no-thenable -- the contract's key (ADR 038 decision 68): an array, never a function
                    then: [{ seat: 0, drew: 1, passed: false }],
                },
            },
        } as State;

        expect(scoredPlay(drew.domino as RoomDomino365)).not.toBeNull();
        expect(scoredPlay(drew.domino as RoomDomino365)?.key).toBe(
            scoredPlay(scoring.domino as RoomDomino365)?.key,
        );
        expect(stripMoment(drew).key).toBe(stripMoment(scoring).key);
        // …while the next play is a moment of its own.
        const played = {
            ...scoring,
            domino: {
                ...(scoring.domino as RoomDomino365),
                ply: phoned.ply + 1,
                last: {
                    ...(scoring.domino as RoomDomino365).last!,
                    seat: 0,
                    laid: [{ tile: '6-6', end: 'down' }],
                },
            },
        } as State;
        expect(stripMoment(played).key).not.toBe(stripMoment(scoring).key);
        expect(scoredPlay(played.domino as RoomDomino365)?.key).not.toBe(
            scoredPlay(scoring.domino as RoomDomino365)?.key,
        );
    });
});
