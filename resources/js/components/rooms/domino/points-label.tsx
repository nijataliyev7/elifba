import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import { POINTS_MS } from '@/components/rooms/domino/points';
import { reducedMotion } from '@/components/rooms/motion-dom';
import { cn } from '@/lib/utils';

/** How long the label rises over its tile, in ms. */
const RISE_MS = 260;

/** How long before it shows the label finds its tile: the line may be laid out again in the moment's first frames (a hand's end changes the table's box). */
const MEASURE_BEFORE_MS = 60;

/**
 * A play's points on every device that saw the play arrive («uçan»,
 * docs/frontend.md rule 15 "Telefon 365", ADR 039 decision 50): «:name
 * +:points yerdən» — «Siz …» on the player's own phone — rises over the
 * play's last tile as it settles (`POINTS_MS.shown`), stands, flies to its
 * side's balance in the strip from `POINTS_MS.flies` and is gone as it
 * lands (`POINTS_MS.lands`), when the strip's count changes. Under
 * `prefers-reduced-motion` it stands still over the tile from `shown` to
 * `still`. It is drawn over the page (`root`), not inside the table, so it
 * may leave the felt for the strip and stand over a sheet that rises
 * under it; it finds the tile on the table (`[data-tile]`) and the balance
 * in the strip (`[data-strip-side]`) where they are drawn, and where the
 * strip shows no such side it fades where it stands. Its moments count
 * from when it is drawn — the moment the page saw begin —; it finds the
 * tile just before it shows, once the table has laid the line out for the
 * box it has in this moment. It takes no tap.
 */
export function PointsLabel({
    root,
    tile,
    side,
    words,
    big = false,
}: {
    root: RefObject<HTMLElement | null>;
    /** The play's last tile, over which it rises. */
    tile: string;
    /** The strip's key of the side it flies to. */
    side: string;
    /** «:name +:points yerdən» as the page's words say it, cut round the points, which stand larger (`pointsWords()`). */
    words: { before: string; number: string; after: string };
    big?: boolean;
}) {
    const element = useRef<HTMLSpanElement>(null);
    const [born] = useState(() => performance.now());
    const [at, setAt] = useState<{ x: number; y: number } | null>(null);

    // Where the tile lies just before the label shows: over it, centred.
    useEffect(() => {
        const timer = window.setTimeout(
            () => {
                const box = root.current;
                const over = box?.querySelector(`[data-tile="${tile}"]`);

                if (box === null || over === null || over === undefined) {
                    return;
                }

                const frame = box.getBoundingClientRect();
                const rect = over.getBoundingClientRect();

                setAt({
                    x: rect.left + rect.width / 2 - frame.left,
                    y: rect.top - frame.top,
                });
            },
            Math.max(0, POINTS_MS.shown - MEASURE_BEFORE_MS),
        );

        return () => window.clearTimeout(timer);
    }, [root, tile]);

    useLayoutEffect(() => {
        const label = element.current;
        const box = root.current;

        if (label === null || box === null || at === null) {
            return;
        }

        // The moments count from the label's moment, not from when it found its tile.
        const delay = Math.max(0, born + POINTS_MS.shown - performance.now());

        if (reducedMotion()) {
            const still = label.animate([{ opacity: 1 }, { opacity: 1 }], {
                delay,
                duration: POINTS_MS.still - POINTS_MS.shown,
                fill: 'none',
            });

            return () => still.cancel();
        }

        const frame = box.getBoundingClientRect();
        const balance = box.querySelector(`[data-strip-side="${side}"]`);
        const to = balance?.getBoundingClientRect() ?? null;
        const dx = to === null ? 0 : to.left + to.width / 2 - frame.left - at.x;
        const dy = to === null ? 0 : to.top + to.height / 2 - frame.top - at.y;
        const span = POINTS_MS.lands - POINTS_MS.shown;
        const base = 'translate(-50%, -120%)';
        const flight = label.animate(
            [
                { opacity: 0, transform: 'translate(-50%, -50%) scale(0.6)' },
                {
                    opacity: 1,
                    transform: `${base} scale(1)`,
                    offset: RISE_MS / span,
                },
                {
                    opacity: 1,
                    transform: `${base} scale(1)`,
                    offset: (POINTS_MS.flies - POINTS_MS.shown) / span,
                },
                {
                    opacity: to === null ? 0 : 0.2,
                    transform: `translate(calc(-50% + ${dx}px), calc(-50% + ${dy}px)) scale(0.5)`,
                },
            ],
            {
                delay,
                duration: span,
                easing: 'ease-in-out',
                fill: 'none',
            },
        );

        return () => flight.cancel();
    }, [root, side, at, born]);

    if (at === null) {
        return null;
    }

    return (
        <span
            ref={element}
            aria-hidden
            data-points-label={words.number}
            data-points-tile={tile}
            className={cn(
                'pointer-events-none absolute z-40 inline-block rounded-full border bg-card whitespace-pre text-card-foreground opacity-0 shadow-[0_4px_12px_rgb(0_0_0/0.25)]',
                big
                    ? 'px-[2.4vh] py-[0.8vh] text-[2.6vh]'
                    : 'px-2.5 py-[3px] text-xs',
            )}
            style={{
                left: at.x,
                top: at.y,
                transform: 'translate(-50%, -120%)',
            }}
        >
            <span className="font-semibold">{words.before}</span>
            <b
                className={cn(
                    'font-extrabold tabular-nums',
                    big ? 'text-[3.6vh]' : 'text-base',
                )}
            >
                {words.number}
            </b>
            <span className="font-medium text-muted-foreground">
                {words.after}
            </span>
        </span>
    );
}
