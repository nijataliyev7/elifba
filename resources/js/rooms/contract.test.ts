import { describe, expect, it } from 'vite-plus/test';
import type { z } from 'zod';
import {
    ROOM_STATE_VERSION,
    RoomAct,
    RoomActReceipt,
    RoomAnswer,
    RoomAnswerReceipt,
    RoomChangedEvent,
    RoomItem,
    RoomLetter,
    RoomLetterReceipt,
    RoomState,
    RoomTaunt,
    RoomTauntReceipt,
} from './contract';
import type { RoomDomino, RoomDomino365, RoomDominoGame } from './contract';

/*
 * Every fixture in tests/Fixtures/rooms parses with its strict schema; Pest
 * round-trips the same files through the PHP DTOs
 * (tests/Unit/Rooms/RoomContractTest.php) and builds the lobby from rows
 * (tests/Feature/Rooms/RoomStateTest.php). The prefix of a file name names
 * its schema. judge.json holds the cases of the server's judge, not a
 * payload a device receives: only its items are read here.
 */
const fixtures = import.meta.glob<unknown>(
    '../../../tests/Fixtures/rooms/*.json',
    { eager: true, import: 'default' },
);

const schemas: Record<string, z.ZodType> = {
    state: RoomState,
    answer: RoomAnswer,
    receipt: RoomAnswerReceipt,
    taunt: RoomTaunt,
    'taunt-receipt': RoomTauntReceipt,
    act: RoomAct,
    'act-receipt': RoomActReceipt,
    letter: RoomLetter,
    'letter-receipt': RoomLetterReceipt,
};

function schemaOf(path: string): z.ZodType | undefined {
    const name = path.split('/').pop() ?? '';

    return schemas[name.slice(0, name.indexOf('.'))];
}

function fixture(name: string): unknown {
    return fixtures[`../../../tests/Fixtures/rooms/${name}.json`];
}

type State = z.infer<typeof RoomState>;
type Round = NonNullable<State['round']>;

const lobby = fixture('state.lobby') as State;
const payloads = Object.entries(fixtures).filter(
    ([path]) => !path.endsWith('/judge.json'),
);

describe('room fixtures', () => {
    it('accepts the lobby fixture', () => {
        const result = RoomState.safeParse(lobby);

        expect(result.error).toBeUndefined();
        expect(result.data).toEqual(lobby);
    });

    it('has a fixture for every phase, the answer and the receipt', () => {
        for (const name of [
            'state.lobby',
            'state.countdown',
            'state.study',
            'state.answer',
            'state.reveal',
            'state.over',
            'answer',
            'receipt',
            'state.study.cells',
            'state.answer.cells',
            'state.reveal.cells',
            'state.study.shapes',
            'state.answer.sequence',
            'state.reveal.sequence',
            'state.answer.odd',
            'state.reveal.odd',
            'state.answer.anagram',
            'state.reveal.anagram',
            'answer.anagram',
            'state.answer.spelling',
            'state.reveal.spelling',
            'answer.spelling',
            'state.chosen',
            'state.taunted',
            'state.screen-taunted',
            'taunt',
            'taunt-receipt',
            'state.voice',
            'state.voice.off',
            'state.match.chosen',
            'state.match.countdown',
            'state.match.play',
            'state.match.watch',
            'state.match.offer',
            'state.match.over',
            'state.match.computer',
            'state.match.computer.chosen',
            'act',
            'act-receipt',
            'state.answer.anagram.bought',
            'letter',
            'letter-receipt',
        ]) {
            expect(fixture(name), name).toBeDefined();
        }
    });

    it('names the word of a word game in the reveal alone', () => {
        for (const game of ['anagram', 'spelling']) {
            const answer = fixture(`state.answer.${game}`) as State;
            const reveal = fixture(`state.reveal.${game}`) as State;
            const asked = answer.round as Extract<Round, { phase: 'answer' }>;
            const revealed = (
                reveal.round as Extract<Round, { phase: 'reveal' }>
            ).reveal;

            expect(revealed.word, game).not.toBeNull();
            expect(JSON.stringify(answer), game).not.toContain('"word":');

            // The word in the question's own phase is refused.
            expect(
                RoomState.safeParse({
                    ...answer,
                    round: { ...asked, word: revealed.word },
                }).success,
            ).toBe(false);
        }

        // An anagram's tiles never spell the word; a spelling shows it among four.
        const anagram = (fixture('state.answer.anagram') as State)
            .round as Extract<Round, { phase: 'answer' }>;
        const spelling = (fixture('state.answer.spelling') as State)
            .round as Extract<Round, { phase: 'answer' }>;

        expect(anagram.ask.items.map((item) => item.text).join('')).not.toBe(
            'ALMA',
        );
        expect(spelling.ask.items).toHaveLength(4);
        expect(spelling.ask.items.map((item) => item.text)).toContain('kitab');
    });

    it.each(payloads)('%s parses strictly', (path, data) => {
        const schema = schemaOf(path);
        const result = schema?.safeParse(data);

        expect(schema, path).toBeDefined();
        expect(result?.error).toBeUndefined();
        expect(result?.data).toEqual(data);
    });

    it("reads the judge cases' items as items", () => {
        const judge = fixture('judge') as {
            cases: { items: unknown[] }[];
        };

        expect(judge.cases.length).toBeGreaterThan(0);

        for (const entry of judge.cases) {
            for (const item of entry.items) {
                expect(RoomItem.safeParse(item).error).toBeUndefined();
            }
        }
    });
});

