<x-layouts.app :title="'Réception BC ' . $purchaseOrder->reference">
    <x-slot name="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}" class="text-decoration-none opacity-50 text-dark">Accueil</a></li>
        <li class="breadcrumb-item"><a href="{{ route('purchase-orders.index') }}" class="text-decoration-none opacity-50 text-dark">Bons de commande</a></li>
        <li class="breadcrumb-item"><a href="{{ route('purchase-orders.show', $purchaseOrder) }}" class="text-decoration-none opacity-50 text-dark">{{ $purchaseOrder->reference }}</a></li>
        <li class="breadcrumb-item active fw-bold text-dark">Réception</li>
    </x-slot>

    <div class="row justify-content-center">
        <div class="col-xl-10">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-1"><i class="bx bx-package me-2"></i>Réceptionner le BC {{ $purchaseOrder->reference }}</h5>
                    <div class="small text-muted">
                        {{ $purchaseOrder->supplier->name ?? '—' }} · {{ $purchaseOrder->project->name ?? '—' }}
                    </div>
                </div>

                <form method="POST" action="{{ route('purchase-orders.receive.store', $purchaseOrder) }}">
                    @csrf
                    <div class="card-body">
                        @error('quantities')<div class="alert alert-danger small">{{ $message }}</div>@enderror

                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <label class="form-label">Date de réception <span class="text-danger">*</span></label>
                                <input type="date" name="reception_date" class="form-control @error('reception_date') is-invalid @enderror"
                                       value="{{ old('reception_date', today()->format('Y-m-d')) }}" required>
                                @error('reception_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Dépôt d'entrée en stock</label>
                                <select name="warehouse_id" class="form-select @error('warehouse_id') is-invalid @enderror">
                                    <option value="">— Aucun (pas d'entrée en stock) —</option>
                                    @foreach($warehouses as $wh)
                                        <option value="{{ $wh->id }}" @selected(old('warehouse_id', $purchaseOrder->warehouse_id) == $wh->id)>{{ $wh->name }}</option>
                                    @endforeach
                                </select>
                                @error('warehouse_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">N° bon de livraison fournisseur</label>
                                <input type="text" name="delivery_note_ref" class="form-control" maxlength="80"
                                       value="{{ old('delivery_note_ref') }}" placeholder="Ex: BL-2026-0158">
                            </div>
                        </div>

                        <div class="table-responsive mb-2">
                            <table class="table table-bordered table-sm align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>Article</th>
                                        <th class="text-end" style="width:110px">Commandé</th>
                                        <th class="text-end" style="width:110px">Déjà reçu</th>
                                        <th class="text-end" style="width:110px">Reste</th>
                                        <th style="width:150px">Reçu maintenant</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($purchaseOrder->items as $item)
                                        @php $remaining = $item->remainingQuantity(); @endphp
                                        <tr class="{{ $remaining <= 0 ? 'table-light text-muted' : '' }}">
                                            <td>
                                                {{ $item->description }}
                                                @if($item->material)
                                                    <span class="badge bg-label-info badge-sm ms-1"><i class="bx bx-package"></i> stock</span>
                                                @else
                                                    <span class="badge bg-label-secondary badge-sm ms-1">hors stock</span>
                                                @endif
                                            </td>
                                            <td class="text-end">{{ number_format($item->quantity, 2, ',', ' ') }} {{ $item->unit }}</td>
                                            <td class="text-end">{{ number_format($item->received_quantity, 2, ',', ' ') }}</td>
                                            <td class="text-end fw-bold">{{ number_format($remaining, 2, ',', ' ') }}</td>
                                            <td>
                                                @if($remaining > 0)
                                                <input type="number" name="quantities[{{ $item->id }}]" step="0.001" min="0" max="{{ $remaining }}"
                                                       class="form-control form-control-sm text-end @error('quantities.' . $item->id) is-invalid @enderror"
                                                       value="{{ old('quantities.' . $item->id, $remaining) }}">
                                                @error('quantities.' . $item->id)<div class="invalid-feedback">{{ $message }}</div>@enderror
                                                @else
                                                <span class="small">Soldé</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div class="form-text small mb-3">
                            <i class="bi bi-info-circle me-1"></i>
                            Les quantités sont pré-remplies avec le reste à recevoir : corrigez-les en cas de livraison partielle (mettez 0 pour une ligne non livrée).
                            Les lignes « stock » créent automatiquement une entrée dans le dépôt choisi.
                        </div>

                        <label class="form-label">Remarques (écarts, casse…)</label>
                        <textarea name="notes" class="form-control" rows="2">{{ old('notes') }}</textarea>
                    </div>

                    <div class="card-footer d-flex justify-content-between">
                        <a href="{{ route('purchase-orders.show', $purchaseOrder) }}" class="btn btn-secondary">Annuler</a>
                        <button type="submit" class="btn btn-success">
                            <i class="bx bx-check me-1"></i>Enregistrer la réception
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.app>
