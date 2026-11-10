<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Circuit d'achat (phases 1 à 3) :
 *  - un bon de commande connaît son dépôt de livraison, et chaque ligne son matériau ;
 *  - les réceptions (totales ou partielles) créent les entrées en stock ;
 *  - la conversion en dépense se fait une seule fois par quantité reçue (expensed_quantity),
 *    et chaque dépense garde le lien vers son bon de commande.
 *
 * Uniquement des ajouts : nouvelles tables, colonnes facultatives ou à 0 par défaut.
 * Relançable : chaque étape est sautée si elle a déjà été appliquée (utile si
 * une exécution précédente a été interrompue, MySQL n'annulant pas les DDL).
 */
return new class extends Migration
{
    /** permission => rôles qui la reçoivent (rôles société ou globaux portant ce nom) */
    private const GRANTS = [
        'purchase_orders.validate' => ['super_admin', 'admin', 'manager'],
        'purchase_orders.receive'  => ['super_admin', 'admin', 'manager', 'magasinier'],
        'purchase_orders.view'     => ['magasinier'],
    ];

    public function up(): void
    {
        $this->addForeignColumn('purchase_orders', 'warehouse_id', 'warehouses', 'supplier_id');
        $this->addForeignColumn('purchase_order_items', 'material_id', 'materials', 'purchase_order_id');
        if (! Schema::hasColumn('purchase_order_items', 'received_quantity')) {
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $table->decimal('received_quantity', 12, 3)->default(0)->after('quantity');
            });
        }
        if (! Schema::hasColumn('purchase_order_items', 'expensed_quantity')) {
            Schema::table('purchase_order_items', function (Blueprint $table) {
                $table->decimal('expensed_quantity', 12, 3)->default(0)->after('received_quantity');
            });
        }
        $this->addForeignColumn('expenses', 'purchase_order_id', 'purchase_orders', 'supplier_id');

        if (! Schema::hasTable('purchase_receptions')) Schema::create('purchase_receptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('received_by')->constrained('users');
            $table->date('reception_date');
            $table->string('delivery_note_ref', 80)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'purchase_order_id']);
        });

        if (! Schema::hasTable('purchase_reception_items')) Schema::create('purchase_reception_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_reception_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->foreignId('stock_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        $this->grantPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_reception_items');
        Schema::dropIfExists('purchase_receptions');

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_order_id');
        });
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('material_id');
            $table->dropColumn(['received_quantity', 'expensed_quantity']);
        });
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('warehouse_id');
        });
        // Les permissions sont conservées (sans effet sans les écrans associés).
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

    private function grantPermissions(): void
    {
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
};
