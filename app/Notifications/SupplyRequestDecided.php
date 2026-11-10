<?php

namespace App\Notifications;

use App\Models\SupplyRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class SupplyRequestDecided extends Notification
{
    use Queueable;

    public function __construct(public SupplyRequest $supplyRequest) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $sr       = $this->supplyRequest;
        $approved = $sr->status === 'approuvee';

        return [
            'title'   => $approved ? 'Demande approuvée' : 'Demande refusée',
            'message' => "Votre demande {$sr->reference} a été " . ($approved ? 'approuvée.' : 'refusée : ' . $sr->rejection_reason),
            'url'     => route('supply-requests.show', $sr),
            'icon'    => $approved ? 'bi-check-circle' : 'bi-x-circle',
            'color'   => $approved ? 'success' : 'danger',
        ];
    }
}
