#!/usr/bin/env python3
"""
The «Telefon 365» oracle (docs/architecture.md §12 "Telefon 365 (Y9–Y11)",
ADR 039 decision 25): the rules of «Telefon 365» written a second time, in
plain Python, from ADR 039's text alone — decisions 4 (T1–T28), 5 (the 21
readings) and 8–11 — and the parts of ADR 038 they cite (R1–R4, R9, R16,
decisions 15, 18, 62, 67, 68, 71), by a session that was never shown the PHP
judge. No library plays these local rules, so the independence is the
writer's. The judge of a game played in a room is PHP's `Domino365` with
`DominoRules` and `DominoTally`; this script decides nothing about it, and
neither CI, the app nor an image runs it: the gate reads the committed
fixtures.

    python3 scripts/domino-oracle/make365.py              # writes tests/Fixtures/rooms/domino365/{hands,account,games}.json, then checks cases.json and study.json
    python3 scripts/domino-oracle/make365.py --out DIR    # writes the three files elsewhere
    python3 scripts/domino-oracle/make365.py --check      # only replays cases.json and study.json

Plain Python 3 (3.8 or later), standard library only. It knows nothing of a
room's seed: every hand it writes sets its deal — each seat's seven tiles and
the boneyard in the order it is drawn — from its own fixed-seed source
(SplitMix64, below), so the same script gives the same bytes on every
machine. `cases.json` and `study.json` are written by hand and only read
here: `--check` (and every run) replays them and says where the oracle
differs. «101»'s oracle is `make.py` beside it; the two share nothing but
the names of ADR 038.

Names are ADR 039's: a tile is its two numbers, the larger first, `6-5`
(ADR 038 decision 15); an end is `left`, `right`, `up` or `down`, in that
order (decision 8); a play's path is `[tile]`, `[tile, end]` or several
doubles `[tile, end, tile, end, …]` in the order of the ends (decision 9);
of two alike ends only the earlier is listed (decision 10).
"""

from __future__ import annotations

import argparse
import copy
import itertools
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "tests" / "Fixtures" / "rooms" / "domino365"
CASES = OUT / "cases.json"
STUDY = OUT / "study.json"

SEED = 20261129
ABOUT = (
    "ADR 039 «Telefon 365», written by scripts/domino-oracle/make365.py from the ADR's text "
    "— never edit by hand; README-365.md beside the script has the format"
)

# --------------------------------------------------------------------------
# The source: SplitMix64, so no deal depends on Python's own generator.
# --------------------------------------------------------------------------

MASK = (1 << 64) - 1


class Source:
    """A fixed-seed source of numbers (SplitMix64) and the shuffles made from it."""

    def __init__(self, seed: int) -> None:
        self.state = seed & MASK

    def next64(self) -> int:
        self.state = (self.state + 0x9E3779B97F4A7C15) & MASK
        z = self.state
        z = ((z ^ (z >> 30)) * 0xBF58476D1CE4E5B9) & MASK
        z = ((z ^ (z >> 27)) * 0x94D049BB133111EB) & MASK
        return z ^ (z >> 31)

    def below(self, n: int) -> int:
        """A whole number in [0, n), without bias."""
        limit = (1 << 64) - ((1 << 64) % n)
        while True:
            x = self.next64()
            if x < limit:
                return x % n

    def chance(self, num: int, den: int) -> bool:
        return self.below(den) < num

    def pick(self, items: list):
        return items[self.below(len(items))]

    def shuffle(self, items: list) -> None:
        for i in range(len(items) - 1, 0, -1):
            j = self.below(i + 1)
            items[i], items[j] = items[j], items[i]


# --------------------------------------------------------------------------
# T1 (R1) — the tiles; ADR 038 decision 15 — their names.
# --------------------------------------------------------------------------

TILES = [f"{high}-{low}" for high in range(7) for low in range(high + 1)]
ENDS = ("left", "right", "up", "down")


def numbers(tile: str) -> tuple[int, int]:
    high, low = tile.split("-")
    return int(high), int(low)


def tile_name(a: int, b: int) -> str:
    return f"{max(a, b)}-{min(a, b)}"


def pips(tile: str) -> int:
    a, b = numbers(tile)
    return a + b


def is_double(tile: str) -> bool:
    a, b = numbers(tile)
    return a == b


def hand_pips(tiles: list[str]) -> int:
    """T19 (R16): the sum of the tiles' pips — but a hand that holds `0-0` alone counts 10."""
    if tiles == ["0-0"]:
        return 10
    return sum(pips(t) for t in tiles)


