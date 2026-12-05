import { router, usePage } from '@inertiajs/react';
import { Check, ChevronsUpDown, Plus } from 'lucide-react';
import { useRef, useState } from 'react';
import { AddRoleForm } from '@/components/app/add-role-form';
import { roleIcons } from '@/components/app/roles';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { useIsMobile } from '@/hooks/use-mobile';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { useTranslation } from '@/hooks/use-translation';
import { roleSwitch, switchesTo } from '@/lib/role-switcher';
import { cn } from '@/lib/utils';
import { update as updateArea } from '@/routes/area';
import type { Role } from '@/types';

/**
 * A role's soft tone on its icon box, so the role in use is known by its
 * colour too. A look, not a meaning: the chart tokens that are neither
 * red nor green in either theme, so never right's or wrong's colour, and
 * never a person's.
 */
const ROLE_TONES: Record<Role, string> = {
    teacher: 'bg-chart-3/15 text-foreground',
    parent: 'bg-chart-4/15 text-foreground',
    player: 'bg-chart-1/15 text-foreground',
};

/** The icon box's sizes: the header's chip, the menu's row, the sheet's row. */
const BOX_SIZES = {
    chip: { box: 'size-7', icon: 'size-4' },
    menu: { box: 'size-8', icon: 'size-4' },
    sheet: { box: 'size-10', icon: 'size-5' },
} as const;

type BoxSize = keyof typeof BOX_SIZES;

/** A role's icon in its tone; dashed and toneless for a role not held yet. */
function RoleBox({
    role,
    size,
    held = true,
}: {
    role: Role;
    size: BoxSize;
    held?: boolean;
}) {
    const Icon = roleIcons[role];
    const dimensions = BOX_SIZES[size];

    return (
        <span
            aria-hidden="true"
            className={cn(
                'grid shrink-0 place-items-center rounded-md',
                held
                    ? ROLE_TONES[role]
                    : 'border border-dashed border-border text-muted-foreground',
                dimensions.box,
            )}
        >
            <Icon className={dimensions.icon} />
        </span>
    );
}

/**
 * The chip's text. It shows on a phone too — the icon alone did not say
 * which role is in use. The width is narrow there, so the name is cut
 * sooner; the block shrinks (`min-w-0`) and the header never overflows.
 */
function RoleChipLabel({ role }: { role: Role }) {
    const { t } = useTranslation();

    return (
        <span className="flex max-w-[6.5rem] min-w-0 flex-col items-start text-left leading-tight sm:max-w-[9rem] md:max-w-[11rem]">
            <span className="text-[10px] font-medium text-muted-foreground">
                {t('roles.switch.title')}
            </span>
            <span className="max-w-full min-w-0 truncate text-xs font-semibold text-foreground md:text-[13px]">
                {t(`roles.${role}.title`)}
            </span>
        </span>
    );
}

/**
 * A row's body — the desktop menu and the phone's sheet show the SAME row,
 * only the size differs: the role's box, its name over its one sentence,
 * and ✓ on the role in use or `Plus` on a role to add.
 */
function RoleOptionBody({
    role,
    size,
    mark,
}: {
    role: Role;
    size: 'menu' | 'sheet';
    /** `active`: the role in use; `held`: another held role; `add`: not held yet. */
    mark: 'active' | 'held' | 'add';
}) {
    const { t } = useTranslation();

    return (
        <>
            <RoleBox role={role} size={size} held={mark !== 'add'} />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span
                    className={cn(
                        'leading-snug font-medium break-words',
                        size === 'sheet' ? 'text-[15px]' : 'text-sm',
                    )}
                >
                    {t(`roles.${role}.title`)}
                </span>
                <span className="line-clamp-2 text-xs leading-snug text-muted-foreground">
                    {t(`roles.${role}.description`)}
                </span>
            </span>
            {mark === 'add' ? (
                <Plus
                    aria-hidden="true"
                    className="size-4 shrink-0 text-muted-foreground"
                />
            ) : (
                <Check
                    aria-hidden="true"
                    className={cn(
                        'size-4 shrink-0 text-primary transition-opacity',
                        mark === 'active' ? 'opacity-100' : 'opacity-0',
                    )}
                />
            )}
        </>
    );
}

/**
 * The chip's shell. `min-w-0` — on a narrow screen the chip shrinks and the
 * name is cut. ⇅ is wrapped in a span: the button's `has-[>svg]:px-3` would
 * beat the narrow padding here on seeing a direct svg child. The 36px chip
 * takes a 44px touch through its `after:`.
 */
const chipClassName =
    'relative h-9 min-w-0 gap-1.5 rounded-lg border border-border/70 bg-card py-1 pr-1.5 pl-1 shadow-xs after:absolute after:inset-x-0 after:-inset-y-1 md:gap-2 md:pr-2';

