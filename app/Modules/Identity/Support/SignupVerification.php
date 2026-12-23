<?php

namespace App\Modules\Identity\Support;

use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The e-mail somebody signing up says is theirs, and whether they proved it with the code sent
 * there. Kept in their session, for one company. Nothing about accounts is told before that.
 */
class SignupVerification
{
    public const CODE_MINUTES = 10;

    /** How long the proven e-mail may be used to fill in the form. */
    private const VERIFIED_MINUTES = 30;

    private const MAX_TRIES = 5;

    private const KEY = 'signup';

    public function __construct(private Session $session) {}

    /** Starts over with this e-mail; returns the code to send. */
    public function start(Tenant $tenant, string $email): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $id = (string) Str::uuid();

        $this->session->put(self::KEY, [
            'id' => $id,
            'tenant_id' => $tenant->id,
            'email' => $email,
            'code' => $this->hash($id, $code),
            'verified' => false,
            'expires' => now()->addMinutes(self::CODE_MINUTES)->timestamp,
        ]);

        return $code;
    }

    public function verify(Tenant $tenant, string $code): bool
    {
        $state = $this->state($tenant);
        if ($state === null || $state['verified']) {
            return $state !== null;
        }

        // Counted in the cache, not the session: requests sent at the same time all count.
        $tries = RateLimiter::hit('signup-code-tries:'.$state['id'], self::CODE_MINUTES * 60);
        if ($tries > self::MAX_TRIES || ! hash_equals($state['code'], $this->hash($state['id'], $code))) {
            return false;
        }

        $this->session->put(self::KEY, [
            ...$state,
            'verified' => true,
            'code' => '',
            'expires' => now()->addMinutes(self::VERIFIED_MINUTES)->timestamp,
        ]);

        return true;
    }

    /** The e-mail a code was sent to (proven or not yet). */
    public function email(Tenant $tenant): ?string
    {
        return $this->state($tenant)['email'] ?? null;
    }

    /** The e-mail they proved is theirs. */
    public function verifiedEmail(Tenant $tenant): ?string
    {
        $state = $this->state($tenant);

        return $state !== null && $state['verified'] ? $state['email'] : null;
    }

    public function forget(): void
    {
        $this->session->forget(self::KEY);
    }

    /** @return array{id: string, tenant_id: int, email: string, code: string, verified: bool, expires: int}|null */
    private function state(Tenant $tenant): ?array
    {
        $state = $this->session->get(self::KEY);

        return is_array($state) && $state['tenant_id'] === $tenant->id && $state['expires'] > now()->timestamp ? $state : null;
    }

    private function hash(string $id, string $code): string
    {
        return hash_hmac('sha256', $id.'|'.$code, (string) config('app.key'));
    }
}
