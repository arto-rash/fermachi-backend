<?php

namespace App\Notifications;

use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Base class for every Fermachi notification.
 *
 * Implementing ShouldQueue moves the work off the request thread: writing the
 * `database` row, firing NotificationSent, and the broadcast + Expo push that
 * the PushDatabaseNotification listener fans out from it. A bulk
 * `Notification::send($manyUsers, ...)` therefore becomes one queued job per
 * recipient instead of an O(N) in-request stall.
 *
 * Dispatch-after-commit is guaranteed by the queue connection (`after_commit`
 * is true on both the redis and database connections) – several notifications
 * fire inside DB::transaction() right after creating the row the worker loads.
 *
 * Children only declare via()/toArray(); they inherit everything below.
 */
abstract class BaseNotification extends Notification implements ShouldQueue
{
    use LocalizesNotification;
    use Queueable;

    /** The DB write is cheap and idempotent (keyed by notification id). */
    public $tries = 3;

    public $backoff = 15;

    /**
     * Land database notifications on the latency-tolerant `notifications` lane
     * (see config/horizon.php). Set via viaQueues() rather than a $queue
     * property because the Queueable trait already declares $queue.
     *
     * @return array<string, string>
     */
    public function viaQueues(): array
    {
        return ['database' => 'notifications'];
    }
}
