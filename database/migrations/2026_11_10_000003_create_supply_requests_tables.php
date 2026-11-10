<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Demandes d'approvisionnement (phase 4) : un besoin exprimé par le terrain
 * (chef de chantier, magasinier...), approuvé par un manager/admin, puis
 * transformé en un ou plusieurs bons de commande (un par fournisseur).
 *
 * Uniquement des ajouts. Relançable si une exécution précédente a été interrompue.
 */
return new class extends Migration
{
    private const GRANTS = [
        'supply_requests.view'    => ['super_admin', 'admin', 'manager', 'chef_chantier', 'magasinier'],
        'supply_requests.create'  => ['super_admin', 'admin', 'manager', 'chef_chantier', 'magasinier'],
        'supply_requests.approve' => ['super_admin', 'admin', 'manager'],
        'supply_requests.delete'  => ['super_admin', 'admin'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('supply_requests')) Schema::create('supply_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference')->unique();
            $table->date('needed_by')->nullable();
            $table->string('priority', 20)->default('normale');
            $table->string('status', 20)->default('brouillon');
            $table->text('notes')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });

        if (! Schema::hasTable('supply_request_items')) Schema::create('supply_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description');
            $table->decimal('quantity', 12, 3);
            $table->string('unit', 30)->nullable();
            $table->string('notes')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        $this->addForeignColumn('purchase_orders', 'supply_request_id', 'supply_requests', 'warehouse_id');
        $this->addForeignColumn('purchase_order_items', 'supply_request_item_id', 'supply_request_items', 'material_id');

        $now = now();
        foreach (self::GRANTS as $permission => $roleNames) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $permission, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            $roleIds = DB::table('roles')->where('guard_name', 'web')->whereIn('name', $roleNames)->pluck('id');
            DB::table('role_has_permissions')->insertOrIgnore(
                $roleIds->map(fn ($rid) => ['permission_id' => $permissionId, 'role_id' => $rid])->all()
            );
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Ajoute une colonne clé étrangère facultative, et sa contrainte, si elles manquent. */
    private function addForeignColumn(string $table, string $column, string $references, string $after): void
    {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger($column)->nullable()->after($after));
        }
        $hasFk = collect(Schema::getForeignKeys($table))->contains(fn ($fk) => $fk['columns'] === [$column]);
        if (! $hasFk) {
            Schema::table($table, fn (Blueprint $t) => $t->foreign($column)->references('id')->on($references)->nullOnDelete());
        }
    }

    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supply_request_item_id');
        });
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supply_request_id');
        });
        Schema::dropIfExists('supply_request_items');
        Schema::dropIfExists('supply_requests');
    }
};
