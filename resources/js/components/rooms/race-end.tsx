import { Medal, Trophy } from 'lucide-react';
import type { ReactNode } from 'react';
import { gameSummary } from '@/components/rooms/catalog';
import { EndHead } from '@/components/rooms/end-head';
import { finalRows, holdsFirst, viewerLost } from '@/components/rooms/final';
import { GameFinal } from '@/components/rooms/final-standing';
import type { RoomMotion } from '@/components/rooms/use-motion';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { RoomGame, RoomState } from '@/rooms/contract';

/**
 * A race's end (docs/frontend.md rule 15 "The final", ADR 025): «Oyun
 * bitdi» with what was played, and its final — the room's standing. On a
 * phone the viewer's own row says «siz» and, in a room without a screen,
 * its confetti is the room's; on the screen (`big`) under «Otağın
 * sıralaması», larger and at the screen's pace.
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
    const lines = won
        ? [
              { text: `${t('rooms.game.over')} · ${gameSummary(t, game)}` },
              { text: t('rooms.game.won_you'), strong: true },
          ]
        : lost
          ? [
                { text: `${t('rooms.game.over')} · ${gameSummary(t, game)}` },
                { text: t('rooms.game.lost_you'), strong: true },
                { text: t('rooms.game.consolation'), wrap: true },
            ]
          : [
                { text: t('rooms.game.over'), strong: true },
                { text: gameSummary(t, game) },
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
                muted={lost}
                lines={lines}
                big={big}
            />
            {big && (
                <h2 className="text-[2.8vh] font-semibold">
                    {t('rooms.game.standing')}
                </h2>
            )}
            <GameFinal
                state={state}
                placeLabels={placeLabels}
                animate={motion.phase}
                big={big}
            />
            {!big && replay !== undefined && replay !== null && (
                <div className="flex justify-center py-2">{replay}</div>
            )}
        </section>
    );
}