describe('what a state never carries', () => {
    it('refuses a state that carries an account id or an address', () => {
        const [first, ...rest] = lobby.players;

        for (const extra of [
            { user_id: 7 },
            { account_id: 7 },
            { email: 'resad@example.com' },
            { ip: '10.0.0.7' },
        ]) {
            expect(
                RoomState.safeParse({
                    ...lobby,
                    players: [{ ...first, ...extra }, ...rest],
                }).success,
            ).toBe(false);
            expect(
                RoomState.safeParse({ ...lobby, me: { ...lobby.me, ...extra } })
                    .success,
            ).toBe(false);
            expect(
                RoomState.safeParse({
                    ...lobby,
                    room: { ...lobby.room, ...extra },
                }).success,
            ).toBe(false);
            expect(RoomState.safeParse({ ...lobby, ...extra }).success).toBe(
                false,
            );
        }
    });

    it('refuses a player known by anything but a row id', () => {
        const [first, ...rest] = lobby.players;

        expect(
            RoomState.safeParse({
                ...lobby,
                players: [{ ...first, id: 7 }, ...rest],
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({ ...lobby, me: { ...lobby.me, player_id: 7 } })
                .success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...lobby,
                ranking: [{ player_id: 7, points: 20, place: 1 }],
            }).success,
        ).toBe(false);
    });

    it('refuses a solution outside the reveal', () => {
        const reveal = fixture('state.reveal') as State;
        const revealed = (reveal.round as Extract<Round, { phase: 'reveal' }>)
            .reveal;

        for (const name of ['state.countdown', 'state.study', 'state.answer']) {
            const state = fixture(name) as State;
            const round = state.round as Round;

            // The reveal in an earlier phase, whole or in parts.
            for (const leak of [
                { reveal: revealed },
                { solution: revealed.solution },
                { reveal: { ...revealed, mine: null, results: [] } },
                { closes_ms: round.bell_ms, next_ms: round.bell_ms + 3000 },
            ]) {
                expect(
                    RoomState.safeParse({
                        ...state,
                        round: { ...round, ...leak },
                    }).success,
                    `${name} with ${Object.keys(leak).join(', ')}`,
                ).toBe(false);
            }

            // Nor beside the round, the game or a ranking row.
            expect(
                RoomState.safeParse({ ...state, solution: revealed.solution })
                    .success,
            ).toBe(false);
            expect(
                RoomState.safeParse({
                    ...state,
                    game: { ...state.game, solution: revealed.solution },
                }).success,
            ).toBe(false);
            expect(
                RoomState.safeParse({
                    ...state,
                    ranking: state.ranking.map((row) => ({
                        ...row,
                        correct: true,
                    })),
                }).success,
            ).toBe(false);
        }

        // A result or one's own answer never rides on the question.
        const answer = fixture('state.answer') as State;
        const asked = answer.round as Extract<Round, { phase: 'answer' }>;

        for (const leak of [
            { correct: true },
            { points: 19 },
            { mine: revealed.mine },
        ]) {
            expect(
                RoomState.safeParse({
                    ...answer,
                    round: { ...asked, ask: { ...asked.ask, ...leak } },
                }).success,
            ).toBe(false);
            expect(
                RoomState.safeParse({
                    ...answer,
                    round: {
                        ...asked,
                        ask: {
                            ...asked.ask,
                            items: asked.ask.items.map((item) => ({
                                ...item,
                                ...leak,
                            })),
                        },
                    },
                }).success,
            ).toBe(false);
        }
    });

    it('serves the material and the question each in its own phase', () => {
        const study = fixture('state.study') as State;
        const answer = fixture('state.answer') as State;
        const studied = study.round as Extract<Round, { phase: 'study' }>;
        const asked = answer.round as Extract<Round, { phase: 'answer' }>;
        const countdown = fixture('state.countdown') as State;

        // The material again in the answer phase; the question while studying or before.
        expect(
            RoomState.safeParse({
                ...answer,
                round: { ...asked, study: studied.study },
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...study,
                round: { ...studied, ask: asked.ask },
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...countdown,
                round: { ...countdown.round, study: studied.study },
            }).success,
        ).toBe(false);
        // Nobody has answered before the question.
        expect(
            RoomState.safeParse({
                ...study,
                round: { ...studied, answered: true, answered_count: 1 },
            }).success,
        ).toBe(false);
    });

    it('shows a logic round with its question, the row apart from the options', () => {
        for (const name of ['state.answer.sequence', 'state.answer.odd']) {
            const state = fixture(name) as State;
            const asked = state.round as Extract<Round, { phase: 'answer' }>;

            // Nothing is studied: the question opens with the round.
            expect(asked.study, name).toBeNull();
            expect(asked.answer_from_ms, name).toBe(asked.opens_ms);
            expect(asked.ask.shape, name).toBe('choice');
            expect(asked.ask.pick, name).toBe(1);

            // A question without its shown row, or a shown item that carries more, is refused.
            const { shown: _shown, ...withoutShown } = asked.ask;
            expect(
                RoomState.safeParse({
                    ...state,
                    round: { ...asked, ask: withoutShown },
                }).success,
                name,
            ).toBe(false);
            expect(
                RoomState.safeParse({
                    ...state,
                    round: {
                        ...asked,
                        ask: {
                            ...asked.ask,
                            shown: [{ ...asked.ask.items[0], correct: true }],
                        },
                    },
                }).success,
                name,
            ).toBe(false);
        }

        const sequence = (fixture('state.answer.sequence') as State)
            .round as Extract<Round, { phase: 'answer' }>;
        const odd = (fixture('state.answer.odd') as State).round as Extract<
            Round,
            { phase: 'answer' }
        >;

        expect(sequence.ask.shown.length).toBeGreaterThan(0);
        expect(sequence.ask.items).toHaveLength(4);
        expect(odd.ask.shown).toEqual([]);
    });

    it('says the choice of the next game, played only once it is the game over', () => {
        const over = fixture('state.over') as State;
        const chosen = fixture('state.chosen') as State;

        expect(lobby.v).toBe(ROOM_STATE_VERSION);
        expect(lobby.setup).toEqual({
            kind: 'race',
            mechanic: 'recall_order',
            difficulty: 2,
            rounds: 10,
            played: false,
        });
        expect(over.setup?.played).toBe(true);
        expect(RoomState.safeParse(chosen).success).toBe(true);
        expect(chosen.game?.phase).toBe('over');
        expect(chosen.setup).toEqual({
            kind: 'race',
            mechanic: 'anagram',
            difficulty: 2,
            rounds: 5,
            played: false,
        });

        // A strict object: nothing of a person, no other key, no other version.
        for (const setup of [
            { ...lobby.setup, player_id: lobby.me.player_id },
            { ...lobby.setup, name: 'Rəşad' },
            { ...lobby.setup, difficulty: 5 },
            { ...lobby.setup, mechanic: 'find' },
            { mechanic: 'recall_order', difficulty: 2, rounds: 10 },
            { ...lobby.setup, kind: 'board' },
            { ...lobby.setup, mechanic: 'draughts' },
        ]) {
            expect(RoomState.safeParse({ ...lobby, setup }).success).toBe(
                false,
            );
        }

        expect(RoomState.safeParse({ ...lobby, setup: null }).success).toBe(
            true,
        );
        expect(RoomState.safeParse({ ...lobby, v: 1 }).success).toBe(false);
    });

    it('holds a round only while a game is live', () => {
        const answer = fixture('state.answer') as State;
        const over = fixture('state.over') as State;

        expect(RoomState.safeParse({ ...answer, game: null }).success).toBe(
            false,
        );
        expect(
            RoomState.safeParse({ ...over, round: answer.round }).success,
        ).toBe(false);
        expect(RoomState.safeParse({ ...answer, round: null }).success).toBe(
            false,
        );
    });
});

describe('an answer and its receipt', () => {
    const answer = fixture('answer') as z.infer<typeof RoomAnswer>;

    it('names no player and carries no time of the device', () => {
        for (const extra of [
            { player_id: lobby.me.player_id },
            { user_id: 7 },
            { elapsed_ms: 1200 },
            { sent_ms: 1795534226000 },
            { correct: true },
        ]) {
            expect(RoomAnswer.safeParse({ ...answer, ...extra }).success).toBe(
                false,
            );
        }
    });

    it('says what was done and never whether it was right', () => {
        expect(
            RoomAnswerReceipt.safeParse({
                status: 'accepted',
                revision: 5,
                correct: true,
            }).success,
        ).toBe(false);
        expect(
            RoomAnswerReceipt.safeParse({ status: 'wrong', revision: 5 })
                .success,
        ).toBe(false);
    });
});

describe('taunts', () => {
    const answer = fixture('state.answer') as State;
    const taunted = fixture('state.taunted') as State;
    const screen = fixture('state.screen-taunted') as State;
    const over = fixture('state.over') as State;

    it("carries a live game's taunts and nothing else any", () => {
        expect(taunted.taunts?.received).toHaveLength(1);
        expect(screen.taunts?.shown).toHaveLength(2);
        expect(answer.taunts?.shown).toBeNull();

        for (const state of [lobby, over]) {
            expect(
                RoomState.safeParse({ ...state, taunts: answer.taunts })
                    .success,
            ).toBe(false);
        }

        expect(RoomState.safeParse({ ...answer, taunts: null }).success).toBe(
            false,
        );
    });

    it("never names a received taunt's target, never sends a phrase, a name or a verdict", () => {
        const received = taunted.taunts!.received[0];
        const shown = screen.taunts!.shown![0];

        for (const taunts of [
            {
                ...taunted.taunts,
                received: [{ ...received, to: shown.to }],
            },
            {
                ...taunted.taunts,
                received: [{ ...received, text: 'Bir az tez ol!' }],
            },
            { ...taunted.taunts, received: [{ ...received, name: 'Aygün' }] },
            {
                ...taunted.taunts,
                received: [{ ...received, taunt: 'Bir az tez ol!' }],
            },
            { ...screen.taunts, shown: [{ ...shown, correct: true }] },
            { ...answer.taunts, balance: -1 },
            { ...answer.taunts, points: 20 },
            {
                ...taunted.taunts,
                received: [received, received, received, received],
            },
        ]) {
            expect(RoomState.safeParse({ ...answer, taunts }).success).toBe(
                false,
            );
        }
    });

    it('lists the cost of a close only in its reveal', () => {
        const reveal = fixture('state.reveal') as State;
        const revealed = (reveal.round as Extract<Round, { phase: 'reveal' }>)
            .reveal;
        const asked = answer.round as Extract<Round, { phase: 'answer' }>;

        expect(revealed.spent).toEqual([
            { player_id: '01kaqrx2ab3c4d5e6f7g8h9jkm', count: 1 },
        ]);
        expect(
            RoomState.safeParse({
                ...answer,
                round: { ...asked, spent: revealed.spent },
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...reveal,
                round: {
                    ...reveal.round,
                    reveal: {
                        ...revealed,
                        spent: [{ ...revealed.spent[0], count: 0 }],
                    },
                },
            }).success,
        ).toBe(false);
    });

    it('posts a key of the list and nothing of a person', () => {
        const taunt = fixture('taunt') as z.infer<typeof RoomTaunt>;

        expect(
            RoomTaunt.safeParse({ ...taunt, text: 'Bir az tez ol!' }).success,
        ).toBe(false);
        expect(
            RoomTaunt.safeParse({ ...taunt, from: taunt.target_id }).success,
        ).toBe(false);
        expect(
            RoomTauntReceipt.safeParse({ status: 'refused', revision: 5 })
                .success,
        ).toBe(false);
    });
});

