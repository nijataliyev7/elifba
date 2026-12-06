import { Bot, Flag, Timer } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import {
    drawnEnds,
    layoutArms,
    PHONE_ARMS,
    SCREEN_ARMS,
} from '@/components/rooms/domino/arms';
import type { ArmsLine, DrawnEnd } from '@/components/rooms/domino/arms';
import {
    layoutChain,
    PHONE_CHAIN,
    SCREEN_CHAIN,
} from '@/components/rooms/domino/chain';
import { dominoSeatName, sideTone } from '@/components/rooms/domino/names';
import type { StampLine } from '@/components/rooms/domino/names';
import {
    othersInTurn,
    partnerOf,
    seatPlaces,
} from '@/components/rooms/domino/places';
import {
    chainBox,
    chipLines,
    flies,
    flightFrames,
    flyReady,
    markBelow,
    stepKey,
    targetButton,
} from '@/components/rooms/domino/stage';
import { dealPlaces, freePlaces } from '@/components/rooms/domino/pile';
import {
    BoneyardPanel,
    DealPile,
    PHONE_PLACE,
    PlaceFlights,
    screenPlace,
    ThrownPile,
} from '@/components/rooms/domino/pile-parts';
import { KNOCKOUT_MS } from '@/components/rooms/domino/points';
import { Stepped, StepMark } from '@/components/rooms/domino/stepped';
import type { PlayPath } from '@/components/rooms/domino/taps';
import {
    BackSvg,
    TileFace,
    TileOutline,
    tileNumbers,
} from '@/components/rooms/domino/tile';
import {
    PASS_SHOWN_MS,
    stepCounts,
    stepCounts365,
    turnSteps,
    turnSteps365,
    viewerSeat,
} from '@/components/rooms/domino/turn';
import type {
    StepsSince,
    SteppedCount,
    TurnStep,
    TurnStep365,
} from '@/components/rooms/domino/turn';
import type { AnyPlayPath } from '@/components/rooms/domino/use-domino-acts';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { reducedMotion } from '@/components/rooms/motion-dom';
import { secondsUntil } from '@/components/rooms/use-server-now';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type {
    RoomComputerLevel,
    RoomDomino,
    RoomDomino365,
    RoomDomino365End,
    RoomDominoPlaced,
    RoomPlayer,
    RoomTable,
} from '@/rooms/contract';

/**
 * A play the page saw arrive and draws moving: its seat, its tile and its
 * moment's key — in «Telefon 365» also every tile it laid (`tiles`), the
 * doubles of a play of several flying together.
 */
export type DominoArrival = {
    seat: number;
    tile: string | null;
    key: string;
    tiles?: string[];
    /** A draw by a seat's own tap: the state drawn before it, whose steps since are drawn (`turnSteps()`). */
    since?: StepsSince | null;
};

/** A placed tile as the table draws it, of either game's layout: «Telefon 365»'s telephone ringed («halqa»). */
type DrawnTile = {
    tile: string;
    near: number;
    far: number;
    x: number;
    y: number;
    angle: number;
    phone?: boolean;
};

/** Where a tile played at an end would lie, of either game's layout. */
type DrawnTarget = {
    end: RoomDomino365End;
    x: number;
    y: number;
    angle: number;
};

/** A line laid out for the table: «101»'s snake (`layoutChain()`) or «Telefon 365»'s cross (`layoutArms()`). */
export type DrawnLayout = {
    tiles: DrawnTile[];
    targets: DrawnTarget[];
    unit: number;
    viewBox: [number, number, number, number];
};

/**
 * The knockout's stamp on the table («möhür», docs/frontend.md rule 15
 * "Telefon 365", ADR 039 decision 54): its words — «Nokaut» large, «:name
 * · bir gedişdə 35 xal» under it, cut round the name (`knockoutLine()`).
 */
export type DominoStamp = { title: string; line: StampLine };

/** The last seconds of a turn, when the seat's ring turns the wrong colour with `Timer`. */
const URGENT_S = 5;

/** How long «Bazar :count×» stands on a chip after its step begins. */
const DRAW_SHOWN_MS = 1600;

/** The size of a box, measured when it is drawn and when the window changes it. */
function useBoxSize(box: RefObject<HTMLElement | null>): {
    width: number;
    height: number;
} {
    const [size, setSize] = useState({ width: 0, height: 0 });

    useLayoutEffect(() => {
        const element = box.current;

        if (element === null) {
            return;
        }

        const measure = () =>
            setSize((last) =>
                last.width === element.clientWidth &&
                last.height === element.clientHeight
                    ? last
                    : {
                          width: element.clientWidth,
                          height: element.clientHeight,
                      },
            );

        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);

        observer.observe(element);

        return () => observer.disconnect();
    }, [box]);

    return size;
}

/**
 * The line with the viewer's posted tile at its end, lying as the line's
 * end makes it lie, until the state answers (docs/frontend.md rule 15
 * "Domino" → "Taps"). How a tile at an end lies is the drawing's, not a
 * judgement: the server answers whether it fits.
 */
export function withPending(
    domino: Pick<RoomDomino, 'line' | 'ends'>,
    pending: PlayPath | null,
): RoomDominoPlaced[] {
    if (pending === null) {
        return domino.line;
    }

    const [tile, end] = pending;
    const [a, b] = tileNumbers(tile);

    if (end === undefined) {
        return [{ tile, left: a, right: b }];
    }

    const number = domino.ends.find((one) => one.end === end)?.number ?? a;
    const other = a === number ? b : a;

    return end === 'left'
        ? [{ tile, left: other, right: number }, ...domino.line]
        : [...domino.line, { tile, left: number, right: other }];
}

