import type {
    RoomDomino,
    RoomDomino365,
    RoomDomino365End,
    RoomDominoEnd,
} from '@/rooms/contract';

/*
 * A domino game's turns on a page (docs/frontend.md rule 15 "Domino" →
 * "Whose turn it is", "Motion", "Sound"; ADR 038 decisions 47, 51 and 89),
 * the part that is pure: which seat the viewer holds, whether it is the
 * viewer's turn, and the one timeline of a turn's steps — the act, then
 * what followed it by itself (`last.then`) a step at a time — which the
 * room's cues read (`roomCues()`) and the motion reads too, so a sound and
 * the step it belongs to keep one moment. Nothing here judges a play,
 * counts a pip or decides whose turn it is: the state says it.
 */

/**
 * A play's motion as the owner chose it («oturma», ADR 038 decision 89):
 * the tile lifts, flies to its place and settles, in ms.
 */
export const PLAY_MS = { lift: 90, fly: 280, settle: 140 } as const;

/** When a play's tile has settled, from its moment's start: its sound plays then. */
export const PLAY_LANDS_MS = PLAY_MS.lift + PLAY_MS.fly + PLAY_MS.settle;

/** How long one step of `last.then` takes: a seat drawing, a seat passing (ADR 038 decision 89). */
export const STEP_MS = { draw: 550, pass: 900 } as const;

/** How long «PAS» stands on a seat's chip (docs/frontend.md rule 15 "Domino" → "What happened by itself"). */
export const PASS_SHOWN_MS = 2000;

/** A hand's sheet rises — and a game's end closes — this long after the last step. */
export const AFTER_STEPS_MS = 300;

/**
 * A step of a turn, at `at` ms from the moment's start: the act — a play,
 * which lands at `lands`, or a «Sən aç» — then each seat that drew (how
 * many, never which) and each seat that passed, in the state's order.
 */
export type TurnStep =
    | {
          kind: 'play';
          seat: number;
          tile: string;
          end: RoomDominoEnd | null;
          /** A double, which lies across the line. */
          double: boolean;
          at: number;
          lands: number;
      }
    | { kind: 'yield'; seat: number; at: number }
    | { kind: 'draw'; seat: number; count: number; at: number }
    | { kind: 'pass'; seat: number; at: number };

/** A turn's steps and when the last one has ended: the seat to move's turn begins then. */
export type TurnSteps = { steps: TurnStep[]; ends: number };

/**
 * A state as `since` reads it: its hand, its ply and its latest act — of
 * either game.
 */
export type StepsSince = {
    ply: number;
    hand: { number: number } | null;
    last: RoomDomino['last'] | RoomDomino365['last'];
};

/** The latest act's identity in its hand, without what followed it (`then`, which a draw changes). */
export function actKey(last: NonNullable<StepsSince['last']>): string {
    // The act itself, whichever game's shape: what follows it (`then`) is what a draw changes.
    const { then: _then, ...act } = last;

    return JSON.stringify(act);
}

/**
 * Whether only draws came between two states of a game whose tiles are
 * taken by hand (ADR 038 decisions 115, 128): the same hand, a later ply
 * and the same latest act — so `then` grew and nothing was played. In a
 * game dealt by the server every ply is a play or a give, so this never
 * holds there.
 */
export function drewSince(
    before: StepsSince | null,
    now: Partial<StepsSince> & Pick<StepsSince, 'last'>,
): boolean {
    return (
        before !== null &&
        before.last !== null &&
        now.last !== null &&
        now.ply !== undefined &&
        before.ply < now.ply &&
        before.hand?.number === now.hand?.number &&
        actKey(before.last) === actKey(now.last) &&
        // A draw writes `then` (decision 132): a state that gained nothing there is no draw.
        thenSince(before.last.then, now.last.then).length > 0
    );
}

/**
 * What `then` gained since `before`'s: the entries it did not have, and of
 * an entry it had, the tiles drawn since and a pass that came since.
 */
function thenSince(before: readonly Then[], now: readonly Then[]): Then[] {
    return now.flatMap((step, index): Then[] => {
        const then = before[index];

        if (then === undefined || then.seat !== step.seat) {
            return [step];
        }

        const drew = step.drew - then.drew;
        const passed = step.passed && !then.passed;

        return drew > 0 || passed ? [{ seat: step.seat, drew, passed }] : [];
    });
}

