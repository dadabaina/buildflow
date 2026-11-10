<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Demande d'approvisionnement : besoin exprimé par le terrain, approuvé puis
 * transformé en un ou plusieurs bons de commande.
 *
 * brouillon → soumise → approuvee → commandee (automatique quand tout est commandé) → cloturee
 *                     ↘ refusee
 * brouillon / soumise / approuvee → annulee
 */
class SupplyRequest extends Model
{
    use BelongsToCompany;

    public const STATUSES = [
        'brouillon' => ['Brouillon', 'bg-secondary'],
        'soumise'   => ['Soumise', 'bg-warning text-dark'],
        'approuvee' => ['Approuvée', 'bg-success'],
        'refusee'   => ['Refusée', 'bg-danger'],
        'commandee' => ['Commandée', 'bg-info'],
        'cloturee'  => ['Clôturée', 'bg-dark'],
        'annulee'   => ['Annulée', 'bg-light text-muted border'],
    ];

    public const PRIORITIES = [
        'normale' => ['Normale', 'bg-light text-dark border'],
        'urgente' => ['Urgente', 'bg-danger'],
    ];

    protected $fillable = [
        'company_id', 'project_id', 'warehouse_id', 'requested_by', 'approved_by',
        'reference', 'needed_by', 'priority', 'status', 'notes', 'rejection_reason',
        'submitted_at', 'approved_at',
    ];

    protected $casts = [
        'needed_by'    => 'date',
        'submitted_at' => 'datetime',
        'approved_at'  => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (SupplyRequest $request) {
            if (empty($request->reference)) {
                $year = now()->format('Y');
                $seq  = static::withoutGlobalScopes()->whereYear('created_at', $year)->count() + 1;
                do {
                    $reference = sprintf('DA-%s-%03d', $year, $seq++);
                } while (static::withoutGlobalScopes()->where('reference', $reference)->exists());
                $request->reference = $reference;
            }
        });
    }

    public function project()        { return $this->belongsTo(Project::class); }
    public function warehouse()      { return $this->belongsTo(Warehouse::class); }
    public function requester()      { return $this->belongsTo(User::class, 'requested_by'); }
    public function approver()       { return $this->belongsTo(User::class, 'approved_by'); }
    public function items()          { return $this->hasMany(SupplyRequestItem::class)->orderBy('sort_order'); }
    public function purchaseOrders() { return $this->hasMany(PurchaseOrder::class); }

    public function getStatusLibelleAttribute(): string
    {
        return self::STATUSES[$this->status][0] ?? $this->status;
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return self::STATUSES[$this->status][1] ?? 'bg-secondary';
    }

    public function getPriorityLibelleAttribute(): string
    {
        return self::PRIORITIES[$this->priority][0] ?? $this->priority;
    }

    public function getPriorityBadgeClassAttribute(): string
    {
        return self::PRIORITIES[$this->priority][1] ?? 'bg-light text-dark';
    }

    public function isEditable(): bool
    {
        return $this->status === 'brouillon';
    }

    /**
     * Brouillon : modifiable par le demandeur ou un approbateur.
     * Soumise : seul un approbateur peut encore l'ajuster (retirer des lignes,
     * changer les quantités) avant de l'approuver.
     */
    public function isEditableBy(User $user): bool
    {
        $canApprove = $user->can('supply_requests.approve');

        return match ($this->status) {
            'brouillon' => $this->requested_by === $user->id || $canApprove,
            'soumise'   => $canApprove,
            default     => false,
        };
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, ['brouillon', 'soumise', 'approuvee'], true)
            && ! $this->purchaseOrders()->where('status', '!=', 'annule')->exists();
    }

    /** Des bons de commande peuvent être créés depuis cette demande. */
    public function canBeOrdered(): bool
    {
        return $this->status === 'approuvee';
    }

    /**
     * Passe en « commandée » quand toutes les lignes sont entièrement commandées,
     * ou revient en « approuvée » si un BC a été annulé ou réduit.
     */
    public function refreshOrderStatus(): void
    {
        if (! in_array($this->status, ['approuvee', 'commandee'], true)) {
            return;
        }
        $items = $this->items()->get();
        $allOrdered = $items->isNotEmpty() && $items->every(fn (SupplyRequestItem $i) => $i->remainingToOrder() <= 0);
        $status = $allOrdered ? 'commandee' : 'approuvee';
        if ($status !== $this->status) {
            $this->update(['status' => $status]);
        }
    }
}
