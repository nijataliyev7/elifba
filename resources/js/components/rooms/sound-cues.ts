import { isComputerKey } from '@/components/rooms/computer';
import { dealCalls } from '@/components/rooms/domino/pile';
import {
    AFTER_STEPS_MS,
    drewSince,
    PLAY_LANDS_MS,
    turnSteps,
    turnSteps365,
    yourPlay,
} from '@/components/rooms/domino/turn';
import type { TurnSteps, TurnSteps365 } from '@/components/rooms/domino/turn';
import {
    offerTo,
    seatOf,
    slideOf,
    yourTurn,
} from '@/components/rooms/draughts/board';
import {
    finalDelay,
    finalRows,
    finalTier,
    finalTimeline,
    viewerLost,
} from '@/components/rooms/final';
import { KNOCKOUT_MS, knockoutOf } from '@/components/rooms/domino/points';
import { momentKey, REVEAL_MS, roomMoment } from '@/components/rooms/motion';
import { standingGroups } from '@/components/rooms/standing-groups';
import { TAUNT_REACTION_MS } from '@/components/rooms/taunts';
import type {
    RoomDomino,
    RoomDomino365,
    RoomLastMove,
    RoomMatch,
    RoomMatchResult,
    RoomState,
} from '@/rooms/contract';
import type { RoomSoundName, RoomSpeaker } from '@/rooms/sound';
import {
    domino101,
    domino365,
    eitherDomino,
} from '@/components/rooms/domino/variant';

/*
 * When a room game sounds (ADR 025 "Sound", ADR 028, docs/frontend.md rule
 * 15 "Sound"), the part that is pure: from two consecutive things a page
 * heard — a state and the estimated server clock — the cues to play now.
 * A cue plays when its moment begins and the page saw it begin, once:
 * the state fetched again (`room.changed`, the poll, a timetable fetch)
 * is the same moment and plays nothing, and the moment a page opened on —
 * a reload, a late join, the screen opened mid-game — is silent, as it
 * stands still (`useRoomMotion()`).
 *
 * The screen plays the room's moments: the countdown, one file that ends
 * at `opens_ms`; `go` as round 0 opens; the study and the question of a
 * later round; the clock, one file that ends at `bell_ms`, in an answer's
 * last `CLOCK_MS`; the round closing (the reveal opening) and its ranking;
 * in the final a hit as the third and the second places open, a roll
 * ending where the first opens, then a fanfare and the cheer — the
 * winner's first name and «Əla oynadın!» (ADR 030); and between games a
 * `join` when a player appears. It has no viewer, so nothing it plays
 * depends on anyone's answer. A phone plays the viewer's own: the answer
 * sent (`answered`, the same for every answer) and, from the reveal only,
 * its verdict (`reveal.mine`). Its taps play where they are made
 * (`LiveRound`), not here. In a room without a screen (`room.screen`
 * false, ADR 028 and ADR 030 as amended 2026-11-19) a phone carries the
 * room: it plays the screen's cues as well as its own, the cheer
 * included, its final at a phone's pace (`carriesRoom()`).
 *
 * A match (ADR 034 decision 31) is the room's too: its countdown ending at
 * `starts_ms`, `go` as the clock starts, then for each move the page saw
 * arrive `move` — or `capture` — as the piece lands and `crown` after it
 * when a man was crowned; the clock in the side to move's last
 * `CLOCK_MS`, ending at its flag and stopped by the move; at its end
 * `close` and the final of its own two places (`finalRows()`). A phone
 * plays `offer` when a draw offer arrives at its viewer; never `sent`,
 * `right` or `wrong`. The seat whose turn begins (`yourTurn()`, ADR 034
 * "Amended 2026-11-21 — whose turn it is") hears it on its own phone, with
 * a screen too: the room's cues of that moment — `go`, or the other seat's
 * move as it lands — and its own clock, and one `buzz` as the turn begins;
 * a phone that carries the room already plays the cues, so it adds the
 * buzz alone. The seat that just moved and a watcher hear nothing new.
 *
 * A domino game (ADR 038 decisions 53 and 90) is the room's too, timed by
 * its turn's one timeline (`turnSteps()`): its countdown ending at
 * `starts_ms`, `go` as the first hand opens, then for each play the page
 * saw arrive `tile` as the tile settles — a double's too —, `draw` at each
 * step of a seat drawing and `knock` at each pass; the clock in the seat
 * to move's last `CLOCK_MS`, ending at its flag and stopped by the play;
 * `hand` as a hand's sheet rises after its steps; at its end the last
 * play's `tile`, `close` after it and the final of its own places
 * (`finalRows()`). The seat whose turn begins (`yourPlay()`) plays its own
 * `turn` and one `buzz` as its turn begins — after the steps before it —
 * with a screen too; a seat the server plays for while its player is away
 * hears nothing of it. A seat's taps are silent here, as in a match.
 * A game of «Telefon 365» sounds as «101»'s, a play of several doubles
 * one step and one `tile`, with six cues of its own as the owner chose
 * them by ear (ADR 039 decisions 67–68), the room's: 200 ms after a
 * play's `tile` at most one of `knockout`, `cap` (a side's `lined` turned
 * true since the state a ply before), `doubles`, `phone` (the telephone
 * laid since the state a ply before) and `score`, in that precedence; at
 * a hand's end `pot` in place of `hand` for a tied hand, and `cap` after
 * a sheet that capped or took a side to the line; after a knockout
 * `close`, the final and its cues as the end opens after the stamp
 * (`finalDelay()`). `phone` and `cap` are read against the state the page
 * heard one ply before, never from a sum: a page that missed it hears
 * neither.
 *
 * A game whose tiles are taken face down (ADR 038 decision 128): a pile
 * laid is a moment — `go` at the game's first —, and its takes and its
 * flag are beats of it: `draw` for each state the page saw arrive in
 * which the pile lost places, one cue however many went, `hand` when R4
 * throws the deal, `clock` in the last `CLOCK_MS` before the deal's flag;
 * the deal standing is the next moment, and `draw` for its last takes. A
 * draw by a seat's own tap is a moment of its own whose steps are those
 * since the state heard before: `draw`, then a `knock` for each pass that
 * followed — the latest play is not heard again. A seat's phone plays its
 * own `turn` and buzzes once when a pile it takes from is laid; its own
 * draw sounds nothing more on it.
 *
 * A taunt is said (ADR 029 as amended 2026-11-19, decisions 47 and 48) by
 * the devices that draw its reaction: the target's phone, for a taunt of
 * its `received`, and the screen, for one of its `shown` — once, as the
 * page saw it arrive, and never for a page opened on it, a state fetched
 * again or a reaction already over. No other phone has the taunt, the
 * thrower's included, and a phone that carries the room carries its
 * moments, never another player's taunt. A device that hides taunts says
 * none. A taunt's cue is the taunt's own, not its moment's: the round's
 * close never cuts it (`sameMoment()` reads no taunt).
 */