/**
 * The steps of the turn the state shows (ADR 038 decision 89): the latest
 * act of the hand at 0 — a play settles at `PLAY_LANDS_MS`, a «Sən aç» is
 * at once — then `last.then` a step at a time: a seat that drew a step of
 * `STEP_MS.draw`, a seat that passed one of `STEP_MS.pass`, a seat that
 * drew and still passed both. Nothing before the hand's first act: a hand
 * that just opened, or the countdown, has no step and ends at 0.
 *
 * In a game whose tiles are taken by hand a draw is a moment of its own
 * (decision 128): after `since` — the state the page drew before, when
 * only draws came between (`drewSince()`) — the steps are those `then`
 * gained since, from 0: the draw, then the passes that followed it.
 */
export function turnSteps(
    domino: Pick<RoomDomino, 'last'> &
        Partial<Pick<RoomDomino, 'ply' | 'hand'>>,
    since: StepsSince | null = null,
): TurnSteps {
    const last = domino.last;

    if (last === null) {
        return { steps: [], ends: 0 };
    }

    if (since !== null && since.last !== null && drewSince(since, domino)) {
        return thenSteps<TurnStep>(
            [],
            0,
            thenSince(since.last.then, last.then),
        );
    }

    if (last.kind === 'play') {
        return thenSteps<TurnStep>(
            [
                {
                    kind: 'play',
                    seat: last.seat,
                    tile: last.tile,
                    end: last.end,
                    double: last.tile[0] === last.tile[2],
                    at: 0,
                    lands: PLAY_LANDS_MS,
                },
            ],
            PLAY_LANDS_MS,
            last.then,
        );
    }

    return thenSteps<TurnStep>(
        [{ kind: 'yield', seat: last.seat, at: 0 }],
        0,
        last.then,
    );
}

/** A seat's draw and pass after the act, as `last.then` has them. */
type Then = { seat: number; drew: number; passed: boolean };

type StepOfThen = Extract<TurnStep, { kind: 'draw' | 'pass' }>;

/** `last.then` a step at a time from `from` ms, after the act's own `steps`: a seat that drew a step of `STEP_MS.draw`, one that passed one of `STEP_MS.pass`. */
function thenSteps<S>(
    steps: S[],
    from: number,
    then: readonly Then[],
): { steps: (S | StepOfThen)[]; ends: number } {
    const out: (S | StepOfThen)[] = [...steps];
    let at = from;

    for (const step of then) {
        if (step.drew > 0) {
            out.push({ kind: 'draw', seat: step.seat, count: step.drew, at });
            at += STEP_MS.draw;
        }

        if (step.passed) {
            out.push({ kind: 'pass', seat: step.seat, at });
            at += STEP_MS.pass;
        }
    }

    return { steps: out, ends: at };
}

/**
 * A step of a turn of «Telefon 365» (ADR 039 decisions 21 and 56): as a
 * turn of «101»'s, but a play lays `laid` — one tile, or the doubles of a
 * play of several in the order of their ends —, which land together as
 * one moment.
 */
export type TurnStep365 =
    | {
          kind: 'play';
          seat: number;
          laid: { tile: string; end: RoomDomino365End | null }[];
          at: number;
          lands: number;
      }
    | Exclude<TurnStep, { kind: 'play' }>;

export type TurnSteps365 = { steps: TurnStep365[]; ends: number };

/**
 * The steps of the turn a state of «Telefon 365» shows: its latest act at
 * 0 — a play, of one tile or of several doubles, one step that settles at
 * `PLAY_LANDS_MS`; a «Sən aç» at once — then `last.then` as in «101».
 */
