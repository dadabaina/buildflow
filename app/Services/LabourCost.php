<?php

namespace App\Services;

use App\Models\AttendanceAllocation;
use Illuminate\Support\Collection;

/**
 * Coût réel (indicatif) de la main-d'œuvre par tâche, à partir du détail des
 * journées de pointage : heures × coût horaire effectif de l'employé sur le
 * chantier (tarif du chantier s'il existe, sinon celui de l'employé).
 *
 * Indicatif : la paie réelle passe par les paiements salariés ; ce coût n'est
 * donc pas ajouté aux dépenses (pas de double comptage).
 */
class LabourCost
{
    /**
     * @param  iterable<int>  $taskIds
     * @return Collection<int, array{hours: float, cost: float}>  indexé par task_id
     */
    public static function byTask(iterable $taskIds): Collection
    {
        $taskIds = collect($taskIds)->filter()->unique()->values();
        if ($taskIds->isEmpty()) {
            return collect();
        }

        $allocations = AttendanceAllocation::with('attendance.employee')
            ->whereIn('task_id', $taskIds)
            ->get();

        $rateCache = [];

        return $allocations->groupBy('task_id')->map(function (Collection $items) use (&$rateCache) {
            $cost = $items->sum(function (AttendanceAllocation $a) use (&$rateCache) {
                $att = $a->attendance;
                if (! $att || ! $att->employee) {
                    return 0;
                }
                $key = $att->employee_id . '-' . $att->project_id;
                $rateCache[$key] ??= $att->employee->hourlyCostFor($att->project_id);

                return (float) $a->hours * $rateCache[$key];
            });

            return ['hours' => round((float) $items->sum('hours'), 2), 'cost' => round($cost, 2)];
        });
    }

    /** Détail d'une tâche par employé et par poste. */
    public static function breakdown(int $taskId): Collection
    {
        return AttendanceAllocation::with(['attendance.employee', 'jobType'])
            ->where('task_id', $taskId)
            ->get()
            ->filter(fn ($a) => $a->attendance && $a->attendance->employee)
            ->groupBy(fn ($a) => $a->attendance->employee_id . '-' . ($a->job_type_id ?? 0))
            ->map(function (Collection $items) {
                $first    = $items->first();
                $employee = $first->attendance->employee;
                $hours    = (float) $items->sum('hours');
                $rate     = $employee->hourlyCostFor($first->attendance->project_id);

                return [
                    'employee' => $employee,
                    'poste'    => $first->jobType,
                    'days'     => $items->pluck('attendance_id')->unique()->count(),
                    'hours'    => round($hours, 2),
                    'cost'     => round($hours * $rate, 2),
                ];
            })
            ->sortByDesc('hours')
            ->values();
    }
}
