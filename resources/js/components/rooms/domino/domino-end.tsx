import {
    CircleStop,
    Crown,
    DropletOff,
    Medal,
    Stamp,
    Trophy,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { gameSummary } from '@/components/rooms/catalog';
import { computerOf } from '@/components/rooms/computer';
import { useDominoArrival } from '@/components/rooms/domino/arrival';
import { DominoTable } from '@/components/rooms/domino/domino-table';
import { HandSheet } from '@/components/rooms/domino/hand-sheet';
import { OpenedPart } from '@/components/rooms/domino/pile-parts';
import { dominoSeatName, knockoutLine } from '@/components/rooms/domino/names';
import { KNOCKOUT_MS, knockoutOf } from '@/components/rooms/domino/points';
import { viewerSide } from '@/components/rooms/domino/sides';
import type { DominoSideRef } from '@/components/rooms/domino/sides';
import { tableArrival } from '@/components/rooms/domino/stage';
import { DominoDefs } from '@/components/rooms/domino/tile';
import { viewerSeat } from '@/components/rooms/domino/turn';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { EndHead } from '@/components/rooms/end-head';
import { GameFinal } from '@/components/rooms/final-standing';
import { StandingCard } from '@/components/rooms/start-parts';
import type { RoomMotion } from '@/components/rooms/use-motion';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { RoomDominoGame, RoomState } from '@/rooms/contract';

/**
 * A domino game's end (docs/frontend.md rule 15 "Domino" → "The end", ADR
 * 038 decision 50): under «Oyun bitdi» who won — «Siz qalib gəldiniz» on
 * the winning side's phones, «Siz uduzdunuz · :names qalib gəldi» on the
 * others', «:names qalib gəldi» elsewhere, the computer named as «Kompüter
 * (Orta)» — and, after a dry win, «Quru qələbə» with an icon; then the
 * final of the game's own places (`finalRows()`, `FinalStanding`), each
 * row with its side's score in the game (`finalScores()`) and under the
 * name the points the room took from it («+3 xal») — no bare «101 : 43»
 * that names nobody (ADR 038 decision 50 as amended 2026-12-04) — with its
 * confetti, hits, roll, fanfare and cheer as after any game; then the last
 * hand's sheet, the table as it ended and the room's standing as the
 * plain card.
 * A game the host stopped says «Oyun dayandırıldı» and has no final.
 * `big` is the screen's.
 *
 * «Telefon 365» (docs/frontend.md rule 15 "Telefon 365" → "The end", ADR
 * 039 decision 54): «Nokaut» with `Stamp`, or «İkiqat qələbə» with
 * `Crown`, in words; a game a knockout ended has no last sheet. On a page
 * that saw it end by a knockout (`motion.phase`) the table stands first —
 * the play of the 35 flying in from its seat, the felt dimmed and the
 * stamp from `KNOCKOUT_MS.stamp` — and the end opens at
 * `KNOCKOUT_MS.final`, its final and its cues that much later
 * (`finalDelay()`); a page opened on the end shows no stamp.
 */
export function DominoEnd({
    state,
    game,
    drawn,
    placeLabels,
    motion,
    big = false,
    replay,
}: {
    state: RoomState;
    game: RoomDominoGame;
    drawn: DominoDrawn;
    placeLabels: string[];
    motion: RoomMotion;
    big?: boolean;
    replay?: ReactNode;
}) {
    const { t } = useTranslation();
    const { domino, classic, phoned } = drawn;
    const knockout = phoned === null ? null : knockoutOf(phoned);
    const [staged, setStaged] = useState(
        () => knockout !== null && motion.phase,
    );

    useEffect(() => {
        if (!staged) {
            return;
        }

        const timer = window.setTimeout(
            () => setStaged(false),
            KNOCKOUT_MS.final,
        );

        return () => window.clearTimeout(timer);
    }, [staged]);

    if (domino.phase !== 'over') {
        return null;
    }

    const level = computerOf(game);
    const viewer = big ? null : state.me.player_id;

    if (staged && knockout !== null) {
        return (
            <KnockoutStage
                state={state}
                game={game}
                drawn={drawn}
                viewer={viewer}
                seat={knockout.seat}
                big={big}
            />
        );
    }

    const result = domino.result;
    const stopped = result.ending === 'stopped';
    const winner = domino.sides.find((side) => side.side === result.winner);
    const mine = viewerSide<DominoSideRef>(domino, viewer);
    const viewerWon =
        !stopped &&
        mine !== undefined &&
        winner !== undefined &&
        mine.side === winner.side;
    const lost =
        !stopped &&
        mine !== undefined &&
        winner !== undefined &&
        mine.side !== winner.side;
    const names =
        winner === undefined
            ? ''
            : winner.seats
                  .map((seat) =>
                      dominoSeatName(
                          t,
                          state.players,
                          domino,
                          level,
                          seat,
                          winner.seats.length > 1,
                      ),
                  )
                  .join(' · ');
    const heading = stopped
        ? t('rooms.domino.stopped')
        : viewerWon
          ? t('rooms.domino.won_you')
          : lost
            ? t('rooms.domino.lost_you', { names })
            : t('rooms.domino.won', { names });

    // The score stands on the final's rows, each beside its name (`finalScores()`): a bare «131 : 38 : 22» here named nobody.
    const head = (
        <EndHead
            icon={stopped ? CircleStop : lost ? Medal : Trophy}
            muted={stopped || lost}
            lines={[
                {
                    text: `${t('rooms.game.over')} · ${gameSummary(t, game)}`,
                    // A phone's line is too short for the game, its turn, its table and its computer: it wraps there.
                    wrap: !big,
                },
                { text: heading, strong: true },
                ...(lost
                    ? [{ text: t('rooms.game.consolation'), wrap: true }]
                    : []),
            ]}
            big={big}
        />
    );

    // How the game was won beyond its score: «Quru qələbə» of «101»; «Nokaut», «İkiqat qələbə» of «Telefon 365».
    const marks: { key: string; data: string; Icon: LucideIcon }[] = [
        ...(!lost && classic?.phase === 'over' && classic.result.dry
            ? [{ key: 'rooms.domino.dry', data: 'dry', Icon: DropletOff }]
            : []),
        ...(phoned?.phase === 'over' && phoned.result.ending === 'knockout'
            ? [
                  {
                      key: 'rooms.domino.knockout.end',
                      data: 'knockout',
                      Icon: Stamp,
                  },
              ]
            : []),
        ...(!lost && phoned?.phase === 'over' && phoned.result.double
            ? [{ key: 'rooms.domino.double', data: 'double', Icon: Crown }]
            : []),
    ];

    const won = marks.map(({ key, data, Icon }) => (
        <p
            key={key}
            data-dry={data === 'dry' ? '' : undefined}
            data-won={data}
            className={cn(
                'flex items-center gap-1.5 font-semibold',
                big ? 'text-[max(1rem,2.6vh)]' : 'text-sm',
            )}
        >
            <Icon aria-hidden className={big ? 'size-[2.6vh]' : 'size-4'} />
            {t(key)}
        </p>
    ));

    const final = !stopped && (
        <GameFinal
            state={state}
            placeLabels={placeLabels}
            animate={motion.phase}
            big={big}
        />
    );

    // A game ended without a sheet — a knockout, a stop inside a hand — shows its last pile alone (ADR 038 decision 127).
    const pile = domino.pile;
    const sheet =
        domino.sheet === null ? (
            pile !== null &&
            pile.open !== null && (
                <div
                    className={cn(
                        'rounded-2xl border bg-card text-card-foreground',
                        big ? 'p-[2.6vh]' : 'p-4',
                    )}
                >
                    <OpenedPart
                        key={`${pile.hand}.${pile.try}`}
                        pile={pile}
                        nameOf={(seat) =>
                            dominoSeatName(
                                t,
                                state.players,
                                domino,
                                level,
                                seat,
                            )
                        }
                        big={big}
                    />
                </div>
            )
        ) : (
            <HandSheet
                drawn={drawn}
                target={game.target}
                players={state.players}
                computer={level}
                viewer={viewer}
                now={null}
                big={big}
                still
            />
        );

    const table = (
        <DominoTable
            drawn={drawn}
            table={game.table}
            players={state.players}
            computer={level}
            viewer={viewer}
            now={null}
            big={big}
            still
            // On the screen a third of its height, so the end stands on one screen with the last sheet under it. On the host's
            // phone it is the backdrop of «Yenidən oyna»: lower, so the capsule stands above the bottom bar at 375 × 667.
            className={
                big
                    ? 'h-[30vh]'
                    : replay !== undefined && replay !== null
                      ? 'h-44'
                      : 'h-64'
            }
        />
    );

    if (big) {
        return (
            <div
                data-motion={motion.phase ? 'on' : undefined}
                data-domino-end
                className="grid min-h-0 flex-1 grid-cols-[minmax(0,3fr)_minmax(0,2fr)] gap-[3vw]"
            >
                <DominoDefs />
                <div className="flex min-w-0 flex-col gap-[2.4vh]">
                    {head}
                    {won}
                    {final}
                    <div className="mt-auto text-[max(0.875rem,1.8vh)]">
                        <StandingCard state={state} placeLabels={placeLabels} />
                    </div>
                </div>
                <div className="flex min-w-0 flex-col gap-[2.4vh]">
                    {table}
                    {sheet}
                </div>
            </div>
        );
    }

    return (
        <section
            key={game.id}
            data-motion={motion.phase ? 'on' : undefined}
            data-domino-end
            className="flex flex-col gap-3"
        >
            <DominoDefs />
            {head}
            {won}
            {final}
            <div className="relative">
                {table}
                {replay !== undefined && replay !== null && (
                    <div className="absolute inset-0 z-10 flex items-center justify-center rounded-xl bg-background/35 p-4">
                        {replay}
                    </div>
                )}
            </div>
            {sheet}
            <StandingCard state={state} placeLabels={placeLabels} />
        </section>
    );
}

/**
 * The knockout's moment before the end (ADR 039 decision 54): the table as
 * the play of the 35 left it, that play flying in from its seat as any
 * play — on the phone of the seat that played it, standing at its end —,
 * the felt dimmed and the stamp «Nokaut» with who played it under it
 * («Siz · …» on that seat's phone; the seat's first name on another phone,
 * its full name on the screen — `knockoutLine()`).
 */
function KnockoutStage({
    state,
    game,
    drawn,
    viewer,
    seat,
    big,
}: {
    state: RoomState;
    game: RoomDominoGame;
    drawn: DominoDrawn;
    viewer: string | null;
    seat: number;
    big: boolean;
}) {
    const { t } = useTranslation();
    const { domino } = drawn;
    const level = computerOf(game);
    const arrival = useDominoArrival(game.id, drawn, true);
    const own = viewer !== null && viewerSeat(domino, viewer) === seat;

    return (
        <div
            data-knockout-stage
            className={cn('flex flex-col', big ? 'min-h-0 flex-1' : 'gap-3')}
        >
            <DominoDefs />
            <DominoTable
                drawn={drawn}
                table={game.table}
                players={state.players}
                computer={level}
                viewer={viewer}
                now={null}
                big={big}
                arrival={tableArrival(arrival, own)}
                stamp={{
                    title: t('rooms.domino.knockout.stamp'),
                    line: knockoutLine(
                        t,
                        state.players,
                        domino,
                        level,
                        seat,
                        own,
                        big,
                    ),
                }}
                className={big ? 'flex-1' : 'h-[min(26rem,62svh)]'}
            />
        </div>
    );
}
