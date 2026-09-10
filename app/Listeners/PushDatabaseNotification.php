<?php

namespace App\Listeners;

use App\Events\NotificationPushed;
use App\Jobs\SendExpoPush;
use App\Models\User;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * One place that turns every stored (`database`) notification into real-time
 * delivery: a broadcast for the live in-app bell, plus an Expo push for when the
 * app is closed. Keeps the individual Notification classes simple (they only
 * declare `database`) and covers current + future notifications.
 *
 * Both side effects are *dispatched*, not run inline: the notification itself is
 * queued (see BaseNotification), so this runs on a worker, and it hands the
 * broadcast to the `broadcasts` lane and the Expo HTTP call to the `push` lane
 * rather than doing either here.
 */
class PushDatabaseNotification
{
    public function handle(NotificationSent $event): void
    {
        // Only react once per notification – when its DB row is written.
        if ($event->channel !== 'database' || ! $event->notifiable instanceof User) {
            return;
        }

        $user = $event->notifiable;
        $data = method_exists($event->notification, 'toArray')
            ? $event->notification->toArray($user)
            : [];

        // Live in-app bell update. The unread count is resolved lazily inside the
        // event so we never run a COUNT here. A transport failure must never fail
        // (and thus retry) the queued notification – that would re-send it.
        try {
            NotificationPushed::dispatch($user->id, $data);
        } catch (\Throwable $e) {
            report($e);
        }

        // Background push (delivered even when the app is closed), on its own lane.
        SendExpoPush::dispatch(
            $user->id,
            (string) ($data['title'] ?? config('app.name', 'Fermachi')),
            (string) ($data['body'] ?? ''),
            [
                'type' => $data['type'] ?? null,
                'booking_id' => $data['booking_id'] ?? null,
                'auction_id' => $data['auction_id'] ?? null,
            ],
        );
    }
}
