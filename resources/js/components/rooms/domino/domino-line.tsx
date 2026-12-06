import {
    Bot,
    CopyPlus,
    Eye,
    Flag,
    Hand,
    Hourglass,
    Lock,
    Send,
    Timer,
    TriangleAlert,
    Undo2,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { computerOf } from '@/components/rooms/computer';
import {
    lineParts,
    phoneLineRows,
    turnBeginsAt,
} from '@/components/rooms/domino/line';
import type { LineIcon, LinePart } from '@/components/rooms/domino/line';
import { dominoSeatName } from '@/components/rooms/domino/names';
import type { BarredWhy } from '@/components/rooms/domino/taps';
import { turnSteps365 } from '@/components/rooms/domino/turn';
import type { StepsSince } from '@/components/rooms/domino/turn';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { secondsUntil } from '@/components/rooms/use-server-now';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { RoomDominoGame, RoomPlayer } from '@/rooms/contract';

const ICONS: Record<LineIcon, LucideIcon> = {
    hand: Hand,
    hourglass: Hourglass,
    bot: Bot,
    eye: Eye,
    flag: Flag,
    alert: TriangleAlert,
    // «Telefon 365»'s reason a tile may not go to an end (ADR 039 decision 51); «101» never says one.
    lock: Lock,
};

/**
 * The line under the table (docs/frontend.md rule 15 "Domino" → "The line
 * under the table", "Whose turn it is"): words with an icon, as right and
 * wrong are (`lineParts()`). On a phone one 44px row — at most two parts,
 * each on a line of its own (`phoneLineRows()`) — beside «Geri» while a
 * tile is lifted and «Tərəfdaşım açsın» while the seat may give the
 * opening; in a band of two parts the part said small — what the seat
 * drew, why a tile may not go to an end — takes up to two lines, never cut
 * short beside «Geri» or with the row to itself (beside «Qoşaları birlikdə
 * qoy» or «Tərəfdaşım açsın» it may be), the band's own words («Ucu
 * seçin…») one, and the band
 * grows upward from the row's bottom by at most `PHONE_BAND_GROWS_PX`,
 * short of the viewer's chip and its ring, so the row keeps its 44px and
 * the table never moves. For the seat to
 * move the row is the band, filled in the left side's deep colour, which
 * pops in once — after the turn's steps — when the page saw the turn
 * begin, and stands still otherwise and under reduced motion. On the
 * screen (`big`) every part, larger.
 *
 * «Telefon 365» (docs/frontend.md rule 15 "Telefon 365", ADR 039
 * decisions 51 and 52): why a tile may not go to an end it fits, the tile
 * named, with `Lock` (`reason`); in the seat's turn while `together` lists
 * a play, a 44px `outline` «Qoşaları birlikdə qoy» beside the band; and
 * while several doubles are chosen the band «Seçildi: :count qoşa» with a
 * filled «Göndər» — enabled only for a play `together` lists — and «Geri».
 */
export function DominoLine({
    drawn,
    game,
    players,
    viewer,
    now,
    picking = false,
    failed = false,
    mayYield = false,
    busy = false,
    onUndo,
    onYield,
    motion = false,
    arrived = false,
    since = null,
    boneyardOpen = false,
    big = false,
    reason = null,
    together = false,
    ticked = null,
    sendable = false,
    onTogether,
    onSend,
}: {
    drawn: DominoDrawn;
    game: RoomDominoGame;
    players: RoomPlayer[];
    viewer: string | null;
    now: number | null;
    picking?: boolean;
    failed?: boolean;
    mayYield?: boolean;
    busy?: boolean;
    onUndo?: () => void;
    onYield?: () => void;
    /** The page saw this moment begin: a new band pops in. */
    motion?: boolean;
    /** The page saw this moment's act arrive: the band waits for its steps. */
    arrived?: boolean;
    /** A draw the page saw arrive: the state drawn before it, whose steps since the band waits for. */
    since?: StepsSince | null;
    /** «Bazar»'s panel is open on the viewer's phone. */
    boneyardOpen?: boolean;
    big?: boolean;
    /** «Telefon 365»: the tile the line says why of. */
    reason?: { tile: string; why: BarredWhy } | null;
    /** «Telefon 365»: «Qoşaları birlikdə qoy» stands beside the band. */
    together?: boolean;
    /** «Telefon 365»: how many doubles are ticked while several are chosen; null outside the choice. */
    ticked?: number | null;
    /** «Göndər» posts the doubles ticked. */
    sendable?: boolean;
    onTogether?: () => void;
    onSend?: () => void;
}) {
    const { t } = useTranslation();
    const { domino, classic, phoned } = drawn;
    const level = computerOf(game);
    const parts = lineParts(domino, {
        viewer,
        picking,
        failed,
        reason,
        ticked,
        screen: big,
        seconds:
            domino.phase === 'countdown'
                ? secondsUntil(domino.starts_ms, now)
                : 0,
        dealSeconds:
            domino.phase === 'deal' && domino.pile.until_ms !== null
                ? secondsUntil(domino.pile.until_ms, now)
                : 0,
        boneyardOpen,
        nameOf: (seat) => dominoSeatName(t, players, domino, level, seat),
    });
    const shown = big ? parts : parts.slice(-2);
    const icon = big ? 'size-[3vh] shrink-0' : 'size-4 shrink-0';
    // A phone's rows: how many lines a part takes, and whether the band grows over the felt for two parts.
    const grows = !big && phoneLineRows(shown).grows;
    const band = shown.some((part) => part.band === true);
    const delay = !arrived
        ? 0
        : phoned !== null
          ? turnSteps365(phoned, since).ends
          : turnBeginsAt(classic, since);
    const choosing = ticked !== null;
    // The seat's turn begins when the steps before it end (ADR 038 decision 89): the band waits for them.
    const waits = band && motion && delay > 0;
    const before = shown.filter((part) => part.band !== true);
    const render = (list: LinePart[], inBand: boolean) => {
        const rows = phoneLineRows(list);

        return list.map((part, index) => {
            const Icon = ICONS[part.icon];
            const grown = !big && rows.grows;
            // In a band that grows the part said small takes two lines, its icon at the start of the first so the
            // second takes the band's whole width; the band's own words take one (`phoneLineRows()`).
            const small = grown && rows.parts[index] === 2;
            const own = grown && rows.parts[index] === 1;

            return (
                <span
                    key={part.id}
                    data-part={part.key}
                    data-band-own={own ? '' : undefined}
                    className={cn(
                        'flex min-w-0 items-center gap-1.5',
                        !inBand && 'text-muted-foreground',
                        part.wrong && 'text-red-600 dark:text-red-400',
                        inBand &&
                            !part.band &&
                            'text-xs font-normal opacity-90',
                    )}
                >
                    {!small && <Icon aria-hidden className={icon} />}
                    <span
                        className={cn(
                            'min-w-0',
                            !big &&
                                (rows.parts[index] === 1
                                    ? 'truncate'
                                    : 'line-clamp-2'),
                            small && 'leading-[15px]',
                            // One 16px line, its clip 2px taller each way so no descender or accent is cut.
                            own && '-my-0.5 py-0.5 leading-4',
                        )}
                    >
                        {small && (
                            <Icon
                                aria-hidden
                                className="mr-1.5 inline-block size-3.5 align-top"
                            />
                        )}
                        {t(part.key, part.params)}
                    </span>
                    {part.seconds !== undefined && (
                        <span
                            data-deal-seconds={part.seconds}
                            className={cn(
                                'ml-auto flex shrink-0 items-center gap-0.5 font-bold tabular-nums',
                                part.seconds <= 5 &&
                                    'text-red-200 dark:text-red-300',
                            )}
                        >
                            {part.seconds <= 5 && (
                                <Timer aria-hidden className={icon} />
                            )}
                            {part.seconds}
                        </span>
                    )}
                </span>
            );
        });
    };

    return (
        <div
            role="status"
            aria-live="polite"
            data-line
            className={cn(
                'flex',
                big
                    ? 'flex-wrap items-center gap-x-[2vh] gap-y-[0.6vh] text-[max(1rem,2.6vh)]'
                    : // One 44px row on a phone; a band taller than it stands on the row's bottom and grows upward.
                      'h-11 items-end gap-2 text-sm',
            )}
        >
            {band ? (
                // One band a turn: a tap that lifts a tile, or a refusal, changes its words, never its moment.
                <div
                    // A deal is one band a pile: its takes change the count, never the band.
                    key={`band:${domino.phase === 'deal' ? `pile:${domino.pile.hand}.${domino.pile.try}` : domino.ply}`}
                    data-turn-band=""
                    data-band-grows={grows ? '' : undefined}
                    className={cn(
                        'relative grid min-w-0 flex-1',
                        // Over the felt's chips, under a target's button (z-10), the sheet and the labels.
                        !big && 'z-[6]',
                    )}
                >
                    {waits && before.length > 0 && (
                        // Until the turn's steps end, what came before it; then the band.
                        <div
                            className={cn(
                                'domino-window col-start-1 row-start-1 flex min-w-0 flex-col justify-center',
                                !big && 'min-h-11',
                            )}
                            style={{
                                animationDelay: '0ms',
                                animationDuration: `${delay}ms`,
                            }}
                        >
                            {render(before, false)}
                        </div>
                    )}
                    <div
                        className={cn(
                            'col-start-1 row-start-1 flex min-w-0',
                            waits && 'domino-window',
                        )}
                        style={
                            waits
                                ? {
                                      animationDelay: `${delay}ms`,
                                      animationDuration: '1ms',
                                      animationFillMode: 'forwards',
                                  }
                                : undefined
                        }
                    >
                        <div
                            className={cn(
                                'flex min-w-0 flex-1',
                                big
                                    ? 'flex-wrap gap-x-[2vh] rounded-[1.2vh] bg-rival-left-deep px-[1.6vh] py-[0.8vh] font-semibold text-white'
                                    : 'min-h-11 flex-col justify-center rounded-lg bg-rival-left-deep px-3 leading-tight font-semibold text-white',
                                motion && 'motion-safe:animate-room-pop',
                            )}
                            style={
                                motion
                                    ? { animationDelay: `${delay}ms` }
                                    : undefined
                            }
                        >
                            {render(shown, true)}
                        </div>
                    </div>
                </div>
            ) : (
                <div
                    className={cn(
                        'flex min-w-0 flex-1',
                        big
                            ? 'flex-wrap gap-x-[2vh]'
                            : 'flex-col justify-center self-stretch',
                    )}
                >
                    {render(shown, false)}
                </div>
            )}
            {choosing && onSend !== undefined && (
                <Button
                    type="button"
                    data-together-send
                    className="h-11 shrink-0"
                    disabled={!sendable}
                    onClick={onSend}
                >
                    <Send />
                    {t('rooms.domino.together.send')}
                </Button>
            )}
            {(picking || choosing) && onUndo !== undefined && (
                <Button
                    type="button"
                    variant="outline"
                    className="h-11 shrink-0"
                    onClick={onUndo}
                >
                    <Undo2 />
                    {t('rooms.domino.undo')}
                </Button>
            )}
            {together && !picking && !choosing && onTogether !== undefined && (
                <Button
                    type="button"
                    variant="outline"
                    data-together-start
                    className="h-11 shrink-0"
                    onClick={onTogether}
                >
                    <CopyPlus />
                    {t('rooms.domino.together.start')}
                </Button>
            )}
            {mayYield && !picking && onYield !== undefined && (
                <Button
                    type="button"
                    variant="outline"
                    className="h-11 shrink-0"
                    disabled={busy}
                    onClick={onYield}
                >
                    <Users />
                    {t('rooms.domino.yield')}
                </Button>
            )}
        </div>
    );
}
