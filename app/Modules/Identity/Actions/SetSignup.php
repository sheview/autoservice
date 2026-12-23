<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Support\Signup;
use App\Modules\Tenancy\Models\Tenant;

/**
 * Switches the company's sign-up page on or off (Support\Signup).
 */
class SetSignup
{
    public function handle(Tenant $tenant, bool $enabled): void
    {
        $tenant->settings = [...$tenant->settings, Signup::SETTING => $enabled];
        $tenant->save();

        activity()->performedOn($tenant)->event('signup_changed')
            ->withProperties(['attributes' => [Signup::SETTING => $enabled]])
            ->log($enabled ? 'เปิดหน้าขอเปิดบัญชี' : 'ปิดหน้าขอเปิดบัญชี');
    }
}
