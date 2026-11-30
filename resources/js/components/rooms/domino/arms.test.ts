import { describe, expect, it } from 'vite-plus/test';
import { RoomState } from '@/rooms/contract';
import type { RoomDomino365 } from '@/rooms/contract';
import {
    ARMS_GAP,
    armsBounds,
    armsHalfCentre,
    armsUpright,
    drawnEnds,
    layoutArms,
    PHONE_ARMS,
    SCREEN_ARMS,
    TARGETS_APART_PX,
    targetGap,
} from './arms';
import type { ArmsBox, ArmsLayout, ArmsLine } from './arms';
import { PHONE_BAND_GROWS_PX } from './line';
import { chainBox, PHONE_CHIP_ROW, targetButton } from './stage';
import type { PxBox } from './stage';
import { domino365 } from './variant';

/*
 * «Telefon 365»'s line where it meets the table's edge (docs/frontend.md
 * rule 15 "Telefon 365", ADR 039 decisions 49 and 57): «dik», the cross
 * turned a quarter, laid out by one pure function of the line and the box
 * — ported from the variant page's `layoutArms('dik', …)` with its
 * numbers, a lifted tile's targets held 44px apart, and a cross that
 * shrinks still turning below the smallest unit. Every line the oracle's
 * fixtures hold, and the fourteen state fixtures', in the eight boxes the
 * page and a phone give.
 */

/** The boxes of ADR 039 decision 49: the variant page's four, and the four a phone's table gives. */
const BOXES: Record<string, ArmsBox> = {
    'page phone 367 × 268': { width: 367, height: 268, ...PHONE_ARMS },
    'page phone 367 × 170, two rows': {
        width: 367,
        height: 170,
        ...PHONE_ARMS,
    },
    'page screen 1804 × 584': { width: 1804, height: 584, ...SCREEN_ARMS },
    'page screen 1200 × 584': { width: 1200, height: 584, ...SCREEN_ARMS },
    'phone 667, one row': { width: 351, height: 246, ...PHONE_ARMS },
    'phone 667, two rows': { width: 351, height: 148, ...PHONE_ARMS },
    'installed 647, one row': { width: 351, height: 226, ...PHONE_ARMS },
    'installed 647, two rows': { width: 351, height: 128, ...PHONE_ARMS },
};

type Placed = [string, number, number];

/** A line as the oracle writes it: the row's tiles `[tile, left, right]`, the arms' `[tile, near, far]`. */
type OracleLine = {
    row: Placed[];
    phone: number | null;
    arms: { up: Placed[]; down: Placed[] };
};

function line(oracle: OracleLine): ArmsLine {
    const arm = ([tile, near, far]: Placed) => ({ tile, near, far });

    return {
        line: oracle.row.map(([tile, left, right]) => ({ tile, left, right })),
        phone: oracle.phone,
        arms: { up: oracle.arms.up.map(arm), down: oracle.arms.down.map(arm) },
    };
}

const oracle = import.meta.glob<unknown>(
    '../../../../../tests/Fixtures/rooms/domino365/{hands,games,cases}.json',
    { eager: true, import: 'default' },
);

const states = import.meta.glob<unknown>(
    '../../../../../tests/Fixtures/rooms/state.domino365.*.json',
    { eager: true, import: 'default' },
);

/** Every line a fixture holds: each object with a row, a telephone and arms, however deep. */
function linesIn(value: unknown, out: OracleLine[] = []): OracleLine[] {
    if (Array.isArray(value)) {
        value.forEach((item) => linesIn(item, out));
    } else if (value !== null && typeof value === 'object') {
        if ('row' in value && 'arms' in value && 'phone' in value) {
            out.push(value as OracleLine);
        }

        Object.values(value).forEach((item) => linesIn(item, out));
    }

    return out;
}

type Hand = {
    id: string;
    turns: (OracleLine & { legal: [string, string[]][] })[];
};

function file(name: string): unknown {
    const found = Object.entries(oracle).find(([path]) =>
        path.endsWith(`/${name}.json`),
    );

    return found?.[1];
}

const HANDS = (file('hands') as { hands: Hand[] }).hands;

