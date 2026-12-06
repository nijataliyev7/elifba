<?php

namespace App\Domain\Rooms\Data;

use App\Domain\Rooms\Enums\RoomActKind;
use App\Domain\Rooms\Support\Domino\DominoTile;
use App\Domain\Rooms\Support\Draughts\DraughtsNotation;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;
use InvalidArgumentException;

/**
 * A seat's act as the device posts it (docs/architecture.md §12 "Board
 * games", ADR 034 decision 9; zod `RoomAct`, fixture
 * tests/Fixtures/rooms/act.json): `POST /rooms/{room}/acts`
 * `{event_id, game_id, kind, ply, path}`. The event id is the device's own
 * ULID, so an act sent twice is stored once; the game is the one the device
 * saw (`room_games.id`), as an answer names its round, so an act sent again
 * after its game ended is never taken in the next. `kind` is one of the five a device may
 * send — never `leave`, which only the server writes; `ply` is the number
 * of moves the device saw made, for every kind but `resign`, which is taken
 * at whatever ply the match stands; `path` is a move's start and every
 * landing, 2–13 dark squares by name, for a move only. Nothing names a
 * player: the seat is the session's account (`RecordRoomAct`).
 *
 * From Y5 a domino game's kinds (§12 "Domino", ADR 038 decision 16; zod
 * `RoomAct`, fixtures `act.{play,yield,back}.json`): a `play` names its ply
 * and its `path` — `[tile]` for a hand's first tile, else `[tile, end]`, a
 * tile by its name (`6-5`, the larger number first) and an end `left` or
 * `right`; a `yield` («Sən aç») its ply alone; a `back` («Oyuna qayıt»)
 * neither. `path` is what an act did in its game's own notation, and these
 * rules check its form only: whether a tile is the seat's, fits or is the
 * seat's turn is the driver's to judge. From Y10 (ADR 039 decisions 9, 46)
 * a play's `path` may also be two to four `[tile, end]` pairs one after
 * another — the doubles of one play of «Telefon 365» —, and an end is one
 * of the four, `left`, `right`, `up`, `down`; in a game of «101» the judge
 * refuses what only «Telefon 365» plays, with the same one answer.
 *
 * From Y13 (§12 "Tiles taken face down", ADR 038 decisions 121, 135;
 * fixtures `act.{take,draw}.json`) a domino game taken by hand's `take` —
 * its ply and `path` `[place]` — and `draw` — its ply and `path` `[place]`
 * or `[place, place]` —, a place a JSON integer from 1 to 28; any other
 * form gets the judge's one answer. Whether a place is free, the seat's
 * to take or its to draw is the driver's to judge.
 *
 * @phpstan-type RoomActArray array{event_id: string, game_id: string, kind: string, ply?: int, path?: list<int|string>}
 */
