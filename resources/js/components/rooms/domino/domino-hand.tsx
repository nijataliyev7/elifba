import { Check, Lock } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { UIEvent } from 'react';
import { HAND_ACROSS } from '@/components/rooms/domino/places';
import { handPlaces, offEdge } from '@/components/rooms/domino/stage';
import { BackSvg, TileSvg } from '@/components/rooms/domino/tile';
import { reducedMotion } from '@/components/rooms/motion-dom';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** A hand's tile: 46px wide and 92 tall with 5px between, never under 44 wide. */
const TILE_PX = 46;
/** A tile turned face up as the deal stands: 140 ms each, one after another (ADR 038 decision 128). */
const FLIP_MS = 140;
const MIN_PX = 44;
const GAP_PX = 5;

/**
 * The viewer's own tiles (docs/frontend.md rule 15 "Domino" → "The hand",
 * ADR 038 decisions 45, 46 and 86): upright in a row at the bottom, seven
 * across at 375px, in the order they were dealt and drawn — never sorted —
 * with a second row above the first from eight, and beyond fourteen two
 * rows that scroll sideways together with a count of what is off the edge.
 * Each is a button named by its tile and what it may do. In the viewer's
 * own turn the tiles `mine.legal` names are lit — raised 6px and strong —
 * and the others dimmed to 55 % and no buttons; outside it every tile
 * stands level and takes no tap. The lifted tile has a `primary` ring.
 *
 * A hand the page saw open deals its tiles in (`dealt`, in that moment
 * alone); the tiles drawn after the latest act (`drawn`) arrive at their
 * step (`drawAt`) on a page that saw it — standing still under reduced
 * motion and on a page opened on them. The tiles are one list on a grid
 * (`handPlaces()`), so a tile that moves between the rows — a hand of
 * eight drawing, the viewer's own play — keeps its node and never enters
 * again. One row is 108px: 10 above the tiles, 92, 6 under them.
 *
 * «Telefon 365» (docs/frontend.md rule 15 "Telefon 365", ADR 039
 * decisions 51 and 52): a tile barred at every end it fits («qıfıl»,
 * `locked`) stands unlit with a small lock on its corner and its name
 * saying why, and a tap on it is the page's — it posts nothing, and the
 * line says why; while several doubles are chosen (`ticks`) the doubles
 * that may go are lit, each with a tick box, filled when it is ticked.
 *
 * Tiles taken face down (ADR 038 decisions 111, 125, 128): in the deal the
 * row holds the seat's backs (`backs`, the state's count), 46 × 92px as
 * its tiles will be, and no button; a deal the page saw stand (`flip`,
 * its moment's key) turns the tiles where they stand, a flip in
 * `transform` of 140 ms each, one after another — at once under reduced
 * motion.
 */
