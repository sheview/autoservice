<?php

namespace App\Modules\Platform\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Tenant;

/**
 * Brings back a customer company removed by DeleteTenant, with all its records. Its paid period is
 * as it was (still ended): the platform extends it on the edit page if the company comes back.
 */
class RestoreTenant
{
    public function handle(Tenant $tenant, User $actor): void
    {
        abort_if($tenant->is_platform || ! $tenant->trashed(), 404);

        $tenant->restore();

        activity('platform')
            ->causedBy($actor)
            ->performedOn($tenant)
            ->event('tenant_restored')
            ->withProperties(['name' => $tenant->name, 'subdomain' => $tenant->subdomain])
            ->log('กู้คืนบริษัท '.$tenant->name);
    }
}
