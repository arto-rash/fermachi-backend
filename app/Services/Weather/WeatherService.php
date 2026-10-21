<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Support\Cities;
use Illuminate\Support\Facades\Cache;

/**
 * Where the member farms, and what the sky is doing there.
 *
 * The land comes first: a farmer wants the forecast for the field, not for
 * wherever they happened to sign up from. Only when there is no farm does this
 * fall back to the account's own coordinates, and when there is neither it says
 * so rather than guessing at a city.
 */
class WeatherService
{
    public function __construct(
        private readonly WeatherProvider $provider,
        private readonly FarmAdvice $advice,
    ) {}

    /**
     * @param  array{lat: float, lng: float}|null  $device  Coordinates the
     *   member's browser or phone offered, used only when there is nothing on
     *   the account to go on.
     * @return array<string, mixed>|null
     */
    public function for(User $user, ?array $device = null): ?array
    {
        $at = $this->locate($user, $device);
        if ($at === null) {
            return null;
        }

        $report = $this->cached($at['lat'], $at['lng']);
        if ($report === null) {
            return null;
        }

        return [
            // The farm's own name beats the provider's nearest settlement: the
            // member named it, so they recognise it instantly.
            'place' => $at['label'] ?? $this->placeName($report, $at),
            // Always the settlement, never the farm's name: the short label
            // for the home chip ("Şəki · 18°").
            'town' => $this->placeName($report, $at),
            'source' => $at['source'],
            'lat' => $at['lat'],
            'lng' => $at['lng'],
            'advice' => $this->advice->for($report),
        ] + $report->toArray();
    }

    /**
     * The settlement in the reader's own language: our own list of
     * Azerbaijan's places first (OpenWeather's names read "Lankaran
     * District"), then the provider's localised name, then its English one.
     *
     * @param  array{lat: float, lng: float}  $at
     */
    private function placeName(WeatherReport $report, array $at): ?string
    {
        return Cities::name(Cities::nearest((float) $at['lat'], (float) $at['lng']))
            ?? $report->placeNames[app()->getLocale()] ?? $report->place;
    }

    /**
     * The first farm, else the account's own coordinates, else wherever the
     * device says it is, else nothing.
     *
     * `oldest()` rather than the `latest()` used for farm lists: the
     * registration wizard creates the first farm, so it is the one the account
     * was set up around, and adding a second must not silently move the
     * forecast somewhere else.
     *
     * The device comes last on purpose. A farmer standing in town wants the
     * forecast for their field, not for where they are having lunch; it is only
     * the answer when the account knows of no land at all.
     *
     * @param  array{lat: float, lng: float}|null  $device
     * @return array{lat: float, lng: float, label: ?string, source: string}|null
     */
    private function locate(User $user, ?array $device = null): ?array
    {
        $farm = $user->farms()->oldest()->first();
        if ($farm !== null) {
            return [
                // decimal:7 casts come back as strings.
                'lat' => (float) $farm->latitude,
                'lng' => (float) $farm->longitude,
                'label' => $farm->name,
                'source' => 'farm',
            ];
        }

        if ($user->home_lat !== null && $user->home_lng !== null) {
            return [
                'lat' => (float) $user->home_lat,
                'lng' => (float) $user->home_lng,
                'label' => null,
                'source' => 'home',
            ];
        }

        if ($device !== null) {
            return ['lat' => $device['lat'], 'lng' => $device['lng'], 'label' => null, 'source' => 'device'];
        }

        return null;
    }

    /**
     * One upstream call per district per half hour.
     *
     * Coordinates are rounded to two decimals, about a kilometre, before they
     * become a key. Farms in the same district therefore share a forecast,
     * which is both accurate enough for weather and what keeps the provider's
     * free tier out of reach.
     */
    private function cached(float $lat, float $lng): ?WeatherReport
    {
        $key = sprintf('weather.forecast.v1:%.2f:%.2f', $lat, $lng);
        $minutes = (int) config('weather.cache_minutes', 30);

        $cached = Cache::get($key);
        if ($cached instanceof WeatherReport) {
            return $cached;
        }

        $report = $this->provider->forecast($lat, $lng);
        // A failure is not cached: the next page view should try again rather
        // than inherit half an hour of nothing.
        if ($report !== null) {
            Cache::put($key, $report, now()->addMinutes($minutes));
        }

        return $report;
    }
}
