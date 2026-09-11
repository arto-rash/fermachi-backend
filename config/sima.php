<?php

// SIMA (Sadələşdirilmiş İmza) identity verification, required to bid.
// `stub` issues and accepts its own challenges so the flow can be built and
// demonstrated; switch the driver once the provider agreement is in place.
return [
    'driver' => env('SIMA_DRIVER', 'stub'),

    'base_url' => env('SIMA_BASE_URL'),
    'client_id' => env('SIMA_CLIENT_ID'),
    'client_secret' => env('SIMA_CLIENT_SECRET'),
    'timeout' => (int) env('SIMA_TIMEOUT', 15),
];
