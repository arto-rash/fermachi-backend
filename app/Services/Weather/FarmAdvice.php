<?php

namespace App\Services\Weather;

/**
 * The one line worth reading.
 *
 * A temperature is already on the farmer's phone. What is not is whether
 * tonight will take the blossom, whether tomorrow is a wasted spray, or whether
 * to bring the harvest forward. This turns the numbers into that sentence.
 *
 * Order is deliberate: frost first because it is the only one that can cost a
 * crop overnight and cannot be undone in the morning; then rain, which moves a
 * harvest; then wind, which wastes a day of spraying; then heat, which is a
 * planning matter rather than an urgent one.
 */
class FarmAdvice
{
    /** Machine-readable so the clients pick an icon and a colour, not just a string. */
    public const FROST = 'frost';

    public const RAIN = 'rain';

    public const WIND = 'wind';

    public const HEAT = 'heat';

    public const CALM = 'calm';

    /** @return array{key: string, message: string} */
    public function for(WeatherReport $report): array
    {
        $c = (array) config('weather.advice');
        $today = $report->today();
        $tomorrow = $report->tomorrow();

        // Tonight's low. The outlook's first day covers the coming night.
        if ($today !== null && $today->minC < (float) ($c['frost_below_c'] ?? 2)) {
            return $this->say(self::FROST, ['min' => (int) round($today->minC)]);
        }

        // Tomorrow rather than today: today is already visible out of the window.
        if ($tomorrow !== null && $tomorrow->rainChance > (int) ($c['rain_above_pct'] ?? 60)) {
            return $this->say(self::RAIN, ['chance' => $tomorrow->rainChance]);
        }

        // Spraying above roughly 15 km/h drifts, which is the commonest wasted day.
        if ($report->windKmh > (float) ($c['wind_above_kmh'] ?? 15)) {
            return $this->say(self::WIND, ['wind' => (int) round($report->windKmh)]);
        }

        if ($today !== null && $today->maxC > (float) ($c['heat_above_c'] ?? 35)) {
            return $this->say(self::HEAT, ['max' => (int) round($today->maxC)]);
        }

        return $this->say(self::CALM);
    }

    /**
     * @param  array<string, mixed>  $vars
     * @return array{key: string, message: string}
     */
    private function say(string $key, array $vars = []): array
    {
        return ['key' => $key, 'message' => __("messages.weather_{$key}", $vars)];
    }
}
