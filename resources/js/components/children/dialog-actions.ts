/**
 * The buttons of a child's dialog (docs/frontend.md rule 12): the name and
 * thirty avatars are taller than a phone, so the footer sticks to the
 * dialog's bottom edge and «Əlavə et» / «Yadda saxla» is in view from the
 * first moment, side by side below `sm`. It cancels the dialog's own
 * padding (`p-6`) to reach the edges: a sticky box is held inside the
 * scroller's content box, so `-bottom-6` takes it down to the edge.
 */
export const DIALOG_ACTIONS =
    'sticky -bottom-6 -mx-6 -mb-6 flex-row gap-2 border-t bg-background px-6 py-3 max-sm:[&>*]:flex-1';
