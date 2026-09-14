<?php

// Hava proqnozu. Shown on the home screen for the land the member actually
// farms, and led by the part that changes a decision rather than by the
// temperature. See FLOWS.md -> "Hava proqnozu".
//
// `null` is the driver when no key is configured, so a missing key degrades to
// no card rather than to an error. OpenWeatherMap's free tier allows commercial
// use with attribution; the driver exists because Open-Meteo carries soil and
// evapotranspiration data that would suit a farming app better, and swapping to
// it should be config rather than a rewrite.
return [
    'driver' => env('WEATHER_DRIVER', 'openweather'),

    'openweather' => [
        'api_key' => env('WEATHER_API_KEY'),
        'base_url' => env('WEATHER_BASE_URL', 'https://api.openweathermap.org/data/2.5'),
        'timeout' => (int) env('WEATHER_TIMEOUT', 8),
    ],

    // How long a forecast is trusted. Coordinates are rounded to ~1km before
    // they become a cache key, so a whole district shares one upstream call and
    // the free tier is never approached.
    'cache_minutes' => (int) env('WEATHER_CACHE_MINUTES', 30),

    // What turns numbers into the one line worth reading, in priority order.
    // Frost leads because it is the only one that can cost a crop overnight.
    'advice' => [
        // Overnight minimum, °C, below which frost is called.
        'frost_below_c' => (int) env('WEATHER_FROST_BELOW_C', 2),
        // Chance of rain, %, at which tomorrow counts as wet.
        'rain_above_pct' => (int) env('WEATHER_RAIN_ABOVE_PCT', 60),
        // Wind, km/h, above which spraying drifts and the day is wasted.
        'wind_above_kmh' => (int) env('WEATHER_WIND_ABOVE_KMH', 15),
        // Daytime maximum, °C, above which irrigation is worth planning.
        'heat_above_c' => (int) env('WEATHER_HEAT_ABOVE_C', 35),
    ],
];
