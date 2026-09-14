<?php

namespace App\Services\Weather;

/**
 * A source of forecasts.
 *
 * Implementations do the network call and the mapping into our own vocabulary,
 * and nothing else: caching and the advice are the caller's business, so a
 * second provider is a mapping exercise rather than a rewrite.
 */
interface WeatherProvider
{
    /**
     * Conditions and the days ahead for a point.
     *
     * Returns null when the provider cannot answer. A forecast is a
     * nice-to-have, so it degrades to nothing rather than throwing into a page
     * that has other things to show.
     */
    public function forecast(float $lat, float $lng): ?WeatherReport;
}
