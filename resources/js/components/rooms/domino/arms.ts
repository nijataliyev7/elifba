import type { RoomDomino365, RoomDomino365End } from '@/rooms/contract';

/*
 * The line of «Telefon 365» where it meets the table's edge (docs/frontend.md
 * rule 15 "Domino" → "Telefon 365", ADR 039 decisions 23 and 49): «dik», the
 * owner's pick for the slot «qollar» — the row, the telephone and its two
 * arms as a cross turned a quarter: the row up and down the box, the arms
 * left and right, each of the four branches turning once, clockwise, where
 * it meets the box's edge. The part that is pure, one function of the line,
 * the telephone, the arms and the box, the same on a phone and on the
 * screen: where each tile lies and how it is turned, and where each end's
 * target is. Ported from the variant page's own `layoutArms()` (mode
 * `dik`), the same numbers — with one more condition of its fit, that
 * every two targets stand 44px apart (decision 49). It judges nothing: the
 * row, the telephone's place, the arms, each tile's two numbers as it lies
 * and which ends exist are the state's.
 *
 * Units: a tile is 1 wide and 2 long, drawn as the canonical upright tile —
 * `near` above, `far` below — turned by `angle` degrees (clockwise, as SVG
 * turns) about its centre `x`, `y`; `near` is the number toward the
 * anchor — the telephone, or before it the row's middle tile —, so on the
 * row left of the anchor a tile's right number; the anchor's own is its
 * left number. Every angle is a multiple of 90°, so every tile and target
 * is an axis-aligned rectangle.
 */

/** Which branch of the cross a tile lies on: the row, or an arm of the telephone. */
export type ArmsBranch = 'row' | 'up' | 'down';

/** Where an end is drawn, seen from the anchor: the side of the box its branch leaves toward. */
export type ArmsSide = 'top' | 'bottom' | 'left' | 'right';

/** A placed tile: its name, its two numbers, its branch, whether it is the telephone, its centre and its turn. */
export type ArmsTile = {
    tile: string;
    near: number;
    far: number;
    branch: ArmsBranch;
    /** The telephone (`phone`), which the table rings («halqa», decision 48). */
    phone: boolean;
    x: number;
    y: number;
    angle: number;
};

/** Where a tile played at an end would lie: a lifted tile's target, and the side the end is drawn on. */
export type ArmsTarget = {
    end: RoomDomino365End;
    side: ArmsSide;
    x: number;
    y: number;
    angle: number;
};

/** The box the line is laid out in, in px, and the size a unit may take in it. */
export type ArmsBox = {
    width: number;
    height: number;
    /** The largest a unit — a tile's width — is drawn, in px. */
    unitMax: number;
    /** The smallest unit tried before the cross is laid straight and shrunk to fit. */
    unitMin: number;
};

export type ArmsLayout = {
    /** The row from its left end to its right, then the `up` arm and the `down` arm, each from the telephone outwards; `near` toward the anchor. */
    tiles: ArmsTile[];
    /** One an end, in the state's order (`left`, `right`, `up`, `down`); none before the hand's first tile. */
    targets: ArmsTarget[];
    /** Px a unit, the same for every tile. */
    unit: number;
    /** `[x, y, width, height]` in units: the box, the cross centred in it. */
    viewBox: [number, number, number, number];
};

/** What the layout reads of the state: the row, the telephone's place in it and the arms. */
export type ArmsLine = Pick<RoomDomino365, 'line' | 'phone' | 'arms'>;

/** A phone's table: from 30px a unit down to 9, as «101»'s (ADR 038 decision 87). */
export const PHONE_ARMS = { unitMax: 30, unitMin: 9 } as const;

/** The screen's table: from 64px a unit down to 24. */
export const SCREEN_ARMS = { unitMax: 64, unitMin: 24 } as const;

/** How far apart two targets stand at least, in px: two 44px buttons never meet (decision 49). */
export const TARGETS_APART_PX = 44;

/** The gap between two tiles, in units. */
export const ARMS_GAP = 0.06;

/** The room kept free at the box's edges, in units. */
const EDGE = 0.15;

/** How far below `unitMax` each try steps, in px. */
const UNIT_STEP = 0.5;

/** The smallest unit a turning cross is tried at, below `unitMin`, before the cross is laid straight. */
const UNIT_FLOOR = 1;

/** The state's order of the ends. */
const END_ORDER: readonly RoomDomino365End[] = ['left', 'right', 'up', 'down'];

type Point = [number, number];

const add = (p: Point, q: Point): Point => [p[0] + q[0], p[1] + q[1]];
const mul = (p: Point, k: number): Point => [p[0] * k, p[1] * k];

