<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WarehouseController extends Controller
{
    public function index()
    {
        $this->authorize('warehouses.view');
        $query      = currentCompany()->warehouses()->with(['project', 'storekeepers'])->withCount('stockMovements');
        $warehouses = $this->scopeToWarehouses($query, 'warehouses.id')->get();
        return view('warehouses.index', compact('warehouses'));
    }

    public function create()
    {
        $this->authorize('warehouses.create');
        $projects = currentCompany()->projects()->active()->orderBy('name')->get();
        return view('warehouses.form', compact('projects'));
    }

    public function store(Request $request)
    {
        $this->authorize('warehouses.create');
        currentCompany()->warehouses()->create($this->validated($request));
        return redirect()->route('warehouses.index')->with('success', 'Dépôt créé.');
    }

    public function edit(Warehouse $warehouse)
    {
        $this->authorize('warehouses.edit');
        abort_if($warehouse->company_id !== currentCompany()->id, 403);
        $projects = currentCompany()->projects()->active()->orderBy('name')->get();
        return view('warehouses.form', compact('warehouse', 'projects'));
    }

    public function update(Request $request, Warehouse $warehouse)
    {
        $this->authorize('warehouses.edit');
        abort_if($warehouse->company_id !== currentCompany()->id, 403);
        $warehouse->update($this->validated($request));
        return redirect()->route('warehouses.index')->with('success', 'Dépôt mis à jour.');
    }

    public function destroy(Warehouse $warehouse)
    {
        $this->authorize('warehouses.delete');
        abort_if($warehouse->company_id !== currentCompany()->id, 403);
        $warehouse->delete();
        return redirect()->route('warehouses.index')->with('success', 'Dépôt supprimé.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name'       => 'required|string|max:150',
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', currentCompany()->id)],
            'location'   => 'nullable|string|max:200',
            'is_active'  => 'boolean',
        ]);
    }
}
