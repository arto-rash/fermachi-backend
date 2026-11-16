<?php

namespace App\Notifications;

/**
 * Köməkçi Pro events: the trial ends soon or ended, a renewal went through,
 * a renewal failed, Pro ended. Strings live under notifications.ai.<type>;
 * clients open Köməkçi for any ai_* type.
 */
class AiPlanNotification extends BaseNotification
{
    /** @param array<string, scalar|null> $params */
    public function __construct(public string $type, public array $params = []) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->type,
            'title' => $this->lang("ai.{$this->type}.title", $notifiable, $this->params),
            'body' => $this->lang("ai.{$this->type}.body", $notifiable, $this->params),
        ];
    }
}
