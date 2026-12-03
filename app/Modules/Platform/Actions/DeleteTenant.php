<?php

namespace App\Modules\Platform\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\Subscription;
use Illuminate\Validation\ValidationException;

/**
 * The platform removes a customer company whose paid period has ended (grace or locked): soft
 * delete only — the company leaves every list, its users can no longer sign in (CanSignIn,
 * ResolveTenant), and every record stays in the database, so RestoreTenant brings it all back.
 * Its subdomain stays taken until then.
 */
class DeleteTenant
{
    public const EXPIRED_STATES = [Subscription::GRACE, Subscription::LOCKED];

    public function handle(Tenant $tenant, User $actor): void
    {
        abort_if($tenant->is_platform, 404);

        if (! in_array(Subscription::of($tenant)['state'], self::EXPIRED_STATES, true)) {
            throw ValidationException::withMessages(['tenant' => __('platform.tenants.delete_not_expired')]);
        }

        $tenant->delete();

        // In the platform tenant's log (the actor's own tenant).
        activity('platform')
            ->causedBy($actor)
            ->performedOn($tenant)
            ->event('tenant_deleted')
            ->withProperties(['name' => $tenant->name, 'subdomain' => $tenant->subdomain, 'subscription_ends_on' => $tenant->subscription_ends_on?->toDateString()])
            ->log('ลบบริษัท '.$tenant->name);
    }
}
