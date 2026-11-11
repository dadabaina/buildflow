<x-layouts.app title="Répartir la journée">
    <x-slot name="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}" class="text-decoration-none opacity-50 text-dark">Accueil</a></li>
        <li class="breadcrumb-item"><a href="{{ route('attendances.index') }}" class="text-decoration-none opacity-50 text-dark">Pointage</a></li>
        <li class="breadcrumb-item active fw-bold text-dark">Répartir la journée</li>
    </x-slot>

    @php
        $hoursWorked = (float) $attendance->hours_worked;
        $initialLines = old('lines', $attendance->allocations->isNotEmpty()
            ? $attendance->allocations->map(fn ($a) => [
                'task_id'     => $a->task_id ?? '',
                'job_type_id' => $a->job_type_id ?? '',
                'hours'       => (float) $a->hours,
                'note'        => $a->note ?? '',
            ])->values()->all()
            : [[
                'task_id'     => $attendance->task_id ?? ($assignedTaskIds[0] ?? ''),
                'job_type_id' => $defaultPosteId ?? '',
                'hours'       => $hoursWorked,
                'note'        => $attendance->task_note ?? '',
            ]]);
    @endphp

    <div class="row justify-content-center">
        <div class="col-xl-10">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body d-flex flex-wrap gap-4 align-items-center">
                    <div>
                        <div class="text-muted small">Employé</div>
                        <div class="fw-bold">{{ $attendance->employee->full_name ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="text-muted small">Chantier</div>
                        <div class="fw-bold">{{ $attendance->project->name ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="text-muted small">Date</div>
                        <div class="fw-bold">{{ $attendance->work_date->format('d/m/Y') }}</div>
                    </div>
                    <div>
                        <div class="text-muted small">Présence</div>
                        <div class="fw-bold">{{ substr($attendance->check_in ?? '', 0, 5) ?: '—' }} → {{ substr($attendance->check_out ?? '', 0, 5) ?: '—' }}
                            · <span class="text-primary">{{ rtrim(rtrim(number_format($hoursWorked, 2, ',', ''), '0'), ',') }} h</span></div>
                    </div>
                    <div class="ms-auto small">
                        @if($windowOpen)
                            <span class="badge bg-label-info"><i class="bi bi-clock me-1"></i>Modifiable jusqu'au {{ $attendance->allocationDeadline()->format('d/m/Y à H:i') }}</span>
                        @else
                            <span class="badge bg-label-warning"><i class="bi bi-lock me-1"></i>Délai de 48 h dépassé — correction par un responsable</span>
                        @endif
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="bi bi-diagram-3 me-2"></i>Sur quoi a-t-il / elle travaillé ?</h5>
                </div>
                <form method="POST" action="{{ route('attendances.allocations.update', $attendance) }}"
                      x-data="{
                          lines: {{ json_encode(array_values($initialLines)) }},
                          max: {{ $hoursWorked }},
                          get total() { return Math.round(this.lines.reduce((s, l) => s + (parseFloat(l.hours) || 0), 0) * 100) / 100; },
                          get remaining() { return Math.round((this.max - this.total) * 100) / 100; },
                          add() { this.lines.push({ task_id: '', job_type_id: '{{ $defaultPosteId ?? '' }}', hours: Math.max(this.remaining, 0) || 1, note: '' }); },
                          remove(i) { this.lines.splice(i, 1); },
                          fmt(n) { return String(n).replace('.', ','); }
                      }">
                    @csrf @method('PUT')
                    <div class="card-body">
                        @if($errors->any())
                            <div class="alert alert-danger small">
                                @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach
                            </div>
                        @endif

                        <div class="table-responsive">
                            <table class="table table-bordered table-sm align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>Tâche</th>
                                        <th style="width:190px">Poste exercé</th>
                                        <th style="width:110px">Heures</th>
                                        <th style="width:220px">Remarque</th>
                                        <th style="width:40px"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(line, i) in lines" :key="i">
                                        <tr>
                                            <td>
                                                <select :name="`lines[${i}][task_id]`" x-model="line.task_id" class="form-select form-select-sm">
                                                    <option value="">— Sans tâche (nettoyage, attente…) —</option>
                                                    @foreach($tasks as $t)
                                                        <option value="{{ $t->id }}">{{ in_array($t->id, $assignedTaskIds) ? '★ ' : '' }}{{ $t->title }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>
                                                <select :name="`lines[${i}][job_type_id]`" x-model="line.job_type_id" class="form-select form-select-sm">
                                                    <option value="">— Non précisé —</option>
                                                    @foreach($postes as $p)
                                                        <option value="{{ $p->id }}">{{ $p->name }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>
                                                <input type="number" :name="`lines[${i}][hours]`" x-model="line.hours"
                                                       class="form-control form-control-sm text-end" step="0.25" min="0.25" max="24" required>
                                            </td>
                                            <td>
                                                <input type="text" :name="`lines[${i}][note]`" x-model="line.note" class="form-control form-control-sm" maxlength="255">
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-outline-danger btn-xs" @click="remove(i)" title="Retirer"><i class="bi bi-x"></i></button>
                                            </td>
                                        </tr>
                                    </template>
                                    <tr x-show="lines.length === 0">
                                        <td colspan="5" class="text-center text-muted small py-3">Aucune ligne : la journée sera considérée comme non répartie.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <button type="button" class="btn btn-outline-primary btn-sm" @click="add()">
                                <i class="bi bi-plus-lg me-1"></i>Ajouter une tâche
                            </button>
                            <div class="small">
                                Réparti : <strong x-text="fmt(total) + ' h'"></strong> / <span x-text="fmt(max) + ' h'"></span>
                                <span x-show="remaining > 0" class="badge bg-warning text-dark ms-2" x-text="fmt(remaining) + ' h non réparties'"></span>
                                <span x-show="remaining < 0" class="badge bg-danger ms-2" x-text="'Dépassement de ' + fmt(-remaining) + ' h'"></span>
                                <span x-show="remaining === 0 && lines.length" class="badge bg-success ms-2">Journée entièrement répartie</span>
                            </div>
                        </div>
                        <div class="form-text small mt-2">
                            ★ = tâches auxquelles l'employé est affecté. Une autre tâche du chantier reste possible (un avertissement s'affichera).
                            Le total peut être inférieur aux heures de présence, jamais supérieur.
                        </div>
                    </div>
                    <div class="card-footer d-flex justify-content-between">
                        <a href="{{ route('attendances.index') }}" class="btn btn-secondary">Retour</a>
                        <button type="submit" class="btn btn-primary" :disabled="remaining < 0">
                            <i class="bi bi-save me-1"></i>Enregistrer la répartition
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.app>