const sheetRowClassName =
    'flex min-h-14 min-w-0 flex-1 items-center gap-3 rounded-xl px-2 py-2.5 text-left transition-colors outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring active:bg-accent';

/**
 * The role switcher in the shell's header (docs/frontend.md §1, §2;
 * architecture §1 "Accounts and roles", ADR 010): which role is in use, the
 * move to another role the account holds (`PUT /area`, which opens that
 * area's home), and the roles this instance offers that it lacks, each
 * taken in place with that role's own sentence (`AddRoleForm`, the form of
 * Settings → «Rollar»). A role is never removed here either.
 *
 * Ported from Panelaz's active-branch switcher
 * (`resources/js/kernel/theme/BranchSwitcher.tsx`), on Elifba's own
 * primitives: the same chip (a toned box, a small label over the name, ⇅),
 * the same menu from `lg` up (a heading with a count, radio rows whose ✓
 * stands at the right) and, below `lg`, where a menu's small rows are hard
 * to hit with a finger, the same bottom sheet with 56px rows. What was the
 * branch's alone — the wider view's marks, a pinned address, the unsaved
 * tabs' question, the toast — is not here.
 *
 * Nothing shows before the role choice, nor for one role on an instance
 * that offers no other (`roleSwitch()`). The server names the roles: a role
 * the instance does not offer («Oyunçu» while the rooms area is off) is in
 * neither list.
 */
