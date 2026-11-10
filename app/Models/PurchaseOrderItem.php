<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_order_id', 'material_id', 'supply_request_item_id', 'description', 'quantity', 'unit',
        'unit_price', 'total', 'sort_order', 'received_quantity', 'expensed_quantity',
    ];

    protected $casts = [
        'quantity'          => 'decimal:3',
        'received_quantity' => 'decimal:3',
        'expensed_quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'total'      => 'decimal:2',
    ];

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function material()
    {
        return $this->belongsTo(Material::class);
    }

    public function supplyRequestItem()
    {
        return $this->belongsTo(SupplyRequestItem::class);
    }

    /** Quantité restant à recevoir. */
    public function remainingQuantity(): float
    {
        return max(0, round((float) $this->quantity - (float) $this->received_quantity, 3));
    }

    /** Quantité reçue pas encore convertie en dépense. */
    public function pendingExpenseQuantity(): float
    {
        return max(0, round((float) $this->received_quantity - (float) $this->expensed_quantity, 3));
    }

    protected static function booted(): void
    {
        static::saving(function (PurchaseOrderItem $item) {
            $item->total = round((float) $item->quantity * (float) $item->unit_price, 2);
        });
    }
}
