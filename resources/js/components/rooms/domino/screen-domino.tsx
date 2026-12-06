import { useRef } from 'react';
import { computerOf } from '@/components/rooms/computer';
import {
    useDominoArrival,
    usePileArrival,
} from '@/components/rooms/domino/arrival';
import { DominoLine } from '@/components/rooms/domino/domino-line';
import { DominoStrip } from '@/components/rooms/domino/domino-strip';
import { DominoTable } from '@/components/rooms/domino/domino-table';
import { HandSheet } from '@/components/rooms/domino/hand-sheet';
import {
    DominoTitle,
    ScoredLabel,
    stepsOf,
} from '@/components/rooms/domino/live-domino';
import { DominoDefs } from '@/components/rooms/domino/tile';
import { AFTER_STEPS_MS } from '@/components/rooms/domino/turn';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import { Countdown } from '@/components/rooms/live-round';
import { useRivalry } from '@/components/rooms/rivalry-strip';
import type { RivalryIcons } from '@/components/rooms/rivalry-strip';
import { ScreenFit } from '@/components/rooms/screen-fit';
import { ScreenTauntReaction } from '@/components/rooms/taunt-parts';
import type { TauntList } from '@/components/rooms/taunt-parts';
import type { RoomMotion } from '@/components/rooms/use-motion';
import { useServerNow } from '@/components/rooms/use-server-now';
import type { ServerClock } from '@/rooms/clock';
import type { RoomDominoGame, RoomState } from '@/rooms/contract';

/**
 * A live domino game on the big screen (docs/frontend.md rule 15 "Domino"
 * → "The screen", ADR 038 decision 45): the strip in `vh`, the head —
 * «101 · 30 san · Para 2×2» over «Əl :number» — and the line of whose turn
 * it is, then the table at the height that is left: the line large,
 * turning inside it, the seats on its four sides with their names large,
 * their tile backs, the turn's ring and seconds, «PAS», `Bot`, and the
 * boneyard at one corner. Never a hand: the screen has no tiles to show,
 * whoever's account it reads with. The sheet opens over the table by
 * itself; a taunt's reaction covers the whole screen. It writes nothing
 * and moves only what it saw arrive. In «Telefon 365» a play's points
 * rise over its tile and fly to the strip here too (`ScoredLabel`).
 *
 * A game taken by hand (ADR 038 decision 127): in the deal the pile is the
 * table's middle — 28 backs, large, a taken place its taker's first
 * letter —, the seats count up on their chips, and the places that leave
 * fly to their takers' chips; after it the boneyard's backs lie at its
 * corner in the order of their places, lit while a seat draws. No face of
 * a tile before its pile is open.
 */
export function ScreenDomino({
    state,
    game,
    drawn,
    clock,
    placeLabels,
    motion,
    icons,
    taunts,
    tauntsHidden,
}: {
    state: RoomState;
    game: RoomDominoGame;
    drawn: DominoDrawn;
    clock: ServerClock;
    placeLabels: string[];
    motion: RoomMotion;
    icons: RivalryIcons;
    taunts: TauntList;
    tauntsHidden: boolean;
}) {
    const { domino, phoned } = drawn;
    const root = useRef<HTMLElement>(null);
    const now = useServerNow(clock, true);
    const arrival = useDominoArrival(game.id, drawn);
    const pileMoved = usePileArrival(game.id, drawn);
    const rivalry = useRivalry(state, null);

    return (
        <section
            ref={root}
            data-phase={domino.phase}
            data-ply={domino.ply}
            data-hand={domino.hand?.number}
            data-motion={motion.phase ? 'on' : undefined}
            className="relative flex min-h-0 flex-1 flex-col gap-[2vh]"
        >
            <DominoDefs />
            <DominoStrip
                rivalry={rivalry}
                state={state}
                game={game}
                drawn={drawn}
                viewer={null}
                placeLabels={placeLabels}
                icons={icons}
                moves={motion.strip && (phoned === null || arrival !== null)}
                big
            />

            <ScreenTauntReaction
                shown={state.taunts?.shown}
                players={state.players}
                taunts={taunts}
                now={now}
                hidden={tauntsHidden}
            />

            <div className="flex items-end justify-between gap-[3vw]">
                <DominoTitle
                    game={game}
                    domino={domino}
                    motion={motion.round}
                    big
                />
                <div className="min-w-0">
                    <DominoLine
                        drawn={drawn}
                        game={game}
                        players={state.players}
                        viewer={null}
                        now={now}
                        motion={motion.phase}
                        arrived={arrival !== null}
                        since={arrival?.since ?? null}
                        big
                    />
                </div>
            </div>

            <div className="relative flex min-h-0 flex-1">
                <DominoTable
                    drawn={drawn}
                    table={game.table}
                    players={state.players}
                    computer={computerOf(game)}
                    viewer={null}
                    now={now}
                    arrival={arrival}
                    leaving={
                        pileMoved === null ||
                        !motion.phase ||
                        pileMoved.leaving.length === 0
                            ? null
                            : { key: pileMoved.key, places: pileMoved.leaving }
                    }
                    big
                    className="flex-1"
                />
                {domino.phase === 'countdown' && (
                    <div
                        key={`countdown:${game.id}`}
                        className="pointer-events-none absolute inset-0 z-10 flex flex-col rounded-[2.4vh] bg-background/85 backdrop-blur-[3px]"
                    >
                        <ScreenFit className="flex-1">
                            <Countdown
                                game={game}
                                until={domino.starts_ms}
                                now={now}
                                big
                            />
                        </ScreenFit>
                    </div>
                )}
                {domino.phase === 'sheet' && (
                    <div className="absolute inset-0 z-20 flex flex-col items-center p-[3vh]">
                        {/* Fitted to the table it covers: nobody scrolls a screen on a wall. */}
                        <ScreenFit className="h-full w-[min(72vw,64rem)]">
                            <div data-sheet-panel className="my-auto">
                                <HandSheet
                                    key={`sheet:${domino.sheet.hand}`}
                                    drawn={drawn}
                                    target={game.target}
                                    players={state.players}
                                    computer={computerOf(game)}
                                    viewer={null}
                                    now={now}
                                    rises={
                                        arrival !== null
                                            ? stepsOf(drawn, arrival).ends +
                                              AFTER_STEPS_MS
                                            : null
                                    }
                                    big
                                />
                            </div>
                        </ScreenFit>
                    </div>
                )}
            </div>

            <ScoredLabel
                root={root}
                drawn={drawn}
                game={game}
                players={state.players}
                viewer={null}
                arrival={arrival}
                big
            />
        </section>
    );
}
