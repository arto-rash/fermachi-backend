<?php

namespace App\Services\Weather;

/** One day of the outlook. Temperatures in °C, wind in km/h, rain as a percentage. */
readonly class WeatherDay
{
    public function __construct(
        /** ISO date, so the client formats it in its own locale. */
        public string $date,
        public float $minC,
        public float $maxC,
        public float $windKmh,
        public int $rainChance,
        /** Our own condition slug, not the provider's code: see WeatherCondition. */
        public string $condition,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'date' => $this->date,
            'min_c' => round($this->minC),
            'max_c' => round($this->maxC),
            'wind_kmh' => round($this->windKmh),
            'rain_chance' => $this->rainChance,
            'condition' => $this->condition,
        ];
    }
}
