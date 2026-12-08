import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import AuthStatus from '@/components/auth-status';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import RememberMe from '@/components/remember-me';
import SignInButtons from '@/components/sign-in-buttons';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import { useTranslation } from '@/hooks/use-translation';

type Props = {
    status?: string;
    canResetPassword: boolean;
    /** Whether this instance offers Google sign-in (ADR 008). */
    googleSignIn: boolean;
    /** Whether this instance offers Apple sign-in (ADR 040). */
    appleSignIn: boolean;
};

/**
 * Google and Apple first, where the instance offers them, then the e-mail form
 * (frontend.md rule 1 "Auth pages"). Tab order is the DOM order. One
 * «Məni xatırla» box, on by default, governs both ways in (ADR 017).
 */
export default function Login({
    status,
    canResetPassword,
    googleSignIn,
    appleSignIn,
}: Props) {
    const { t } = useTranslation();
    const [remember, setRemember] = useState(true);

    return (
        <>
            <Head title={t('auth.login.head')} />

            <div className="flex flex-col gap-6">
                {status && <AuthStatus message={status} />}

                <SignInButtons
                    google={googleSignIn}
                    apple={appleSignIn}
                    remember={remember}
                    labels={{
                        google: 'auth.google.sign_in',
                        apple: 'auth.apple.sign_in',
                    }}
                />

                <Form
                    {...store.form()}
                    resetOnSuccess={['password']}
                    className="grid gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {t('auth.fields.email')}
                                </Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    required
                                    autoFocus={!googleSignIn && !appleSignIn}
                                    autoComplete="email"
                                    placeholder="email@example.com"
                                    className="h-10"
                                />
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">
                                    {t('common.password')}
                                </Label>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    autoComplete="current-password"
                                    placeholder={t('common.password')}
                                    className="h-10"
                                />
                                <InputError message={errors.password} />
                            </div>

                            <RememberMe
                                checked={remember}
                                onCheckedChange={setRemember}
                            >
                                {canResetPassword && (
                                    <TextLink
                                        href={request()}
                                        className="text-sm"
                                    >
                                        {t('auth.login.forgot')}
                                    </TextLink>
                                )}
                            </RememberMe>

                            <Button
                                type="submit"
                                className="mt-1 h-11 w-full"
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                {t('auth.login.submit')}
                            </Button>
                        </>
                    )}
                </Form>

                <p className="text-center text-sm text-muted-foreground">
                    {t('auth.login.no_account')}{' '}
                    <TextLink href={register()}>
                        {t('auth.login.sign_up')}
                    </TextLink>
                </p>
            </div>
        </>
    );
}

Login.layout = {
    title: 'auth.login.title',
    description: 'auth.login.description',
};
