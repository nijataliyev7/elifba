import { describe, expect, it } from 'vite-plus/test';
import { RoomState } from '@/rooms/contract';
import type { RoomDomino365, RoomState as State } from '@/rooms/contract';
import { arrivalOf } from './arrival';
import { drawnEnds, layoutArms, PHONE_ARMS } from './arms';
import { endWordsKey, withPending365 } from './domino-table';
import { pointsWords } from './points';
import { sheetView365 } from './sheet';
import { domino365, dominoDrawn } from './variant';

/*
 * What Y10P's second session added beside the pure layer to draw «Telefon
 * 365» on «101»'s components (ADR 039 decisions 58–65), on the state
 * fixtures: either state handed as `DominoDrawn`, the play that arrived
 * and every tile it laid, the posted play standing at its ends until the
 * state answers, the words of an end drawn where it lies, the label cut
 * round its points, and «Yerdən» naming each side.
 */

const fixtures = import.meta.glob<unknown>(
    '../../../../../tests/Fixtures/rooms/state.domino{365,}.*.json',
    { eager: true, import: 'default' },
);

function state(name: string): State {
    const found =
        fixtures[`../../../../../tests/Fixtures/rooms/state.${name}.json`];

    if (found === undefined) {
        throw new Error(`no fixture state.${name}`);
    }

    return RoomState.parse(found);
}

function phoned(name: string): RoomDomino365 {
    const found = domino365(state(`domino365.${name}`));

    if (found === null) {
        throw new Error(`state.domino365.${name} holds no game`);
    }

    return found;
}

describe('either state, handed to «101»’s components (decision 58)', () => {
    it('sets `phoned` for «Telefon 365» and `classic` for «101», the other null', () => {
        const telefon = dominoDrawn(state('domino365.play'));
        const classic = dominoDrawn(state('domino.play'));

        expect(telefon?.phoned).not.toBeNull();
        expect(telefon?.classic).toBeNull();
        expect(telefon?.domino).toBe(telefon?.phoned);
        expect(classic?.classic).not.toBeNull();
        expect(classic?.phoned).toBeNull();
        expect(dominoDrawn(state('domino365.chosen'))).toBeNull();
    });

    it('takes a play of several doubles as one arrival, every tile it laid flying', () => {
        const drawn = dominoDrawn(state('domino365.doubles'));

        expect(drawn).not.toBeNull();
        expect(arrivalOf('g', drawn!)).toEqual({
            seat: 1,
            tile: '3-3',
            key: 'g:2',
            tiles: ['3-3', '2-2'],
        });

        // «101»'s play is one tile, as before: no list of tiles.
        const classic = dominoDrawn(state('domino.drew'));
        const arrived = arrivalOf('g', classic!);

        expect(arrived).not.toBeNull();
        expect(Object.keys(arrived ?? {})).toEqual(['seat', 'tile', 'key']);
    });
});

describe('the posted play on the line until the state answers', () => {
    it('lays a tile at its end, as the end makes it lie, the telephone moving with a tile laid to its left', () => {
        const play = phoned('play');
        const left = withPending365(play, ['3-0', 'left']);

        expect(left.line[0]).toEqual({ tile: '3-0', left: 0, right: 3 });
        expect(left.line.slice(1)).toEqual(play.line);

        const barred = phoned('barred');
        const up = withPending365(barred, ['6-5', 'up']);
        const right = withPending365(barred, ['6-5', 'right']);

        expect(up.arms.up).toEqual([{ tile: '6-5', near: 6, far: 5 }]);
        expect(up.phone).toBe(barred.phone);
        expect(right.line.at(-1)).toEqual({ tile: '6-5', left: 6, right: 5 });
        expect(withPending365(barred, ['5-0', 'left']).phone).toBe(
            (barred.phone ?? 0) + 1,
        );
    });

    it('lays the doubles of a play of several at their ends, and a hand’s first tile alone', () => {
        const play = phoned('play');
        const both = withPending365(play, ['3-3', 'left', '2-2', 'right']);

        expect(both.line.map((one) => one.tile)).toEqual(['3-3', '3-2', '2-2']);
        expect(withPending365(play, ['6-6']).line).toEqual([
            { tile: '6-6', left: 6, right: 6 },
        ]);
        expect(withPending365(play, null)).toBe(play);
    });
});

describe('an end named where it is drawn (decision 49)', () => {
    it('names a target and the table’s ends by their side in «dik»', () => {
        const barred = phoned('barred');
        const layout = layoutArms(barred, {
            width: 351,
            height: 246,
            ...PHONE_ARMS,
        });
        const keys = drawnEnds(barred, layout).map((end) => [
            endWordsKey(end, true),
            endWordsKey(end, false),
        ]);

        expect(keys).toEqual([
            ['rooms.domino.end_at.top', 'rooms.domino.end_side.top'],
            ['rooms.domino.end_at.bottom', 'rooms.domino.end_side.bottom'],
            ['rooms.domino.arm_at.right', 'rooms.domino.arm_side.right'],
            ['rooms.domino.arm_at.left', 'rooms.domino.arm_side.left'],
        ]);
    });
});

describe('a play’s points label and the sheet’s «Yerdən» (decisions 59 and 62)', () => {
    it('cuts the words round the points, the sign with them', () => {
        expect(pointsWords('Rauf +\u0000 yerdən', '\u0000', 15)).toEqual({
            before: 'Rauf ',
            number: '+15',
            after: ' yerdən',
        });
        expect(pointsWords('You +\u0000 from the ends', '\u0000', 10)).toEqual({
            before: 'You ',
            number: '+10',
            after: ' from the ends',
        });
        expect(pointsWords('no mark', '\u0000', 5)).toEqual({
            before: 'no mark',
            number: '',
            after: '',
        });
    });

    it('names each side with its points from the ends, the numbers the state’s', () => {
        const sheet = phoned('sheet.capped');
        const named = sheetView365(
            sheet,
            (seat) => `seat ${seat}`,
            (side) => `side ${side}`,
        );

        expect(named?.scored).toEqual({
            key: 'rooms.domino.sheet.scored',
            params: {
                counts: (sheet.sheet?.scored ?? [])
                    .map((row) => `side ${row.side} ${row.points}`)
                    .join(' · '),
            },
        });
        expect(named?.scored.params.counts).toBe('side 0 35 · side 1 25');
    });
});
