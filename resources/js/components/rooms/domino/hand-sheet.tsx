import {
    Ban,
    ChevronDown,
    ChevronsRight,
    CircleCheck,
    Flame,
    Hand,
    Hourglass,
    Landmark,
    Spline,
    TrendingUp,
} from 'lucide-react';
import { useState } from 'react';
import type { LucideIcon } from 'lucide-react';
import {
    dominoSeatName,
    dominoSideName,
    sideTone,
} from '@/components/rooms/domino/names';
import {
    sheetView,
    sheetView365,
    toTarget,
} from '@/components/rooms/domino/sheet';
import type {
    SheetLine,
    SheetLine365,
    SheetWords,
} from '@/components/rooms/domino/sheet';
import { sideKey } from '@/components/rooms/domino/sides';
import { OpenedPart } from '@/components/rooms/domino/pile-parts';
import { sheetColumns } from '@/components/rooms/domino/stage';
import { TileSvg } from '@/components/rooms/domino/tile';
import { Button } from '@/components/ui/button';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { secondsUntil } from '@/components/rooms/use-server-now';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type {
    RoomComputerLevel,
    RoomDomino365LedgerLine,
    RoomLedgerLine,
    RoomPlayer,
} from '@/rooms/contract';

/** A line of the account's icon: written to a balance, waiting, burnt, the bank's — and «Telefon 365»'s, what the 300 line kept. */
const LINE_ICONS: Record<RoomLedgerLine | RoomDomino365LedgerLine, LucideIcon> =
    {
        gained: TrendingUp,
        opened: TrendingUp,
        released: TrendingUp,
        bank_taken: TrendingUp,
        waited: Hourglass,
        burnt_rival: Flame,
        burnt_third: Flame,
        bank_burnt: Flame,
        bank_added: Landmark,
        capped: Ban,
    };

/**
 * A hand's sheet (docs/frontend.md rule 15 "Domino" → "The sheet", ADR 038
 * decision 49): it opens by itself in the pause after a hand — on a phone
 * a sheet from the bottom over the table and the hand, on the screen
 * (`big`) a panel in the middle — and under the final once the game is
 * over (`still`). Top to bottom: «Əl :number bitdi» and how it ended;
 * every seat's tiles left, face up, small, with their count — «0-0 tək
 * qalıb: 10 xal» where it applies; in a blocked hand each side's count and
 * why it was won; every line of the account as a sentence, in order, by
 * its side's mark and an icon — a burnt amount in words with `Flame`; the
 * balances after it and how far each stands from 101; who opens next and
 * why; and a bar that runs out as the next hand is dealt. Every number is
 * the state's.
 *
 * On the screen's panel it stands in two columns (`sheetColumns()`) — the
 * hand's tiles and counts beside the account, the balances, who opens next
 * and the bar — and the screen fits it to the table (`ScreenFit`); each
 * seat's tiles left are a row of their own, so a name is never squeezed
 * out by its tiles.
 *
 * On a page that saw the hand end it rises when the hand's steps are over
 * (`rises`, ms into the moment); otherwise, and under reduced motion, it is
 * there at once.
 *
 * «Telefon 365» (docs/frontend.md rule 15 "Telefon 365" → "The sheet", ADR
 * 039 decision 45): after the counts, what each side scored from the ends
 * in the hand («Yerdən: 35 : 20») and the bonus with its rounding in the
 * state's numbers («Əldən: 12 → 15»); its account's lines — the bonus and
 * the pot written («Seka alındı»), a tied hand's pips to the pot, what the
 * 300 line kept —; the balances «365-ə qədər: :count»; no «gözləmə».
 */
