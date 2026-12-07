import { Check, Copy, Shuffle, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import {
    browserDigest,
    checkSeal,
    firstLetter,
    openedText,
    PILE_ACROSS,
    PLACE_GAP_PX,
    PLACE_PX,
    sealShort,
    thrownSeats,
    thrownWords,
} from '@/components/rooms/domino/pile';
import type { DealPlace, SealCheck } from '@/components/rooms/domino/pile';
import { BackSvg, TileSvg } from '@/components/rooms/domino/tile';
import { reducedMotion } from '@/components/rooms/motion-dom';
import { secondsUntil } from '@/components/rooms/use-server-now';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { RoomDominoPile } from '@/rooms/contract';

/*
 * The face-down pile's parts (docs/frontend.md rule 15 "Domino" → "Tiles
 * taken face down", ADR 038 decisions 125–128): the 28 places at the deal,
 * «Bazar»'s panel, a pile opened — after a hand, or thrown by R4 — and the
 * seal's line with its dialog. Each draws the state: which places are free
 * and whose a taken one is; a tile only under a place of an open pile. No
 * mark on a place but who took it, and nothing moves or sounds differently
 * for what lies under it.
 */

/** A place's size and gap: on a phone 44px and 4px (decision 125); on the screen fitted to its box. */
export type PlaceSize = { size: number; gap: number };

export const PHONE_PLACE: PlaceSize = { size: PLACE_PX, gap: PLACE_GAP_PX };

/** The largest place on the screen whose four rows of seven — and a line under them — fit `box`. */
export function screenPlace(box: { width: number; height: number }): PlaceSize {
    const size = Math.max(
        24,
        Math.floor(
            Math.min(
                box.width / (PILE_ACROSS + (PILE_ACROSS - 1) * 0.12),
                (box.height * 0.84) / (4 + 3 * 0.12),
            ),
        ),
    );

    return { size, gap: Math.round(size * 0.12) };
}

/** The grid of seven places a row. */
function gridStyle(place: PlaceSize, rows: number) {
    return {
        gridTemplateColumns: `repeat(${PILE_ACROSS}, ${place.size}px)`,
        gridTemplateRows: `repeat(${rows}, ${place.size}px)`,
        gap: place.gap,
    };
}

/** A tile's back standing upright in a place, as large as the place lets it. */
function UprightBack({ big }: { big: boolean }) {
    return (
        <BackSvg
            className={cn(
                'h-[88%] w-auto drop-shadow-[0_1px_1px_rgb(0_0_0/0.3)]',
                big && 'drop-shadow-[0_0.2vh_0.3vh_rgb(0_0_0/0.35)]',
            )}
        />
    );
}

/**
 * The 28 places at the deal (decision 125): a free place a tile's back
 * upright — a button on a seat's phone while it may take more, named
 * «Bağlı daş :number» —, a posted place lifted in a `primary` ring until
 * the state answers, the viewer's own a slot with `Check` («Sizin
 * daşınız») and another seat's a slot with a dashed edge and that seat's
 * first letter («:name götürdü»). Under it the seal's first eight
 * characters, words and no button.
 */
export function DealPile({
    pile,
    places,
    nameOf,
    onTap,
    place,
    big = false,
}: {
    pile: RoomDominoPile;
    places: DealPlace[];
    nameOf: (seat: number) => string;
    onTap?: (place: number) => void;
    place: PlaceSize;
    big?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <div
            data-pile={`${pile.hand}.${pile.try}`}
            className="flex flex-col items-center"
            style={{ gap: big ? '1.2vh' : 4 }}
        >
            <div
                role="group"
                aria-label={t('rooms.domino.pick.pile')}
                className="grid"
                style={gridStyle(place, 4)}
            >
                {places.map((one) => {
                    const name = t('rooms.domino.pick.place', {
                        number: one.place,
                    });
                    const slot = cn(
                        'grid size-full place-items-center',
                        big ? 'rounded-[1vh]' : 'rounded-lg',
                    );

                    if (one.kind === 'free' && one.tap && onTap !== undefined) {
                        return (
                            <button
                                key={one.place}
                                type="button"
                                data-place={one.place}
                                data-free=""
                                aria-label={name}
                                onClick={() => onTap(one.place)}
                                className={cn(
                                    slot,
                                    'outline-none focus-visible:ring-[3px] focus-visible:ring-white/80 active:scale-95 motion-reduce:active:scale-100',
                                )}
                            >
                                <UprightBack big={big} />
                            </button>
                        );
                    }

                    if (one.kind === 'free' || one.kind === 'lifted') {
                        return (
                            <span
                                key={one.place}
                                role="img"
                                data-place={one.place}
                                data-free=""
                                data-lifted={
                                    one.kind === 'lifted' ? '' : undefined
                                }
                                aria-label={name}
                                aria-busy={one.kind === 'lifted' || undefined}
                                className={cn(
                                    slot,
                                    one.kind === 'lifted' &&
                                        'ring-[3px] ring-primary',
                                )}
                            >
                                <UprightBack big={big} />
                            </span>
                        );
                    }

                    return (
                        <span
                            key={one.place}
                            role="img"
                            data-place={one.place}
                            data-by={one.kind === 'yours' ? 'you' : one.by}
                            aria-label={
                                one.kind === 'yours'
                                    ? t('rooms.domino.pick.yours')
                                    : t('rooms.domino.pick.taken', {
                                          name: nameOf(one.by),
                                      })
                            }
                            className={cn(
                                slot,
                                'border-dashed font-bold text-domino-ink',
                                big
                                    ? 'border-[0.3vh] text-[2.6vh]'
                                    : 'border-[1.5px] text-sm',
                            )}
                            style={{ borderColor: 'var(--domino-target)' }}
                        >
                            {one.kind === 'yours' ? (
                                <Check
                                    aria-hidden
                                    className={big ? 'size-[3vh]' : 'size-5'}
                                />
                            ) : (
                                <span aria-hidden>
                                    {firstLetter(nameOf(one.by))}
                                </span>
                            )}
                        </span>
                    );
                })}
            </div>
            <SealShort seal={pile.seal} big={big} />
        </div>
    );
}

/** «Möhür · 9c2e41d0»: the seal's first eight characters while its pile lies — words, never a button. */
export function SealShort({ seal, big }: { seal: string; big: boolean }) {
    const { t } = useTranslation();

    return (
        <p
            data-pile-seal={sealShort(seal)}
            className={cn(
                'leading-none text-domino-ink/85 tabular-nums',
                big ? 'text-[1.8vh]' : 'text-[11px]',
            )}
        >
            {t('rooms.domino.pile.seal')} ·{' '}
            <span className="font-mono">{sealShort(seal)}</span>
        </p>
    );
}

/**
 * An open pile (decisions 114, 127): the 28 places in their rows, each
 * tile face up and small with its taker's first letter under it — a tile
 * nobody took unmarked —; the places of the seats R4 names lifted in a
 * thrown deal. `onFelt`: drawn on the table's felt, its letters in
 * `--domino-ink`; otherwise on a card.
 */
export function OpenedPile({
    pile,
    nameOf,
    big = false,
    onFelt = false,
    tile,
}: {
    pile: RoomDominoPile;
    nameOf: (seat: number) => string;
    big?: boolean;
    onFelt?: boolean;
    /** A tile's height in px on a phone; on the screen its `vh`. */
    tile?: number;
}) {
    const { t } = useTranslation();
    const lifted = thrownSeats(pile);
    const height = tile ?? (big ? 4.4 : 30);

    return (
        <ol
            aria-label={t('rooms.domino.pile.opened')}
            data-opened-pile={`${pile.hand}.${pile.try}`}
            className="grid w-max grid-cols-7"
            style={{ gap: big ? '0.6vh 0.8vh' : '3px 6px' }}
        >
            {pile.places.map((one) => (
                <li
                    key={one.place}
                    data-opened={one.place}
                    data-tile={one.tile ?? undefined}
                    data-by={one.by ?? undefined}
                    aria-label={`${t('rooms.domino.pick.place', { number: one.place })}: ${one.tile ?? ''}${
                        one.by === null
                            ? ''
                            : ` — ${t('rooms.domino.pick.taken', { name: nameOf(one.by) })}`
                    }`}
                    className={cn(
                        'flex flex-col items-center',
                        one.by !== null &&
                            lifted.has(one.by) &&
                            '-translate-y-1 rounded-md ring-2 ring-[var(--domino-target)] ring-offset-1 ring-offset-transparent',
                    )}
                >
                    {one.tile !== null && (
                        <span
                            className="block aspect-[1/2]"
                            style={{
                                height: big ? `${height}vh` : `${height}px`,
                            }}
                        >
                            <TileSvg
                                tile={one.tile}
                                className="size-full drop-shadow-[0_1px_1px_rgb(0_0_0/0.25)]"
                            />
                        </span>
                    )}
                    <span
                        aria-hidden
                        className={cn(
                            'leading-tight font-semibold',
                            big ? 'h-[2vh] text-[1.6vh]' : 'h-3.5 text-[10px]',
                            onFelt
                                ? 'text-domino-ink'
                                : 'text-muted-foreground',
                        )}
                    >
                        {one.by === null ? '' : firstLetter(nameOf(one.by))}
                    </span>
                </li>
            ))}
        </ol>
    );
}

/** The device's check of an open pile's seal (decision 127), once a pile: null until it is done. */
export function useSealCheck(pile: RoomDominoPile | null): SealCheck | null {
    const text = openedText(pile);
    const seal = pile?.seal ?? null;
    const [check, setCheck] = useState<{
        seal: string;
        result: SealCheck;
    } | null>(null);

    useEffect(() => {
        if (pile === null || text === null || seal === null) {
            return;
        }

        let live = true;

        void checkSeal(pile, browserDigest()).then((result) => {
            if (live) {
                setCheck({ seal, result });
            }
        });

        return () => {
            live = false;
        };
    }, [pile, text, seal]);

    return check !== null && check.seal === seal ? check.result : null;
}

/**
 * The opened pile's part of a sheet (decision 127): «Daşların düzülüşü»,
 * the 28 places face up with their takers, and one line — «Möhür ·
 * 9c2e41d0» with `Check` and «Kodlar eynidir» once the device found the
 * SHA-256 of the opened text to be the seal, `X` and «Kodlar fərqlidir» if
 * it did not, the code alone without `crypto.subtle` — and a 44px `ghost`
 * «Möhürü yoxla» that opens the dialog.
 */
export function OpenedPart({
    pile,
    nameOf,
    big = false,
}: {
    pile: RoomDominoPile;
    nameOf: (seat: number) => string;
    big?: boolean;
}) {
    const { t } = useTranslation();
    const check = useSealCheck(pile);
    const [open, setOpen] = useState(false);
    const text = openedText(pile);
    const small = big ? 'text-[max(0.875rem,1.9vh)]' : 'text-xs';
    const words = big ? 'text-[max(0.9375rem,2.2vh)]' : 'text-sm';
    const icon = big ? 'size-[2.4vh] shrink-0' : 'size-4 shrink-0';

    if (text === null) {
        return null;
    }

    return (
        <section
            data-pile-opened={`${pile.hand}.${pile.try}`}
            className={cn('flex min-w-0 flex-col', big ? 'gap-[1vh]' : 'gap-2')}
        >
            <h3 className={cn('font-semibold text-muted-foreground', small)}>
                {t('rooms.domino.pile.opened')}
            </h3>
            <div className="max-w-full overflow-x-auto">
                <OpenedPile
                    pile={pile}
                    nameOf={nameOf}
                    big={big}
                    tile={big ? 3.6 : 28}
                />
            </div>
            <div className={cn('flex flex-wrap items-center gap-x-3', words)}>
                <p
                    data-seal-check={check ?? 'pending'}
                    className="flex min-w-0 flex-1 items-center gap-1.5"
                >
                    <span className="shrink-0">
                        {t('rooms.domino.pile.seal')} ·{' '}
                        <span className="font-mono">
                            {sealShort(pile.seal)}
                        </span>
                    </span>
                    {check === 'same' && (
                        <span className="flex items-center gap-1 font-medium">
                            <Check aria-hidden className={icon} />
                            {t('rooms.domino.pile.same')}
                        </span>
                    )}
                    {check === 'differs' && (
                        <span className="flex items-center gap-1 font-medium text-red-600 dark:text-red-400">
                            <X aria-hidden className={icon} />
                            {t('rooms.domino.pile.differs')}
                        </span>
                    )}
                </p>
                <Button
                    type="button"
                    variant="ghost"
                    data-seal-open
                    className={cn('shrink-0', big ? 'h-[5vh]' : 'h-11')}
                    onClick={() => setOpen(true)}
                >
                    {t('rooms.domino.pile.check')}
                </Button>
            </div>
            <SealDialog
                open={open}
                onOpenChange={setOpen}
                seal={pile.seal}
                text={text}
            />
        </section>
    );
}

/**
 * «Möhürü yoxla» (decision 127): the whole seal, «Açılan mətn», «Kopyala»
 * and one sentence that says what they are and nothing of what they
 * prove. It closes with its pile: the part that holds it is keyed by it.
 */
function SealDialog({
    open,
    onOpenChange,
    seal,
    text,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    seal: string;
    text: string;
}) {
    const { t } = useTranslation();
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (!copied) {
            return;
        }

        const timer = window.setTimeout(() => setCopied(false), 2000);

        return () => window.clearTimeout(timer);
    }, [copied]);

    const copy = () => {
        navigator.clipboard
            ?.writeText(text)
            .then(() => setCopied(true))
            .catch(() => {});
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[92dvh] flex-col gap-3 overflow-y-auto motion-reduce:animate-none">
                <DialogTitle>{t('rooms.domino.pile.check')}</DialogTitle>
                <DialogDescription>
                    {t('rooms.domino.pile.about')}
                </DialogDescription>
                <div className="flex flex-col gap-1">
                    <span className="text-xs font-semibold text-muted-foreground">
                        {t('rooms.domino.pile.seal')}
                    </span>
                    <code
                        data-seal-full
                        className="rounded-md bg-muted px-2 py-1.5 font-mono text-xs break-all"
                    >
                        {seal}
                    </code>
                </div>
                <div className="flex flex-col gap-1">
                    <span className="text-xs font-semibold text-muted-foreground">
                        {t('rooms.domino.pile.text')}
                    </span>
                    <code
                        data-opened-text
                        className="rounded-md bg-muted px-2 py-1.5 font-mono text-xs break-all"
                    >
                        {text}
                    </code>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    className="h-11 self-start"
                    onClick={copy}
                >
                    {copied ? <Check aria-hidden /> : <Copy aria-hidden />}
                    {t('rooms.domino.pile.copy')}
                </Button>
            </DialogContent>
        </Dialog>
    );
}

