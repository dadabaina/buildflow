<x-layouts.app :title="'Demande ' . $supplyRequest->reference">
    <x-slot name="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}" class="text-decoration-none opacity-50 text-dark">Accueil</a></li>
        <li class="breadcrumb-item"><a href="{{ route('supply-requests.index') }}" class="text-decoration-none opacity-50 text-dark">Demandes d'appro.</a></li>
        <li class="breadcrumb-item active fw-bold text-dark">{{ $supplyRequest->reference }}</li>
    </x-slot>

    @php
        $user        = auth()->user();
        $isOwner     = $supplyRequest->requested_by === $user->id;
        $canApprove  = $user->can('supply_requests.approve');
        $canEdit     = $supplyRequest->isEditableBy($user);
    @endphp

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4 d-flex flex-column flex-md-row justify-content-between gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <h4 class="mb-0 fw-bold">{{ $supplyRequest->reference }}</h4>
                    <span class="badge {{ $supplyRequest->status_badge_class }} text-uppercase">{{ $supplyRequest->status_libelle }}</span>
                    <span class="badge {{ $supplyRequest->priority_badge_class }}">{{ $supplyRequest->priority_libelle }}</span>
                </div>
                <div class="d-flex flex-wrap gap-3 text-muted small">
                    <span><i class="bi bi-building me-1"></i>{{ $supplyRequest->project->name ?? '—' }}</span>
                    <span><i class="bi bi-shop me-1"></i>{{ $supplyRequest->warehouse->name ?? 'Livraison directe sur chantier' }}</span>
                    <span><i class="bi bi-person me-1"></i>{{ $supplyRequest->requester->name ?? '—' }}</span>
                    <span><i class="bi bi-calendar-event me-1"></i>Pour le {{ $supplyRequest->needed_by?->format('d/m/Y') ?? 'non précisé' }}</span>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-start">
                @if($canEdit)
                    <a href="{{ route('supply-requests.edit', $supplyRequest) }}" class="btn btn-outline-primary">
                        <i class="bi bi-pencil me-1"></i>{{ $supplyRequest->status === 'soumise' ? 'Ajuster les lignes' : 'Modifier' }}
                    </a>
                    @if($supplyRequest->status === 'brouillon')
                    <form method="POST" action="{{ route('supply-requests.submit', $supplyRequest) }}">
                        @csrf
                        <button class="btn btn-primary"><i class="bi bi-send me-1"></i>Soumettre</button>
                    </form>
                    @endif
                @endif

                @if($supplyRequest->status === 'soumise' && $canApprove)
                    <form method="POST" action="{{ route('supply-requests.approve', $supplyRequest) }}">
                        @csrf
                        <button class="btn btn-success" title="Crée automatiquement un bon de commande brouillon avec toutes les lignes">
                            <i class="bi bi-check-lg me-1"></i>Approuver et créer le BC
                        </button>
                    </form>
                    <button class="btn btn-outline-danger" data-bs-toggle="collapse" data-bs-target="#rejectForm"><i class="bi bi-x-lg me-1"></i>Refuser</button>
                @endif

                @if($supplyRequest->canBeOrdered())
                    @can('purchase_orders.create')
                    <a href="{{ route('purchase-orders.create', ['supply_request_id' => $supplyRequest->id]) }}" class="btn btn-outline-primary" id="tour-sr-order"
                       title="Pour commander le reste chez un autre fournisseur">
                        <i class="bi bi-cart-plus me-1"></i>Commander le reste
                    </a>
                    @endcan
                @endif

                @if(in_array($supplyRequest->status, ['approuvee', 'commandee']) && $canApprove)
                    <form method="POST" action="{{ route('supply-requests.close', $supplyRequest) }}" onsubmit="return confirm('Clôturer cette demande ? Le reste non commandé sera abandonné.')">
                        @csrf
                        <button class="btn btn-outline-dark"><i class="bi bi-archive me-1"></i>Clôturer</button>
                    </form>
                @endif

                @if(($isOwner || $canApprove) && $supplyRequest->canBeCancelled())
                    <form method="POST" action="{{ route('supply-requests.cancel', $supplyRequest) }}" onsubmit="return confirm('Annuler cette demande ?')">
                        @csrf
                        <button class="btn btn-outline-secondary"><i class="bi bi-slash-circle me-1"></i>Annuler</button>
                    </form>
                @endif

                @if((($isOwner && $supplyRequest->status === 'brouillon') || $user->can('supply_requests.delete')) && $supplyRequest->purchaseOrders->isEmpty())
                    <form method="POST" action="{{ route('supply-requests.destroy', $supplyRequest) }}" onsubmit="return confirm('Supprimer définitivement cette demande ?')">
                        @csrf @method('DELETE')
                        <button class="btn btn-outline-danger btn-icon" title="Supprimer"><i class="bi bi-trash"></i></button>
                    </form>
                @endif
            </div>
        </div>

        @if($supplyRequest->status === 'soumise' && $canApprove)
        <div class="collapse border-top" id="rejectForm">
            <form method="POST" action="{{ route('supply-requests.reject', $supplyRequest) }}" class="p-4">
                @csrf
                <label class="form-label">Motif du refus <span class="text-danger">*</span></label>
                <textarea name="rejection_reason" class="form-control mb-2 @error('rejection_reason') is-invalid @enderror" rows="2" required>{{ old('rejection_reason') }}</textarea>
                @error('rejection_reason')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <button class="btn btn-danger btn-sm">Confirmer le refus</button>
            </form>
        </div>
        @endif
    </div>

    @if($supplyRequest->status === 'refusee' && $supplyRequest->rejection_reason)
        <div class="alert alert-danger"><strong>Motif du refus :</strong> {{ $supplyRequest->rejection_reason }}</div>
    @endif

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-transparent border-bottom py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-list-ul me-2"></i>Articles demandés</h6>
                </div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4">Désignation</th>
                                <th class="text-end">Demandé</th>
                                <th class="text-end">Commandé</th>
                                <th class="text-end pe-4">Reçu</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($supplyRequest->items as $item)
                                @php
                                    $ordered  = $item->purchaseOrderItems->filter(fn ($p) => $p->purchaseOrder && $p->purchaseOrder->status !== 'annule')->sum('quantity');
                                    $received = $item->purchaseOrderItems->filter(fn ($p) => $p->purchaseOrder && $p->purchaseOrder->status !== 'annule')->sum('received_quantity');
                                @endphp
                                <tr>
                                    <td class="ps-4">
                                        <span class="fw-medium">{{ $item->description }}</span>
                                        @if($item->material)<span class="badge bg-label-info badge-sm ms-1">{{ $item->material->name }}</span>@endif
                                        @if($item->notes)<div class="small text-muted">{{ $item->notes }}</div>@endif
                                    </td>
                                    <td class="text-end fw-bold">{{ number_format($item->quantity, 2, ',', ' ') }} {{ $item->unit }}</td>
                                    <td class="text-end {{ $ordered >= (float) $item->quantity ? 'text-success fw-bold' : '' }}">{{ number_format($ordered, 2, ',', ' ') }}</td>
                                    <td class="text-end pe-4 {{ $received >= (float) $item->quantity ? 'text-success fw-bold' : '' }}">{{ number_format($received, 2, ',', ' ') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            @if($supplyRequest->notes)
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="fw-bold"><i class="bi bi-chat-left-text me-2"></i>Justification</h6>
                    <p class="mb-0 small text-muted" style="white-space: pre-line">{{ $supplyRequest->notes }}</p>
                </div>
            </div>
            @endif
        </div>

        <div class="col-lg-4">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-transparent border-bottom py-3">
                    <h6 class="mb-0 fw-bold">Suivi</h6>
                </div>
                <div class="card-body small">
                    <div class="mb-2"><span class="text-muted">Créée le :</span> {{ $supplyRequest->created_at->format('d/m/Y H:i') }}</div>
                    @if($supplyRequest->submitted_at)
                        <div class="mb-2"><span class="text-muted">Soumise le :</span> {{ $supplyRequest->submitted_at->format('d/m/Y H:i') }}</div>
                    @endif
                    @if($supplyRequest->approved_at)
                        <div class="mb-2"><span class="text-muted">{{ $supplyRequest->status === 'refusee' ? 'Refusée' : 'Approuvée' }} le :</span>
                            {{ $supplyRequest->approved_at->format('d/m/Y H:i') }} par {{ $supplyRequest->approver->name ?? '—' }}</div>
                    @endif
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-transparent border-bottom py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-cart3 me-2"></i>Bons de commande liés</h6>
                </div>
                <ul class="list-group list-group-flush">
                    @forelse($supplyRequest->purchaseOrders as $po)
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            <div>
                                @can('purchase_orders.view')
                                <a href="{{ route('purchase-orders.show', $po) }}" class="fw-bold">{{ $po->reference }}</a>
                                @else
                                <span class="fw-bold">{{ $po->reference }}</span>
                                @endcan
                                <div class="small text-muted">{{ $po->supplier->name ?? '—' }}</div>
                            </div>
                            <span class="badge {{ $po->status_badge_class }}">{{ $po->status_libelle }}</span>
                        </li>
                    @empty
                        <li class="list-group-item text-muted small">Aucun bon de commande pour l'instant.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>
</x-layouts.app>
