<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseReceptionItem extends Model
{
    protected $fillable = [
        'purchase_reception_id', 'purchase_order_item_id', 'quantity', 'stock_movement_id',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
    ];

    public function reception()         { return $this->belongsTo(PurchaseReception::class, 'purchase_reception_id'); }
    public function purchaseOrderItem() { return $this->belongsTo(PurchaseOrderItem::class); }
    public function stockMovement()     { return $this->belongsTo(StockMovement::class); }
}
