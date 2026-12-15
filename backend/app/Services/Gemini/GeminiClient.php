<?php

namespace App\Services\Gemini;

use App\Exceptions\AgentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Transport layer: one answer from Gemini's generateContent endpoint, from a
 * second model when the usual one is overloaded.
 *
 * This class knows nothing about coffee. Its only jobs are to send a request
 * with the API key attached and to turn every possible failure into an
 * AgentException carrying a short, stable code.
 *
 * Kept separate from GeminiAgent so the agent's reasoning loop can be read (and
 * presented) without HTTP noise in the way.
 */
class GeminiClient
{
    private const STRUGGLING = 'gemini.primary_struggling';

    /**
     * Get one generateContent answer, retrying only what can succeed later.
     *
     * @param  array<string, mixed>  $payload  The full request body.
     * @param  int|null  $timeout  Seconds to wait; defaults to gemini.timeout.
     *                             Image calls pass a longer one — see
     *                             gemini.vision_timeout.
     * @return array<string, mixed> The decoded response body.
     *
     * @throws AgentException
     */
    public function generateContent(array $payload, ?int $timeout = null): array
    {
        $apiKey = config('gemini.api_key');

        // Fail fast and clearly rather than sending an empty key to Google.
        if (blank($apiKey)) {
            throw new AgentException('MISSING_KEY', 'GEMINI_API_KEY is not set in backend/.env', 500);
        }

        $primary = (string) config('gemini.model');
        $fallback = (string) config('gemini.fallback_model');
        $hasFallback = $fallback !== '' && $fallback !== $primary;

        $model = $hasFallback && $this->primaryIsStruggling() ? $fallback : $primary;
        $attempts = max(1, (int) config('gemini.retries'));
        $firstError = null;
        // Models that can still succeed if asked again.
        $usable = $hasFallback ? [$primary, $fallback] : [$primary];
        $giveUpAt = microtime(true) + (int) config('gemini.call_budget');

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $seconds = $timeout ?? (int) config('gemini.timeout');
            if ($model === $fallback) {
                // Used when the usual model is already slow, so wait a bit longer.
                $seconds = max($seconds, (int) config('gemini.fallback_timeout'));
            }

            $startedAt = microtime(true);

            try {
                $answer = $this->attempt($model, $payload, $seconds);

                // It answered, but a recipe is three of these in a row.
                if ($hasFallback && $model === $primary
                    && microtime(true) - $startedAt >= config('gemini.slow_seconds')) {
                    $this->rememberStruggle();
                }

                return $answer;
            } catch (AgentException $e) {
                // What went wrong first is the real problem; a later failure may
                // only be about the fallback.
                $firstError ??= $e;

                // Without this line a failed recipe leaves no trace at all.
                Log::warning('Gemini attempt failed', [
                    'model' => $model,
                    'attempt' => $attempt,
                    'error' => $e->errorCode,
                    'ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]);

                if ($model === $primary && in_array($e->errorCode, ['TIMEOUT', 'NETWORK', 'SERVER', 'RATE_LIMIT'], true)) {
                    $this->rememberStruggle();
                }

                if (! in_array($e->errorCode, ['TIMEOUT', 'NETWORK', 'SERVER'], true)) {
                    // A bad request fails on any model; a quota or a retired
                    // model only rules out this one.
                    $usable = $model === $primary && $e->errorCode !== 'RATE_LIMIT'
                        ? []
                        : array_values(array_diff($usable, [$model]));
                }

                if ($usable === [] || microtime(true) >= $giveUpAt) {
                    break;
                }

                // Overload comes and goes on each model separately, so take turns.
                $other = array_values(array_diff($usable, [$model]));
                $next = $other[0] ?? $usable[0];

                // Both have failed, or there is only one: give it a moment.
                if ($e->errorCode !== 'TIMEOUT' && $attempt < $attempts && ($attempt > 1 || $next === $model)) {
                    Sleep::for(400 * $attempt)->milliseconds();
                }

                $model = $next;
            }
        }

        throw $firstError;
    }

    /**
     * One request to one model.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    private function attempt(string $model, array $payload, int $seconds): array
    {
        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders([
                // Header auth keeps the key out of the URL, so it never lands
                // in access logs or proxy history.
                'x-goog-api-key' => config('gemini.api_key'),
                'Content-Type' => 'application/json',
            ])
                ->withOptions($this->transportOptions())
                ->timeout($seconds)
                ->post(rtrim(config('gemini.base_url'), '/')."/models/{$model}:generateContent", $payload);
        } catch (ConnectionException $e) {
            // Covers DNS failure, refused connection and read timeout.
            $timedOut = str_contains(strtolower($e->getMessage()), 'timed out');

            throw new AgentException(
                $timedOut ? 'TIMEOUT' : 'NETWORK',
                'Could not reach Gemini: '.$e->getMessage(),
                504,
                $e,
            );
        }

        if ($response->failed()) {
            throw $this->mapHttpError($response->status(), (string) $response->body());
        }

        // One recipe chains several calls, so when the app feels slow the useful
        // question is "how many calls, and how long was each".
        Log::debug('Gemini round trip', [
            'model' => $model,
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        $decoded = $response->json();

        if (! is_array($decoded)) {
            throw new AgentException('BAD_JSON', 'Gemini returned a non-JSON body.', 502);
        }

        return $decoded;
    }

    /**
     * Whether the usual model failed a moment ago, for anyone. Overload lasts
     * minutes, and a recipe needs three calls: finding out again on each would
     * cost the user the full timeout every time.
     *
     * The cache is an optimisation, so a broken one must not break recipes.
     */
    private function primaryIsStruggling(): bool
    {
        return rescue(fn () => Cache::has(self::STRUGGLING), false, false);
    }

    private function rememberStruggle(): void
    {
        rescue(fn () => Cache::put(self::STRUGGLING, true, (int) config('gemini.fallback_minutes') * 60), null, false);
    }

    /**
     * Guzzle transport options.
     *
     * Forcing IPv4 matters on networks that advertise IPv6 but black-hole it:
     * cURL picks the AAAA record, the connection opens, and then nothing ever
     * arrives — every call dies at the timeout with "0 bytes received".
     *
     * Only IPv4 forcing lives here. CURLOPT_LOW_SPEED_LIMIT looks like the right
     * tool for Gemini's stalls — abort a dead transfer without punishing a slow
     * one — but it is measured against cURL's rolling transfer rate, which the
     * bytes we just uploaded inflate. Measured against a socket that accepts and
     * never answers: a window set to 3s aborted at 3.1s with an empty body and at
     * 9.1s once the body was a bag photo. A limit that silently triples is worse
     * than no limit, so the plain timeouts do this job instead.
     *
     * @return array<string, mixed>
     */
    private function transportOptions(): array
    {
        if (! config('gemini.force_ipv4')) {
            return [];
        }

        // Guzzle's own option, not a raw CURLOPT_IPRESOLVE: Guzzle 8 refuses
        // cURL options it manages itself and throws before the request is
        // sent — which took down every recipe after a dependency update while
        // the faked-HTTP tests stayed green. It also works on any handler.
        return ['force_ip_resolve' => 'v4'];
    }

    /**
     * Map an HTTP status onto one of our error codes.
     *
     * Classification is driven by the status code, not by searching the message
     * text — substring matching on error text is unreliable (searching for
     * "rate" matches the "rate" inside "generateContent", which would make every
     * 404 look like a rate limit).
     */
    private function mapHttpError(int $status, string $body): AgentException
    {
        // The full body goes to the Laravel log, never to the browser.
        Log::warning('Gemini API error', ['status' => $status, 'body' => mb_substr($body, 0, 2000)]);

        [$code, $httpStatus] = match (true) {
            $status === 400 => [
                // A 400 is usually a malformed request, but an invalid key also
                // lands here with an explicit "API key not valid" message.
                preg_match('/api[ _-]?key not valid|api_key_invalid/i', $body) === 1
                    ? 'INVALID_KEY'
                    : 'UNKNOWN',
                preg_match('/api[ _-]?key not valid|api_key_invalid/i', $body) === 1 ? 401 : 502,
            ],
            $status === 401, $status === 403 => ['INVALID_KEY', 401],
            $status === 404 => ['MODEL_NOT_FOUND', 502],
            $status === 429 => ['RATE_LIMIT', 429],
            $status >= 500 => ['SERVER', 502],
            default => ['UNKNOWN', 502],
        };

        return new AgentException($code, "Gemini returned HTTP {$status}", $httpStatus);
    }
}
