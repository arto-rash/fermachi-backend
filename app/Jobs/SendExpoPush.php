<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\ExpoPush;
use App\Services\FcmPush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Background push delivery: Expo tokens (the RN app) and FCM tokens (the
 * Flutter app) for the same user. The class keeps its name so jobs already
 * sitting in the queue still deserialize.
 *
 * Originally only Expo push. Lifted out of PushDatabaseNotification so the
 * external exp.host HTTP call (up to 8s, plus token pruning) runs on its own
 * `push` lane and retries transient outages instead of blocking — and never
 * starves the latency-sensitive `broadcasts` lane.
 */
class SendExpoPush implements ShouldQueue
{
    use Queueable;

    /** A duplicate push is harmless, so retry transient exp.host failures. */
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

    public function handle(ExpoPush $expo, ?FcmPush $fcm = null): void
    {
        $fcm ??= app(FcmPush::class);
        $user = User::find($this->userId);

        if ($user) {
            $expo->send($user, $this->title, $this->body, $this->data);
            $fcm->send($user, $this->title, $this->body, $this->data);
        }
    }
}