describe('the live voice (C3)', () => {
    const voice = fixture('state.voice') as State;
    const off = fixture('state.voice.off') as State;
    const quiet = (state: State): State => ({
        ...state,
        players: state.players.map((player) => ({ ...player, voice: null })),
    });

    it("reads every state at v 14, with the voice and each player's standing", () => {
        expect(ROOM_STATE_VERSION).toBe(14);

        for (const [path, value] of payloads) {
            if (!path.includes('/state.')) {
                continue;
            }

            const state = value as State;

            expect(state.v, path).toBe(14);
            // v 12 (ADR 025 as amended 2026-12-04): a race that is over has its own ranking, nothing else one.
            expect(state.final !== null, path).toBe(
                state.game?.kind === 'race' && state.game.phase === 'over',
            );
            expect('voice' in state, path).toBe(true);
            expect('domino' in state, path).toBe(true);
            expect(
                state.players.every((player) => 'voice' in player),
                path,
            ).toBe(true);
        }

        expect(voice.voice).toEqual({ on: true, agreed: true });
        expect(voice.players.map((player) => player.voice)).toEqual([
            'open',
            'open',
            'muted',
            null,
            'waiting',
        ]);
        expect(off.voice).toEqual({ on: false, agreed: false });
        expect(off.players.every((player) => player.voice === null)).toBe(true);
    });

    it('refuses a key of voice in a closed room', () => {
        const closed = {
            ...quiet(voice),
            room: { ...voice.room, status: 'closed' as const, code: null },
            setup: null,
        };

        expect(RoomState.safeParse(closed).success).toBe(false);
        expect(RoomState.safeParse({ ...closed, voice: null }).success).toBe(
            true,
        );
    });

    it('gives a standing exactly while the voice is on, to the host and the present players', () => {
        expect(
            RoomState.safeParse({
                ...voice,
                voice: { on: false, agreed: true },
            }).success,
        ).toBe(false);
        expect(RoomState.safeParse({ ...voice, voice: null }).success).toBe(
            false,
        );
        expect(RoomState.safeParse(quiet(voice)).success).toBe(false);
        expect(
            RoomState.safeParse({
                ...voice,
                players: voice.players.map((player, index) =>
                    index === 3 ? { ...player, voice: 'open' } : player,
                ),
            }).success,
        ).toBe(false);
    });

    it('says nothing of who is in the voice, whose microphone is open or who speaks', () => {
        expect(
            RoomState.safeParse({
                ...voice,
                voice: { ...voice.voice, speaking: [voice.players[0].id] },
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...voice,
                players: voice.players.map((player) => ({
                    ...player,
                    microphone: true,
                })),
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...voice,
                players: voice.players.map((player) =>
                    player.voice === 'open'
                        ? { ...player, voice: 'speaking' }
                        : player,
                ),
            }).success,
        ).toBe(false);
        expect(RoomState.safeParse({ ...voice, v: 4 }).success).toBe(false);
    });
});

describe('a board game (D3)', () => {
    type Match = NonNullable<State['match']>;
    const play = fixture('state.match.play') as State;
    const watch = fixture('state.match.watch') as State;
    const offer = fixture('state.match.offer') as State;
    const over = fixture('state.match.over') as State;
    const countdown = fixture('state.match.countdown') as State;
    const matchOf = (state: State): Match => state.match as Match;
    const withMatch = (state: State, match: Record<string, unknown>) => ({
        ...state,
        match: { ...matchOf(state), ...match },
    });

    it('carries the match of a board game, live or over, and of nothing else', () => {
        for (const [path, value] of payloads) {
            if (!path.includes('/state.')) {
                continue;
            }

            const state = value as State;
            const board = state.game?.kind === 'board';

            expect(state.match !== null, path).toBe(board);
            expect(state.round === null || !board, path).toBe(true);

            if (board) {
                expect(matchOf(state).phase === 'over', path).toBe(
                    state.game?.phase === 'over',
                );
            }
        }

        expect(RoomState.safeParse({ ...play, match: null }).success).toBe(
            false,
        );
        expect(
            RoomState.safeParse({
                ...(fixture('state.answer') as State),
                match: play.match,
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...over,
                game: { ...over.game, phase: 'live' },
                taunts: play.taunts,
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...play,
                game: { ...play.game, kind: 'race' },
            }).success,
        ).toBe(false);
    });

    it('offers the legal paths to the seat to move alone, the same board to everyone', () => {
        expect(matchOf(play).legal).toEqual({
            capture: true,
            paths: [['d4', 'f6']],
        });
        expect(matchOf(watch).legal).toBeNull();
        expect({ ...matchOf(watch), legal: null }).toEqual({
            ...matchOf(play),
            legal: null,
        });
        expect([matchOf(offer).offer, matchOf(offer).can_offer]).toEqual([
            'black',
            false,
        ]);
        expect(matchOf(countdown).phase).toBe('countdown');
        expect(matchOf(over).result?.ending).toBe('resigned');
    });

    it('refuses a key of a match in a phase that has none, and a square that is not one', () => {
        for (const [state, match] of [
            [play, { result: matchOf(over).result }],
            [over, { legal: matchOf(play).legal }],
            [over, { turn: 'white' }],
            [countdown, { offer: 'black' }],
            [countdown, { can_offer: true }],
            [countdown, { moves: ['c3-d4'] }],
            [play, { legal: { capture: false, paths: [] } }],
            [play, { legal: { capture: false, paths: [['d4', 'd5']] } }],
            [
                play,
                { position: [{ square: 'a2', color: 'white', king: false }] },
            ],
            [play, { moves: ['c3d4'] }],
            [play, { sides: [matchOf(play).sides[0]] }],
            [play, { player_id: play.me.player_id }],
        ] as const) {
            expect(
                RoomState.safeParse(withMatch(state, match)).success,
                JSON.stringify(match),
            ).toBe(false);
        }
    });

    it('ends a match by each ending, its places by the outcome', () => {
        const result = matchOf(over).result;

        if (result === null) {
            throw new Error('The match is over.');
        }

        const ended = (
            outcome: string,
            ending: string,
            places: [number | null, number | null],
        ) =>
            withMatch(over, {
                result: {
                    ...result,
                    outcome,
                    ending,
                    spent: [],
                    standing: result.standing.map((row, index) => ({
                        ...row,
                        place: places[index],
                    })),
                },
            });

        for (const [ending, outcome, places] of [
            ['no_moves', 'white', [1, 2]],
            ['resigned', 'black', [1, 2]],
            ['left', 'white', [1, 2]],
            ['time', 'black', [1, 2]],
            ['agreed', 'draw', [1, 1]],
            ['repetition', 'draw', [1, 1]],
            ['three_kings', 'draw', [1, 1]],
            ['main_road', 'draw', [1, 1]],
            ['balance', 'draw', [1, 1]],
            ['kings_only', 'draw', [1, 1]],
            ['stopped', 'none', [null, null]],
        ] as const) {
            const wrong: [number | null, number | null] =
                places[0] === 1 && places[1] === 2 ? [2, 1] : [1, 2];

            expect(
                RoomState.safeParse(ended(outcome, ending, [...places]))
                    .success,
                ending,
            ).toBe(true);
            expect(
                RoomState.safeParse(ended(outcome, ending, wrong)).success,
                ending,
            ).toBe(false);
            expect(
                RoomState.safeParse(
                    ended(outcome === 'draw' ? 'white' : 'draw', ending, [
                        ...places,
                    ]),
                ).success,
                ending,
            ).toBe(false);
        }
    });

    it('posts an act of a seat in its game and nothing of a person, never a leave', () => {
        const act = fixture('act') as z.infer<typeof RoomAct>;
        const named = { event_id: act.event_id, game_id: act.game_id };

        expect(RoomAct.safeParse(act).success).toBe(true);
        expect(act.game_id).toBe(play.game?.id);
        expect(RoomAct.safeParse({ ...named, kind: 'resign' }).success).toBe(
            true,
        );
        expect(
            RoomAct.safeParse({ ...named, kind: 'offer', ply: 3 }).success,
        ).toBe(true);

        for (const wrong of [
            { ...act, player_id: play.me.player_id },
            { ...act, path: ['d4'] },
            { ...act, path: ['d4', 'e4'] },
            { event_id: act.event_id, kind: 'resign' },
            { ...named, kind: 'leave', ply: 2 },
            { ...named, kind: 'resign', ply: 2 },
            { ...named, kind: 'offer' },
            { ...named, kind: 'decline', ply: 2, path: ['d4', 'f6'] },
            { ...act, acted_ms: 1 },
        ]) {
            expect(
                RoomAct.safeParse(wrong).success,
                JSON.stringify(wrong),
            ).toBe(false);
        }

        expect(
            RoomActReceipt.safeParse({ status: 'answered', revision: 1 })
                .success,
        ).toBe(false);
    });
});