def up_to_five(points: int) -> int:
    """T20–T22, reading 15: rounded up to a multiple of five; a multiple stays."""
    return -(-points // 5) * 5


# --------------------------------------------------------------------------
# T1 (R2, R3) — the tables, their seats and sides; T2 (R4) — the deal.
# --------------------------------------------------------------------------

SEATS = {"two": 2, "three": 3, "four": 4, "pairs": 4}
TABLES = list(SEATS)


def side_of(table: str, seat: int) -> int:
    """A side is a seat at the first three tables; at `pairs` seats 0 and 2 against 1 and 3."""
    return seat % 2 if table == "pairs" else seat


def side_count(table: str) -> int:
    return 2 if table == "pairs" else SEATS[table]


def seats_of(table: str, side: int) -> list[int]:
    return [s for s in range(SEATS[table]) if side_of(table, s) == side]


def deal_from(source: Source, table: str) -> dict:
    """One try: the 28 tiles shuffled, seven to seat 0, the next seven to seat 1 …, the rest the boneyard in draw order."""
    tiles = list(TILES)
    source.shuffle(tiles)
    n = SEATS[table]
    return {"seats": [tiles[7 * s: 7 * s + 7] for s in range(n)], "boneyard": tiles[7 * n:]}


def thrown(seats: list[list[str]]) -> list[dict]:
    """
    T2 (R4 with ADR 038's reading): why a deal is dealt again — a seat with
    five or more doubles, or with five or more of the six tiles that pair one
    number with another (the double not counted). Empty when the deal stands.
    """
    why = []
    for seat, tiles in enumerate(seats):
        doubles = sum(1 for t in tiles if is_double(t))
        if doubles >= 5:
            why.append({"seat": seat, "doubles": doubles})
        for number in range(7):
            count = sum(1 for t in tiles if not is_double(t) and number in numbers(t))
            if count >= 5:
                why.append({"seat": seat, "number": number, "tiles": count})
    return why


def dealt(source: Source, table: str) -> tuple[dict, list[dict]]:
    """A deal that stands, and the tries T2 threw before it (never shown)."""
    tries = []
    while True:
        deal = deal_from(source, table)
        why = thrown(deal["seats"])
        if not why:
            return deal, tries
        tries.append({"deal": deal, "why": why})


# --------------------------------------------------------------------------
# T7–T9 — the line: the row, the telephone and its arms, the ends and their sum.
# --------------------------------------------------------------------------


class Line:
    """
    The tiles on the table. `row` is `[tile, left number, right number]`
    from the left end to the right (T7, ADR 038 decision 62); `phone` the
    telephone's index in `row` or None (T8); `arms` the telephone's two
    arms, each `[tile, near, far]` from the telephone outwards — near the
    number toward it.
    """

    def __init__(self) -> None:
        self.row: list[list] = []
        self.phone: int | None = None
        self.arms: dict[str, list[list]] = {"up": [], "down": []}

    def copy(self) -> "Line":
        other = Line()
        other.row = [list(e) for e in self.row]
        other.phone = self.phone
        other.arms = {k: [list(e) for e in v] for k, v in self.arms.items()}
        return other

    def tiles(self) -> set[str]:
        return {e[0] for e in self.row} | {e[0] for arm in self.arms.values() for e in arm}

    def phone_number(self) -> int:
        return self.row[self.phone][1]

    def ends(self) -> list[tuple[str, int, int, tuple]]:
        """
        Every open end, in the order `left`, `right`, `up`, `down`:
        (name, the number open there, what it counts — T9 —, its mark).
        Ends with one mark are alike (decision 10).
        """
        if not self.row:
            return []
        out = []
        first, last = self.row[0], self.row[-1]
        if len(self.row) == 1 and is_double(first[0]):
            # A line of one double: `left` twice its number, `right` nothing; the two ends alike.
            out.append(("left", first[1], 2 * first[1], ("lone",)))
            out.append(("right", first[2], 0, ("lone",)))
        else:
            for name, entry, number in (("left", first, first[1]), ("right", last, last[2])):
                if is_double(entry[0]):
                    out.append((name, number, 2 * number, ("double", name)))
                else:
                    out.append((name, number, number, ("plain", number)))
        if self.phone is not None:
            for name in ("up", "down"):
                arm = self.arms[name]
                if not arm:
                    # An arm that holds no tile shows the telephone's number and counts nothing;
                    # the two arms are alike while both are empty.
                    out.append((name, self.phone_number(), 0, ("empty",)))
                else:
                    tile, _, far = arm[-1]
                    if is_double(tile):
                        out.append((name, far, 2 * far, ("double", name)))
                    else:
                        out.append((name, far, far, ("plain", far)))
        return out

    def end(self, name: str) -> tuple[str, int, int, tuple] | None:
        for e in self.ends():
            if e[0] == name:
                return e
        return None

    def tile_at(self, name: str) -> str:
        """The tile that lies at an open end (for an empty arm, the telephone)."""
        if name == "left":
            return self.row[0][0]
        if name == "right":
            return self.row[-1][0]
        arm = self.arms[name]
        return arm[-1][0] if arm else self.row[self.phone][0]

    def sum(self) -> int:
        return sum(e[2] for e in self.ends())

    def place(self, tile: str, end: str | None) -> None:
        """T7, T8: a tile at an end; the play that covers a double's second side, while there is no telephone, makes it one."""
        a, b = numbers(tile)
        if not self.row:
            assert end is None
            self.row = [[tile, a, b]]  # the larger number at `left` (ADR 038 decision 62)
            return
        if end == "left":
            open_number = self.row[0][1]
            assert open_number in (a, b), (tile, end)
            other = b if a == open_number else a
            self.row.insert(0, [tile, other, open_number])
            if self.phone is not None:
                self.phone += 1
            self.covered(1)
        elif end == "right":
            open_number = self.row[-1][2]
            assert open_number in (a, b), (tile, end)
            other = b if a == open_number else a
            self.row.append([tile, open_number, other])
            self.covered(len(self.row) - 2)
        else:
            assert self.phone is not None, "no arm before the telephone"
            arm = self.arms[end]
            open_number = arm[-1][2] if arm else self.phone_number()
            assert open_number in (a, b), (tile, end)
            other = b if a == open_number else a
            arm.append([tile, open_number, other])

    def covered(self, index: int) -> None:
        if self.phone is None and is_double(self.row[index][0]) and 0 < index < len(self.row) - 1:
            self.phone = index

    def shut(self) -> bool:
        """T14: no tile off the table but a double has a number open at an end (the empty arms among the ends)."""
        if not self.row:
            return False
        on = self.tiles()
        for number in {e[1] for e in self.ends()}:
            for other in range(7):
                if other != number and tile_name(number, other) not in on:
                    return False
        return True

    def record(self) -> dict:
        return {
            "row": [list(e) for e in self.row],
            "phone": self.phone,
            "arms": {k: [list(e) for e in v] for k, v in self.arms.items()},
            "ends": [[name, number, counts] for name, number, counts, _ in self.ends()],
            "sum": self.sum(),
        }


def scores(total: int) -> int:
    """T10: a sum that is a multiple of five above zero is written; anything else is nothing."""
    return total if total > 0 and total % 5 == 0 else 0


def assert_play(hand: "Hand", path: list, phone_before: str | None) -> None:
    """Decision 25's invariants after every act the script writes."""
    line = hand.line
    on = [e[0] for e in line.row] + [e[0] for arm in line.arms.values() for e in arm]
    everything = on + [t for h in hand.hands for t in h] + hand.boneyard
    assert sorted(everything) == sorted(TILES), "the 28 tiles, each once"
    assert hand.points == 0 or (hand.points % 5 == 0 and hand.points <= KNOCKOUT), hand.points
    if len(path) > 2:
        assert all(is_double(path[i]) for i in range(0, len(path), 2)) and hand.points > 0, path
    if line.phone is not None:
        tile = line.row[line.phone][0]
        assert is_double(tile) and 0 < line.phone < len(line.row) - 1, "the telephone: a double closed on both sides"
        assert phone_before in (None, tile), "one telephone a hand"
    else:
        assert not line.arms["up"] and not line.arms["down"]
    if hand.table in ("two", "three"):
        assert len(hand.boneyard) >= 1, "the boneyard's last tile is never drawn"


# --------------------------------------------------------------------------
# T3–T6, T10–T22 — one hand.
# --------------------------------------------------------------------------


class Illegal(Exception):
    pass


KNOCKOUT = 35


class Hand:
    """
    One hand folded from its deal and its acts. `first` says it is the
    game's first hand (T3; reading 2: hand 1, never a hand after a void one);
    a later hand is told `right`, the seat with the right to open and why
    (T4) — the hand before decides it.
    """

    def __init__(self, table: str, deal: dict, first: bool = True, right: tuple[int, str] | None = None) -> None:
        self.table = table
        self.n = SEATS[table]
        assert len(deal["seats"]) == self.n and all(len(s) == 7 for s in deal["seats"])
        everything = [t for s in deal["seats"] for t in s] + list(deal["boneyard"])
        assert sorted(everything) == sorted(TILES), "a deal holds the 28 tiles once"
        assert len(deal["boneyard"]) == 28 - 7 * self.n
        self.hands = [list(s) for s in deal["seats"]]
        self.boneyard = list(deal["boneyard"])
        self.first = first
        self.line = Line()
        self.last: int | None = None  # the seat that made the last play
        self.starter: int | None = None  # the seat that played the hand's first tile
        self.ending: str | None = None
        self.by: int | None = None
        self.then: list[dict] = []
        self.points = 0  # the last play's points
        self.held = False  # whether the 300 line holds them (T11, T24): the `5-5` opening
        self.scored = [0] * side_count(table)
        self.seen: set[str] = set()  # what the hand showed, for `shows`
        self.passes = 0
        self.drawn = 0
        if first:
            # T3: under it nobody gives (T5).
            seat, why, tile = self.opening()
            self.right = None
            self.turn, self.allowed = seat, tile
            self.opener = {"seat": seat, "why": why}
            self.may_yield = False
        else:
            assert right is not None, "T4 needs the seat with the right to open"
            self.right = (right[0], right[1])
            self.turn, self.allowed = right[0], None
            self.opener = {"seat": right[0], "why": right[1]}
            self.may_yield = table == "pairs"  # T5
        self.yielded = False

    # T3, reading 1
    def opening(self) -> tuple[int, str, str]:
        def holder(tile: str) -> int | None:
            for seat in range(self.n):
                if tile in self.hands[seat]:
                    return seat
            return None

        seat = holder("3-2")
        if seat is not None:
            return seat, "three_two", "3-2"
        for number in range(1, 7):
            seat = holder(f"{number}-{number}")
            if seat is not None:
                return seat, "lowest_double", f"{number}-{number}"
        seat = holder("0-0")
        if seat is not None:
            return seat, "blank_double", "0-0"
        held = [(pips(t), numbers(t)[0], t, s) for s in range(self.n) for t in self.hands[s]]
        _, _, tile, seat = min(held)
        return seat, "lowest_tile", tile

    # ---- what a seat may play -------------------------------------------

    def listed(self, tile: str) -> list[str]:
        """Decision 10: every end the tile fits, but of alike ends (one mark) the earlier alone."""
        out, marks = [], set()
        for name, number, _, mark in self.line.ends():
            if mark in marks:
                continue
            marks.add(mark)
            if number in numbers(tile):
                out.append(name)
        return out

    def refusal(self, seat: int, tile: str, end: str) -> str | None:
        """
        Why a tile that fits an end may not go there: `five` (T13), `closing`
        (T14), or None. Judged from the table and the seat's own tiles alone
        (readings 9–12); a seat's last tile is never refused (reading 12).
        T13 is asked first.
        """
        if len(self.hands[seat]) == 1:
            return None
        line = self.line
        at = line.tile_at(end)
        after = line.copy()
        after.place(tile, end)
        # T13, reading 9: a `5-5` at an end while another end — not that `5-5`'s — shows 5,
        # unless the play makes it the telephone.
        if at == "5-5" and not (end in ("up", "down") and not line.arms[end]):
            others = [e for e in line.ends() if e[0] != end and line.tile_at(e[0]) != "5-5" and e[1] == 5]
            makes_phone = line.phone is None and after.phone is not None and after.row[after.phone][0] == "5-5"
            if others and not makes_phone:
                return "five"
        # T14, readings 10–12: the play that shuts a table that was not shut must score.
        if not line.shut() and after.shut() and not scores(after.sum()):
            return "closing"
        return None

    def options(self, seat: int) -> tuple[list[list], list[list]]:
        """The seat's plays of one tile — `[tile, [ends]]` in the order it holds its tiles — and its barred tiles `[tile, end, why]`."""
        hand = self.hands[seat]
        if not self.line.row:
            tiles = hand if self.allowed is None else [self.allowed]
            return [[t, []] for t in tiles], []
        legal, barred = [], []
        for t in hand:
            ends = []
            for end in self.listed(t):
                why = self.refusal(seat, t, end)
                if why is None:
                    ends.append(end)
                else:
                    barred.append([t, end, why])
            if ends:
                legal.append([t, ends])
        return legal, barred

    def together(self, seat: int) -> list[list]:
        """
        T12, reading 8: the plays of two to four doubles the seat holds, each
        at the end listed for it, when the sum after all of them scores —
        never a hand's first play. Each is a path in the order of the ends.
        Doubles are never refused (a double changes no open number, and none
        fits a `5-5`), so each is one of the seat's plays of one tile too.
        """
        if not self.line.row:
            return []
        fits = []
        for t in self.hands[seat]:
            if is_double(t):
                ends = self.listed(t)
                assert len(ends) <= 1, "a double one holds fits one mark at most"
                if ends:
                    fits.append((t, ends[0]))
        out = []
        for size in range(2, len(fits) + 1):
            for group in itertools.combinations(fits, size):
                group = sorted(group, key=lambda p: ENDS.index(p[1]))
                if len({e for _, e in group}) < size:
                    continue
                after = self.line.copy()
                for t, e in group:
                    after.place(t, e)
                if scores(after.sum()):
                    out.append([x for pair in group for x in pair])
        return out

    def holds_play(self, seat: int) -> bool:
        """T15, reading 13: a play the rules allow, not merely a tile that fits."""
        legal, _ = self.options(seat)
        return bool(legal)

    def can_yield(self) -> bool:
        return self.ending is None and self.may_yield and not self.yielded and not self.line.row

    # ---- acts ---------------------------------------------------------------

    def give(self) -> None:
        """T5 «Sən aç» (R9): the seat with the right gives the opening to its partner, who cannot give it back."""
        if not self.can_yield():
            raise Illegal("yield")
        self.yielded = True
        self.may_yield = False
        self.turn = (self.turn + 2) % 4
        self.opener = {"seat": self.turn, "why": "given"}
        self.then = []
        self.points, self.held = 0, False
        self.seen.add("T5")

    def play(self, path: list) -> None:
        """Decision 9: `[tile]`, `[tile, end]`, or several doubles `[tile, end, tile, end, …]`."""
        if self.ending is not None or not path:
            raise Illegal(str(path))
        seat = self.turn
        legal, _ = self.options(seat)
        if not self.line.row:
            if len(path) != 1 or path[0] not in [t for t, _ in legal]:
                raise Illegal(f"{path}: not a first tile of this hand")
            pairs = [(path[0], None)]
        elif len(path) == 2:
            ends = {t: e for t, e in legal}
            if path[0] not in ends or path[1] not in ends[path[0]]:
                raise Illegal(f"{path}")
            pairs = [(path[0], path[1])]
        else:
            if path not in self.together(seat):
                raise Illegal(f"{path}: not a play of several doubles this seat may make")
            pairs = [(path[i], path[i + 1]) for i in range(0, len(path), 2)]
        first_tile = not self.line.row
        for tile, end in pairs:
            self.hands[seat].remove(tile)
            self.line.place(tile, end)
        self.may_yield = False
        self.last = seat
        self.then = []
        side = side_of(self.table, seat)
        if first_tile:
            self.starter = seat
            # T11, reading 7: a first tile scores nothing — but `5-5` opening a later hand scores 10, through the 300 line.
            self.points, self.held = (10, True) if (path[0] == "5-5" and not self.first) else (0, False)
        else:
            self.points, self.held = scores(self.line.sum()), False
        if len(pairs) > 1:
            self.seen.add("T12" if len(pairs) == 2 else "T12 three")
        if self.line.phone is not None:
            self.seen.add("T8")
            if self.line.arms["up"] and self.line.arms["down"]:
                self.seen.add("T8 both arms")
        if self.points == KNOCKOUT and not self.held:
            # T26, reading 19: the game ends at once; the hand is not counted.
            self.scored[side] += self.points
            self.end("knockout", seat)
            self.seen.add("T26")
            return
        if first_tile and self.table == "pairs":
            # T6, reading 5: neither opponent of the first tile's player holds a tile with one of its numbers.
            opponents = [(seat + 1) % 4, (seat + 3) % 4]
            if not any(set(numbers(t)) & set(numbers(path[0])) for o in opponents for t in self.hands[o]):
                self.points, self.held = 0, False
                self.end("void", seat)
                return
        self.scored[side] += self.points
        if self.points and self.held:
            self.seen.add("T11")
        if not self.hands[seat]:
            self.end("finished", seat)  # T18
            return
        self.follow(seat)

    def follow(self, seat: int) -> None:
        """Decision 11 (ADR 038 decision 18): draws and passes follow by themselves, round the table, to a seat that may play or to a blocked hand."""
        current = seat
        passed = 0
        while True:
            current = (current + 1) % self.n
            drew: list[str] = []
            # T16: one tile at a time, the seat looking after each, until it holds a play or one tile is left.
            while not self.holds_play(current) and len(self.boneyard) > 1:
                drew.append(self.boneyard.pop(0))
                self.hands[current].append(drew[-1])
            self.drawn += len(drew)
            if drew:
                self.seen.add("T16")
                if len(self.boneyard) == 1:
                    self.seen.add("T16 last")
            if self.holds_play(current):
                if drew:
                    self.then.append({"seat": current, "drew": drew, "passed": False})
                self.turn = current
                return
            # T17
            self.then.append({"seat": current, "drew": drew, "passed": True})
            self.passes += 1
            self.seen.add("T17")
            passed += 1
            if passed == self.n:
                self.end("blocked", self.last)  # T18
                return

    def end(self, ending: str, by: int) -> None:
        self.ending = ending
        self.by = by
        self.turn = None
        if ending == "blocked":
            if not self.line.shut():
                self.seen.add("reading 11")
            counts = self.counts()
            low = min(c["pips"] for c in counts)
            if sum(1 for c in counts if c["pips"] == low) > 1:
                self.ending = "tied"  # T22, reading 16

    # ---- the hand's end -----------------------------------------------------

    def left(self) -> list[dict]:
        return [{"seat": s, "tiles": list(self.hands[s]), "pips": hand_pips(self.hands[s])} for s in range(self.n)]

    def counts(self) -> list[dict]:
        each = [hand_pips(h) for h in self.hands]
        return [{"side": side, "pips": sum(each[s] for s in seats_of(self.table, side))} for side in range(side_count(self.table))]

    def winner_and_gain(self) -> tuple[int | None, int]:
        """T20, T21, reading 15: the bonus, before the 300 line — the others' pips summed, then rounded once."""
        counts = self.counts()
        if self.ending == "finished":
            winner = side_of(self.table, self.by)
        elif self.ending == "blocked":
            winner = min(counts, key=lambda c: c["pips"])["side"]
        else:
            return None, 0  # tied, void, knockout
        return winner, up_to_five(sum(c["pips"] for c in counts if c["side"] != winner))

    def pot(self) -> int:
        """T22, reading 17: the pips of every seat, rounded up to five, for the pot."""
        return up_to_five(sum(c["pips"] for c in self.counts())) if self.ending == "tied" else 0

    def next_opener(self) -> dict | None:
        """T4, readings 3–4: who opens the next hand."""
        if self.ending == "finished":
            return {"seat": self.by, "why": "finished"}
        if self.ending in ("blocked", "tied"):
            return {"seat": self.last, "why": "blocker"}
        if self.ending == "void":
            return {"seat": self.starter, "why": "again"}
        return None  # a knockout: no hand follows

    def result(self) -> dict:
        scored = [{"side": s, "points": p} for s, p in enumerate(self.scored)]
        if self.ending == "knockout":
            return {"ending": "knockout", "by": self.by, "winner": side_of(self.table, self.by), "scored": scored}
        winner, gain = self.winner_and_gain()
        return {
            "ending": self.ending,
            "by": self.by,
            "winner": winner,
            "left": self.left(),
            "counts": self.counts(),
            "gain": gain,
            "pot": self.pot(),
            "scored": scored,
            "next": self.next_opener(),
        }

    def tally_result(self) -> dict:
        winner, gain = self.winner_and_gain()
        return {"ending": self.ending, "winner": winner, "gain": gain, "pot": self.pot()}


# --------------------------------------------------------------------------
# T23–T28 — the account.
# --------------------------------------------------------------------------

TARGET = 365
LINE = 300
DOUBLE = 225


class Tally:
    """The account of a game of «Telefon 365»: each side's balance and the pot."""

    def __init__(self, sides: int) -> None:
        self.balances = [0] * sides  # T23
        self.bank = 0
        self.over = False
        self.winner: int | None = None
        self.double = False
        self.ending: str | None = None

    def through_line(self, side: int, points: int) -> int:
        """T24: as much as brings a side below 300 to 300, and no more; nothing to a side at 300 or above."""
        return min(points, max(0, LINE - self.balances[side]))

    def scored(self, side: int, points: int, held: bool = False) -> tuple[int, int]:
        """A play's points (T23) — or the `5-5` opening's, which the 300 line holds (T11, T24). Returns (written, kept)."""
        assert not self.over, "a game over takes no play"
        written = self.through_line(side, points) if held else points
        assert points % 5 == 0 and (not held or written == 0 or self.balances[side] + written <= LINE), "an opening never past 300"
        self.balances[side] += written
        if points == KNOCKOUT and not held:
            # T26, readings 19 and 21
            self.finish(side, "knockout")
        return written, points - written

    def after(self, result: dict) -> list[list]:
        """A hand's result; the lines in the order the account changed (ADR 039 decision 18)."""
        assert not self.over, "a game over takes no hand"
        lines: list[list] = []
        if result["ending"] == "void":
            return lines  # T6, T25: nothing; the pot stays
        assert result["gain"] % 5 == 0 and result["pot"] % 5 == 0, "a bonus and a pot are rounded to five"
        if result["winner"] is None:
            self.bank += result["pot"]  # T22, T25
            lines.append([None, "bank_added", result["pot"]])
            return lines
        side, gain = result["winner"], result["gain"]
        # Reading 18: the bonus first, then the pot, each as far as 300; the pot is empty after all the same.
        gained = self.through_line(side, gain)
        self.balances[side] += gained
        taken = self.through_line(side, self.bank)
        self.balances[side] += taken
        assert gained == 0 or self.balances[side] <= LINE, "a bonus or a pot never past 300"
        kept = gain - gained + self.bank - taken
        if gained:
            lines.append([side, "gained", gained])
        if taken:
            lines.append([side, "bank_taken", taken])
        if kept:
            lines.append([side, "capped", kept])
        self.bank = 0
        if result["ending"] == "finished":
            # T27, reading 20: after a hand a seat finished, one side alone at the top with some side at 365 or more.
            top = max(self.balances)
            if top >= TARGET and self.balances.count(top) == 1:
                self.finish(self.balances.index(top), "target")
        return lines

    def finish(self, side: int, ending: str) -> None:
        assert all(b % 5 == 0 for b in self.balances), "every balance a multiple of five"
        if ending == "target":
            top = max(self.balances)
            assert top >= TARGET and self.balances.count(top) == 1 and self.balances[side] == top
        self.over = True
        self.winner = side
        self.ending = ending
        # T28, reading 21: every other side at 225 or less.
        self.double = all(b <= DOUBLE for i, b in enumerate(self.balances) if i != side)

    def snapshot(self, lines: list[list] | None = None) -> dict:
        return {
            "sides": [{"balance": b, "lined": b >= LINE} for b in self.balances],
            "bank": self.bank,
            "lines": [{"side": s, "line": line, "points": p} for s, line, p in (lines or [])],
            "over": self.over,
            "winner": self.winner,
            "double": self.double,
            "ending": self.ending,
        }


# --------------------------------------------------------------------------
# Playing hands and games with seeded random plays.
# --------------------------------------------------------------------------


def plays_of(hand: Hand) -> list[list]:
    """Every path the seat to move may send: one tile at each listed end, and the plays of several doubles."""
    legal, _ = hand.options(hand.turn)
    out = [[t] if not ends else [t, e] for t, ends in legal for e in (ends or [None])]
    out = [[p[0]] if len(p) == 2 and p[1] is None else p for p in out]
    return out + hand.together(hand.turn)


def worth(hand: Hand, path: list) -> int:
    """What a path would score — the oracle's own player only; never part of a fixture."""
    if not hand.line.row:
        return 10 if path[0] == "5-5" and not hand.first else 0
    after = hand.line.copy()
    for i in range(0, len(path), 2):
        after.place(path[i], path[i + 1])
    return scores(after.sum())


def choose(hand: Hand, source: Source, greed: tuple[int, int]) -> list:
    plays = plays_of(hand)
    if source.chance(*greed):
        best = max(worth(hand, p) for p in plays)
        plays = [p for p in plays if worth(hand, p) == best]
    return source.pick(plays)


def turn_record(hand: Hand, seat: int, legal: list, together: list, barred: list, may_yield: bool, act: list) -> dict:
    record = {
        "seat": seat,
        "legal": legal,
        "together": together,
        "barred": barred,
        "may_yield": may_yield,
        "act": act,
        "points": hand.points,
        "held": hand.held,
        "then": hand.then,
    }
    record.update(hand.line.record())
    record["boneyard"] = len(hand.boneyard)
    record["shut"] = hand.line.shut()
    return record


def play_out(hand: Hand, source: Source, give: tuple[int, int] = (1, 3), greed: tuple[int, int] = (1, 3), opening: str | None = None) -> list[dict]:
    """Seeded plays to the hand's end; at `pairs` the seat with the right gives with the chance `give`; `opening` sets the first tile."""
    turns = []
    while hand.ending is None:
        seat = hand.turn
        legal, barred = hand.options(seat)
        together = hand.together(seat)
        may_yield = hand.can_yield()
        if may_yield and source.chance(*give):
            act = ["yield"]
            hand.give()
        else:
            if barred:
                hand.seen.add("T13" if any(b[2] == "five" for b in barred) else "T14")
                if any(b[2] == "five" for b in barred) and any(b[2] == "closing" for b in barred):
                    hand.seen.add("T14")
            if hand.line.shut() and hand.line.row:
                hand.seen.add("T14 shut")
            path = [opening] if opening and not hand.line.row else choose(hand, source, greed)
            act = ["play"] + path
            before = None if hand.line.phone is None else hand.line.row[hand.line.phone][0]
            hand.play(path)
            assert_play(hand, path, before)
        turns.append(turn_record(hand, seat, legal, together, barred, may_yield, act))
    return turns


def shows(hand: Hand) -> list[str]:
    """What a hand shows, for a reader and for picking hands: rule ids and plain words."""
    why = hand.opener["why"] if hand.right is None or hand.opener["why"] != "given" else hand.right[1]
    out = [f"T3 {why}"] if hand.first else ["T4"]
    order = ["T5", "T8", "T8 both arms", "T11", "T12", "T12 three", "T13", "T14", "T14 shut", "T16", "T16 last", "T17", "T26"]
    out += [s for s in order if s in hand.seen]
    if hand.ending != "knockout":
        out.append({"finished": "T20", "blocked": "T21", "tied": "T22", "void": "T6"}[hand.ending])
        if hand.ending in ("blocked", "tied") and "reading 11" in hand.seen:
            out.append("reading 11")
        if any(h == ["0-0"] for h in hand.hands):
            out.append("T19 lone 0-0")
    return out


def hand_record(ident: str, table: str, deal: dict, first: bool, right, source: Source, greed=(1, 3), opening: str | None = None) -> tuple[dict, Hand]:
    hand = Hand(table, deal, first, right)
    turns = play_out(hand, source, give=(0, 1) if opening else (1, 3), greed=greed, opening=opening)
    record = {
        "id": ident,
        "table": table,
        "first": first,
        "right": None if right is None else {"seat": right[0], "why": right[1]},
        "deal": deal,
        "opener": hand.opener,
        "turns": turns,
        "end": hand.result(),
    }
    record["shows"] = shows(hand)
    return record, hand


def random_right(source: Source, table: str) -> tuple[int, str]:
    return source.below(SEATS[table]), source.pick(["finished", "blocker", "again"])


def make_hands() -> dict:
    deals = []
    source = Source(SEED * 10 + 1)
    for table in TABLES:
        wanted = {"stands": 1, "doubles": 1, "number": 1}
        while any(wanted.values()):
            deal = deal_from(source, table)
            why = thrown(deal["seats"])
            kind = "stands" if not why else ("doubles" if "doubles" in why[0] else "number")
            if wanted[kind]:
                wanted[kind] -= 1
                deals.append({"table": table, "deal": deal, "verdict": "stands" if not why else "thrown", "why": why})

    hands = []
    source = Source(SEED * 10 + 2)
    for table in TABLES:
        for first in (True, False):
            deal, _ = dealt(source, table)
            right = None if first else random_right(source, table)
            ident = f"{table}-{'first' if first else 'later'}"
            record, _ = hand_record(ident, table, deal, first, right, source)
            hands.append(record)

    # Hands picked for what they show, from a source of their own, the first found of each —
    # skipped when a hand already kept at that table shows it.
    wanted = {
        "two": ["T3 lowest_double", "T3 blank_double", "T3 lowest_tile", "T8 both arms", "T11", "T12", "T13", "T14", "T14 shut", "T16 last", "T21", "T22", "reading 11", "T19 lone 0-0", "T26"],
        "three": ["T3 lowest_double", "T12", "T13", "T14", "T14 shut", "T16 last", "T21", "T22"],
        "four": ["T12 three", "T13", "T14", "T14 shut", "T21", "T22", "T26"],
        "pairs": ["T6 later", "T5", "T13", "T14", "T21", "T22"],
    }
    first_only = {"T3 lowest_double", "T3 blank_double", "T3 lowest_tile"}
    later_only = {"T11", "T6 later", "T5"}
    source = Source(SEED * 10 + 3)
    for table in TABLES:
        for feature in wanted[table]:
            if any(feature in h["shows"] and h["table"] == table for h in hands):
                continue
            for _ in range(1, 400_001):
                deal, _ = dealt(source, table)
                if feature in ("T3 blank_double", "T3 lowest_tile"):
                    held = {t for s in deal["seats"] for t in s}
                    if "3-2" in held or any(f"{d}-{d}" in held for d in range(1, 7)):
                        continue
                    if (feature == "T3 lowest_tile") != ("0-0" not in held):
                        continue
                if feature == "T3 lowest_double" and any("3-2" in s for s in deal["seats"]):
                    continue
                if feature == "T11" and not any("5-5" in s for s in deal["seats"]):
                    continue
                first = feature in first_only or (feature not in later_only and source.chance(1, 2))
                right = None if first else random_right(source, table)
                if feature == "T11":
                    right = (next(s for s in range(SEATS[table]) if "5-5" in deal["seats"][s]), "finished")
                opening = None
                if feature == "T6 later":
                    # T6 by chance is rare: a deal in which the seat with the right holds a tile neither opponent answers, opened with it.
                    seat = right[0]
                    opponents = [(seat + 1) % 4, (seat + 3) % 4]
                    unanswered = [t for t in deal["seats"][seat]
                                  if not any(set(numbers(t)) & set(numbers(u)) for o in opponents for u in deal["seats"][o])]
                    if not unanswered:
                        continue
                    opening = unanswered[0]
                greed = (2, 3) if feature in ("T26", "T12 three", "T8 both arms") else (1, 3)
                record, hand = hand_record(f"{table}-{feature}", table, deal, first, right, source, greed, opening)
                found = record["shows"]
                if feature == "T6 later":
                    hit = "T6" in found and "T4" in found
                elif feature == "T5":
                    hit = "T5" in found and hand.ending != "void"
                else:
                    hit = feature in found
                if hit:
                    record["id"] = f"{table}-{feature.replace(' ', '-').replace('_', '-').lower()}"
                    hands.append(record)
                    break
            else:
                raise SystemExit(f"no hand at {table} shows {feature}")
    return {"about": ABOUT, "seed": SEED, "deals": deals, "hands": hands}


def random_event(source: Source, sides: int) -> dict:
    """An account's input: a play's points, a `5-5` opening, or a hand's result."""
    roll = source.below(100)
    if roll < 55:
        points = 35 if source.chance(1, 120) else 5 * (1 + source.below(6))
        return {"scored": {"side": source.below(sides), "points": points, "held": False}}
    if roll < 58:
        return {"scored": {"side": source.below(sides), "points": 10, "held": True}}
    if roll < 64:
        return {"hand": {"ending": "tied", "winner": None, "gain": 0, "pot": 5 * (2 + source.below(14))}}
    if roll < 66:
        return {"hand": {"ending": "void", "winner": None, "gain": 0, "pot": 0}}
    ending = "finished" if source.chance(3, 4) else "blocked"
    return {"hand": {"ending": ending, "winner": source.below(sides), "gain": 5 * (1 + source.below(12)), "pot": 0}}


def fold(tally: Tally, event: dict) -> dict:
    if "scored" in event:
        s = event["scored"]
        written, kept = tally.scored(s["side"], s["points"], s["held"])
        snap = tally.snapshot()
        snap["written"], snap["kept"] = written, kept
        return snap
    return tally.snapshot(tally.after(event["hand"]))


def account_shows(events: list[dict], after: list[dict]) -> set[str]:
    out = set()
    for i, (event, snap) in enumerate(zip(events, after)):
        before = after[i - 1] if i else None
        for line in snap["lines"]:
            out.add(line["line"])
            if line["line"] == "capped":
                hand = event["hand"]
                if hand["gain"] and not any(l["line"] == "gained" for l in snap["lines"]):
                    out.add("capped bonus")
                if before and before["bank"] and not any(l["line"] == "bank_taken" for l in snap["lines"]):
                    out.add("capped pot")
        if "scored" in event and event["scored"]["held"] and snap["kept"]:
            out.add("capped opening")
        if snap["ending"] == "knockout":
            out.add("knockout")
        if snap["double"]:
            out.add("double")
        if "hand" in event and not snap["over"] and max(s["balance"] for s in snap["sides"]) >= TARGET:
            top = max(s["balance"] for s in snap["sides"])
            if event["hand"]["ending"] == "finished" and [s["balance"] for s in snap["sides"]].count(top) > 1:
                out.add("shared lead past 365")
            elif event["hand"]["ending"] != "finished":
                out.add("past 365, not finished")
    return out


def make_account() -> dict:
    source = Source(SEED * 10 + 4)
    sequences = []
    every = {"gained", "bank_added", "bank_taken", "capped", "capped bonus", "capped pot", "capped opening",
             "knockout", "double", "shared lead past 365", "past 365, not finished"}
    for sides, count in ((2, 3), (3, 2), (4, 2)):
        for k in range(count):
            tally = Tally(sides)
            events, after = [], []
            while not tally.over:
                event = random_event(source, sides)
                events.append(event)
                after.append(fold(tally, event))
                assert len(events) < 400
            sequences.append({"id": f"sides-{sides}-{k + 1}", "sides": sides, "events": events, "after": after})
    seen = set().union(*(account_shows(s["events"], s["after"]) for s in sequences))
    # Then the first sequence of two sides that shows each feature still missing.
    for feature in sorted(every - seen):
        for _ in range(100_000):
            tally = Tally(2)
            events, after = [], []
            while not tally.over:
                event = random_event(source, 2)
                events.append(event)
                after.append(fold(tally, event))
            if feature in account_shows(events, after):
                sequences.append({"id": f"sides-2-{feature.replace(' ', '-').replace(',', '')}", "sides": 2, "events": events, "after": after})
                seen |= account_shows(events, after)
                break
        else:
            raise SystemExit(f"no account sequence shows {feature}")
    assert every <= seen, every - seen
    return {"about": ABOUT, "seed": SEED, "sequences": sequences}


def make_games() -> dict:
    source = Source(SEED * 10 + 5)
    games = []
    for table in TABLES:
        for k in range(2):
            games.append(play_game(f"{table}-{k + 1}", table, source))
    # Then games picked for what they show, from a source of their own.
    source = Source(SEED * 10 + 6)
    for feature in ("knockout", "past 365", "double"):
        for attempt in range(4000):
            table = TABLES[attempt % len(TABLES)]
            game = play_game(f"{table}-{feature.replace(' ', '-')}", table, source, greed=(3, 4))
            if (feature == "knockout" and game["ending"] == "knockout") or (feature == "past 365" and game["past"]) \
                    or (feature == "double" and game["ending"] == "target" and game["double"]):
                games.append(game)
                break
        else:
            raise SystemExit(f"no game shows {feature}")
    for game in games:
        del game["past"]
    return {"about": ABOUT, "seed": SEED, "games": games}


def play_game(ident: str, table: str, source: Source, greed=(1, 2)) -> dict:
    tally = Tally(side_count(table))
    right = None
    hands = []
    past = False
    while not tally.over:
        deal, tries = dealt(source, table)
        first = not hands
        hand = Hand(table, deal, first, right)
        acts, points, written = [], [], []
        while hand.ending is None:
            if hand.can_yield() and source.chance(1, 3):
                hand.give()
                acts.append(["yield"])
                written.append(0)
            else:
                path = choose(hand, source, greed)
                seat = hand.turn
                before = None if hand.line.phone is None else hand.line.row[hand.line.phone][0]
                hand.play(path)
                assert_play(hand, path, before)
                acts.append(["play"] + path)
                if hand.points:
                    w, _ = tally.scored(side_of(table, seat), hand.points, hand.held)
                    written.append(w)
                else:
                    written.append(0)
            points.append(hand.points)
            if tally.over:
                break
        record = {
            "hand": len(hands) + 1,
            "thrown": [t["why"] for t in tries],
            "deal": deal,
            "first": first,
            "right": None if right is None else {"seat": right[0], "why": right[1]},
            "opener": hand.opener,
            "acts": acts,
            "points": points,
            "written": written,
        }
        if hand.ending == "knockout":
            record["end"] = hand.result()
            record["account"] = tally.snapshot()
        else:
            end = hand.result()
            lines = tally.after(hand.tally_result())
            if tally.over:
                end["next"] = None  # no hand follows a game's last, so nobody opens it
            end["line"] = hand.line.record()
            record["end"] = end
            record["account"] = tally.snapshot(lines)
            if not tally.over and max(tally.balances) >= TARGET:
                past = True
            nxt = end["next"]
            right = None if nxt is None else (nxt["seat"], nxt["why"])
        hands.append(record)
        assert len(hands) < 120
    return {
        "game": ident,
        "table": table,
        "hands": hands,
        "winner": tally.winner,
        "double": tally.double,
        "ending": tally.ending,
        "past": past,
    }


# --------------------------------------------------------------------------
# Replaying the hand-written files.
# --------------------------------------------------------------------------


def act_on(hand: Hand, act: list) -> None:
    if act[0] == "yield" and len(act) == 1:
        hand.give()
    elif act[0] == "play":
        hand.play(list(act[1:]))
    else:
        raise Illegal(str(act))


def same(a, b) -> bool:
    return json.dumps(a, sort_keys=True) == json.dumps(b, sort_keys=True)


def snapshot(hand: Hand) -> dict:
    over = hand.ending is not None
    legal, barred = (None, None) if over else hand.options(hand.turn)
    state = {
        "turn": hand.turn,
        "legal": legal,
        "together": None if over else hand.together(hand.turn),
        "barred": barred,
        "may_yield": hand.can_yield(),
        "opener": dict(hand.opener),
        "then": list(hand.then),
        "points": hand.points,
        "held": hand.held,
        "boneyard": len(hand.boneyard),
        "shut": hand.line.shut(),
        "hands": [list(h) for h in hand.hands],
        "end": hand.result() if over else None,
    }
    state.update(hand.line.record())
    return state


AS_SETS = ("legal", "together", "barred")


def check_hand_case(case: dict) -> list[str]:
    errors = []
    right = case.get("right")
    hand = Hand(case["table"], case["deal"], case.get("first", True), None if right is None else (right["seat"], right["why"]))
    states = {0: snapshot(hand)}
    hands = {0: copy.deepcopy(hand)}
    for index, act in enumerate(case["acts"]):
        try:
            act_on(hand, act)
        except Illegal as e:
            errors.append(f"act {index + 1} {act} refused ({e})")
            return errors
        states[index + 1] = snapshot(hand)
        hands[index + 1] = copy.deepcopy(hand)
    for check in case["checks"]:
        state = states[check["after"]]
        for key, want in check.items():
            if key == "after":
                continue
            if key == "refused":
                for act in want:
                    trial = copy.deepcopy(hands[check["after"]])
                    try:
                        act_on(trial, act)
                        errors.append(f"after {check['after']}: {act} was taken, the case says it is refused")
                    except Illegal:
                        pass
                continue
            got = state.get(key)
            if key in AS_SETS:
                got = sorted(json.dumps(x) for x in (got or []))
                want = sorted(json.dumps(x) for x in want)
            if key == "end" and got is not None:
                got = {k: v for k, v in got.items() if k in want}
            if not same(got, want):
                errors.append(f"after {check['after']}: {key} is {json.dumps(got, ensure_ascii=False)}, the case says {json.dumps(want, ensure_ascii=False)}")
    return errors


def check_account_case(case: dict) -> list[str]:
    errors = []
    tally = Tally(case["sides"])
    for index, (event, want) in enumerate(zip(case["events"], case["after"])):
        got = fold(tally, event)
        got = {k: v for k, v in got.items() if k in want}
        if not same(got, want):
            errors.append(f"after event {index + 1}: {json.dumps(got, ensure_ascii=False)} — the case says {json.dumps(want, ensure_ascii=False)}")
    return errors


def check_cases(path: Path) -> int:
    data = json.loads(path.read_text())
    failed = 0
    rules = set()
    readings: set[int] = set()
    for case in data["cases"]:
        kind = case["kind"]
        errors: list[str] = []
        if kind == "tiles":
            if case["tiles"] != TILES:
                errors.append("tiles")
            if case["pips"] != [pips(t) for t in TILES]:
                errors.append("pips")
            if case["doubles"] != [t for t in TILES if is_double(t)]:
                errors.append("doubles")
            if case["total"] != sum(pips(t) for t in TILES):
                errors.append("total")
        elif kind == "tables":
            for t in case["tables"]:
                want = {
                    "table": t["table"],
                    "seats": SEATS[t["table"]],
                    "hand": 7,
                    "boneyard": 28 - 7 * SEATS[t["table"]],
                    "sides": [seats_of(t["table"], s) for s in range(side_count(t["table"]))],
                }
                if not same(t, want):
                    errors.append(f"{t['table']}: {want}")
        elif kind == "deal":
            why = thrown(case["deal"]["seats"])
            verdict = "thrown" if why else "stands"
            if verdict != case["verdict"] or not same(why, case["why"]):
                errors.append(f"verdict {verdict} {why}")
        elif kind == "deals":
            used = next((i for i, d in enumerate(case["tries"]) if not thrown(d["seats"])), None)
            if used != case["used"]:
                errors.append(f"used try {used}")
        elif kind == "rounding":
            for raw, want in case["pairs"]:
                if up_to_five(raw) != want:
                    errors.append(f"{raw} rounds to {up_to_five(raw)}, the case says {want}")
        elif kind == "hand":
            errors = check_hand_case(case)
        elif kind == "account":
            errors = check_account_case(case)
        else:
            errors.append(f"unknown kind {kind}")
        rules.add(case["rule"])
        if case.get("reading"):
            readings.add(case["reading"])
        if errors:
            failed += 1
            print(f"cases.json · {case['rule']} · {case['name']}:", file=sys.stderr)
            for e in errors:
                print(f"    {e}", file=sys.stderr)
    named = [f"ADR 039 T{n}" for n in range(1, 29)] + ["ADR 039 decision 9", "ADR 039 decision 10"]
    missing = [r for r in named if r not in rules]
    unread = [n for n in range(1, 22) if n not in readings]
    count = sum(1 for c in data["cases"] if c.get("reading"))
    print(f"cases.json: {len(data['cases'])} cases, {count} of them readings, {failed} differ; "
          f"rules without a case: {missing or 'none'}; rows of decision 5 without one: {unread or 'none'}", file=sys.stderr)
    return failed + len(missing) + len(unread)


def check_study(path: Path) -> int:
    """
    Each hand: its set deal through the judge, row by row. A row is a play
    `{"frame", "seat", "path", "sum", "points"}` — its seat must be the seat
    to move, its path one the judge takes, and the sum and points the
    frames' — or a draw `{"frame", "seat", "drew"}`, which must be what
    followed by itself. Then the hand's end, and the score after it.
    """
    data = json.loads(path.read_text())
    differences = 0
    replayed = 0
    plays = 0
    for game in data["games"]:
        table = game["table"]
        tally = Tally(side_count(table))
        tally.balances = list(game["from"])
        right = None if game.get("right") is None else (game["right"]["seat"], game["right"]["why"])
        for h in game["hands"]:
            notes = []
            hand = Hand(table, h["deal"], h.get("first", False), right if not h.get("first", False) else None)
            if "opener" in h and hand.opener != h["opener"]:
                notes.append(f"opener: the study {h['opener']}, the oracle {hand.opener}")
            draws: list[list] = []
            for row in h["rows"]:
                if row.get("unseen"):
                    # A play the frames do not show, set by the case so the hand reaches what they do;
                    # the score the frames show first already holds whatever it wrote.
                    if hand.turn != row["seat"]:
                        notes.append(f"unseen row {row}: the oracle's seat to move is {hand.turn}")
                        break
                    try:
                        hand.play(row["path"])
                    except Illegal as e:
                        notes.append(f"unseen row {row}: refused ({e})")
                        break
                    draws = [[e["seat"], len(e["drew"])] for e in hand.then if e["drew"]]
                    continue
                where = row.get("frame", row.get("frames"))
                if "drew" in row:
                    if not draws or draws[0] != [row["seat"], row["drew"]]:
                        notes.append(f"frame {where}: the study has seat {row['seat']} draw {row['drew']}, the oracle {draws[:1] or 'no draw'}")
                        break
                    draws.pop(0)
                    continue
                if draws:
                    notes.append(f"frame {where}: the oracle draws {draws} first")
                    break
                if hand.turn != row["seat"]:
                    notes.append(f"frame {row['frame']}: the oracle's seat to move is {hand.turn}")
                    break
                try:
                    hand.play(row["path"])
                except Illegal as e:
                    notes.append(f"frame {row['frame']}: {row['path']} refused ({e})")
                    break
                plays += 1
                if "sum" in row and hand.line.sum() != row["sum"]:
                    notes.append(f"frame {row['frame']}: the ends' sum is {hand.line.sum()} by the oracle, {row['sum']} in the frames")
                if hand.points != row.get("points", 0):
                    notes.append(f"frame {row['frame']}: the play scores {hand.points} by the oracle, {row.get('points', 0)} in the frames")
                if hand.points:
                    tally.scored(side_of(table, row["seat"]), hand.points, hand.held)
                draws = [[e["seat"], len(e["drew"])] for e in hand.then if e["drew"]]
            if not notes:
                end = h.get("end")
                if draws and end is not None:
                    notes.append(f"the oracle draws {draws} that the study does not")
                if end is None:
                    if hand.ending is not None:
                        notes.append(f"the hand ended ({hand.ending}) where the frames stop")
                    want = h.get("score")
                    if want is not None and tally.balances != want:
                        notes.append(f"score: the frames {want}, the oracle {tally.balances}")
                elif hand.ending is None:
                    notes.append("the hand is not over after its rows")
                else:
                    res = hand.result()
                    tally.after(hand.tally_result())
                    got = {"ending": res["ending"], "by": res["by"], "gain": res["gain"], "score": tally.balances}
                    for key, value in got.items():
                        if key in end and end[key] != value:
                            notes.append(f"{key}: the frames {end[key]}, the oracle {value}")
                    nxt = res["next"]
                    right = None if nxt is None else (nxt["seat"], nxt["why"])
            replayed += 1
            if notes:
                differences += 1
                print(f"study.json · {h['id']}:", file=sys.stderr)
                for n in notes:
                    print(f"    {n}", file=sys.stderr)
    print(f"study.json: {replayed} hands replayed, {plays} plays seen, {differences} differ", file=sys.stderr)
    return differences


# --------------------------------------------------------------------------


def write(path: Path, data: dict, *lists: str) -> None:
    """JSON with one entry of each named list on a line, so a diff shows what changed."""
    def compact(value) -> str:
        return json.dumps(value, ensure_ascii=False, separators=(", ", ": "))

    lines = ["{"]
    keys = list(data)
    for index, key in enumerate(keys):
        comma = "," if index < len(keys) - 1 else ""
        if key in lists:
            items = data[key]
            lines.append(f"    {json.dumps(key)}: [")
            for position, item in enumerate(items):
                lines.append(f"        {compact(item)}{',' if position < len(items) - 1 else ''}")
            lines.append(f"    ]{comma}")
        else:
            lines.append(f"    {json.dumps(key)}: {compact(data[key])}{comma}")
    lines.append("}")
    path.write_text("\n".join(lines) + "\n")
    print(f"{path}: {path.stat().st_size / 1024:.1f} KB", file=sys.stderr)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--out", default=str(OUT), help="where the generated fixtures go (default: tests/Fixtures/rooms/domino365)")
    parser.add_argument("--check", action="store_true", help="only replay cases.json and study.json")
    args = parser.parse_args()

    if not args.check:
        out = Path(args.out)
        out.mkdir(parents=True, exist_ok=True)
        write(out / "hands.json", make_hands(), "deals", "hands")
        write(out / "account.json", make_account(), "sequences")
        write(out / "games.json", make_games(), "games")

    failed = 0
    if CASES.exists():
        failed += check_cases(CASES)
    if STUDY.exists():
        failed += check_study(STUDY)
    if failed:
        raise SystemExit(1)


if __name__ == "__main__":
    main()
