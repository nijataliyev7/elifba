import { useEffect, useRef } from 'react';
import type { RefObject } from 'react';
import { labelLeft, POINTS_MS } from '@/components/rooms/domino/points';
import { reducedMotion } from '@/components/rooms/motion-dom';
import { cn } from '@/lib/utils';

/** How long the label rises over its tile, in ms. */
const RISE_MS = 260;

/** How long before it shows the label first looks for its tile. */
const MEASURE_BEFORE_MS = 60;

/** How large the label is as it lands on its side's balance. */
const LANDS_SCALE = 0.5;

/** Where the label stands over its tile: centred above it. */
const OVER = 'translate(-50%, -120%)';

/**
 * A play's points on every device that saw the play arrive («uçan»,
 * docs/frontend.md rule 15 "Telefon 365", ADR 039 decisions 50 and 59):
 * «:name +:points yerdən» — «Siz …» on the player's own phone — rises over
 * the play's last tile as it settles (`POINTS_MS.shown`), stands, flies to
 * its side's balance in the strip from `POINTS_MS.flies` and is gone as it
 * lands (`POINTS_MS.lands`), when the strip's count changes. Under
 * `prefers-reduced-motion` it stands still over the tile from `shown` to
 * `still`. It is drawn over the page (`root`), not inside the table, so it
 * may leave the felt for the strip and stand over a sheet that rises
 * under it. It stands over the tile on the table (`svg [data-tile]`) and
 * follows it until it flies — the table may lay the line out again within
 * the moment, as a hand's end or the line under it changes its box —; it
 * flies to the balance in the strip (`[data-strip-side]`) from where it
 * then stands, and where the strip shows no such side it fades where it
 * stands. Over a tile at the felt's edge it stands as far in as keeps it
 * whole, 8px inside the viewport (`labelLeft()`), and once it landed — or,
 * still, went — it leaves the layout: nothing of it is cut or widens the
 * page. Its moments count from when it is drawn — the moment the page saw
 * begin. It takes no tap.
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

    useEffect(() => {
        const label = element.current;
        const box = root.current;

        if (label === null || box === null) {
            return;
        }

        const born = performance.now();
        const still = reducedMotion();
        // Until it flies — or, standing still, until it goes — it stands over the tile wherever the table lays it.
        const follows = still ? POINTS_MS.still : POINTS_MS.flies;
        const animations: Animation[] = [];
        let frame = 0;

        const place = () => {
            const over = box.querySelector(`svg [data-tile="${tile}"]`);

            if (over !== null) {
                const frameBox = box.getBoundingClientRect();
                const rect = over.getBoundingClientRect();

                label.style.left = `${labelLeft({
                    centre: rect.left + rect.width / 2,
                    width: label.offsetWidth,
                    frameLeft: frameBox.left,
                    viewport: document.documentElement.clientWidth,
                })}px`;
                label.style.top = `${rect.top - frameBox.top}px`;
                label.style.visibility = 'visible';
            }

            if (performance.now() - born < follows) {
                frame = window.requestAnimationFrame(place);
            }
        };
        // Landed — or, standing still, gone —, it leaves the layout, so nothing of it widens the page.
        const done = () => {
            window.cancelAnimationFrame(frame);
            label.style.display = 'none';
        };
        const looks = window.setTimeout(
            place,
            Math.max(0, POINTS_MS.shown - MEASURE_BEFORE_MS),
        );

        if (still) {
            const stands = label.animate([{ opacity: 1 }, { opacity: 1 }], {
                delay: POINTS_MS.shown,
                duration: POINTS_MS.still - POINTS_MS.shown,
                fill: 'none',
            });

            stands.onfinish = done;
            animations.push(stands);

            return () => {
                window.clearTimeout(looks);
                window.cancelAnimationFrame(frame);
                animations.forEach((animation) => animation.cancel());
            };
        }

        // It rises and stands, held at its last frame until the flight takes over.
        const stands = POINTS_MS.flies - POINTS_MS.shown;

        animations.push(
            label.animate(
                [
                    {
                        opacity: 0,
                        transform: 'translate(-50%, -50%) scale(0.6)',
                    },
                    {
                        opacity: 1,
                        transform: `${OVER} scale(1)`,
                        offset: RISE_MS / stands,
                    },
                    { opacity: 1, transform: `${OVER} scale(1)` },
                ],
                {
                    delay: POINTS_MS.shown,
                    duration: stands,
                    easing: 'ease-out',
                    fill: 'forwards',
                },
            ),
        );

        const flies = window.setTimeout(() => {
            window.cancelAnimationFrame(frame);

            const frameBox = box.getBoundingClientRect();
            const balance = box.querySelector(`[data-strip-side="${side}"]`);
            const to = balance?.getBoundingClientRect() ?? null;
            const x = parseFloat(label.style.left) || 0;
            const y = parseFloat(label.style.top) || 0;
            // It lands on the balance, at half its size, as far in as keeps it whole: every frame of the flight is then inside.
            const dx =
                to === null
                    ? 0
                    : labelLeft({
                          centre: to.left + to.width / 2,
                          width: label.offsetWidth * LANDS_SCALE,
                          frameLeft: frameBox.left,
                          viewport: document.documentElement.clientWidth,
                      }) - x;
            const dy =
                to === null ? 0 : to.top + to.height / 2 - frameBox.top - y;
            const flight = label.animate(
                [
                    { opacity: 1, transform: `${OVER} scale(1)` },
                    {
                        opacity: to === null ? 0 : 0.2,
                        transform: `translate(calc(-50% + ${dx}px), calc(-50% + ${dy}px)) scale(${LANDS_SCALE})`,
                    },
                ],
                {
                    duration: POINTS_MS.lands - POINTS_MS.flies,
                    easing: 'ease-in-out',
                    fill: 'none',
                },
            );

            flight.onfinish = done;
            animations.forEach((animation) => animation.cancel());
            animations.push(flight);
        }, POINTS_MS.flies);

        return () => {
            window.clearTimeout(looks);
            window.clearTimeout(flies);
            window.cancelAnimationFrame(frame);
            animations.forEach((animation) => animation.cancel());
        };
    }, [root, tile, side]);

    return (
        <span
            ref={element}
            aria-hidden
            data-points-label={words.number}
            data-points-tile={tile}
            className={cn(
                'pointer-events-none invisible absolute top-0 left-0 z-40 inline-block rounded-full border bg-card whitespace-pre text-card-foreground opacity-0 shadow-[0_4px_12px_rgb(0_0_0/0.25)]',
                big
                    ? 'px-[2.4vh] py-[0.8vh] text-[2.6vh]'
                    : 'px-2.5 py-[3px] text-xs',
            )}
            style={{ transform: OVER }}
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
