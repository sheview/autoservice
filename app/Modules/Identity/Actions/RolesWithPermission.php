<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;

/**
 * Staff roles of the current tenant that hold a permission, for other modules (e.g. a ticket given
 * to a role instead of a person), and the role names of a user there. Customer accounts' role is
 * never offered: it is not staff, whatever it allows.
 */
class RolesWithPermission
{
    public const CUSTOMER_ROLE = 'customer_it';

    /**
     * @return list<array{name: string, label: string}>
     */
    public function handle(string $permission): array
    {
        return Role::query()
            ->where('name', '!=', self::CUSTOMER_ROLE)
            ->whereHas('permissions', fn ($q) => $q->where('name', $permission))
            ->orderBy('id')
            ->get(['id', 'name', 'label'])
            ->map(fn (Role $role) => ['name' => $role->name, 'label' => $role->label ?? $role->name])
            ->all();
    }

    /**
     * The label of each of these role names (the name itself when the role is gone).
     *
     * @param  list<string|null>  $names
     * @return array<string, string>
     */
    public function labels(array $names): array
    {
        $names = array_values(array_unique(array_filter($names)));
        if ($names === []) {
            return [];
        }
        $labels = Role::query()->whereIn('name', $names)->pluck('label', 'name');

        return collect($names)->mapWithKeys(fn (string $name) => [$name => $labels[$name] ?? $name])->all();
    }

    /**
     * The names of the user's roles in the current tenant (none for a customer account).
     *
     * @return list<string>
     */
    public function of(User $user): array
    {
        return $user->customer_id === null ? $user->getRoleNames()->values()->all() : [];
    }
}
