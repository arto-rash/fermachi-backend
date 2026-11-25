<?php

use App\Http\Controllers\Api\AdminAiController;
use App\Http\Controllers\Api\AdminBannerController;
use App\Http\Controllers\Api\AdminBookingController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminConversationController;
use App\Http\Controllers\Api\AdminEquipmentController;
use App\Http\Controllers\Api\AdminInboxController;
use App\Http\Controllers\Api\AdminListingController;
use App\Http\Controllers\Api\AdminStatsController;
use App\Http\Controllers\Api\AdminTractorController;
use App\Http\Controllers\Api\AiActionController;
use App\Http\Controllers\Api\AiConversationController;
use App\Http\Controllers\Api\AiPlanController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BannerController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\CrewController;
use App\Http\Controllers\Api\EquipmentController;
use App\Http\Controllers\Api\FarmController;
use App\Http\Controllers\Api\LegalController;
use App\Http\Controllers\Api\ListingContactController;
use App\Http\Controllers\Api\ListingDiscoveryController;
use App\Http\Controllers\Api\ListingPremiumController;
use App\Http\Controllers\Api\MetricsController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OperatorInviteController;
use App\Http\Controllers\Api\OtpController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ProviderListingController;
use App\Http\Controllers\Api\SectorController;
use App\Http\Controllers\Api\SellerProfileController;
use App\Http\Controllers\Api\SimaController;
use App\Http\Controllers\Api\SiteSettingsController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\TractorAccountController;
use App\Http\Controllers\Api\TractorJobController;
use App\Http\Controllers\Api\UnitedPaymentWebhookController;
use App\Http\Controllers\Api\UnitedTokenPaymentController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\WeatherController;
use Illuminate\Support\Facades\Route;

// Public auth. Identity is a phone number: the register wizard sends a code to
// it (otp/request), the member answers it (otp/verify), and the resulting token
// is spent by register. The throttles are the outer guard on how much SMS a
// caller can make the platform buy; OtpService enforces the per-number limits.
Route::prefix('auth')->group(function () {
    Route::post('otp/request', [OtpController::class, 'request'])->middleware('throttle:6,1');
    Route::post('otp/verify', [OtpController::class, 'verify'])->middleware('throttle:12,1');
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
    // Forgotten passwords go through the same code, with purpose=password_reset.
    Route::post('password/reset', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:12,1');
});

// Public catalog + discovery
Route::get('cities', [CityController::class, 'index']);
// Tractor works and their reference prices (public: farmers see them before signing in).
Route::get('tractor-services', [TractorAccountController::class, 'services']);
Route::get('categories', [CategoryController::class, 'index']);
Route::get('categories/{category}', [CategoryController::class, 'show']);

// Public production sectors (registration wizard picker cards)
Route::get('sectors', [SectorController::class, 'index']);
// The marketplace: browsing listings. Off while Fermachi is tractor sharing.
if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
    Route::get('listings', [ListingDiscoveryController::class, 'index']);
    Route::get('listings/{listing}', [ListingDiscoveryController::class, 'show']);
    // Seller contact details, fetched only when someone presses "show contact".
    // Keeping them off the listing payload is what stops crawlers harvesting the
    // numbers; the throttle is what stops anyone walking 17k listings for them.
    Route::get('listings/{listing}/contact', [ListingContactController::class, 'show'])
        ->middleware('throttle:20,1');
}

// Auctions (Hərrac). Browsing a lot and its bid history is public: a guest can
// watch a lot close live; bidding needs an account (below).
// Sales: the dated catalogues lots belong to, and the countdown buyers plan
// around. Browsing a sale and its lots is public.
// HƏRRAC (disabled): auctions are switched off; uncomment to bring them back.
// Route::get('auction-events', [AuctionEventController::class, 'index']);
// Route::get('auction-events/{event}', [AuctionEventController::class, 'show']);
// Route::get('auction-events/{event}/lots', [AuctionEventController::class, 'lots']);

