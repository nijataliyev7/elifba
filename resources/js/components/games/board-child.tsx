import { ChevronsUpDown } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { studentAvatars } from '@/components/games/student-grid';
import { StudentPickerDialog } from '@/components/games/student-picker-dialog';
import { StudentAvatar } from '@/components/students/student-avatar';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { BoardChild as BoardChildProps } from '@/types';

/** What lets the chip change who plays: the parent's children and the choice. */
export type ChooseChild = {
    family: BoardChildProps[];
    disabled?: boolean;
    onChoose: (childId: string) => void;
};

type Props = {
    /** The child at the board now. */
    child: BoardChildProps;
    /** The pack's accent on the board; none on the phone, which uses the tokens. */
    accent?: string;
    /** The round on the board was just solved: the avatar hops for joy. */
    celebrating?: boolean;
    /** On the board: on a phone held sideways only the avatar is drawn, so the canvas takes the footer's room. */
    slim?: boolean;
    /** With more than one child: the chip is a button that opens «Kim oynayır?». */
    choose?: ChooseChild;
    className?: string;
};

/**
 * Who is at a home board (architecture §4 "At home"), in place of the
 * class's grid and «Növbəti»: the child the game was set up for, until the
 * parent names another of their children (ADR 011 as amended 2026-12-05).
 * With one child there is nothing to choose and it is not a button; with
 * more it opens «Kim oynayır?» (`ChildPicker`), as the class's student
 * button opens its grid — never «Bütün sinif», never «Püşk», never stars.
 */
export function BoardChild({
    child,
    accent,
    celebrating = false,
    slim = false,
    choose,
    className,
}: Props) {
    const { t } = useTranslation();
    const chip = cn(
        'flex min-w-0 items-center gap-3 rounded-2xl border-2 px-3 py-2 max-lg:gap-2 max-lg:px-2 max-lg:py-1',
        accent === undefined ? 'bg-card' : 'bg-white shadow-xs',
        slim && 'squat:rounded-full squat:p-0.5',
        className,
    );
    const style = accent === undefined ? undefined : { borderColor: accent };
    const body = (
        <>
            <StudentAvatar
                avatar={child.avatar.key}
                avatars={studentAvatars([child])}
                initial={child.display_name.slice(0, 1)}
                className={cn(
                    'size-14 text-xl max-lg:size-10 max-lg:text-base',
                    celebrating && 'motion-safe:animate-bounce',
                )}
            />
            <span className={cn('min-w-0', slim && 'squat:sr-only')}>
                <span
                    className={cn(
                        'block text-sm font-medium max-lg:text-xs',
                        accent === undefined
                            ? 'text-muted-foreground'
                            : 'text-neutral-500',
                    )}
                >
                    {t('games.board.playing')}
                </span>
                <span className="block max-w-[28ch] truncate font-board text-2xl font-bold max-lg:max-w-[14ch] max-lg:text-lg">
                    {child.display_name}
                </span>
            </span>
        </>
    );

    if (choose === undefined) {
        return (
            <p className={chip} style={style} data-test="board-child">
                {body}
            </p>
        );
    }

    return (
        <ChildPicker
            family={choose.family}
            childId={child.id}
            accent={accent}
            onChoose={choose.onChoose}
            trigger={
                <button
                    type="button"
                    disabled={choose.disabled}
                    aria-label={t('games.board.who_plays.title')}
                    className={cn(
                        chip,
                        'relative text-left transition-colors disabled:opacity-60',
                        accent === undefined
                            ? 'hover:bg-accent'
                            : 'hover:bg-neutral-50',
                        // The footer lets taps through to the board on a phone held sideways; this one is taken.
                        slim && 'squat:pointer-events-auto',
                    )}
                    style={style}
                    data-test="board-child"
                >
                    {body}
                    <ChevronsUpDown
                        aria-hidden
                        className={cn(
                            'size-5 shrink-0 opacity-60 max-lg:size-4',
                            slim && 'squat:hidden',
                        )}
                    />
                    {/* Sideways on a phone only the avatar is left: the mark says it can be changed. */}
                    {slim && (
                        <span
                            aria-hidden
                            className="absolute -top-1 -right-1 hidden size-5 items-center justify-center rounded-full border bg-white text-neutral-700 shadow-xs squat:flex"
                        >
                            <ChevronsUpDown className="size-3" />
                        </span>
                    )}
                </button>
            }
        />
    );
}

/**
 * «Kim oynayır?» at home: the class's own picker (`StudentPickerDialog`)
 * over the parent's children, in the parent's order — a name and an avatar
 * each. The board, its start screen and the phone's remote open this one.
 */
export function ChildPicker({
    family,
    childId,
    accent,
    onChoose,
    trigger,
}: {
    family: BoardChildProps[];
    childId: string;
    accent?: string;
    onChoose: (childId: string) => void;
    trigger: ReactNode;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <StudentPickerDialog
            open={open}
            onOpenChange={setOpen}
            title={t('games.board.who_plays.title')}
            description={t('games.board.choose_child_description')}
            students={family}
            studentId={childId}
            accent={accent}
            family
            addTo={null}
            onChoose={(id) => {
                if (id !== null) {
                    onChoose(id);
                }

                setOpen(false);
            }}
            trigger={trigger}
            data-test="who-plays-child"
        />
    );
}