export function RoleSwitcher() {
    const { auth } = usePage().props;
    const { t } = useTranslation();
    const isMobile = useIsMobile();
    const cleanup = useMobileNavigation();
    const chip = useRef<HTMLButtonElement>(null);
    // The role whose row was tapped: its dialog opens once the menu or the
    // sheet has closed, so two layers never fight over focus.
    const pending = useRef<Role | null>(null);
    const [sheetOpen, setSheetOpen] = useState(false);
    const [adding, setAdding] = useState<Role | null>(null);
    const view = roleSwitch(auth);

    if (view === null) {
        return null;
    }

    const { current, held, addable } = view;

    const switchTo = (role: Role) => {
        if (switchesTo(view, role)) {
            cleanup();
            router.put(updateArea.url(), { area: role });
        }
    };

    const openPending = (event: Event) => {
        const role = pending.current;

        if (role === null) {
            return;
        }

        pending.current = null;
        // The dialog takes the focus, not the chip.
        event.preventDefault();
        cleanup();
        setAdding(role);
    };

    const chipContent = (
        <>
            <RoleBox role={current} size="chip" />
            <RoleChipLabel role={current} />
            <span
                className="grid shrink-0 place-items-center"
                aria-hidden="true"
            >
                <ChevronsUpDown className="size-4 text-muted-foreground" />
            </span>
        </>
    );
    const chipLabel = t('roles.switcher.current', {
        role: t(`roles.${current}.title`),
    });

    const dialog = (
        <Dialog
            open={adding !== null}
            onOpenChange={(open) => {
                if (!open) {
                    setAdding(null);
                }
            }}
        >
            <DialogContent
                className="max-h-[90svh] overflow-y-auto"
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    chip.current?.focus();
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('roles.switcher.add')}</DialogTitle>
                    <DialogDescription>
                        {t('roles.switcher.add_description')}
                    </DialogDescription>
                </DialogHeader>
                {adding !== null && (
                    <AddRoleForm
                        key={adding}
                        role={adding}
                        scope="switcher-agreement"
                        onSuccess={() => setAdding(null)}
                        cancel={
                            <DialogClose asChild>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    className="max-sm:h-11"
                                >
                                    {t('common.cancel')}
                                </Button>
                            </DialogClose>
                        }
                    />
                )}
            </DialogContent>
        </Dialog>
    );

    if (isMobile) {
        return (
            <>
                <Button
                    ref={chip}
                    type="button"
                    variant="ghost"
                    aria-label={chipLabel}
                    aria-haspopup="dialog"
                    aria-expanded={sheetOpen}
                    className={chipClassName}
                    onClick={() => setSheetOpen(true)}
                    data-test="area-switch"
                >
                    {chipContent}
                </Button>
                <Sheet open={sheetOpen} onOpenChange={setSheetOpen}>
                    <SheetContent
                        side="bottom"
                        className="max-h-[90svh] gap-0 rounded-t-2xl"
                        onCloseAutoFocus={openPending}
                    >
                        <div className="px-4 pt-4 pr-12">
                            <SheetTitle className="text-base">
                                {t('roles.switcher.held')}
                            </SheetTitle>
                            <SheetDescription className="mt-1 text-[13px] leading-snug">
                                {t('roles.switcher.hint')}
                            </SheetDescription>
                        </div>
                        <div className="flex min-h-0 flex-col overflow-y-auto pb-[max(1rem,env(safe-area-inset-bottom))]">
                            <div
                                role="radiogroup"
                                aria-label={t('roles.switcher.held')}
                                className="flex flex-col gap-1 px-2 pt-2"
                            >
                                {held.map((role) => {
                                    const isActive = role === current;

                                    return (
                                        <button
                                            key={role}
                                            type="button"
                                            role="radio"
                                            aria-checked={isActive}
                                            onClick={() => {
                                                setSheetOpen(false);
                                                switchTo(role);
                                            }}
                                            className={cn(
                                                sheetRowClassName,
                                                isActive && 'bg-accent/70',
                                            )}
                                            data-test={`area-${role}`}
                                        >
                                            <RoleOptionBody
                                                role={role}
                                                size="sheet"
                                                mark={
                                                    isActive ? 'active' : 'held'
                                                }
                                            />
                                        </button>
                                    );
                                })}
                            </div>
                            {addable.length > 0 && (
                                <div className="mt-2 flex flex-col gap-1 border-t px-2 pt-2">
                                    <p className="px-2 pt-1 text-xs font-medium text-muted-foreground">
                                        {t('roles.switcher.add')}
                                    </p>
                                    {addable.map((role) => (
                                        <button
                                            key={role}
                                            type="button"
                                            onClick={() => {
                                                pending.current = role;
                                                setSheetOpen(false);
                                            }}
                                            className={sheetRowClassName}
                                            data-test={`add-${role}`}
                                        >
                                            <RoleOptionBody
                                                role={role}
                                                size="sheet"
                                                mark="add"
                                            />
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    </SheetContent>
                </Sheet>
                {dialog}
            </>
        );
    }

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        ref={chip}
                        type="button"
                        variant="ghost"
                        aria-label={chipLabel}
                        className={cn(
                            chipClassName,
                            'hover:bg-accent data-[state=open]:bg-accent',
                        )}
                        data-test="area-switch"
                    >
                        {chipContent}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    align="end"
                    className="w-80 max-w-[calc(100vw-1rem)] p-1.5"
                    onCloseAutoFocus={openPending}
                >
                    <DropdownMenuLabel className="flex items-center justify-between gap-2 px-2 pt-1 pb-2">
                        <span className="text-xs font-medium text-muted-foreground">
                            {t('roles.switcher.held')}
                        </span>
                        <span className="rounded-full bg-muted px-2 py-0.5 text-[11px] font-semibold text-muted-foreground tabular-nums">
                            {held.length}
                        </span>
                    </DropdownMenuLabel>
                    <DropdownMenuRadioGroup
                        value={current}
                        onValueChange={(role) => switchTo(role as Role)}
                    >
                        {held.map((role) => (
                            <DropdownMenuRadioItem
                                key={role}
                                value={role}
                                // The primitive's own dot at the left (its
                                // first span) is hidden — ✓ at the right
                                // shows the choice.
                                className="min-w-0 gap-3 rounded-md py-2 pr-2 pl-2 data-[state=checked]:bg-accent/60 [&>span:first-child]:hidden"
                                data-test={`area-${role}`}
                            >
                                <RoleOptionBody
                                    role={role}
                                    size="menu"
                                    mark={role === current ? 'active' : 'held'}
                                />
                            </DropdownMenuRadioItem>
                        ))}
                    </DropdownMenuRadioGroup>
                    {addable.length > 0 && (
                        <>
                            <DropdownMenuSeparator className="my-1.5" />
                            <DropdownMenuLabel className="px-2 pt-1 pb-1.5 text-xs font-medium text-muted-foreground">
                                {t('roles.switcher.add')}
                            </DropdownMenuLabel>
                            {addable.map((role) => (
                                <DropdownMenuItem
                                    key={role}
                                    className="min-w-0 gap-3 rounded-md py-2 pr-2 pl-2"
                                    onSelect={() => {
                                        pending.current = role;
                                    }}
                                    data-test={`add-${role}`}
                                >
                                    <RoleOptionBody
                                        role={role}
                                        size="menu"
                                        mark="add"
                                    />
                                </DropdownMenuItem>
                            ))}
                        </>
                    )}
                    <DropdownMenuSeparator className="my-1.5" />
                    <p className="px-2 pb-1 text-[11px] leading-snug text-muted-foreground">
                        {t('roles.switcher.hint')}
                    </p>
                </DropdownMenuContent>
            </DropdownMenu>
            {dialog}
        </>
    );
}
