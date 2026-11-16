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

    // Questions per member per day: a guard on the model bill (429 past it).
    'daily_cap' => (int) env('AI_DAILY_CAP', 50),

    // Köməkçi: the assistant can look up the user's jobs and prepare orders
    // and cancellations (AgentTools). Off = the plain farming chat.
    'agent_enabled' => (bool) env('AI_AGENT_ENABLED', true),
    // Model rounds per reply (each tool call costs one).
    'agent_max_rounds' => (int) env('AI_AGENT_MAX_ROUNDS', 4),

    // Voice notes: an audio-capable model turns speech into text.
    'transcribe_model' => env('AI_TRANSCRIBE_MODEL', 'google/gemini-2.5-flash-lite'),
    'transcribe_daily_cap' => (int) env('AI_TRANSCRIBE_DAILY_CAP', 60),

    // Optional OpenRouter ranking headers.
    'referer' => env('AI_REFERER', env('APP_URL')),
    'title' => env('AI_TITLE', 'Fermachi'),

    // Köməkçi Pro (FLOWS.md "Köməkçi"): a free trial once per member, then a
    // monthly card subscription. The first month is discounted.
    'trial_days' => (int) env('AI_TRIAL_DAYS', 7),
    'pro_price' => (float) env('AI_PRO_PRICE', 5),
    'pro_first_price' => (float) env('AI_PRO_FIRST_PRICE', 2.5),
    'pro_period_days' => (int) env('AI_PRO_PERIOD_DAYS', 30),
    // Failed renewals are retried daily for this many days, then Pro ends.
    'pro_grace_days' => (int) env('AI_PRO_GRACE_DAYS', 3),
];