/** The turn of an upright tile whose `near` half points against `d`. */
const angleOf = (d: Point): number => (Math.atan2(-d[0], d[1]) * 180) / Math.PI;

/** Whether a tile turned by `angle` stands upright (its long side vertical). */
export function armsUpright(angle: number): boolean {
    return Math.round(Math.abs(angle) / 90) % 2 === 0;
}

/** A tile's half-size along x and y as it is turned. */
function halves(angle: number): Point {
    return armsUpright(angle) ? [0.5, 1] : [1, 0.5];
}

type Step = {
    tile: string | null;
    end: RoomDomino365End;
    near: number;
    far: number;
    double: boolean;
};

type Laid =
    | {
          tile: string;
          near: number;
          far: number;
          branch: ArmsBranch;
          phone: boolean;
          order: number;
          x: number;
          y: number;
          angle: number;
      }
    | {
          tile: null;
          end: RoomDomino365End;
          side: ArmsSide;
          x: number;
          y: number;
          angle: number;
      };

/**
 * One branch from `start` along `d`: where the next tile would leave no
 * room for a corner inside `lim`, the corner tile turns along `s` and the
 * branch goes on along `s` to its end — one turn at most, none when
 * `turns` is 0. A double lies across the branch, but at a corner and right
 * after one. The last step is the end's target.
 */
function branch(
    steps: Step[],
    start: Point,
    direction: Point,
    s: Point,
    lim: Point,
    turning: boolean,
    side: ArmsSide,
    place: { branch: ArmsBranch; order: (index: number) => number },
    out: Laid[],
): void {
    let p = start;
    let d = direction;
    let turns = turning ? 1 : 0;
    let afterCorner = false;
    const inside = (point: Point) =>
        Math.abs(point[0]) <= lim[0] + 1e-6 &&
        Math.abs(point[1]) <= lim[1] + 1e-6;

    steps.forEach((step, index) => {
        const across = step.double && !afterCorner;
        const length = across ? 1 : 2;
        const from = afterCorner ? p : add(p, mul(d, ARMS_GAP));
        const far = add(from, mul(d, length));
        let centre: Point;
        let angle: number;

        if (turns === 0 || inside(add(far, mul(d, 1 + ARMS_GAP)))) {
            centre = add(from, mul(d, length / 2));
            angle = across ? angleOf(d) + 90 : angleOf(d);
            p = far;
            afterCorner = false;
        } else {
            const q = add(p, mul(d, ARMS_GAP));

            centre = add(add(q, mul(d, 0.5)), mul(s, 0.5));
            angle = angleOf(s);
            p = add(add(q, mul(d, 0.5)), mul(s, 1.5 + ARMS_GAP));
            d = s;
            turns = 0;
            afterCorner = true;
        }

        out.push(
            step.tile === null
                ? {
                      tile: null,
                      end: step.end,
                      side,
                      x: centre[0],
                      y: centre[1],
                      angle,
                  }
                : {
                      tile: step.tile,
                      near: step.near,
                      far: step.far,
                      branch: place.branch,
                      phone: false,
                      order: place.order(index),
                      x: centre[0],
                      y: centre[1],
                      angle,
                  },
        );
    });
}

/**
 * The cross in its canonical frame — the row along x, the arms along y —
 * in a box `lim` units either side of the anchor; turning at the edges or
 * not. The anchor lies at the origin: the telephone across the row, or
 * before it the row's middle tile, a double across, any other along it.
 * `sides` names where each branch is drawn once the cross is turned.
 */
