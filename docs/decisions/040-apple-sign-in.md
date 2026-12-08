# 040 — Sign in with Apple

- **Status:** Accepted, 2026-12-07. The owner asked whether Apple sign-in was possible beside Google's, confirmed that Elifba has an Apple Developer account and asked whether `elifba.io` suits it (it does: a public domain on HTTPS, Let's Encrypt, TLS 1.2, HSTS; its mail goes out as `aze.plus`, which has SPF and DKIM), then said «icraya başla». The options below are the session's recommendations, taken under the owner's standing rule of 2026-11-18 (a session that would ask the owner takes its recommended option, goes on and reports the choice).
- **Sections:** architecture.md §1 "Accounts and roles", §7 "Google sign-in" and "Apple sign-in", §7 "Agreements", §8 "Brand marks", §10 "Configuration"; docs/frontend.md rules 1 and 4
- **Amends:** [008](008-google-sign-in.md), "Alternatives rejected": Apple is no longer only "not asked for". ADR 008's decisions hold for both providers and are written once for both (decision 9). [033](033-invitation-link.md) decision 13: Apple's completion page offers the player's sentence as Google's does; decision 18: the door gains «Apple ilə davam et» / "Continue with Apple" (`rooms.invited.apple`), a row of its table. [017](017-remembered-login.md) decision 3: the Apple link follows «Məni xatırla» as the Google link does.
- **Why it is hard to reverse:** an account made with Apple's «Hide My Email» knows its person only by an address at `privaterelay.appleid.com`, and many such accounts have no password. Removing the button later would leave them to a reset mail, which reaches them only while the instance's mail domain stays registered with Apple (decision 11).

## Context

ADR 008 added «Google ilə daxil ol» on 2026-11-10 and rejected other providers as "not asked for; each would be a new ADR". The owner asked on 2026-12-06 whether Apple sign-in was possible too. Elifba is a web app and an installable PWA, not an App Store app, so Apple's App Review rule that an app offering a third-party login must also offer Sign in with Apple does not apply: it is the owner's choice for people with an iPhone.

Apple's web flow differs from Google's in five ways that shape this record:

- **The answer is a cross-site POST.** When the name or the address is asked for, Apple requires `response_mode=form_post`: Apple's page posts the answer to the Return URL. A browser does not send a `SameSite=Lax` cookie with a cross-site POST, and Elifba's session cookie is `lax` (`config/session.php`), so the answer arrives without the session that holds the OAuth `state`, the intent and a room invitation under way.
- **The client secret is a JWT.** It is signed with the key Apple issues (a `.p8` file, ES256) and lives at most six months.
- **No userinfo endpoint.** Who signed in is read from the `id_token` the token endpoint returns.
- **The name comes once.** Apple sends the person's name only on the first authorisation, in the POST's `user` field, unsigned.
- **«Hide My Email».** A person may give Elifba a relay address (`…@privaterelay.appleid.com`) in place of their own. Apple forwards mail to it only from senders registered with Apple and passing SPF or DKIM.

## Decision