/**
 * The line of «Telefon 365» with the viewer's posted play at its ends —
 * one tile, or the doubles of a play of several —, lying as each end makes
 * it lie, until the state answers (docs/frontend.md rule 15 "Telefon
 * 365"). How a tile at an end lies is the drawing's, never a judgement:
 * whether it fits, and whether a double becomes the telephone, is the
 * server's answer.
 */
export function withPending365(
    domino: Pick<RoomDomino365, 'line' | 'phone' | 'arms' | 'ends'>,
    pending: readonly string[] | null,
): ArmsLine {
    if (pending === null) {
        return domino;
    }

    if (pending.length === 1) {
        const [a, b] = tileNumbers(pending[0]);

        return {
            line: [{ tile: pending[0], left: a, right: b }],
            phone: null,
            arms: { up: [], down: [] },
        };
    }

    let line = domino.line;
    let phone = domino.phone;
    let up = domino.arms.up;
    let down = domino.arms.down;

    for (let index = 0; index + 1 < pending.length; index += 2) {
        const tile = pending[index];
        const end = pending[index + 1];
        const [a, b] = tileNumbers(tile);
        const number = domino.ends.find((one) => one.end === end)?.number ?? a;
        const other = a === number ? b : a;

        if (end === 'left') {
            line = [{ tile, left: other, right: number }, ...line];
            phone = phone === null ? null : phone + 1;
        } else if (end === 'right') {
            line = [...line, { tile, left: number, right: other }];
        } else if (end === 'up') {
            up = [...up, { tile, near: number, far: other }];
        } else {
            down = [...down, { tile, near: number, far: other }];
        }
    }

    return { line, phone, arms: { up, down } };
}

/** «101»'s posted play as `withPending()` reads it: a tile alone, or at the line's left or right end. */
function classicPath(pending: AnyPlayPath | null): PlayPath | null {
    if (pending === null) {
        return null;
    }

    if (pending.length === 1) {
        return [pending[0]];
    }

    const [tile, end] = pending;

    return end === 'left' || end === 'right' ? [tile, end] : null;
}

/** A drawn end's words: its target's name («Yuxarı uca · :number») or its place in the table's name («yuxarı :number»). */
export function endWordsKey(end: DrawnEnd, target: boolean): string {
    return `rooms.domino.${end.arm ? 'arm' : 'end'}_${target ? 'at' : 'side'}.${end.side}`;
}

/**
 * The table (docs/frontend.md rule 15 "Domino" → "The table", ADR 038
 * decisions 45, 47, 52 and 86–89), one part on the phone and the screen
 * (`big`): the felt; the line as a snake from its top left
 * (`layoutChain()`), the last tile framed, no badge at its ends
 * (decision 101) and — while the viewer's lifted tile fits both — a dashed target
 * at each end, a 44px button at least; the seats round it as chips, the
 * viewer's own at the bottom; and the boneyard where the table has one.
 *
 * It draws the state. A play the page saw arrive (`arrival`) lifts, flies
 * from its seat's chip and settles («oturma», 510 ms), and the steps after
 * it — a seat's draw, a pass — show on the chips in their windows of the
 * turn's timeline (`turnSteps()`), as the counts change (`stepCounts()`);
 * a page opened on a position, a state more than one ply ahead and every
 * state fetched again draw it still, as does `prefers-reduced-motion`.
 * The viewer's own posted tile stands at its end in its side's colour
 * until the state answers (`pending`).
 *
 * «Telefon 365» (docs/frontend.md rule 15 "Telefon 365", ADR 039
 * decisions 48, 49 and 54): the row, the telephone and its arms as the
 * cross turned a quarter (`layoutArms()`, «dik»), the telephone ringed
 * («halqa») and named so; up to four targets, each named where its end is
 * drawn (`drawnEnds()`); a play of several doubles flying together; and on
 * a page that saw a knockout end the game, the felt dimmed and its stamp
 * («möhür», `stamp`) from `KNOCKOUT_MS.stamp`.
 */