final readonly class RoomActData
{
    /** The most squares a path holds: the start and twelve landings. */
    public const int MAX_PATH = 13;

    /** The most places a draw names: «101»'s two (R12). */
    public const int MAX_DRAW = 2;

    /**
     * @param  int|null  $ply  null for a resignation and a `back`
     * @param  list<int|string>|null  $path  a move's or a play's names, a take's or a draw's places; null for the other kinds
     */
    public function __construct(
        public string $event_id,
        public string $game_id,
        public RoomActKind $kind,
        public ?int $ply,
        public ?array $path,
    ) {
        $wrong = match (true) {
            $kind === RoomActKind::Leave => 'A device never sends a leave.',
            ($ply === null) !== in_array($kind, [RoomActKind::Resign, RoomActKind::Back], true) => 'Every act but a resignation and a back names its ply.',
            ($path === null) === in_array($kind, [RoomActKind::Move, RoomActKind::Play, RoomActKind::Take, RoomActKind::Draw], true) => 'A move, a play, a take and a draw, and nothing else, have a path.',
            default => null,
        };

        if ($wrong !== null) {
            throw new InvalidArgumentException($wrong);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $kinds = array_map(
            static fn (RoomActKind $kind): string => $kind->value,
            array_filter(RoomActKind::cases(), static fn (RoomActKind $kind): bool => $kind !== RoomActKind::Leave),
        );

        // A domino act's path is checked whole, so that every form gets the judge's one answer (ADR 038 decisions 78, 135).
        $domino = static fn (Fluent $input): bool => in_array($input->get('kind'), [RoomActKind::Play->value, RoomActKind::Take->value, RoomActKind::Draw->value], true);

        return [
            'event_id' => ['required', 'string', 'ulid'],
            'game_id' => ['required', 'string', 'ulid'],
            'kind' => ['required', 'string', Rule::in($kinds)],
            'ply' => ['required_unless:kind,resign,back', 'prohibited_if:kind,resign,back', 'integer', 'min:0', 'max:10000'],
            // A play's tile, then its end: the form alone, never whether the seat may play it, and
            // refused with the judge's one answer (ADR 038 decision 7), so no refusal tells another.
            'path' => Rule::when(
                $domino,
                ['required', static function (string $attribute, mixed $value, Closure $fail, ?ValidatorInstance $validator = null): void {
                    $kind = $validator?->getData()['kind'] ?? null;
                    $ok = match ($kind) {
                        RoomActKind::Take->value => self::isPlaces($value, 1, 1),
                        RoomActKind::Draw->value => self::isPlaces($value, 1, self::MAX_DRAW),
                        default => self::isPlayPath($value),
                    };

                    if (! $ok) {
                        $fail(__('rooms.domino.illegal'));
                    }
                }],
                ['required_if:kind,move', 'prohibited_unless:kind,move', 'array', 'list', 'min:2', 'max:'.self::MAX_PATH],
            ),
            'path.*' => Rule::when(
                $domino,
                ['present'],
                ['required', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! DraughtsNotation::isSquare($value)) {
                        $fail(__('rooms.match.illegal'));
                    }
                }],
            ),
        ];
    }

    /**
     * The names in the `path` — a move's squares, a play's tiles and ends —;
     * null for an act without a path.
     *
     * @return list<string>|null
     */
    public function names(): ?array
    {
        return $this->path === null ? null : array_values(array_filter($this->path, is_string(...)));
    }

    /**
     * Whether a value is a list of `$least` to `$most` places of a pile in
     * form (ADR 038 decision 135): each a JSON integer from 1 to 28.
     */
    private static function isPlaces(mixed $value, int $least, int $most): bool
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < $least || count($value) > $most) {
            return false;
        }

        foreach ($value as $place) {
            if (! is_int($place) || $place < 1 || $place > 28) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a value is a play's path in form (ADR 039 decision 9): `[tile]`,
     * `[tile, end]`, or two to four such pairs one after another, each tile
     * written the one way and each end one of the four.
     */
    private static function isPlayPath(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            return false;
        }

        if (count($value) === 1) {
            return is_string($value[0]) && DominoTile::tryOf($value[0]) !== null;
        }

        if (count($value) % 2 !== 0 || count($value) > 2 * count(DominoTile::ENDS)) {
            return false;
        }

        // An end is named when there is one: `[tile, null]` is no path (ADR 038 decision 78).
        foreach (array_chunk($value, 2) as [$tile, $end]) {
            if (! is_string($tile) || DominoTile::tryOf($tile) === null || ! is_string($end) || ! DominoTile::isAnyEnd($end)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function validate(array $input): self
    {
        // A play without its path gets the judge's one answer too (ADR 038 decision 78).
        $messages = ['path.required' => __('rooms.domino.illegal')];

        // The size first: the rule for each square would run over every one of a huge list.
        Validator::make($input, ['path' => self::rules()['path']], $messages)->validate();

        /** @var array{event_id: string, game_id: string, kind: string, ply?: int|string, path?: list<int|string>} $validated */
        $validated = Validator::make($input, self::rules(), $messages)->validate();

        return new self(
            Str::lower($validated['event_id']),
            Str::lower($validated['game_id']),
            RoomActKind::from($validated['kind']),
            isset($validated['ply']) ? (int) $validated['ply'] : null,
            $validated['path'] ?? null,
        );
    }

    /**
     * @param  RoomActArray  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(Str::lower($data['event_id']), Str::lower($data['game_id']), RoomActKind::from($data['kind']), $data['ply'] ?? null, $data['path'] ?? null);
    }

    /**
     * @return RoomActArray
     */
    public function toArray(): array
    {
        return [
            'event_id' => $this->event_id,
            'game_id' => $this->game_id,
            'kind' => $this->kind->value,
            ...($this->ply === null ? [] : ['ply' => $this->ply]),
            ...($this->path === null ? [] : ['path' => $this->path]),
        ];
    }
}
