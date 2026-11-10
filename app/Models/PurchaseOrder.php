<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseOrder extends Model
{
    use HasFactory, SoftDeletes, BelongsToCompany;

    protected $fillable = [
        'company_id', 'project_id', 'supplier_id', 'warehouse_id', 'supply_request_id', 'created_by',
        'reference', 'order_date', 'delivery_date', 'status',
        'total_ht', 'tva_rate', 'total_ttc',
        'delivery_conditions', 'notes',
    ];

    protected $casts = [
        'order_date'    => 'date',
        'delivery_date' => 'date',
        'total_ht'      => 'decimal:2',
        'tva_rate'      => 'decimal:2',
        'total_ttc'     => 'decimal:2',
    ];

    /**
     * Transitions manuelles. Les passages à « partiellement livré » et « livré »
     * se font par les réceptions (voir refreshDeliveryStatus) ; la seule
     * exception est la clôture d'un BC partiellement livré dont le reliquat
     * ne sera jamais livré.
     */
    public static array $statusTransitions = [
        'brouillon'           => ['valide', 'annule'],
        'valide'              => ['annule'],
        'partiellement_livre' => ['livre'],
        'livre'               => [],
        'annule'              => [],
    ];

    protected static function booted(): void
    {
        static::creating(function (PurchaseOrder $po) {
            if (empty($po->reference)) {
                $year = now()->format('Y');
                $seq  = static::withoutGlobalScopes()
                    ->whereYear('created_at', $year)
                    ->count() + 1;
                $po->reference = sprintf('BC-%s-%03d', $year, $seq);
            }
        });
    }

    /* ── Relations ─────────────────────────────────────────── */

    public function company()    { return $this->belongsTo(Company::class); }
    public function project()    { return $this->belongsTo(Project::class); }
    public function supplier()   { return $this->belongsTo(Supplier::class); }
    public function createdBy()  { return $this->belongsTo(User::class, 'created_by'); }
    public function items()      { return $this->hasMany(PurchaseOrderItem::class)->orderBy('sort_order'); }
    public function warehouse()  { return $this->belongsTo(Warehouse::class); }
    public function receptions() { return $this->hasMany(PurchaseReception::class)->latest('reception_date')->latest('id'); }
    public function expenses()   { return $this->hasMany(Expense::class); }
    public function supplyRequest() { return $this->belongsTo(SupplyRequest::class); }

    /* ── Helpers ────────────────────────────────────────────── */

    public function recalcTotals(): void
    {
        $ht = $this->items()->sum('total');
        $this->update([
            'total_ht'  => $ht,
            'total_ttc' => round($ht * (1 + $this->tva_rate / 100), 2),
        ]);
    }

    public function canTransitionTo(string $newStatus): bool
    {
        return in_array($newStatus, self::$statusTransitions[$this->status] ?? []);
    }

    /** Une réception est possible sur un BC validé ou partiellement livré. */
    public function canReceive(): bool
    {
        return in_array($this->status, ['valide', 'partiellement_livre'], true);
    }

    /** Modifiable tant qu'aucune marchandise n'a été reçue. */
    public function isEditable(): bool
    {
        return in_array($this->status, ['brouillon', 'valide'], true) && ! $this->receptions()->exists();
    }

    /** Lignes reçues mais pas encore converties en dépense. */
    public function hasPendingExpense(): bool
    {
        return $this->items->contains(fn (PurchaseOrderItem $i) => $i->pendingExpenseQuantity() > 0);
    }

    /** Recalcule le statut de livraison à partir des quantités reçues. */
    public function refreshDeliveryStatus(): void
    {
        $items = $this->items()->get();
        $anyReceived = $items->contains(fn ($i) => (float) $i->received_quantity > 0);
        $allReceived = $items->isNotEmpty() && $items->every(fn ($i) => $i->remainingQuantity() <= 0);

        $status = $allReceived ? 'livre' : ($anyReceived ? 'partiellement_livre' : $this->status);
        if ($status !== $this->status) {
            $this->update(['status' => $status]);
        }
    }

    public function getStatusLibelleAttribute(): string
    {
        return match ($this->status) {
            'brouillon'           => 'Brouillon',
            'valide'              => 'Validé',
            'partiellement_livre' => 'Partiellement livré',
            'livre'               => 'Livré',
            'annule'              => 'Annulé',
            default               => $this->status,
        };
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return match ($this->status) {
            'brouillon'           => 'bg-secondary',
            'valide'              => 'bg-success',
            'partiellement_livre' => 'bg-warning text-dark',
            'livre'               => 'bg-info',
            'annule'              => 'bg-danger',
            default               => 'bg-secondary',
        };
    }
}
