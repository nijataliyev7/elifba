import type { BoardVoice } from '@/game/voice';
import type { Avatar, Letter, PasteLimits } from './classroom';
import type { MyWords } from './words';

/*
 * Page props of the game pages (`Play\…` controllers). The round contract
 * (rounds, state, sync) is not here: it is zod in `@/game/contract`.
 */

/**
 * A pack on the setup page; titles in the interface language. `cover` is
 * the URL of the picture that stands for it (`style.cover`, one of its
 * words' pictures); a card's scene is drawn in its `palette`.
 */
export type SetupPack = {
    key: string;
    title: string;
    cover: string;
    palette: string[];
};

/** «Asan» (`pop` only) or «Normal» (every game where the board asks). */
export type SetupMode = 'easy' | 'normal';

export type SetupUnit =
    | 'letter'
    | 'syllable'
    | 'word'
    | 'sentence'
    | 'picture'
    | 'number';

/** A level; `hint` is one line on what its rounds hold, built by the server («1–2 hərfli hecalar»). */
export type SetupLevel = {
    key: string;
    title: string;
    unit: SetupUnit;
    mechanics: string[];
    hint: string;
};

/**
 * Why a game cannot start, as the server says it: the message and its key
 * under `games.setup.errors.*` (`too_few_syllables`…); both null when it can.
 */
export type SetupRefusal = {
    startable: boolean;
    reason: string | null;
    code: string | null;
};

/**
 * One mechanic × pack × level the class could play, with the server's
 * reason when it cannot start (the check `GameSetupData::rules()` makes).
 */
export type SetupOption = SetupRefusal & {
    mechanic: string;
    pack: string;
    level: string;
    /** The board can draw this mechanic in this pack's look. */
    drawable: boolean;
    /**
     * The same answer for a game of the teacher's own words only
     * (`own_words`); null where such a game is not offered (letter and
     * sentence levels, `build_word`).
     */
    own: SetupRefusal | null;
};

/**
 * A game some level offers, in catalog order: its mode, its name
 * («Heca qur») and what the child does, in the interface language.
 */
export type SetupGame = {
    unit: SetupUnit;
    mechanic: string;
    mode: SetupMode;
    name: string;
    hint: string;
};

/**
 * A pack and a game the content offers it for: the card's name, built by
 * the server («Qatarla cümlə qur»), and at most three strings its scene
 * shows as the board would (none at a picture level or when it cannot start).
 */
export type SetupCard = {
    pack: string;
    unit: SetupUnit;
    mechanic: string;
    title: string;
    sample: string[];
};

/** What the class or the child chose last (`SetupMemory::recall()`), only what still applies. */
export type RememberedSetup = {
    mode: SetupMode;
    /** Unit → the level last started. */
    levels: Partial<Record<SetupUnit, string>>;
    /** Reading unit → the letter case last started. */
    letterCases: Partial<Record<SetupUnit, 'upper' | 'lower'>>;
    /** The letters last asked for at the letter level, still learned; null = all. */
    letters: string[] | null;
    /** The last «Yalnız mənim sözlərim»; null = never chosen. */
    ownWords: boolean | null;
};

/** What the catalog needs for one class or child (`GameSetupOptions::for()`). */
export type PlayersSetup = {
    options: SetupOption[];
    cards: SetupCard[];
    /** The learned letters, for the letter level's choice and the letter case. */
    letters: Letter[];
    /** True when the learned letters are all 32. */
    allLetters: boolean;
    remembered: RememberedSetup;
};

/** What every setup shares (`GameSetupOptions::shared()`). */
export type SharedSetup = {
    packs: SetupPack[];
    levels: SetupLevel[];
    games: SetupGame[];
    letterCases: ('upper' | 'lower')[];
};

/**
 * `games/setup`: a class's game or a parent's child's home game (exactly one
 * of `schoolClass` and `child`, ADR 011), with the same catalog and rules.
 */
export type GameSetupProps = SharedSetup &
    PlayersSetup & {
        schoolClass: { id: string; name: string } | null;
        child: { id: string; display_name: string } | null;
        /** A class's page only: the teacher's words, once «Sözlərim» asked for them. */
        myWords?: MyWords;
        /**
         * A child's page only (ADR 011 as amended 2026-12-05): the parent's
         * children in the parent's own order, for «Kim oynayır?» — a first
         * name and an avatar key, never stars.
         */
        family?: SetupChild[];
        /** A child's page only: what «Uşaq əlavə et» needs there. */
        avatars?: Avatar[];
        limits?: { max: number };
    };

/** One of the parent's children on «Kim oynayır?». */
export type SetupChild = { id: string; display_name: string; avatar: string };