describe("the computer's seat (K3, ADR 036)", () => {
    type Match = NonNullable<State['match']>;
    const computer = fixture('state.match.computer') as State;
    const chosen = fixture('state.match.computer.chosen') as State;
    const twoChosen = fixture('state.match.chosen') as State;
    const play = fixture('state.match.play') as State;
    const over = fixture('state.match.over') as State;
    const resad = '01kaqrx2ab3c4d5e6f7g8h9jkm';

    it("says the computer's level in a board game's choice and game, and nothing of it in a race's", () => {
        expect(chosen.setup).toMatchObject({
            kind: 'board',
            white: resad,
            black: null,
            computer: 2,
        });
        expect(computer.game).toMatchObject({ kind: 'board', computer: 2 });
        expect(twoChosen.setup).toMatchObject({ computer: null });
        expect(play.game).toMatchObject({ computer: null });

        // Every level it has, and no other.
        for (const level of [1, 2, 3, null]) {
            expect(
                RoomState.safeParse({
                    ...chosen,
                    setup: { ...chosen.setup, computer: level },
                }).success,
                String(level),
            ).toBe(true);
        }

        for (const level of [0, 4, '2', true]) {
            expect(
                RoomState.safeParse({
                    ...chosen,
                    setup: { ...chosen.setup, computer: level },
                }).success,
                String(level),
            ).toBe(false);
            expect(
                RoomState.safeParse({
                    ...computer,
                    game: { ...computer.game, computer: level },
                }).success,
                String(level),
            ).toBe(false);
        }

        // A board game always says it; a race never does.
        const { computer: _setup, ...setupWithout } = chosen.setup as Extract<
            NonNullable<State['setup']>,
            { kind: 'board' }
        >;
        const { computer: _game, ...gameWithout } = computer.game as Extract<
            NonNullable<State['game']>,
            { kind: 'board' }
        >;

        expect(
            RoomState.safeParse({ ...chosen, setup: setupWithout }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({ ...computer, game: gameWithout }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...lobby,
                setup: { ...lobby.setup, computer: null },
            }).success,
        ).toBe(false);

        const race = fixture('state.answer') as State;

        expect(
            RoomState.safeParse({
                ...race,
                game: { ...race.game, computer: 2 },
            }).success,
        ).toBe(false);
    });

    it('gives the seat nobody holds no player, in the sides and in the standing', () => {
        const match = computer.match as Match;

        expect(match.sides.map((side) => side.player_id)).toEqual([
            resad,
            null,
        ]);
        expect(RoomState.safeParse(computer).success).toBe(true);

        // Over: the computer's row of the standing has no player either.
        const result = (over.match as Match).result;

        if (result === null) {
            throw new Error('The match is over.');
        }

        const lost = {
            ...over,
            game: { ...over.game, computer: 3 },
            match: {
                ...over.match,
                sides: (over.match as Match).sides.map((side, index) =>
                    index === 0 ? { ...side, player_id: null } : side,
                ),
                result: {
                    ...result,
                    spent: [],
                    standing: [
                        { player_id: null, points: 0, place: 1 },
                        { ...result.standing[1], place: 2 },
                    ],
                },
            },
        };

        expect(RoomState.safeParse(lost).error).toBeUndefined();

        // A seat is a row's id or nobody: never a name, a word or a number.
        for (const seat of ['computer', 'Kompüter', 0, undefined]) {
            expect(
                RoomState.safeParse({
                    ...computer,
                    match: {
                        ...match,
                        sides: [
                            match.sides[0],
                            { ...match.sides[1], player_id: seat },
                        ],
                    },
                }).success,
                String(seat),
            ).toBe(false);
        }
    });

    it('lists the computer among no players and in no ranking, and opens no throw in its match', () => {
        expect(computer.players.map((player) => player.id)).toEqual([resad]);
        expect(computer.ranking.map((row) => row.player_id)).toEqual([resad]);
        expect(computer.taunts).toMatchObject({ open: false, balance: 0 });

        expect(
            RoomState.safeParse({
                ...computer,
                ranking: [
                    ...computer.ranking,
                    { player_id: null, points: 0, place: null },
                ],
            }).success,
        ).toBe(false);
        expect(
            RoomState.safeParse({
                ...computer,
                players: [
                    ...computer.players,
                    { ...computer.players[0], id: null, name: 'Kompüter' },
                ],
            }).success,
        ).toBe(false);
    });
});

