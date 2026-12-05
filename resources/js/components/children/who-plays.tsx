import { Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { AddChildDialog } from '@/components/children/add-child-dialog';
import { StudentAvatar } from '@/components/students/student-avatar';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { create as createChildGame } from '@/routes/children/games';
import type { Avatar, SetupChild } from '@/types';

type Props = {
    /** The parent's children, in the parent's own order. */
    family: SetupChild[];
    /** Whose games the page shows. */
    childId: string;
    avatars: Avatar[];
    /** `elifba.children.max`: «+» goes at the limit. */
    max: number;
    /** The page's own edge classes, so the row scrolls under them (`GameCatalog`'s `bleed`). */
    bleed: string;
};

/**
 * «Kim oynayır?» at the top of the parent area's home (docs/frontend.md
 * rule 12, ADR 011 as amended 2026-12-05): the parent's children in their
 * own order, a first name and an avatar each — never stars, never a place —
 * with the one whose games the page shows marked. A tap opens another
 * child's games: their mode, their learned letters, their remembered
 * choices. «+» is `AddChildDialog`, the one way a child is added. The row
 * scrolls sideways inside itself; a name is never cut.
 */
export function WhoPlays({ family, childId, avatars, max, bleed }: Props) {
    const { t } = useTranslation();

    return (
        <nav aria-label={t('games.setup.who')} className="flex flex-col gap-2">
            <p
                aria-hidden
                className="text-sm font-medium text-muted-foreground"
            >
                {t('games.setup.who')}
            </p>
            <div
                className={cn(
                    '-my-1 flex [scrollbar-width:none] items-center gap-2 overflow-x-auto py-1 [&::-webkit-scrollbar]:hidden',
                    bleed,
                )}
            >
                {family.map((child) => {
                    const current = child.id === childId;

                    return (
                        <Link
                            key={child.id}
                            href={createChildGame(child.id)}
                            aria-current={current ? 'true' : undefined}
                            data-test="who-plays"
                            className={cn(
                                'inline-flex h-12 shrink-0 items-center gap-2 rounded-full border py-1 pr-4 pl-1.5 text-[15px] font-semibold whitespace-nowrap outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                                current
                                    ? 'border-primary bg-primary text-primary-foreground'
                                    : 'bg-background hover:bg-accent',
                            )}
                        >
                            <StudentAvatar
                                avatar={child.avatar}
                                avatars={avatars}
                                initial={child.display_name.charAt(0)}
                                className="size-9 text-base"
                            />
                            {child.display_name}
                        </Link>
                    );
                })}
                {family.length < max && (
                    <AddChildDialog
                        avatars={avatars}
                        used={family.map((child) => child.avatar)}
                        trigger={
                            <button
                                type="button"
                                aria-label={t('children.add.title')}
                                title={t('children.add.title')}
                                data-test="who-plays-add"
                                className="grid size-12 shrink-0 place-items-center rounded-full border border-dashed text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            >
                                <Plus aria-hidden className="size-5" />
                            </button>
                        }
                    />
                )}
            </div>
        </nav>
    );
}