export function DominoTable({
    drawn,
    table,
    players,
    computer,
    viewer,
    now,
    big = false,
    targets = [],
    onTarget,
    pending = null,
    arrival = null,
    still = false,
    stamp = null,
    taking = [],
    onTake,
    boneyardOpen = false,
    onBoneyard,
    lifted = null,
    drawing = null,
    onDrawPlace,
    leaving = null,
    hand,
    className,
}: {
    drawn: DominoDrawn;
    table: RoomTable;
    players: RoomPlayer[];
    computer: RoomComputerLevel | null;
    /** The phone's viewer; null for the screen. */
    viewer: string | null;
    now: number | null;
    big?: boolean;
    /** The ends a lifted tile may take: their targets are lit. */
    targets?: RoomDomino365End[];
    onTarget?: (end: RoomDomino365End) => void;
    pending?: AnyPlayPath | null;
    /** The act the page saw arrive and draws moving; null: everything still. */
    arrival?: DominoArrival | null;
    /** The table as a game ended: no turn, no step. */
    still?: boolean;
    /** «Telefon 365»'s knockout, on a page that saw it: the felt dims and the stamp stands. */
    stamp?: DominoStamp | null;
    /** The places the viewer posted at the deal, until the state answers. */
    taking?: number[];
    /** A tap on a place at the deal (a seat's phone). */
    onTake?: (place: number) => void;
    /** «Bazar»'s panel is open (the seat to draw). */
    boneyardOpen?: boolean;
    /** A tap on the lit «Bazar» (the seat to draw). */
    onBoneyard?: () => void;
    /** «Bazar»: the place a draw's first tap of two lifted. */
    lifted?: number | null;
    /** «Bazar»: the places posted as a draw, until the state answers. */
    drawing?: number[] | null;
    onDrawPlace?: (place: number) => void;
    /** The places the pile lost in the moment the page saw, keyed by it: their backs fly. */
    leaving?: { key: string; places: { place: number; by: number }[] } | null;
    /** The viewer's hand, where its own backs fly. */
    hand?: RefObject<HTMLElement | null>;
    className?: string;
}) {
    const { t } = useTranslation();
    const { domino, classic, phoned } = drawn;
    const box = useRef<HTMLDivElement>(null);
    const chipRefs = useRef<(HTMLElement | null)[]>([]);
    const size = useBoxSize(box);
    const own = viewerSeat(domino, viewer);
    const count = domino.seats.length;
    const places = seatPlaces(count, own);
    // The screen's table as a game ended is small beside its final: the line alone, the sheet says who held what.
    const chips = !(big && still);
    const area = chainBox(
        size.width,
        size.height,
        chips ? places : [],
        big,
        chips,
    );
    const fits = area.width > 0 && area.height > 0;
    const pile = domino.pile;
    // A deal taken by hand (ADR 038 decision 125): the pile in the line's place — or, thrown, the pile opened.
    const deal = domino.phase === 'deal' && pile !== null && !still;
    const seatName = (seat: number) =>
        dominoSeatName(t, players, domino, computer, seat);
    const armsLayout =
        deal || !fits || phoned === null
            ? null
            : layoutArms(withPending365(phoned, pending), {
                  width: area.width,
                  height: area.height,
                  ...(big ? SCREEN_ARMS : PHONE_ARMS),
              });
    const layout: DrawnLayout | null =
        deal || !fits
            ? null
            : phoned !== null
              ? armsLayout
              : layoutChain(withPending(classic, classicPath(pending)), {
                    width: area.width,
                    height: area.height,
                    ...(big ? SCREEN_CHAIN : PHONE_CHAIN),
                });
    const moving = arrival !== null && !still;
    const since = moving ? (arrival.since ?? null) : null;
    const steps: (TurnStep | TurnStep365)[] = !moving
        ? []
        : phoned !== null
          ? turnSteps365(phoned, since).steps
          : turnSteps(classic, since).steps;
    const counts =
        phoned !== null
            ? stepCounts365(phoned, since)
            : stepCounts(classic, since);
    const [landed, setLanded] = useState<string | null>(null);
    // Drawn while it flies, never once it landed: the line's own tile shows then (ADR 038 "As built (Y7)").
    const flying =
        moving &&
        arrival.tile !== null &&
        !reducedMotion() &&
        flies(arrival.key, landed)
            ? arrival
            : null;
    const flyingTiles =
        flying === null || flying.tile === null
            ? []
            : (flying.tiles ?? [flying.tile]);
    const moment = moving ? arrival.key : '';
    const last =
        pending !== null
            ? []
            : phoned !== null
              ? phoned.last?.kind === 'play'
                  ? phoned.last.laid.map((one) => one.tile)
                  : []
              : classic.last?.kind === 'play'
                ? [classic.last.tile]
                : [];
    const pendingTiles =
        pending === null ? [] : pending.filter((_, index) => index % 2 === 0);
    const partner = own === null ? null : partnerOf(table, own);
    // In a deal the pile is the table's middle and «Bazar» is not yet (decision 126).
    const boneyard = count < 4 && !deal;
    const drawer = still ? null : (pile?.draw?.seat ?? null);
    const lit =
        drawer === null
            ? null
            : (sideTone(domino, viewer, domino.seats[drawer]?.side ?? null) ??
              'right');
    const panel =
        boneyardOpen &&
        pile !== null &&
        onDrawPlace !== undefined &&
        domino.phase === 'play';
    const ends: DrawnEnd[] =
        phoned !== null && armsLayout !== null
            ? drawnEnds(phoned, armsLayout)
            : [];
    const phoneTile =
        phoned?.phone === null || phoned === null
            ? null
            : (phoned.line[phoned.phone]?.tile ?? null);
    const label =
        domino.line.length === 0
            ? t('rooms.domino.line_empty')
            : phoned === null
              ? t('rooms.domino.line', {
                    count: classic.line.length,
                    left: classic.ends[0]?.number ?? 0,
                    right: classic.ends[1]?.number ?? 0,
                })
              : t(
                    phoneTile === null
                        ? 'rooms.domino.line_365_plain'
                        : 'rooms.domino.line_365',
                    {
                        count:
                            phoned.line.length +
                            phoned.arms.up.length +
                            phoned.arms.down.length,
                        tile: phoneTile ?? '',
                        ends: ends
                            .map((end) =>
                                t(endWordsKey(end, false), {
                                    number: end.number,
                                }),
                            )
                            .join(', '),
                    },
                );
    const targetName = (end: RoomDomino365End): string => {
        const number = domino.ends.find((one) => one.end === end)?.number ?? 0;

        if (phoned === null) {
            return t(
                end === 'left'
                    ? 'rooms.domino.left_end'
                    : 'rooms.domino.right_end',
                { number },
            );
        }

        const drawnEnd = ends.find((one) => one.end === end);

        return drawnEnd === undefined
            ? String(number)
            : t(endWordsKey(drawnEnd, true), { number });
    };

    const chip = (seat: number) => {
        const one = domino.seats[seat];
        const mover = !still && domino.phase === 'play' && domino.turn === seat;
        const seconds =
            mover && domino.flag_ms !== null
                ? secondsUntil(domino.flag_ms, now)
                : null;

        return (
            <SeatChip
                key={seat}
                ref={(element) => {
                    chipRefs.current[seat] = element;
                }}
                // A computer's chip has no room for its level: «Kompüter», numbered where several play («Kompüter 2»).
                name={dominoSeatName(
                    t,
                    players,
                    domino,
                    one.standing === 'computer' ? null : computer,
                    seat,
                    !big,
                )}
                fullName={dominoSeatName(t, players, domino, computer, seat)}
                computer={one.standing === 'computer'}
                playedFor={one.standing === 'away' || one.standing === 'left'}
                partner={seat === partner}
                tone={sideTone(domino, viewer, one.side) ?? 'right'}
                seconds={seconds}
                counts={counts.seats[seat] ?? []}
                moving={moving}
                moment={moment}
                below={markBelow(big, places[seat], seat === (own ?? 0))}
                steps={steps.filter(
                    (step) =>
                        (step.kind === 'draw' || step.kind === 'pass') &&
                        step.seat === seat,
                )}
                backs={big ? 7 : 1}
                upright={
                    big && (places[seat] === 'left' || places[seat] === 'right')
                }
                big={big}
            />
        );
    };

    return (
        <div
            ref={box}
            role="group"
            aria-label={t('rooms.domino.table_label')}
            data-hand={domino.hand?.number}
            className={cn(
                'relative min-h-0 overflow-hidden text-domino-ink shadow-[inset_0_1px_3px_rgb(0_0_0/0.35)] domino-felt',
                big ? 'rounded-[2.4vh]' : 'rounded-xl',
                className,
            )}
        >
            {layout !== null && (
                <div
                    className="absolute"
                    style={{
                        left: area.left,
                        top: area.top,
                        width: area.width,
                        height: area.height,
                    }}
                >
                    <ChainSvg
                        layout={layout}
                        width={area.width}
                        height={area.height}
                        last={last}
                        pending={pendingTiles}
                        hidden={flyingTiles}
                        targets={targets}
                        label={label}
                        phoneName={
                            phoneTile === null
                                ? null
                                : t('rooms.domino.phone_tile', {
                                      tile: phoneTile,
                                  })
                        }
                    />
                    {onTarget !== undefined &&
                        layout.targets
                            .filter((target) => targets.includes(target.end))
                            .map((target) => (
                                <button
                                    key={target.end}
                                    type="button"
                                    data-target={target.end}
                                    aria-label={targetName(target.end)}
                                    onClick={() => onTarget(target.end)}
                                    className="absolute z-10 rounded-lg outline-none focus-visible:ring-[3px] focus-visible:ring-white/80"
                                    style={targetButton(
                                        target,
                                        layout,
                                        area,
                                        size,
                                    )}
                                />
                            ))}
                </div>
            )}

            {deal && fits && (
                <div
                    className="absolute flex items-center justify-center"
                    style={{
                        left: area.left,
                        top: area.top,
                        width: area.width,
                        height: area.height,
                    }}
                >
                    {pile.thrown !== null ? (
                        <ThrownPile
                            pile={pile}
                            nameOf={seatName}
                            now={now}
                            big={big}
                        />
                    ) : (
                        <DealPile
                            pile={pile}
                            places={dealPlaces(domino, own, taking)}
                            nameOf={seatName}
                            onTap={onTake}
                            place={big ? screenPlace(area) : PHONE_PLACE}
                            big={big}
                        />
                    )}
                </div>
            )}

            {!chips ? null : big ? (
                places.map((place, seat) => (
                    <div
                        key={seat}
                        className={cn(
                            'absolute z-[5] flex',
                            place === 'bottom' &&
                                'inset-x-0 bottom-[1.6vh] justify-center',
                            place === 'top' &&
                                'inset-x-0 top-[1.6vh] justify-center',
                            place === 'left' &&
                                'inset-y-0 left-[1.4vw] items-center',
                            place === 'right' &&
                                'inset-y-0 right-[1.4vw] items-center',
                        )}
                    >
                        {chip(seat)}
                    </div>
                ))
            ) : (
                <>
                    <div className="absolute inset-x-1.5 top-1.5 z-[5] flex justify-center gap-1.5">
                        {othersInTurn(count, own).map(chip)}
                    </div>
                    <div
                        data-chip-row="bottom"
                        className="absolute inset-x-1.5 bottom-1.5 z-[5] flex items-end justify-between gap-1.5"
                    >
                        {chip(own ?? 0)}
                        {boneyard && (
                            <Boneyard
                                domino={domino}
                                counts={counts.pile}
                                moving={moving}
                                moment={moment}
                                lit={lit}
                                onOpen={
                                    drawer !== null &&
                                    drawer === own &&
                                    !boneyardOpen
                                        ? onBoneyard
                                        : undefined
                                }
                            />
                        )}
                    </div>
                </>
            )}
            {big && chips && boneyard && (
                <div className="absolute right-[1.4vw] bottom-[1.6vh] z-[5]">
                    <Boneyard
                        domino={domino}
                        counts={counts.pile}
                        moving={moving}
                        moment={moment}
                        lit={lit}
                        big
                    />
                </div>
            )}

            {panel && (
                <div className="absolute inset-x-0 bottom-0 z-[15] flex justify-center px-1 pb-1">
                    <BoneyardPanel
                        pile={pile}
                        free={freePlaces(pile)}
                        lifted={lifted}
                        drawing={drawing}
                        onTap={onDrawPlace}
                    />
                </div>
            )}

            {leaving !== null && leaving.places.length > 0 && (
                <PlaceFlights
                    key={leaving.key}
                    leaving={leaving.places}
                    viewerSeat={own}
                    box={box}
                    chips={chipRefs}
                    hand={hand}
                    big={big}
                />
            )}

            {flying !== null &&
                layout !== null &&
                flyingTiles.map((name, index) => (
                    <Fly
                        key={`${flying.key}:${name}`}
                        chips={chipRefs}
                        seat={flying.seat}
                        box={box}
                        measured={size}
                        layout={layout}
                        area={area}
                        tile={layout.tiles.find((one) => one.tile === name)}
                        onLanded={
                            index === flyingTiles.length - 1
                                ? () => setLanded(flying.key)
                                : undefined
                        }
                    />
                ))}

            {stamp !== null && <Stamp stamp={stamp} big={big} />}
        </div>
    );
}