describe('a domino game (Y5, ADR 038)', () => {
    // «101»'s shape: «Telefon 365»'s has a describe of its own (ADR 039 decision 18).
    type Domino = RoomDomino;
    type DominoSetup = Extract<NonNullable<State['setup']>, { kind: 'domino' }>;
    type Act = z.infer<typeof RoomAct>;
    const resad = '01kaqrx2ab3c4d5e6f7g8h9jkm';
    const views = [
        'chosen',
        'countdown',
        'play',
        'opener',
        'drew',
        'watch',
        'screen',
        'away',
        'over',
        'stopped',
        'sheet.finished',
        'sheet.blocked',
        'sheet.tied',
        'sheet.void',
    ];
    // Read inside each test, so a missing fixture fails that test alone.
    const state = (name: string): State =>
        fixture(`state.domino.${name}`) as State;
    const dominoOf = (source: State): Domino => source.domino as Domino;
    const withDomino = (source: State, domino: Record<string, unknown>) => ({
        ...source,
        domino: { ...dominoOf(source), ...domino },
    });
    const parses = (value: unknown): boolean =>
        RoomState.safeParse(value).success;

    it('has a fixture for every phase and view of a domino game, and for each of its acts', () => {
        for (const name of [
            ...views.map((view) => `state.domino.${view}`),
            'act.play',
            'act.yield',
            'act.back',
            'act.next',
        ]) {
            expect(fixture(name), name).toBeDefined();
        }
    });

    it('carries the domino of a domino game, live or over, and of nothing else', () => {
        for (const [path, value] of payloads) {
            if (!path.includes('/state.')) {
                continue;
            }

            const source = value as State;
            const domino = source.game?.kind === 'domino';

            expect(source.domino !== null, path).toBe(domino);

            if (domino) {
                expect(dominoOf(source).phase === 'over', path).toBe(
                    source.game?.phase === 'over',
                );
                expect([source.round, source.match], path).toEqual([
                    null,
                    null,
                ]);
            }
        }

        const play = state('play');
        const over = state('over');

        expect(play.taunts).not.toBeNull();
        expect(parses({ ...play, domino: null })).toBe(false);
        expect(
            parses({
                ...(fixture('state.match.play') as State),
                domino: play.domino,
            }),
        ).toBe(false);
        expect(
            parses({
                ...(fixture('state.answer') as State),
                domino: play.domino,
            }),
        ).toBe(false);
        expect(parses({ ...lobby, domino: play.domino })).toBe(false);
        expect(
            parses({
                ...over,
                game: { ...over.game, phase: 'live' },
                taunts: play.taunts,
            }),
        ).toBe(false);
        expect(
            parses({
                ...play,
                game: { ...play.game, phase: 'over' },
                taunts: null,
            }),
        ).toBe(false);
        expect(parses({ ...play, game: { ...play.game, kind: 'board' } })).toBe(
            false,
        );
    });

    it("says a domino game's turn, table and seats in its choice and its game, the computer's seat null", () => {
        const chosen = state('chosen');
        const play = state('play');
        const setup = chosen.setup as DominoSetup;
        const game = play.game as RoomDominoGame;

        // A table of pairs with one computer.
        expect(setup).toMatchObject({
            kind: 'domino',
            mechanic: 'domino_101',
            table: 'pairs',
        });
        expect(setup.seats).toHaveLength(4);
        expect(setup.seats.filter((seat) => seat === null)).toHaveLength(1);
        expect(setup.computer).not.toBeNull();
        expect(Object.keys(setup)).toEqual([
            'kind',
            'mechanic',
            'difficulty',
            'turn_ms',
            'table',
            'seats',
            'computer',
            'played',
        ]);
        expect(Object.keys(game)).toEqual([
            'kind',
            'id',
            'mechanic',
            'difficulty',
            'turn_ms',
            'deal_ms',
            'table',
            'target',
            'computer',
            'phase',
        ]);

        const player = setup.seats.find((seat) => seat !== null) ?? resad;

        for (const wrong of [
            { ...setup, seats: setup.seats.slice(1) },
            { ...setup, table: 'three' },
            { ...setup, computer: null },
            { ...setup, seats: setup.seats.map((seat) => seat ?? player) },
            { ...setup, seats: setup.seats.map((seat) => seat ?? 'Kompüter') },
            { ...setup, white: player },
            { ...setup, rounds: 10 },
            { ...setup, mechanic: 'draughts' },
            { ...setup, kind: 'board' },
        ]) {
            expect(
                parses({ ...chosen, setup: wrong }),
                JSON.stringify(wrong),
            ).toBe(false);
        }

        const { target: _target, ...withoutTarget } = game;

        for (const wrong of [
            withoutTarget,
            { ...game, rounds: 10 },
            { ...game, clock: { base_ms: 300000, increment_ms: 3000 } },
            { ...game, table: 'five' },
            { ...game, computer: 4 },
            { ...game, mechanic: 'recall_order' },
            { ...game, seed: '0123456789abcdef' },
        ]) {
            expect(
                parses({ ...play, game: wrong }),
                JSON.stringify(wrong),
            ).toBe(false);
        }
    });

    it("gives a seat's own tiles to its player alone, never to a watcher or the screen", () => {
        expect(dominoOf(state('watch')).mine).toBeNull();
        expect(dominoOf(state('screen')).mine).toBeNull();

        for (const view of ['play', 'opener', 'drew']) {
            const domino = dominoOf(state(view));

            expect(domino.phase, view).toBe('play');
            expect(domino.mine?.seat, view).toBe(domino.turn);
        }

        // A tile is named only where it is public — the line, the latest
        // play, every seat's tiles left once a hand is over — or the
        // viewer's own; never in a count.
        for (const view of views) {
            const source = state(view);

            if (source.domino === null) {
                continue;
            }

            const domino = dominoOf(source);
            const open = new Set([
                ...domino.line.map((placed) => placed.tile),
                ...(domino.last?.tile ? [domino.last.tile] : []),
                ...(domino.sheet?.left.flatMap((seat) => seat.tiles) ?? []),
                ...(domino.mine?.tiles ?? []),
            ]);
            const named = [
                ...JSON.stringify(source).matchAll(/"([0-6]-[0-6])"/g),
            ].map((match) => match[1]);

            expect(
                named.filter((name) => !open.has(name)),
                view,
            ).toEqual([]);
        }
    });

    it('offers plays to the seat to move in its own turn, a give to the seat that may open, and says what it drew', () => {
        const play = dominoOf(state('play'));
        const opener = dominoOf(state('opener'));
        const drew = dominoOf(state('drew'));

        // One tile fitting both ends.
        expect(play.mine?.legal?.some((one) => one.ends.length === 2)).toBe(
            true,
        );
        expect(opener.mine?.may_yield).toBe(true);
        expect(drew.mine?.drawn).toHaveLength(4);
        expect(drew.mine?.legal).not.toBeNull();
        expect(
            dominoOf(state('away')).seats.some(
                (seat) => seat.standing === 'away',
            ),
        ).toBe(true);
    });

    it('ends a hand four ways, each with its sheet and who opens the next', () => {
        for (const ending of ['finished', 'blocked', 'tied', 'void'] as const) {
            const domino = dominoOf(state(`sheet.${ending}`));

            expect(domino.phase, ending).toBe('sheet');
            expect(domino.sheet?.ending, ending).toBe(ending);
            expect(domino.sheet?.next, ending).not.toBeNull();
            expect(domino.sheet?.until_ms, ending).not.toBeNull();
            expect(domino.sheet?.winner === null, ending).toBe(
                ending === 'tied' || ending === 'void',
            );
        }

        const tied = dominoOf(state('sheet.tied')).sheet;
        const voided = dominoOf(state('sheet.void')).sheet;

        expect(tied?.lines.map((line) => line.line)).toEqual(['bank_added']);
        expect([voided?.gain, voided?.lines]).toEqual([0, []]);
    });

    it('ends a game at its target, dry or not, or stopped without a result', () => {
        const over = dominoOf(state('over'));
        const stopped = dominoOf(state('stopped'));

        // A dry win, a taunt counted; the last hand's sheet without a next.
        expect(over.result).toMatchObject({ ending: 'target', dry: true });
        expect(over.result?.spent.length).toBeGreaterThan(0);
        expect(over.sheet).toMatchObject({ next: null, until_ms: null });
        expect(stopped.result).toMatchObject({
            ending: 'stopped',
            winner: null,
            dry: false,
        });
        expect(
            stopped.result?.standing.every(
                (row) => row.place === null && row.points === 0,
            ),
        ).toBe(true);

        const result = over.result!;
        const source = state('over');

        for (const wrong of [
            { ...result, winner: null },
            { ...result, ending: 'stopped' },
            { ...result, ending: 'stopped', winner: null, dry: false },
            {
                ...result,
                standing: result.standing.map((row) => ({
                    ...row,
                    player_id: null,
                })),
            },
            { ...result, ending: 'draw' },
        ]) {
            expect(
                parses(withDomino(source, { result: wrong })),
                JSON.stringify(wrong),
            ).toBe(false);
        }
    });

    it('refuses a key of a domino game in a phase that has none, a tile named the wrong way and a count that names tiles', () => {
        const play = state('play');
        const finished = state('sheet.finished');
        const countdown = state('countdown');
        const over = state('over');
        const playing = dominoOf(play);
        const mine = playing.mine!;
        const sheet = dominoOf(finished).sheet!;
        const result = dominoOf(over).result!;
        const idle = { ...mine, legal: null, may_yield: false };

        for (const [source, domino] of [
            // Every seat's tiles left while a hand is played; a result before the end.
            [play, { sheet }],
            [play, { result }],
            [play, { turn: null }],
            [play, { flag_ms: null }],
            [play, { hand: null }],
            // Between hands: no result, a sheet that names the next opening, nobody to move.
            [finished, { result }],
            [finished, { sheet: null }],
            [finished, { sheet: { ...sheet, next: null, until_ms: null } }],
            [finished, { turn: playing.turn }],
            // Plays and a give only in the phase play.
            [finished, { mine }],
            [finished, { mine: { ...idle, may_yield: true } }],
            [countdown, { mine }],
            [over, { mine }],
            [countdown, { hand: playing.hand }],
            [countdown, { line: playing.line }],
            [countdown, { sheet }],
            // Over: its result, and a sheet with no hand to follow.
            [over, { result: null }],
            [over, { sheet }],
            [over, { turn: playing.turn }],
            // Plays offered to a seat that is not to move, an empty list, a tile not held.
            [
                play,
                {
                    mine: {
                        ...mine,
                        seat: (mine.seat + 1) % playing.seats.length,
                    },
                },
            ],
            [play, { mine: { ...mine, legal: [] } }],
            [play, { mine: { ...mine, tiles: [] } }],
            // A tile is its two numbers, the larger first.
            [play, { mine: { ...mine, tiles: [...mine.tiles, '5-6'] } }],
            [play, { mine: { ...mine, tiles: [...mine.tiles, '7-1'] } }],
            [play, { mine: { ...mine, tiles: [...mine.tiles, 27] } }],
            // A seat's tiles and the boneyard are counts; the seats in the order of the turns.
            [
                play,
                {
                    seats: playing.seats.map((seat) => ({
                        ...seat,
                        tiles: mine.tiles,
                    })),
                },
            ],
            [play, { boneyard: { ...playing.boneyard, tiles: ['6-6'] } }],
            [play, { seats: [...playing.seats].reverse() }],
            [
                play,
                {
                    seats: playing.seats.map((seat) => ({
                        ...seat,
                        standing: 'computer',
                    })),
                },
            ],
            [play, { seed: '0123456789abcdef' }],
            [play, { player_id: play.me.player_id }],
        ] as const) {
            expect(
                parses(withDomino(source, domino)),
                `${dominoOf(source).phase} with ${JSON.stringify(domino)}`,
            ).toBe(false);
        }

        // The same parts in their own phases are taken.
        expect(parses(withDomino(finished, { mine: idle }))).toBe(true);
        expect(parses(withDomino(countdown, { mine: idle }))).toBe(true);
        expect(
            parses(
                withDomino(over, {
                    sheet: {
                        ...sheet,
                        next: null,
                        until_ms: null,
                        go_on: null,
                    },
                }),
            ),
        ).toBe(true);
    });

    it('posts a play by its tile and end, a give at its ply and a return at none, and nothing of a person', () => {
        const play = fixture('act.play') as Act;
        const given = fixture('act.yield') as Act;
        const back = fixture('act.back') as Act;
        const named = { event_id: play.event_id, game_id: play.game_id };

        expect([play.kind, given.kind, back.kind]).toEqual([
            'play',
            'yield',
            'back',
        ]);
        expect(Object.keys(given)).toEqual([
            'event_id',
            'game_id',
            'kind',
            'ply',
        ]);
        expect(Object.keys(back)).toEqual(['event_id', 'game_id', 'kind']);
        // «Növbəti əl» names the ply the game stands at (ADR 038 decision 148).
        expect(Object.keys(fixture('act.next') as Act)).toEqual([
            'event_id',
            'game_id',
            'kind',
            'ply',
        ]);

        for (const right of [
            { ...named, kind: 'play', ply: 0, path: ['6-6'] },
            { ...named, kind: 'play', ply: 4, path: ['6-5', 'left'] },
            { ...named, kind: 'play', ply: 4, path: ['3-0', 'right'] },
        ]) {
            expect(
                RoomAct.safeParse(right).success,
                JSON.stringify(right),
            ).toBe(true);
        }

        for (const wrong of [
            { ...named, kind: 'play', ply: 4, path: ['6-5', 'left', 'right'] },
            { ...named, kind: 'play', ply: 4, path: [] },
            { ...named, kind: 'play', ply: 4, path: ['5-6', 'left'] },
            { ...named, kind: 'play', ply: 4, path: ['7-1'] },
            { ...named, kind: 'play', ply: 4, path: ['left', '6-5'] },
            { ...named, kind: 'play', ply: 4, path: ['6-5', 'middle'] },
            { ...named, kind: 'play', ply: 4, path: [27] },
            { ...named, kind: 'play', path: ['6-5', 'left'] },
            { ...named, kind: 'yield', ply: 4, path: ['6-5'] },
            { ...named, kind: 'yield' },
            { ...named, kind: 'back', ply: 4 },
            { ...named, kind: 'back', path: ['6-5'] },
            { ...named, kind: 'move', ply: 4, path: ['6-5', 'left'] },
            { ...named, kind: 'pass', ply: 4 },
            { ...named, kind: 'draw', ply: 4 },
            { ...named, kind: 'next' },
            { ...named, kind: 'next', ply: 4, path: [1] },
            { ...play, player_id: resad },
            { ...play, seat: 0 },
        ]) {
            expect(
                RoomAct.safeParse(wrong).success,
                JSON.stringify(wrong),
            ).toBe(false);
        }
    });
});

