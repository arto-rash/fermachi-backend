<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalStatus;
use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListingResource;
use App\Models\Listing;
use App\Models\MetricEvent;
use App\Support\Cities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @group Listings (discovery)
 *
 * Public discovery / search of available listings across every category
 * (equipment rental, services, goods).
 */
class ListingDiscoveryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'type' => ['nullable', Rule::in(ListingType::values())],
            'segment' => ['nullable', Rule::in(['machinery', 'services', 'supplies'])],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'q' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', Rule::in(Cities::slugs())],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'radius_km' => ['nullable', 'numeric', 'between:1,500'],
            'min_hp' => ['nullable', 'integer', 'min:1'],
            // Where the row came from. The sitemap asks for `fermachi` only:
            // an imported row's page is a stub that links out to the partner,
            // so it is the partner's page that belongs in a search result.
            'source' => ['nullable', Rule::in(ListingSource::values())],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = Listing::query()
            ->with(['provider', 'category.parent.parent'])
            ->where('status', ListingStatus::Available->value)
            // Only admin-approved listings are publicly discoverable.
            ->where('approval_status', ApprovalStatus::Approved->value)
            // Auction lots live under /auctions, not in the priced feed.
            ->fixedPrice();

        if ($request->filled('segment')) {
            $query->inSegment($request->string('segment')->toString());
        }

        // Kept for callers that really do mean the transaction shape, and for
        // links already out in the wild.
        if ($request->filled('type')) {
            $query->ofType($request->string('type')->toString());
        }

        if ($request->filled('category_id')) {
            $query->ofCategory($request->integer('category_id'));
        }

        if ($request->filled('source')) {
            $query->where('source', $request->string('source')->toString());
        }

        if ($request->filled('city')) {
            $query->where('city', $request->string('city')->toString());
        }

        if ($request->filled('q')) {
            $term = $request->string('q');
            $query->where('title', 'ilike', "%{$term}%");
        }

        if ($request->filled('min_hp')) {
            // horsepower lives in the JSONB attributes bag (rental machinery only).
            $query->whereRaw("(attributes->>'horsepower')::int >= ?", [$request->integer('min_hp')]);
        }

        $located = $request->filled('lat') && $request->filled('lng');

        if ($located) {
            // Located listings only; goods (null coords) drop out naturally.
            $query->withinRadius(
                (float) $request->input('lat'),
                (float) $request->input('lng'),
                (float) $request->input('radius_km', 50),
            );
        }

        // Our own members outrank the imported partner catalogue, always and
        // before anything else. That catalogue is far larger than ours, so
        // without this every real seller would be buried under referral cards
        // the platform earns nothing from. Premium then floats WITHIN each
        // group, which keeps a paid promotion worth buying.
        // reorder() drops the distance ordering withinRadius() added so we can
        // re-apply it below as the final sort.
        $query->reorder()
            ->orderByRaw("(source = '".ListingSource::Fermachi->value."') desc")
            ->orderByRaw('(premium_until is not null and premium_until > now()) desc')
            // The curated front row, below our own listings but above the rest
            // of the imported catalogue. Only set on imported rows, so it never
            // competes with a member's listing. Membership is what counts: the
            // row rotates daily with everything else (the hash below), since a
            // fixed rank order put the same partner listings on top every day.
            ->orderByRaw('(featured_rank is not null) desc')
            // A fifth of the partner catalogue has no image upstream, and a grid
            // that opens on two placeholders reads as broken. Imported rows with
            // a photo come first; ours are untouched by this and keep their own
            // order, so a member's new listing is never pushed down for want of
            // a picture.
            ->orderByRaw(
                "case when source = ? then 0 when photo_url is not null then 0 else 1 end",
                [ListingSource::Fermachi->value],
            );

        // The day this ordering belongs to, in Baku. Everything below that is
        // not a deliberate decision (paid, curated, nearest) rotates with it,
        // so a different set of listings leads each day while the order stays
        // fixed within the day, and page 2 never repeats page 1.
        $day = now('Asia/Baku')->toDateString();

        if ($located) {
            $query->orderBy('distance_km');
        } else {
            // A member's new listing gets the newest-first spotlight for a few
            // days; after that it joins the daily rotation. Imported rows never
            // use recency: a bulk import stamps them all with the same moment.
            $query->orderByRaw('case when source = ? and created_at >= ? then created_at end desc nulls last', [
                ListingSource::Fermachi->value,
                now()->subDays((int) config('marketplace.new_listing_boost_days', 3)),
            ]);
        }

        // The daily shuffle. Hashing the id with the day keeps the order stable
        // for the whole day (pagination stays consistent) and changes it at
        // midnight. It also interleaves the partner catalogues.
        $query->orderByRaw("md5(listings.id::text || ?)", [$day]);

        return ListingResource::collection(
            $query->paginate($request->integer('per_page', 20))
        );
    }

    public function show(Request $request, Listing $listing): ListingResource
    {
        // A non-approved listing is only visible to its owner or an admin.
        if ($listing->approval_status !== ApprovalStatus::Approved) {
            $user = $request->user();
            abort_unless($user && ($user->id === $listing->provider_id || $user->isAdmin()), 404);
        }

        // HƏRRAC (disabled): an auction lot has no public page while
        // auctions are off. Remove this line to bring them back.
        abort_if($listing->isAuction(), 404);

        $this->recordView($request, $listing);

        return ListingResource::make(
            $listing->load(['provider', 'category.parent.parent', 'latestAuction'])
        );
    }

    /**
     * Count the open for admin stats. Owner and admin opens are noise, not
     * demand, so they're skipped; a failure must never break the page.
     */
    private function recordView(Request $request, Listing $listing): void
    {
        $viewer = $request->user('sanctum');
        if ($viewer && ($viewer->id === $listing->provider_id || $viewer->isAdmin())) {
            return;
        }
        $platform = $request->header('X-Platform');
        // Crawlers opening listing pages are not demand (mobile's native UA is exempt).
        if ($platform !== 'mobile' && MetricEvent::isAutomatedUa($request->userAgent())) {
            return;
        }
        rescue(fn () => MetricEvent::create([
            'type' => MetricEvent::TYPE_LISTING_VIEW,
            'listing_id' => $listing->id,
            'user_id' => $viewer?->id,
            'visitor_id' => substr((string) $request->header('X-Visitor-Id'), 0, 64) ?: null,
            'platform' => in_array($platform, MetricEvent::PLATFORMS, true) ? $platform : null,
            'user_agent' => substr((string) $request->userAgent(), 0, 255) ?: null,
            'created_at' => now(),
        ]), report: false);
    }
}
