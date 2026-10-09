<?php

namespace App\Notifications;

/**
 * An admin's decision on an owner or operator account (FLOWS.md "Traktor
 * işi" → Account types): owner_approved | owner_rejected | operator_approved
 * | operator_rejected. Strings under notifications.tractor_account.<type>.
 */
class TractorAccountNotification extends BaseNotification
{
    public function __construct(public string $type, public ?string $reason = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $params = ['reason' => $this->reason ?? ''];

        return [
            'type' => 'tractor_'.$this->type,
            'title' => $this->lang("tractor_account.{$this->type}.title", $notifiable, $params),
            'body' => $this->lang("tractor_account.{$this->type}.body", $notifiable, $params),
            'reason' => $this->reason,
        ];
    }
}
