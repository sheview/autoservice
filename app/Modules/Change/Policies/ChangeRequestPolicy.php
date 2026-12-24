<?php

namespace App\Modules\Change\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Policies\TenantPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * changes.*: staff only. Own = asked for by the user or theirs to carry out. approve decides on a
 * request and checks its result; that nobody approves their own is in MoveChange, which a
 * superadmin (who passes every policy) does not get around.
 */
class ChangeRequestPolicy extends TenantPolicy
{
    protected string $resource = 'changes';

    protected ?string $branchColumn = null;

    protected ?string $customerColumn = null;

    public function approve(User $user, Model $change): bool
    {
        return $this->permits($user, 'approve') && $this->inScope($user, $change, 'approve');
    }

    protected function permits(User $user, string $ability): bool
    {
        return $user->customer_id === null && parent::permits($user, $ability);
    }

    protected function owns(User $user, Model $model): bool
    {
        return in_array($user->id, [$model->getAttribute('created_by'), $model->getAttribute('implementer_id')], true);
    }
}