/** The oracle's lines with a tile, and the state fixtures'. */
const LINES: ArmsLine[] = [
    ...['hands', 'games', 'cases'].flatMap((name) =>
        linesIn(file(name)).map(line),
    ),
    ...Object.values(states).flatMap((source) => {
        const domino = domino365(RoomState.parse(source));

        return domino === null ? [] : [domino];
    }),
].filter((one) => one.line.length > 0);

/**
 * Each lifted tile with two or more ends and the line it lifts on: every
 * turn of `hands.json` — its `legal`, on the line the turn before left —
 * and every state fixture's `mine.legal`.
 */
const LIFTS: { line: ArmsLine; ends: string[] }[] = [
    ...HANDS.flatMap((hand) =>
        hand.turns.flatMap((turn, index) =>
            index === 0
                ? []
                : turn.legal
                      .filter(([, ends]) => ends.length > 1)
                      .map(([, ends]) => ({
                          line: line(hand.turns[index - 1]),
                          ends,
                      })),
        ),
    ),
    ...Object.values(states).flatMap((source) => {
        const domino = domino365(RoomState.parse(source));

        return (domino?.mine?.legal ?? [])
            .filter((play) => play.ends.length > 1)
            .map((play) => ({ line: domino!, ends: play.ends }));
    }),
];

type Rect = [number, number, number, number];

/** The four boxes a phone's table gives the line (rule 15 "A game on a seat's phone"). */
const PHONE_BOXES = [
    'phone 667, one row',
    'phone 667, two rows',
    'installed 647, one row',
    'installed 647, two rows',
] as const;

/** A phone's felt round the line's box: 4px either side, a chips' row above and below (`chainBox()`). */
function feltOf(box: ArmsBox): { width: number; height: number } {
    return { width: box.width + 8, height: box.height + 2 * PHONE_CHIP_ROW };
}

/**
 * What a lifted tile's buttons hold on a phone (rule 15 "Taps": at least
 * 44px, each over its dashed tile; the felt clips what it holds and where a
 * tap lands, so each wholly inside it), as the faults they do not; and the
 * pairs of the lift's buttons that meet — `before`, centred on their tiles
 * as the table drew them before they were kept inside, and `after`, which
 * must meet no pair `before` did not.
 */
function buttonFaults(
    layout: { unit: number; viewBox: [number, number, number, number] },
    shown: { end: string; x: number; y: number; angle: number }[],
    area: PxBox,
    felt: { width: number; height: number },
): { faults: string[]; before: string[] } {
    const eps = 1e-6;
    const faults: string[] = [];
    const centred = (target: (typeof shown)[number]): Rect => {
        const button = targetButton(target, layout, area, {
            width: Number.POSITIVE_INFINITY,
            height: Number.POSITIVE_INFINITY,
        });
        const x = (target.x - layout.viewBox[0]) * layout.unit;
        const y = (target.y - layout.viewBox[1]) * layout.unit;

        return [
            x - button.width / 2,
            y - button.height / 2,
            x + button.width / 2,
            y + button.height / 2,
        ];
    };
    const drawn: Rect[] = shown.map((target) => {
        const button = targetButton(target, layout, area, felt);
        const [l, t, r, b] = [
            area.left + button.left,
            area.top + button.top,
            area.left + button.left + button.width,
            area.top + button.top + button.height,
        ];
        const [tl, tt, tr, tb] = rect(target).map((value, index) =>
            index % 2 === 0
                ? area.left + (value - layout.viewBox[0]) * layout.unit
                : area.top + (value - layout.viewBox[1]) * layout.unit,
        );

        if (
            l < -eps ||
            t < -eps ||
            r > felt.width + eps ||
            b > felt.height + eps
        ) {
            faults.push(
                `${target.end}: [${l}, ${t}, ${r}, ${b}] past the felt ${felt.width} × ${felt.height}`,
            );
        }

        if (button.width < 44 - eps || button.height < 44 - eps) {
            faults.push(
                `${target.end}: ${button.width} × ${button.height} under 44px`,
            );
        }

        if (l > tl + eps || t > tt + eps || r < tr - eps || b < tb - eps) {
            faults.push(`${target.end}: not over its dashed tile`);
        }

        // The line's band, grown over the felt's bottom edge for two parts, never reaches a target.
        if (b > felt.height - PHONE_BAND_GROWS_PX + eps) {
            faults.push(
                `${target.end}: under the band's ${PHONE_BAND_GROWS_PX}px over the felt`,
            );
        }

        // A button the felt held whole stands where it always stood: centred on its tile.
        const [cl, ct, cr, cb] = centred(target).map(
            (value, index) => value + (index % 2 === 0 ? area.left : area.top),
        );

        if (
            cl >= -eps &&
            ct >= -eps &&
            cr <= felt.width + eps &&
            cb <= felt.height + eps &&
            Math.max(Math.abs(cl - l), Math.abs(ct - t)) > eps
        ) {
            faults.push(`${target.end}: moved though the felt held it`);
        }

        return [l, t, r, b];
    });
    const pairs = (rects: Rect[]) =>
        rects.flatMap((a, i) =>
            rects
                .slice(i + 1)
                .map((b, j) => [a, b, i, i + 1 + j] as const)
                .filter(([one, other]) => overlap(one, other))
                .map(
                    ([, , one, other]) =>
                        `${shown[one].end}/${shown[other].end}`,
                ),
        );
    const before = pairs(shown.map(centred));
    const after = pairs(drawn);

    faults.push(
        ...after
            .filter((pair) => !before.includes(pair))
            .map((pair) => `${pair}: buttons meet only once kept inside`),
    );

    return { faults, before };
}