/** What a page heard at one moment: the latest state and the server's clock as estimated. */
export type RoomEar = { state: RoomState | null; now: number | null };

/**
 * A cue: `at` ms from now it starts — or, with `ends`, it ends there (the
 * countdown, the clock, the roll). `cheer` is the room's one voice (ADR
 * 030; a carrying phone's too, as amended 2026-11-19), as a home board
 * ends a game: from `at`, the first place's first
 * names (`players`, by `player_id`, none when more than `MAX_NAMES` share
 * it), then «Əla oynadın!», or «Əla oynadınız!» when the place is shared
 * (`many`).
 */
export type RoomCue =
    | { sound: RoomSoundName; at: number; ends?: boolean }
    | { sound: 'cheer'; at: number; players: string[]; many: boolean }
    /** A taunt's voice: its id and key, said now; `until`, ms from now, is when its reaction ends. */
    | { sound: 'taunt'; at: number; id: string; key: string; until: number }
    /** A seat's turn begins: one vibration (`BUZZ_MS`), on its phone alone. */
    | { sound: 'buzz'; at: number };

/** What the page itself decided: whether the screen hides taunts (its «Atmacalar»; a phone has no such choice, ADR 029 decision 55). */
export type CueOptions = { tauntsHidden?: boolean };

/**
 * A moment heard later than this after it began is not announced: a page
 * that was asleep, or shown old props, joins the moment silently. The
 * longest a state may lag without a socket is a poll (3 s).
 */
export const STALE_MS = 4000;

/**
 * The clock runs the last 5 s of every answer (ADR 028 decision 3): one
 * file that ends at `bell_ms`. Its last 3 s are the most urgent, as the
 * time bar turns red (`URGENT_MS` stays the bar's).
 */
export const CLOCK_MS = 5000;

/**
 * The clock is heard this much ahead of its start, more than the page's
 * listening step (200 ms), so the player schedules it to the sample.
 */
export const LEAD_MS = 500;

/**
 * The fanfare's length (`scripts/room-sounds/README.md`, ADR 028): the
 * cheer follows it (ADR 030). A fanfare of another length changes
 * this number in the same change.
 */
export const FANFARE_MS = 2300;

/**
 * The most who share the first place and are named, one after another, in
 * the state's order; when more share it, nobody is named and the cheer is
 * «Əla oynadınız!» alone (ADR 030 decision 4).
 */
export const MAX_NAMES = 3;

/**
 * The cheer's room after the fanfare — the first name's clip and «Əla
 * oynadın!» — before a player's phone calls for «Hazıram» (ADR 035
 * decision 15 as amended 2026-11-21), so the call never sounds over it.
 */
export const CALL_AFTER_CHEER_MS = 3000;

/** «Telefon 365»: a play's cue of its own this long after its `tile` (ADR 039 decision 68, as the variant page played it). */
export const CUE_AFTER_TILE_MS = 200;

