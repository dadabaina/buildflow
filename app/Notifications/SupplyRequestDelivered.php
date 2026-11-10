<?php

namespace App\Notifications;

use App\Models\PurchaseOrder;
use App\Models\SupplyRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class SupplyRequestDelivered extends Notification
{
    use Queueable;

    public function __construct(public SupplyRequest $supplyRequest, public PurchaseOrder $purchaseOrder) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title'   => 'Livraison reçue',
            'message' => "Une livraison du BC {$this->purchaseOrder->reference} (demande {$this->supplyRequest->reference}) a été réceptionnée.",
            'url'     => route('supply-requests.show', $this->supplyRequest),
            'icon'    => 'bi-truck',
            'color'   => 'info',
        ];
    }
}
