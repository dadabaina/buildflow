<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Une ligne du détail de la journée : tâche + poste exercé + heures. */
class AttendanceAllocation extends Model
{
    protected $fillable = [
        'attendance_id', 'task_id', 'job_type_id', 'hours', 'note', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'hours' => 'decimal:2',
    ];

    public function attendance() { return $this->belongsTo(Attendance::class); }
    public function task()       { return $this->belongsTo(Task::class); }
    public function jobType()    { return $this->belongsTo(JobType::class); }
    public function createdBy()  { return $this->belongsTo(User::class, 'created_by'); }
    public function updatedBy()  { return $this->belongsTo(User::class, 'updated_by'); }
}
