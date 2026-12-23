<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Notifications\SignupCodeMail;
use App\Modules\Identity\Support\SignupVerification;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Sends the code that proves an e-mail belongs to the person signing up. Every e-mail gets one and
 * the page answers the same, whether it has an account or not. Sent at once, not in the queue:
 * somebody is waiting for it.
 */
class SendSignupCode
{
    /** Per e-mail, so nobody's inbox can be flooded. */
    private const PER_HOUR = 5;

    public function __construct(private SignupVerification $verification, private TenantContext $context) {}

    public function handle(Tenant $tenant, string $email): void
    {
        $key = 'signup-code:'.sha1($email);
        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            throw ValidationException::withMessages(['email' => __('identity.signup.too_many_codes', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)])]);
        }
        RateLimiter::hit($key, 3600);

        $code = $this->verification->start($tenant, $email);

        try {
            $this->context->run($tenant, fn () => Notification::route('mail', $email)->notifyNow(new SignupCodeMail($code, $tenant->name)));
        } catch (Throwable $e) {
            report($e);
            $this->verification->forget();

            throw ValidationException::withMessages(['email' => __('identity.signup.code_not_sent')]);
        }
    }
}
