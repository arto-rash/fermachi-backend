<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\FcmPush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Background push to a user's devices through Firebase Cloud Messaging.
 *
 * Lifted out of PushDatabaseNotification so the external HTTP call runs on its
 * own `push` lane and retries transient outages instead of blocking, and never
 * starves the latency-sensitive `broadcasts` lane.
 */
class SendPush implements ShouldQueue
{
    use Queueable;

    /** A duplicate push is harmless, so retry transient failures. */
    public $tries = 5;

    public $backoff = [10, 30, 60];

    /**
     * @param  array<string, mixed>  $data  deep-link payload (type, booking_id, …)
     */
    public function __construct(
        public int $userId,
        public string $title,
        public string $body,
        public array $data = [],
    ) {
        // Isolate slow external HTTP on the push lane (see config/horizon.php).
        $this->onQueue('push');
    }

    public function handle(FcmPush $fcm): void
    {
        $user = User::find($this->userId);

        if ($user) {
            $fcm->send($user, $this->title, $this->body, $this->data);
        }
    }
}
