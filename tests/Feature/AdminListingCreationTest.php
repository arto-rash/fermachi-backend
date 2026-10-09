<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Listing;
use App\Models\SellerProfile;
use App\Models\User;
use App\Notifications\ListingCreatedForMemberNotification;
use App\Notifications\ListingSubmittedNotification;
use App\Support\HouseSeller;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Staff posting stock: Fermachi's own goods and lots, or a member's listing
 * taken by phone. Live at once, because an admin is the approver.
 */
class AdminListingCreationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $member;

    protected Category $goodsCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        Notification::fake();

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->member = User::factory()->create();
        $this->member->assignRole(UserRole::Member->value);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function lot(array $overrides = []): array
    {
        return array_replace_recursive([
            'category_id' => Category::query()->where('type', 'goods')->firstOrFail()->id,
            'type' => 'goods',
            'sale_mode' => 'auction',
            'lot_grade' => 'reparable',
            'title' => 'MTZ Belarus 80, 2012',
            'quantity_available' => 1,
            'unit' => 'ədəd',
            'auction' => ['starting_price' => 500, 'duration_days' => 7],
        ], $overrides);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function goods(array $overrides = []): array
    {
        return array_replace_recursive([
            'category_id' => Category::query()->where('type', 'goods')->firstOrFail()->id,
            'type' => 'goods',
            'title' => 'Buğda toxumu',
            'price' => 3,
            'price_unit' => 'per_kg',
            'quantity_available' => 500,
            'unit' => 'kq',
        ], $overrides);
    }

    public function test_the_house_account_exists_and_sells_under_its_own_voen(): void
    {
        $house = HouseSeller::user();

        $this->assertNotNull($house);
        $this->assertSame('Fermachi', $house->name);
        $this->assertTrue($house->canSellGoods());
        // Staff, not an admin: an admin flag would make the auction policy and
        // resources treat the seller as moderation rather than as a seller.
        $this->assertFalse($house->isAdmin());
    }

    public function test_an_admin_posts_fermachi_stock_and_it_is_live_at_once(): void
    {
        Sanctum::actingAs($this->admin);

        $res = $this->postJson('/api/admin/listings', $this->goods())
            ->assertCreated()
            ->assertJsonPath('data.approval_status', 'approved');

        $listing = Listing::findOrFail($res->json('data.id'));
        $this->assertSame(HouseSeller::id(), $listing->provider_id);
        $this->assertSame($this->admin->id, $listing->approved_by);
        $this->assertSame($this->admin->id, $listing->created_by_admin_id);
        $this->assertNotNull($listing->approved_at);

        // Already reviewed by the person who posted it.
        Notification::assertNothingSentTo($this->admin);
    }

    public function test_an_admin_posts_a_lot_for_a_member_and_the_clock_starts(): void
    {
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        Sanctum::actingAs($this->admin);

        $res = $this->postJson('/api/admin/listings', $this->lot(['provider_id' => $this->member->id]))
            ->assertCreated()
            // The attempt is claimed as the run starts, so the response must
            // already say 1 rather than the value the row had a moment before.
            ->assertJsonPath('data.auction_runs_used', 1)
            ->assertJsonPath('data.auction.run_no', 1);

        $listing = Listing::findOrFail($res->json('data.id'));
        $auction = $listing->auctions()->latest('id')->firstOrFail();

        $this->assertSame($this->member->id, $listing->provider_id);
        $this->assertSame($this->member->id, $auction->seller_id);
        $this->assertSame(AuctionStatus::Live, $auction->status);
        $this->assertSame(1, (int) $auction->run_no);
        $this->assertSame(1, (int) $listing->auction_runs_used);

        // Their name is on it, so they hear about it.
        Notification::assertSentTo($this->member, ListingCreatedForMemberNotification::class);
        Notification::assertNotSentTo($this->admin, ListingSubmittedNotification::class);
    }

    public function test_a_scheduled_start_waits_instead_of_going_live(): void
    {
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        Sanctum::actingAs($this->admin);

        $res = $this->postJson('/api/admin/listings', $this->lot([
            'auction' => [
                'starting_price' => 500,
                'duration_days' => 7,
                'scheduled_start_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
            ],
        ]))->assertCreated();

        $auction = Listing::findOrFail($res->json('data.id'))->auctions()->latest('id')->firstOrFail();
        $this->assertSame(AuctionStatus::Scheduled, $auction->status);
    }

    public function test_the_voen_rule_still_applies_to_a_member_without_one(): void
    {
        Sanctum::actingAs($this->admin);

        // Fixed-price goods need a VÖEN. An admin posting for somebody does not
        // get to waive the seller's own compliance rule.
        $this->postJson('/api/admin/listings', $this->goods(['provider_id' => $this->member->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('voen');

        SellerProfile::create([
            'user_id' => $this->member->id,
            'business_name' => 'Üzv MMC',
            'voen' => '1234567890',
        ]);

        $this->postJson('/api/admin/listings', $this->goods(['provider_id' => $this->member->id]))
            ->assertCreated();
    }

    public function test_a_lot_for_a_member_without_a_voen_is_fine(): void
    {
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/listings', $this->lot(['provider_id' => $this->member->id]))
            ->assertCreated();
    }

    public function test_a_member_cannot_post_through_the_admin_route(): void
    {
        Sanctum::actingAs($this->member);

        $this->postJson('/api/admin/listings', $this->goods())->assertForbidden();
    }

    public function test_a_member_cannot_name_another_seller_on_their_own_route(): void
    {
        Sanctum::actingAs($this->member);
        $other = User::factory()->create();
        $other->assignRole(UserRole::Member->value);

        // HƏRRAC (disabled): was $this->lot(...); goods prove the same rule
        // (and, unlike a lot, need the seller's VÖEN).
        SellerProfile::create(['user_id' => $this->member->id, 'business_name' => 'Üzv MMC', 'voen' => '1234567890']);
        $res = $this->postJson('/api/provider/listings', $this->goods(['provider_id' => $other->id]))
            ->assertCreated();

        // provider_id is not a field on the member request, so it is ignored.
        $this->assertSame($this->member->id, Listing::findOrFail($res->json('data.id'))->provider_id);
    }

    public function test_the_member_owns_what_was_posted_for_them(): void
    {
        Sanctum::actingAs($this->admin);
        // HƏRRAC (disabled): was $this->lot(...); goods prove the same rule
        // (and, unlike a lot, need the seller's VÖEN).
        SellerProfile::create(['user_id' => $this->member->id, 'business_name' => 'Üzv MMC', 'voen' => '1234567890']);
        $id = $this->postJson('/api/admin/listings', $this->goods(['provider_id' => $this->member->id]))
            ->assertCreated()->json('data.id');

        Sanctum::actingAs($this->member);
        $this->getJson('/api/provider/listings')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_an_admin_answers_a_house_lot_thread_but_not_a_members(): void
    {
        $buyer = User::factory()->create();
        $buyer->assignRole(UserRole::Member->value);
        $house = HouseSeller::user();

        $houseThread = \App\Models\Conversation::create(['last_message_at' => now()]);
        $houseThread->participants()->attach([$house->id, $buyer->id]);

        $memberThread = \App\Models\Conversation::create(['last_message_at' => now()]);
        $memberThread->participants()->attach([$this->member->id, $buyer->id]);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/admin/conversations/{$houseThread->id}/messages", ['body' => 'Sabah götürə bilərsiniz.'])
            ->assertCreated()
            ->assertJsonPath('data.sender.id', $house->id);

        $this->postJson("/api/admin/conversations/{$memberThread->id}/messages", ['body' => 'Salam'])
            ->assertForbidden();
    }
}