export function turnSteps365(
    domino: Pick<RoomDomino365, 'last'> &
        Partial<Pick<RoomDomino365, 'ply' | 'hand'>>,
    since: StepsSince | null = null,
): TurnSteps365 {
    const last = domino.last;

    if (last === null) {
        return { steps: [], ends: 0 };
    }

    if (since !== null && since.last !== null && drewSince(since, domino)) {
        return thenSteps<TurnStep365>(
            [],
            0,
            thenSince(since.last.then, last.then),
        );
    }

    if (last.kind === 'play') {
        return thenSteps<TurnStep365>(
            [
                {
                    kind: 'play',
                    seat: last.seat,
                    laid: last.laid.map((one) => ({
                        tile: one.tile,
                        end: one.end,
                    })),
                    at: 0,
                    lands: PLAY_LANDS_MS,
                },
            ],
            PLAY_LANDS_MS,
            last.then,
        );
    }

    return thenSteps<TurnStep365>(
        [{ kind: 'yield', seat: last.seat, at: 0 }],
        0,
        last.then,
    );
}

/** The seat the viewer holds at the table, or null: a watcher, a host who does not sit, the screen (`viewer` null). */
export function viewerSeat(
    domino: Pick<RoomDomino, 'seats'>,
    viewer: string | null,
): number | null {
    if (viewer === null) {
        return null;
    }

    return domino.seats.find((seat) => seat.player_id === viewer)?.seat ?? null;
}

/**
 * Whether it is the viewer's turn (ADR 038 decision 51, as `yourTurn()` is
 * for a match): a hand is being played and the viewer holds the seat to
 * move — and plays it: a seat the server is playing for while its player
 * is away is not that player's turn (ADR 038 decision 90).
 */
export function yourPlay(
    domino: Pick<RoomDomino, 'phase' | 'turn' | 'seats'>,
    viewer: string | null,
): boolean {
    const seat = viewerSeat(domino, viewer);

    return (
        domino.phase === 'play' &&
        seat !== null &&
        domino.turn === seat &&
        domino.seats[seat]?.standing === 'playing'
    );
}

/** A count as a turn's steps change it: `value` from `from` ms of the moment on. */
export type SteppedCount = { from: number; value: number }[];

/**
 * The counts a turn's steps change, over its one timeline (ADR 038
 * decision 47): the boneyard's going down and each drawing seat's going
 * up at its step — from the counts the steps began with, which are the
 * state's less what the steps drew — so a page that saw the moment arrive
 * shows each count change as its step is drawn. The last value of each
 * is the state's own.
 */
export function stepCounts(
    domino: Pick<RoomDomino, 'last' | 'seats' | 'boneyard'> &
        Partial<Pick<RoomDomino, 'ply' | 'hand'>>,
    since: StepsSince | null = null,
): { pile: SteppedCount; seats: SteppedCount[] } {
    return countsOf(
        turnSteps(domino, since).steps,
        domino.seats,
        domino.boneyard,
    );
}

/** The counts a turn of «Telefon 365» changes, as `stepCounts()` gives «101»'s. */
export function stepCounts365(
    domino: Pick<RoomDomino365, 'last' | 'seats' | 'boneyard'> &
        Partial<Pick<RoomDomino365, 'ply' | 'hand'>>,
    since: StepsSince | null = null,
): { pile: SteppedCount; seats: SteppedCount[] } {
    return countsOf(
        turnSteps365(domino, since).steps,
        domino.seats,
        domino.boneyard,
    );
}

/** The pile's and each seat's counts over a turn's steps, from the state's counts less what the steps drew. */
function countsOf(
    steps: readonly (TurnStep | TurnStep365)[],
    seats: RoomDomino['seats'],
    boneyard: { tiles: number },
): { pile: SteppedCount; seats: SteppedCount[] } {
    const draws = steps.flatMap((step) => (step.kind === 'draw' ? [step] : []));
    const drawn = draws.reduce((sum, step) => sum + step.count, 0);
    const pile: SteppedCount = [{ from: 0, value: boneyard.tiles + drawn }];
    let left = boneyard.tiles + drawn;

    for (const step of draws) {
        left -= step.count;
        pile.push({ from: step.at, value: left });
    }

    return {
        pile,
        seats: seats.map((seat): SteppedCount => {
            const own = draws.filter((step) => step.seat === seat.seat);
            let held =
                seat.tiles - own.reduce((sum, step) => sum + step.count, 0);
            const counts: SteppedCount = [{ from: 0, value: held }];

            for (const step of own) {
                held += step.count;
                counts.push({ from: step.at, value: held });
            }

            return counts;
        }),
    };
}