/**
 * The knockout's moment on the table («möhür», ADR 039 decision 54): at
 * `KNOCKOUT_MS.stamp` the felt dims and a stamp tilted −8° stands in its
 * middle — «Nokaut» large, who played the 35 under it, a long name cut so
 * the stamp stays inside the felt —, scaling in from
 * 1.8 as it fades in; under `prefers-reduced-motion` the dim and the stamp
 * stand at once at that moment, neither fading nor turning in. It starts
 * when it is drawn, which is the moment the page saw begin.
 */
function Stamp({ stamp, big }: { stamp: DominoStamp; big: boolean }) {
    const dim = useRef<HTMLDivElement>(null);
    const mark = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => {
        const still = reducedMotion();
        const timing = (duration: number): KeyframeAnimationOptions => ({
            delay: KNOCKOUT_MS.stamp,
            duration: still ? 1 : duration,
            easing: still ? 'step-start' : 'ease-out',
            fill: 'backwards',
        });
        const turn = 'translate(-50%, -50%) rotate(-8deg)';

        dim.current?.animate([{ opacity: 0 }, { opacity: 1 }], timing(300));
        mark.current?.animate(
            still
                ? [{ opacity: 0 }, { opacity: 1 }]
                : [
                      { opacity: 0, transform: `${turn} scale(1.8)` },
                      { opacity: 1, transform: `${turn} scale(1)` },
                  ],
            timing(320),
        );
    }, []);

    return (
        <>
            <div
                ref={dim}
                aria-hidden
                data-knockout-dim
                className="pointer-events-none absolute inset-0 z-30 bg-black/45"
            />
            <div
                ref={mark}
                role="status"
                data-knockout-stamp
                style={{ transform: 'translate(-50%, -50%) rotate(-8deg)' }}
                className={cn(
                    'pointer-events-none absolute top-1/2 left-1/2 z-30 flex w-max flex-col items-center border-domino-ink text-center whitespace-nowrap text-domino-ink',
                    big
                        ? 'max-w-[calc(100%-8vh)] rounded-[3vh] border-[1vh] px-[6vh] py-[2vh]'
                        : 'max-w-[calc(100%-1.5rem)] rounded-xl border-4 px-5 py-2',
                )}
            >
                <b
                    className={cn(
                        'leading-none font-extrabold tracking-[0.04em]',
                        big ? 'text-[13vh]' : 'text-4xl',
                    )}
                >
                    {stamp.title}
                </b>
                <small
                    className={cn(
                        'flex max-w-full min-w-0 font-semibold',
                        big ? 'mt-[0.6vh] text-[3.4vh]' : 'mt-1 text-[13px]',
                    )}
                >
                    {stamp.line.before !== '' && (
                        <span className="shrink-0 whitespace-pre">
                            {stamp.line.before}
                        </span>
                    )}
                    {stamp.line.name !== '' && (
                        <span data-knockout-name className="min-w-0 truncate">
                            {stamp.line.name}
                        </span>
                    )}
                    {stamp.line.after !== '' && (
                        <span className="shrink-0 whitespace-pre">
                            {stamp.line.after}
                        </span>
                    )}
                </small>
            </div>
        </>
    );
}

