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
        return response()->json(['data' => $weather->for($request->user())]);
    }
}