describe('room.changed', () => {
    it('carries the revision and nothing else', () => {
        expect(RoomChangedEvent.safeParse({ v: 1, revision: 4 }).success).toBe(
            true,
        );
        expect(
            RoomChangedEvent.safeParse({ v: 1, revision: 4, name: 'Aygün' })
                .success,
        ).toBe(false);
    });
});

describe("a player's «Hazıram» (ADR 035)", () => {
    it("is every player's, a boolean the server derived, and never missing", () => {
        const lobby = fixture('state.lobby') as z.infer<typeof RoomState>;
        const viewer = lobby.players.find(
            (player) => player.id === lobby.me.player_id,
        );

        expect(viewer?.ready).toBe(true);
        expect(
            lobby.players
                .filter((player) => player.ready)
                .map((player) => player.id),
        ).toEqual([lobby.me.player_id]);

        const players = lobby.players.map((player) => {
            const { ready, ...rest } = player;

            return ready ? rest : player;
        });

        expect(RoomState.safeParse({ ...lobby, players }).success).toBe(false);
        expect(
            RoomState.safeParse({
                ...lobby,
                players: lobby.players.map((player) => ({
                    ...player,
                    ready: 'yes',
                })),
            }).success,
        ).toBe(false);
    });
});

describe("an anagram's clue and orders (ADR 037)", () => {
    const answer = fixture('state.answer.anagram') as State;
    const ask = (answer.round as Round).ask as NonNullable<Round['ask']>;
    const reading = (order: string[]): string =>
        order
            .map((id) => ask.items.find((item) => item.id === id)?.text)
            .join('');
    const asked = (state: State): NonNullable<Round['ask']>[] =>
        state.round?.ask ? [state.round.ask] : [];

    it('carries a clue and orders in every question, null and empty but in an anagram', () => {
        for (const [path, value] of payloads) {
            for (const question of path.includes('/state.')
                ? asked(value as State)
                : []) {
                expect(Object.keys(question), path).toEqual([
                    'shape',
                    'pick',
                    'layout',
                    'grid',
                    'shown',
                    'items',
                    'clue',
                    'orders',
                ]);

                if (!path.includes('.anagram.')) {
                    expect(question.clue, path).toBeNull();
                    expect(question.orders, path).toEqual([]);
                }
            }
        }

        expect(ask.clue).toBe('Meyvə, Quba bağlarının məşhuru');
        expect(ask.orders[0]).toEqual(ask.items.map((item) => item.id));
        expect(ask.orders.map(reading)).toEqual([
            'MALA',
            'LAMA',
            'AMLA',
            'LMAA',
        ]);
    });

    it('refuses orders that are not the tiles laid out anew', () => {
        const refused = (orders: string[][]): boolean =>
            !RoomState.safeParse({
                ...answer,
                // Without a buyer's letters, which only a round with orders sells.
                round: {
                    ...answer.round,
                    ask: { ...ask, orders },
                    letters: null,
                },
            }).success;
        const [first, second] = ask.orders;

        // The first is the items' own; each holds every tile once; no two read alike; at most six.
        expect(refused([second, first])).toBe(true);
        expect(refused([first, second.slice(1)])).toBe(true);
        expect(refused([first, [first[0], first[0], first[2], first[3]]])).toBe(
            true,
        );
        expect(refused([first, [first[0], first[3], first[2], first[1]]])).toBe(
            true,
        );
        expect(refused(Array.from({ length: 7 }, () => first))).toBe(true);
        expect(refused([first])).toBe(false);
        expect(refused([])).toBe(false);
    });

    it('refuses an empty clue and names no word', () => {
        expect(
            RoomState.safeParse({
                ...answer,
                round: { ...answer.round, ask: { ...ask, clue: '' } },
            }).success,
        ).toBe(false);
        expect(JSON.stringify(answer)).not.toMatch(/"(word|accept|solution)":/);
    });
});

