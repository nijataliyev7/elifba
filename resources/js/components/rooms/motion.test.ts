import { describe, expect, it } from 'vite-plus/test';
import { RoomState } from '@/rooms/contract';
import type { RoomState as State } from '@/rooms/contract';
import { nextDrawn, ownArrival } from './draughts/use-arrival';
import {
    countUpValue,
    momentKey,
    rankShift,
    roomMoment,
    sawBegin,
    stagger,
    stripMoves,
} from './motion';

/*
 * A room game's motion (docs/frontend.md rule 15 "Motion", ADR 025): a page
 * animates only a moment it saw begin, so a reload or a state fetched again
 * replays nothing; a ranking's rows move only between two orders the
 * server gave; a count shows the server's numbers at both ends.
 */
const fixtures = import.meta.glob<unknown>(
    '../../../../tests/Fixtures/rooms/state.*.json',
    { eager: true, import: 'default' },
);

function state(name: string): State {
    return RoomState.parse(
        fixtures[`../../../../tests/Fixtures/rooms/state.${name}.json`],
    );
}

/** The same domino state with some of its game's fields changed. */
function withDomino(base: State, change: { ply: number }): State {
    if (base.domino === null) {
        throw new Error('a domino game is needed');
    }

    return { ...base, domino: { ...base.domino, ...change } } as State;
}

/** The same state with its round in another phase or index, or its game over. */
function moved(
    base: State,
    change: { index?: number; phase?: 'study' | 'answer' | 'reveal' },
): State {
    if (base.round === null) {
        throw new Error('a round is needed');
    }

    return {
        ...base,
        round: {
            ...base.round,
            index: change.index ?? base.round.index,
            phase: change.phase ?? base.round.phase,
        },
    } as State;
}

describe('roomMoment', () => {
    it("names the lobby, a round in its phase and a game's end", () => {
        expect(roomMoment(null).phase).toBe('none');
        expect(roomMoment(state('lobby'))).toEqual({
            game: null,
            round: null,
            phase: 'lobby',
        });

        const countdown = state('countdown');
        expect(roomMoment(countdown)).toEqual({
            game: countdown.game?.id,
            round: 0,
            phase: 'countdown',
        });

        const over = state('over');
        expect(roomMoment(over)).toEqual({
            game: over.game?.id,
            round: null,
            phase: 'over',
        });
    });
});

describe('sawBegin', () => {
    it('draws the moment a page opened on still', () => {
        const reveal = state('reveal');
        const first = roomMoment(reveal);

        // The same moment fetched again (room.changed, the poll): nothing replays.
        expect(
            sawBegin(first, roomMoment(structuredClone(reveal)), 'phase'),
        ).toBe(false);
        expect(sawBegin(first, roomMoment(reveal), 'round')).toBe(false);

        // The next round's question: the page saw it begin.
        const next = moved(reveal, {
            index: (reveal.round?.index ?? 0) + 1,
            phase: 'answer',
        });
        expect(sawBegin(first, roomMoment(next), 'phase')).toBe(true);
        expect(sawBegin(first, roomMoment(next), 'round')).toBe(true);
    });

    it('keeps a round one moment at round depth through its phases', () => {
        const answer = state('answer');
        const first = roomMoment(answer);
        const reveal = moved(answer, { phase: 'reveal' });

        expect(sawBegin(first, roomMoment(reveal), 'phase')).toBe(true);
        expect(sawBegin(first, roomMoment(reveal), 'round')).toBe(false);
    });

    it("plays a game's end only when the page saw the game run", () => {
        const over = state('over');

        // Opened, or reloaded, on the final: still.
        expect(sawBegin(roomMoment(over), roomMoment(over), 'phase')).toBe(
            false,
        );
        // Watched the last reveal, then the end: it plays.
        expect(
            sawBegin(roomMoment(state('reveal')), roomMoment(over), 'phase'),
        ).toBe(true);
        // Opened in the lobby, a game ran and ended: it plays.
        expect(
            sawBegin(roomMoment(state('lobby')), roomMoment(over), 'phase'),
        ).toBe(true);
    });
});

describe('stripMoves', () => {
    it('draws the strip still during a question and on a reveal the page opened on', () => {
        const countdown = state('countdown');
        const answer = state('answer');
        const reveal = moved(answer, { phase: 'reveal' });
        const opened = roomMoment(countdown);

        // The countdown, the study and the question: still, whatever the page saw begin.
        expect(stripMoves(opened, roomMoment(countdown))).toBe(false);
        expect(stripMoves(opened, roomMoment(state('study')))).toBe(false);
        expect(stripMoves(opened, roomMoment(answer))).toBe(false);
        // A reveal the page saw begin: it moves, once.
        expect(stripMoves(opened, roomMoment(reveal))).toBe(true);
        expect(stripMoves(roomMoment(answer), roomMoment(reveal))).toBe(true);
        // Opened, reloaded or joined on the reveal: complete and still.
        expect(stripMoves(roomMoment(reveal), roomMoment(reveal))).toBe(false);
        expect(
            stripMoves(roomMoment(reveal), roomMoment(structuredClone(reveal))),
        ).toBe(false);
    });
});

