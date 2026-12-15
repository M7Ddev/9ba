<?php

namespace Tests\Feature;

use App\Exceptions\AgentException;
use App\Services\Gemini\GeminiClient;
use Tests\TestCase;

/**
 * The one test here that does NOT fake HTTP.
 *
 * Every other test swaps the transport for Http::fake(), which skips Guzzle's
 * real handler — and with it any check Guzzle makes on our request options.
 * That is how a dependency update (Guzzle 7 -> 8, which rejects a raw
 * CURLOPT_IPRESOLVE) broke every recipe while the whole suite stayed green.
 *
 * So this sends a genuine request, to a local port nothing listens on. No
 * network, no Gemini, no quota: a correctly built request reaches the socket,
 * is refused, and becomes our NETWORK error. A request Guzzle rejects never
 * gets that far, and surfaces as an unhandled exception instead.
 */
class GeminiTransportTest extends TestCase
{
    public function test_the_real_transport_accepts_our_request_options(): void
    {
        config([
            'gemini.api_key' => 'test-key-not-real',
            'gemini.base_url' => 'http://127.0.0.1:1',
            'gemini.force_ipv4' => true,
            'gemini.timeout' => 3,
            'gemini.retries' => 1,
        ]);

        try {
            app(GeminiClient::class)->generateContent(['contents' => []]);
            $this->fail('A closed port cannot have answered.');
        } catch (AgentException $e) {
            // Refused or timed out: either way the request was really sent.
            $this->assertContains($e->errorCode, ['NETWORK', 'TIMEOUT']);
        }
    }
}
