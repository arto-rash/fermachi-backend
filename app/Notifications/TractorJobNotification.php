<?php

namespace App\Notifications;

use App\Models\Booking;

/**
 * Every tractor-job event (FLOWS.md "Traktor işi") is one notification with a
 * type: a new job nearby, an offer received or accepted, dates proposed… The
 * strings live under notifications.tractor.<type>. admin_status_changed also
 * carries `to` (the stage) and the admin's `note`.
 */
class TractorJobNotification extends BaseNotification
{
    /** @param array<string, scalar|null> $params */
    public function __construct(public string $type, public Booking $booking, public array $params = []) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $params = $this->params + [
            'reference' => $this->booking->reference,
            'service' => $this->booking->category?->name,
            'ha' => $this->booking->estimated_hectares !== null ? rtrim(rtrim(number_format((float) $this->booking->estimated_hectares, 2, '.', ''), '0'), '.') : '',
        ];
        // An admin moved the job (admin_status_changed): the stage by name.
        if (isset($this->params['to'])) {
            $params['status'] = $this->lang("tractor_stage.{$this->params['to']}", $notifiable);
        }

        return [
            'type' => $this->type,
            'title' => $this->lang("tractor.{$this->type}.title", $notifiable, $params),
            'body' => $this->lang("tractor.{$this->type}.body", $notifiable, $params),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ] + array_intersect_key($this->params, ['to' => true, 'note' => true]);
    }
}
