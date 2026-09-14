<?php

namespace App\Services\Weather;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * OpenWeatherMap, on the free tier.
 *
 * Two calls: current conditions, and the 5-day/3-hour forecast which is folded
 * into days here. Their free tier allows commercial use with attribution, which
 * is why it is the default; the paid "One Call" endpoint would give daily
 * aggregates in one request but is not worth a bill for a home-screen strip.
 */
class OpenWeatherProvider implements WeatherProvider
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    public function forecast(float $lat, float $lng): ?WeatherReport
    {
        if ($this->apiKey === '') {
            return null;
        }

        try {
            $query = ['lat' => $lat, 'lon' => $lng, 'appid' => $this->apiKey, 'units' => 'metric'];

            $now = $this->http()->get('/weather', $query);
            $ahead = $this->http()->get('/forecast', $query);
            if (! $now->successful() || ! $ahead->successful()) {
                return null;
            }

            return $this->toReport($now->json(), $ahead->json(), $this->placeNames($lat, $lng));
        } catch (\Throwable $e) {
            // A forecast is decoration. Record it and show the page without one.
            report($e);

            return null;
        }
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->acceptJson()
            // A blip on their side should cost a retry, not the card.
            ->retry(2, 500, throw: false);
    }

    /**
     * The settlement's name in every language the provider knows it by.
     *
     * Their weather endpoint only ever returns English, so an Azerbaijani page
     * read "Baku City". Reverse geocoding carries `local_names`. Kept separate
     * and for a month, because a town's name does not change with the weather.
     *
     * @return array<string, string>
     */
    private function placeNames(float $lat, float $lng): array
    {
        $key = sprintf('weather.place.v1:%.2f:%.2f', $lat, $lng);

        return Cache::remember($key, now()->addDays(30), function () use ($lat, $lng) {
            try {
                $res = $this->http()->get('https://api.openweathermap.org/geo/1.0/reverse', [
                    'lat' => $lat, 'lon' => $lng, 'limit' => 1, 'appid' => $this->apiKey,
                ]);
                if (! $res->successful()) {
                    return [];
                }
                $names = (array) data_get($res->json(), '0.local_names', []);

                return array_filter($names, 'is_string');
            } catch (\Throwable) {
                // A missing local name is a cosmetic loss, never a failed card.
                return [];
            }
        });
    }

    /**
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>  $ahead
     * @param  array<string, string>  $placeNames
     */
    private function toReport(array $now, array $ahead, array $placeNames = []): WeatherReport
    {
        return new WeatherReport(
            temperatureC: (float) data_get($now, 'main.temp', 0),
            feelsLikeC: (float) data_get($now, 'main.feels_like', 0),
            // They report metres per second; every farmer reads km/h.
            windKmh: (float) data_get($now, 'wind.speed', 0) * 3.6,
            humidity: (int) data_get($now, 'main.humidity', 0),
            condition: WeatherCondition::fromOpenWeather((int) data_get($now, 'weather.0.id', 800))->value,
            place: data_get($now, 'name') ?: null,
            placeNames: $placeNames,
            days: $this->toDays((array) data_get($ahead, 'list', [])),
        );
    }

    /**
     * Fold three-hourly slots into days.
     *
     * The free forecast has no daily summary, so the day's range is the extremes
     * across its slots, its wind is the worst of them (that is the one that
     * stops a spray) and its rain chance is the highest any slot reports.
     *
     * @param  array<int, array<string, mixed>>  $slots
     * @return list<WeatherDay>
     */
    private function toDays(array $slots): array
    {
        $byDate = [];
        foreach ($slots as $slot) {
            $date = substr((string) data_get($slot, 'dt_txt', ''), 0, 10);
            if ($date === '') {
                continue;
            }
            $temp = (float) data_get($slot, 'main.temp', 0);
            $wind = (float) data_get($slot, 'wind.speed', 0) * 3.6;
            $rain = (int) round(((float) data_get($slot, 'pop', 0)) * 100);
            $code = (int) data_get($slot, 'weather.0.id', 800);

            if (! isset($byDate[$date])) {
                $byDate[$date] = ['min' => $temp, 'max' => $temp, 'wind' => $wind, 'rain' => $rain, 'codes' => []];
            }
            $byDate[$date]['min'] = min($byDate[$date]['min'], $temp);
            $byDate[$date]['max'] = max($byDate[$date]['max'], $temp);
            $byDate[$date]['wind'] = max($byDate[$date]['wind'], $wind);
            $byDate[$date]['rain'] = max($byDate[$date]['rain'], $rain);
            $byDate[$date]['codes'][] = $code;
        }

        $days = [];
        foreach ($byDate as $date => $d) {
            $days[] = new WeatherDay(
                date: $date,
                minC: $d['min'],
                maxC: $d['max'],
                windKmh: $d['wind'],
                rainChance: $d['rain'],
                condition: WeatherCondition::fromOpenWeather($this->worstCode($d['codes']))->value,
            );
        }

        return $days;
    }

    /**
     * The day is named after its most disruptive hours: an afternoon storm
     * matters more to a plan than the clear morning around it.
     *
     * @param  list<int>  $codes
     */
    private function worstCode(array $codes): int
    {
        $rank = fn (int $c) => match (true) {
            $c >= 200 && $c < 300 => 5, // storm
            $c >= 600 && $c < 700 => 4, // snow
            $c >= 300 && $c < 600 => 3, // rain
            $c >= 700 && $c < 800 => 2, // fog
            $c > 802 => 1,              // cloud
            default => 0,
        };

        usort($codes, fn ($a, $b) => $rank($b) <=> $rank($a));

        return $codes[0] ?? 800;
    }
}
