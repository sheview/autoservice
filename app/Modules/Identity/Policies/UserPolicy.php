<?php

namespace App\Modules\Identity\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\GrantableRoles;
use Illuminate\Database\Eloquent\Model;

/**
 * Users of the company: users.view to see them, users.manage to add and change them. Scope
 * branch = users of the user's branch (or of none); own = only themself.
 */
class UserPolicy extends TenantPolicy
{
    protected string $resource = 'users';

    protected array $actions = ['create' => 'manage', 'update' => 'manage', 'delete' => 'manage'];

    protected ?string $customerColumn = null;

    /** Whoever runs the accounts (GrantableRoles) is changed only by someone who may set up roles. */
    public function update(User $user, Model $model): bool
    {
        return parent::update($user, $model) && GrantableRoles::mayChange($user, $model);
    }

    public function delete(User $user, Model $model): bool
    {
        return parent::delete($user, $model) && GrantableRoles::mayChange($user, $model);
    }

    protected function owns(User $user, Model $model): bool
    {
        return (int) $model->getKey() === (int) $user->id;
    }
}
