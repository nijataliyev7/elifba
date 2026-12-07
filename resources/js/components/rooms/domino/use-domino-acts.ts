import { useEffect, useRef, useState } from 'react';
import {
    drawTake,
    freePlaces,
    stillPending,
    tapDraw,
    tapTake,
} from '@/components/rooms/domino/pile';
import {
    barredWhy,
    litTiles,
    litTiles365,
    lockedTiles,
    putBack,
    tapTarget,
    tapTarget365,
    tapTile,
    tapTile365,
    targetsOf,
    targetsOf365,
    togetherLit,
    togetherOffered,
    togetherPath,
    toggleDouble,
} from '@/components/rooms/domino/taps';
import type {
    BarredWhy,
    DominoTap,
    DominoTap365,
    Mine365,
    TickedDouble,
} from '@/components/rooms/domino/taps';
import type { DominoDrawn } from '@/components/rooms/domino/variant';
import type { RoomSound } from '@/components/rooms/use-room-sound';
import { store as actsRoute } from '@/routes/rooms/acts';
import { sendAct } from '@/rooms/act';
import { eventId } from '@/rooms/answer';
import type { ServerClock } from '@/rooms/clock';
import type {
    RoomAct,
    RoomDomino,
    RoomDomino365,
    RoomDomino365End,
} from '@/rooms/contract';
import { roomRequest } from '@/rooms/http';

/** A play as the act posts it, in either game: `[tile]`, `[tile, end]`, or two to four doubles' pairs. */
export type AnyPlayPath = Extract<RoomAct, { kind: 'play' }>['path'];

/** A domino game's state, of either game. */
type AnyDomino = RoomDomino | RoomDomino365;

type Sent = {
    ply: number;
    path: AnyPlayPath;
    status: 'sending' | 'taken' | 'failed';
};

export type DominoActs = {
    /** The tiles a tap may play, in the viewer's own turn: `mine.legal`'s — or, while several doubles are chosen, those `together` still offers. */
    lit: Set<string>;
    /** «Telefon 365»: the tiles barred at every end they fit («qıfıl»), in the viewer's own turn. */
    locked: Set<string>;
    /** The tile lifted to be placed on a target; null: none. */
    picked: string | null;
    /** The ends whose targets the lifted tile lights. */
    targets: RoomDomino365End[];
    /** The play posted at this ply, until the state has it. */
    pending: AnyPlayPath | null;
    /** The play this page posted last, whatever its receipt said: its arrival need not fly. */
    posted: { ply: number; path: AnyPlayPath } | null;
    /** The posted play was not taken: its tile is back in the hand. */
    failed: boolean;
    /** A «Sən aç» or «Oyuna qayıt» is on its way. */
    busy: boolean;
    /** «Telefon 365»: the tile the line says why of — a locked tile tapped, or a lifted tile with a barred end; null: none. */
    reason: { tile: string; why: BarredWhy } | null;
    /** «Telefon 365»: «Qoşaları birlikdə qoy» stands in the line. */
    together: boolean;
    /** «Telefon 365»: the doubles ticked while several are chosen; null outside the choice. */
    ticked: TickedDouble[] | null;
    /** «Telefon 365»: «Göndər» may post the doubles ticked — exactly a play `together` lists. */
    sendable: boolean;
    tapTile: (tile: string) => void;
    tapTarget: (end: RoomDomino365End) => void;
    putBack: () => void;
    yieldOpening: () => void;
    comeBack: () => void;
    /** «Növbəti əl» in the pause after a hand (decision 148): posted once; the page waits for the state. */
    goOn: () => void;
    /** «Növbəti əl» was posted in this pause: the button stands pressed until the state says so. */
    goingOn: boolean;
    /** «Qoşaları birlikdə qoy»: the choice of several doubles begins. */
    startTogether: () => void;
    /** «Göndər»: the doubles ticked, as one play. */
    sendTogether: () => void;
    /** The places posted at the deal that the state still shows free (ADR 038 decision 125). */
    taking: number[];
    /** A tap on a place at the deal: posted at once while the seat may take more. */
    tapPlace: (place: number) => void;
    /** «Bazar»'s panel is open: by itself, while the seat is to draw (decision 126, as amended in Y15: decision 149). */
    boneyardOpen: boolean;
    /** «Bazar»: the place lifted by a draw's first tap of two; null: none. */
    lifted: number | null;
    /** «Bazar»: the places posted as a draw, until the state answers. */
    drawing: number[] | null;
    /** A tap on a free place in «Bazar»'s panel. */
    tapDrawPlace: (place: number) => void;
};