function cross(line: ArmsLine, lim: Point, turning: boolean): Laid[] {
    const out: Laid[] = [];
    const row = line.line;

    if (row.length === 0) {
        return out;
    }

    const m = line.phone ?? Math.floor((row.length - 1) / 2);
    const anchor = row[m];
    const across = anchor.left === anchor.right;
    const ups = line.phone === null ? [] : line.arms.up;
    const downs = line.phone === null ? [] : line.arms.down;
    const armsOrder = (arm: 'up' | 'down') => (index: number) =>
        row.length + (arm === 'up' ? 0 : ups.length) + index;

    out.push({
        tile: anchor.tile,
        near: anchor.left,
        far: anchor.right,
        branch: 'row',
        phone: line.phone !== null,
        order: m,
        x: 0,
        y: 0,
        angle: across ? 0 : angleOf([1, 0]),
    });

    const ex = across ? 0.5 : 1;
    const ey = across ? 1 : 0.5;
    const right: Step[] = row.slice(m + 1).map((placed) => ({
        tile: placed.tile,
        end: 'right',
        near: placed.left,
        far: placed.right,
        double: placed.left === placed.right,
    }));
    const left: Step[] = row
        .slice(0, m)
        .reverse()
        .map((placed) => ({
            tile: placed.tile,
            end: 'left',
            near: placed.right,
            far: placed.left,
            double: placed.left === placed.right,
        }));
    const target = (end: RoomDomino365End): Step => ({
        tile: null,
        end,
        near: -1,
        far: -1,
        double: false,
    });

    branch(
        [...right, target('right')],
        [ex, 0],
        [1, 0],
        [0, 1],
        lim,
        turning,
        'bottom',
        { branch: 'row', order: (index) => m + 1 + index },
        out,
    );
    branch(
        [...left, target('left')],
        [-ex, 0],
        [-1, 0],
        [0, -1],
        lim,
        turning,
        'top',
        { branch: 'row', order: (index) => m - 1 - index },
        out,
    );

    if (line.phone !== null) {
        const arm = (placed: { tile: string; near: number; far: number }) => ({
            tile: placed.tile,
            end: 'up' as const,
            near: placed.near,
            far: placed.far,
            double: placed.near === placed.far,
        });

        branch(
            [...ups.map(arm), target('up')],
            [0, -ey],
            [0, -1],
            [1, 0],
            lim,
            turning,
            'right',
            { branch: 'up', order: armsOrder('up') },
            out,
        );
        branch(
            [...downs.map(arm), target('down')],
            [0, ey],
            [0, 1],
            [-1, 0],
            lim,
            turning,
            'left',
            { branch: 'down', order: armsOrder('down') },
            out,
        );
    }

    return out;
}

/** The box round every laid tile and target, in units. */
export function armsBounds(
    items: readonly { x: number; y: number; angle: number }[],
): { x0: number; y0: number; x1: number; y1: number } {
    let x0 = Infinity;
    let y0 = Infinity;
    let x1 = -Infinity;
    let y1 = -Infinity;

    for (const item of items) {
        const [hx, hy] = halves(item.angle);

        x0 = Math.min(x0, item.x - hx);
        x1 = Math.max(x1, item.x + hx);
        y0 = Math.min(y0, item.y - hy);
        y1 = Math.max(y1, item.y + hy);
    }

    return { x0, y0, x1, y1 };
}

/** Whether two of `items` lie on each other (touching edges do not). */
function overlapping(
    items: readonly { x: number; y: number; angle: number }[],
): boolean {
    const r = items.map((item) => {
        const [hx, hy] = halves(item.angle);

        return [item.x - hx, item.y - hy, item.x + hx, item.y + hy];
    });

    for (let i = 0; i < r.length; i++) {
        for (let j = i + 1; j < r.length; j++) {
            if (
                r[i][0] < r[j][2] - 1e-6 &&
                r[j][0] < r[i][2] - 1e-6 &&
                r[i][1] < r[j][3] - 1e-6 &&
                r[j][1] < r[i][3] - 1e-6
            ) {
                return true;
            }
        }
    }

    return false;
}

/** How far apart two targets' centres stand, in units: the larger of the two axes, so two squares that far apart never meet. */
export function targetGap(
    a: { x: number; y: number },
    b: { x: number; y: number },
): number {
    return Math.max(Math.abs(a.x - b.x), Math.abs(a.y - b.y));
}

/** Whether every two targets of `items` stand `px` apart at `unit` px a unit. */
function targetsApart(items: Laid[], unit: number, px: number): boolean {
    const targets = items.filter((item) => item.tile === null);

    for (let i = 0; i < targets.length; i++) {
        for (let j = i + 1; j < targets.length; j++) {
            if (targetGap(targets[i], targets[j]) * unit < px - 1e-6) {
                return false;
            }
        }
    }

    return true;
}

/** «Dik»: the canonical cross turned a quarter, (x, y) → (−y, x); the sides were named for the turned cross. */
function turned(item: Laid): Laid {
    return { ...item, x: -item.y, y: item.x, angle: item.angle + 90 };
}

function finish(items: Laid[], unit: number, box: ArmsBox): ArmsLayout {
    const laid = items.map(turned);
    const width = box.width / unit;
    const height = box.height / unit;
    // An empty line stands nowhere: the box centred on the origin.
    const b =
        laid.length === 0 ? { x0: 0, y0: 0, x1: 0, y1: 0 } : armsBounds(laid);
    const tiles: (ArmsTile & { order: number })[] = [];
    const targets: ArmsTarget[] = [];

    for (const item of laid) {
        if (item.tile === null) {
            targets.push({
                end: item.end,
                side: item.side,
                x: item.x,
                y: item.y,
                angle: item.angle,
            });
        } else {
            tiles.push({ ...item });
        }
    }

    tiles.sort((a, b) => a.order - b.order);
    targets.sort((a, b) => END_ORDER.indexOf(a.end) - END_ORDER.indexOf(b.end));

    return {
        tiles: tiles.map(({ order: _order, ...tile }) => tile),
        targets,
        unit,
        viewBox: [
            (b.x0 + b.x1) / 2 - width / 2,
            (b.y0 + b.y1) / 2 - height / 2,
            width,
            height,
        ],
    };
}

