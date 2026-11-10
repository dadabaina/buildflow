<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Réception (totale ou partielle) d'un bon de commande, avec le bon de livraison fournisseur. */
class PurchaseReception extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'purchase_order_id', 'warehouse_id', 'received_by',
        'reception_date', 'delivery_note_ref', 'notes',
    ];

    protected $casts = [
        'reception_date' => 'date',
    ];

    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }
    public function warehouse()     { return $this->belongsTo(Warehouse::class); }
    public function receiver()      { return $this->belongsTo(User::class, 'received_by'); }
    public function items()         { return $this->hasMany(PurchaseReceptionItem::class); }
}
