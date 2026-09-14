<?php

namespace App\Services\Weather;

/** Conditions now plus the days ahead, for one point on the map. */
readonly class WeatherReport
{
    /** @param  list<WeatherDay>  $days */
    public function __construct(
        public float $temperatureC,
        public float $feelsLikeC,
        public float $windKmh,
        public int $humidity,
        public string $condition,
        /** The provider's name for the nearest settlement, when it gives one. */
        public ?string $place,
        public array $days,
        /**
         * That settlement's name per locale, so an Azerbaijani page does not
         * read "Baku City". Cached with the forecast and picked at render, so
         * one entry serves every language.
         *
         * @var array<string, string>
         */
        public array $placeNames = [],
    ) {}

    /** Today, when the outlook covers it. The advice reads overnight lows from here. */
    public function today(): ?WeatherDay
    {
        return $this->days[0] ?? null;
    }

    public function tomorrow(): ?WeatherDay
    {
        return $this->days[1] ?? null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'temperature_c' => round($this->temperatureC),
            'feels_like_c' => round($this->feelsLikeC),
            'wind_kmh' => round($this->windKmh),
            'humidity' => $this->humidity,
            'condition' => $this->condition,
            'place' => $this->place,
            'days' => array_map(fn (WeatherDay $d) => $d->toArray(), $this->days),
        ];
    }
}
