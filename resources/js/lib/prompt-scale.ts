/**
 * How much smaller the board's prompt card writes a long target
 * (docs/frontend.md §6): the card stands in one row with the question and
 * the header's controls, so a long word gives up size and the question
 * keeps its room — the header never grows, wraps or covers the question,
 * whatever the word. A letter and a short word are written whole size.
 */
export function promptScale(show: string): number {
    const length = Array.from(show).length;

    if (length <= 5) {
        return 1;
    }

    if (length <= 7) {
        return 0.85;
    }

    if (length <= 9) {
        return 0.7;
    }

    return 0.58;
}