/** «Telefon 365»: `cap` at a hand's end this long after its sheet's `hand` or `pot`. */
export const CAP_AFTER_SHEET_MS = 500;

/** The call after a final with nobody in first place: this long after its last place opened. */
export const CALL_GAP_MS = 800;

/**
 * When a player's phone calls for «Hazıram» after a game (ADR 035
 * decisions 15–16 as amended 2026-11-21), in ms from the moment the page
 * drew the final: after the room's show — the final at `pace` (the
 * screen's, or a carrying phone's own), the fanfare and the cheer — or,
 * with nobody in first place, a little after the last place opened.
 */
export function readyCallAt(
    state: Pick<RoomState, 'ranking' | 'match'> & {
        game?: RoomState['game'];
        domino?: RoomState['domino'];
    },
    pace: RoomSpeaker,
): number {
    const timeline = finalTimeline(standingGroups(finalRows(state), []), pace);

    return (
        finalDelay(state) +
        (timeline.winnerAt === null
            ? timeline.endsAt + CALL_GAP_MS
            : Math.max(
                  timeline.endsAt,
                  timeline.winnerAt + FANFARE_MS + CALL_AFTER_CHEER_MS,
              ))
    );
}

/**
 * Whether the viewer's phone calls for «Hazıram» (ADR 035 decision 16 as
 * amended): an open room, after a game, for a present player who is not
 * the host and has not marked.
 */
export function callsReady(state: RoomState | null): boolean {
    const me = state?.players.find(
        (player) => player.id === state.me.player_id,
    );

    return (
        state !== null &&
        state.room.status === 'open' &&
        state.game?.phase === 'over' &&
        me !== undefined &&
        me.present &&
        !me.host &&
        !me.ready
    );
}

/**
 * What one ear means for a speaker: the moment (the game, the round and
 * its phase) with when it began and its cues; the beats within it — the
 * clock, the viewer's answer sent — each with its own cues; and, between
 * games on the screen, the players the state lists.
 */
type Heard = {
    moment: string;
    began: number | null;
    cues: RoomCue[];
    beats: Partial<
        Record<
            'clock' | 'sent' | 'offer' | 'thrown' | `took:${number}`,
            RoomCue[]
        >
    >;
    players: string[] | null;
};

const now0 = (sound: RoomSoundName): RoomCue => ({ sound, at: 0 });

/**
 * The cheer after the fanfare: who holds the final's first place, in the
 * order of the final's rows (the server's, never re-sorted: a race's
 * ranking, a match's own standing — ADR 034 decision 26) — none named when
 * more than `MAX_NAMES` share it — and whether it is shared. It names only
 * a player (ADR 036 decision 15): the computer's seat is nobody, so a final
 * it wins keeps its fanfare and has no cheer at all — null here — and a
 * draw with it cheers the one player. A domino pair that wins is two first
 * names; a side the computer played is nobody.
 */
function cheer(state: RoomState, at: number): RoomCue | null {
    const first = finalRows(state)
        .filter((row) => row.place === 1 && !isComputerKey(row.player_id))
        .map((row) => row.player_id);

    // The computer alone is first: nobody is there to praise.
    if (first.length === 0) {
        return null;
    }

    return {
        sound: 'cheer',
        at,
        players: first.length > MAX_NAMES ? [] : first,
        many: first.length > 1,
    };
}

/**
 * The final's cues: a hit as the third and the second open, the roll
 * ending where the first opens, the fanfare, and after it the cheer — at
 * the pace of the final the page shows: the screen's, or a phone's, which
 * is quicker (`finalTimeline()`).
 */
function finalCues(state: RoomState, pace: RoomSpeaker): RoomCue[] {
    const groups = standingGroups(finalRows(state), []);
    const timeline = finalTimeline(groups, pace);
    // After a knockout of «Telefon 365» the final opens after its stamp (ADR 039 decision 54).
    const delay = finalDelay(state);

    if (timeline.winnerAt === null) {
        return [];
    }

    if (pace === 'phone' && viewerLost(state, state.me.player_id)) {
        return [];
    }

    const places = groups
        .map((group, index) => ({
            tier: finalTier(group.place),
            at: timeline.opensAt[index],
        }))
        .filter(({ tier }) => tier === 'second' || tier === 'third')
        .sort((a, b) => a.at - b.at)
        .map(({ at }): RoomCue => ({ sound: 'place', at: delay + at }));

    const winnerAt = delay + timeline.winnerAt;

    return [
        ...places,
        { sound: 'roll', at: winnerAt, ends: true },
        { sound: 'fanfare', at: winnerAt },
        ...[cheer(state, winnerAt + FANFARE_MS)].filter((cue) => cue !== null),
    ];
}

/** The endings a move made: the move that ended the game is heard before its close. */
const MOVE_ENDINGS: ReadonlySet<RoomMatchResult['ending']> = new Set([
    'no_moves',
    'repetition',
    'three_kings',
    'main_road',
    'balance',
    'kings_only',
]);