function rect(item: { x: number; y: number; angle: number }): Rect {
    const [hx, hy] = armsUpright(item.angle) ? [0.5, 1] : [1, 0.5];

    return [item.x - hx, item.y - hy, item.x + hx, item.y + hy];
}

function overlap(a: Rect, b: Rect): boolean {
    return (
        Math.min(a[2], b[2]) - Math.max(a[0], b[0]) > 1e-6 &&
        Math.min(a[3], b[3]) - Math.max(a[1], b[1]) > 1e-6
    );
}

/** How far apart two rectangles are (0 where they touch or overlap). */
function apart(a: Rect, b: Rect): number {
    const dx = Math.max(0, a[0] - b[2], b[0] - a[2]);
    const dy = Math.max(0, a[1] - b[3], b[1] - a[3]);

    return Math.hypot(dx, dy);
}

const distance = (p: [number, number], q: [number, number]) =>
    Math.hypot(p[0] - q[0], p[1] - q[1]);

/**
 * What every layout of `input` in `box` holds, as the faults it does not:
 * none. One list a layout, so thousands of layouts are one assertion.
 */
function faults(layout: ArmsLayout, input: ArmsLine, box: ArmsBox): string[] {
    const eps = 1e-6;
    const out: string[] = [];
    const [vx, vy, vw, vh] = layout.viewBox;
    const same = (a: unknown, b: unknown) =>
        JSON.stringify(a) === JSON.stringify(b);

    // Every tile once, as the state has it: the row from its left end, then the arms from the telephone —
    // each with its number toward the anchor `near`: on the row left of it, its right number.
    const anchor = input.phone ?? Math.floor((input.line.length - 1) / 2);
    const expected = [
        ...input.line.map((placed, index) =>
            index < anchor
                ? [placed.tile, placed.right, placed.left]
                : [placed.tile, placed.left, placed.right],
        ),
        ...(input.phone === null
            ? []
            : [...input.arms.up, ...input.arms.down].map((placed) => [
                  placed.tile,
                  placed.near,
                  placed.far,
              ])),
    ];

    if (
        !same(
            layout.tiles.map((tile) => [tile.tile, tile.near, tile.far]),
            expected,
        )
    ) {
        out.push('tiles not as the state has them');
    }

    if (
        !same(
            layout.tiles.filter((tile) => tile.phone).map((tile) => tile.tile),
            input.phone === null ? [] : [input.line[input.phone].tile],
        )
    ) {
        out.push('the telephone');
    }

    // One unit for every tile, and the box exactly.
    if (
        Math.abs(vw * layout.unit - box.width) > 1e-6 ||
        Math.abs(vh * layout.unit - box.height) > 1e-6 ||
        layout.unit > box.unitMax
    ) {
        out.push('the box');
    }

    // A target an end: the row's two, and the arms' once the telephone lies.
    if (
        !same(
            layout.targets.map((target) => [target.end, target.side]),
            input.phone === null
                ? [
                      ['left', 'top'],
                      ['right', 'bottom'],
                  ]
                : [
                      ['left', 'top'],
                      ['right', 'bottom'],
                      ['up', 'right'],
                      ['down', 'left'],
                  ],
        )
    ) {
        out.push('the targets');
    }

    const rects = [...layout.tiles, ...layout.targets].map(rect);

    // Inside the box, and no two on each other.
    rects.forEach((r, i) => {
        if (
            r[0] < vx - eps ||
            r[1] < vy - eps ||
            r[2] > vx + vw + eps ||
            r[3] > vy + vh + eps
        ) {
            out.push(`outside: ${i}`);
        }

        rects.slice(i + 1).forEach((b, j) => {
            if (overlap(r, b)) {
                out.push(`overlap: ${i}, ${i + 1 + j}`);
            }
        });
    });

    // Each branch from the anchor outwards: every tile meets the one before it, the numbers that match facing
    // each other — the anchor's `near` half toward the row's left end, its `far` half toward the right.
    const tiles = layout.tiles;
    const row = tiles.filter((tile) => tile.branch === 'row');
    const centre = row[anchor];
    const branches: { chain: typeof tiles; first: 'near' | 'far' }[] = [
        { chain: row.slice(anchor), first: 'far' },
        { chain: row.slice(0, anchor + 1).reverse(), first: 'near' },
        {
            chain: [centre, ...tiles.filter((tile) => tile.branch === 'up')],
            first: 'far',
        },
        {
            chain: [centre, ...tiles.filter((tile) => tile.branch === 'down')],
            first: 'far',
        },
    ];

    for (const { chain, first } of branches) {
        chain.slice(1).forEach((tile, i) => {
            const before = chain[i];
            const facing = i === 0 ? first : 'far';

            if (apart(rect(before), rect(tile)) > ARMS_GAP + eps) {
                out.push(`apart: ${before.tile} ${tile.tile}`);
            }

            if (before.near !== before.far && tile.near !== tile.far) {
                const meet = distance(
                    armsHalfCentre(before, facing),
                    armsHalfCentre(tile, 'near'),
                );
                const away = facing === 'near' ? 'far' : 'near';
                const closer = (
                    [
                        [facing, 'far'],
                        [away, 'near'],
                        [away, 'far'],
                    ] as const
                ).every(
                    ([a, b]) =>
                        meet <
                        distance(
                            armsHalfCentre(before, a),
                            armsHalfCentre(tile, b),
                        ),
                );

                if (!closer) {
                    out.push(`not facing: ${before.tile} ${tile.tile}`);
                }
            }
        });
    }

    return out;
}

