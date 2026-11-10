<?php

namespace App\Http\Controllers;

use App\Models\Material;
use App\Models\MaterialPrice;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\SupplyRequest;
use App\Models\User;
use App\Notifications\SupplyRequestDecided;
use App\Notifications\SupplyRequestSubmitted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/**
 * Demandes d'approvisionnement.
 *
 * Visibilité : un approbateur (supply_requests.approve) voit tout ; les autres
 * voient leurs propres demandes, plus celles de leurs chantiers (chef de
 * chantier) ou de leurs dépôts (magasinier).
 */
class SupplyRequestController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('supply_requests.view');

        $query = $this->visibleQuery()->with(['project', 'warehouse', 'requester'])->withCount('items')->latest();

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($projectId = $request->input('project_id')) {
            $query->where('project_id', $projectId);
        }

        $supplyRequests = $query->paginate(25)->withQueryString();
        $projects       = $this->allowedProjects();

        return view('supply-requests.index', compact('supplyRequests', 'projects'));
    }

    public function create(Request $request)
    {
        $this->authorize('supply_requests.create');

        $prefillItems = null;
        if ($request->filled('material_id')) {
            $material = Material::find($request->input('material_id'));
            if ($material) {
                $prefillItems = [[
                    'material_id' => $material->id,
                    'description' => $material->name,
                    'quantity'    => max(1, (float) $request->input('quantity', 1)),
                    'unit'        => $material->unit,
                    'notes'       => '',
                ]];
            }
        }

        return view('supply-requests.form', array_merge($this->formData(), [
            'selectedProject' => $request->input('project_id'),
            'prefillItems'    => $prefillItems,
        ]));
    }

    public function store(Request $request)
    {
        $this->authorize('supply_requests.create');
        [$data, $items] = $this->validated($request);

        $supplyRequest = DB::transaction(function () use ($data, $items) {
            $supplyRequest = SupplyRequest::create(array_merge($data, [
                'requested_by' => Auth::id(),
                'status'       => 'brouillon',
            ]));
            $this->syncItems($supplyRequest, $items);
            return $supplyRequest;
        });

        \App\Models\ProjectLog::log($supplyRequest->project_id, 'da_created',
            "Demande d'approvisionnement {$supplyRequest->reference} créée.");

        if ($request->input('action') === 'submit') {
            return $this->doSubmit($supplyRequest);
        }

        return redirect()->route('supply-requests.show', $supplyRequest)->with('success', 'Demande enregistrée en brouillon.');
    }

    public function show(SupplyRequest $supplyRequest)
    {
        $this->authorize('supply_requests.view');
        $this->authorizeVisible($supplyRequest);

        $supplyRequest->load([
            'project', 'warehouse', 'requester', 'approver',
            'items.material', 'items.purchaseOrderItems.purchaseOrder',
            'purchaseOrders.supplier',
        ]);

        return view('supply-requests.show', compact('supplyRequest'));
    }

    public function edit(SupplyRequest $supplyRequest)
    {
        $this->authorizeOwnerEdit($supplyRequest);
        $supplyRequest->load('items');

        return view('supply-requests.form', array_merge($this->formData(), [
            'supplyRequest'   => $supplyRequest,
            'selectedProject' => $supplyRequest->project_id,
            'prefillItems'    => null,
        ]));
    }

    public function update(Request $request, SupplyRequest $supplyRequest)
    {
        $this->authorizeOwnerEdit($supplyRequest);
        [$data, $items] = $this->validated($request);

        DB::transaction(function () use ($supplyRequest, $data, $items) {
            $supplyRequest->update($data);
            $supplyRequest->items()->delete();
            $this->syncItems($supplyRequest, $items);
        });

        // Ajustement par l'approbateur d'une demande déjà soumise : tracé dans l'historique.
        if ($supplyRequest->status === 'soumise') {
            \App\Models\ProjectLog::log($supplyRequest->project_id, 'da_updated',
                "Demande d'approvisionnement {$supplyRequest->reference} ajustée par " . Auth::user()->name . ' avant approbation.');
        }

        if ($request->input('action') === 'submit') {
            return $this->doSubmit($supplyRequest);
        }
        if ($request->input('action') === 'approve') {
            $this->authorize('supply_requests.approve');
            return $this->doApprove($supplyRequest->fresh());
        }

        return redirect()->route('supply-requests.show', $supplyRequest)->with('success', 'Demande mise à jour.');
    }

    public function destroy(SupplyRequest $supplyRequest)
    {
        $user = Auth::user();
        $canDelete = $user->can('supply_requests.delete')
            || ($supplyRequest->status === 'brouillon' && $supplyRequest->requested_by === $user->id);
        abort_unless($canDelete, 403);

        if ($supplyRequest->purchaseOrders()->exists()) {
            return back()->with('error', 'Cette demande a des bons de commande liés : annulez-la ou clôturez-la plutôt.');
        }

        $supplyRequest->delete();

        return redirect()->route('supply-requests.index')->with('success', 'Demande supprimée.');
    }

    public function submit(SupplyRequest $supplyRequest)
    {
        $this->authorizeOwnerEdit($supplyRequest);

        return $this->doSubmit($supplyRequest);
    }

    public function approve(SupplyRequest $supplyRequest)
    {
        $this->authorize('supply_requests.approve');

        return $this->doApprove($supplyRequest);
    }

    public function reject(Request $request, SupplyRequest $supplyRequest)
    {
        $this->authorize('supply_requests.approve');
        $validated = $request->validate(['rejection_reason' => ['required', 'string', 'max:1000']]);

        if ($supplyRequest->status !== 'soumise') {
            return back()->with('error', 'Seule une demande soumise peut être refusée.');
        }

        $supplyRequest->update([
            'status'           => 'refusee',
            'rejection_reason' => $validated['rejection_reason'],
            'approved_by'      => Auth::id(),
            'approved_at'      => now(),
        ]);

        \App\Models\ProjectLog::log($supplyRequest->project_id, 'da_rejected',
            "Demande d'approvisionnement {$supplyRequest->reference} refusée.");
        $this->notifyRequester($supplyRequest);

        return back()->with('success', 'Demande refusée.');
    }

    public function cancel(SupplyRequest $supplyRequest)
    {
        $user = Auth::user();
        abort_unless($supplyRequest->requested_by === $user->id || $user->can('supply_requests.approve'), 403);
        $this->authorizeVisible($supplyRequest);

        if (! $supplyRequest->canBeCancelled()) {
            return back()->with('error', 'Cette demande ne peut plus être annulée (bons de commande en cours).');
        }

        $supplyRequest->update(['status' => 'annulee']);
        \App\Models\ProjectLog::log($supplyRequest->project_id, 'da_cancelled',
            "Demande d'approvisionnement {$supplyRequest->reference} annulée.");

        return back()->with('success', 'Demande annulée.');
    }

    /** Clôture une demande approuvée ou commandée (reliquat abandonné ou besoin satisfait). */
    public function close(SupplyRequest $supplyRequest)
    {
        $this->authorize('supply_requests.approve');
        if (! in_array($supplyRequest->status, ['approuvee', 'commandee'], true)) {
            return back()->with('error', 'Seule une demande approuvée ou commandée peut être clôturée.');
        }

        $supplyRequest->update(['status' => 'cloturee']);
        \App\Models\ProjectLog::log($supplyRequest->project_id, 'da_closed',
            "Demande d'approvisionnement {$supplyRequest->reference} clôturée.");

        return back()->with('success', 'Demande clôturée.');
    }

    /* ── Helpers ─────────────────────────────────────────────── */

    private function doSubmit(SupplyRequest $supplyRequest)
    {
        if ($supplyRequest->status !== 'brouillon') {
            return redirect()->route('supply-requests.show', $supplyRequest)->with('error', 'Cette demande a déjà été soumise.');
        }
        if ($supplyRequest->items()->doesntExist()) {
            return redirect()->route('supply-requests.show', $supplyRequest)->with('error', 'Ajoutez au moins une ligne avant de soumettre.');
        }

        $supplyRequest->update(['status' => 'soumise', 'submitted_at' => now()]);
        \App\Models\ProjectLog::log($supplyRequest->project_id, 'da_submitted',
            "Demande d'approvisionnement {$supplyRequest->reference} soumise pour approbation.");

        try {
            $approvers = User::where('company_id', $supplyRequest->company_id)
                ->where('is_active', true)
                ->where('id', '!=', Auth::id())
                ->get()
                ->filter(fn (User $u) => $u->can('supply_requests.approve'));
            if ($approvers->isNotEmpty()) {
                Notification::send($approvers, new SupplyRequestSubmitted($supplyRequest));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->route('supply-requests.show', $supplyRequest)->with('success', 'Demande soumise pour approbation.');
    }

    /**
     * Approuve la demande et crée aussitôt un bon de commande en brouillon
     * reprenant toutes les lignes. L'acheteur y choisit ensuite le fournisseur,
     * ajuste prix / quantités / lignes, puis valide le BC.
     */
    private function doApprove(SupplyRequest $supplyRequest)
    {
        if ($supplyRequest->status !== 'soumise') {
            return redirect()->route('supply-requests.show', $supplyRequest)
                ->with('error', 'Seule une demande soumise peut être approuvée.');
        }
        if ($supplyRequest->items()->doesntExist()) {
            return redirect()->route('supply-requests.show', $supplyRequest)
                ->with('error', 'La demande ne contient aucune ligne.');
        }

        $purchaseOrder = DB::transaction(function () use ($supplyRequest) {
            $supplyRequest->update([
                'status'      => 'approuvee',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            return $this->createDraftPurchaseOrder($supplyRequest);
        });
        $supplyRequest->refreshOrderStatus();

        \App\Models\ProjectLog::log($supplyRequest->project_id, 'da_approved',
            "Demande d'approvisionnement {$supplyRequest->reference} approuvée — BC brouillon {$purchaseOrder->reference} créé.");
        $this->notifyRequester($supplyRequest);

        $message = "Demande approuvée. Le bon de commande brouillon {$purchaseOrder->reference} a été créé : "
            . 'choisissez le fournisseur, vérifiez les prix et les lignes, puis validez-le.';

        return Auth::user()->can('purchase_orders.edit')
            ? redirect()->route('purchase-orders.edit', $purchaseOrder)->with('success', $message)
            : redirect()->route('supply-requests.show', $supplyRequest)->with('success', $message);
    }

    private function createDraftPurchaseOrder(SupplyRequest $supplyRequest): PurchaseOrder
    {
        $supplyRequest->load(['items', 'project.warehouses']);

        $purchaseOrder = PurchaseOrder::create([
            'company_id'        => $supplyRequest->company_id,
            'project_id'        => $supplyRequest->project_id,
            'supplier_id'       => null,
            'warehouse_id'      => $supplyRequest->warehouse_id ?? $supplyRequest->project?->warehouses->first()?->id,
            'supply_request_id' => $supplyRequest->id,
            'created_by'        => Auth::id(),
            'order_date'        => today()->toDateString(),
            'delivery_date'     => $supplyRequest->needed_by?->toDateString(),
            'status'            => 'brouillon',
            'tva_rate'          => 20,
            'notes'             => "Créé automatiquement à l'approbation de la demande {$supplyRequest->reference}.",
        ]);

        foreach ($supplyRequest->items->values() as $i => $item) {
            $quantity = $item->remainingToOrder();
            if ($quantity <= 0) {
                continue;
            }
            // Prix proposé : dernier prix connu du matériau dans la bibliothèque (sinon 0, à saisir).
            $lastPrice = $item->material_id
                ? MaterialPrice::where('material_id', $item->material_id)->latest('effective_date')->latest('id')->value('unit_price')
                : null;

            $purchaseOrder->items()->create([
                'material_id'            => $item->material_id,
                'supply_request_item_id' => $item->id,
                'description'            => $item->description,
                'quantity'               => $quantity,
                'unit'                   => $item->unit,
                'unit_price'             => (float) ($lastPrice ?? 0),
                'sort_order'             => $i,
            ]);
        }
        $purchaseOrder->recalcTotals();

        return $purchaseOrder;
    }

    private function notifyRequester(SupplyRequest $supplyRequest): void
    {
        $requester = $supplyRequest->requester;
        if (! $requester || $requester->id === Auth::id()) {
            return;
        }
        try {
            $requester->notify(new SupplyRequestDecided($supplyRequest));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Requête des demandes visibles par l'utilisateur connecté. */
    private function visibleQuery()
    {
        $user  = Auth::user();
        $query = SupplyRequest::query();
        if ($user->can('supply_requests.approve')) {
            return $query;
        }

        $projectIds   = $user->hasRole('chef_chantier') ? $user->managedProjects()->pluck('projects.id')->all() : [];
        $warehouseIds = $this->warehouseScopeIds() ?? [];

        return $query->where(function ($q) use ($user, $projectIds, $warehouseIds) {
            $q->where('requested_by', $user->id)
              ->orWhereIn('project_id', $projectIds)
              ->orWhereIn('warehouse_id', $warehouseIds);
        });
    }

    private function authorizeVisible(SupplyRequest $supplyRequest): void
    {
        abort_unless($this->visibleQuery()->whereKey($supplyRequest->id)->exists(), 403);
    }

    /** Brouillon : demandeur ou approbateur. Soumise : approbateur uniquement (ajustement avant approbation). */
    private function authorizeOwnerEdit(SupplyRequest $supplyRequest): void
    {
        $this->authorizeVisible($supplyRequest);
        abort_unless($supplyRequest->isEditableBy(Auth::user()), 403,
            "Cette demande n'est plus modifiable (seul un approbateur peut ajuster une demande soumise).");
    }

    /** Chantiers sur lesquels l'utilisateur peut demander (chef de chantier : ses chantiers). */
    private function allowedProjects()
    {
        $user = Auth::user();
        $query = $user->hasRole('chef_chantier') ? $user->managedProjects() : Project::query();

        return $query->orderBy('name')->get();
    }

    private function formData(): array
    {
        $warehouses = $this->scopeToWarehouses(currentCompany()->warehouses()->active(), 'warehouses.id')->orderBy('name')->get();

        return [
            'projects'          => $this->allowedProjects(),
            'warehouses'        => $warehouses,
            'materials'         => Material::where('is_active', true)->orderBy('name')->get(['id', 'name', 'unit']),
            'warehouseRequired' => $this->warehouseScopeIds() !== null,
        ];
    }

    private function validated(Request $request): array
    {
        $companyId = currentCompany()->id;
        $data = $request->validate([
            'project_id'            => ['required', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'warehouse_id'          => [$this->warehouseScopeIds() !== null ? 'required' : 'nullable',
                                        Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'needed_by'             => ['nullable', 'date'],
            'priority'              => ['required', Rule::in(array_keys(SupplyRequest::PRIORITIES))],
            'notes'                 => ['nullable', 'string'],
            'items'                 => ['required', 'array', 'min:1'],
            'items.*.material_id'   => ['nullable', Rule::exists('materials', 'id')->where('company_id', $companyId)],
            'items.*.description'   => ['required', 'string', 'max:255'],
            'items.*.quantity'      => ['required', 'numeric', 'min:0.001'],
            'items.*.unit'          => ['nullable', 'string', 'max:30'],
            'items.*.notes'         => ['nullable', 'string', 'max:255'],
        ]);

        $this->authorizeProjectScope((int) $data['project_id']);
        if (! empty($data['warehouse_id'])) {
            $this->authorizeWarehouseScope((int) $data['warehouse_id']);
        }

        $items = $data['items'];
        unset($data['items']);

        return [$data, $items];
    }

    private function syncItems(SupplyRequest $supplyRequest, array $items): void
    {
        foreach (array_values($items) as $i => $item) {
            $supplyRequest->items()->create([
                'material_id' => $item['material_id'] ?? null,
                'description' => $item['description'],
                'quantity'    => (float) $item['quantity'],
                'unit'        => $item['unit'] ?? null,
                'notes'       => $item['notes'] ?? null,
                'sort_order'  => $i,
            ]);
        }
    }
}
