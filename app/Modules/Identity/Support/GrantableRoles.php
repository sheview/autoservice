<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Collection;

/**
 * Which roles someone who manages users may give. The roles that run the accounts themselves (the
 * administrator, and any role with users.manage or roles.manage) are given, and the people who have
 * them changed, only by someone who may set up roles or has that very role: users.manage alone is no
 * way to more rights.
 */
class GrantableRoles
{
    public const NEEDS = 'roles.manage';

    private const POWERS = ['users.manage', 'roles.manage'];

    /** @return Collection<int, Role> by label */
    public static function for(User $by): Collection
    {
        $all = $by->checkPermissionTo(self::NEEDS);
        $own = $by->roles->modelKeys();

        return Role::query()->with('permissions:id,name')->orderBy('label')->get()
            ->filter(fn (Role $role) => $all || in_array($role->id, $own, true) || ! self::isPowerful($role))->values();
    }

    /** @return list<string> */
    public static function names(User $by): array
    {
        return self::for($by)->pluck('name')->all();
    }

    /** Whether $by may change $user's account: someone with a powerful role only as above, or themself. */
    public static function mayChange(User $by, User $user): bool
    {
        return $by->is($user) || $by->checkPermissionTo(self::NEEDS)
            || ! $user->roles()->with('permissions:id,name')->get()->contains(
                fn (Role $role) => self::isPowerful($role) && ! $by->roles->contains('id', $role->id));
    }

    private static function isPowerful(Role $role): bool
    {
        return $role->name === PermissionCatalog::ADMIN_ROLE || $role->permissions->pluck('name')->intersect(self::POWERS)->isNotEmpty();
    }
}
