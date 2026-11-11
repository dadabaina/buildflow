<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    use HasFactory, SoftDeletes, BelongsToCompany;

    protected $fillable = [
        'company_id', 'job_type_id', 'region_id', 'supplier_id',
        'matricule', 'first_name', 'last_name', 'photo_path', 'email', 'phone',
        'address', 'birth_date', 'hire_date', 'end_date',
        'contract_type', 'payment_frequency', 'daily_rate', 'weekly_rate', 'monthly_salary',
        'rib', 'notes', 'is_active',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'hire_date' => 'date',
        'end_date' => 'date',
        'is_active' => 'boolean',
        'daily_rate' => 'decimal:2',
        'weekly_rate' => 'decimal:2',
        'monthly_salary' => 'decimal:2',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function jobType()
    {
        return $this->belongsTo(JobType::class);
    }

    public function jobTypes()
    {
        return $this->belongsToMany(JobType::class, 'employee_job_type');
    }

    public function region()
    {
        return $this->belongsTo(Region::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function projects()
    {
        return $this->belongsToMany(Project::class, 'project_employees')
            ->withPivot([
                'role', 'start_date', 'end_date', 'is_active',
                'payment_frequency', 'daily_rate', 'weekly_rate', 'monthly_salary',
            ])
            ->withTimestamps();
    }

    public function tasks()
    {
        return $this->belongsToMany(Task::class, 'task_employees');
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }

    public function salaryPayments()
    {
        return $this->hasMany(SalaryPayment::class);
    }

    public function getFullNameAttribute(): string
    {
        return $this->first_name . ' ' . $this->last_name;
    }

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? asset('storage/' . $this->photo_path) : null;
    }

    public function getContractTypeLibelleAttribute(): string
    {
        return match ($this->contract_type) {
            'cdi' => 'CDI',
            'cdd' => 'CDD',
            'interim' => 'Intérim',
            'sous_traitant' => 'Sous-traitant',
            'journalier' => 'Journalier',
            default => $this->contract_type,
        };
    }

    public function getPaymentFrequencyLibelleAttribute(): string
    {
        return match ($this->payment_frequency) {
            'journalier' => 'Journalier',
            'hebdomadaire' => 'Hebdomadaire',
            'mensuel' => 'Mensuel',
            default => $this->payment_frequency,
        };
    }

    /**
     * Modalité et taux effectifs pour un chantier donné : reprend l'override
     * du pivot project_employees si défini, sinon retombe sur les valeurs
     * par défaut du salarié.
     */
    /** Postes que l'employé peut exercer : poste principal + postes secondaires. */
    public function postes()
    {
        $postes = $this->relationLoaded('jobTypes') ? $this->jobTypes : $this->jobTypes()->get();
        if ($this->job_type_id && ! $postes->contains('id', $this->job_type_id) && $this->jobType) {
            $postes = $postes->prepend($this->jobType);
        }

        return $postes->values();
    }

    /** Poste proposé par défaut : le principal, sinon le seul poste de l'employé. */
    public function defaultPosteId(): ?int
    {
        if ($this->job_type_id) {
            return $this->job_type_id;
        }
        $postes = $this->postes();

        return $postes->count() === 1 ? $postes->first()->id : null;
    }

    /**
     * Coût horaire indicatif sur un chantier, à partir du tarif effectif
     * (journée = 8 h, semaine = 6 jours, mois = 26 jours ouvrés).
     */
    public function hourlyCostFor(int $projectId): float
    {
        $rate = $this->effectiveRateFor($projectId);

        $daily = match ($rate['frequency']) {
            'hebdomadaire' => (float) ($rate['weekly_rate'] ?? 0) / 6,
            'mensuel'      => (float) ($rate['monthly_salary'] ?? 0) / 26,
            default        => (float) ($rate['daily_rate'] ?? 0),
        };

        return round($daily / 8, 2);
    }

    public function effectiveRateFor(int $projectId): array
    {
        $pivot = $this->projects()->where('projects.id', $projectId)->first()?->pivot;

        return [
            'frequency' => $pivot?->payment_frequency ?? $this->payment_frequency,
            'daily_rate' => $pivot?->daily_rate ?? $this->daily_rate,
            'weekly_rate' => $pivot?->weekly_rate ?? $this->weekly_rate,
            'monthly_salary' => $pivot?->monthly_salary ?? $this->monthly_salary,
        ];
    }
}
