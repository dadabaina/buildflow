<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplyRequestItem extends Model
{
    protected $fillable = [
        'supply_request_id', 'material_id', 'description', 'quantity', 'unit', 'notes', 'sort_order',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
    ];

    public function supplyRequest()      { return $this->belongsTo(SupplyRequest::class); }
    public function material()           { return $this->belongsTo(Material::class); }
    public function purchaseOrderItems() { return $this->hasMany(PurchaseOrderItem::class); }

    /** Quantité déjà commandée (bons de commande non annulés). */
    public function orderedQuantity(): float
    {
        return (float) $this->purchaseOrderItems()
            ->whereHas('purchaseOrder', fn ($q) => $q->where('status', '!=', 'annule'))
            ->sum('quantity');
    }

    /** Quantité reçue sur l'ensemble des bons de commande liés. */
    public function receivedQuantity(): float
    {
        return (float) $this->purchaseOrderItems()
            ->whereHas('purchaseOrder', fn ($q) => $q->where('status', '!=', 'annule'))
            ->sum('received_quantity');
    }

    public function remainingToOrder(): float
    {
        return max(0, round((float) $this->quantity - $this->orderedQuantity(), 3));
    }
}