describe("an anagram's bought letters (ADR 037)", () => {
    const answer = fixture('state.answer.anagram') as State;
    const bought = fixture('state.answer.anagram.bought') as State;
    const reveal = fixture('state.reveal.anagram') as State;
    const asked = bought.round as Extract<Round, { phase: 'answer' }>;
    const letters = asked.letters as NonNullable<typeof asked.letters>;
    const says = (id: string): string | null | undefined =>
        asked.ask.items.find((item) => item.id === id)?.text;
    const parses = (state: State, round: object): boolean =>
        RoomState.safeParse({ ...state, round: { ...state.round, ...round } })
            .success;

    it("says the viewer's own letters while the round takes answers, and how many in the reveal", () => {
        // Nothing bought: the first letter leaves half, and the question's orders serve.
        expect((answer.round as Round & { letters: unknown }).letters).toEqual({
            bought: [],
            orders: [],
            price: 'half',
        });

        // One bought: «alma»'s A, the tiles left in the buyer's own orders, none reading the rest of a word.
        expect(letters.bought.map(says)).toEqual(['A']);
        expect(letters.price).toBe('rest');
        expect(letters.orders.map((order) => order.map(says).join(''))).toEqual(
            ['ALM', 'MLA'],
        );
        expect(
            letters.orders.map((order) => order.map(says).join('')),
        ).not.toContain('LMA');

        const revealed = reveal.round as Extract<Round, { phase: 'reveal' }>;

        expect(revealed.reveal.mine?.letters).toBe(1);
        expect(revealed.reveal.mine?.points).toBe(9);
        expect(revealed.letters).toBeNull();

        // Every other round says none.
        for (const [path, value] of payloads) {
            const round = path.includes('/state.')
                ? (value as State).round
                : null;

            if (round !== null && !path.includes('.anagram.')) {
                expect(round.letters, path).toBeNull();
            }
        }
    });

    it('refuses letters out of their phase, of another question or priced on the page', () => {
        const [first] = letters.orders;

        // Not in the reveal, not without orders, not for a viewer who does not play.
        expect(
            parses(reveal, {
                letters: { bought: [], orders: [], price: 'half' },
            }),
        ).toBe(false);
        expect(parses(bought, { ask: { ...asked.ask, orders: [] } })).toBe(
            false,
        );
        expect(
            RoomState.safeParse({
                ...bought,
                me: { ...bought.me, player_id: null },
            }).success,
        ).toBe(false);

        // A tile of no question, a bought tile back in the tray, a tile lost, an order before a purchase.
        expect(
            parses(bought, { letters: { ...letters, bought: ['zzzzzzzz'] } }),
        ).toBe(false);
        expect(
            parses(bought, {
                letters: {
                    ...letters,
                    orders: [[...first, letters.bought[0]]],
                },
            }),
        ).toBe(false);
        expect(
            parses(bought, {
                letters: { ...letters, orders: [first.slice(1)] },
            }),
        ).toBe(false);
        expect(
            parses(bought, {
                letters: { bought: [], orders: [first], price: 'half' },
            }),
        ).toBe(false);

        // A price is a word, and none once every letter is bought.
        expect(parses(bought, { letters: { ...letters, price: 6 } })).toBe(
            false,
        );
        expect(
            parses(bought, {
                letters: {
                    bought: asked.ask.items.map((item) => item.id),
                    orders: [],
                    price: 'none',
                },
            }),
        ).toBe(false);
        expect(
            parses(bought, {
                letters: {
                    bought: asked.ask.items.map((item) => item.id),
                    orders: [],
                    price: null,
                },
            }),
        ).toBe(true);
    });

    it('takes a purchase by its place and answers with its status alone', () => {
        const letter = fixture('letter') as RoomLetter;

        expect(Object.keys(letter)).toEqual([
            'event_id',
            'round_id',
            'position',
        ]);
        expect(RoomLetter.safeParse({ ...letter, position: -1 }).success).toBe(
            false,
        );
        expect(RoomLetter.safeParse({ ...letter, letter: 'A' }).success).toBe(
            false,
        );
        expect(RoomLetterReceipt.safeParse({ status: 'bought' }).success).toBe(
            true,
        );
        expect(
            RoomLetterReceipt.safeParse({ status: 'accepted', revision: 4 })
                .success,
        ).toBe(false);
    });
});

describe('a game of «Telefon 365» (Y10, ADR 039 decisions 18, 45, 46)', () => {
    const names = [
        'chosen',
        'countdown',
        'play',
        'doubles',
        'watch',
        'screen',
        'barred',
        'sheet.finished',
        'sheet.capped',
        'sheet.tied',
        'over',
        'double',
        'knockout',
        'stopped',
    ];
    // Read inside each test, so a missing fixture fails that test alone.
    const state = (name: string): State =>
        fixture(`state.domino365.${name}`) as State;
    const telefon = (source: State): RoomDomino365 =>
        source.domino as RoomDomino365;
    const parses = (value: unknown): boolean =>
        RoomState.safeParse(value).success;
    const withDomino = (source: State, domino: Record<string, unknown>) => ({
        ...source,
        domino: { ...(source.domino as object), ...domino },
    });

    it('parses every fixture, each in its own shape tied to `game.mechanic`', () => {
        for (const name of names) {
            const source = state(name);

            expect(parses(source), name).toBe(true);
            expect(source.setup?.mechanic, name).toBe('domino_365');

            if (source.domino !== null) {
                expect(source.game?.mechanic, name).toBe('domino_365');
                expect(Object.keys(telefon(source)), name).toEqual([
                    'phase',
                    'starts_ms',
                    'seats',
                    'sides',
                    'bank',
                    'hand',
                    'ply',
                    'turn',
                    'since_ms',
                    'flag_ms',
                    'line',
                    'first',
                    'phone',
                    'arms',
                    'ends',
                    'sum',
                    'scored',
                    'boneyard',
                    'pile',
                    'last',
                    'mine',
                    'sheet',
                    'result',
                ]);
            }
        }
    });

    it('keeps «101»’s shape as v 10 had it with v 13’s pile, and a key of either shape fails in the other', () => {
        const hundred = fixture('state.domino.play') as State;
        const play = state('play');

        expect(Object.keys(hundred.domino ?? {})).toEqual([
            'phase',
            'starts_ms',
            'seats',
            'sides',
            'bank',
            'hand',
            'ply',
            'turn',
            'since_ms',
            'flag_ms',
            'line',
            'first',
            'ends',
            'boneyard',
            'pile',
            'last',
            'mine',
            'sheet',
            'result',
        ]);
        expect(parses(withDomino(hundred, { phone: null }))).toBe(false);
        expect(parses(withDomino(hundred, { sum: 0 }))).toBe(false);
        expect(parses(withDomino(play, { open: true }))).toBe(false);
        expect(
            parses({
                ...play,
                domino: Object.fromEntries(
                    Object.entries(telefon(play)).filter(
                        ([key]) => key !== 'scored',
                    ),
                ),
            }),
        ).toBe(false);
        // The mechanic says which shape.
        expect(
            parses({
                ...hundred,
                game: { ...hundred.game, mechanic: 'domino_365' },
            }),
        ).toBe(false);
        expect(
            parses({ ...play, game: { ...play.game, mechanic: 'domino_101' } }),
        ).toBe(false);
        // «101»'s values stay v 10's.
        const sheet = state('sheet.capped');
        const hundredSheet = fixture('state.domino.sheet.finished') as State;
        const hundredDomino = hundredSheet.domino as {
            sheet: Record<string, unknown>;
            hand: Record<string, unknown>;
        };

        expect(
            parses(
                withDomino(hundredSheet, {
                    sheet: {
                        ...hundredDomino.sheet,
                        lines: [{ side: 0, line: 'capped', points: 5 }],
                    },
                }),
            ),
        ).toBe(false);
        expect(
            parses(
                withDomino(hundredSheet, {
                    hand: { ...hundredDomino.hand, why: 'three_two' },
                }),
            ),
        ).toBe(false);
        expect(
            parses(
                withDomino(sheet, {
                    sheet: {
                        ...telefon(sheet).sheet,
                        lines: [{ side: 0, line: 'opened', points: 15 }],
                    },
                }),
            ),
        ).toBe(false);
    });

    it('shows the telephone, its arms, the sum, the seat’s own plays and the account as decision 18 has them', () => {
        const play = telefon(state('play'));
        const doubles = telefon(state('doubles'));
        const watch = telefon(state('watch'));
        const barred = telefon(state('barred'));
        const capped = telefon(state('sheet.capped'));
        const tied = telefon(state('sheet.tied'));
        const knockout = telefon(state('knockout'));

        expect(play.mine?.together?.[0].length).toBeGreaterThanOrEqual(2);
        expect(doubles.last?.laid).toHaveLength(2);
        expect(watch.phone).not.toBeNull();
        expect([
            watch.arms.up.length > 0,
            watch.arms.down.length > 0,
        ]).toContain(false);
        expect(watch.mine).toBeNull();
        expect(telefon(state('screen')).mine).toBeNull();
        expect(barred.mine?.barred?.[0].why).toMatch(/^(five|closing)$/);
        expect(capped.sheet?.lines.map((line) => line.line)).toContain(
            'capped',
        );
        expect(capped.sides.some((side) => side.lined)).toBe(true);
        expect([tied.sheet?.ending, tied.sheet?.gain]).toEqual(['tied', 0]);
        expect(knockout.result?.ending).toBe('knockout');
        expect([knockout.sheet, knockout.turn, knockout.last?.points]).toEqual([
            null,
            null,
            35,
        ]);
        expect(telefon(state('double')).result?.double).toBe(true);
        expect(telefon(state('over')).sheet?.next).toBeNull();
    });

    it('refuses what the shape holds to', () => {
        const play = state('play');
        const sheet = state('sheet.capped');
        const knockout = state('knockout');
        const domino = telefon(play);

        expect(parses(withDomino(play, { sum: domino.sum + 5 }))).toBe(false);
        expect(
            parses(
                withDomino(play, {
                    arms: {
                        up: [{ tile: '6-1', near: 6, far: 1 }],
                        down: [],
                    },
                }),
            ),
        ).toBe(false);
        expect(
            parses(
                withDomino(play, {
                    boneyard: { ...domino.boneyard, closed: true },
                }),
            ),
        ).toBe(false);
        expect(
            parses(withDomino(play, { scored: [...domino.scored].reverse() })),
        ).toBe(false);
        expect(
            parses(
                withDomino(sheet, {
                    sheet: {
                        ...telefon(sheet).sheet,
                        gain: (telefon(sheet).sheet?.pips ?? 0) + 5,
                    },
                }),
            ),
        ).toBe(false);
        expect(
            parses(withDomino(knockout, { sheet: telefon(sheet).sheet })),
        ).toBe(false);
        expect(
            parses(
                withDomino(play, {
                    mine: {
                        ...domino.mine,
                        together: [[{ tile: '6-5', end: 'left' }]],
                    },
                }),
            ),
        ).toBe(false);
    });

    it('takes a play of several doubles at four ends as one act’s path', () => {
        const act = fixture('act.play') as RoomAct;
        const path = (value: string[]) =>
            RoomAct.safeParse({ ...act, path: value }).success;

        expect(path(['6-6', 'left', '5-5', 'up'])).toBe(true);
        expect(
            path(['6-6', 'left', '5-5', 'right', '4-4', 'up', '3-3', 'down']),
        ).toBe(true);
        expect(path(['6-5', 'down'])).toBe(true);
        expect(path(['6-6', 'left', '5-5'])).toBe(false);
        expect(path(['6-6', 'middle'])).toBe(false);
        expect(
            path([
                '6-6',
                'left',
                '5-5',
                'right',
                '4-4',
                'up',
                '3-3',
                'down',
                '2-2',
                'left',
            ]),
        ).toBe(false);
    });
});

