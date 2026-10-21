<?php

return [
    /*
    | FermachiAI uses any OpenAI-compatible chat-completions endpoint. By default
    | it targets OpenRouter (reuse your existing OPENROUTER_API_KEY), but you can
    | point it at OpenAI, a local model, or anything compatible via AI_BASE_URL.
    */
    'base_url' => env('AI_BASE_URL', 'https://openrouter.ai/api/v1'),
    'api_key' => env('AI_API_KEY', env('OPENROUTER_API_KEY')),
    'model' => env('AI_MODEL', 'google/gemini-2.5-flash'),

    'max_tokens' => (int) env('AI_MAX_TOKENS', 1500),
    'temperature' => (float) env('AI_TEMPERATURE', 0.4),
    'history_limit' => (int) env('AI_HISTORY_LIMIT', 20),

    // FermachiAI is free; this many messages per member per day only guards
    // the model bill against abuse (429 past it, never an upgrade offer).
    'daily_cap' => (int) env('AI_DAILY_CAP', 100),

    // Optional OpenRouter ranking headers.
    'referer' => env('AI_REFERER', env('APP_URL')),
    'title' => env('AI_TITLE', 'Fermachi'),
];