/**
 * A move's cues: `move`, or `capture` when it took a piece, as the piece
 * lands (the board's slide, rule 15 "Motion"), then `crown` when a man was
 * crowned.
 */
function moveCues(last: RoomLastMove): RoomCue[] {
    const lands = slideOf(last).ms;

    return [
        { sound: last.captured.length > 0 ? 'capture' : 'move', at: lands },
        ...(last.crowned ? [{ sound: 'crown' as const, at: lands + 120 }] : []),
    ];
}

/** When a seat's turn begins, in ms from the moment's start: as the clock starts, or as the other seat's piece lands. */
function turnBegins(match: RoomMatch): number {
    return match.ply === 0 || match.last === null ? 0 : slideOf(match.last).ms;
}

/** A match's end: the move that made it, then `close` (ADR 034 decision 31); a race's end has the final alone. */
function endCues(match: RoomMatch | null): RoomCue[] {
    if (match === null || match.phase !== 'over') {
        return [];
    }

    if (match.last !== null && MOVE_ENDINGS.has(match.result.ending)) {
        const moved = moveCues(match.last);

        return [
            ...moved,
            {
                sound: 'close',
                at: Math.max(...moved.map((cue) => cue.at)) + 300,
            },
        ];
    }

    return [now0('close')];
}

/**
 * A domino turn's sounds, from its one timeline (ADR 038 decision 90):
 * `tile` as a play settles, `draw` as a seat's draw is drawn, `knock` at a
 * pass; a «Sən aç» is silent.
 */
function stepCues(turn: TurnSteps | TurnSteps365): RoomCue[] {
    return turn.steps.flatMap((step): RoomCue[] => {
        switch (step.kind) {
            case 'play':
                return [{ sound: 'tile', at: step.lands }];
            case 'draw':
                return [{ sound: 'draw', at: step.at }];
            case 'pass':
                return [{ sound: 'knock', at: step.at }];
            default:
                return [];
        }
    });
}

/**
 * A domino game's end: the play that ended it as it settles, then `close`
 * (ADR 038 decision 90) — neither the last hand's passes nor `hand`, since
 * the final stands where the sheet would rise; a game the host stopped,
 * `close` alone. A knockout of «Telefon 365» (ADR 039 decision 68): the
 * play's `tile`, `knockout` after it, and `close` as the end opens after
 * the stamp, with its final.
 */
function dominoEndCues(
    domino: RoomDomino | RoomDomino365 | null,
    phoned: Heard365 | null,
    before: RoomDomino | RoomDomino365 | null = null,
): RoomCue[] {
    if (domino === null || domino.phase !== 'over') {
        return [];
    }

    // A hand blocked at a draw (ADR 038 decision 137): the draw, then `close` — the last play is not played again.
    if (domino.result.ending !== 'stopped' && drewSince(before, domino)) {
        return [now0('draw'), { sound: 'close', at: AFTER_STEPS_MS }];
    }

    if (phoned !== null && knockoutOf(phoned.domino) !== null) {
        return [
            { sound: 'tile', at: PLAY_LANDS_MS },
            ...playCues(phoned, PLAY_LANDS_MS, false),
            { sound: 'close', at: KNOCKOUT_MS.final },
        ];
    }

    // A game won by a play at the target.
    if (domino.result.ending !== 'stopped' && domino.last?.kind === 'play') {
        return [
            { sound: 'tile', at: PLAY_LANDS_MS },
            { sound: 'close', at: PLAY_LANDS_MS + AFTER_STEPS_MS },
        ];
    }

    return [now0('close')];
}

/**
 * A game of «Telefon 365» as its cues read it (ADR 039 decision 68): its
 * state, and the state of the same game the page heard exactly one ply
 * before — what `phone` and `cap` compare with —, or null when the page
 * did not hear that one.
 */
type Heard365 = { domino: RoomDomino365; before: RoomDomino365 | null };

function heard365(state: RoomState, before: RoomState | null): Heard365 | null {
    const domino = domino365(state);

    if (domino === null) {
        return null;
    }

    const then =
        before !== null && before.game?.id === state.game?.id
            ? domino365(before)
            : null;

    return {
        domino,
        before: then !== null && then.ply === domino.ply - 1 ? then : null,
    };
}

/** Whether a side came to the 300 line since the state a ply before: its `lined` true now, false then. */
function cameToLine({ domino, before }: Heard365): boolean {
    return (
        before !== null &&
        domino.sides.some(
            (side) =>
                side.lined &&
                before.sides.some(
                    (was) => was.side === side.side && !was.lined,
                ),
        )
    );
}

/** Whether the latest play laid the telephone: `phone` set now and null in the state a ply before. */
function madePhone({ domino, before }: Heard365): boolean {
    return before !== null && before.phone === null && domino.phone !== null;
}