/**
 * The line laid out in `box` as «dik» (ADR 039 decision 49): the largest
 * unit from `unitMax` down to `unitMin`, in steps of half a pixel, at which
 * every tile and target fits, none lies on another and every two targets
 * stand `apart` px apart; where no unit gives targets that far apart, the
 * largest at which the rest holds — the variant page's own layout —;
 * where nothing fits even at `unitMin`, the largest smaller unit at which
 * the turning cross fits, every tile shrunk together; and only where none
 * does, the cross laid straight and shrunk to fit. A line with no tile
 * lays out nothing. The same line and box give the same layout on every
 * device.
 */
export function layoutArms(
    line: ArmsLine,
    box: ArmsBox,
    apart: number = TARGETS_APART_PX,
): ArmsLayout {
    // The canonical cross is laid in the box turned a quarter: its x is the box's height.
    const w = box.height;
    const h = box.width;

    if (line.line.length === 0) {
        return finish([], box.unitMax, box);
    }

    const at = (unit: number): Laid[] | null => {
        const items = cross(
            line,
            [w / unit / 2 - EDGE, h / unit / 2 - EDGE],
            true,
        );
        const b = armsBounds(items);

        return (b.x1 - b.x0) * unit <= w &&
            (b.y1 - b.y0) * unit <= h &&
            !overlapping(items)
            ? items
            : null;
    };
    let fits: { items: Laid[]; unit: number } | null = null;

    for (let unit = box.unitMax; unit >= box.unitMin; unit -= UNIT_STEP) {
        const items = at(unit);

        if (items !== null) {
            if (targetsApart(items, unit, apart)) {
                return finish(items, unit, box);
            }

            fits ??= { items, unit };
        }
    }

    if (fits !== null) {
        return finish(fits.items, fits.unit, box);
    }

    // Below the smallest unit every tile shrinks together, still turning, as «101»'s snake does (ADR 038 decision 87).
    for (
        let unit = box.unitMin - UNIT_STEP;
        unit >= UNIT_FLOOR;
        unit -= UNIT_STEP
    ) {
        const items = at(unit);

        if (items !== null) {
            return finish(items, unit, box);
        }
    }

    const items = cross(line, [Infinity, Infinity], false);
    const b = armsBounds(items);

    return finish(
        items,
        Math.min(box.unitMax, w / (b.x1 - b.x0), h / (b.y1 - b.y0)),
        box,
    );
}

/** An end as a page names it: where it is drawn, whether it is an arm of the telephone, and the number it shows. */
export type DrawnEnd = {
    end: RoomDomino365End;
    side: ArmsSide;
    arm: boolean;
    number: number;
};

/**
 * The line's ends as they are drawn (decision 49), in the state's order:
 * each end's side from the layout — «dik» draws the row's `left` end at
 * the top and its `right` end at the bottom, the arm `up` to the right and
 * `down` to the left — and the number it shows from the state. A target
 * is named, and the table's name says the ends, by where they are drawn;
 * the state's names and the posted `path` stay `left`, `right`, `up`,
 * `down`.
 */
export function drawnEnds(
    domino: Pick<RoomDomino365, 'ends'>,
    layout: Pick<ArmsLayout, 'targets'>,
): DrawnEnd[] {
    return domino.ends.flatMap((one) => {
        const target = layout.targets.find(
            (candidate) => candidate.end === one.end,
        );

        return target === undefined
            ? []
            : [
                  {
                      end: one.end,
                      side: target.side,
                      arm: one.end === 'up' || one.end === 'down',
                      number: one.number,
                  },
              ];
    });
}

/**
 * The centre of a placed tile's `near` or `far` half, in units: where two
 * tiles that meet on a branch touch.
 */
export function armsHalfCentre(
    item: { x: number; y: number; angle: number },
    half: 'near' | 'far',
): [number, number] {
    const a = (item.angle * Math.PI) / 180;
    // The upright tile's near half is 0.5 above its centre, its far half 0.5 below.
    const dy = half === 'near' ? -0.5 : 0.5;

    return [item.x - dy * Math.sin(a), item.y + dy * Math.cos(a)];
}
