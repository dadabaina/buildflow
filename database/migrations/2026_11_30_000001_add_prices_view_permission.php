<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permission "prices.view" : voir les prix, coûts et montants (prix des articles,
 * coûts des mouvements de stock, totaux des bons de commande, tableau de bord financier).
 *
 * Accordée à tous les rôles existants, y compris les rôles personnalisés, pour ne rien
 * changer à leur comportement actuel, sauf au magasinier, qui ne doit pas voir de prix.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $now = now();

            DB::table('permissions')->insertOrIgnore([
                'name' => 'prices.view', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $permissionId = DB::table('permissions')
                ->where('name', 'prices.view')->where('guard_name', 'web')->value('id');

            $roleIds = DB::table('roles')
                ->where('guard_name', 'web')
                ->whereRaw('LOWER(name) != ?', ['magasinier'])
                ->pluck('id');

            DB::table('role_has_permissions')->insertOrIgnore(
                $roleIds->map(fn ($rid) => ['permission_id' => $permissionId, 'role_id' => $rid])->all()
            );
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')
            ->where('name', 'prices.view')->where('guard_name', 'web')->value('id');

        if ($permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
