<?php

namespace Tests\Feature;

use App\Jobs\SendExpoPush;
use App\Models\Booking;
use App\Models\DeviceToken;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\BookingRequestedNotification;
use App\Services\ExpoPush;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase B: notifications are queued, the listener fans the Expo push onto its own
 * lane, and token pruning still works through the job.
 */
class QueuedNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    private function makeBooking(User $provider, User $customer): Booking
    {
        $listing = Listing::factory()->create(['provider_id' => $provider->id]);

        return Booking::factory()->create([
            'customer_id' => $customer->id,
            'provider_id' => $provider->id,
            'listing_id' => $listing->id,
        ]);
    }

    public function test_a_notification_is_queued_onto_the_notifications_lane(): void
    {
        Queue::fake();

        $provider = User::factory()->create();
        $customer = User::factory()->create();
        $booking = $this->makeBooking($provider, $customer);

        $provider->notify(new BookingRequestedNotification($booking));

        Queue::assertPushed(
            SendQueuedNotifications::class,
            fn (SendQueuedNotifications $job) => $job->queue === 'notifications',
        );
    }

    public function test_bulk_send_enqueues_one_job_per_recipient(): void
    {
        Queue::fake();

        $provider = User::factory()->create();
        $customer = User::factory()->create();
        $booking = $this->makeBooking($provider, $customer);

        $recipients = User::factory()->count(3)->create();
        Notification::send($recipients, new BookingRequestedNotification($booking));

        // One queued job per recipient – the request thread only enqueues.
        Queue::assertPushed(SendQueuedNotifications::class, 3);
    }

    public function test_the_listener_dispatches_a_queued_expo_push_on_the_push_lane(): void
    {
        // Fake only the push job so the notification still sends inline (sync),
        // firing NotificationSent → the listener.
        Bus::fake([SendExpoPush::class]);

        $provider = User::factory()->create();
        $customer = User::factory()->create();
        $booking = $this->makeBooking($provider, $customer);

        $provider->notify(new BookingRequestedNotification($booking));

        Bus::assertDispatched(
            SendExpoPush::class,
            fn (SendExpoPush $job) => $job->userId === $provider->id && $job->queue === 'push',
        );
    }

    public function test_expo_push_prunes_a_device_not_registered_token(): void
    {
        $user = User::factory()->create();
        DeviceToken::factory()->create([
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]',
            'platform' => 'ios',
        ]);

        Http::fake([
            'exp.host/*' => Http::response([
                'data' => [
                    ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']],
                ],
            ], 200),
        ]);

        (new SendExpoPush($user->id, 'Title', 'Body'))->handle(app(ExpoPush::class));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'exp.host'));
        $this->assertDatabaseMissing('device_tokens', [
            'token' => 'ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]',
        ]);
    }
}
