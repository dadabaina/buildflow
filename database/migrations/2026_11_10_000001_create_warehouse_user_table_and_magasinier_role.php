<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rôle "magasinier" : responsable d'un ou plusieurs dépôts (table warehouse_user).
 * Il ne voit et ne mouvemente que le stock des dépôts qui lui sont assignés
 * (voir App\Http\Controllers\Controller::authorizeWarehouseScope).
 *
 * Le rôle est créé en global (company_id NULL), comme chef_chantier, pour être
 * disponible dans toutes les sociétés sans relancer le seeder.
 *
 * Fusion des rôles "Magasinier" créés à la main avant cette migration (quelle
 * que soit la casse ou la société) : leurs utilisateurs sont basculés sur le
 * rôle global et leurs permissions sont conservées (ajoutées au rôle global),
 * puis l'ancien rôle est supprimé. Aucune autre donnée n'est modifiée.
 *
 * Écrit en requêtes DB directes (pas de modèles Spatie) pour ne pas dépendre
 * du cache des permissions pendant la migration.
 */
return new class extends Migration
{
    private const BASE_PERMISSIONS = ['warehouses.view', 'stock.view', 'stock.create', 'materials.view'];

    public function up(): void
    {
        Schema::create('warehouse_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['warehouse_id', 'user_id']);
        });

        DB::transaction(function () {
            $now = now();

            // 1. Permissions de base (normalement déjà présentes)
            foreach (self::BASE_PERMISSIONS as $perm) {
                DB::table('permissions')->insertOrIgnore([
                    'name' => $perm, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            // 2. Rôle global "magasinier"
            $roleId = DB::table('roles')
                ->whereNull('company_id')->where('guard_name', 'web')
                ->whereRaw('BINARY name = ?', ['magasinier'])
                ->value('id');
            if (! $roleId) {
                $roleId = DB::table('roles')->insertGetId([
                    'company_id' => null, 'name' => 'magasinier', 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            // 3. Anciens rôles "Magasinier" créés à la main
            $legacyIds = DB::table('roles')
                ->where('guard_name', 'web')
                ->whereRaw('LOWER(name) = ?', ['magasinier'])
                ->where('id', '!=', $roleId)
                ->pluck('id');

            // 4. Permissions = base + celles des anciens rôles (option A : rien n'est perdu)
            $permissionIds = DB::table('permissions')
                ->where('guard_name', 'web')
                ->whereIn('name', self::BASE_PERMISSIONS)
                ->pluck('id')
                ->merge(DB::table('role_has_permissions')->whereIn('role_id', $legacyIds)->pluck('permission_id'))
                ->unique();

            DB::table('role_has_permissions')->insertOrIgnore(
                $permissionIds->map(fn ($pid) => ['permission_id' => $pid, 'role_id' => $roleId])->values()->all()
            );

            // 5. Bascule des utilisateurs des anciens rôles vers le rôle global
            $assignments = DB::table('model_has_roles')->whereIn('role_id', $legacyIds)->get();
            foreach ($assignments as $a) {
                DB::table('model_has_roles')->insertOrIgnore([
                    'role_id'    => $roleId,
                    'model_type' => $a->model_type,
                    'model_id'   => $a->model_id,
                    'company_id' => $a->company_id,
                ]);
            }

            // 6. Suppression des anciens rôles (et de leurs liens)
            DB::table('model_has_roles')->whereIn('role_id', $legacyIds)->delete();
            DB::table('role_has_permissions')->whereIn('role_id', $legacyIds)->delete();
            DB::table('roles')->whereIn('id', $legacyIds)->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Ne supprime que la table des affectations : le rôle "magasinier" est
     * conservé car des utilisateurs (y compris ceux des anciens rôles fusionnés)
     * en dépendent, et la fusion ne peut pas être annulée.
     */
    public function down(): void
    {
        Schema::dropIfExists('warehouse_user');
    }
};