function holds(layout: ArmsLayout, input: ArmsLine, box: ArmsBox): void {
    expect(faults(layout, input, box)).toEqual([]);
}

/** A line given as `left:right` pairs for the row, each tile named the larger number first. */
function row(spec: string): ArmsLine['line'] {
    return spec.split(' ').map((pair) => {
        const [left, right] = pair.split(':').map(Number);

        return {
            tile: `${Math.max(left, right)}-${Math.min(left, right)}`,
            left,
            right,
        };
    });
}

const NO_ARMS = { up: [], down: [] };

function state(name: string): RoomDomino365 {
    const found = Object.entries(states).find(([path]) =>
        path.endsWith(`/state.domino365.${name}.json`),
    );
    const domino = domino365(RoomState.parse(found?.[1]));

    if (domino === null) {
        throw new Error(
            `state.domino365.${name} holds no game of «Telefon 365»`,
        );
    }

    return domino;
}

/** The sweeps over every line of the fixtures in eight boxes: about two seconds alone, longer on a busy machine. */
const SWEEP_MS = 30_000;

describe('the line of «Telefon 365», laid as «dik»', () => {
    it(
        'lays every line the fixtures hold in every box: each tile once, inside, apart from the others, meeting the next',
        () => {
            expect(LINES.length).toBeGreaterThan(700);

            const found = Object.entries(BOXES).flatMap(([name, box]) =>
                LINES.flatMap((input, index) =>
                    faults(layoutArms(input, box), input, box).map(
                        (fault) => `${name} · line ${index}: ${fault}`,
                    ),
                ),
            );

            expect(found).toEqual([]);
        },
        SWEEP_MS,
    );

    it(
        'stands every lifted tile’s targets 44px apart in every box',
        () => {
            expect(LIFTS.length).toBeGreaterThanOrEqual(214);

            for (const box of Object.values(BOXES)) {
                for (const lift of LIFTS) {
                    const layout = layoutArms(lift.line, box);
                    const shown = layout.targets.filter((target) =>
                        lift.ends.includes(target.end),
                    );

                    expect(shown).toHaveLength(lift.ends.length);

                    shown.forEach((a, i) =>
                        shown
                            .slice(i + 1)
                            .forEach((b) =>
                                expect(
                                    targetGap(a, b) * layout.unit,
                                ).toBeGreaterThanOrEqual(
                                    TARGETS_APART_PX - 1e-6,
                                ),
                            ),
                    );
                }
            }
        },
        SWEEP_MS,
    );

    it(
        'draws every lifted tile’s target as a button inside the felt on a phone, 44px each way, over its dashed tile, meeting no other it did not meet before',
        () => {
            const known: string[] = [];

            for (const name of PHONE_BOXES) {
                const box = BOXES[name];
                const felt = feltOf(box);
                const area = chainBox(felt.width, felt.height, [], false);

                expect([area.width, area.height]).toEqual([
                    box.width,
                    box.height,
                ]);

                LIFTS.forEach((lift, index) => {
                    const layout = layoutArms(lift.line, box);
                    const shown = layout.targets.filter((target) =>
                        lift.ends.includes(target.end),
                    );
                    const found = buttonFaults(layout, shown, area, felt);

                    expect(found.faults, `${name} · lift ${index}`).toEqual([]);
                    known.push(
                        ...found.before.map(
                            (pair) => `${name} · lift ${index}: ${pair}`,
                        ),
                    );
                });
            }

            // Two 60px buttons of one lift may meet where their centres stand 44px apart (decision 49
            // spaces centres, not buttons): a known few, never made more by keeping them inside.
            expect(known.length).toBeLessThanOrEqual(8);
        },
        SWEEP_MS,
    );

    it(
        'is the variant page’s layout wherever the page’s own targets already stood apart',
        () => {
            let kept = 0;
            const moved = Object.entries(BOXES).flatMap(([name, box]) =>
                LINES.flatMap((input, index) => {
                    const page = layoutArms(input, box, 0);
                    const targets = page.targets;
                    const spaced = targets.every((a, i) =>
                        targets
                            .slice(i + 1)
                            .every(
                                (b) =>
                                    targetGap(a, b) * page.unit >=
                                    TARGETS_APART_PX - 1e-6,
                            ),
                    );

                    if (!spaced || page.unit < box.unitMin) {
                        return [];
                    }

                    kept++;

                    return JSON.stringify(layoutArms(input, box)) ===
                        JSON.stringify(page)
                        ? []
                        : [`${name} · line ${index}`];
                }),
            );

            expect(moved).toEqual([]);
            expect(kept).toBeGreaterThan(5000);
        },
        SWEEP_MS,
    );

    it('keeps the variant page’s numbers', () => {
        // From `layout.js`'s `layoutArms('dik', …)`, the variant page's own (~/elifba-shots/domino-365-look).
        const phone = BOXES['phone 667, one row'];
        const knockout = layoutArms(state('knockout'), phone);

        expect(knockout.unit).toBe(25);
        expect(knockout.viewBox.map((v) => v.toFixed(4))).toEqual([
            '-8.0500',
            '-4.3900',
            '14.0400',
            '9.8400',
        ]);
        expect(
            knockout.targets.map((target) => [
                target.end,
                target.x.toFixed(4),
                target.y.toFixed(4),
            ]),
        ).toEqual([
            ['left', '4.6200', '-3.1200'],
            ['right', '-6.6800', '4.1800'],
            ['up', '4.6800', '0.5000'],
            ['down', '-4.6800', '-0.5000'],
        ]);
        expect(layoutArms(state('double'), phone).unit).toBe(13.5);
        expect(layoutArms(state('sheet.capped'), phone).unit).toBe(10);
        expect(layoutArms(state('barred'), phone).unit).toBe(17.5);
        expect(
            layoutArms(state('knockout'), BOXES['page screen 1200 × 584']).unit,
        ).toBe(64);
    });

    it('moves two targets of one lifted tile apart where the page left them 29.2px apart, above a hand of two rows', () => {
        const box = BOXES['page phone 367 × 170, two rows'];
        const hand = HANDS.find((one) => one.id === 'pairs-later');
        const before = line(hand!.turns[7]);
        // Turn 8 may lay `6-4` at `left` or `up`.
        expect(hand!.turns[8].legal).toContainEqual(['6-4', ['left', 'up']]);

        const page = layoutArms(before, box, 0);
        const ours = layoutArms(before, box);
        const gap = (layout: ArmsLayout) => {
            const [left, up] = ['left', 'up'].map((end) =>
                layout.targets.find((target) => target.end === end),
            );

            return targetGap(left!, up!) * layout.unit;
        };

        expect(page.unit).toBe(27.5);
        expect(gap(page)).toBeCloseTo(29.15, 2);
        expect(ours.unit).toBe(22.5);
        expect(gap(ours)).toBeCloseTo(70.2, 2);
    });

    it('shrinks a cross that fits nowhere above the smallest unit still turning, where the page laid it straight', () => {
        const box = BOXES['installed 647, two rows'];
        const hand = HANDS.find((one) => one.id === 'two-t14');
        const input = line(hand!.turns[23]);
        const layout = layoutArms(input, box);

        // The page's straight cross had 2.53px a unit here.
        expect(layout.unit).toBe(8.5);
        holds(layout, input, box);

        const b = armsBounds([...layout.tiles, ...layout.targets]);

        expect((b.x1 - b.x0) * layout.unit).toBeLessThanOrEqual(box.width);
    });

    it('lays one tile at the largest unit, the row up and down, its two targets above and below', () => {
        for (const box of Object.values(BOXES)) {
            const input = { line: row('6:5'), phone: null, arms: NO_ARMS };
            const layout = layoutArms(input, box);

            holds(layout, input, box);
            expect(layout.unit).toBe(box.unitMax);
            // A tile along the row stands upright in «dik», its left number at the top.
            expect(armsUpright(layout.tiles[0].angle)).toBe(true);
            expect(armsHalfCentre(layout.tiles[0], 'near')[1]).toBeLessThan(
                armsHalfCentre(layout.tiles[0], 'far')[1],
            );

            const [left, right] = layout.targets;

            expect(left.y).toBeLessThan(layout.tiles[0].y);
            expect(right.y).toBeGreaterThan(layout.tiles[0].y);
        }
    });

    it('draws the arms left and right of the telephone, `up` to the right and `down` to the left', () => {
        const input: ArmsLine = {
            line: row('2:3 3:3 3:1'),
            phone: 1,
            arms: {
                up: [{ tile: '3-0', near: 3, far: 0 }],
                down: [{ tile: '4-3', near: 3, far: 4 }],
            },
        };
        const layout = layoutArms(input, BOXES['page screen 1804 × 584']);
        const at = (tile: string) =>
            layout.tiles.find((one) => one.tile === tile)!;

        holds(layout, input, BOXES['page screen 1804 × 584']);
        expect(at('3-0').x).toBeGreaterThan(at('3-3').x);
        expect(at('4-3').x).toBeLessThan(at('3-3').x);
        expect(at('3-2').y).toBeLessThan(at('3-3').y);
        expect(at('3-1').y).toBeGreaterThan(at('3-3').y);
        // The telephone lies across the row: along the arms.
        expect(armsUpright(at('3-3').angle)).toBe(false);
    });

    it('names each end where it is drawn, in the state’s order', () => {
        const knockout = state('knockout');
        const layout = layoutArms(knockout, BOXES['phone 667, one row']);

        expect(drawnEnds(knockout, layout)).toEqual([
            { end: 'left', side: 'top', arm: false, number: 6 },
            { end: 'right', side: 'bottom', arm: false, number: 5 },
            { end: 'up', side: 'right', arm: true, number: 5 },
            { end: 'down', side: 'left', arm: true, number: 4 },
        ]);
    });

    it('gives the same layout for the same line and box, and nothing for an empty line', () => {
        const input = state('double');

        expect(layoutArms(input, BOXES['phone 667, two rows'])).toEqual(
            layoutArms(input, BOXES['phone 667, two rows']),
        );

        const empty = layoutArms(
            { line: [], phone: null, arms: NO_ARMS },
            BOXES['page screen 1200 × 584'],
        );

        expect(empty.tiles).toEqual([]);
        expect(empty.targets).toEqual([]);
        expect(empty.unit).toBe(SCREEN_ARMS.unitMax);
    });
});
