<?php

use App\Modules\Identity\Actions\SyncPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Purchasing now decides on issue/loan requests (PermissionCatalog::DEFAULT_ROLES): a waiting
 * request is on the "my work" of everyone who may approve it, and whoever approves it hands it
 * out. Gives the purchasing role of every company the grant; a grant a company already has is
 * left as it is. Runs across every tenant on purpose (platform data change, by role name and permission).
 */
return new class extends Migration
{
    private const GRANTS = ['asset-checkouts.approve' => 'all'];

    public function up(): void
    {
        app(SyncPermissions::class)->handle();
        $permissions = DB::table('permissions')->pluck('id', 'name');

        foreach (DB::table('roles')->where('name', 'purchasing')->pluck('id') as $roleId) {
            foreach (self::GRANTS as $permission => $scope) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'role_id' => $roleId, 'permission_id' => $permissions[$permission], 'scope' => $scope,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $roles = DB::table('roles')->where('name', 'purchasing')->pluck('id');
        $permissions = DB::table('permissions')->whereIn('name', array_keys(self::GRANTS))->pluck('id');
        DB::table('role_has_permissions')->whereIn('role_id', $roles)->whereIn('permission_id', $permissions)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