/** A place posted at the deal: its pile, and whether the server took the act. */
type Take = {
    pile: string;
    place: number;
    status: 'sending' | 'taken' | 'late';
};

/** A pile's identity in its game: its hand and its try. */
function pileKey(domino: AnyDomino): string | null {
    return domino.pile === null
        ? null
        : `${domino.pile.hand}.${domino.pile.try}`;
}

const wait = (ms: number) =>
    new Promise<void>((resolve) => window.setTimeout(resolve, ms));

/** What a tap did, in either game: «101»'s taps say no reason. */
type AnyTap = DominoTap | DominoTap365;

/**
 * A seat's taps and acts on its own phone (docs/frontend.md rule 15
 * "Domino" → "Taps", "Away"; ADR 038 decisions 46, 88 and 26): taps choose
 * among the state's plays alone (`taps.ts`); a play is posted at once
 * (`sendAct()`), its tile standing at its end until the state answers, and
 * back in the hand with «Daş qoyulmadı. Yenidən cəhd edin.» if it was not
 * taken. «Tərəfdaşım açsın» and «Oyuna qayıt» are posted the same way.
 * Every act names its game and the ply the page saw; the page then asks
 * for the state, which alone says what happened, and a retry stops once
 * the page shows another ply or another game. Nothing here keeps a clock
 * or a sound: «Geri»'s `undo` is the page's (`sound.tap`).
 *
 * In a game of «Telefon 365» (`phoned`, ADR 039 decisions 51 and 52) the
 * taps are over `mine.legal`, `mine.together` and `mine.barred`: a tile at
 * up to four ends, a locked tile that posts nothing and says why, and the
 * choice of several doubles — «Qoşaları birlikdə qoy», ticks, «Göndər» —
 * posted as one play.
 */