/** The frame round the last tile played, or the one being placed, in the tile's own units. */
function TileFrame({ pending }: { pending: boolean }) {
    return (
        <>
            <rect
                x="-0.09"
                y="-0.09"
                width="1.18"
                height="2.18"
                rx="0.2"
                fill="none"
                style={{ stroke: 'var(--domino-target)' }}
                strokeOpacity="0.7"
                strokeWidth="0.14"
            />
            <rect
                x="-0.08"
                y="-0.08"
                width="1.16"
                height="2.16"
                rx="0.19"
                fill="none"
                style={{
                    stroke: pending ? 'var(--rival-left)' : 'var(--primary)',
                }}
                strokeWidth="0.07"
            />
        </>
    );
}

/** The ring round the telephone («halqa», ADR 039 decision 48): a light ring and a soft glow in `--domino-target`, in the tile's own units; no filter, so no pip is lost under one. */
function PhoneRing() {
    return (
        <>
            <rect
                x="-0.24"
                y="-0.24"
                width="1.48"
                height="2.48"
                rx="0.34"
                fill="none"
                style={{ stroke: 'var(--domino-target)' }}
                strokeOpacity="0.22"
                strokeWidth="0.22"
            />
            <rect
                x="-0.2"
                y="-0.2"
                width="1.4"
                height="2.4"
                rx="0.3"
                fill="none"
                style={{ stroke: 'var(--domino-target)' }}
                strokeWidth="0.1"
            />
        </>
    );
}

/** One name, several, or none, as a list. */
function named(names: string | readonly string[] | null): readonly string[] {
    return names === null ? [] : typeof names === 'string' ? [names] : names;
}

/**
 * The line as one SVG: the tiles with their shadow, the last play framed
 * and the lit targets; the ends carry no badge (ADR 038 decision 101). In
 * «Telefon 365» the telephone is ringed («halqa») and its name says it
 * (`phoneName`).
 */
