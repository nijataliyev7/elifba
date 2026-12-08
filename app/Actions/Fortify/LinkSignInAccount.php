<?php

namespace App\Actions\Fortify;

use App\Exceptions\SignInRefused;
use App\Models\User;
use App\Support\SignInProfile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Finds the account a Google or Apple account signs in as (ADR 008 decision
 * 4, ADR 040 decision 9): the one linked to it, else the one with its e-mail
 * address, which it links. Null when no account has the address: a new
 * one, for the completion page.
 */
final class LinkSignInAccount
{
    /** @throws SignInRefused */
    public function handle(SignInProfile $profile): ?User
    {
        $provider = $profile->provider();
        $column = $provider->column();

        // Only an address the provider verified, and still vouches for, proves who the person is.
        if (! $profile->emailVerified) {
            throw new SignInRefused($provider->message('unverified'));
        }

        if (! $profile->vouchesForAddress()) {
            throw new SignInRefused($provider->message('not_authoritative'));
        }

        $linked = User::query()->where($column, $profile->id)->first();

        if ($linked !== null) {
            return $linked;
        }

        $user = DB::transaction(function () use ($profile, $provider, $column): ?User {
            $matches = User::query()
                ->whereRaw('lower(email) = ?', [$profile->email])
                ->lockForUpdate()
                ->get();

            $user = $matches->firstWhere('email', $profile->email)
                ?? ($matches->count() === 1 ? $matches->first() : null);

            if ($user === null) {
                // Two accounts differing only in case: which one is not ours to guess.
                return $matches->isEmpty() ? null : throw new SignInRefused($provider->message('failed'));
            }

            if ($provider->accountOf($user) !== null) {
                throw new SignInRefused($provider->message('other_account'));
            }

            if ($user->email_verified_at === null) {
                // The person changed to this address and has not confirmed it:
                // the account is theirs, whoever holds the address now.
                if ($user->email_changed_at !== null) {
                    throw new SignInRefused($provider->message('unconfirmed_account'));
                }

                $this->dropCredentials($user, $provider->label());
            }

            $user->forceFill([$column => $profile->id])->save();

            return $user;
        });

        if ($user !== null) {
            Log::info("{$provider->label()} account linked", ['user_id' => $user->id]);
        }

        return $user;
    }

    /**
     * The address the account was registered with was never confirmed, so
     * whoever registered it may not own it. The provider has now proven the
     * owner: the account becomes theirs, and every way in that someone else
     * may have set up is closed.
     */
    private function dropCredentials(User $user, string $provider): void
    {
        $user->forceFill([
            'email_verified_at' => now(),
            'password' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'remember_token' => Str::random(60),
        ]);

        if (Config::get('session.driver') === 'database') {
            DB::connection(Config::get('session.connection'))
                ->table(Config::string('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        }

        Log::notice("{$provider} sign-in took over an unconfirmed account and dropped its credentials", ['user_id' => $user->id]);
    }
}
