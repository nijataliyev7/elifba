import { Form, Head, setLayoutProps } from '@inertiajs/react';
import AppleRegistrationController from '@/actions/App/Http/Controllers/Auth/AppleRegistrationController';
import GoogleRegistrationController from '@/actions/App/Http/Controllers/Auth/GoogleRegistrationController';
import { LinkedText } from '@/components/app/linked-text';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { privacy } from '@/routes';

type Provider = 'google' | 'apple';

type Props = {
    /** Who the person signed up with (ADRs 008 and 040). */
    provider: Provider;
    /** The address the provider verified; it becomes the account's. */
    email: string;
    /** The provider's name for the account, editable; may be empty (Apple sends it only once). */
    name: string;
    /**
     * A game's link opened by hand waits at the end (ADR 033 decision 13):
     * the player's sentence is a second tick, and the account takes the role.
     */
    player: boolean;
    /** The address is Apple's «Hide My Email» relay for the person's own (ADR 040 decision 11). */
    relay: boolean;
};

/** Each provider's own routes and words; the page is one (ADR 040 decision 9). */
const PROVIDERS = {
    google: {
        controller: GoogleRegistrationController,
        head: 'auth.google_register.head',
        description: 'auth.google_register.description',
        emailNote: 'auth.google_register.email_note',
    },
    apple: {
        controller: AppleRegistrationController,
        head: 'auth.apple_register.head',
        description: 'auth.apple_register.description',
        emailNote: 'auth.apple_register.email_note',
    },
} as const;

/**
 * The last step of signing up with Google or Apple (architecture §7 "Google
 * sign-in" step 3, "Apple sign-in"): the name and the same privacy-note
 * agreement as the registration form.
 * The role is chosen next, on `/role` (§1 "Accounts and roles") — or, while
 * a game's link waits (`player`), here: the player's sentence is a tick of
 * its own under the note's, never merged or ticked in advance, and the
 * button says «Hesab yarat və qoşul» (§12 "The invitation link (I2)").
 */
export default function CompleteSignUp({
    provider,
    email,
    name,
    player,
    relay,
}: Props) {
    const { t } = useTranslation();
    const words = PROVIDERS[provider];

    setLayoutProps({
        title: 'auth.complete_sign_up.title',
        description: words.description,
    });

    return (
        <>
            <Head title={t(words.head)} />
            <Form
                {...words.controller.store.form()}
                disableWhileProcessing
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {t('auth.fields.email')}
                                </Label>
                                <Input
                                    id="email"
                                    type="email"
                                    value={email}
                                    readOnly
                                    aria-describedby="email-note"
                                />
                                <p
                                    id="email-note"
                                    className="text-sm text-muted-foreground"
                                >
                                    {t(
                                        relay
                                            ? 'auth.apple_register.relay_note'
                                            : words.emailNote,
                                    )}
                                </p>
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="name">
                                    {t('auth.fields.name')}
                                </Label>
                                <Input
                                    id="name"
                                    type="text"
                                    name="name"
                                    defaultValue={name}
                                    required
                                    autoFocus
                                    autoComplete="name"
                                    placeholder={t(
                                        'auth.fields.name_placeholder',
                                    )}
                                />
                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-2">
                                <div className="flex items-start gap-3">
                                    <Checkbox
                                        id="terms"
                                        name="terms"
                                        value="1"
                                        required
                                        className="mt-0.5"
                                        aria-invalid={
                                            errors.terms ? true : undefined
                                        }
                                    />
                                    <Label
                                        htmlFor="terms"
                                        className="leading-snug font-normal"
                                    >
                                        <span>
                                            <LinkedText
                                                text={t('auth.register.terms')}
                                                href={privacy().url}
                                                target="_blank"
                                                rel="noopener"
                                            />
                                        </span>
                                    </Label>
                                </div>
                                <InputError message={errors.terms} />
                            </div>

                            {player && (
                                <div className="grid gap-2">
                                    <div className="flex items-start gap-3">
                                        <Checkbox
                                            id="agreement"
                                            name="agreement"
                                            value="1"
                                            required
                                            className="mt-0.5"
                                            aria-invalid={
                                                errors.agreement
                                                    ? true
                                                    : undefined
                                            }
                                        />
                                        <Label
                                            htmlFor="agreement"
                                            className="leading-snug font-normal"
                                        >
                                            {t('roles.agreement.player')}
                                        </Label>
                                    </div>
                                    <InputError message={errors.agreement} />
                                </div>
                            )}

                            <Button
                                type="submit"
                                className="mt-2 w-full"
                                disabled={processing}
                                data-test="complete-sign-up-button"
                            >
                                {processing && <Spinner />}
                                {player
                                    ? t('rooms.invited.submit')
                                    : t('auth.register.submit')}
                            </Button>
                        </div>

                        <div className="text-center text-sm text-muted-foreground">
                            {/* Forgets the provider's name and address, then the sign-in page. */}
                            <TextLink
                                href={words.controller.destroy()}
                                as="button"
                                className="cursor-pointer"
                            >
                                {t('auth.complete_sign_up.cancel')}
                            </TextLink>
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}

CompleteSignUp.layout = {
    title: 'auth.complete_sign_up.title',
    description: 'auth.google_register.description',
};
