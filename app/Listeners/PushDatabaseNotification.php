<?php

namespace App\Listeners;

use App\Events\NotificationPushed;
use App\Models\User;
use App\Services\ExpoPush;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * One place that turns every stored (`database`) notification into real-time
 * delivery: a synchronous broadcast for the live in-app bell, plus an Expo push
 * for when the app is closed. Keeps the individual Notification classes simple
 * (they only declare `database`) and covers current + future notifications.
 */
class PushDatabaseNotification
{
    public function __construct(private ExpoPush $expo) {}

    public function handle(NotificationSent $event): void
    {
        // Only react once per notification — when its DB row is written.
        if ($event->channel !== 'database' || ! $event->notifiable instanceof User) {
            return;
        }

        $user = $event->notifiable;
        $data = method_exists($event->notification, 'toArray')
            ? $event->notification->toArray($user)
            : [];

        $title = (string) ($data['title'] ?? config('app.name', 'Fermachi'));
        $body = (string) ($data['body'] ?? '');

        // Live in-app update (WebSocket) — instant, no queue worker. A transport
        // failure (e.g. Reverb down) must not break the action that notified.
        try {
            broadcast(new NotificationPushed(
                $user->id,
                $data,
                $user->unreadNotifications()->count(),
            ));
        } catch (\Throwable $e) {
            report($e);
        }

        // Background push (delivered even when the app is closed).
        $this->expo->send($user, $title, $body, [
            'type' => $data['type'] ?? null,
            'booking_id' => $data['booking_id'] ?? null,
        ]);
    }
}