describe('a domino game taken by hand (v 13, ADR 038 decisions 108–140)', () => {
    type State = z.infer<typeof RoomState>;
    const names = [
        'state.domino.pick.deal',
        'state.domino.pick.deal.watch',
        'state.domino.pick.deal.screen',
        'state.domino.pick.deal.done',
        'state.domino.pick.thrown',
        'state.domino.pick.play',
        'state.domino.pick.drawing',
        'state.domino.pick.drawing.watch',
        'state.domino.pick.drew',
        'state.domino.pick.sheet',
        'state.domino.pick.stopped',
        'state.domino365.pick.drawing',
        'state.domino365.pick.sheet',
    ];
    const state = (name: string): State => fixture(name) as State;
    const domino = (source: State): Record<string, unknown> =>
        source.domino as unknown as Record<string, unknown>;
    const pileOf = (source: State) =>
        domino(source).pile as {
            places: { place: number; by: number | null; tile: string | null }[];
            open: { salt: string } | null;
        } & Record<string, unknown>;
    const withDomino = (source: State, changes: Record<string, unknown>) => ({
        ...source,
        domino: { ...domino(source), ...changes },
    });
    const parses = (value: unknown): boolean =>
        RoomState.safeParse(value).success;

    it('has its fixtures and its two acts, each parsing strictly', () => {
        for (const name of [...names, 'act.take', 'act.draw']) {
            const schema = name.startsWith('act.') ? RoomAct : RoomState;
            const result = schema.safeParse(fixture(name));

            expect(result.error, name).toBeUndefined();
            expect(result.data, name).toEqual(fixture(name));
        }
    });

    it('shows no tile in the deal unless R4 threw it, and every tile of an open pile', () => {
        for (const name of names) {
            const source = state(name);
            const pile = pileOf(source);
            const shown = pile.places.filter((place) => place.tile !== null);

            expect(shown.length, name).toBe(pile.open === null ? 0 : 28);

            if (domino(source).phase === 'deal') {
                expect(
                    JSON.stringify(source).match(/"[0-6]-[0-6]"/g)?.length ?? 0,
                    name,
                ).toBe(pile.open === null ? 0 : 28);
            }
        }
    });

    it('refuses a tile under a place of a pile that is not open, a salt in it, a seat’s tiles in the deal and a pile in a dealt game', () => {
        const deal = state('state.domino.pick.deal');
        const pile = pileOf(deal);
        const mine = domino(deal).mine as Record<string, unknown>;

        expect(parses(deal)).toBe(true);
        expect(
            parses(
                withDomino(deal, {
                    pile: {
                        ...pile,
                        places: pile.places.map((place, index) =>
                            index === 0 ? { ...place, tile: '6-6' } : place,
                        ),
                    },
                }),
            ),
        ).toBe(false);
        expect(
            parses(
                withDomino(deal, {
                    pile: { ...pile, open: { salt: 'a'.repeat(64) } },
                }),
            ),
        ).toBe(false);
        expect(
            parses(
                withDomino(deal, {
                    mine: { ...mine, tiles: ['6-6', '5-5', '4-4'] },
                }),
            ),
        ).toBe(false);

        const dealt = fixture('state.domino.play') as State;

        expect(
            parses(
                withDomino(dealt, {
                    pile: pileOf(state('state.domino.pick.sheet')),
                }),
            ),
        ).toBe(false);
        expect(parses(withDomino(deal, { pile: null }))).toBe(false);
    });

    it('says how many places the seat to move draws, to it and to everyone', () => {
        const drawing = state('state.domino.pick.drawing');
        const watch = state('state.domino.pick.drawing.watch');
        const telefon = state('state.domino365.pick.drawing');

        expect((domino(drawing).mine as { draw: unknown }).draw).toEqual({
            take: 2,
        });
        expect(pileOf(watch).draw).toEqual(pileOf(drawing).draw);
        expect((domino(telefon).mine as { draw: unknown }).draw).toEqual({
            take: 1,
        });
        expect(
            parses(
                withDomino(telefon, {
                    mine: {
                        ...(domino(telefon).mine as Record<string, unknown>),
                        draw: { take: 2 },
                    },
                }),
            ),
        ).toBe(false);
    });

    it('takes a take of one place and a draw of one or two', () => {
        const take = fixture('act.take') as RoomAct;
        const draw = fixture('act.draw') as RoomAct;
        const path = (act: RoomAct, value: unknown[]) =>
            RoomAct.safeParse({ ...act, path: value }).success;

        expect(path(take, [1])).toBe(true);
        expect(path(take, [28])).toBe(true);
        expect(path(take, [29])).toBe(false);
        expect(path(take, [0])).toBe(false);
        expect(path(take, [1, 2])).toBe(false);
        expect(path(take, ['6-6'])).toBe(false);
        expect(path(draw, [3])).toBe(true);
        expect(path(draw, [3, 4])).toBe(true);
        expect(path(draw, [3, 4, 5])).toBe(false);
        expect(path(draw, [])).toBe(false);
    });
});