/**
 * A student for "who is at the board"; the avatar URL is null when the key
 * has no picture. `name_audio` is where the board fetches the clip of the
 * first name (`/games/{game}/players/{player}/voice`, ids only; ADR 016),
 * null when the board does not say the name.
 */
export type BoardStudent = {
    id: string;
    display_name: string;
    avatar: { key: string; url: string | null };
    name_audio: string | null;
};

/** A child who may be at the board of a home game; `stars` is their total before this game. */
export type BoardChild = BoardStudent & { stars: number };

export type BoardProps = {
    game: {
        id: string;
        status: 'live' | 'paused' | 'finished' | 'abandoned';
        board_epoch: number;
        mechanic: string;
        level: string;
        letter_case: 'upper' | 'lower';
        rounds: number;
        /** Points of the rounds solved so far, by round id (an empty list when none). */
        points: Record<string, number> | [];
        /**
         * Which child each solved round of a home game went to, by round id
         * (an empty list when none, and always for a class game).
         */
        solvers: Record<string, string> | [];
    };
    /** Null in a home game (ADR 011). */
    schoolClass: { id: string; name: string } | null;
    /**
     * The child a home game was set up for, at the board until the board
     * says another of `family`; null for a class.
     */
    child: BoardChild | null;
    /**
     * A home game's parent's children, in the parent's own order: who may
     * be at the board (ADR 011 as amended 2026-12-05). Empty for a class.
     */
    family: BoardChild[];
    pack: {
        key: string;
        title: string;
        style: {
            item: string;
            slot: string;
            effect: string;
            palette: string[];
            backdrop: string | null;
            /**
             * A URL per moment (docs/architecture.md §3 "Sounds"), null for
             * none: `hit`, `miss` and `solved` the owner's choice or the
             * pack's own; `arrive` and `leave` the pack's own (only `train`
             * has them).
             */
            sounds: {
                hit: string | null;
                miss: string | null;
                solved: string | null;
                arrive: string | null;
                leave: string | null;
            };
            /**
             * The pictures `animal` and `fruit` items that are no word of the
             * pack stand in front of, with the content keys of the pack's
             * words drawn with each; empty for other styles.
             */
            figures: { url: string; words: string[] }[];
        };
        /**
         * The pictures an `animal` or `fruit` item stands in front of, by
         * content key: a built-in word's own, and for each letter those of
         * the words that begin with it (`[]` when none does); empty for
         * other styles.
         */
        pictures: Record<string, string[]>;
    };
    /** Active students in the class's order; empty in a home game. */
    students: BoardStudent[];
    /**
     * What the board says besides each round's `prompt.audio` (§3 "Voice",
     * `BoardVoice`, PHP): whether it says prompts at all, the praise and
     * retry clips (empty when the owner turned praise off), whether it says
     * names, and the greeting and end phrases (null with praise off).
     */
    voice: BoardVoice;
    /** `elifba.rounds.min` and `.max`: the round count under «Başla» offers every multiple of 5 between them. */
    roundLimits: { min: number; max: number };
};

/** `/games/{game}/board`: the board's props and the teacher's own choice (Settings → Oyun). */
export type TeacherBoardProps = BoardProps & {
    phoneRemote: boolean;
    /** A class game's paste flow in «Kim oynayır?»; null for a home game. */
    pasteLimits: PasteLimits | null;
};

/** `/games/{game}/remote`: the board's props and the guest board showing the game, if any. */
export type RemoteProps = BoardProps & {
    guestBoard: { id: string } | null;
};

/** A live or paused game of the account, as `/pult` lists it: a class's or a child's. */
export type PultGame = {
    id: string;
    status: 'live' | 'paused';
    mechanic: string;
    /** The level's title in the interface language and its unit (null for a level the content no longer has). */
    level: { title: string; unit: SetupUnit | null };
    schoolClass: { id: string; name: string } | null;
    child: { id: string; display_name: string } | null;
    started_at: string;
};

/**
 * `/pult/{code}` (claim an open guest board) and `/guest-boards/{board}/game`
 * (its next game): the account's live games, or a new game for one of its
 * active classes or children with that class's or child's setup
 * (`PultChoices`).
 */
export type GuestBoardChoicesProps = {
    code: string | null;
    board: { id: string } | null;
    games: PultGame[];
    classes: { id: string; name: string }[];
    children: { id: string; display_name: string }[];
    setup: SharedSetup & {
        classes: Record<string, PlayersSetup>;
        children: Record<string, PlayersSetup>;
    };
    /** A teacher only: the teacher's words, once «Sözlərim» asked for them. */
    myWords?: MyWords;
};
