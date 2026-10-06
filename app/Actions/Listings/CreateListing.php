<?php

namespace App\Actions\Listings;

use App\Enums\ApprovalStatus;
use App\Enums\AuctionStatus;
use App\Enums\ListingType;
use App\Enums\SaleMode;
use App\Enums\UserRole;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\ListingSubmittedNotification;
use App\Services\Auction\AuctionEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Create a listing, with its auction run when it is a lot.
 *
 * Two callers: a member posting their own (pending, admins told), and an admin
 * posting for somebody else (already approved, the run started at once). The
 * rules that differ between them are the two arguments; everything else - the
 * VÖEN gate, a lot carrying no fixed price, the draft auction row - is the same
 * either way and lives here so the two paths cannot drift apart.
 */
class CreateListing
{
    public function __construct(protected AuctionEngine $engine) {}

    /**
     * @param  array<string, mixed>  $data  Validated listing fields (no `auction` key).
     * @param  array<string, mixed>|null  $auctionParams  The validated `auction` block, for a lot.
     * @param  User|null  $approvedBy  The admin posting it, or null for a member's own submission.
     */
    public function __invoke(User $seller, array $data, ?array $auctionParams = null, ?User $approvedBy = null): Listing
    {
        $isAuction = ($data['sale_mode'] ?? SaleMode::Fixed->value) === SaleMode::Auction->value;

        // Selling goods pays a real, taxable business through escrow, so the
        // first Goods listing needs a VÖEN on the seller's profile. An auction
        // lot is exempt: a farmer selling a used tractor rarely has one, and
        // admin approval is the safeguard there. An admin posting for somebody
        // does not get to waive this on the seller's behalf.
        if (($data['type'] ?? null) === ListingType::Goods->value && ! $isAuction && ! $seller->canSellGoods()) {
            throw ValidationException::withMessages([
                'voen' => [__('messages.voen_required')],
            ]);
        }

        if ($approvedBy !== null) {
            $data['approval_status'] = ApprovalStatus::Approved->value;
            $data['approved_at'] = now();
            $data['approved_by'] = $approvedBy->id;
            $data['created_by_admin_id'] = $approvedBy->id;
        } else {
            $data['approval_status'] = ApprovalStatus::Pending->value;
            $data['submitted_at'] = now();
        }

        if ($isAuction) {
            // A lot has no fixed price: the auction row carries the numbers.
            $data['price'] = null;
            $data['price_unit'] = null;
        }

        $listing = DB::transaction(function () use ($seller, $data, $isAuction, $auctionParams) {
            $listing = $seller->listings()->create($data);
            if ($isAuction) {
                $listing->auctions()->create([
                    'seller_id' => $seller->id,
                    'status' => AuctionStatus::Draft->value,
                    'event_id' => $auctionParams['event_id'] ?? null,
                    'starting_price' => (int) $auctionParams['starting_price'],
                    'reserve_price' => $auctionParams['reserve_price'] ?? null,
                    'buy_now_price' => $auctionParams['buy_now_price'] ?? null,
                    // A lot in a sale closes with the sale, so it carries no
                    // run length of its own.
                    'duration_days' => isset($auctionParams['event_id']) ? null : (int) $auctionParams['duration_days'],
                    'scheduled_start_at' => $auctionParams['scheduled_start_at'] ?? null,
                ]);
            }

            return $listing;
        });

        if ($approvedBy !== null) {
            // Already reviewed by the person who posted it, so the clock starts
            // now rather than waiting for a moderator.
            if ($isAuction) {
                $this->engine->start($listing->latestAuction);
                // start() claimed an attempt straight on the row, so the model
                // in hand is one behind what the caller is about to render.
                $listing->refresh();
            }
        } else {
            $this->notifyAdmins($listing);
        }

        return $listing;
    }

    private function notifyAdmins(Listing $listing): void
    {
        $admins = User::role(UserRole::Admin->value)->get();
        if ($admins->isNotEmpty()) {
            Notification::send($admins, new ListingSubmittedNotification($listing));
        }
    }
}