export function ChainSvg({
    layout,
    width,
    height,
    last,
    pending,
    hidden,
    targets,
    label,
    phoneName = null,
}: {
    layout: DrawnLayout;
    width: number;
    height: number;
    /** The last play's tiles — one, or a play of several doubles. */
    last: string | readonly string[] | null;
    /** The viewer's posted tiles, framed in its side's colour until the state answers. */
    pending: string | readonly string[] | null;
    /** The tiles flying in: drawn once they landed. */
    hidden: string | readonly string[] | null;
    targets: readonly string[];
    label: string;
    /** «Telefon 365»: the telephone's name, «:tile — telefon»; null before it lies. */
    phoneName?: string | null;
}) {
    const lastTiles = named(last);
    const pendingTiles = named(pending);
    const hiddenTiles = named(hidden);
    const framed = (tile: string) =>
        lastTiles.includes(tile) || pendingTiles.includes(tile);

    return (
        <svg
            viewBox={layout.viewBox.join(' ')}
            width={width}
            height={height}
            role="img"
            aria-label={label}
            className="block"
        >
            {/*
                The shadow in a layer of its own, cast from the tiles' outlines
                and their frames, under every tile: Safari (WebKit) left out
                pips of tiles drawn inside a filtered group (ADR 038 "As built (Y8)").
            */}
            <g filter="url(#dm-shadow)" aria-hidden>
                {layout.tiles.map((tile) => (
                    <g
                        key={tile.tile}
                        opacity={hiddenTiles.includes(tile.tile) ? 0 : 1}
                        transform={`translate(${tile.x} ${tile.y}) rotate(${tile.angle}) translate(-0.5 -1)`}
                    >
                        <TileOutline />
                        {framed(tile.tile) && (
                            <TileFrame
                                pending={pendingTiles.includes(tile.tile)}
                            />
                        )}
                    </g>
                ))}
            </g>
            <g>
                {layout.tiles.map((tile) => (
                    <g
                        key={tile.tile}
                        data-tile={tile.tile}
                        data-phone={tile.phone === true ? '' : undefined}
                        opacity={hiddenTiles.includes(tile.tile) ? 0 : 1}
                        transform={`translate(${tile.x} ${tile.y}) rotate(${tile.angle}) translate(-0.5 -1)`}
                    >
                        {tile.phone === true && (
                            <>
                                {phoneName !== null && (
                                    <title>{phoneName}</title>
                                )}
                                <PhoneRing />
                            </>
                        )}
                        <TileFace near={tile.near} far={tile.far} />
                        {framed(tile.tile) && (
                            <TileFrame
                                pending={pendingTiles.includes(tile.tile)}
                            />
                        )}
                    </g>
                ))}
            </g>
            {layout.targets.map((target) => {
                const lit = targets.includes(target.end);

                return (
                    <g key={target.end} data-end={target.end}>
                        {lit && (
                            <g
                                transform={`translate(${target.x} ${target.y}) rotate(${target.angle}) translate(-0.5 -1)`}
                            >
                                <rect
                                    x="0.04"
                                    y="0.04"
                                    width="0.92"
                                    height="1.92"
                                    rx="0.13"
                                    style={{
                                        fill: 'var(--domino-target)',
                                        stroke: 'var(--domino-target)',
                                    }}
                                    fillOpacity="0.14"
                                    strokeWidth="0.05"
                                    strokeDasharray="0.14 0.09"
                                />
                            </g>
                        )}
                    </g>
                );
            })}
        </svg>
    );
}

/**
 * A play's flight («oturma», ADR 038 decision 89): the tile lifts at its
 * seat's chip (90 ms, its shadow growing), flies to its place turning to
 * lie as the line has it (280 ms) and settles (140 ms); then it is gone
 * and the line's own tile shows. It starts once the table was measured at
 * the size it has, so it lands where the line is drawn. The tile and its
 * shadow — a layer of its own under it — move in transform and opacity
 * only (`flightFrames()`), and never under reduced motion, where the tile
 * is at its end at once.
 */
function Fly({
    chips,
    seat,
    box,
    measured,
    layout,
    area,
    tile,
    onLanded,
}: {
    chips: RefObject<(HTMLElement | null)[]>;
    seat: number;
    box: RefObject<HTMLDivElement | null>;
    measured: { width: number; height: number };
    layout: DrawnLayout;
    area: { left: number; top: number };
    tile: DrawnTile | undefined;
    /** Once it landed: the last of a play's tiles tells the table. */
    onLanded?: () => void;
}) {
    const element = useRef<HTMLDivElement>(null);
    const shadow = useRef<HTMLDivElement>(null);
    const flown = useRef(false);
    const unit = layout.unit;

    // Once, as its moment arrives: a state drawn again does not fly it again.
    useLayoutEffect(() => {
        const fly = element.current;
        const under = shadow.current;
        const table = box.current;
        const from = chips.current[seat] ?? null;

        if (flown.current) {
            return;
        }

        if (
            table !== null &&
            typeof ResizeObserver !== 'undefined' &&
            !flyReady(measured, {
                width: table.clientWidth,
                height: table.clientHeight,
            })
        ) {
            // The table changed size in this moment: fly once the line is laid out for it.
            return;
        }

        flown.current = true;

        if (
            fly === null ||
            under === null ||
            tile === undefined ||
            table === null
        ) {
            onLanded?.();

            return;
        }

        const frame = table.getBoundingClientRect();
        const start = from?.getBoundingClientRect();
        const origin: [number, number] =
            start === undefined
                ? [frame.width / 2, frame.height]
                : [
                      start.left + start.width / 2 - frame.left,
                      start.top + start.height / 2 - frame.top,
                  ];
        const to: [number, number] = [
            area.left + (tile.x - layout.viewBox[0]) * unit,
            area.top + (tile.y - layout.viewBox[1]) * unit,
        ];
        const frames = flightFrames(origin, to, tile.angle, unit);
        const timing: KeyframeAnimationOptions = {
            duration: frames.duration,
            easing: 'ease-in-out',
            fill: 'both',
        };

        under.animate(frames.shadow, timing);
        const done = () => onLanded?.();

        fly.animate(frames.tile, timing).finished.then(done, done);
    }, [chips, seat, box, measured, layout, area, tile, unit, onLanded]);

    if (tile === undefined) {
        return null;
    }

    return (
        <div
            ref={element}
            aria-hidden
            data-flying={tile.tile}
            className="pointer-events-none absolute top-0 left-0 z-20 origin-center opacity-0"
            style={{ width: unit, height: unit * 2 }}
        >
            <div
                ref={shadow}
                className="absolute inset-0 rounded-[18%] bg-black opacity-0 blur-[3px]"
            />
            <svg viewBox="0 0 1 2" className="relative block size-full">
                <TileFace near={tile.near} far={tile.far} />
            </svg>
        </div>
    );
}

