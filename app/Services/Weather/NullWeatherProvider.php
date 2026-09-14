<?php

namespace App\Services\Weather;

/**
 * Answers nothing, which is what should happen when no API key is configured.
 *
 * The card renders only when there is a forecast, so an unconfigured
 * environment quietly has no weather rather than logging an error per page view.
 */
class NullWeatherProvider implements WeatherProvider
{
    public function forecast(float $lat, float $lng): ?WeatherReport
    {
        return null;
    }
}
