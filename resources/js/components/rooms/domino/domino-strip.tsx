import { Hourglass, Lock } from 'lucide-react';
import type { ReactNode } from 'react';
import { computerOf } from '@/components/rooms/computer';
import { dominoSideName } from '@/components/rooms/domino/names';
import { stripMovesAt } from '@/components/rooms/domino/points';
import { sideKey } from '@/components/rooms/domino/sides';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { reducedMotion } from '@/components/rooms/motion-dom';
import { GameStrip } from '@/components/rooms/rivalry-strip';
import type {
    Rivalry,
    RivalryIcons,
    SideMarks,
} from '@/components/rooms/rivalry-strip';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { RoomDominoGame, RoomState } from '@/rooms/contract';

/** The tries a closed account has before its waiting points burn (R22). */
const TRIES = 3;

/**
 * A domino game's strip (docs/frontend.md rule 15 "Domino" → "The strip",
 * ADR 038 decision 48): the room's one strip (`GameStrip`) over the rows
 * `stripRows()` gives — the sides and their balances in the server's
 * order — named as a domino page names them («Siz», at pairs «Biz» and
 * «Onlar», a pair by its two first names), «101» between the two names,
 * «Bank: :count» in the gap's row while the bank holds points, and under a
 * side whose account is closed, where a place label would stand, `Lock`
 * «Hesab bağlıdır» — or `Hourglass` «Gözləmədə :count» with its tries
 * («2/3») while points wait. It moves only at a hand's end the page saw
 * (`moves`). `children` lies over it: a seat's throw.
 *
 * «Telefon 365» (docs/frontend.md rule 15 "Telefon 365", ADR 039
 * decisions 50 and 53): «365» between the names — «365 · Seka :count»
 * while the pot holds points, never a pot of its own —; by the balance of
 * a side at the 300 line a round seal «300» for the eye («möhür») and,
 * small in the accounts' row, «Yalnız uclardan xal»; and it moves at a
 * play that scored as the play's label lands (`stripMovesAt()`), and once
 * at a hand's end.
 */
export function DominoStrip({
    rivalry,
    state,
    game,
    drawn,
    viewer,
    placeLabels,
    icons,
    moves,
    big = false,
    children,
}: {
    rivalry: Rivalry & { key: string };
    state: RoomState;
    game: RoomDominoGame;
    drawn: DominoDrawn;
    viewer: string | null;
    placeLabels: string[];
    icons: RivalryIcons | null;
    moves: boolean;
    big?: boolean;
    children?: ReactNode;
}) {
    const { t } = useTranslation();
    const { domino, classic, phoned } = drawn;
    const level = computerOf(game);
    const pairs = domino.sides.some((side) => side.seats.length > 1);
    const notes: Record<string, ReactNode> = {};
    const marks: SideMarks = {};
    const icon = big ? 'size-[2.2vh] shrink-0' : 'size-3 shrink-0';
    const words = cn(
        'inline-flex min-w-0 items-center gap-0.5 truncate font-medium whitespace-nowrap text-muted-foreground',
        big ? 'text-[2vh]' : 'text-[10.5px]',
    );

    for (const side of classic?.sides ?? []) {
        if (side.open) {
            continue;
        }

        notes[sideKey(domino, side)] = (
            <span
                data-account={side.waiting > 0 ? 'waiting' : 'closed'}
                className={words}
            >
                {side.waiting > 0 ? (
                    <>
                        <Hourglass aria-hidden className={icon} />
                        {t('rooms.rivalry.waiting', {
                            count: side.waiting,
                        })}
                        <span className="tabular-nums">
                            {` · ${side.tries}/${TRIES}`}
                        </span>
                    </>
                ) : (
                    <>
                        <Lock aria-hidden className={icon} />
                        {t('rooms.rivalry.closed')}
                    </>
                )}
            </span>
        );
    }

    for (const side of phoned?.sides ?? []) {
        const key = sideKey(domino, side);

        // Every side has its row of words, so nothing moves when one reaches the line.
        notes[key] = side.lined ? (
            <span data-account="lined" className={words}>
                {t('rooms.rivalry.lined')}
            </span>
        ) : null;

        if (side.lined) {
            marks[key] = {
                lead: (
                    <span
                        aria-hidden
                        data-seal
                        className={cn(
                            'grid shrink-0 place-items-center rounded-full border-current font-extrabold tabular-nums',
                            big
                                ? 'size-[3.6vh] border-[0.3vh] text-[1.3vh]'
                                : 'size-[18px] border-[1.5px] text-[7px] leading-none',
                        )}
                    >
                        300
                    </span>
                ),
            };
        }
    }

    return (
        <GameStrip
            rivalry={rivalry}
            state={state}
            placeLabels={placeLabels}
            icons={icons}
            moves={moves}
            marks={phoned === null ? undefined : marks}
            ribbonInGap
            big={big}
            at={
                phoned !== null && moves
                    ? stripMovesAt(phoned, reducedMotion()) || undefined
                    : undefined
            }
            naming={{
                nameOf: (key) =>
                    dominoSideName(
                        t,
                        state.players,
                        domino,
                        level,
                        viewer,
                        key,
                    ),
                shortOf: (key) =>
                    dominoSideName(t, state.players, domino, null, viewer, key),
                you: t(pairs ? 'rooms.rivalry.us' : 'rooms.rivalry.you'),
                target: game.target,
                bank: classic?.bank ?? 0,
                pot: phoned?.bank ?? 0,
                notes,
            }}
        >
            {children}
        </GameStrip>
    );
}
