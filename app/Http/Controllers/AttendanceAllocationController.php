<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\JobType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Répartition d'une journée de pointage entre plusieurs tâches, avec le poste
 * exercé et les heures de chacune.
 *
 * Règles :
 *  - le chef de chantier (ou tout utilisateur pouvant pointer) répartit la
 *    journée jusqu'à 48 h après la fin du jour travaillé ; ensuite seuls les
 *    utilisateurs pouvant modifier les pointages (attendances.edit) corrigent ;
 *  - total réparti ≤ heures de présence (avertissement s'il en reste) ;
 *  - poste : l'un des postes de l'employé (refus sinon) ;
 *  - tâche non affectée à l'employé : acceptée avec un avertissement.
 */
class AttendanceAllocationController extends Controller
{
    public function edit(Attendance $attendance)
    {
        $this->authorizeAllocation($attendance);

        $attendance->load(['employee.jobTypes', 'employee.jobType', 'project', 'allocations.task', 'allocations.jobType']);
        $employee = $attendance->employee;

        $assignedTaskIds = $employee
            ? $employee->tasks()->where('tasks.project_id', $attendance->project_id)->pluck('tasks.id')->all()
            : [];

        // Tâches du chantier, celles de l'employé en premier
        $tasks = $attendance->project->tasks()->orderBy('title')->get(['id', 'title', 'status'])
            ->sortBy(fn ($t) => in_array($t->id, $assignedTaskIds) ? 0 : 1)->values();

        $postes = $this->allowedPostes($attendance);

        return view('attendances.allocations', [
            'attendance'      => $attendance,
            'tasks'           => $tasks,
            'assignedTaskIds' => $assignedTaskIds,
            'postes'          => $postes,
            'defaultPosteId'  => $employee?->defaultPosteId(),
            'windowOpen'      => $attendance->isAllocationWindowOpen(),
        ]);
    }

    public function update(Request $request, Attendance $attendance)
    {
        $this->authorizeAllocation($attendance);
        $attendance->load(['employee', 'project']);

        $allowedPosteIds = $this->allowedPostes($attendance)->pluck('id')->all();

        $data = $request->validate([
            'lines'               => ['array'],
            'lines.*.task_id'     => ['nullable', Rule::exists('tasks', 'id')
                ->where(fn ($q) => $q->where('project_id', $attendance->project_id)->whereNull('deleted_at'))],
            'lines.*.job_type_id' => ['nullable', Rule::in($allowedPosteIds)],
            'lines.*.hours'       => ['required', 'numeric', 'min:0.25', 'max:24'],
            'lines.*.note'        => ['nullable', 'string', 'max:255'],
        ], [
            'lines.*.task_id.exists'  => "Cette tâche n'appartient pas au chantier de ce pointage.",
            'lines.*.job_type_id.in'  => "Ce poste ne fait pas partie des postes de l'employé.",
            'lines.*.hours.min'       => 'Minimum 0,25 h (15 min) par ligne.',
        ]);

        $lines = collect($data['lines'] ?? [])->values();
        $total = round($lines->sum(fn ($l) => (float) $l['hours']), 2);
        $max   = round((float) $attendance->hours_worked, 2);

        if ($total > $max + 0.001) {
            throw ValidationException::withMessages([
                'lines' => "Le total réparti ({$total} h) dépasse les heures de présence de la journée ({$max} h).",
            ]);
        }

        DB::transaction(function () use ($attendance, $lines) {
            $previous = $attendance->allocations()->get()->keyBy('id');
            $attendance->allocations()->delete();

            foreach ($lines as $line) {
                $attendance->allocations()->create([
                    'task_id'     => $line['task_id'] ?? null,
                    'job_type_id' => $line['job_type_id'] ?? null,
                    'hours'       => round((float) $line['hours'], 2),
                    'note'        => $line['note'] ?? null,
                    'created_by'  => $previous->first()?->created_by ?? Auth::id(),
                    'updated_by'  => Auth::id(),
                ]);
            }

            // Tâche principale (compatibilité avec l'ancien affichage) : celle qui a le plus d'heures.
            $main = $lines->filter(fn ($l) => ! empty($l['task_id']))->sortByDesc(fn ($l) => (float) $l['hours'])->first();
            $attendance->update(['task_id' => $main['task_id'] ?? null]);
        });

        // Avertissements (non bloquants)
        $warnings = [];
        $remaining = round($max - $total, 2);
        if ($remaining > 0) {
            $warnings[] = "{$remaining} h de la journée ne sont réparties sur aucune tâche.";
        }
        $assigned = $attendance->employee
            ? $attendance->employee->tasks()->pluck('tasks.id')->all()
            : [];
        $unassigned = $lines->pluck('task_id')->filter()
            ->reject(fn ($id) => in_array((int) $id, $assigned))
            ->unique();
        if ($unassigned->isNotEmpty()) {
            $titles = \App\Models\Task::whereIn('id', $unassigned)->pluck('title')->implode(', ');
            $warnings[] = "{$attendance->employee?->full_name} n'est pas affecté(e) à : {$titles}.";
        }

        $redirect = redirect()->route('attendances.allocations.edit', $attendance)
            ->with('success', 'Répartition de la journée enregistrée.');

        return $warnings ? $redirect->with('warning', implode(' ', $warnings)) : $redirect;
    }

    /* ── Helpers ─────────────────────────────────────────────── */

    private function authorizeAllocation(Attendance $attendance): void
    {
        $this->authorize('attendances.create');
        $this->authorizeProjectScope($attendance->project_id);

        abort_unless($attendance->canBeAllocated(), 403,
            "Seule une journée de présence avec des heures renseignées peut être répartie.");

        $user = Auth::user();
        abort_unless($attendance->isAllocationWindowOpen() || $user->can('attendances.edit'), 403,
            'Le délai de 48 h pour répartir cette journée est dépassé. Demandez à un responsable de la corriger.');
    }

    /** Postes autorisés : ceux de l'employé ; tous les postes de la société s'il n'en a aucun. */
    private function allowedPostes(Attendance $attendance)
    {
        $postes = $attendance->employee?->postes() ?? collect();

        return $postes->isNotEmpty()
            ? $postes
            : JobType::where('company_id', $attendance->company_id)->orderBy('name')->get();
    }
}
