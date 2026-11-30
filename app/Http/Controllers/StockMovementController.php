<?php

namespace App\Http\Controllers;

use App\Models\Material;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class StockMovementController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('stock.view');
        $company = currentCompany();
        $query   = $this->scopeToWarehouses($company->stockMovements())
                           ->with(['warehouse', 'material', 'project', 'author'])
                           ->latest('movement_date');

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('search')) {
            $query->where('item_name', 'like', '%' . $request->search . '%');
        }

        $movements  = $query->paginate(30)->withQueryString();
        $warehouses = $this->scopeToWarehouses($company->warehouses()->active(), 'warehouses.id')->get();

        return view('stock-movements.index', compact('movements', 'warehouses'));
    }

    public function dashboard()
    {
        $this->authorize('stock.view');
        $company    = currentCompany();
        $warehouses = $this->scopeToWarehouses($company->warehouses()->active(), 'warehouses.id')->get();
        $recent     = $this->scopeToWarehouses($company->stockMovements())
                              ->with(['warehouse', 'material'])
                              ->latest('movement_date')
                              ->take(10)
                              ->get();

        // Stock actuel par entrepôt et article
        $stockByItem = $this->scopeToWarehouses($company->stockMovements())
            ->selectRaw('warehouse_id, item_name, unit, SUM(' . StockMovement::BALANCE_SQL . ') as balance')
            ->groupBy('warehouse_id', 'item_name', 'unit')
            ->having('balance', '!=', 0)
            ->with('warehouse.project')
            ->get()
            ->groupBy('warehouse_id');

        return view('stock-movements.dashboard', compact('warehouses', 'recent', 'stockByItem'));
    }

    public function create()
    {
        $this->authorize('stock.create');
        $company    = currentCompany();
        // Source : limitée aux dépôts du magasinier. Destination d'un transfert : tout dépôt actif de la société.
        $warehouses            = $this->scopeToWarehouses($company->warehouses()->active(), 'warehouses.id')->get();
        $destinationWarehouses = $company->warehouses()->active()->get();
        $materials  = $company->materials()->orderBy('name')->get();
        $projects   = $company->projects()->active()->orderBy('name')->get();
        return view('stock-movements.form', compact('warehouses', 'destinationWarehouses', 'materials', 'projects'));
    }

    public function store(Request $request)
    {
        $this->authorize('stock.create');
        $companyId = currentCompany()->id;
        $validated = $request->validate([
            'warehouse_id'             => ['required', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'destination_warehouse_id' => ['nullable', 'required_if:type,transfert', 'different:warehouse_id', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'material_id'              => ['nullable', Rule::exists('materials', 'id')->where('company_id', $companyId)],
            'project_id'               => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'item_name'                => 'required|string|max:200',
            'unit'                     => 'required|string|max:30',
            'type'                     => 'required|in:entree,sortie,transfert,ajustement',
            'quantity'                 => 'required|numeric|min:0.001',
            'adjustment_direction'     => 'nullable|required_if:type,ajustement|in:plus,moins',
            'unit_cost'                => 'nullable|numeric|min:0',
            'reference'                => 'nullable|string|max:80',
            'notes'                    => 'nullable|string',
            'movement_date'            => 'required|date',
        ]);

        $this->authorizeWarehouseScope((int) $validated['warehouse_id']);

        // Sans la permission prices.view (ex. magasinier), le prix n'est ni affiché ni saisi :
        // on valorise le mouvement au prix courant de l'article, comme le formulaire l'aurait pré-rempli.
        if (! $request->user()->can('prices.view')) {
            $validated['unit_cost'] = ! empty($validated['material_id'])
                ? (Material::find($validated['material_id'])?->currentPrice() ?? 0)
                : 0;
        }

        // Ajustement : la quantité est stockée signée (voir StockMovement::BALANCE_SQL).
        if ($validated['type'] === 'ajustement' && ($validated['adjustment_direction'] ?? 'plus') === 'moins') {
            $validated['quantity'] = -1 * abs((float) $validated['quantity']);
        }
        unset($validated['adjustment_direction']);

        $company = currentCompany();

        if ($validated['type'] === 'transfert') {
            \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $company) {
                // 1. Sortie du dépôt source
                $company->stockMovements()->create(array_merge($validated, [
                    'type'       => 'sortie',
                    'notes'      => ($validated['notes'] ?? '') . ' (Transfert vers ' . Warehouse::find($validated['destination_warehouse_id'])->name . ')',
                    'created_by' => Auth::id(),
                    'unit_cost'  => $validated['unit_cost'] ?? 0,
                ]));

                // 2. Entrée dans le dépôt destination
                $company->stockMovements()->create(array_merge($validated, [
                    'warehouse_id' => $validated['destination_warehouse_id'],
                    'type'         => 'entree',
                    'notes'        => ($validated['notes'] ?? '') . ' (Transfert depuis ' . Warehouse::find($validated['warehouse_id'])->name . ')',
                    'created_by'   => Auth::id(),
                    'unit_cost'    => $validated['unit_cost'] ?? 0,
                ]));
            });

            return redirect()->route('stock-movements.index')->with('success', 'Transfert de stock effectué.');
        }

        $movement = $company->stockMovements()->create(array_merge($validated, [
            'created_by' => Auth::id(),
            'unit_cost'  => $validated['unit_cost'] ?? 0,
        ]));

        if ($movement->project_id) {
            \App\Models\ProjectLog::log(
                $movement->project_id,
                'stock_movement',
                "Mouvement de stock ({$movement->typeLabel()}) : {$movement->quantity} {$movement->unit} de '{$movement->item_name}'."
            );
        }

        return redirect()->route('stock-movements.index')->with('success', 'Mouvement de stock enregistré.');
    }

    public function show(StockMovement $stockMovement)
    {
        $this->authorize('stock.view');
        abort_if($stockMovement->company_id !== currentCompany()->id, 403);
        $this->authorizeWarehouseScope($stockMovement->warehouse_id);
        $stockMovement->load(['warehouse', 'material', 'project', 'author']);
        return view('stock-movements.show', ['movement' => $stockMovement]);
    }

    public function destroy(StockMovement $stockMovement)
    {
        $this->authorize('stock.delete');
        abort_if($stockMovement->company_id !== currentCompany()->id, 403);
        $this->authorizeWarehouseScope($stockMovement->warehouse_id);
        $stockMovement->delete();
        return redirect()->route('stock-movements.index')->with('success', 'Mouvement supprimé.');
    }

    public function export(Request $request)
    {
        $this->authorize('stock.view');
        $company   = currentCompany();
        $movements = $this->scopeToWarehouses($company->stockMovements())
                             ->with(['warehouse', 'material'])
                             ->latest('movement_date')
                             ->get();

        $withPrices = $request->user()->can('prices.view');
        $rows = [$withPrices
            ? ['Date', 'Type', 'Article', 'Unité', 'Quantité', 'PU', 'Total', 'Dépôt', 'Référence']
            : ['Date', 'Type', 'Article', 'Unité', 'Quantité', 'Dépôt', 'Référence']];
        foreach ($movements as $m) {
            $rows[] = array_merge(
                [$m->movement_date->format('d/m/Y'), $m->typeLabel(), $m->item_name, $m->unit, $m->quantity],
                $withPrices ? [$m->unit_cost, $m->total] : [],
                [$m->warehouse->name ?? '—', $m->reference ?? ''],
            );
        }

        $filename = 'stock-' . now()->format('Y-m-d') . '.csv';
        $handle   = fopen('php://output', 'w');
        ob_start();
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';');
        }
        fclose($handle);
        $content = ob_get_clean();

        return response($content, 200, [
            'Content-Type'        => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ]);
    }
}
