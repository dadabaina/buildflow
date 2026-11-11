<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Détail de la journée de pointage : une journée de présence (attendances,
 * inchangée) peut être répartie entre plusieurs tâches, avec le poste exercé
 * et les heures passées sur chacune.
 *
 * Reprise de l'existant : chaque pointage déjà lié à une tâche devient une
 * ligne de détail (toutes ses heures, poste de l'employé s'il n'en a qu'un).
 * La colonne attendances.task_id est conservée (tâche principale).
 *
 * Uniquement des ajouts ; relançable si une exécution a été interrompue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendance_allocations')) {
            Schema::create('attendance_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('attendance_id')->constrained()->cascadeOnDelete();
                $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('job_type_id')->nullable()->constrained()->nullOnDelete();
                $table->decimal('hours', 5, 2);
                $table->string('note')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index('task_id');
            });
        }

        // Reprise : seulement les pointages sans détail (relançable sans doublon).
        $attendances = DB::table('attendances')
            ->whereNotNull('task_id')
            ->where('status', 'present')
            ->where('hours_worked', '>', 0)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('attendance_allocations')
                ->whereColumn('attendance_allocations.attendance_id', 'attendances.id'))
            ->get(['id', 'employee_id', 'task_id', 'task_note', 'hours_worked', 'created_by', 'created_at']);

        foreach ($attendances as $att) {
            DB::table('attendance_allocations')->insert([
                'attendance_id' => $att->id,
                'task_id'       => $att->task_id,
                'job_type_id'   => $this->defaultJobType($att->employee_id),
                'hours'         => $att->hours_worked,
                'note'          => $att->task_note,
                'created_by'    => $att->created_by,
                'created_at'    => $att->created_at ?? now(),
                'updated_at'    => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_allocations');
    }

    /** Poste par défaut : le poste principal, sinon le poste unique de l'employé. */
    private function defaultJobType(int $employeeId): ?int
    {
        $primary = DB::table('employees')->where('id', $employeeId)->value('job_type_id');
        if ($primary) {
            return $primary;
        }
        $postes = DB::table('employee_job_type')->where('employee_id', $employeeId)->pluck('job_type_id');

        return $postes->count() === 1 ? $postes->first() : null;
    }
};