// Route::get('auctions', [AuctionController::class, 'index']);
// Route::get('auctions/{auction}', [AuctionController::class, 'show']);
// Route::get('auctions/{auction}/bids', [AuctionController::class, 'bids']);

// Public promo banners for the dashboard carousel (empty list = render nothing)
Route::get('banners', [BannerController::class, 'index']);

// Anonymous presence ping from every client (visit + heartbeat); feeds the
// admin traffic stats. Public so logged-out browsing counts too.
Route::post('metrics/visit', [MetricsController::class, 'visit'])->middleware('throttle:60,1');

// Public legal documents (Privacy Policy + Terms of Service), edited by admins
Route::get('legal/{slug}', [LegalController::class, 'show']);

// United Payment server-to-server webhook (unauthenticated by nature; the handler
// re-queries the provider, so the payload is never trusted).
Route::post('payments/united/webhook', UnitedPaymentWebhookController::class);

// Public contact block (phone, email, socials), edited by admins at /admin/settings.
Route::get('settings/contact', [SiteSettingsController::class, 'contact']);

// Authenticated routes
Route::middleware('auth:sanctum')->group(function () {
    // Auth
    Route::prefix('auth')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::patch('profile', [AuthController::class, 'updateProfile']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::delete('account', [AuthController::class, 'deleteAccount']);

        // SIMA identity check. Required to bid; everything else runs on the
        // phone number alone.
        Route::post('sima/start', [SimaController::class, 'start'])->middleware('throttle:10,1');
        Route::post('sima/confirm', [SimaController::class, 'confirm'])->middleware('throttle:20,1');
    });

    // The forecast for the member's own land: their first farm, else the
    // coordinates on their account. Always 200, `data` null when neither.
    Route::get('weather', [WeatherController::class, 'show']);

    // Farms (farmer-owned)
    Route::apiResource('farms', FarmController::class);

    // Seller (təchizatçı) business identity — one per member, upserted.
    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        Route::get('seller-profile', [SellerProfileController::class, 'show']);
    }
    // Tractor side: an owner's company, an operator's profile (admin approves both).
    Route::put('owner-profile', [TractorAccountController::class, 'submitOwner']);
    Route::get('owner/planning', [TractorAccountController::class, 'planning']);
    Route::get('operator-profile', [TractorAccountController::class, 'showOperator']);
    Route::put('operator-profile', [TractorAccountController::class, 'saveOperator']);
    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        Route::put('seller-profile', [SellerProfileController::class, 'store']);
    }

    // Equipment / machinery (user-owned). Owning matching equipment gates
    // claiming a category's job and targets nearby open-request notifications.
    Route::apiResource('equipment', EquipmentController::class)->parameters(['equipment' => 'equipment']);
    // A company's drivers (FLOWS.md "Traktor işi" → Şirkət operatorları).
    Route::delete('equipment/{equipment}/assignment', [EquipmentController::class, 'leave']);
    Route::get('crew', [CrewController::class, 'index']);
    // Name only, throttled: no walking phone numbers for accounts.
    Route::get('crew/lookup', [CrewController::class, 'lookup'])->middleware('throttle:30,1');
    Route::post('crew', [CrewController::class, 'store']);
    Route::put('crew/{operator}', [CrewController::class, 'update']);
    Route::delete('crew/{operator}', [CrewController::class, 'destroy']);

    // Open requests posted by customers, discoverable + claimable by providers
    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        Route::get('requests/open', [BookingController::class, 'openRequests']);
    }

    // Bookings (lifecycle endpoints scoped by policy). Placing an order and
    // claiming an open request are transactions, so they need a confirmed phone.
    Route::get('bookings', [BookingController::class, 'index']);
    // Tractor jobs (FLOWS.md "Traktor işi").
    Route::post('tractor-jobs', [TractorJobController::class, 'store'])->middleware('verified');
    Route::get('tractor-jobs/nearby', [TractorJobController::class, 'nearby']);
    Route::post('tractor-jobs/{booking}/take', [TractorJobController::class, 'take'])->middleware('verified');
    // OFFERS (disabled): first come, first served since 21 Oct 2026 (FLOWS.md
    // "Traktor işi"). Owners bidding, the farmer picking, date haggling and the
    // separate driver invite. Uncomment to bring them back.
    // Route::get('tractor-jobs/{booking}/offers', [TractorJobController::class, 'offers']);
    // Route::post('tractor-jobs/{booking}/offers', [TractorJobController::class, 'storeOffer'])->middleware('verified');
    // Route::patch('job-offers/{offer}', [TractorJobController::class, 'updateOffer']);
    // Route::patch('job-offers/{offer}/withdraw', [TractorJobController::class, 'withdrawOffer']);
    // Route::patch('job-offers/{offer}/accept', [TractorJobController::class, 'acceptOffer']);
    // Route::patch('tractor-jobs/{booking}/propose-dates', [TractorJobController::class, 'proposeDates']);
    // Route::patch('tractor-jobs/{booking}/agree-dates', [TractorJobController::class, 'agreeDates']);
    // Route::get('tractor-jobs/{booking}/operators', [OperatorInviteController::class, 'candidates']);
    // Route::post('tractor-jobs/{booking}/invites', [OperatorInviteController::class, 'store'])->middleware('verified');
    // Route::patch('tractor-jobs/{booking}/operator/withdraw', [OperatorInviteController::class, 'withdraw']);
    // Route::get('operator-invites', [OperatorInviteController::class, 'index']);
    // Route::patch('operator-invites/{invite}/accept', [OperatorInviteController::class, 'accept'])->middleware('verified');
    // Route::patch('operator-invites/{invite}/decline', [OperatorInviteController::class, 'decline']);
    // Route::patch('operator-invites/{invite}/cancel', [OperatorInviteController::class, 'cancel']);
    // Ordering a listing, posting an open request.
    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        Route::post('bookings', [BookingController::class, 'store'])->middleware('verified');
    }
    Route::get('bookings/{booking}', [BookingController::class, 'show']);
    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        Route::patch('bookings/{booking}/claim', [BookingController::class, 'claim'])->middleware('verified');
    }
    Route::patch('bookings/{booking}/cancel', [BookingController::class, 'cancel']);
    // Accept/decline stay on with the market off: they only move an order that
    // already exists, so the last open marketplace orders can finish.
    Route::patch('bookings/{booking}/accept', [BookingController::class, 'accept']);
    Route::patch('bookings/{booking}/decline', [BookingController::class, 'decline']);
    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        Route::patch('bookings/{booking}/propose-price', [BookingController::class, 'proposePrice']);
        Route::patch('bookings/{booking}/agree-price', [BookingController::class, 'agreePrice']);
    }
    Route::patch('bookings/{booking}/withdraw', [BookingController::class, 'withdraw']);
    Route::patch('bookings/{booking}/start', [BookingController::class, 'start']);
    Route::patch('bookings/{booking}/complete', [BookingController::class, 'complete']);
    Route::patch('bookings/{booking}/confirm-done', [BookingController::class, 'confirmDone']);
    Route::post('bookings/{booking}/review', [BookingController::class, 'review']);
    Route::post('bookings/{booking}/payments', [PaymentController::class, 'storeForBooking'])->middleware('verified');

    // Auctions: bidding and the seller's decisions are transactions (verified
    // phone); watching is not. Creation rides on POST provider/listings with
    // sale_mode=auction.
    // HƏRRAC (disabled): auctions are switched off; uncomment to bring them back.
    //     Route::get('me/auctions', [AuctionController::class, 'mine']);
    //     Route::post('auctions/{auction}/bids', [AuctionController::class, 'bid'])->middleware(['verified', 'throttle:30,1']);
    //     Route::post('auctions/{auction}/buy-now', [AuctionController::class, 'buyNow'])->middleware(['verified', 'throttle:10,1']);
    //     Route::post('auctions/{auction}/watch', [AuctionController::class, 'watch']);
    //     Route::delete('auctions/{auction}/watch', [AuctionController::class, 'unwatch']);
    //     Route::patch('auctions/{auction}/cancel', [AuctionController::class, 'cancel']);
    //     Route::patch('auctions/{auction}/accept-reserve', [AuctionController::class, 'acceptReserve'])->middleware('verified');
    //     Route::patch('auctions/{auction}/decline-reserve', [AuctionController::class, 'declineReserve']);
    //     Route::patch('auctions/{auction}/relist', [AuctionController::class, 'relist'])->middleware('verified');

    // Payments
    Route::get('payments/{payment}', [PaymentController::class, 'show']);
    // Settle a redirect payment after the buyer returns from the hosted page
    // (the client polls this; the webhook above hits the same settle path).
    Route::post('payments/{payment}/confirm', [PaymentController::class, 'confirm']);
    Route::post('payments/{payment}/refund', [PaymentController::class, 'refund']);

    // Apple Pay / Google Pay (token payments, non-decrypted) — backend only.
    Route::prefix('payments/united')->group(function () {
        Route::post('token-order', [UnitedTokenPaymentController::class, 'createOrder']);
        Route::get('apple-pay/validation/{orderId}', [UnitedTokenPaymentController::class, 'applePayValidation']);
        Route::post('orders/{orderId}/apple-pay/complete', [UnitedTokenPaymentController::class, 'applePayComplete']);
        Route::post('orders/{orderId}/google-pay/complete', [UnitedTokenPaymentController::class, 'googlePayComplete']);
    });

    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        // Provider listings (any user can provide). Browsing your own listings is
        // open; publishing/editing them and buying promotion are gated on a
        // confirmed phone (you can't sell until you've confirmed your number).
        Route::prefix('provider')->group(function () {
            Route::get('listings', [ProviderListingController::class, 'index']);
            Route::get('listings/{listing}', [ProviderListingController::class, 'show']);
            Route::middleware('verified')->group(function () {
                Route::post('listings', [ProviderListingController::class, 'store']);
                Route::put('listings/{listing}', [ProviderListingController::class, 'update']);
                Route::patch('listings/{listing}', [ProviderListingController::class, 'update']);
                Route::delete('listings/{listing}', [ProviderListingController::class, 'destroy']);
                // Pay the monthly fee to promote a listing to the top of discovery.
                Route::post('listings/{listing}/premium', [ListingPremiumController::class, 'store']);
            });
        });
    }

    // Image uploads (listing photos, avatars)
    Route::post('uploads/image', [UploadController::class, 'image']);
    // Listing videos.
    if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
        Route::post('uploads/video', [UploadController::class, 'video']);
    }
    // Private identity documents for the tractor approvals (ID card, licence).
    Route::post('uploads/document', [UploadController::class, 'document']);
    // Re-frame a picture already stored, into a new file (the original stays).
    Route::post('uploads/crop', [UploadController::class, 'crop']);

    // FermachiAI — saved AI chats per user
    Route::get('ai/usage', [AiConversationController::class, 'usage']);
    // Köməkçi Pro: free week once, then a monthly card subscription.
    Route::get('ai/plan', [AiPlanController::class, 'show']);
    Route::post('ai/plan/trial', [AiPlanController::class, 'trial']);
    Route::post('ai/plan/subscribe', [AiPlanController::class, 'subscribe'])->middleware('verified');
    Route::post('ai/plan/cancel', [AiPlanController::class, 'cancel']);
    Route::post('ai/plan/resume', [AiPlanController::class, 'resume']);

    // Billing — read-only charge history (#6).
    Route::get('billing', [BillingController::class, 'index']);
    // Köməkçi: run an order or cancellation the assistant prepared (a card's
    // Təsdiqlə). Ordering needs a confirmed phone, as on the order form.
    Route::post('ai/actions/{id}/confirm', [AiActionController::class, 'confirm'])->middleware('verified')->whereUuid('id');
    Route::post('ai/transcribe', [AiConversationController::class, 'transcribe']);
    Route::get('ai/conversations', [AiConversationController::class, 'index']);
    Route::post('ai/conversations', [AiConversationController::class, 'store']);
    Route::get('ai/conversations/{conversation}', [AiConversationController::class, 'show']);
    Route::delete('ai/conversations/{conversation}', [AiConversationController::class, 'destroy']);
    Route::post('ai/conversations/{conversation}/messages', [AiConversationController::class, 'messages']);

    // Messaging
    Route::get('conversations', [ConversationController::class, 'index']);
    Route::get('conversations/{conversation}', [ConversationController::class, 'show']);
    Route::get('conversations/{conversation}/messages', [ConversationController::class, 'messages']);
    Route::post('conversations/{conversation}/messages', [ConversationController::class, 'sendMessage']);
    Route::patch('conversations/{conversation}/read', [ConversationController::class, 'markRead']);

    // Support (member side of the user<->admin help chat)
    Route::get('support', [SupportController::class, 'show']);
    Route::post('support/messages', [SupportController::class, 'sendMessage']);
    Route::post('support/rate', [SupportController::class, 'rate']);

    // Notifications
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::patch('notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::patch('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('device-tokens', [NotificationController::class, 'storeDeviceToken']);
    Route::delete('device-tokens/{id}', [NotificationController::class, 'deleteDeviceToken']);

    // Admin
    Route::middleware('role:admin')->prefix('admin')->group(function () {
        // The work inbox (nav badges + the admin home) and the action log.
        Route::get('inbox/counts', [AdminInboxController::class, 'counts']);
        Route::get('inbox', [AdminInboxController::class, 'index']);
        Route::get('activity', [AdminInboxController::class, 'activity']);
        Route::get('users', [AdminController::class, 'users']);
        // withTrashed: admins can open, manage and restore soft-deleted accounts.
        Route::get('users/{user}', [AdminController::class, 'showUser'])->withTrashed();
        // Correct an account: name, phone, email, rayon, types, owner and operator details.
        Route::patch('users/{user}', [AdminController::class, 'updateUser']);
        Route::patch('users/{user}/test', [AdminController::class, 'markTest'])->withTrashed();
        Route::patch('users/{user}/suspend', [AdminController::class, 'suspendUser'])->withTrashed();
        Route::patch('users/{user}/reactivate', [AdminController::class, 'reactivateUser'])->withTrashed();
        Route::patch('users/{user}/restore', [AdminController::class, 'restoreUser'])->withTrashed();
        // Tractor side: owner/operator approvals, reference prices, fuel price.
        Route::get('tractor/approvals', [AdminTractorController::class, 'approvals']);
        Route::get('users/{user}/tractor', [AdminTractorController::class, 'account']);
        Route::get('users/{user}/documents/{kind}', [AdminTractorController::class, 'document']);
        Route::patch('users/{user}/tractor/{side}/{decision}', [AdminTractorController::class, 'decide'])
            ->whereIn('side', ['owner', 'operator'])->whereIn('decision', ['approve', 'reject']);
        // One tractor: its texpasport, the approval, an admin's correction.
        Route::get('equipment/{equipment}/texpasport', [AdminEquipmentController::class, 'texpasport']);
        Route::patch('equipment/{equipment}/{decision}', [AdminEquipmentController::class, 'decide'])
            ->whereIn('decision', ['approve', 'reject']);
        Route::put('equipment/{equipment}', [AdminEquipmentController::class, 'adminUpdate']);
        Route::get('tractor/services', [AdminTractorController::class, 'services']);
        Route::patch('tractor/services/{service}', [AdminTractorController::class, 'updateService']);
        Route::put('tractor/settings', [AdminTractorController::class, 'updateSettings']);
        Route::get('bookings', [AdminController::class, 'bookings']);
        Route::get('bookings/{booking}', [AdminController::class, 'showBooking']);
        // Move a tractor job to any stage, with a note; both sides are told.
        Route::patch('bookings/{booking}/status', [AdminBookingController::class, 'status']);
        Route::get('payments', [AdminController::class, 'payments']);
        // A bank transfer reached our account: the job is funded.
        Route::patch('payments/{payment}/received', [AdminBookingController::class, 'paymentReceived']);
        // Köməkçi: who uses it, free weeks, Pro and its payments.
        Route::get('ai/summary', [AdminAiController::class, 'summary']);
        Route::get('ai/users', [AdminAiController::class, 'users']);
        Route::get('stats', [AdminController::class, 'stats']);
        Route::get('stats/traffic', [AdminStatsController::class, 'traffic']);
        if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
            Route::get('stats/listings', [AdminStatsController::class, 'listings']);
        }
        Route::get('stats/visitors', [AdminStatsController::class, 'visitors']);
        // HƏRRAC (disabled): auctions are switched off; uncomment to bring them back.
        //         Route::get('auctions', [AuctionController::class, 'adminIndex']);
        //         Route::get('auction-events', [AuctionEventController::class, 'adminIndex']);
        //         Route::post('auction-events', [AuctionEventController::class, 'store']);
        //         Route::patch('auction-events/{event}', [AuctionEventController::class, 'update']);
        //         Route::patch('auction-events/{event}/publish', [AuctionEventController::class, 'publish']);
        if (config('marketplace.market_enabled')) { // MARKET (disabled) unless MARKET_ENABLED=true
            // Staff posting stock: Fermachi's own, or a member's taken by phone.
            // Live at once, since an admin is the approver.
            Route::post('listings', [AdminListingController::class, 'store']);
            Route::get('listings', [AdminController::class, 'listings']);
            // withTrashed: the "listing awaiting approval" notification outlives the
            // listing it points at — a seller can withdraw a submission before an
            // admin gets to it. Resolving trashed rows here lets the review page say
            // so, instead of 404ing on a link we sent ourselves. Approve/reject keep
            // the default binding: a deleted listing must not be moderatable.
            Route::get('listings/{listing}', [AdminController::class, 'showListing'])->withTrashed();
            Route::patch('listings/{listing}/approve', [AdminController::class, 'approveListing']);
            Route::patch('listings/{listing}/reject', [AdminController::class, 'rejectListing']);
        }
        // How many times this lot may go to auction. The seller is capped at
        // the house limit; raising it is an admin decision and is recorded.
        // HƏRRAC (disabled): auctions are switched off; uncomment to bring them back.
        //         Route::patch('listings/{listing}/auction-runs', [AdminController::class, 'setAuctionRuns']);
        Route::get('support', [SupportController::class, 'adminIndex']);
        Route::get('support/{thread}', [SupportController::class, 'adminShow']);
        Route::post('support/{thread}/messages', [SupportController::class, 'adminReply']);
        Route::patch('support/{thread}/resolve', [SupportController::class, 'adminResolve']);

        // Read-only oversight of user-to-user conversations (safety/moderation).
        Route::get('conversations', [AdminConversationController::class, 'index']);
        Route::get('conversations/{conversation}', [AdminConversationController::class, 'show']);
        Route::get('conversations/{conversation}/messages', [AdminConversationController::class, 'messages']);
        // Fermachi's own lots get an order thread with the house account, which
        // nobody can log in as; an admin answers for it.
        Route::post('conversations/{conversation}/messages', [AdminConversationController::class, 'reply']);

        // Legal documents (Privacy Policy + Terms of Service)
        Route::get('legal', [LegalController::class, 'adminIndex']);
        Route::put('legal/{slug}', [LegalController::class, 'adminUpdate']);

        // Site contact block (phone, email, social links)
        Route::get('settings/contact', [SiteSettingsController::class, 'adminContact']);
        Route::put('settings/contact', [SiteSettingsController::class, 'updateContact']);

        // Promo banners (dashboard carousel)
        Route::get('banners', [AdminBannerController::class, 'index']);
        Route::post('banners', [AdminBannerController::class, 'store']);
        Route::patch('banners/{banner}', [AdminBannerController::class, 'update']);
        Route::delete('banners/{banner}', [AdminBannerController::class, 'destroy']);
    });
});
