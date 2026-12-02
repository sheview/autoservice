<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\CrossTenant\IdentityLookup;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Changes a password from the sign-in page, without being signed in: the email and the password
 * in use prove who it is, by the same rule as signing in (CanSignIn, password way, here), and
 * as often (5 tries, then a wait). A wrong email or password reads the same as at sign-in, so it
 * tells nothing to someone guessing. "Remember me" on other devices stops working.
 */
class ChangePasswordWithCurrent
{
    public const MAX_TRIES = 5;

    public function __construct(private CanSignIn $canSignIn) {}

    public function handle(string $email, string $current, string $new, ?int $tenantId, string $ip): User
    {
        $key = 'change-password|'.Str::transliterate(Str::lower($email)).'|'.$ip;
        if (RateLimiter::tooManyAttempts($key, self::MAX_TRIES)) {
            $seconds = RateLimiter::availableIn($key);
            throw ValidationException::withMessages(['email' => __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)])]);
        }

        $users = Auth::guard('web')->getProvider();
        $credentials = ['email' => $email, 'password' => $current];
        /** @var User|null $user */
        $user = $users->retrieveByCredentials($credentials);
        if ($user === null || ! $users->validateCredentials($user, $credentials) || ! $this->canSignIn->handle($user, CanSignIn::PASSWORD, $tenantId)) {
            RateLimiter::hit($key);
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }
        RateLimiter::clear($key);

        if (Hash::check($new, $user->password)) {
            throw ValidationException::withMessages(['password' => __('auth.same_password')]);
        }

        IdentityLookup::run(fn () => $user->forceFill([
            'password' => Hash::make($new),
            'remember_token' => Str::random(60),
        ])->save());

        return $user;
    }
}