/**
 * A thrown deal on the table (decision 114): the pile turned face up in
 * the table's place, the places of the seat the rule names lifted, under
 * R4's sentence with `Shuffle` and the seconds to the next pile. Nobody
 * taps; the next pile is laid by itself.
 */
export function ThrownPile({
    pile,
    nameOf,
    now,
    big = false,
}: {
    pile: RoomDominoPile;
    nameOf: (seat: number) => string;
    now: number | null;
    big?: boolean;
}) {
    const { t } = useTranslation();
    const words = thrownWords(pile.thrown?.why ?? [], nameOf);
    const until = pile.thrown?.until_ms ?? null;

    return (
        <div
            data-thrown={`${pile.hand}.${pile.try}`}
            className={cn(
                'flex flex-col items-center text-domino-ink',
                big ? 'gap-[1.6vh]' : 'gap-1.5',
            )}
        >
            <div
                role="status"
                className={cn(
                    'flex flex-col items-center text-center font-semibold motion-safe:animate-room-pop',
                    big
                        ? 'text-[max(1.125rem,3vh)]'
                        : 'text-[13px] leading-tight',
                )}
            >
                {words.map((one) => (
                    <p
                        key={one.key + one.params.name}
                        className="flex items-center gap-1.5"
                    >
                        <Shuffle
                            aria-hidden
                            className={
                                big ? 'size-[3vh] shrink-0' : 'size-4 shrink-0'
                            }
                        />
                        {t(one.key, one.params)}
                    </p>
                ))}
                {until !== null && (
                    <span className="font-normal tabular-nums opacity-85">
                        {secondsUntil(until, now)}
                    </span>
                )}
            </div>
            <OpenedPile
                pile={pile}
                nameOf={nameOf}
                big={big}
                onFelt
                tile={big ? 5.4 : 30}
            />
        </div>
    );
}

