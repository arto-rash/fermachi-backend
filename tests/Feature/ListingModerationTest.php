<?php

namespace Tests\Feature;

use App\Enums\ApprovalStatus;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\PriceUnit;
use App\Enums\UserRole;
use App\Models\AdminActionLog;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\ListingApprovedNotification;
use App\Notifications\ListingPhotosRemovedNotification;
use App\Notifications\ListingRejectedNotification;
use App\Notifications\ListingSubmittedNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ListingModerationTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $admin;

    protected Category $tractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->seller = User::factory()->create();
        $this->seller->assignRole(UserRole::Member->value);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);

        $this->tractor = Category::where('slug', 'tractor')->firstOrFail();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'category_id' => $this->tractor->id,
            'type' => ListingType::Rental->value,
            'title' => 'MTZ Belarus 82',
            'price' => 60,
            'price_unit' => PriceUnit::PerHour->value,
            'currency' => 'AZN',
            'status' => ListingStatus::Available->value,
            'current_lat' => 40.4,
            'current_lng' => 49.8,
        ], $overrides);
    }

    private function createListing(array $overrides = []): int
    {
        Sanctum::actingAs($this->seller);

        return $this->postJson('/api/provider/listings', $this->payload($overrides))->json('data.id');
    }

    public function test_new_listing_is_pending_hidden_and_admin_notified(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->seller);

        $res = $this->postJson('/api/provider/listings', $this->payload())->assertCreated();
        $res->assertJsonPath('data.approval_status', ApprovalStatus::Pending->value);
        $id = $res->json('data.id');

        // Not visible in public discovery while pending.
        $this->getJson('/api/listings')->assertOk()->assertJsonMissing(['id' => $id]);

        Notification::assertSentTo($this->admin, ListingSubmittedNotification::class);
    }

    public function test_admin_approve_publishes_and_notifies_seller(): void
    {
        Notification::fake();
        $id = $this->createListing();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/approve")->assertOk()
            ->assertJsonPath('data.approval_status', ApprovalStatus::Approved->value);

        $this->getJson('/api/listings')->assertOk()->assertJsonFragment(['id' => $id]);
        Notification::assertSentTo($this->seller, ListingApprovedNotification::class);
    }

    public function test_admin_reject_hides_and_notifies_with_reason(): void
    {
        Notification::fake();
        $id = $this->createListing();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/reject", ['reason' => 'Blurry photos'])->assertOk()
            ->assertJsonPath('data.approval_status', ApprovalStatus::Rejected->value)
            ->assertJsonPath('data.rejection_reason', 'Blurry photos');

        $this->getJson('/api/listings')->assertOk()->assertJsonMissing(['id' => $id]);
        Notification::assertSentTo($this->seller, ListingRejectedNotification::class);
    }

    public function test_editing_content_sends_listing_back_to_pending(): void
    {
        $id = $this->createListing();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/approve")->assertOk();

        Sanctum::actingAs($this->seller);
        $this->putJson("/api/provider/listings/$id", $this->payload(['title' => 'Renamed tractor']))->assertOk()
            ->assertJsonPath('data.approval_status', ApprovalStatus::Pending->value);

        $this->getJson('/api/listings')->assertOk()->assertJsonMissing(['id' => $id]);
    }

    public function test_toggling_only_availability_keeps_it_approved(): void
    {
        $id = $this->createListing();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/approve")->assertOk();

        // Minimal edit changing only availability (required fields resent unchanged).
        Sanctum::actingAs($this->seller);
        $this->putJson("/api/provider/listings/$id", [
            'category_id' => $this->tractor->id,
            'type' => ListingType::Rental->value,
            'title' => 'MTZ Belarus 82',
            'status' => ListingStatus::Busy->value,
        ])->assertOk()->assertJsonPath('data.approval_status', ApprovalStatus::Approved->value);
    }

    public function test_listing_stores_multiple_photos(): void
    {
        Sanctum::actingAs($this->seller);
        $this->postJson('/api/provider/listings', $this->payload([
            'photo_urls' => ['https://x/a.jpg', 'https://x/b.jpg', 'https://x/c.jpg'],
        ]))->assertCreated()
            ->assertJsonPath('data.photos', ['https://x/a.jpg', 'https://x/b.jpg', 'https://x/c.jpg'])
            ->assertJsonPath('data.photo_url', 'https://x/a.jpg');
    }

    public function test_non_admin_cannot_moderate(): void
    {
        $id = $this->createListing();

        $other = User::factory()->create();
        $other->assignRole(UserRole::Member->value);
        Sanctum::actingAs($other);
        $this->patchJson("/api/admin/listings/$id/approve")->assertForbidden();
    }

    public function test_admin_listings_queue_defaults_to_pending(): void
    {
        $this->createListing(); // pending
        $approved = $this->createListing();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$approved/approve")->assertOk();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/listings')->assertOk()
            ->assertJsonMissing(['id' => $approved]); // approved one is not in the default pending queue
    }

    public function test_admin_approve_with_note_keeps_only_selected_photos(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->seller);
        $id = $this->postJson('/api/provider/listings', $this->payload([
            'photo_urls' => ['https://x/a.jpg', 'https://x/b.jpg', 'https://x/c.jpg'],
        ]))->json('data.id');

        Sanctum::actingAs($this->admin);
        // Removing a photo (b.jpg) now requires a reason the seller is notified about.
        $this->patchJson("/api/admin/listings/$id/approve", [
            'note' => 'Looks good.',
            'photos_reason' => 'Removed a blurry photo.',
            'photos' => ['https://x/a.jpg', 'https://x/c.jpg', 'https://evil/x.jpg'], // foreign url ignored
        ])->assertOk()
            ->assertJsonPath('data.approval_status', ApprovalStatus::Approved->value)
            ->assertJsonPath('data.photos', ['https://x/a.jpg', 'https://x/c.jpg'])
            ->assertJsonPath('data.photo_url', 'https://x/a.jpg');

        Notification::assertSentTo($this->seller, ListingApprovedNotification::class);
        Notification::assertSentTo($this->seller, ListingPhotosRemovedNotification::class);
    }

    public function test_removing_photos_requires_a_reason(): void
    {
        Sanctum::actingAs($this->seller);
        $id = $this->postJson('/api/provider/listings', $this->payload([
            'photo_urls' => ['https://x/a.jpg', 'https://x/b.jpg'],
        ]))->json('data.id');

        Sanctum::actingAs($this->admin);
        // Dropping b.jpg without a reason is rejected.
        $this->patchJson("/api/admin/listings/$id/approve", [
            'photos' => ['https://x/a.jpg'],
        ])->assertStatus(422)->assertJsonValidationErrors(['photos_reason']);
    }

    public function test_rejecting_a_listing_requires_a_reason(): void
    {
        $id = $this->createListing();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/reject")->assertStatus(422)->assertJsonValidationErrors(['reason']);
    }

    public function test_admin_can_fetch_a_pending_submission(): void
    {
        $id = $this->createListing();
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/listings/$id")->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.approval_status', ApprovalStatus::Pending->value);
    }

    /**
     * The "listing awaiting approval" notification outlives the listing: a
     * seller can withdraw a submission before an admin opens it. The review
     * route must still resolve it — otherwise the link we sent 404s, which the
     * web app surfaced as a server error page.
     */
    public function test_admin_can_fetch_a_withdrawn_submission(): void
    {
        $id = $this->createListing();
        Listing::findOrFail($id)->delete();

        Sanctum::actingAs($this->admin);
        $response = $this->getJson("/api/admin/listings/$id")->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.approval_status', ApprovalStatus::Pending->value);

        // The client keys off deleted_at to show "withdrawn" instead of the
        // approve/reject controls, so it has to actually come back.
        $this->assertNotNull($response->json('data.deleted_at'));
    }

    /** Resolving a withdrawn listing must not make it moderatable again. */
    public function test_admin_cannot_moderate_a_withdrawn_submission(): void
    {
        $id = $this->createListing();
        Listing::findOrFail($id)->delete();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/approve")->assertNotFound();
        $this->patchJson("/api/admin/listings/$id/reject", ['reason' => 'x'])->assertNotFound();
    }

    /** An id that never existed is still a 404, trashed handling aside. */
    public function test_admin_fetching_an_unknown_listing_404s(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/listings/999999')->assertNotFound();
    }

    public function test_admin_can_remove_an_approved_listing_with_a_message(): void
    {
        Notification::fake();
        $id = $this->createListing();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/approve")->assertOk();

        $this->patchJson("/api/admin/listings/$id/reject", ['reason' => 'Reported by users'])->assertOk()
            ->assertJsonPath('data.approval_status', ApprovalStatus::Rejected->value)
            ->assertJsonPath('data.rejection_reason', 'Reported by users');

        $this->getJson('/api/listings')->assertOk()->assertJsonMissing(['id' => $id]);
    }

    public function test_admin_can_filter_approved_submissions(): void
    {
        $approved = $this->createListing();
        $this->createListing(); // stays pending
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$approved/approve")->assertOk();

        $this->getJson('/api/admin/listings?status=approved')->assertOk()
            ->assertJsonFragment(['id' => $approved]);
    }

    public function test_resubmitting_requeues_the_listing_and_only_staff_edits_are_logged(): void
    {
        Sanctum::actingAs($this->seller);
        $id = $this->postJson('/api/provider/listings', $this->payload())->assertCreated()->json('data.id');
        $this->assertNotNull(Listing::find($id)->submitted_at);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/$id/approve")->assertOk();

        $this->travel(2)->hours();
        Sanctum::actingAs($this->seller);
        $this->putJson("/api/provider/listings/$id", $this->payload(['title' => 'Renamed tractor']))->assertOk();
        $this->assertTrue(Listing::find($id)->submitted_at->isAfter(now()->subMinute()));
        $this->assertSame(['listing.approved'], AdminActionLog::pluck('action')->map->value->all());

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/provider/listings/$id", $this->payload(['title' => 'Fixed by staff']))->assertOk();
        $edit = AdminActionLog::where('action', 'listing.edited')->sole();
        $this->assertContains('title', $edit->meta['fields']);
    }
}
