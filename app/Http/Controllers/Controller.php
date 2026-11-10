<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;

abstract class Controller
{
    use AuthorizesRequests;

    /**
     * Restreint l'accès à un chantier pour le rôle "chef_chantier" à ses seuls
     * chantiers assignés (table project_managers). Les autres rôles gardent
     * l'accès société existant (déjà filtré par CompanyScope) : cette méthode
     * ne fait rien pour eux.
     */
    protected function authorizeProjectScope(int $projectId): void
    {
        $user = Auth::user();
        if ($user->hasRole('chef_chantier')) {
            abort_unless($user->managesProject($projectId), 403);
        }
    }

    /**
     * Dépôts accessibles au magasinier connecté (table warehouse_user), ou null
     * si l'utilisateur n'est pas magasinier (pas de restriction par dépôt).
     *
     * @return int[]|null
     */
    protected function warehouseScopeIds(): ?array
    {
        $user = Auth::user();
        if (! $user->hasRole('magasinier')) {
            return null;
        }

        return $user->managedWarehouses()->pluck('warehouses.id')->map(fn ($id) => (int) $id)->all();
    }

    /** Restreint un magasinier à ses seuls dépôts assignés ; sans effet pour les autres rôles. */
    protected function authorizeWarehouseScope(?int $warehouseId): void
    {
        $ids = $this->warehouseScopeIds();
        if ($ids !== null) {
            abort_unless($warehouseId !== null && in_array($warehouseId, $ids, true), 403);
        }
    }

    /** Applique le périmètre magasinier à une requête portant une colonne warehouse_id (ou id pour les dépôts). */
    protected function scopeToWarehouses($query, string $column = 'warehouse_id')
    {
        $ids = $this->warehouseScopeIds();

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }
}