1. **Our own provider on Socialite, server side only.** `App\Support\AppleProvider` extends Socialite's `AbstractProvider` and signs and checks JWTs with `firebase/php-jwt`, which Socialite already requires: no new package. No Apple script, font or picture is loaded by a page. The button is a plain link to our own route.
2. **Off unless configured.** `APPLE_CLIENT_ID` (the Services ID), `APPLE_TEAM_ID`, `APPLE_KEY_ID` and `APPLE_PRIVATE_KEY` (the `.p8` key, whole or as its base64 body on one line) are read only as `config('services.apple.*')`, through `App\Support\AppleSignIn::enabled()`, which needs all four. The routes always exist, so Wayfinder generates them everywhere. With any of the four missing they answer 404 (`EnsureAppleSignInIsEnabled`) and no page shows the button.
3. **The client secret is made per token request.** It is an ES256 JWT (`iss` the team, `sub` the client id, `aud` `https://appleid.apple.com`), signed with the key and valid for 5 minutes. It is never stored, and nothing needs renewing every six months.
4. **The round trip.** `GET /auth/apple/redirect?remember=1|0` (guest) and `GET /auth/apple/confirm` (signed in) put the intent in the session (`apple.intent`, as `google.intent`) and send the browser to `https://appleid.apple.com/auth/authorize` with `scope=name email`, `response_mode=form_post` and Socialite's `state`. There is no PKCE: the web flow is a confidential client with a secret. The Return URL is `/auth/apple/callback` on the host the person used, as Google's is.
5. **The answer's hop.** `POST /auth/apple/callback` runs without the `web` middleware group: no session, cookie, CSRF check, locale or Inertia (`withoutMiddleware('web')`, as the manifest route does), only `EnsureAppleSignInIsEnabled` and `throttle:apple`. It keeps the answer's own fields (`code`, `state`, `error`, `user`, each a string of at most 4 KB, nothing else) encrypted in the cache under a random 40-character key for 5 minutes. It answers `303` to `GET /auth/apple/callback?answer={key}`. That GET is a top-level navigation, which carries the `lax` session. It pulls the answer once and goes on exactly as Google's callback does, Socialite's `state` checked against the session first. The key holds nothing of a person, and the name, the address and the code never enter a URL or a log. A GET with no answer, an expired one or one already used fails as a round trip this session did not start.
6. **The `id_token`.** It is taken from the token endpoint's answer. Its signature is checked against Apple's published keys (`https://appleid.apple.com/auth/keys`, fetched with the same HTTP client, per sign-in), with `iss` `https://appleid.apple.com`, `aud` the client id and `exp` (60 s of leeway). Only `sub`, `email` and `email_verified` are read. OpenID Connect allows TLS to stand in for the signature of a token fetched straight from the token endpoint; the check is kept because the address is what an account is linked by.
7. **Who Apple vouches for** (`AppleProfile::vouchesForAddress()`). That is a verified address on Apple's own mail (`icloud.com`, `me.com`, `mac.com`) or Apple's relay (`privaterelay.appleid.com`). Apple holds those addresses for as long as the Apple ID lasts. Any other address on an Apple ID — a Gmail or a school address — Apple verified once, when it was added, and it may have changed hands since. It is refused, as ADR 008 decision 4 refuses Google's, with a message naming the ways that work: Google for a Gmail address, the e-mail form, or «Hide My Email» in Apple's window.
8. **The name.** On the first authorisation the POST's `user` field gives `name.firstName` and `name.lastName`, joined as «Ad Soyad». It only fills the completion page's editable name: the field is not signed, and the address always comes from the `id_token`. A later round trip has no name, and the page asks for it.
9. **One flow for both providers.** ADR 008 decisions 4–8 and ADR 017 hold for Apple with `users.apple_id` (nullable, unique, Apple's `sub`) beside `google_id`. The code that is not about a provider's protocol is written once and serves both:
    - `App\Enums\SignInProvider` (`google`, `apple`);
    - `App\Support\SignInProfile`, which `GoogleProfile` and `AppleProfile` implement;
    - `App\Support\SignIn`: the pending profile, the login with two-factor and «Məni xatırla», and `home`;
    - `App\Actions\Fortify\LinkSignInAccount`, which was `LinkGoogleAccount`;
    - `App\Actions\Fortify\CreateUserFromSignIn`, which was `CreateUserFromGoogle`;
    - `App\Exceptions\SignInRefused`, which was `GoogleSignInRefused`;
    - one completion page, `auth/complete-sign-up`, which was `auth/google-register`, with the provider as a prop.

    An account may be linked to both providers. Each provider's refusals and messages are its own (`auth.apple.*` beside `auth.google.*`, errors under `apple` beside `google`). Changing the address unlinks both providers: each vouched for the old address only. An account without a password confirms with whichever linked provider the instance offers (`canConfirmWithGoogle`, `canConfirmWithApple`), and with both linked it may use either.

10. **What is stored.** Only `apple_id`, plus the name and the address once, when the account is made — the address being a relay address where the person chose that. No token is stored. Deleting the Elifba account therefore does not revoke Apple's authorisation: the person removes Elifba under their Apple ID → Sign in with Apple, and `/privacy` says so. There is no endpoint for Apple's server-to-server notifications.
11. **«Hide My Email».** A relay address makes an account of its own, even when the person already has one under their own address: nothing ties the two, and Elifba does not guess. Mail to a relay address reaches the person only when the instance's sending domain or address is registered under Certificates, Identifiers & Profiles → Services → Sign in with Apple for Email Communication and passes SPF or DKIM. Registering it is the operator's step (§10). On `elifba.io` that is `aze.plus`.
12. **The button.** It follows Apple's Human Interface Guidelines for a custom Sign in with Apple button. In the light theme it is black with white text, in the dark theme white with black text. It carries Apple's logo, unchanged, as an inline SVG, and is the same size as Google's button, under it: Google stays first. The labels are «Apple ilə daxil ol», «Apple ilə qeydiyyatdan keç», «Apple ilə təsdiqlə» and, at the invitation's door, «Apple ilə davam et». A failed round trip's message stands under the button (`errors.apple`).
13. **Throttled** as Google is: `apple`, 30 a minute per IP, on every Apple route.
14. **Notice.** While Apple sign-in is on, `/privacy` has the section «Apple ilə giriş». It says what Apple sends, what is kept, that a relay address may stand for the person's own, that nothing about children goes to Apple, and how to remove Elifba from the Apple ID.
15. **Trying it.** Apple accepts only HTTPS Return URLs on a public domain registered with the Services ID: no `localhost`, IP address or `.test`. Apple sign-in is therefore tried on the instance's own domain (`https://elifba.io/auth/apple/callback`) or a public subdomain of it; tests fake Apple (`tests/Support/FakeApple`).

## Consequences

- People with an iPhone and no Google account can make an account in two taps, without a password or a confirmation mail.
- An Apple ID on a Gmail or school address is refused unless the person chooses «Hide My Email». Its holder can still use Google (for Gmail) or the form.
- The operator needs an Apple Developer Program membership and must register the Services ID's domain, the Return URL and the mail domain with Apple, and keep the key secret: it goes into `.env` like Google's secret.
- One person may hold two accounts, one under their address and one under a relay address. Elifba cannot tell, and only the person can join them, by deleting one.
- Apple can stop a person from signing in (a closed Apple ID, Elifba removed from it). Such a person sets a password through a reset mail, which reaches a relay address only per decision 11.
- Logs carry account ids and exception class names, never an address, a name or a code from Apple.

## Alternatives rejected

- **`socialiteproviders/apple`:** three more packages (its manager and `lcobucci/jwt`) for what one class on the installed `firebase/php-jwt` does, and its callback would still need decision 5's hop.
- **Sign in with Apple JS:** a script from Apple on our pages, against §7 "Never on the wire".
- **The session cookie as `SameSite=None`:** it would weaken the CSRF protection of every page to serve one callback.
- **A page with a script that posts Apple's answer again:** a script and a CSRF exception of its own, where a `303` does the same.
- **The answer in the redirect's URL:** a one-time code, a name and an address in access logs.
- **`stateless()`:** without the `state` check anyone could log a victim into the attacker's account (login CSRF).
- **Trusting every address Apple marks verified:** for an address outside Apple's mail, Apple saw it once, as Google did for ADR 008's addresses outside Gmail and Workspace.
- **Linking a relay address to an account found by the person's real address:** Apple tells us nothing that joins them.
- **A long-lived client secret in `.env`:** it expires within six months and an instance would stop signing anyone in on that day.
- **Keeping Apple's refresh token to revoke on deletion:** a token to protect, for a step the person can take under their Apple ID.

## What would make us revisit

Apple changing its web flow (for instance a GET answer with the address scope), the App Store (a native wrapper would make Sign in with Apple mandatory and token revocation on deletion a review rule), or many people asking to join a relay account to their own.
