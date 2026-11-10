<x-layouts.app :title="isset($supplyRequest) ? 'Modifier ' . $supplyRequest->reference : 'Nouvelle demande d\'approvisionnement'">
    <x-slot name="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}" class="text-decoration-none opacity-50 text-dark">Accueil</a></li>
        <li class="breadcrumb-item"><a href="{{ route('supply-requests.index') }}" class="text-decoration-none opacity-50 text-dark">Demandes d'appro.</a></li>
        <li class="breadcrumb-item active fw-bold text-dark">{{ isset($supplyRequest) ? 'Modifier' : 'Nouvelle' }}</li>
    </x-slot>

    @php
        $emptyLine = ['material_id' => '', 'description' => '', 'quantity' => 1, 'unit' => '', 'notes' => ''];
        $initialItems = old('items',
            isset($supplyRequest)
                ? $supplyRequest->items->map(fn ($i) => [
                    'material_id' => $i->material_id ?? '',
                    'description' => $i->description,
                    'quantity'    => $i->quantity,
                    'unit'        => $i->unit,
                    'notes'       => $i->notes,
                ])->toArray()
                : ($prefillItems ?? [$emptyLine])
        );
    @endphp

    <div class="row justify-content-center">
        <div class="col-xl-10">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="bi bi-clipboard-plus me-2"></i>
                        {{ isset($supplyRequest) ? 'Modifier la demande ' . $supplyRequest->reference : 'Nouvelle demande d\'approvisionnement' }}
                    </h5>
                </div>

                <form method="POST" action="{{ isset($supplyRequest) ? route('supply-requests.update', $supplyRequest) : route('supply-requests.store') }}">
                    @csrf
                    @if(isset($supplyRequest)) @method('PUT') @endif

                    @if(isset($supplyRequest) && $supplyRequest->status === 'soumise')
                    <div class="alert alert-info small m-3 mb-0">
                        <i class="bi bi-info-circle me-1"></i>Demande soumise par <strong>{{ $supplyRequest->requester->name ?? '—' }}</strong> :
                        vous pouvez retirer des lignes ou changer les quantités avant de l'approuver. La modification est tracée dans l'historique du chantier.
                    </div>
                    @endif
                    <div class="card-body"
                         x-data="{
                             items: {{ json_encode(array_values($initialItems)) }},
                             materials: {{ json_encode($materials->keyBy('id')) }},
                             addItem() { this.items.push({material_id:'',description:'',quantity:1,unit:'',notes:''}); },
                             removeItem(idx) { if (this.items.length > 1) this.items.splice(idx, 1); },
                             pickMaterial(item) {
                                 const m = this.materials[item.material_id];
                                 if (!m) return;
                                 item.description = m.name;
                                 if (m.unit) item.unit = m.unit;
                             }
                         }">

                        @if($errors->any())
                            <div class="alert alert-danger small">Veuillez corriger les champs signalés.</div>
                        @endif

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label">Chantier <span class="text-danger">*</span></label>
                                <select name="project_id" class="form-select @error('project_id') is-invalid @enderror" required>
                                    <option value="">— Choisir —</option>
                                    @foreach($projects as $p)
                                        <option value="{{ $p->id }}" @selected(old('project_id', $selectedProject) == $p->id)>{{ $p->name }}</option>
                                    @endforeach
                                </select>
                                @error('project_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Dépôt de destination @if($warehouseRequired)<span class="text-danger">*</span>@endif</label>
                                <select name="warehouse_id" class="form-select @error('warehouse_id') is-invalid @enderror" @if($warehouseRequired) required @endif>
                                    <option value="">— Livraison directe sur chantier —</option>
                                    @foreach($warehouses as $wh)
                                        <option value="{{ $wh->id }}" @selected(old('warehouse_id', $supplyRequest->warehouse_id ?? '') == $wh->id)>{{ $wh->name }}</option>
                                    @endforeach
                                </select>
                                @error('warehouse_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Besoin pour le</label>
                                <input type="date" name="needed_by" class="form-control @error('needed_by') is-invalid @enderror"
                                       value="{{ old('needed_by', isset($supplyRequest) ? $supplyRequest->needed_by?->format('Y-m-d') : '') }}">
                                @error('needed_by')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Priorité</label>
                                <select name="priority" class="form-select">
                                    @foreach(\App\Models\SupplyRequest::PRIORITIES as $key => [$label])
                                        <option value="{{ $key }}" @selected(old('priority', $supplyRequest->priority ?? 'normale') === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <h6 class="mb-2">Articles demandés</h6>
                        @error('items')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                        <div class="table-responsive mb-2">
                            <table class="table table-bordered table-sm align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:220px">Matériau</th>
                                        <th>Désignation <span class="text-danger">*</span></th>
                                        <th style="width:110px">Qté <span class="text-danger">*</span></th>
                                        <th style="width:90px">Unité</th>
                                        <th style="width:200px">Remarque</th>
                                        <th style="width:40px"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(item, idx) in items" :key="idx">
                                        <tr>
                                            <td>
                                                <select :name="`items[${idx}][material_id]`" x-model="item.material_id" @change="pickMaterial(item)" class="form-select form-select-sm">
                                                    <option value="">— Autre (texte libre) —</option>
                                                    @foreach($materials as $m)
                                                        <option value="{{ $m->id }}">{{ $m->name }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td><input type="text" :name="`items[${idx}][description]`" x-model="item.description" class="form-control form-control-sm" required></td>
                                            <td><input type="number" :name="`items[${idx}][quantity]`" x-model="item.quantity" class="form-control form-control-sm text-end" step="0.001" min="0.001" required></td>
                                            <td><input type="text" :name="`items[${idx}][unit]`" x-model="item.unit" class="form-control form-control-sm"></td>
                                            <td><input type="text" :name="`items[${idx}][notes]`" x-model="item.notes" class="form-control form-control-sm"></td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-outline-danger btn-xs" @click="removeItem(idx)"><i class="bi bi-x"></i></button>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                        <button type="button" class="btn btn-outline-primary btn-sm mb-4" @click="addItem()">
                            <i class="bi bi-plus-lg me-1"></i>Ajouter un article
                        </button>

                        <label class="form-label">Justification / remarques</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="Ex: coulage de la dalle prévu la semaine prochaine">{{ old('notes', $supplyRequest->notes ?? '') }}</textarea>
                    </div>

                    <div class="card-footer d-flex justify-content-between">
                        <a href="{{ isset($supplyRequest) ? route('supply-requests.show', $supplyRequest) : route('supply-requests.index') }}" class="btn btn-secondary">Annuler</a>
                        <div class="d-flex gap-2">
                            @if(isset($supplyRequest) && $supplyRequest->status === 'soumise')
                                <button type="submit" name="action" value="save" class="btn btn-outline-primary">
                                    <i class="bi bi-save me-1"></i>Enregistrer les modifications
                                </button>
                                @can('supply_requests.approve')
                                <button type="submit" name="action" value="approve" class="btn btn-success">
                                    <i class="bi bi-check-lg me-1"></i>Enregistrer et approuver
                                </button>
                                @endcan
                            @else
                                <button type="submit" name="action" value="draft" class="btn btn-outline-primary">
                                    <i class="bi bi-save me-1"></i>Enregistrer en brouillon
                                </button>
                                <button type="submit" name="action" value="submit" class="btn btn-primary">
                                    <i class="bi bi-send me-1"></i>Soumettre pour approbation
                                </button>
                            @endif
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.app>