/**
 * A seat at the table as a chip: its side's mark, its name — `Bot` for the
 * computer's, and beside a player's whose seat is played for —, «para» on
 * the viewer's partner, its tiles as backs with their count («×5»), and
 * while it is that seat's turn a ring in its side's colour with the
 * seconds left, the wrong colour with `Timer` in the last five. A step of
 * the turn shows on it in its window: «Bazar :count×», «PAS» with `Flag` —
 * under a chip along the table's top edge (`below`), so the edge never
 * cuts it, and keyed by its moment, so a seat that passes again shows it
 * again. On a phone the chip is two lines — the name over the tiles and
 * the seconds — so three chips across 375px keep their names.
 */
function SeatChip({
    ref,
    name,
    fullName,
    computer,
    playedFor,
    partner,
    tone,
    seconds,
    counts,
    moving,
    moment,
    below,
    steps,
    backs,
    upright: stacked,
    big,
}: {
    ref: (element: HTMLElement | null) => void;
    name: string;
    fullName: string;
    computer: boolean;
    playedFor: boolean;
    partner: boolean;
    tone: 'left' | 'right';
    seconds: number | null;
    counts: SteppedCount;
    moving: boolean;
    /** The moment the steps belong to (`stepKey()`). */
    moment: string;
    /** A step's mark stands under the chip, not over it. */
    below: boolean;
    steps: (TurnStep | TurnStep365)[];
    /** How many backs it draws at most beside the count. */
    backs: number;
    /** A screen's side seat: its name over its tiles, so it stays narrow. */
    upright: boolean;
    big: boolean;
}) {
    const { t } = useTranslation();
    const tiles = counts[counts.length - 1]?.value ?? 0;
    const urgent = seconds !== null && seconds <= URGENT_S;
    const icon = big ? 'size-[2.4vh] shrink-0' : 'size-3.5 shrink-0';

    const mark = (
        <span
            aria-hidden
            className={cn(
                'shrink-0 rounded-full',
                big ? 'size-[1.2vh]' : 'size-2',
                tone === 'left' ? 'bg-rival-left' : 'bg-rival-right',
            )}
        />
    );
    const named = (
        <span
            className={cn(
                'min-w-0 truncate font-semibold',
                stacked && 'max-w-full basis-[calc(100%-3vh)] text-center',
            )}
            aria-hidden
        >
            {name}
        </span>
    );
    const bot = (computer || playedFor) && <Bot aria-hidden className={icon} />;
    const playedForWords = playedFor && (
        <span className="sr-only">
            {t('rooms.domino.played_for', { name: fullName })}
        </span>
    );
    const partnerBadge = partner && (
        <span
            className={cn(
                'shrink-0 text-muted-foreground',
                big ? 'text-[1.8vh]' : 'text-[10px]',
            )}
        >
            {t('rooms.domino.partner_badge')}
        </span>
    );
    const held = (
        <span aria-hidden className="flex shrink-0 items-center gap-px">
            {Array.from({ length: Math.min(tiles, backs) }, (_, index) => (
                <BackSvg
                    key={index}
                    className={big ? 'h-[2.6vh] w-[1.3vh]' : 'h-3 w-1.5'}
                />
            ))}
            <span
                className={cn(
                    'ml-0.5 text-muted-foreground tabular-nums',
                    big ? 'text-[2vh]' : 'text-[11px]',
                )}
            >
                <Stepped
                    counts={counts}
                    moving={moving}
                    moment={moment}
                    render={(value) => `×${value}`}
                />
            </span>
        </span>
    );
    const time = seconds !== null && (
        <span
            className={cn(
                'flex shrink-0 items-center gap-0.5 font-bold tabular-nums',
                tone === 'left'
                    ? 'text-rival-left-text'
                    : 'text-rival-right-text',
                urgent && 'text-red-600 dark:text-red-400',
            )}
        >
            {urgent && <Timer aria-hidden className={icon} />}
            {seconds}
        </span>
    );
    const marks = steps.map((step) => (
        <StepMark
            key={stepKey(moment, step)}
            step={`${step.kind}:${step.seat}`}
            at={step.at}
            length={step.kind === 'pass' ? PASS_SHOWN_MS : DRAW_SHOWN_MS}
            className={cn(
                'absolute left-1/2 z-10 -translate-x-1/2 whitespace-nowrap',
                below
                    ? big
                        ? 'top-full mt-[0.8vh]'
                        : 'top-full mt-1'
                    : big
                      ? '-top-[3.4vh]'
                      : '-top-5',
            )}
        >
            <span
                className={cn(
                    'inline-flex items-center gap-1 rounded-full font-bold text-white shadow',
                    big
                        ? 'px-[1.2vh] py-[0.3vh] text-[2.2vh]'
                        : 'px-2 py-0.5 text-[11px]',
                    step.kind === 'pass'
                        ? 'bg-neutral-800 dark:bg-neutral-700'
                        : 'bg-neutral-700 dark:bg-neutral-600',
                )}
            >
                {step.kind === 'pass' ? (
                    <>
                        <Flag aria-hidden className={icon} />
                        {t('rooms.domino.pass')}
                    </>
                ) : (
                    t('rooms.domino.drew', {
                        count: step.kind === 'draw' ? step.count : 0,
                    })
                )}
            </span>
        </StepMark>
    ));
    const label = t('rooms.domino.seat_tiles', {
        name: fullName,
        count: tiles,
    });
    const ring =
        seconds !== null &&
        cn(
            tone === 'left'
                ? 'ring-[3px] ring-rival-left'
                : 'ring-[3px] ring-rival-right',
            urgent && 'ring-red-600 dark:ring-red-400',
        );

    if (!big && chipLines(big, stacked) === 2) {
        return (
            <span
                ref={ref}
                role="group"
                data-seat-chip
                data-turn={seconds !== null ? '' : undefined}
                aria-label={label}
                className={cn(
                    'relative flex h-9 max-w-[8.5rem] min-w-0 flex-col items-center justify-center rounded-xl bg-card/95 px-2 text-xs leading-4 text-foreground shadow-[0_2px_6px_rgb(0_0_0/0.3)]',
                    ring,
                )}
            >
                <span className="flex max-w-full min-w-0 items-center gap-1">
                    {mark}
                    {bot}
                    {named}
                </span>
                <span className="flex items-center gap-1">
                    {partnerBadge}
                    {held}
                    {time}
                </span>
                {playedForWords}
                {marks}
            </span>
        );
    }

    return (
        <span
            ref={ref}
            role="group"
            data-seat-chip
            data-turn={seconds !== null ? '' : undefined}
            aria-label={label}
            className={cn(
                'relative flex min-w-0 items-center bg-card/95 text-foreground shadow-[0_2px_6px_rgb(0_0_0/0.3)]',
                stacked
                    ? 'max-w-[15vw] flex-wrap justify-center gap-x-[1vh] gap-y-[0.4vh] rounded-[2vh] px-[1.6vh] py-[1vh] text-[max(1rem,2.6vh)]'
                    : 'h-[max(2.75rem,6vh)] gap-[1vh] rounded-full px-[1.6vh] text-[max(1rem,2.6vh)]',
                ring,
            )}
        >
            {mark}
            {bot}
            {named}
            {playedForWords}
            {partnerBadge}
            {held}
            {time}
            {marks}
        </span>
    );
}

