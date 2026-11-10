<x-layouts.app title="Demandes d'approvisionnement">
    <x-slot name="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}" class="text-decoration-none opacity-50 text-dark">Accueil</a></li>
        <li class="breadcrumb-item active fw-bold text-dark">Demandes d'approvisionnement</li>
    </x-slot>

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0"><i class="bi bi-clipboard-check me-2"></i>Demandes d'approvisionnement</h4>
        @can('supply_requests.create')
            <a href="{{ route('supply-requests.create') }}" id="tour-sr-new" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-lg me-1"></i>Nouvelle demande
            </a>
        @endcan
    </div>

    <div class="card mb-3">
        <div class="card-body py-2">
            <form method="GET" class="row g-2 align-items-end">
                <div class="col-md-4">
                    <select name="project_id" class="form-select form-select-sm">
                        <option value="">Tous les chantiers</option>
                        @foreach($projects as $p)
                            <option value="{{ $p->id }}" @selected(request('project_id') == $p->id)>{{ $p->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <select name="status" class="form-select form-select-sm">
                        <option value="">Tous statuts</option>
                        @foreach(\App\Models\SupplyRequest::STATUSES as $key => [$label])
                            <option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-secondary btn-sm">Filtrer</button>
                    <a href="{{ route('supply-requests.index') }}" class="btn btn-outline-secondary btn-sm">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table id="tour-sr-table" class="table table-hover mb-0 align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Référence</th>
                            <th>Chantier</th>
                            <th>Dépôt</th>
                            <th>Demandeur</th>
                            <th>Pour le</th>
                            <th class="text-center">Lignes</th>
                            <th>Priorité</th>
                            <th>Statut</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($supplyRequests as $sr)
                            <tr>
                                <td><a href="{{ route('supply-requests.show', $sr) }}" class="fw-bold">{{ $sr->reference }}</a></td>
                                <td>{{ $sr->project->name ?? '—' }}</td>
                                <td>{{ $sr->warehouse->name ?? '—' }}</td>
                                <td class="small">{{ $sr->requester->name ?? '—' }}</td>
                                <td class="small">{{ $sr->needed_by?->format('d/m/Y') ?? '—' }}</td>
                                <td class="text-center">{{ $sr->items_count }}</td>
                                <td><span class="badge {{ $sr->priority_badge_class }}">{{ $sr->priority_libelle }}</span></td>
                                <td><span class="badge {{ $sr->status_badge_class }}">{{ $sr->status_libelle }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-center text-muted py-4">Aucune demande d'approvisionnement.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if($supplyRequests->hasPages())
            <div class="card-footer">{{ $supplyRequests->links() }}</div>
        @endif
    </div>
</x-layouts.app>
