import { Form } from '@inertiajs/react';
import type { ReactNode } from 'react';
import RolesController from '@/actions/App/Http/Controllers/Settings/RolesController';
import { roleIcons } from '@/components/app/roles';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Role } from '@/types';

/** A role as a card: its icon, its name and its one sentence. */
export function RoleSummary({
    role,
    chosen = false,
}: {
    role: Role;
    chosen?: boolean;
}) {
    const { t } = useTranslation();
    const Icon = roleIcons[role];

    return (
        <div
            className={cn(
                'flex items-start gap-3 rounded-xl border bg-card p-4',
                chosen && 'border-primary ring-1 ring-primary',
            )}
        >
            <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted">
                <Icon aria-hidden className="size-5" />
            </span>
            <span className="grid min-w-0 gap-0.5">
                <span className="font-medium">{t(`roles.${role}.title`)}</span>
                <span className="text-sm text-muted-foreground">
                    {t(`roles.${role}.description`)}
                </span>
            </span>
        </div>
    );
}

type Props = {
    role: Role;
    /** Chosen already (a room page sent the account here): ringed, its tick in focus. */
    chosen?: boolean;
    /** The id prefix of the tick, so two forms of one role never share an id. */
    scope?: string;
    /** After the role was taken (the server has redirected to its area). */
    onSuccess?: () => void;
    /** A second button beside «… rolunu əlavə et», e.g. a dialog's «Ləğv et». */
    cancel?: ReactNode;
};

/**
 * Taking a role (architecture §1 "Accounts and roles", §7 "Agreements",
 * ADR 010): the role's card, that role's own sentence as a tick of its own
 * — never pre-ticked, never merged with another — and the button, posted to
 * `RolesController::store`, which grants through `GrantRole` and opens the
 * role's area. The one form for it: Settings → «Rollar» draws it on the
 * page and the header's role switcher in its dialog.
 */
export function AddRoleForm({
    role,
    chosen = false,
    scope = 'agreement',
    onSuccess,
    cancel,
}: Props) {
    const { t } = useTranslation();
    const id = `${scope}-${role}`;

    return (
        <Form
            {...RolesController.store.form()}
            disableWhileProcessing
            onSuccess={onSuccess}
            className="space-y-4"
        >
            {({ processing, errors }) => (
                <>
                    <input type="hidden" name="role" value={role} />

                    <RoleSummary role={role} chosen={chosen} />

                    <div className="grid gap-2">
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id={id}
                                name="agreement"
                                value="1"
                                required
                                autoFocus={chosen}
                                className="mt-0.5"
                                aria-invalid={
                                    errors.agreement ? true : undefined
                                }
                            />
                            <Label
                                htmlFor={id}
                                className="leading-snug font-normal"
                            >
                                {t(`roles.agreement.${role}`)}
                            </Label>
                        </div>
                        <InputError message={errors.agreement} />
                        <InputError message={errors.role} />
                    </div>

                    <div
                        className={cn(
                            'flex flex-wrap gap-2 max-sm:flex-col-reverse',
                            cancel !== undefined && 'sm:justify-end',
                        )}
                    >
                        {cancel}
                        <Button
                            disabled={processing}
                            className="max-sm:h-11"
                            data-test={`add-role-${role}`}
                        >
                            {processing && <Spinner />}
                            {t(`roles.settings.add.${role}`)}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}