/**
 * «Bazar»'s panel on the seat's phone (decision 126): its free places in
 * the order of their numbers, seven to a row, each a 44 × 44px button — a
 * draw's first tap of two lifts its place in a `primary` ring, the posted
 * places stand lifted until the state answers — and the seal's line.
 */
export function BoneyardPanel({
    pile,
    free,
    lifted,
    drawing,
    onTap,
}: {
    pile: RoomDominoPile;
    free: number[];
    lifted: number | null;
    drawing: number[] | null;
    onTap: (place: number) => void;
}) {
    const { t } = useTranslation();
    const rows = Math.max(1, Math.ceil(free.length / PILE_ACROSS));

    return (
        <div
            data-boneyard-panel
            className="flex flex-col items-center gap-1 rounded-xl bg-black/35 px-2 pt-2 pb-1.5 shadow-[0_-4px_14px_rgb(0_0_0/0.3)] backdrop-blur-[1px]"
        >
            <div
                role="group"
                aria-label={t('rooms.domino.boneyard', { count: free.length })}
                className="grid"
                style={gridStyle(PHONE_PLACE, rows)}
            >
                {free.map((place) => {
                    const up =
                        place === lifted || (drawing?.includes(place) ?? false);

                    return (
                        <button
                            key={place}
                            type="button"
                            data-place={place}
                            data-free=""
                            data-lifted={up ? '' : undefined}
                            aria-label={t('rooms.domino.pick.place', {
                                number: place,
                            })}
                            aria-pressed={place === lifted}
                            disabled={drawing !== null}
                            onClick={() => onTap(place)}
                            className={cn(
                                'grid size-full place-items-center rounded-lg outline-none focus-visible:ring-[3px] focus-visible:ring-white/80 disabled:cursor-default',
                                up && 'ring-[3px] ring-primary',
                            )}
                        >
                            <UprightBack big={false} />
                        </button>
                    );
                })}
            </div>
            <SealShort seal={pile.seal} big={false} />
        </div>
    );
}