export function HandSheet({
    drawn,
    target,
    players,
    computer,
    viewer,
    now,
    rises = null,
    big = false,
    still = false,
    seat = null,
    onGoOn,
    goingOn = false,
    className,
}: {
    drawn: DominoDrawn;
    target: number;
    players: RoomPlayer[];
    computer: RoomComputerLevel | null;
    viewer: string | null;
    now: number | null;
    rises?: number | null;
    big?: boolean;
    /** Under the final: no bar, no next hand. */
    still?: boolean;
    /** The viewer's seat at the table, on its phone: «Növbəti əl» is its to say (decision 148). */
    seat?: number | null;
    onGoOn?: () => void;
    /** «Növbəti əl» posted, until the state says so. */
    goingOn?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();
    const { domino, classic, phoned } = drawn;
    const nameOf = (seat: number) =>
        dominoSeatName(t, players, domino, computer, seat);
    const sideName = (side: number) => {
        const one = domino.sides.find((each) => each.side === side);

        return one === undefined
            ? ''
            : dominoSideName(
                  t,
                  players,
                  domino,
                  computer,
                  viewer,
                  sideKey(domino, one),
              );
    };
    const view365 =
        phoned !== null ? sheetView365(phoned, nameOf, sideName) : null;
    const view = phoned !== null ? view365 : sheetView(classic, nameOf);
    // «Telefon 365»'s own sentences: the ends' points and the bonus.
    const own: SheetWords[] =
        view365 === null
            ? []
            : [
                  view365.scored,
                  ...(view365.bonus === null ? [] : [view365.bonus]),
              ];
    const lines: (SheetLine | SheetLine365)[] = view?.lines ?? [];
    const until = view?.until ?? null;
    // How long the pause had left when the sheet was first drawn: the bar runs out from there.
    const [total] = useState(() =>
        until === null || now === null ? null : Math.max(1, until - now),
    );

    if (view === null) {
        return null;
    }

    const columns = sheetColumns(big, still);
    // A hand taken by hand opens its pile (ADR 038 decision 127): under the tiles left, on the screen in the second column.
    const opened =
        domino.pile === null || domino.pile.open === null ? null : (
            <OpenedPart
                key={`${domino.pile.hand}.${domino.pile.try}`}
                pile={domino.pile}
                nameOf={nameOf}
                big={big}
            />
        );
    // The two parts of the sheet: the hand's tiles and counts, then the account; side by side on the screen's panel.
    const part = cn('flex min-w-0 flex-col', big ? 'gap-[1.6vh]' : 'gap-3');

    const mark = (side: number | null) => {
        const tone = sideTone(domino, viewer, side);

        return (
            <span
                aria-hidden
                className={cn(
                    'shrink-0 rounded-full',
                    big ? 'size-[1.4vh]' : 'size-2.5',
                    tone === 'left'
                        ? 'bg-rival-left'
                        : tone === 'right'
                          ? 'bg-rival-right'
                          : 'bg-muted-foreground',
                )}
            />
        );
    };
    const text = big ? 'text-[max(0.9375rem,2.2vh)]' : 'text-sm';
    const small = big ? 'text-[max(0.875rem,1.9vh)]' : 'text-xs';
    const icon = big ? 'size-[2.4vh] shrink-0' : 'size-4 shrink-0';
    const left = until === null ? null : secondsUntil(until, now);
    const share =
        until === null || total === null || now === null
            ? 0
            : Math.max(0, Math.min(1, (until - now) / total));
    const goOn = domino.sheet?.go_on ?? null;
    const mayGoOn =
        !big &&
        !still &&
        goOn !== null &&
        seat !== null &&
        onGoOn !== undefined &&
        goOn.awaited.includes(seat);
    const wentOn =
        mayGoOn && (goingOn || (seat !== null && goOn.by.includes(seat)));

    // The hand's tiles left, each seat a row: a name never gives way to the tiles beside it.
    const leftPart = (
        <div className="flex flex-col gap-1.5">
            <h3 className={cn('font-semibold text-muted-foreground', small)}>
                {t('rooms.domino.sheet.left')}
            </h3>
            <ul
                className={cn(
                    'grid grid-cols-1',
                    big ? 'gap-[1vh]' : 'gap-1.5',
                )}
            >
                {view.left.map((seat) => (
                    <li
                        key={seat.seat}
                        data-left={seat.seat}
                        className={cn('flex items-center gap-2', text)}
                    >
                        {mark(domino.seats[seat.seat]?.side ?? null)}
                        <span className="min-w-[6rem] flex-1 truncate">
                            {nameOf(seat.seat)}
                        </span>
                        <span className="flex shrink-0 gap-0.5">
                            {seat.tiles.map((tile) => (
                                <TileSvg
                                    key={tile}
                                    tile={tile}
                                    className={
                                        big ? 'h-[4vh] w-[2vh]' : 'h-7 w-3.5'
                                    }
                                />
                            ))}
                        </span>
                        <span className="min-w-14 shrink-0 text-right font-semibold tabular-nums">
                            {seat.loneBlank
                                ? t('rooms.domino.sheet.lone_blank', {
                                      count: seat.pips,
                                  })
                                : t('rooms.game.points', { count: seat.pips })}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
    const countsPart = view.counts !== null && (
        <div className={cn('flex flex-col gap-1', text)}>
            <p className="flex flex-wrap gap-x-4 gap-y-1">
                {view.counts.map((count) => (
                    <span
                        key={count.side}
                        className="flex items-center gap-1.5"
                    >
                        {mark(count.side)}
                        {sideName(count.side)}:{' '}
                        <b className="tabular-nums">{count.pips}</b>
                    </span>
                ))}
            </p>
            {view.lower !== null && (
                <p className="font-medium">
                    {t(view.lower.key, view.lower.params)}
                </p>
            )}
        </div>
    );
    const ownPart = own.length > 0 && (
        <ul className={cn('flex flex-col gap-1', text)}>
            {own.map((words, index) => {
                const Icon = index === 0 ? Spline : Hand;

                return (
                    <li
                        key={words.key}
                        data-sheet-own={words.key}
                        className="flex items-center gap-2 font-medium"
                    >
                        <Icon aria-hidden className={icon} />
                        <span className="min-w-0 tabular-nums">
                            {t(words.key, words.params)}
                        </span>
                    </li>
                );
            })}
        </ul>
    );
    const linesPart = lines.length > 0 && (
        <ol className="flex flex-col gap-1.5">
            {lines.map((line, index) => {
                const Icon = LINE_ICONS[line.line];
                const burnt = 'burnt' in line && line.burnt;

                return (
                    <li
                        key={index}
                        data-line={line.line}
                        className={cn('flex items-center gap-2', text)}
                    >
                        {mark(line.side)}
                        <Icon
                            aria-hidden
                            className={cn(
                                icon,
                                burnt && 'text-red-600 dark:text-red-400',
                            )}
                        />
                        <span className="min-w-0">
                            {line.side !== null && (
                                <span className="font-semibold">
                                    {sideName(line.side)}:{' '}
                                </span>
                            )}
                            {t(line.key, line.params)}
                        </span>
                    </li>
                );
            })}
        </ol>
    );
    const balancesPart = (
        <ul className={cn('flex flex-col gap-1', text)}>
            {domino.sides.map((side) => (
                <li
                    key={side.side}
                    data-balance={side.side}
                    className="flex items-center gap-2"
                >
                    {mark(side.side)}
                    <span className="min-w-0 flex-1 truncate font-medium">
                        {sideName(side.side)}
                    </span>
                    <b className="tabular-nums">{side.balance}</b>
                    <span className={cn('text-muted-foreground', small)}>
                        {t(
                            phoned !== null
                                ? 'rooms.domino.sheet.to_target_365'
                                : 'rooms.domino.sheet.to_target',
                            { count: toTarget(side.balance, target) },
                        )}
                    </span>
                </li>
            ))}
        </ul>
    );
    const nextPart = view.next !== null && !still && (
        <p className={cn('flex items-center gap-2 font-medium', text)}>
            <CircleCheck aria-hidden className={icon} />
            {t(view.next.key, {
                ...view.next.params,
                why:
                    typeof view.next.params.why === 'string'
                        ? t(view.next.params.why)
                        : '',
            })}
        </p>
    );
    const barPart = until !== null && !still && (
        <div className="flex flex-col gap-1">
            <div className="h-1.5 overflow-hidden rounded-full bg-muted">
                <div
                    className="h-full rounded-full bg-primary"
                    style={{ width: `${share * 100}%` }}
                />
            </div>
            <span className={cn('text-muted-foreground', small)}>
                {t('rooms.domino.sheet.until', { seconds: left ?? 0 })}
            </span>
        </div>
    );
    // «Növbəti əl» (decision 148): a seat the pause waits for says it once; the state says who did.
    const goOnPart = mayGoOn && goOn !== null && (
        <div className="flex flex-col gap-1">
            <Button
                type="button"
                data-go-on={wentOn ? 'said' : 'open'}
                className="h-11 w-full"
                disabled={wentOn}
                onClick={onGoOn}
            >
                {wentOn ? (
                    <Hourglass aria-hidden className={icon} />
                ) : (
                    <ChevronsRight aria-hidden className={icon} />
                )}
                {wentOn
                    ? t('rooms.domino.sheet.going_on', {
                          count: goOn.by.length,
                          total: goOn.awaited.length,
                      })
                    : t('rooms.domino.sheet.go_on')}
            </Button>
        </div>
    );

    return (
        <section
            data-sheet={view.hand}
            aria-labelledby={`sheet-${view.hand}`}
            data-columns={columns}
            className={cn(
                'bg-card text-card-foreground',
                columns === 2
                    ? 'grid grid-cols-2 items-start gap-x-[3vh]'
                    : 'flex min-h-0 flex-col',
                big
                    ? 'gap-y-[1.6vh] rounded-[2.4vh] border p-[2.6vh] shadow-2xl'
                    : 'gap-3 overflow-y-auto rounded-t-2xl border-t px-4 pt-4 pb-5 shadow-[0_-8px_24px_rgb(0_0_0/0.25)]',
                rises !== null &&
                    (big
                        ? 'motion-safe:animate-room-pop'
                        : 'motion-safe:animate-room-enter'),
                className,
            )}
            style={
                rises === null ? undefined : { animationDelay: `${rises}ms` }
            }
        >
            <header
                className={cn(
                    'flex flex-col gap-0.5',
                    columns === 2 && 'col-span-2',
                )}
            >
                <h2
                    id={`sheet-${view.hand}`}
                    className={cn(
                        'font-bold',
                        big ? 'text-[max(1.25rem,3.4vh)]' : 'text-lg',
                    )}
                >
                    {t('rooms.domino.sheet.title', { number: view.hand })}
                </h2>
                <p className={cn('font-medium', text)}>
                    {t(view.how.key, view.how.params)}
                </p>
            </header>

            {big ? (
                <>
                    <div className={part}>
                        {leftPart}
                        {columns === 1 && opened}
                        {countsPart}
                    </div>

                    <div className={part}>
                        {ownPart}
                        {linesPart}
                        {balancesPart}
                        {nextPart}
                        {barPart}
                        {columns === 2 && opened}
                    </div>
                </>
            ) : (
                <>
                    {/* The phone's sheet is short (decision 150): the balances, who opens next, «Növbəti əl», the bar. */}
                    {balancesPart}
                    {nextPart}
                    {goOnPart}
                    {barPart}
                    {/* «Ətraflı»: every point explained, the tiles left and the opened pile, one tap away. */}
                    <details data-sheet-details className="group">
                        <summary
                            className={cn(
                                'flex min-h-11 cursor-pointer list-none items-center gap-1.5 font-medium text-muted-foreground [&::-webkit-details-marker]:hidden',
                                text,
                            )}
                        >
                            {t('rooms.domino.sheet.details')}
                            <ChevronDown
                                aria-hidden
                                className={cn(
                                    icon,
                                    'transition-transform group-open:rotate-180 motion-reduce:transition-none',
                                )}
                            />
                        </summary>
                        <div className={cn(part, 'pt-1')}>
                            {leftPart}
                            {opened}
                            {countsPart}
                            {ownPart}
                            {linesPart}
                        </div>
                    </details>
                </>
            )}
        </section>
    );
}
