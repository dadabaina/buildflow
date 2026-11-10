<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Material;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplyRequest;
use App\Models\SupplyRequestItem;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PurchaseOrderController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('purchase_orders.view');

        $query = $this->scopeToWarehouses(
            PurchaseOrder::with(['project', 'supplier', 'createdBy', 'warehouse'])->latest(),
            'purchase_orders.warehouse_id'
        );

        if ($s = $request->input('search')) {
            $query->where(function ($q) use ($s) {
                $q->where('reference', 'like', "%{$s}%")
                  ->orWhereHas('supplier', fn($q2) => $q2->where('name', 'like', "%{$s}%"));
            });
        }
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($projectId = $request->input('project_id')) {
            $query->where('project_id', $projectId);
        }

        $purchaseOrders = $query->paginate(25)->withQueryString();
        $projects       = Project::orderBy('name')->get();

        return view('purchase-orders.index', compact('purchaseOrders', 'projects'));
    }

    public function create(Request $request)
    {
        $this->authorize('purchase_orders.create');

        $supplyRequest = null;
        $prefill       = null;
        if ($request->filled('supply_request_id')) {
            $supplyRequest = SupplyRequest::with('items.material')->findOrFail($request->input('supply_request_id'));
            if (! $supplyRequest->canBeOrdered()) {
                return redirect()->route('supply-requests.show', $supplyRequest)
                    ->with('error', 'Seule une demande approuvée peut être commandée.');
            }
            $prefill = $supplyRequest->items
                ->map(fn (SupplyRequestItem $i) => [
                    'material_id'            => $i->material_id,
                    'supply_request_item_id' => $i->id,
                    'description'            => $i->description,
                    'quantity'               => $i->remainingToOrder(),
                    'unit'                   => $i->unit,
                    'unit_price'             => 0,
                ])
                ->filter(fn ($line) => $line['quantity'] > 0)
                ->values()
                ->all();
        }

        return view('purchase-orders.form', array_merge($this->formData(), [
            'selected'      => $supplyRequest?->project_id ?? $request->input('project_id'),
            'selectedSupplier' => $request->input('supplier_id'),
            'supplyRequest' => $supplyRequest,
            'prefillItems'  => $prefill,
        ]));
    }

    public function store(Request $request)
    {
        $this->authorize('purchase_orders.create');
        $data  = $this->validateOrder($request);
        $items = $this->validateItems($request, $data['supply_request_id'] ?? null);
        $data['created_by'] = Auth::id();

        $po = DB::transaction(function () use ($data, $items) {
            $po = PurchaseOrder::create($data);
            $this->syncItems($po, $items);
            return $po;
        });

        $po->supplyRequest?->refreshOrderStatus();

        \App\Models\ProjectLog::log(
            $po->project_id,
            'bc_created',
            "Nouveau Bon de Commande créé : {$po->reference} auprès de " . ($po->supplier->name ?? 'fournisseur à définir') . '.'
                . ($po->supplyRequest ? " (demande {$po->supplyRequest->reference})" : '')
        );

        return redirect()->route('purchase-orders.index')
            ->with('success', 'Bon de commande créé.');
    }

    public function show(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('purchase_orders.view');
        $this->authorizeWarehouseScope($purchaseOrder->warehouse_id);

        $purchaseOrder->load([
            'project', 'supplier', 'createdBy', 'warehouse', 'supplyRequest',
            'items.material', 'receptions.items', 'receptions.receiver', 'receptions.warehouse', 'expenses',
        ]);
        return view('purchase-orders.show', compact('purchaseOrder'));
    }

    public function edit(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('purchase_orders.edit');
        if (! $purchaseOrder->isEditable()) {
            return back()->with('error', 'Seuls les BCs en brouillon ou validés, sans réception, peuvent être modifiés.');
        }
        $purchaseOrder->load(['items', 'supplyRequest']);

        return view('purchase-orders.form', array_merge($this->formData(), [
            'purchaseOrder' => $purchaseOrder,
            'supplyRequest' => $purchaseOrder->supplyRequest,
            'prefillItems'  => null,
        ]));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder)
    {
        $this->authorize('purchase_orders.edit');
        if (! $purchaseOrder->isEditable()) {
            return back()->with('error', 'Seuls les BCs en brouillon ou validés, sans réception, peuvent être modifiés.');
        }
        $data = $this->validateOrder($request);
        // Le lien vers la demande d'origine ne change pas après création.
        $data['supply_request_id'] = $purchaseOrder->supply_request_id;
        $items = $this->validateItems($request, $purchaseOrder->supply_request_id, $purchaseOrder->id);

        DB::transaction(function () use ($data, $items, $purchaseOrder) {
            $purchaseOrder->update($data);
            $purchaseOrder->items()->delete();
            $this->syncItems($purchaseOrder, $items);
        });

        $purchaseOrder->supplyRequest?->refreshOrderStatus();

        \App\Models\ProjectLog::log(
            $purchaseOrder->project_id,
            'bc_updated',
            "Le Bon de Commande {$purchaseOrder->reference} a été mis à jour."
        );

        return redirect()->route('purchase-orders.show', $purchaseOrder)
            ->with('success', 'Bon de commande mis à jour.');
    }

    public function destroy(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('purchase_orders.delete');
        if ($purchaseOrder->receptions()->exists()) {
            return back()->with('error', 'Ce BC a déjà des réceptions enregistrées (entrées en stock) : il ne peut pas être supprimé.');
        }

        $projectId     = $purchaseOrder->project_id;
        $ref           = $purchaseOrder->reference;
        $supplyRequest = $purchaseOrder->supplyRequest;
        $purchaseOrder->delete();
        $supplyRequest?->refreshOrderStatus();

        \App\Models\ProjectLog::log(
            $projectId,
            'bc_deleted',
            "Le Bon de Commande {$ref} a été supprimé."
        );

        return redirect()->route('purchase-orders.index')
            ->with('success', 'Bon de commande supprimé.');
    }

    public function updateStatus(Request $request, PurchaseOrder $purchaseOrder)
    {
        $request->validate(['status' => 'required|string']);
        $newStatus = $request->input('status');

        // Valider engage la dépense : permission dédiée. Annuler / clôturer : droit de modification.
        $this->authorize($newStatus === 'valide' ? 'purchase_orders.validate' : 'purchase_orders.edit');

        if (! $purchaseOrder->canTransitionTo($newStatus)) {
            return back()->with('error', 'Transition de statut invalide.');
        }
        if ($newStatus === 'valide' && $purchaseOrder->items()->doesntExist()) {
            return back()->with('error', 'Un BC sans ligne ne peut pas être validé.');
        }
        if ($newStatus === 'valide' && ! $purchaseOrder->supplier_id) {
            return back()->with('error', 'Choisissez le fournisseur (bouton « Modifier ») avant de valider ce BC.');
        }
        if ($newStatus === 'annule' && $purchaseOrder->receptions()->exists()) {
            return back()->with('error', 'Un BC déjà (partiellement) réceptionné ne peut pas être annulé.');
        }

        $oldStatusLib = $purchaseOrder->status_libelle;
        $purchaseOrder->update(['status' => $newStatus]);
        $newStatusLib = $purchaseOrder->fresh()->status_libelle;
        $purchaseOrder->supplyRequest?->refreshOrderStatus();

        \App\Models\ProjectLog::log(
            $purchaseOrder->project_id,
            'bc_status_updated',
            "Le BC {$purchaseOrder->reference} est passé de '{$oldStatusLib}' à '{$newStatusLib}'."
        );

        return back()->with('success', 'Statut mis à jour : ' . $newStatusLib);
    }

    /**
     * Convertit en dépenses les quantités reçues qui ne l'ont pas encore été.
     * Rejouable sans doublon : chaque ligne mémorise la quantité déjà convertie.
     */
    public function convertToExpense(PurchaseOrder $purchaseOrder)
    {
        $this->authorize('expenses.create');

        if (! in_array($purchaseOrder->status, ['livre', 'partiellement_livre'])) {
            return back()->with('error', 'Seul un BC livré (ou partiellement livré) peut être converti en dépense.');
        }

        $companyId = Auth::user()->company_id;
        $count = DB::transaction(function () use ($purchaseOrder, $companyId) {
            $count = 0;
            foreach ($purchaseOrder->items()->lockForUpdate()->get() as $item) {
                $quantity = $item->pendingExpenseQuantity();
                if ($quantity <= 0) {
                    continue;
                }
                Expense::create([
                    'company_id'        => $companyId,
                    'project_id'        => $purchaseOrder->project_id,
                    'supplier_id'       => $purchaseOrder->supplier_id,
                    'purchase_order_id' => $purchaseOrder->id,
                    'created_by'        => Auth::id(),
                    'description'       => $item->description,
                    'expense_date'      => now()->toDateString(),
                    'quantity'          => $quantity,
                    'unit'              => $item->unit,
                    'unit_price'        => $item->unit_price,
                    'status'            => 'saisie',
                    'notes'             => 'Converti depuis BC ' . $purchaseOrder->reference,
                ]);
                $item->update(['expensed_quantity' => (float) $item->expensed_quantity + $quantity]);
                $count++;
            }
            return $count;
        });

        if ($count === 0) {
            return back()->with('error', 'Toutes les quantités reçues de ce BC ont déjà été converties en dépenses.');
        }

        \App\Models\ProjectLog::log(
            $purchaseOrder->project_id,
            'bc_converted',
            "Le BC {$purchaseOrder->reference} a été converti en dépenses réelles ({$count} ligne(s))."
        );

        return redirect()->route('purchase-orders.show', $purchaseOrder)
            ->with('success', "BC converti en {$count} dépense(s).");
    }

    /* ── Helpers ─────────────────────────────────────────────── */

    private function formData(): array
    {
        $company = currentCompany();
        $projects = Project::with('warehouses:id,project_id')->orderBy('name')->get();

        return [
            'projects'   => $projects,
            'suppliers'  => Supplier::orderBy('name')->get(),
            'warehouses' => $company->warehouses()->active()->orderBy('name')->get(),
            'materials'  => Material::where('is_active', true)->orderBy('name')->get(['id', 'name', 'unit']),
            // Dépôt proposé par défaut quand on choisit un chantier
            'projectWarehouses' => $projects->mapWithKeys(fn ($p) => [$p->id => $p->warehouses->first()?->id])->filter(),
        ];
    }

    private function validateOrder(Request $request): array
    {
        $companyId = currentCompany()->id;

        return $request->validate([
            'project_id'          => ['required', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'supplier_id'         => ['required', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'warehouse_id'        => ['nullable', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'supply_request_id'   => ['nullable', Rule::exists('supply_requests', 'id')->where('company_id', $companyId)],
            'order_date'          => ['required', 'date'],
            'delivery_date'       => ['nullable', 'date', 'after_or_equal:order_date'],
            'tva_rate'            => ['required', 'numeric', 'min:0', 'max:100'],
            'delivery_conditions' => ['nullable', 'string'],
            'notes'               => ['nullable', 'string'],
        ]);
    }

    /**
     * Valide les lignes. Une ligne liée à une demande d'approvisionnement ne
     * peut pas dépasser la quantité restant à commander sur cette demande.
     */
    private function validateItems(Request $request, ?int $supplyRequestId, ?int $excludePoId = null): array
    {
        $companyId = currentCompany()->id;
        $request->validate([
            'items'                          => ['required', 'array', 'min:1'],
            'items.*.description'            => ['nullable', 'string', 'max:255'],
            'items.*.material_id'            => ['nullable', Rule::exists('materials', 'id')->where('company_id', $companyId)],
            'items.*.supply_request_item_id' => ['nullable', 'integer'],
            'items.*.quantity'               => ['nullable', 'numeric', 'min:0.001'],
            'items.*.unit'                   => ['nullable', 'string', 'max:30'],
            'items.*.unit_price'             => ['nullable', 'numeric', 'min:0'],
        ]);

        $items = collect($request->input('items', []))
            ->filter(fn ($item) => ! empty($item['description']))
            ->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Ajoutez au moins une ligne avec une description.']);
        }

        if ($supplyRequestId) {
            $requestItems = SupplyRequestItem::where('supply_request_id', $supplyRequestId)->get()->keyBy('id');
            foreach ($items as $idx => $item) {
                $sriId = $item['supply_request_item_id'] ?? null;
                if (! $sriId) {
                    continue;
                }
                $sri = $requestItems->get((int) $sriId);
                if (! $sri) {
                    throw ValidationException::withMessages(["items.$idx.supply_request_item_id" => 'Ligne de demande invalide.']);
                }
                $orderedElsewhere = (float) $sri->purchaseOrderItems()
                    ->whereHas('purchaseOrder', fn ($q) => $q->where('status', '!=', 'annule')
                        ->when($excludePoId, fn ($q2) => $q2->where('purchase_orders.id', '!=', $excludePoId)))
                    ->sum('quantity');
                $allowed = round((float) $sri->quantity - $orderedElsewhere, 3);
                if ((float) ($item['quantity'] ?? 0) > $allowed + 0.0005) {
                    throw ValidationException::withMessages([
                        "items.$idx.quantity" => "« {$sri->description} » : au plus {$allowed} {$sri->unit} restent à commander sur la demande.",
                    ]);
                }
            }
        } else {
            $items = $items->map(fn ($item) => array_merge($item, ['supply_request_item_id' => null]));
        }

        return $items->all();
    }

    private function syncItems(PurchaseOrder $po, array $items): void
    {
        foreach ($items as $i => $item) {
            $po->items()->create([
                'material_id'            => $item['material_id'] ?? null,
                'supply_request_item_id' => $item['supply_request_item_id'] ?? null,
                'description'            => $item['description'],
                'quantity'               => (float) ($item['quantity'] ?? 1),
                'unit'                   => $item['unit'] ?? null,
                'unit_price'             => (float) ($item['unit_price'] ?? 0),
                'sort_order'             => $i,
            ]);
        }
        $po->recalcTotals();
    }
}