/**
 * The boneyard (docs/frontend.md rule 15 "Domino" → "The table"): a pile
 * of backs and «Bazar · :count», its count going down as the steps draw;
 * when nobody may draw it says why in one line — «Son 2 daş çəkilmir», or
 * «Uclara yalnız qoşa düşə bilər — bazar bağlıdır» (R13).
 */
function Boneyard({
    domino,
    counts,
    moving,
    moment,
    lit = null,
    onOpen,
    big = false,
}: {
    domino: Pick<RoomDomino | RoomDomino365, 'boneyard' | 'hand' | 'pile'>;
    counts: SteppedCount;
    moving: boolean;
    moment: string;
    /** A seat is to draw (ADR 038 decision 126): the ring its chip has in its turn. */
    lit?: 'left' | 'right' | null;
    /** The seat to draw's own phone: «Bazar» is a button that opens its places. */
    onOpen?: () => void;
    big?: boolean;
}) {
    const { t } = useTranslation();
    const left = domino.boneyard.tiles;
    const why = domino.boneyard.closed
        ? t('rooms.domino.closed')
        : left <= domino.boneyard.reserve && domino.hand !== null
          ? t('rooms.domino.reserve', { count: domino.boneyard.reserve })
          : null;
    // On the screen a game taken by hand lays the boneyard's backs out, in the order of their places (decision 127).
    const laid = big && domino.pile !== null;
    const ring =
        lit === null
            ? null
            : lit === 'left'
              ? 'ring-[3px] ring-rival-left'
              : 'ring-[3px] ring-rival-right';
    const Box = onOpen !== undefined ? 'button' : 'span';

    return (
        <Box
            data-boneyard={left}
            data-lit={lit === null ? undefined : ''}
            {...(onOpen !== undefined
                ? {
                      type: 'button' as const,
                      onClick: onOpen,
                      'aria-label': `${t('rooms.domino.boneyard', { count: left })} — ${t('rooms.domino.draw.open')}`,
                  }
                : {})}
            className={cn(
                'flex max-w-[11rem] flex-col items-end rounded-xl bg-black/25 text-domino-ink',
                big
                    ? 'max-w-[22vw] gap-[0.4vh] px-[1.4vh] py-[0.8vh] text-[max(0.9375rem,2.4vh)]'
                    : 'gap-0.5 px-2 py-1 text-xs',
                ring,
                onOpen !== undefined &&
                    'min-h-11 min-w-11 justify-center outline-none focus-visible:ring-white/80 motion-safe:animate-room-pop',
            )}
        >
            <span className="flex items-center gap-1.5">
                <span
                    aria-hidden
                    className={cn(
                        'flex gap-px',
                        laid && 'grid grid-cols-7 gap-[0.3vh]',
                    )}
                >
                    {Array.from(
                        { length: laid ? left : Math.min(left, 4) },
                        (_, index) => (
                            <BackSvg
                                key={index}
                                className={
                                    big ? 'h-[3vh] w-[1.5vh]' : 'h-4 w-2'
                                }
                            />
                        ),
                    )}
                </span>
                <span className="font-semibold tabular-nums">
                    <Stepped
                        counts={counts}
                        moving={moving}
                        moment={moment}
                        render={(value) =>
                            t('rooms.domino.boneyard', { count: value })
                        }
                    />
                </span>
            </span>
            {why !== null && (
                <span
                    className={cn(
                        'text-right leading-tight opacity-90',
                        big ? 'text-[1.8vh]' : 'text-[10px]',
                    )}
                >
                    {why}
                </span>
            )}
        </Box>
    );
}
