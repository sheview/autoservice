<?php

namespace App\Modules\Identity\Support;

use App\Modules\Tenancy\Models\Tenant;

/**
 * Whether people may ask for an account of a company themselves (its sign-up page). Off until the
 * company switches it on (tenants.settings "signup").
 */
class Signup
{
    public const SETTING = 'signup';

    /**
     * Not for a company whose staff only sign in with SSO (their accounts come from there), nor for
     * the training company, which never sends the e-mails this needs.
     */
    public static function possible(?Tenant $tenant): bool
    {
        return $tenant !== null && ! $tenant->is_platform && ! $tenant->is_sample
            && $tenant->isActive() && $tenant->auth_mode !== Tenant::AUTH_SSO_ONLY;
    }

    public static function enabled(?Tenant $tenant): bool
    {
        return self::possible($tenant) && ($tenant->settings[self::SETTING] ?? false) === true;
    }

    /** Whether the sign-in page offers it: of its company, or on the shared host, of any company. */
    public static function offered(?Tenant $tenant): bool
    {
        return $tenant !== null
            ? self::enabled($tenant)
            // MariaDB reads a JSON true as '1'.
            : Tenant::whereIn('settings->'.self::SETTING, ['1', 'true'])->get()->contains(fn (Tenant $any) => self::enabled($any));
    }
}
