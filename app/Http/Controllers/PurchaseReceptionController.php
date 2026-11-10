<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\PurchaseReception;
use App\Notifications\SupplyRequestDelivered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Réception d'un bon de commande : enregistre les quantités livrées (totales
 * ou partielles), crée automatiquement les entrées en stock dans le dépôt pour
 * les lignes liées à un matériau, puis recalcule le statut de livraison du BC.
 */
class PurchaseReceptionController extends Controller
{
    public function create(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('purchase_orders.receive');
        $this->authorizeWarehouseScope($purchaseOrder->warehouse_id);

        if (! $purchaseOrder->canReceive()) {
            return redirect()->route('purchase-orders.show', $purchaseOrder)
                ->with('error', 'Seul un BC validé ou partiellement livré peut être réceptionné.');
        }

        $purchaseOrder->load(['items.material', 'supplier', 'project', 'warehouse']);
        $warehouses = $this->scopeToWarehouses(currentCompany()->warehouses()->active(), 'warehouses.id')
            ->orderBy('name')->get();

        return view('purchase-orders.receive', compact('purchaseOrder', 'warehouses'));
    }

    public function store(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->authorize('purchase_orders.receive');
        $this->authorizeWarehouseScope($purchaseOrder->warehouse_id);

        if (! $purchaseOrder->canReceive()) {
            return redirect()->route('purchase-orders.show', $purchaseOrder)
                ->with('error', 'Seul un BC validé ou partiellement livré peut être réceptionné.');
        }

        $validated = $request->validate([
            'reception_date'    => ['required', 'date'],
            'warehouse_id'      => ['nullable', Rule::exists('warehouses', 'id')->where('company_id', currentCompany()->id)],
            'delivery_note_ref' => ['nullable', 'string', 'max:80'],
            'notes'             => ['nullable', 'string'],
            'quantities'        => ['required', 'array'],
            'quantities.*'      => ['nullable', 'numeric', 'min:0'],
        ]);

        $warehouseId = $validated['warehouse_id'] ?? null;
        if ($warehouseId) {
            $this->authorizeWarehouseScope((int) $warehouseId);
        }

        $reception = DB::transaction(function () use ($validated, $purchaseOrder, $warehouseId) {
            // Verrou : deux réceptions simultanées ne doivent pas dépasser la quantité commandée.
            $items = $purchaseOrder->items()->with('material')->lockForUpdate()->get()->keyBy('id');

            $lines = [];
            foreach ($validated['quantities'] as $itemId => $qty) {
                $qty  = round((float) $qty, 3);
                $item = $items->get((int) $itemId);
                if ($qty <= 0) {
                    continue;
                }
                if (! $item) {
                    throw ValidationException::withMessages(['quantities' => 'Ligne de commande invalide.']);
                }
                if ($qty > $item->remainingQuantity() + 0.0005) {
                    throw ValidationException::withMessages([
                        "quantities.$itemId" => "« {$item->description} » : au plus {$item->remainingQuantity()} {$item->unit} restent à recevoir.",
                    ]);
                }
                $lines[] = [$item, $qty];
            }

            if (empty($lines)) {
                throw ValidationException::withMessages(['quantities' => 'Saisissez au moins une quantité reçue.']);
            }
            $needsStock = collect($lines)->contains(fn ($l) => $l[0]->material_id);
            if ($needsStock && ! $warehouseId) {
                throw ValidationException::withMessages(['warehouse_id' => 'Choisissez le dépôt où entrent les matériaux reçus.']);
            }

            $reception = PurchaseReception::create([
                'company_id'        => $purchaseOrder->company_id,
                'purchase_order_id' => $purchaseOrder->id,
                'warehouse_id'      => $warehouseId,
                'received_by'       => Auth::id(),
                'reception_date'    => $validated['reception_date'],
                'delivery_note_ref' => $validated['delivery_note_ref'] ?? null,
                'notes'             => $validated['notes'] ?? null,
            ]);

            foreach ($lines as [$item, $qty]) {
                $movement = null;
                if ($item->material_id) {
                    $movement = $purchaseOrder->company->stockMovements()->create([
                        'warehouse_id'  => $warehouseId,
                        'material_id'   => $item->material_id,
                        'created_by'    => Auth::id(),
                        'item_name'     => $item->material->name ?? $item->description,
                        'unit'          => $item->unit ?: ($item->material->unit ?? 'u'),
                        'type'          => 'entree',
                        'quantity'      => $qty,
                        'unit_cost'     => $item->unit_price,
                        'reference'     => mb_substr($purchaseOrder->reference
                            . ($reception->delivery_note_ref ? ' / BL ' . $reception->delivery_note_ref : ''), 0, 80),
                        'notes'         => 'Réception du BC ' . $purchaseOrder->reference,
                        'movement_date' => $validated['reception_date'],
                    ]);
                }

                $reception->items()->create([
                    'purchase_order_item_id' => $item->id,
                    'quantity'               => $qty,
                    'stock_movement_id'      => $movement?->id,
                ]);
                $item->update(['received_quantity' => (float) $item->received_quantity + $qty]);
            }

            $purchaseOrder->refreshDeliveryStatus();

            return $reception;
        });

        $purchaseOrder->refresh();
        \App\Models\ProjectLog::log(
            $purchaseOrder->project_id,
            'bc_received',
            "Réception sur le BC {$purchaseOrder->reference} ({$reception->items()->count()} ligne(s))"
                . ($reception->warehouse ? " au dépôt {$reception->warehouse->name}" : '')
                . " — statut : {$purchaseOrder->status_libelle}."
        );

        $requester = $purchaseOrder->supplyRequest?->requester;
        if ($requester && $requester->id !== Auth::id()) {
            try {
                $requester->notify(new SupplyRequestDelivered($purchaseOrder->supplyRequest, $purchaseOrder));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return redirect()->route('purchase-orders.show', $purchaseOrder)
            ->with('success', 'Réception enregistrée' . ($reception->warehouse ? ', stock mis à jour.' : '.'));
    }
}
