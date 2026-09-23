<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Cities;
use Illuminate\Http\JsonResponse;

/**
 * @group Catalog
 *
 * The cities and districts a listing can be placed in, with every locale's
 * name and the town centre, so clients can search, localize and find the
 * nearest one to the device without a lookup service.
 */
class CityController extends Controller
{
    public function index(): JsonResponse
    {
        $data = collect(Cities::all())
            ->map(fn (array $c, string $slug) => [
                'slug' => $slug,
                'name' => ['az' => $c['az'], 'en' => $c['en'], 'ru' => $c['ru']],
                'lat' => (float) $c['lat'],
                'lng' => (float) $c['lng'],
            ])
            ->sortBy(fn (array $c) => Cities::azSortKey($c['name']['az']))
            ->values();

        return response()->json(['data' => $data])
            ->header('Cache-Control', 'public, max-age=86400');
    }
}
