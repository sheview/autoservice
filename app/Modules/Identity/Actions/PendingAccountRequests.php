<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Models\User;

/**
 * How many requests for an account wait for this user to answer (0 for who does not manage users).
 */
class PendingAccountRequests
{
    public function handle(User $user): int
    {
        return $user->can('create', User::class)
            ? AccountRequest::where('status', AccountRequest::STATUS_PENDING)->count()
            : 0;
    }
}
