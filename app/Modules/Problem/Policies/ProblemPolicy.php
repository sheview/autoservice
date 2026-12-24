<?php

namespace App\Modules\Problem\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Policies\TenantPolicy;
use Illuminate\Database\Eloquent\Model;

/** problems.*: staff only. Own = opened by the user or theirs to look into. */
class ProblemPolicy extends TenantPolicy
{
    protected string $resource = 'problems';

    protected ?string $branchColumn = null;

    protected ?string $customerColumn = null;

    protected function permits(User $user, string $ability): bool
    {
        return $user->customer_id === null && parent::permits($user, $ability);
    }

    protected function owns(User $user, Model $model): bool
    {
        return in_array($user->id, [$model->getAttribute('created_by'), $model->getAttribute('owner_id')], true);
    }
}
