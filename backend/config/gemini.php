<?php

/**
 * Gemini configuration.
 *
 * The API key is read from the environment and never leaves the server. Nothing
 * in this file is exposed to the browser — that is the whole point of moving the
 * integration into Laravel.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    | Set GEMINI_API_KEY in backend/.env. Get a key at:
    | https://aistudio.google.com/app/apikey
    */
    'api_key' => env('GEMINI_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Model
    |--------------------------------------------------------------------------
    | Any Gemini model id that supports function calling. Change it in .env
    | rather than here — no code change is needed to switch models.
    |
    | Note: gemini-1.5-flash is retired for API keys created after Sept 2025.
    | Newer keys should use gemini-flash-lite-latest or gemini-2.0-flash.
    */
    'model' => env('GEMINI_MODEL', 'gemini-flash-lite-latest'),

    'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),

    /*
     | The model to switch to when the one above times out, errors or hits its
     | quota (each model has its own). Blank disables it.
     |
     | Measured 2026-12-15, while users were seeing TIMEOUT: the usual model
     | took 5-11s to start answering, returned 503 "high demand", and sometimes
     | never answered; over the same minutes this one answered 12 of 12 calls in
     | 2.2-4.8s. Overload is per model, so retrying the same one mostly fails
     | again. Not a "-latest" alias, which could point at the same model.
     */
    'fallback_model' => env('GEMINI_FALLBACK_MODEL', 'gemini-3.1-flash-lite'),

    /* Seconds to wait for the fallback: a bit longer, as there is nowhere left to go. */
    'fallback_timeout' => (int) env('GEMINI_FALLBACK_TIMEOUT', 12),

    /* An answer this slow also counts as struggling: the next call switches. */
    'slow_seconds' => (float) env('GEMINI_SLOW_SECONDS', 5),

    /* Minutes to keep using the fallback before trying the usual model again. */
    'fallback_minutes' => (int) env('GEMINI_FALLBACK_MINUTES', 5),

    /*
     | Seconds to wait for the usual model before switching to the fallback.
     |
     | generateContent does not stream, so a model composing an answer looks the
     | same as one that will never reply. Healthy answers take 1-5s; past 8s the
     | fallback is the quicker way to a recipe.
     |
     | One recipe's calls must fit inside request_time_limit below, or PHP kills
     | the process and the user gets an opaque error instead of TIMEOUT.
     */
    'timeout' => (int) env('GEMINI_TIMEOUT', 8),

    /*
     | Seconds to wait for a bag-scan call.
     |
     | Only a little longer than the text timeout. Reading an image is not in
     | itself slow — measured healthy scans answer in 1.2-1.5s, the same as a
     | text call — so the extra allowance is purely for uploading the body: the
     | browser downscales to 1600px, which is a few hundred KB on a phone uplink
     | rather than the few hundred bytes a text call sends.
     |
     | Resist raising this far. It was first set to 20s on the assumption that
     | vision is inherently slow, and the measurement said otherwise; all that
     | assumption bought was a 22s wait on every stalled scan.
     */
    'vision_timeout' => (int) env('GEMINI_VISION_TIMEOUT', 12),

    /*
     | Force cURL to connect over IPv4.
     |
     | On networks where IPv6 is advertised but black-holed, cURL picks the
     | AAAA record, connects, and then receives nothing — every request dies at
     | the timeout with "0 bytes received". Forcing IPv4 avoids that, and is
     | harmless where IPv6 works. Set GEMINI_FORCE_IPV4=false to disable.
     */
    'force_ipv4' => filter_var(env('GEMINI_FORCE_IPV4', true), FILTER_VALIDATE_BOOL),

    /*
     | Attempts per call, taking turns between the two models. Both can be
     | overloaded at once: measured live, two recipes in three needed a third
     | attempt. A 503 comes back at once, so most attempts cost little; the
     | budget (seconds, after which no new attempt starts) bounds the rest.
     */
    'retries' => (int) env('GEMINI_ATTEMPTS', 6),
    'call_budget' => (int) env('GEMINI_CALL_BUDGET', 32),

    /*
    |--------------------------------------------------------------------------
    | Agent behaviour
    |--------------------------------------------------------------------------
    | max_tool_rounds is a safety valve: the model can call tools at most this
    | many times before we stop the loop and fail cleanly. There are four tools,
    | so a recipe can legitimately need several rounds.
    */
    'max_tool_rounds' => (int) env('GEMINI_MAX_TOOL_ROUNDS', 6),

    'temperature' => (float) env('GEMINI_TEMPERATURE', 0.4),

    /*
     | Wall-clock budget, in seconds, for one whole agent request.
     |
     | A single recipe involves several sequential Gemini calls (get_bean_profile,
     | then calculate_brew_ratio, then the recipe itself), so the total easily
     | exceeds PHP's default max_execution_time of 30s. Without raising the limit
     | PHP kills the process mid-request and the clean error handling never runs —
     | you get an opaque FatalError instead of a TIMEOUT response.
     |
     | Set to 0 to disable the limit entirely.
     */
    'request_time_limit' => (int) env('GEMINI_REQUEST_TIME_LIMIT', 150),

];
