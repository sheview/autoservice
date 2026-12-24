<?php

namespace App\Modules\Identity\Exports;

use App\Modules\Identity\Actions\ImportUsers;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\CrossTenant\LinkedAccounts;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * The user list as an Excel sheet with the columns of ImportUsers, so the file can be added to and
 * imported again. The password column is always empty: only its hash is known.
 */
class UsersExport implements FromQuery, ShouldAutoSize, WithHeadings, WithMapping
{
    use Exportable;

    /**
     * @param  Builder<User>  $query
     * @param  array<int, string>  $customerCodes  customer id => code
     */
    public function __construct(private Builder $query, private array $customerCodes) {}

    public function query(): Builder
    {
        return $this->query;
    }

    public function headings(): array
    {
        return array_map(fn (string $column) => __("identity.imports.columns.{$column}"), ImportUsers::COLUMNS);
    }

    /**
     * @param  User  $user
     */
    public function map($user): array
    {
        $role = $user->roles->first();

        $values = [
            'name' => $user->name,
            'email' => $user->email,
            'main_email' => $user->login_user_id !== null ? app(LinkedAccounts::class)->emailOf($user->login_user_id) : null,
            'password' => null,
            'role' => $role?->label ?: $role?->name,
            'branch' => $user->branch?->code,
            'department' => $user->department?->name,
            'customer' => $this->customerCodes[$user->customer_id] ?? null,
            'employee_code' => $user->employee_code,
            'position' => $user->position,
            'phone' => $user->phone,
            'service_lines' => implode(', ', array_map(fn (string $line) => __("ui.service_lines.{$line}"), $user->service_lines ?? [])),
            'is_active' => __($user->is_active ? 'ui.common.active' : 'ui.common.inactive'),
        ];

        return array_map(fn (string $column) => $values[$column], ImportUsers::COLUMNS);
    }
}
