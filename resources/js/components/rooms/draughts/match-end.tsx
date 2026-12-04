import { CircleStop, Handshake, Medal, Trophy } from 'lucide-react';
import type { ReactNode } from 'react';
import { gameSummary } from '@/components/rooms/catalog';
import { computerOf, seatKey, seatName } from '@/components/rooms/computer';
import { seatOf } from '@/components/rooms/draughts/board';
import { DraughtsBoard } from '@/components/rooms/draughts/draughts-board';
import { MoveListButton } from '@/components/rooms/draughts/move-list';
import { EndHead } from '@/components/rooms/end-head';
import { GameFinal } from '@/components/rooms/final-standing';
import { StandingCard } from '@/components/rooms/start-parts';
import type { RoomMotion } from '@/components/rooms/use-motion';
import { useTranslation } from '@/hooks/use-translation';
import type { RoomGame, RoomMatch, RoomState } from '@/rooms/contract';

type Over = Extract<RoomMatch, { phase: 'over' }>;

/**
 * A match's end (docs/frontend.md rule 15 "Board games" → "The end", ADR
 * 034 decisions 25 and 26): under «Oyun bitdi» the result in words — «:name
 * qalib gəldi» or «Heç-heçə» — and its reason on one muted line; the final
 * of the match's own two places (`finalRows()`), the winner's with
 * `Trophy`, a thrower's «−1» beside its points, with the final's confetti,
 * hits, roll, fanfare and cheer as after a race; then the board as it
 * ended with the last move marked, «Gedişlər», and the room's standing as
 * the plain card. A match the host stopped says «Oyun dayandırıldı» and
 * has no final. `big` is the screen's left column. A match the computer
 * won says «Kompüter (Orta) qalib gəldi» (ADR 036 decision 15).
 */
export function MatchEnd({
    state,
    game,
    match,
    placeLabels,
    motion,
    big = false,
    replay,
}: {
    state: RoomState;
    game: RoomGame;
    match: Over;
    placeLabels: string[];
    motion: RoomMotion;
    big?: boolean;
    replay?: ReactNode;
}) {
    const { t } = useTranslation();
    const result = match.result;
    const stopped = result.outcome === 'none';
    const winner = match.sides.find((side) => side.color === result.outcome);
    const mine = big ? null : seatOf(match, state.me.player_id);
    const won = !stopped && mine !== null && mine.color === result.outcome;
    const lost =
        !stopped &&
        result.outcome !== 'draw' &&
        mine !== null &&
        mine.color !== result.outcome;
    const winnerName =
        winner === undefined
            ? null
            : seatName(
                  t,
                  state.players,
                  seatKey(winner.player_id),
                  computerOf(game),
              );
    const Icon = stopped
        ? CircleStop
        : result.outcome === 'draw'
          ? Handshake
          : lost
            ? Medal
            : Trophy;
    const heading = stopped
        ? t('rooms.match.stopped')
        : won
          ? // The winner's own phone says it once: «Siz qalib gəldiniz», not their own name after it.
            t('rooms.game.won_you')
          : lost && winnerName !== null
            ? t('rooms.domino.lost_you', { names: winnerName })
            : winnerName !== null
              ? t('rooms.match.won', { name: winnerName })
              : t('rooms.match.draw');

    const endingText =
        lost &&
        (result.ending === 'no_moves' ||
            result.ending === 'resigned' ||
            result.ending === 'left' ||
            result.ending === 'time')
            ? t(`rooms.match.ending_lost.${result.ending}`)
            : t(`rooms.match.ending.${result.ending}`);

    const head = (
        <EndHead
            icon={Icon}
            muted={stopped || lost}
            lines={[
                {
                    text: `${t('rooms.game.over')} · ${gameSummary(t, game)}`,
                    wrap: !big,
                },
                { text: heading, strong: true },
                // The reason is a sentence of its own, and the word of comfort another: never «Vaxtınız bitdi. · Ruhdan…».
                ...(stopped ? [] : [{ text: endingText, wrap: true }]),
                ...(lost
                    ? [{ text: t('rooms.game.consolation'), wrap: true }]
                    : []),
            ]}
            big={big}
        />
    );

    const board = (
        <DraughtsBoard
            position={match.position}
            last={match.last}
            flipped={
                !big && seatOf(match, state.me.player_id)?.color === 'black'
            }
            labels={big ? 'outside' : 'inside'}
            className={big ? 'h-full' : undefined}
        />
    );

    const final = !stopped && (
        <GameFinal
            state={state}
            placeLabels={placeLabels}
            animate={motion.phase}
            big={big}
        />
    );

    if (big) {
        return (
            <div
                data-motion={motion.phase ? 'on' : undefined}
                className="grid min-h-0 flex-1 grid-cols-[minmax(0,1fr)_auto] gap-[3vw]"
            >
                <div className="flex min-w-0 flex-col gap-[2.4vh]">
                    {head}
                    {final}
                    <div className="mt-auto text-[max(0.875rem,1.8vh)]">
                        <StandingCard state={state} placeLabels={placeLabels} />
                    </div>
                </div>
                <div className="h-[min(50vh,22vw)]">{board}</div>
            </div>
        );
    }

    return (
        <section
            key={game.id}
            data-motion={motion.phase ? 'on' : undefined}
            className="flex flex-col gap-3"
        >
            {head}
            {final}
            <div className="relative -mx-2">
                {board}
                {replay !== undefined && replay !== null && (
                    // Over the board's top, under a veil the pieces read through: the host sees the position that ended the
                    // match, and the next seats and the ready count stand above the bottom bar at 375 × 667.
                    <div className="absolute inset-0 z-10 flex items-start justify-center rounded-lg bg-background/35 p-4">
                        {replay}
                    </div>
                )}
            </div>
            <MoveListButton moves={match.moves} className="self-start" />
            <StandingCard state={state} placeLabels={placeLabels} />
        </section>
    );
}
