<?php

use App\Modules\Identity\Actions\SyncPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Problem and change management: gives the roles of every company what a new company's roles get
 * (PermissionCatalog::DEFAULT_ROLES), and central staff theirs. Approving changes is the company
 * admin's only. Runs across every tenant on purpose (platform data change, by role name and permission).
 */
return new class extends Migration
{
    private const GRANTS = [
        'admin_company' => [
            'problems.view' => 'all', 'problems.create' => 'all', 'problems.update' => 'all',
            'changes.view' => 'all', 'changes.create' => 'all', 'changes.update' => 'all', 'changes.approve' => 'all',
        ],
        'helpdesk' => [
            'problems.view' => 'all', 'problems.create' => 'all', 'problems.update' => 'all',
            'changes.view' => 'all', 'changes.create' => 'all', 'changes.update' => 'all',
        ],
        'technician' => [
            'problems.view' => 'all', 'problems.create' => 'own', 'problems.update' => 'own',
            'changes.view' => 'all', 'changes.create' => 'own', 'changes.update' => 'own',
        ],
        // Central staff of the platform, who work inside the companies.
        'central_helpdesk' => [
            'problems.view' => 'all', 'problems.create' => 'all', 'problems.update' => 'all',
            'changes.view' => 'all', 'changes.create' => 'all', 'changes.update' => 'all',
        ],
        'central_technician' => ['problems.view' => 'all', 'changes.view' => 'all'],
    ];

    public function up(): void
    {
        app(SyncPermissions::class)->handle();
        $permissions = DB::table('permissions')->pluck('id', 'name');

        foreach (self::GRANTS as $role => $grants) {
            foreach (DB::table('roles')->where('name', $role)->pluck('id') as $roleId) {
                foreach ($grants as $permission => $scope) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'role_id' => $roleId, 'permission_id' => $permissions[$permission], 'scope' => $scope,
                    ]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissions = DB::table('permissions')->whereIn('name', array_keys(self::GRANTS['admin_company']))->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $permissions)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