describe('rankShift', () => {
    it('moves rows only between two orders the server gave', () => {
        const before = [
            { player_id: 'aysel', points: 20, place: 1 },
            { player_id: 'murad', points: 17, place: 2 },
            { player_id: 'nergiz', points: 0, place: null },
        ];
        const after = [
            { player_id: 'murad', points: 36, place: 1 },
            { player_id: 'aysel', points: 20, place: 2 },
            { player_id: 'nergiz', points: 14, place: 3 },
            { player_id: 'tural', points: 0, place: null },
        ];

        expect(Object.fromEntries(rankShift(before, after))).toEqual({
            murad: 1,
            aysel: -1,
            nergiz: 0,
        });
    });

    it('moves nothing without a previous order the page showed', () => {
        expect(
            rankShift(null, [{ player_id: 'aysel', points: 20, place: 1 }])
                .size,
        ).toBe(0);
    });
});

describe('countUpValue', () => {
    it("counts the server's numbers, from one to the other and never past it", () => {
        expect(countUpValue(20, 37, 0)).toBe(20);
        expect(countUpValue(20, 37, 1)).toBe(37);
        expect(countUpValue(20, 37, 1.4)).toBe(37);

        let last = 20;

        for (let step = 0; step <= 20; step++) {
            const value = countUpValue(20, 37, step / 20);

            expect(Number.isInteger(value)).toBe(true);
            expect(value).toBeGreaterThanOrEqual(last);
            expect(value).toBeLessThanOrEqual(37);
            last = value;
        }

        expect(countUpValue(0, 0, 0.5)).toBe(0);
    });
});

describe('stagger', () => {
    it('brings the last item in within the cap', () => {
        expect(stagger(0)).toBe(0);
        expect(stagger(2)).toBe(50);
        expect(stagger(30)).toBe(150);
        expect(stagger(30, 50, 400)).toBe(400);
    });
});

/*
 * A match's motion (ADR 034 decisions 29 and 30): its moment is the game,
 * the ply and the phase, so every move is one; a move slides only when the
 * page saw it arrive — the ply one more than the ply it drew — and a page
 * opened on a position, a state more than one ply ahead or fetched again
 * draws the board still. Its strip moves at a move the page saw begin.
 */
describe('a match', () => {
    const countdown = state('match.countdown');
    const play = state('match.play');
    const over = state('match.over');
    const match = (source: State) => {
        if (source.match === null) {
            throw new Error('a match is needed');
        }

        return source.match;
    };
    const at = (source: State, ply: number): State =>
        ({ ...source, match: { ...match(source), ply } }) as State;

    it('takes the game, the ply and the phase for its moment', () => {
        const game = play.game?.id ?? null;

        expect(roomMoment(countdown)).toEqual({
            game,
            round: 0,
            phase: 'countdown',
        });
        expect(roomMoment(play)).toEqual({ game, round: 2, phase: 'play' });
        expect(roomMoment(over)).toEqual({ game, round: null, phase: 'over' });
        expect(
            sawBegin(roomMoment(play), roomMoment(at(play, 3)), 'phase'),
        ).toBe(true);
        expect(sawBegin(roomMoment(play), roomMoment(play), 'phase')).toBe(
            false,
        );
        // The strip moves at a move the page saw begin, never on the one it opened on.
        expect(stripMoves(roomMoment(play), roomMoment(at(play, 3)))).toBe(
            true,
        );
        expect(stripMoves(roomMoment(play), roomMoment(play))).toBe(false);
        expect(stripMoves(roomMoment(countdown), roomMoment(countdown))).toBe(
            false,
        );
    });

    it('slides a move only when the page saw it arrive', () => {
        const game = play.game?.id ?? '';
        const opened = nextDrawn(null, game, match(at(play, 1)));

        // Opened on a position: still.
        expect(opened.arrival).toBeNull();

        // The next ply: it arrived, from the position the page drew.
        const next = nextDrawn(opened, game, match(play));

        expect(next.arrival?.last).toEqual(match(play).last);
        expect(next.arrival?.before).toBe(opened.position);

        // Fetched again at the same ply: the same drawing, nothing replayed anew.
        expect(nextDrawn(next, game, match(play))).toBe(next);

        // Two plies ahead, or another game: still.
        expect(nextDrawn(opened, game, match(at(play, 3))).arrival).toBeNull();
        expect(nextDrawn(opened, 'another', match(play)).arrival).toBeNull();
    });

    it('never slides the viewer’s own move again, even when its answer was lost (D5)', () => {
        const game = play.game?.id ?? '';
        const arrival = nextDrawn(
            nextDrawn(null, game, match(at(play, 1))),
            game,
            match(play),
        ).arrival;
        const path = match(play).last?.path ?? [];

        // Posted at the ply before: it stands where it went, whether the receipt came back or not.
        expect(ownArrival(arrival, { ply: 1, path }, 2)).toBe(true);
        // The other seat's move, a move posted at another ply, or nothing posted: it slides.
        expect(ownArrival(arrival, { ply: 1, path: ['a3', 'b4'] }, 2)).toBe(
            false,
        );
        expect(ownArrival(arrival, { ply: 0, path }, 2)).toBe(false);
        expect(ownArrival(arrival, null, 2)).toBe(false);
        expect(ownArrival(null, { ply: 1, path }, 2)).toBe(false);
    });
});

