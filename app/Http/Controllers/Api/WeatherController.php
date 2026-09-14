<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Weather\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Weather
 *
 * The forecast for the member's own land. Always 200: `data` is null when there
 * is no location to report on, or the provider could not be reached, so the
 * clients have one thing to check and the home page never fails over decoration.
 */
class WeatherController extends Controller
{
    public function show(Request $request, WeatherService $weather): JsonResponse
    {
        // Where the device says it is, offered by a client that asked its user
        // for permission. Only consulted when the account knows of no land, so
        // a member with a farm always gets the forecast for the field.
        $device = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
        ]);

        $at = isset($device['lat'], $device['lng'])
            ? ['lat' => (float) $device['lat'], 'lng' => (float) $device['lng']]
            : null;

        return response()->json(['data' => $weather->for($request->user(), $at)]);
    }
}
