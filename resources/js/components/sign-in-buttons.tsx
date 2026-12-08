import AppleSignIn from '@/components/apple-sign-in';
import AuthDivider from '@/components/auth-divider';
import GoogleSignIn from '@/components/google-sign-in';
import { useTranslation } from '@/hooks/use-translation';
import { redirect as apple } from '@/routes/apple';
import { redirect as google } from '@/routes/google';

type Props = {
    /** Whether this instance offers Google sign-in (ADR 008). */
    google: boolean;
    /** Whether this instance offers Apple sign-in (ADR 040). */
    apple: boolean;
    /** The page's «Məni xatırla» box, carried as `?remember=1|0` (ADR 017). */
    remember: boolean;
    /** The buttons' keys: `auth.google.sign_in`, `auth.apple.sign_in`… */
    labels: { google: string; apple: string };
};

/**
 * The ways in through another account, above the e-mail form
 * (frontend.md rule 1 "Auth pages"): Google first, Apple under it, each
 * only where the instance offers it, then the quiet «və ya e-poçt ilə»
 * divider. Nothing at all when the instance offers neither.
 */
export default function SignInButtons({
    google: withGoogle,
    apple: withApple,
    remember,
    labels,
}: Props) {
    const { t } = useTranslation();

    if (!withGoogle && !withApple) {
        return null;
    }

    const query = { remember: remember ? 1 : 0 };

    return (
        <>
            <div className="grid gap-3">
                {withGoogle && (
                    <GoogleSignIn
                        href={google.url({ query })}
                        label={t(labels.google)}
                    />
                )}
                {withApple && (
                    <AppleSignIn
                        href={apple.url({ query })}
                        label={t(labels.apple)}
                    />
                )}
            </div>
            <AuthDivider label={t('auth.google.or_email')} />
        </>
    );
}
