import { describe, expect, it } from 'vite-plus/test';
import { RoomState } from '@/rooms/contract';
import type { RoomDomino365, RoomState as State } from '@/rooms/contract';
import { arrivalOf } from './arrival';
import { drawnEnds, layoutArms, PHONE_ARMS } from './arms';
import { endWordsKey, withPending365 } from './domino-table';
import { PHONE_LINE_PX } from './line';
import { knockoutLine } from './names';
import { knockoutOf, labelLeft, pointsWords } from './points';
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

describe('the knockout’s stamp (decision 54)', () => {
    const words: Record<string, string> = {
        'rooms.domino.knockout.line': ':name · bir gedişdə 35 xal',
        'rooms.domino.knockout.line_own': 'Siz · bir gedişdə 35 xal',
        'rooms.computer.named': 'Kompüter (:level)',
        'rooms.computer.level.2': 'Orta',
    };
    const t = (
        key: string,
        replacements: Record<string, string | number> = {},
    ) =>
        (words[key] ?? key).replace(
            /:([a-z_]+)/g,
            (placeholder, name: string) =>
                name in replacements ? String(replacements[name]) : placeholder,
        );

    it('names the seat by its first name on a phone, in full on the screen, and «Siz» on its own phone — the name apart, to be cut', () => {
        const knockout = state('domino365.knockout');
        const drawn = phoned('knockout');
        const seat = knockoutOf(drawn)?.seat ?? -1;
        const long = knockout.players.map((player) =>
            player.id === drawn.seats[seat]?.player_id
                ? { ...player, name: 'Səbinə Məmmədova-Hüseynova' }
                : player,
        );

        expect(seat).toBe(0);
        expect(knockoutLine(t, long, drawn, null, seat, false, false)).toEqual({
            before: '',
            name: 'Səbinə',
            after: ' · bir gedişdə 35 xal',
        });
        expect(knockoutLine(t, long, drawn, null, seat, false, true)).toEqual({
            before: '',
            name: 'Səbinə Məmmədova-Hüseynova',
            after: ' · bir gedişdə 35 xal',
        });
        expect(knockoutLine(t, long, drawn, null, seat, true, false)).toEqual({
            before: 'Siz · bir gedişdə 35 xal',
            name: '',
            after: '',
        });
        // The computer's seat by its level, on a phone too: it has no first name.
        const computer = {
            ...drawn,
            seats: drawn.seats.map((one) =>
                one.seat === seat ? { ...one, player_id: null } : one,
            ),
        };

        expect(
            knockoutLine(t, long, computer, 2, seat, false, false).name,
        ).toBe('Kompüter (Orta)');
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

    it('keeps the label inside the phone, 8px from either edge, over a tile at the felt’s edge', () => {
        // «Kompüter (Orta) +20 yerdən» is about 193px wide on a phone.
        expect(
            labelLeft({ centre: 354, width: 193, frameLeft: 0, viewport: 375 }),
        ).toBe(270.5);
        expect(
            labelLeft({ centre: 40, width: 193, frameLeft: 0, viewport: 375 }),
        ).toBe(104.5);
        // In the frame's own px: the frame stands 16px in.
        expect(
            labelLeft({
                centre: 354,
                width: 193,
                frameLeft: 16,
                viewport: 375,
            }),
        ).toBe(254.5);
        // A label the phone holds stands centred over its tile.
        expect(
            labelLeft({
                centre: 187,
                width: 120,
                frameLeft: 16,
                viewport: 375,
            }),
        ).toBe(171);
        // Wider than the phone, it stands in its middle.
        expect(
            labelLeft({ centre: 354, width: 400, frameLeft: 0, viewport: 375 }),
        ).toBe(187.5);
        // It lands on a balance at the strip's right end at half its size, as far in as keeps it whole.
        expect(
            labelLeft({
                centre: 340,
                width: 96.5,
                frameLeft: 0,
                viewport: 375,
            }),
        ).toBe(318.75);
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

/** The components' own source: what they call and the classes they draw with (as `stage.test.ts` reads the table's). */
const SOURCE = import.meta.glob<string>(
    [
        './points-label.tsx',
        './domino-end.tsx',
        './domino-table.tsx',
        './domino-line.tsx',
    ],
    { query: '?raw', import: 'default', eager: true },
);

function source(name: string): string {
    const found = SOURCE[`./${name}`];

    if (found === undefined) {
        throw new Error(`no source ${name}`);
    }

    return found;
}

describe('the components draw what the pure layer gives (ADR 039 decisions 71–74)', () => {
    it('leaves a landed label out of the layout, in flight and standing still alike (decision 73)', () => {
        const label = source('points-label.tsx');

        expect(label).toContain('labelLeft(');
        expect(label).toMatch(
            /const done = \(\) => \{[^}]*label\.style\.display = 'none';/,
        );
        expect(label).toContain('stands.onfinish = done;');
        expect(label).toContain('flight.onfinish = done;');
    });

    it('names the knockout’s seat by `knockoutLine()` and cuts the name inside the felt on a phone (decision 74)', () => {
        expect(source('domino-end.tsx')).toContain('knockoutLine(');
        expect(source('domino-table.tsx')).toContain(
            "'max-w-[calc(100%-1.5rem)] rounded-xl border-4",
        );
        expect(source('domino-table.tsx')).toContain(
            '<span data-knockout-name className="min-w-0 truncate">',
        );
    });

    it('places every target’s button by `targetButton()` inside the felt (decision 72)', () => {
        expect(source('domino-table.tsx')).toMatch(
            /style=\{targetButton\(\s*target,\s*layout,\s*area,\s*size,?\s*\)\}/,
        );
    });

    it('draws the band’s parts by `phoneLineRows()`, at the line heights it counts (decision 71)', () => {
        const line = source('domino-line.tsx');

        expect(line).toContain('const rows = phoneLineRows(list);');
        // Tailwind's spacing step is 4px: `leading-4` is 16px.
        expect(line).toContain(`small && 'leading-[${PHONE_LINE_PX.small}px]'`);
        expect(line).toContain(`leading-${PHONE_LINE_PX.large / 4}'`);
        // The inline icon is no taller than the small part's line: `size-3.5` is 14px.
        expect(line).toContain('inline-block size-3.5 align-top');
        expect(14).toBeLessThanOrEqual(PHONE_LINE_PX.small);
    });
});
