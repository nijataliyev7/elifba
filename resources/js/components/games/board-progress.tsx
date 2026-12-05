import { Flame, Star } from 'lucide-react';
import type { RoundStep } from '@/game/engine';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

type Props = {
    index: number;
    total: number;
    steps: readonly RoundStep[];
    streak: number;
    accent: string;
};

/**
 * Three or more rounds in a row solved on the first try. A badge that comes
 * and goes must not move the board (docs/frontend.md §6): from `3xl` it has
 * room in the header, below it stands in the footer beside who plays, and
 * on a phone held sideways (`slim`) it is the flame and the number on the
 * avatar's corner, its words kept for screen readers.
 */
export function StreakBadge({
    streak,
    slim = false,
    className,
}: {
    streak: number;
    slim?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();

    if (streak < 3) {
        return null;
    }

    return (
        <span
            className={cn(
                'inline-flex shrink-0 items-center gap-1 rounded-full border-2 border-amber-400 bg-amber-50 px-2.5 py-0.5 text-sm font-bold whitespace-nowrap text-amber-900 shadow-xs max-lg:px-2 max-lg:text-xs',
                slim &&
                    'squat:absolute squat:-top-2 squat:left-7 squat:gap-0.5 squat:px-1.5 squat:py-0 squat:tabular-nums',
                className,
            )}
            data-test="board-streak"
        >
            <Flame
                className="size-4 shrink-0 fill-amber-500 text-amber-600"
                aria-hidden
            />
            <span className={cn(slim && 'squat:sr-only')}>
                {t('games.board.streak', { count: streak })}
            </span>
            {slim && (
                <span aria-hidden className="hidden squat:inline">
                    {streak}
                </span>
            )}
        </span>
    );
}

/**
 * Where the game stands in the board's header: the round count, from `lg`
 * a visual strip of stars and dots for the rounds — below it the question
 * needs their room — and from `3xl` the streak badge (`StreakBadge`). On a
 * phone held sideways the count stands in the footer (`RoundCount`), so
 * the header's row is the question's.
 */
export function BoardProgress({ index, total, steps, streak, accent }: Props) {
    const { t } = useTranslation();

    return (
        <div className="flex items-center gap-3 max-lg:mr-auto max-lg:gap-2">
            <StreakBadge streak={streak} className="max-3xl:hidden" />

            {steps.length > 0 && steps.length <= 15 && (
                <span
                    aria-hidden
                    className="hidden items-center gap-1.5 lg:flex"
                    data-test="board-steps"
                >
                    {steps.map((step, at) =>
                        step === 'flawless' ? (
                            <Star
                                key={at}
                                className="size-4 fill-amber-400 text-amber-500"
                            />
                        ) : step === 'solved' ? (
                            <span
                                key={at}
                                className="size-3 rounded-full"
                                style={{ backgroundColor: accent }}
                            />
                        ) : step === 'skipped' ? (
                            <span
                                key={at}
                                className="h-1.5 w-3 rounded-full bg-neutral-300"
                            />
                        ) : step === 'current' ? (
                            <span
                                key={at}
                                className="size-3.5 rounded-full border-[3px] bg-white"
                                style={{ borderColor: accent }}
                            />
                        ) : (
                            <span
                                key={at}
                                className="size-2.5 rounded-full bg-neutral-300/70"
                            />
                        ),
                    )}
                </span>
            )}

            <p className="text-lg font-semibold tabular-nums max-lg:text-sm max-lg:whitespace-nowrap squat:hidden">
                {t('games.board.round', {
                    index: index + 1,
                    total,
                })}
            </p>
        </div>
    );
}

/**
 * The round count in the footer of a phone held sideways: the two numbers
 * in the corner beside the board, the words kept for screen readers.
 */
export function RoundCount({ index, total }: { index: number; total: number }) {
    const { t } = useTranslation();

    return (
        <p
            className="ml-auto hidden shrink-0 rounded-full border border-neutral-300 bg-white/90 px-2 py-0.5 text-xs font-semibold whitespace-nowrap tabular-nums shadow-xs squat:block"
            data-test="board-round"
        >
            <span className="sr-only">
                {t('games.board.round', { index: index + 1, total })}
            </span>
            <span aria-hidden>
                {index + 1} / {total}
            </span>
        </p>
    );
}
