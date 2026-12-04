import { Medal, Trophy } from 'lucide-react';
import type { ReactNode } from 'react';
import { gameSummary } from '@/components/rooms/catalog';
import { EndHead } from '@/components/rooms/end-head';
import { finalRows, holdsFirst, viewerLost } from '@/components/rooms/final';
import { GameFinal } from '@/components/rooms/final-standing';
import { StandingCard } from '@/components/rooms/start-parts';
import type { RoomMotion } from '@/components/rooms/use-motion';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { RoomGame, RoomState } from '@/rooms/contract';

/**
 * A race's end (docs/frontend.md rule 15 "The final", ADR 025 as amended
 * 2026-12-04): «Oyun bitdi» with what was played, and its final — the
 * game's own ranking (`finalRows()`, the state's `final`), so «Siz qalib
 * gəldiniz», «Siz uduzdunuz», the confetti and the cheer are of this game
 * and never of the points an earlier game of the room left. The room's
 * standing over every game stands under it as the plain card («Otağın
 * sıralaması», `StandingCard`), as after a match and a domino game. A race
 * nobody won a point in — stopped before a round closed — has no final.
 * On a phone the viewer's own row says «siz» and, in a room without a
 * screen, its confetti is the room's; on the screen (`big`) larger and at
 * the screen's pace.
 */
export function RaceEnd({
    state,
    game,
    placeLabels,
    motion,
    big = false,
    replay,
}: {
    state: RoomState;
    game: RoomGame;
    placeLabels: string[];
    motion: RoomMotion;
    big?: boolean;
    replay?: ReactNode;
}) {
    const { t } = useTranslation();
    const viewer = big ? null : state.me.player_id;
    const rows = finalRows(state);
    const won = holdsFirst(rows, viewer);
    const lost = viewerLost(state, viewer);
    // A phone's line is too short for a long game's name, its level and its rounds: it wraps there, never cut.
    const played = {
        text: `${t('rooms.game.over')} · ${gameSummary(t, game)}`,
        wrap: !big,
    };
    const lines = won
        ? [played, { text: t('rooms.game.won_you'), strong: true }]
        : lost
          ? [
                played,
                { text: t('rooms.game.lost_you'), strong: true },
                { text: t('rooms.game.consolation'), wrap: true },
            ]
          : [
                { text: t('rooms.game.over'), strong: true },
                { text: gameSummary(t, game), wrap: !big },
            ];

    return (
        <section
            key={game.id}
            data-motion={motion.phase ? 'on' : undefined}
            className={cn(
                'flex min-w-0 flex-col',
                big ? 'gap-[2.4vh]' : 'gap-3',
            )}
        >
            <EndHead
                icon={lost ? Medal : Trophy}
                // Amber is the winner's: a race nobody won a point in has a quiet head.
                muted={lost || rows.length === 0}
                lines={lines}
                big={big}
            />
            {rows.length > 0 && (
                <GameFinal
                    state={state}
                    placeLabels={placeLabels}
                    animate={motion.phase}
                    big={big}
                />
            )}
            {!big && replay !== undefined && replay !== null && (
                <div className="flex justify-center py-2">{replay}</div>
            )}
            <div
                className={
                    big ? 'mt-auto text-[max(0.875rem,1.8vh)]' : undefined
                }
            >
                <StandingCard state={state} placeLabels={placeLabels} />
            </div>
        </section>
    );
}
