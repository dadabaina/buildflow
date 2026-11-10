<x-layouts.app :title="isset($user) ? 'Modifier utilisateur' : 'Nouvel utilisateur'">
    <x-slot name="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}" class="text-decoration-none opacity-50 text-dark">Accueil</a></li>
        <li class="breadcrumb-item"><a href="{{ route('users.index') }}" class="text-decoration-none opacity-50 text-dark">Utilisateurs</a></li>
        <li class="breadcrumb-item active fw-bold text-dark">{{ isset($user) ? 'Modifier' : 'Nouveau' }}</li>
    </x-slot>

    <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header">
                    <h6 class="mb-0 fw-bold">
                        <i class="bi bi-person me-2"></i>
                        {{ isset($user) ? 'Modifier l\'utilisateur' : 'Nouvel utilisateur' }}
                    </h6>
                </div>
                <div class="card-body">
                    <form method="POST"
                          action="{{ isset($user) ? route('users.update', $user) : route('users.store') }}"
                          x-data="{ role: '{{ old('role', isset($user) ? $user->roles->first()?->name : '') }}' }">
                        @csrf
                        @isset($user) @method('PATCH') @endisset

                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label">Nom complet <span class="text-danger">*</span></label>
                                <input type="text" name="name"
                                       class="form-control @error('name') is-invalid @enderror"
                                       value="{{ old('name', $user->name ?? '') }}" required>
                                @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>

                            <div class="col-12">
                                <label class="form-label">Email <span class="text-danger">*</span></label>
                                <input type="email" name="email"
                                       class="form-control @error('email') is-invalid @enderror"
                                       value="{{ old('email', $user->email ?? '') }}" required>
                                @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>

                            <div class="col-12">
                                <label class="form-label">
                                    Mot de passe
                                    @isset($user)<span class="text-muted small">(laisser vide pour ne pas changer)</span>@endisset
                                    @empty($user)<span class="text-danger">*</span>@endempty
                                </label>
                                <input type="password" name="password"
                                       class="form-control @error('password') is-invalid @enderror"
                                       {{ isset($user) ? '' : 'required' }}>
                                @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>

                            <div class="col-12">
                                <label class="form-label">Confirmation du mot de passe</label>
                                <input type="password" name="password_confirmation" class="form-control">
                            </div>

                            <div class="col-12">
                                <label class="form-label">Rôle <span class="text-danger">*</span></label>
                                <select name="role" class="form-select @error('role') is-invalid @enderror" required
                                        x-model="role">
                                    <option value="">Sélectionner...</option>
                                    @foreach($roles as $role)
                                    <option value="{{ $role->name }}"
                                        {{ old('role', isset($user) ? $user->roles->first()?->name : '') === $role->name ? 'selected' : '' }}>
                                        {{ ucfirst($role->name) }}
                                    </option>
                                    @endforeach
                                </select>
                                @error('role') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>

                            <div class="col-12" x-show="role === 'chef_chantier'" x-cloak>
                                <label class="form-label">Chantiers gérés</label>
                                <div class="border rounded p-2 @error('project_ids') border-danger @enderror" style="max-height: 220px; overflow-y: auto;">
                                    @forelse($projects as $project)
                                    <div class="form-check">
                                        <input type="checkbox" name="project_ids[]" value="{{ $project->id }}"
                                               id="project_{{ $project->id }}" class="form-check-input"
                                               {{ in_array($project->id, old('project_ids', $managedProjectIds ?? [])) ? 'checked' : '' }}>
                                        <label for="project_{{ $project->id }}" class="form-check-label">{{ $project->name }}</label>
                                    </div>
                                    @empty
                                    <div class="text-muted small">Aucun chantier configuré. Créez d'abord un chantier.</div>
                                    @endforelse
                                </div>
                                <small class="text-muted">Le chef de chantier ne verra et ne pourra gérer (pointage, tâches, dépenses, fiche chantier) que les chantiers cochés ici.</small>
                                @error('project_ids') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>

                            <div class="col-12" x-show="role === 'magasinier'" x-cloak>
                                <label class="form-label">Dépôts gérés</label>
                                <div class="border rounded p-2 @error('warehouse_ids') border-danger @enderror" style="max-height: 220px; overflow-y: auto;">
                                    @forelse($warehouses as $warehouse)
                                    <div class="form-check">
                                        <input type="checkbox" name="warehouse_ids[]" value="{{ $warehouse->id }}"
                                               id="warehouse_{{ $warehouse->id }}" class="form-check-input"
                                               {{ in_array($warehouse->id, old('warehouse_ids', $managedWarehouseIds ?? [])) ? 'checked' : '' }}>
                                        <label for="warehouse_{{ $warehouse->id }}" class="form-check-label">
                                            {{ $warehouse->name }}
                                            @unless($warehouse->is_active)<span class="badge bg-secondary ms-1">Inactif</span>@endunless
                                        </label>
                                    </div>
                                    @empty
                                    <div class="text-muted small">Aucun dépôt configuré. Créez d'abord un dépôt dans « Dépôts / Magasins ».</div>
                                    @endforelse
                                </div>
                                <small class="text-muted">Le magasinier ne verra et ne pourra mouvementer que le stock des dépôts cochés ici.</small>
                                @error('warehouse_ids') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>
                        </div>

                        <hr>
                        <div class="d-flex justify-content-end gap-2">
                            <a href="{{ route('users.index') }}" class="btn btn-outline-secondary">Annuler</a>
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-lg me-1"></i>
                                {{ isset($user) ? 'Enregistrer' : 'Créer l\'utilisateur' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-layouts.app>