/**
 * The latest play's own cue in «Telefon 365», `CUE_AFTER_TILE_MS` after
 * its `tile` lands at `lands` — the first that holds of `knockout`, `cap`
 * (only while `mayCap`: at a hand's end the sheet says it after),
 * `doubles`, `phone` and `score` —, or none.
 */
function playCues(heard: Heard365, lands: number, mayCap: boolean): RoomCue[] {
    const last = heard.domino.last;

    if (last === null || last.kind !== 'play') {
        return [];
    }

    const sound: RoomSoundName | null =
        knockoutOf(heard.domino) !== null
            ? 'knockout'
            : mayCap && cameToLine(heard)
              ? 'cap'
              : last.laid.length > 1
                ? 'doubles'
                : madePhone(heard)
                  ? 'phone'
                  : last.points > 0
                    ? 'score'
                    : null;

    return sound === null ? [] : [{ sound, at: lands + CUE_AFTER_TILE_MS }];
}

/** When a turn's play lands, or null for a turn without one. */
function playLands(turn: TurnSteps | TurnSteps365): number | null {
    const play = turn.steps.find((step) => step.kind === 'play');

    return play === undefined || play.kind !== 'play' ? null : play.lands;
}

/** A live domino game of either kind, with its turn's one timeline and the same game's state the page heard before it. */
type DominoTurn = {
    domino: RoomDomino | RoomDomino365;
    steps: TurnSteps | TurnSteps365;
    before: RoomDomino | RoomDomino365 | null;
};

/** The same game's domino in the state the page heard before `state`, or null. */
function dominoBefore(
    state: RoomState,
    before: RoomState | null,
): RoomDomino | RoomDomino365 | null {
    return before !== null && before.game?.id === state.game?.id
        ? eitherDomino(before)
        : null;
}

/**
 * The state's domino game with its turn's steps — «101»'s or «Telefon
 * 365»'s (ADR 039 decision 56) —, or null. After a draw by a seat's own tap
 * (ADR 038 decision 128) the steps are those since the state heard before
 * (`turnSteps()`'s `since`).
 */
function dominoTurn(
    state: RoomState,
    before: RoomState | null = null,
): DominoTurn | null {
    const then = dominoBefore(state, before);
    const domino = domino101(state);

    if (domino !== null) {
        return { domino, before: then, steps: turnSteps(domino, then) };
    }

    const phoned = domino365(state);

    return phoned === null
        ? null
        : {
              domino: phoned,
              before: then,
              steps: turnSteps365(phoned, then),
          };
}

/**
 * A deal's beats on the room's speaker (ADR 038 decision 128): `draw` once
 * for each state the page saw arrive in which the pile lost places — one
 * cue however many went —, `hand` when R4 throws the deal, and `clock` in
 * the last `CLOCK_MS` before the deal's flag while a seat is short, ending
 * at it and stopped when the deal is complete (a moment of its own).
 */
function dealBeats(
    pile: NonNullable<RoomDomino['pile']>,
    now: number | null,
): Heard['beats'] {
    const taken = pile.places.filter((place) => place.by !== null).length;
    const left =
        now === null || pile.until_ms === null ? null : pile.until_ms - now;
    const beats: Heard['beats'] = {};

    if (taken > 0) {
        beats[`took:${taken}`] = [now0('draw')];
    }

    if (pile.thrown !== null) {
        beats.thrown = [now0('hand')];
    }

    if (left !== null && left > 0 && left <= CLOCK_MS + LEAD_MS) {
        beats.clock = [{ sound: 'clock', at: left, ends: true }];
    }

    return beats;
}

/**
 * A live domino game's moments, as the room's speaker plays them: the
 * countdown ending at `starts_ms`; `go` as the first hand opens and nothing
 * as a later one does; each later ply's steps as they are drawn; in the
 * seat to move's last `CLOCK_MS` the clock ending at its flag — a beat of
 * the ply, stopped by the next play —; and a hand's steps, then `hand`, as
 * its sheet rises.
 */