export function DominoHand({
    tiles,
    lit,
    turn,
    picked,
    onTap,
    drawn = [],
    drawAt = null,
    dealt = false,
    dimmed = false,
    locked,
    lockedName,
    ticks = null,
    backs = 0,
    flip = null,
}: {
    tiles: string[];
    /** The tiles `mine.legal` offers. */
    lit: Set<string>;
    /** The viewer's own turn: lit tiles are buttons. */
    turn: boolean;
    picked: string | null;
    onTap: (tile: string) => void;
    drawn?: string[];
    /** When the viewer's draw step begins, ms into its moment; null: drawn still. */
    drawAt?: number | null;
    /** The moment the hand opened, on a page that saw it: the tiles deal in. */
    dealt?: boolean;
    /** Under the away card: every tile dimmed. */
    dimmed?: boolean;
    /** «Telefon 365»: the tiles barred at every end they fit, in the viewer's own turn. */
    locked?: Set<string>;
    /** A locked tile's name, saying why («6-5 — xalsız bağlamaq olmaz»). */
    lockedName?: (tile: string) => string;
    /** «Telefon 365»: the doubles ticked while several are chosen; null outside the choice. */
    ticks?: Set<string> | null;
    /** In a deal taken by hand: the seat's tiles so far, drawn as backs. */
    backs?: number;
    /** The deal stood in the moment the page saw (its key): the tiles turn face up. */
    flip?: string | null;
}) {
    const { t } = useTranslation();
    const grid = useRef<HTMLDivElement>(null);
    const flipping = flip !== null && !reducedMotion();
    const names =
        backs > 0
            ? Array.from({ length: backs }, (_, n) => `back:${n}`)
            : tiles;
    const { places, across } = handPlaces(names);

    useLayoutEffect(() => {
        const element = grid.current;

        if (flip === null || element === null || reducedMotion()) {
            return;
        }

        element.querySelectorAll('[data-tile]').forEach((tile, index) => {
            const delay = index * FLIP_MS;

            tile.animate(
                [
                    { transform: 'scaleX(1)' },
                    { transform: 'scaleX(0)', offset: 0.5 },
                    { transform: 'scaleX(1)' },
                ],
                { duration: FLIP_MS, delay, easing: 'ease-in-out' },
            );
            tile.querySelector('[data-flip-back]')?.animate(
                [
                    { opacity: 1 },
                    { opacity: 1, offset: 0.5 },
                    { opacity: 0, offset: 0.5 },
                    { opacity: 0 },
                ],
                { duration: FLIP_MS, delay, fill: 'both' },
            );
        });
    }, [flip]);
    const scrolls = across > HAND_ACROSS;
    const [shownAcross, setShownAcross] = useState<number | null>(null);
    const fresh = new Set(drawn);
    const off = scrolls ? offEdge(tiles, shownAcross ?? HAND_ACROSS) : 0;

    const onScroll = (event: UIEvent<HTMLDivElement>) => {
        const element = event.currentTarget;
        const seen = Math.floor(
            (element.scrollLeft + element.clientWidth + GAP_PX) /
                (TILE_PX + GAP_PX),
        );

        setShownAcross(Math.min(across, seen));
    };

    return (
        <div
            role="group"
            aria-label={t('rooms.domino.hand_label')}
            className="relative"
        >
            <div
                onScroll={scrolls ? onScroll : undefined}
                className={cn(
                    'px-2 pt-2.5 pb-1.5',
                    scrolls && '[scrollbar-width:thin] overflow-x-auto',
                )}
            >
                {/* One list on a grid of half-tile columns: a tile that moves between the rows keeps its node. */}
                <div
                    ref={grid}
                    className={cn(
                        'grid gap-y-1.5',
                        scrolls ? 'w-max justify-start' : 'justify-center',
                    )}
                    style={{
                        gridTemplateColumns: `repeat(${2 * across}, minmax(${(MIN_PX + GAP_PX) / 2}px, ${(TILE_PX + GAP_PX) / 2}px))`,
                    }}
                >
                    {places.map(({ tile: name, row, column }, index) => {
                        if (backs > 0) {
                            return (
                                <span
                                    key={name}
                                    data-back={index + 1}
                                    aria-hidden
                                    className="relative aspect-[1/2] justify-self-center"
                                    style={{
                                        gridRow: row,
                                        gridColumn: `${column} / span 2`,
                                        width: `calc(100% - ${GAP_PX}px)`,
                                    }}
                                >
                                    <BackSvg className="size-full drop-shadow-[0_1px_1px_rgb(0_0_0/0.25)]" />
                                </span>
                            );
                        }

                        const lights = turn && lit.has(name);
                        const arriving = drawAt !== null && fresh.has(name);
                        const lock =
                            turn && !lights && (locked?.has(name) ?? false);
                        const ticked = ticks?.has(name) ?? false;

                        return (
                            <button
                                key={name}
                                type="button"
                                data-tile={name}
                                data-lit={lights ? '' : undefined}
                                data-locked={lock ? '' : undefined}
                                data-ticked={
                                    ticks !== null && lights
                                        ? String(ticked)
                                        : undefined
                                }
                                aria-label={
                                    lights
                                        ? t('rooms.domino.tile', { tile: name })
                                        : lock && lockedName !== undefined
                                          ? lockedName(name)
                                          : name
                                }
                                aria-disabled={lights ? undefined : true}
                                aria-pressed={
                                    lights
                                        ? ticks !== null
                                            ? ticked
                                            : picked === name
                                        : undefined
                                }
                                onClick={
                                    lights || lock
                                        ? () => onTap(name)
                                        : undefined
                                }
                                className={cn(
                                    'relative aspect-[1/2] justify-self-center rounded-[7px] transition-[transform,opacity] duration-150 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/60 motion-reduce:transition-none',
                                    lights &&
                                        '-translate-y-1.5 shadow-[0_6px_10px_rgb(0_0_0/0.25)]',
                                    turn &&
                                        !lights &&
                                        'cursor-default opacity-55',
                                    !turn && 'cursor-default',
                                    dimmed && 'opacity-55',
                                    picked === name &&
                                        'ring-[3px] ring-primary ring-offset-2 ring-offset-background',
                                    arriving &&
                                        'motion-safe:animate-room-enter',
                                    !arriving &&
                                        dealt &&
                                        'motion-safe:animate-room-enter',
                                )}
                                style={{
                                    gridRow: row,
                                    gridColumn: `${column} / span 2`,
                                    width: `calc(100% - ${GAP_PX}px)`,
                                    ...(arriving
                                        ? { animationDelay: `${drawAt}ms` }
                                        : dealt
                                          ? {
                                                animationDelay: `${index * 45}ms`,
                                            }
                                          : {}),
                                }}
                            >
                                <TileSvg
                                    tile={name}
                                    className="size-full drop-shadow-[0_1px_1px_rgb(0_0_0/0.25)]"
                                />
                                {flipping && (
                                    <span
                                        data-flip-back
                                        aria-hidden
                                        className="absolute inset-0 opacity-0"
                                    >
                                        <BackSvg className="size-full" />
                                    </span>
                                )}
                                {lock && (
                                    <span
                                        aria-hidden
                                        className="absolute -top-1.5 -right-1.5 grid size-5 place-items-center rounded-full border bg-card text-foreground shadow-sm"
                                    >
                                        <Lock className="size-3" />
                                    </span>
                                )}
                                {ticks !== null && lights && (
                                    <span
                                        aria-hidden
                                        className={cn(
                                            'absolute -top-1.5 -right-1.5 grid size-5 place-items-center rounded-[5px] border-2 shadow-sm',
                                            ticked
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'border-foreground/70 bg-card',
                                        )}
                                    >
                                        {ticked && (
                                            <Check
                                                strokeWidth={3}
                                                className="size-3.5"
                                            />
                                        )}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
            </div>
            {off > 0 && (
                <span className="pointer-events-none absolute top-1 right-2 rounded-full bg-foreground/80 px-2 py-0.5 text-[11px] font-semibold text-background tabular-nums">
                    {t('rooms.domino.off_edge', { count: off })}
                </span>
            )}
        </div>
    );
}
