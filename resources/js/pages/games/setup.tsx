import { Head, setLayoutProps } from '@inertiajs/react';
import { WhoPlays } from '@/components/children/who-plays';
import { GameCatalog } from '@/components/games/game-catalog';
import { useTranslation } from '@/hooks/use-translation';
import { index as classesIndex, show as showClass } from '@/routes/classes';
import {
    create as createClassGame,
    mode as classMode,
    store as storeClassGame,
} from '@/routes/classes/games';
import { play, show as showChild } from '@/routes/children';
import {
    mode as childMode,
    store as storeChildGame,
} from '@/routes/children/games';
import type { GameSetupProps } from '@/types';

/** The page's padding, cancelled by a row that scrolls to its edges. */
const BLEED = '-mx-4 px-4 scroll-px-4 md:-mx-6 md:px-6 md:scroll-px-6';

/**
 * «Yeni oyun» (docs/architecture.md §2, "Game setup"; docs/frontend.md
 * rule 13) for a class or for a parent's child (ADR 011): the catalog of
 * ready games (`GameCatalog`), started through `StartGame`; a started game
 * opens on the board. «Dəyiş» leads to the learned letters on the class's
 * or the child's page. A class's catalog has «Sözlərim» (`myWords`, loaded
 * when it opens); a child's has none.
 *
 * A child's page is the parent area's home, «Oyna» (ADR 011 as amended
 * 2026-12-05): no breadcrumb trail above it, and «Kim oynayır?» (`WhoPlays`)
 * on top, where a tap opens another child's games. Its heading, «Yeni oyun:
 * :name», is for screen readers: the marked child says it to the eye.
 */
export default function GameSetup({
    schoolClass,
    child,
    myWords,
    family = [],
    avatars = [],
    limits,
    ...setup
}: GameSetupProps) {
    const { t } = useTranslation();

    setLayoutProps({
        breadcrumbs:
            child !== null
                ? [{ title: 'nav.play', href: play() }]
                : [
                      { title: 'nav.classes', href: classesIndex() },
                      {
                          title: 'classes.show.breadcrumb',
                          label: schoolClass?.name,
                          href: showClass(schoolClass?.id ?? ''),
                      },
                      {
                          title: 'games.setup.title',
                          href: createClassGame(schoolClass?.id ?? ''),
                      },
                  ],
    });

    return (
        <>
            <Head title={t('games.setup.title')} />

            <div className="mx-auto flex w-full max-w-[1072px] flex-col gap-3 p-4 md:p-6">
                <h1
                    className={
                        child !== null
                            ? 'sr-only'
                            : 'text-2xl font-bold tracking-tight'
                    }
                >
                    {child !== null
                        ? t('games.setup.child_title', {
                              name: child.display_name,
                          })
                        : t('games.setup.title')}
                </h1>

                {child !== null && (
                    <WhoPlays
                        family={family}
                        childId={child.id}
                        avatars={avatars}
                        max={limits?.max ?? family.length}
                        bleed={BLEED}
                    />
                )}

                <GameCatalog
                    {...setup}
                    home={child !== null}
                    words={
                        child !== null
                            ? null
                            : { list: myWords, reload: ['options', 'cards'] }
                    }
                    name={child?.display_name ?? schoolClass?.name ?? ''}
                    bleed={BLEED}
                    lettersHref={
                        child !== null
                            ? `${showChild.url(child.id)}#learned-letters`
                            : `${showClass.url(schoolClass?.id ?? '')}#learned-letters`
                    }
                    modeUrl={
                        child !== null
                            ? childMode.url(child.id)
                            : classMode.url(schoolClass?.id ?? '')
                    }
                    form={
                        child !== null
                            ? storeChildGame.form(child.id)
                            : storeClassGame.form(schoolClass?.id ?? '')
                    }
                />
            </div>
        </>
    );
}