function hearDomino(
    { domino, steps, before }: DominoTurn,
    now: number | null,
    quiet: Heard,
    phoned: Heard365 | null,
): Heard {
    const lands = playLands(steps);

    switch (domino.phase) {
        case 'deal':
            // A pile is a moment; `go` as the game's first pile is laid, its takes and its flag beats of it.
            return {
                ...quiet,
                cues:
                    domino.hand.number === 1 && domino.pile.try === 0
                        ? [now0('go')]
                        : [],
                beats: dealBeats(domino.pile, now),
            };
        case 'countdown':
            return now === null
                ? quiet
                : {
                      ...quiet,
                      cues: [
                          {
                              sound: 'countdown',
                              at: domino.starts_ms - now,
                              ends: true,
                          },
                      ],
                  };
        case 'play': {
            const left = now === null ? null : domino.flag_ms - now;
            const clock =
                left !== null && left > 0 && left <= CLOCK_MS + LEAD_MS;

            return {
                ...quiet,
                began: domino.since_ms,
                cues:
                    domino.last === null
                        ? domino.pile !== null
                            ? // A deal taken by hand stands: its last takes, heard where the page heard the deal.
                              before?.phase === 'deal' &&
                              before.hand?.number === domino.hand.number
                                ? [now0('draw')]
                                : []
                            : domino.hand.number === 1
                              ? [now0('go')]
                              : []
                        : [
                              ...stepCues(steps),
                              ...(phoned === null || lands === null
                                  ? []
                                  : playCues(phoned, lands, true)),
                          ],
                beats:
                    clock && left !== null
                        ? { clock: [{ sound: 'clock', at: left, ends: true }] }
                        : {},
            };
        }
        case 'sheet': {
            const rises = steps.ends + AFTER_STEPS_MS;
            const sheet =
                phoned !== null && phoned.domino.phase === 'sheet'
                    ? phoned.domino.sheet
                    : null;
            // «Telefon 365»: a tied hand's pips go to the pot; the 300 line kept points, or a side came to it.
            const capped =
                phoned !== null &&
                sheet !== null &&
                (sheet.lines.some((line) => line.line === 'capped') ||
                    cameToLine(phoned));

            return {
                ...quiet,
                cues: [
                    ...stepCues(steps),
                    ...(phoned === null || lands === null
                        ? []
                        : playCues(phoned, lands, false)),
                    {
                        sound: sheet?.ending === 'tied' ? 'pot' : 'hand',
                        at: rises,
                    },
                    ...(capped
                        ? [
                              {
                                  sound: 'cap' as const,
                                  at: rises + CAP_AFTER_SHEET_MS,
                              },
                          ]
                        : []),
                ],
            };
        }
        default:
            return quiet;
    }
}

/**
 * A live match's moments, as the room's speaker plays them: the countdown
 * ending at `starts_ms`; `go` as the clock starts; each later ply's move
 * as it arrives; and, in the side to move's last `CLOCK_MS`, the clock
 * ending at its flag — a beat of the ply, stopped by the next move.
 */
function hearMatch(match: RoomMatch, now: number | null, quiet: Heard): Heard {
    if (match.phase === 'countdown') {
        return now === null
            ? quiet
            : {
                  ...quiet,
                  cues: [
                      {
                          sound: 'countdown',
                          at: match.starts_ms - now,
                          ends: true,
                      },
                  ],
              };
    }

    if (match.phase !== 'play') {
        return quiet;
    }

    const left = now === null ? null : match.flag_ms - now;
    const clock = left !== null && left > 0 && left <= CLOCK_MS + LEAD_MS;

    return {
        ...quiet,
        began: match.since_ms,
        cues:
            match.ply === 0 || match.last === null
                ? [now0('go')]
                : moveCues(match.last),
        beats:
            clock && left !== null
                ? { clock: [{ sound: 'clock', at: left, ends: true }] }
                : {},
    };
}

/**
 * The room's moments, as the screen plays them — or a carrying phone, at
 * its final's pace; `before`, the state the page heard before this one,
 * for what «Telefon 365» reads against it.
 */
function hearScreen(
    state: RoomState | null,
    now: number | null,
    pace: RoomSpeaker = 'screen',
    before: RoomState | null = null,
): Heard {
    const moment = momentKey(roomMoment(state), 'phase');
    const quiet: Heard = {
        moment,
        began: null,
        cues: [],
        beats: {},
        players: null,
    };

    if (state === null) {
        return quiet;
    }

    // Between games: before the first, and while the last one's final stands.
    const players = state.players.map((player) => player.id);

    if (state.game === null) {
        return { ...quiet, players };
    }

    const phoned = heard365(state, before);

    if (state.game.phase === 'over') {
        return {
            ...quiet,
            cues: [
                ...endCues(state.match),
                ...dominoEndCues(
                    eitherDomino(state),
                    phoned,
                    dominoBefore(state, before),
                ),
                ...finalCues(state, pace),
            ],
            players,
        };
    }

    const round = state.round;

    if (round === null) {
        const turn = dominoTurn(state, before);

        if (turn !== null) {
            return hearDomino(turn, now, quiet, phoned);
        }

        return state.match === null
            ? quiet
            : hearMatch(state.match, now, quiet);
    }

    switch (round.phase) {
        case 'countdown':
            return now === null
                ? quiet
                : {
                      ...quiet,
                      cues: [
                          {
                              sound: 'countdown',
                              at: round.opens_ms - now,
                              ends: true,
                          },
                      ],
                  };
        case 'study':
            // Round 0's opening is the game's start.
            return {
                ...quiet,
                began: round.opens_ms,
                cues: [now0(round.index === 0 ? 'go' : 'study')],
            };
        case 'answer': {
            const opening = round.answer_from_ms === round.opens_ms;
            const left = now === null ? null : round.bell_ms - now;
            const clock =
                left !== null && left > 0 && left <= CLOCK_MS + LEAD_MS;

            return {
                ...quiet,
                began: round.answer_from_ms,
                cues: [now0(round.index === 0 && opening ? 'go' : 'question')],
                beats:
                    clock && left !== null
                        ? { clock: [{ sound: 'clock', at: left, ends: true }] }
                        : {},
            };
        }
        case 'reveal':
            return {
                ...quiet,
                began: round.closes_ms,
                cues: [
                    now0('close'),
                    { sound: 'ranking', at: REVEAL_MS.ranking },
                ],
            };
    }
}

