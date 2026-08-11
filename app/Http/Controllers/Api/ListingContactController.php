<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalStatus;
use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Models\PartnerStore;
use App\Services\Tapagro\PhoneNormaliser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Listings (contact)
 *
 * How to reach the seller behind a listing.
 *
 * Deliberately its own endpoint rather than a field on ListingResource: the
 * numbers are then absent from the marketplace and detail payloads, so they
 * never appear in server-rendered HTML for a crawler to lift. The client asks
 * for them only when someone presses "show contact", and the route is throttled
 * so the catalogue cannot be walked for a phone book.
 */
class ListingContactController extends Controller
{
    public function show(Request $request, Listing $listing): JsonResponse
    {
        // Same visibility rule as the detail page: nothing hidden becomes
        // reachable through this door.
        abort_unless(
            $listing->approval_status === ApprovalStatus::Approved,
            404,
        );

        // Our own members are contacted through the booking flow and chat, so
        // their numbers are not handed out here.
        abort_unless($listing->isExternal(), 404);

        $store = PartnerStore::query()
            ->where('source', $listing->source?->value)
            ->where('external_id', $listing->external_store_id)
            ->first();

        if (! $store || ! $store->hasContact()) {
            return response()->json([
                'data' => [
                    'seller' => $listing->external_store_name,
                    'phones' => [],
                    'email' => null,
                    'website' => null,
                    'address' => null,
                    'delivery_cities' => [],
                ],
            ]);
        }

        return response()->json([
            'data' => [
                'seller' => $store->name ?: $listing->external_store_name,
                // `tel` is null when the digits can't form a real number, so the
                // client shows the text without a dead link.
                'phones' => array_map(fn (array $p) => [
                    'display' => $this->pretty($p['e164'] ?? null, $p['raw']),
                    'tel' => $p['e164'] ?? null,
                ], $store->phones ?? []),
                'email' => $store->email,
                'website' => $this->url($store->website),
                'address' => $store->address,
                'delivery_cities' => $store->delivery_cities ?? [],
            ],
        ]);
    }

    /** "+994 50 828 28 28", or the seller's own text when it isn't dialable. */
    private function pretty(?string $e164, string $raw): string
    {
        if ($e164 === null || ! str_starts_with($e164, '+994') || strlen($e164) !== 13) {
            return $raw;
        }

        $n = substr($e164, 4); // 9 national digits

        return sprintf('+994 %s %s %s %s', substr($n, 0, 2), substr($n, 2, 3), substr($n, 5, 2), substr($n, 7, 2));
    }

    /** Sellers type bare hosts as often as full URLs. */
    private function url(?string $website): ?string
    {
        if ($website === null) {
            return null;
        }

        return preg_match('#^https?://#i', $website) === 1 ? $website : 'https://'.ltrim($website, '/');
    }
}
