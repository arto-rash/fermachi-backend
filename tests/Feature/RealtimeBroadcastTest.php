<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Events\NotificationPushed;
use App\Models\Booking;
use App\Models\Conversation;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\BookingRequestedNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RealtimeBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public function test_sending_a_message_broadcasts_message_sent(): void
    {
        Event::fake([MessageSent::class]);

        $a = User::factory()->create();
        $b = User::factory()->create();
        $conversation = Conversation::create(['subject' => 'Test', 'last_message_at' => now()]);
        $conversation->participants()->attach([$a->id, $b->id]);

        Sanctum::actingAs($a);
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Salam'])
            ->assertCreated();

        Event::assertDispatched(MessageSent::class, fn (MessageSent $e) => $e->message->conversation_id === $conversation->id
            && $e->message->body === 'Salam');
    }

    public function test_a_database_notification_triggers_a_live_broadcast(): void
    {
        Event::fake([NotificationPushed::class]);

        $provider = User::factory()->create();
        $customer = User::factory()->create();
        $listing = Listing::factory()->create(['provider_id' => $provider->id]);
        $booking = Booking::factory()->create([
            'customer_id' => $customer->id,
            'provider_id' => $provider->id,
            'listing_id' => $listing->id,
        ]);

        // Sending the notification should fan out to a live broadcast for the bell.
        $provider->notify(new BookingRequestedNotification($booking));

        Event::assertDispatched(
            NotificationPushed::class,
            fn (NotificationPushed $e) => $e->userId === $provider->id,
        );
    }
}
