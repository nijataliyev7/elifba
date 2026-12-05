import { Head } from '@inertiajs/react';
import { AddRoleForm, RoleSummary } from '@/components/app/add-role-form';
import Heading from '@/components/heading';
import { useTranslation } from '@/hooks/use-translation';
import { edit } from '@/routes/roles';
import type { Role } from '@/types';

type Props = {
    /** The roles the account holds. */
    held: Role[];
    /** The roles this instance offers that it can still take. */
    available: Role[];
    /** Chosen already: «Oyunçu» on the way into a room page (ADR 019). */
    chosen: Role | null;
};

/**
 * Settings → «Rollar» (architecture §1 "Accounts and roles", ADR 010): the
 * account's roles, and the ones it lacks, each taken with that role's
 * sentence (§7 "Agreements"; `AddRoleForm`, the form the header's role
 * switcher opens in its dialog too). A role is never removed. The role a
 * room page sent the account here for comes first, its sentence in focus.
 */
export default function Roles({ held, available, chosen }: Props) {
    const { t } = useTranslation();
    const offered =
        chosen === null
            ? available
            : [chosen, ...available.filter((role) => role !== chosen)];

    return (
        <>
            <Head title={t('roles.settings.title')} />

            <h1 className="sr-only">{t('roles.settings.title')}</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('roles.settings.held.heading')}
                    description={t('roles.settings.held.description')}
                />

                <ul className="grid gap-3">
                    {held.map((role) => (
                        <li key={role}>
                            <RoleSummary role={role} />
                        </li>
                    ))}
                </ul>
            </div>

            {available.length > 0 && (
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title={t('roles.settings.add.heading')}
                        description={t('roles.settings.add.description')}
                    />

                    {offered.map((role) => (
                        <AddRoleForm
                            key={role}
                            role={role}
                            chosen={role === chosen}
                        />
                    ))}
                </div>
            )}
        </>
    );
}

Roles.layout = {
    breadcrumbs: [
        {
            title: 'roles.settings.title',
            href: edit(),
        },
    ],
};