/**
 * The backs that left the pile in a moment the page saw (decision 128):
 * each flies from its place — or from «Bazar» — to its taker's chip, or to
 * the viewer's hand for its own, in the flight's 280 ms, transform and
 * opacity only; nothing under reduced motion. Keyed by its moment, so a
 * state drawn again flies nothing again.
 */
export function PlaceFlights({
    leaving,
    viewerSeat,
    box,
    chips,
    hand,
    big = false,
}: {
    leaving: { place: number; by: number }[];
    viewerSeat: number | null;
    box: RefObject<HTMLElement | null>;
    chips: RefObject<(HTMLElement | null)[]>;
    hand?: RefObject<HTMLElement | null>;
    big?: boolean;
}) {
    const backs = useRef<(HTMLDivElement | null)[]>([]);
    const flown = useRef(false);

    useLayoutEffect(() => {
        const table = box.current;

        if (flown.current || table === null) {
            return;
        }

        flown.current = true;

        if (reducedMotion()) {
            return;
        }

        const frame = table.getBoundingClientRect();
        const centre = (rect: DOMRect): [number, number] => [
            rect.left + rect.width / 2 - frame.left,
            rect.top + rect.height / 2 - frame.top,
        ];
        const boneyard = table.querySelector('[data-boneyard]');

        leaving.forEach(({ place, by }, index) => {
            const back = backs.current[index];
            const from =
                table.querySelector(`[data-place="${place}"]`) ?? boneyard;
            const to =
                by === viewerSeat
                    ? (hand?.current ?? chips.current[by] ?? null)
                    : (chips.current[by] ?? null);

            if (
                back === null ||
                back === undefined ||
                from === null ||
                to === null
            ) {
                return;
            }

            const [x0, y0] = centre(from.getBoundingClientRect());
            const [x1, y1] = centre(to.getBoundingClientRect());

            back.animate(
                [
                    {
                        transform: `translate(${x0}px, ${y0}px) translate(-50%, -50%) scale(1)`,
                        opacity: 1,
                    },
                    {
                        transform: `translate(${x1}px, ${y1}px) translate(-50%, -50%) scale(0.7)`,
                        opacity: 0,
                    },
                ],
                {
                    duration: 280,
                    delay: Math.min(index * 30, 150),
                    easing: 'ease-in-out',
                    fill: 'both',
                },
            );
        });
    }, [leaving, viewerSeat, box, chips, hand]);

    return (
        <div
            aria-hidden
            className="pointer-events-none absolute inset-0 z-20 overflow-visible"
        >
            {leaving.map(({ place }, index) => (
                <div
                    key={place}
                    ref={(element) => {
                        backs.current[index] = element;
                    }}
                    data-flying-back={place}
                    className={cn(
                        'absolute top-0 left-0 opacity-0',
                        big ? 'h-[6vh] w-[3vh]' : 'h-9 w-[18px]',
                    )}
                >
                    <BackSvg className="size-full drop-shadow-[0_2px_3px_rgb(0_0_0/0.35)]" />
                </div>
            ))}
        </div>
    );
}