describe('a domino game’s moments', () => {
    const GAME = '01kaqs0a1b2c3d4e5f6g7h8j9k';

    it('are the game, the ply and the phase on every fixture (ADR 038 decision 41)', () => {
        const moments: Record<string, ReturnType<typeof roomMoment>> = {
            chosen: { game: null, round: null, phase: 'lobby' },
            countdown: { game: GAME, round: 0, phase: 'countdown' },
            play: { game: GAME, round: 6, phase: 'play' },
            screen: { game: GAME, round: 6, phase: 'play' },
            watch: { game: GAME, round: 6, phase: 'play' },
            away: { game: GAME, round: 4, phase: 'play' },
            drew: { game: GAME, round: 21, phase: 'play' },
            opener: { game: GAME, round: 21, phase: 'play' },
            'sheet.blocked': { game: GAME, round: 21, phase: 'sheet' },
            'sheet.finished': { game: GAME, round: 25, phase: 'sheet' },
            'sheet.tied': { game: GAME, round: 24, phase: 'sheet' },
            'sheet.void': { game: GAME, round: 1, phase: 'sheet' },
            over: { game: GAME, round: null, phase: 'over' },
            stopped: { game: GAME, round: null, phase: 'over' },
        };

        expect(
            Object.keys(fixtures).filter(
                // A game taken by hand (`*.pick.*`, Y13) is drawn from Y14 (ADR 038 decision 131).
                (key) =>
                    key.includes('state.domino.') && !key.includes('.pick.'),
            ),
        ).toHaveLength(14);

        for (const [name, moment] of Object.entries(moments)) {
            expect(roomMoment(state(`domino.${name}`)), name).toEqual(moment);
        }
    });

    it('make a pile laid face down one moment while seats take from it, and every act after the deal a moment (ADR 038 decision 128)', () => {
        const deal = roomMoment(state('domino.pick.deal'));

        expect(deal).toEqual({
            game: deal.game,
            round: 'pile:1.0',
            phase: 'deal',
        });
        // Takes come in bunches: a later ply of the same pile is the same moment.
        expect(
            momentKey(
                roomMoment(withDomino(state('domino.pick.deal'), { ply: 13 })),
                'phase',
            ),
        ).toBe(momentKey(deal, 'phase'));
        expect(roomMoment(state('domino.pick.thrown')).round).toBe('pile:1.0');
        expect(roomMoment(state('domino.pick.play')).round).toBe(16);
        expect(roomMoment(state('domino.pick.drawing')).round).toBe(29);
        // A draw by a seat's own tap moves the ply: a moment of its own.
        expect(roomMoment(state('domino.pick.drew')).round).toBe(30);
        expect(roomMoment(state('domino.pick.sheet')).phase).toBe('sheet');
    });

    it('make a play a moment, the sheet after a hand’s last play another, and the next hand’s opening a third', () => {
        const play = roomMoment(state('domino.play'));
        const sheet = roomMoment(state('domino.sheet.blocked'));
        const opened = roomMoment(state('domino.opener'));

        expect(sawBegin(play, sheet, 'phase')).toBe(true);
        // The sheet and the next hand's opening share the ply: two phases of it.
        expect(sheet.round).toBe(opened.round);
        expect(sawBegin(sheet, opened, 'phase')).toBe(true);
        expect(sawBegin(sheet, opened, 'round')).toBe(false);
        // A state fetched again is the same moment.
        expect(sawBegin(play, roomMoment(state('domino.play')), 'phase')).toBe(
            false,
        );
    });

    it('move the strip at a hand’s end the page saw begin, never on a page opened on it', () => {
        const play = roomMoment(state('domino.play'));
        const sheet = roomMoment(state('domino.sheet.finished'));

        expect(stripMoves(play, sheet)).toBe(true);
        expect(stripMoves(sheet, sheet)).toBe(false);
        expect(stripMoves(play, roomMoment(state('domino.countdown')))).toBe(
            false,
        );
    });
});
