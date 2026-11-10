<?php

namespace App\Notifications;

use App\Models\SupplyRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class SupplyRequestSubmitted extends Notification
{
    use Queueable;

    public function __construct(public SupplyRequest $supplyRequest) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $sr = $this->supplyRequest;

        return [
            'title'   => "Demande d'approvisionnement à approuver",
            'message' => "{$sr->reference} ({$sr->project?->name}) soumise par {$sr->requester?->name}"
                . ($sr->priority === 'urgente' ? ' — URGENTE' : '') . '.',
            'url'     => route('supply-requests.show', $sr),
            'icon'    => 'bi-clipboard-check',
            'color'   => $sr->priority === 'urgente' ? 'danger' : 'warning',
        ];
    }
}