export function useDominoActs({
    roomId,
    gameId,
    drawn,
    clock,
    refresh,
    onGone,
    sound,
}: {
    roomId: string;
    gameId: string;
    /** The game's state, «101»'s or «Telefon 365»'s (`dominoDrawn()`). */
    drawn: DominoDrawn;
    clock: ServerClock;
    refresh: () => void;
    onGone: () => void;
    sound: RoomSound | null;
}): DominoActs {
    const { domino, classic, phoned } = drawn;
    const [pick, setPick] = useState<{ ply: number; tile: string } | null>(
        null,
    );
    const [said, setSaid] = useState<{ ply: number; tile: string } | null>(
        null,
    );
    const [choice, setChoice] = useState<{
        ply: number;
        ticked: TickedDouble[];
    } | null>(null);
    const [sent, setSent] = useState<Sent | null>(null);
    const [busy, setBusy] = useState(false);
    const [takes, setTakes] = useState<Take[]>([]);
    const [lift, setLift] = useState<{ ply: number; place: number } | null>(
        null,
    );
    const [drew, setDrew] = useState<{
        ply: number;
        places: number[];
    } | null>(null);
    // The ply of the pause «Növbəti əl» was posted in (decision 148).
    const [wentOn, setWentOn] = useState<number | null>(null);
    // What a retry reads: the game and the state the page shows now — none once the game is gone from it.
    const shown = useRef<{ game: string; domino: AnyDomino } | null>({
        game: gameId,
        domino,
    });

    useEffect(() => {
        shown.current = { game: gameId, domino };

        return () => {
            shown.current = null;
        };
    }, [gameId, domino]);

    const showing = (test: (domino: AnyDomino) => boolean) =>
        shown.current !== null &&
        shown.current.game === gameId &&
        test(shown.current.domino);

    const mine = sent?.ply === domino.ply ? sent : null;
    const pending =
        mine !== null && mine.status !== 'failed' ? mine.path : null;
    const open = domino.phase === 'play' && pending === null;
    const legal = open ? (classic?.mine?.legal ?? null) : null;
    // «Telefon 365»'s own part, while the seat may tap: what it may play, together, and may not.
    const own: Mine365 | null = open ? (phoned?.mine ?? null) : null;
    const picked = pick?.ply === domino.ply ? pick.tile : null;
    const ticked = choice?.ply === domino.ply ? choice.ticked : null;
    const reasonTile = said?.ply === domino.ply ? said.tile : null;
    const reasonWhy = reasonTile === null ? null : barredWhy(own, reasonTile);
    const send = ticked === null ? null : togetherPath(own, ticked);
    const pile = pileKey(domino);
    const ownSeat = domino.mine?.seat ?? null;
    const taking = stillPending(
        domino.pile,
        takes
            .filter((one) => one.pile === pile && one.status !== 'late')
            .map((one) => one.place),
    );
    const take = drawTake(domino);
    const drawing = drew?.ply === domino.ply ? drew.places : null;
    // The panel opens by itself while the seat is to draw, and stays open while it is to draw again in the same turn.
    const boneyardOpen = take !== null;
    const lifted =
        take !== null && lift?.ply === domino.ply && drawing === null
            ? lift.place
            : null;

    const post = (act: RoomAct, keepTrying: () => boolean) =>
        sendAct({
            act,
            post: (body) => roomRequest('POST', actsRoute.url(roomId), body),
            wait,
            keepTrying,
        });

    const play = (path: AnyPlayPath) => {
        const ply = domino.ply;

        setSent({ ply, path, status: 'sending' });
        void post(
            {
                event_id: eventId(clock.now() ?? 0),
                game_id: gameId,
                kind: 'play',
                ply,
                path,
            },
            () =>
                showing(
                    (shownDomino) =>
                        shownDomino.ply === ply && shownDomino.phase === 'play',
                ),
        ).then((outcome) => {
            if (outcome.kind === 'gone') {
                onGone();

                return;
            }

            const taken =
                outcome.kind === 'receipt' && outcome.receipt.status !== 'late';

            setSent({ ply, path, status: taken ? 'taken' : 'failed' });
            refresh();
        });
    };

    const apply = (result: AnyTap) => {
        if (result.sound !== null) {
            sound?.tap(result.sound);
        }

        setPick(
            result.picked === null
                ? null
                : { ply: domino.ply, tile: result.picked },
        );
        setSaid(
            'reason' in result && result.reason !== null
                ? { ply: domino.ply, tile: result.reason }
                : null,
        );

        if (mine?.status === 'failed') {
            // A new tap after a refusal: «Daş qoyulmadı» has been read.
            setSent(null);
        }

        if (result.send !== null) {
            play(result.send);
        }
    };

    const once = async (act: RoomAct, keepTrying: () => boolean) => {
        if (busy) {
            return;
        }

        setBusy(true);
        const outcome = await post(act, keepTrying);

        setBusy(false);

        if (outcome.kind === 'gone') {
            onGone();
        } else {
            refresh();
        }
    };

    const takePlace = (place: number) => {
        const ply = domino.ply;
        const key = pile;

        if (key === null) {
            return;
        }

        setTakes((list) => [
            ...list.filter((one) => one.pile === key),
            { pile: key, place, status: 'sending' },
        ]);
        void post(
            {
                event_id: eventId(clock.now() ?? 0),
                game_id: gameId,
                kind: 'take',
                ply,
                path: [place],
            },
            () =>
                showing(
                    (shownDomino) =>
                        shownDomino.phase === 'deal' &&
                        pileKey(shownDomino) === key &&
                        shownDomino.pile?.places[place - 1]?.by === null,
                ),
        ).then((outcome) => {
            if (outcome.kind === 'gone') {
                onGone();

                return;
            }

            const taken =
                outcome.kind === 'receipt' && outcome.receipt.status !== 'late';

            // A place lost to a quicker hand is `late`, and says nothing: the state shows whose it is (decision 112).
            setTakes((list) =>
                list.map((one) =>
                    one.pile === key && one.place === place
                        ? { ...one, status: taken ? 'taken' : 'late' }
                        : one,
                ),
            );
            refresh();
        });
    };

    const drawPlaces = (places: number[]) => {
        const ply = domino.ply;

        setDrew({ ply, places });
        void post(
            {
                event_id: eventId(clock.now() ?? 0),
                game_id: gameId,
                kind: 'draw',
                ply,
                path:
                    places.length === 1 ? [places[0]] : [places[0], places[1]],
            },
            () =>
                showing(
                    (shownDomino) =>
                        shownDomino.ply === ply && shownDomino.phase === 'play',
                ),
        ).then((outcome) => {
            if (outcome.kind === 'gone') {
                onGone();

                return;
            }

            if (
                outcome.kind !== 'receipt' ||
                outcome.receipt.status === 'late'
            ) {
                // Not taken: the places stand free again, and the seat taps again.
                setDrew((last) => (last?.ply === ply ? null : last));
            }

            refresh();
        });
    };

    return {
        taking,
        tapPlace: (place) => {
            const chosen = tapTake(domino, ownSeat, taking, place);

            if (chosen !== null) {
                takePlace(chosen);
            }
        },
        boneyardOpen,
        lifted,
        drawing,
        tapDrawPlace: (place) => {
            if (drawing !== null || domino.pile === null) {
                return;
            }

            const result = tapDraw(
                take,
                freePlaces(domino.pile),
                lifted,
                place,
            );

            if (result.sound !== null) {
                sound?.tap(result.sound);
            }

            setLift(
                result.lifted === null
                    ? null
                    : { ply: domino.ply, place: result.lifted },
            );

            if (result.send !== null) {
                drawPlaces(result.send);
            }
        },
        lit:
            phoned === null
                ? litTiles(legal)
                : ticked !== null
                  ? togetherLit(own, ticked)
                  : litTiles365(own),
        locked: ticked === null ? lockedTiles(own) : new Set(),
        picked,
        targets:
            phoned === null
                ? targetsOf(legal, picked)
                : ticked !== null
                  ? []
                  : targetsOf365(own, picked),
        pending,
        posted: sent,
        failed: mine?.status === 'failed',
        busy,
        reason:
            reasonTile === null || reasonWhy === null
                ? null
                : { tile: reasonTile, why: reasonWhy },
        together: ticked === null && picked === null && togetherOffered(own),
        ticked,
        sendable: send !== null,
        tapTile: (tile) => {
            if (phoned === null) {
                apply(tapTile(legal, picked, tile));

                return;
            }

            if (ticked !== null) {
                setChoice({
                    ply: domino.ply,
                    ticked: toggleDouble(own, ticked, tile),
                });

                return;
            }

            apply(tapTile365(own, picked, tile));
        },
        tapTarget: (end) =>
            apply(
                phoned !== null
                    ? tapTarget365(own, picked, end)
                    : end === 'left' || end === 'right'
                      ? tapTarget(legal, picked, end)
                      : { picked, send: null, sound: null },
            ),
        putBack: () => {
            if (ticked !== null) {
                // «Geri» ends the choice of several doubles, with the phone's `undo`.
                setChoice(null);
                sound?.tap('undo');

                return;
            }

            apply(putBack(picked));
        },
        startTogether: () => {
            setPick(null);
            setSaid(null);

            if (mine?.status === 'failed') {
                setSent(null);
            }

            setChoice({ ply: domino.ply, ticked: [] });
        },
        sendTogether: () => {
            if (send === null) {
                return;
            }

            setChoice(null);
            play(send);
        },
        yieldOpening: () => {
            const ply = domino.ply;

            void once(
                {
                    event_id: eventId(clock.now() ?? 0),
                    game_id: gameId,
                    kind: 'yield',
                    ply,
                },
                () => showing((shownDomino) => shownDomino.ply === ply),
            );
        },
        comeBack: () =>
            void once(
                {
                    event_id: eventId(clock.now() ?? 0),
                    game_id: gameId,
                    kind: 'back',
                },
                () => showing((shownDomino) => shownDomino.phase !== 'over'),
            ),
        goOn: () => {
            const ply = domino.ply;

            if (busy || domino.phase !== 'sheet' || wentOn === ply) {
                return;
            }

            setWentOn(ply);
            void once(
                {
                    event_id: eventId(clock.now() ?? 0),
                    game_id: gameId,
                    kind: 'next',
                    ply,
                },
                () =>
                    showing(
                        (shownDomino) =>
                            shownDomino.phase === 'sheet' &&
                            shownDomino.ply === ply,
                    ),
            );
        },
        goingOn: domino.phase === 'sheet' && wentOn === domino.ply,
    };
}