/**
 * A phone's own: `carried` when it carries the room, whose cues it already
 * hears (`hearBoth()`).
 */
function hearPhone(
    state: RoomState | null,
    now: number | null,
    carried: boolean,
    before: RoomState | null = null,
): Heard {
    const moment = momentKey(roomMoment(state), 'phase');
    const quiet: Heard = {
        moment,
        began: null,
        cues: [],
        beats: {},
        players: null,
    };
    const match = state?.game?.phase === 'live' ? state.match : null;

    if (match !== null && match.phase === 'play') {
        const viewer = state?.me.player_id ?? null;
        const turn = yourTurn(match, viewer);
        // The seat whose turn began hears that moment's cues and its own clock, with a screen too; and feels it once.
        const room = turn && !carried ? hearMatch(match, now, quiet) : quiet;

        return {
            ...quiet,
            began: match.since_ms,
            cues: turn
                ? [...room.cues, { sound: 'buzz', at: turnBegins(match) }]
                : [],
            beats: {
                ...room.beats,
                // A draw offer made to the viewer's seat: the side to move, whose offer it is not.
                ...(offerTo(match, viewer) !== null
                    ? { offer: [now0('offer')] }
                    : {}),
            },
        };
    }

    const turn =
        state !== null && state.game?.phase === 'live'
            ? dominoTurn(state, before)
            : null;
    const domino = turn?.domino ?? null;
    const viewer = state?.me.player_id ?? null;

    // A pile the viewer's seat takes from is laid: its phone calls it as a turn does, once a pile (ADR 038 decision 125).
    if (turn !== null && domino !== null && domino.phase === 'deal') {
        return {
            ...quiet,
            cues: dealCalls(domino, viewer)
                ? [now0('turn'), { sound: 'buzz', at: 0 }]
                : [],
        };
    }

    if (turn !== null && domino !== null && domino.phase === 'play') {
        // The seat whose turn began plays its own `turn` and feels it once, as the steps before it end (ADR 038 decision 90);
        // its own draw leaves the turn its own, so nothing sounds again (decision 128).
        const begins = turn.steps.ends;
        const drawing =
            turn.before !== null &&
            turn.before.turn === domino.turn &&
            drewSince(turn.before, domino);

        return {
            ...quiet,
            began: domino.since_ms,
            cues:
                yourPlay(domino, viewer) && !drawing
                    ? [
                          { sound: 'turn', at: begins },
                          { sound: 'buzz', at: begins },
                      ]
                    : [],
        };
    }

    // After a game: the call for «Hazıram» once the room's show is over (ADR 035 as amended 2026-11-21).
    if (state !== null && callsReady(state)) {
        return {
            ...quiet,
            cues: [
                {
                    sound: 'offer',
                    at: readyCallAt(state, carried ? 'phone' : 'screen'),
                },
            ],
        };
    }

    const round = state?.game?.phase === 'live' ? state.round : null;

    if (state === null || round === null) {
        return quiet;
    }

    if (round.phase === 'answer') {
        // The answer is in: one sound for every answer, from `answered` only.
        return {
            ...quiet,
            began: round.answer_from_ms,
            beats: round.answered ? { sent: [now0('sent')] } : {},
        };
    }

    if (round.phase === 'reveal' && state.me.player_id !== null) {
        // From the reveal only: the viewer's own verdict; no answer, no sound.
        const mine = round.reveal.mine;

        return {
            ...quiet,
            began: round.closes_ms,
            cues: mine === null ? [] : [now0(mine.correct ? 'right' : 'wrong')],
        };
    }

    return quiet;
}

/**
 * Whether a phone carries the room (ADR 028 and ADR 030 as amended
 * 2026-11-19): an open room whose big screen is not on (`room.screen`), so
 * the phone plays the screen's cues as well as its own — the cheer
 * included — at its own level, and its final at a phone's pace.
 */
export function carriesRoom(state: RoomState | null): boolean {
    return state !== null && state.room.status === 'open' && !state.room.screen;
}

/** A carrying phone hears as the screen does, at its own final's pace, and as itself. */
function hearBoth(
    state: RoomState | null,
    now: number | null,
    before: RoomState | null,
): Heard {
    const room = hearScreen(state, now, 'phone', before);
    const own = hearPhone(state, now, true, before);

    return {
        moment: room.moment,
        began: room.began ?? own.began,
        cues: [...room.cues, ...own.cues],
        beats: { ...room.beats, ...own.beats },
        players: room.players,
    };
}

