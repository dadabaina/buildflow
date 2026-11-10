<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un bon de commande créé automatiquement à l'approbation d'une demande
 * d'approvisionnement n'a pas encore de fournisseur : il est choisi ensuite
 * par l'acheteur. Le fournisseur reste obligatoire pour valider le BC
 * (contrôle applicatif dans PurchaseOrderController::updateStatus).
 *
 * Aucune donnée modifiée ; relançable sans effet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Retour impossible s'il existe des BC brouillons sans fournisseur.
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_id')->nullable(false)->change();
        });
    }
};