/** What `ear` means for `speaker` — after `before`, the state heard before it, when the page heard one. */
function hear(
    ear: RoomEar,
    speaker: RoomSpeaker,
    before: RoomState | null = null,
): Heard {
    if (speaker === 'screen') {
        return hearScreen(ear.state, ear.now, 'screen', before);
    }

    return carriesRoom(ear.state)
        ? hearBoth(ear.state, ear.now, before)
        : hearPhone(ear.state, ear.now, false, before);
}

/**
 * Whether a phone's viewer holds a seat in the state's live match: its
 * phone then fetches the room's files of its turns (the player's `seat()`,
 * `SEAT_SOUNDS`), before the first one begins.
 */
export function holdsSeat(state: RoomState | null): boolean {
    const match = state?.game?.phase === 'live' ? state.match : null;

    return (
        match !== null &&
        match.phase !== 'over' &&
        seatOf(match, state?.me.player_id ?? null) !== null
    );
}

/** The cues of every beat in `heard`, or only of those `before` did not have. */
function beatCues(heard: Heard, before: Heard | null): RoomCue[] {
    return (Object.keys(heard.beats) as (keyof Heard['beats'])[])
        .filter((beat) => before === null || before.beats[beat] === undefined)
        .flatMap((beat) => heard.beats[beat] ?? []);
}

/**
 * Whether a state's taunts are drawn at all: an open room whose host has
 * taunts on, during a live game. Outside it a taunt's voice stops.
 */
export function tauntsLive(state: RoomState | null): boolean {
    return (
        state !== null &&
        state.room.status === 'open' &&
        state.room.taunts &&
        state.game !== null &&
        state.game.phase === 'live' &&
        state.taunts !== null
    );
}

/** The taunts `speaker` draws as reactions: the target's own on a phone, the room's on the screen. */
function tauntsDrawn(
    state: RoomState | null,
    speaker: RoomSpeaker,
): { id: string; taunt: string; sent_ms: number }[] {
    if (state === null || !tauntsLive(state) || state.taunts === null) {
        return [];
    }

    return speaker === 'screen'
        ? (state.taunts.shown ?? [])
        : state.taunts.received;
}

/**
 * A taunt's voice for each taunt the page saw arrive between two ears —
 * older first, and none whose reaction is already over by the server's
 * clock — or none while this device hides taunts.
 */
function tauntCues(
    previous: RoomEar,
    current: RoomEar,
    speaker: RoomSpeaker,
    hidden: boolean,
): RoomCue[] {
    const now = current.now;

    if (hidden || now === null) {
        return [];
    }

    const known = new Set(
        tauntsDrawn(previous.state, speaker).map(({ id }) => id),
    );

    return tauntsDrawn(current.state, speaker)
        .filter(
            (taunt) =>
                !known.has(taunt.id) && taunt.sent_ms + TAUNT_REACTION_MS > now,
        )
        .sort((a, b) => a.sent_ms - b.sent_ms || (a.id < b.id ? -1 : 1))
        .map((taunt): RoomCue => ({
            sound: 'taunt',
            at: 0,
            id: taunt.id,
            key: taunt.taunt,
            until: taunt.sent_ms + TAUNT_REACTION_MS - now,
        }));
}

/**
 * The cues to play now, from what the page heard before (`previous`, null
 * for the first thing it heard) and what it hears now: a moment's cues —
 * with the beats it began on, if any — when a new moment began recently; a
 * beat's when a new beat came within the same moment; `join` when a player
 * appeared between games; a taunt's voice for each taunt the page saw
 * arrive (unless `options.tauntsHidden`); and nothing when nothing began.
 */
export function roomCues(
    previous: RoomEar | null,
    current: RoomEar,
    speaker: RoomSpeaker,
    options: CueOptions = {},
): RoomCue[] {
    if (previous === null) {
        return [];
    }

    const taunts = tauntCues(
        previous,
        current,
        speaker,
        options.tauntsHidden ?? false,
    );
    const before = hear(previous, speaker);
    const heard = hear(current, speaker, previous.state);

    if (heard.moment !== before.moment) {
        const late =
            heard.began !== null &&
            current.now !== null &&
            current.now - heard.began > STALE_MS;

        return late
            ? taunts
            : [...heard.cues, ...beatCues(heard, null), ...taunts];
    }

    const cues = beatCues(heard, before);

    if (heard.players !== null && before.players !== null) {
        const known = new Set(before.players);

        if (heard.players.some((id) => !known.has(id))) {
            cues.push(now0('join'));
        }
    }

    return [...cues, ...taunts];
}

/** Whether two ears are one moment for `speaker`: every cue of a moment stops when it ends. */
export function sameMoment(
    previous: RoomEar,
    current: RoomEar,
    speaker: RoomSpeaker,
): boolean {
    return hear(previous, speaker).moment === hear(current, speaker).moment;
}
