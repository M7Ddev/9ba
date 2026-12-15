<?php

namespace Tests\Feature;

use App\Exceptions\AgentException;
use App\Services\Gemini\GeminiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GeminiFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        config([
            'gemini.api_key' => 'test-key-not-real',
            'gemini.model' => 'usual',
            'gemini.fallback_model' => 'spare',
            'gemini.retries' => 3,
        ]);
    }

    /** @param  array<string, mixed>  $models */
    private function models(array $models): void
    {
        Http::fake(collect($models)->mapWithKeys(fn ($answer, $name) => ["*/models/{$name}:*" => $answer])->all());
    }

    private function ask(): array
    {
        return app(GeminiClient::class)->generateContent(['contents' => []]);
    }

    /** @return list<string> */
    private function asked(): array
    {
        return Http::recorded()->map(fn ($pair) => str($pair[0]->url())->between('/models/', ':')->toString())->all();
    }

    /** @return array<string, array{callable}> */
    public static function overloads(): array
    {
        return [
            'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
            '503' => [fn () => Http::response(['error' => ['message' => 'high demand']], 503)],
            'quota' => [fn () => Http::response(['error' => ['message' => 'quota']], 429)],
        ];
    }

    #[DataProvider('overloads')]
    public function test_the_spare_model_answers_when_the_usual_one_cannot(callable $failure): void
    {
        $healthy = false;
        $usual = function () use (&$healthy, $failure) {
            return $healthy ? Http::response(['from' => 'usual']) : $failure();
        };
        $this->models(['usual' => $usual, 'spare' => Http::response(['from' => 'spare'])]);

        $this->assertSame(['from' => 'spare'], $this->ask());

        // The recipe's next calls, and other people's, go straight to it.
        $this->ask();
        $this->assertSame(['spare', 'spare'], array_slice($this->asked(), -2));
        $this->assertLessThanOrEqual(1, count(array_keys($this->asked(), 'usual')));

        $this->travel(6)->minutes();
        $healthy = true;
        $this->assertSame(['from' => 'usual'], $this->ask());
    }

    public function test_a_healthy_model_is_used_alone(): void
    {
        $this->models(['usual' => Http::response(['from' => 'usual']), 'spare' => Http::response([])]);

        $this->assertSame(['from' => 'usual'], $this->ask());
        $this->assertSame(['usual'], $this->asked());
    }

    public function test_a_slow_answer_is_used_but_the_next_call_switches(): void
    {
        config(['gemini.slow_seconds' => 0]);
        $this->models(['usual' => Http::response(['from' => 'usual']), 'spare' => Http::response(['from' => 'spare'])]);

        $this->assertSame(['from' => 'usual'], $this->ask());
        $this->assertSame(['from' => 'spare'], $this->ask());
    }

    public function test_a_request_that_can_never_work_is_not_retried(): void
    {
        $this->models(['usual' => Http::response([], 404), 'spare' => Http::response([])]);

        try {
            $this->ask();
            $this->fail('A missing model cannot answer.');
        } catch (AgentException $e) {
            $this->assertSame('MODEL_NOT_FOUND', $e->errorCode);
        }
        $this->assertSame(['usual'], $this->asked());
    }

    public function test_when_both_fail_the_first_problem_is_reported(): void
    {
        $this->models(['usual' => Http::response([], 503), 'spare' => Http::response([], 404)]);

        try {
            $this->ask();
            $this->fail('Both models failed.');
        } catch (AgentException $e) {
            $this->assertSame('SERVER', $e->errorCode);
        }
        $this->assertSame(['usual', 'spare', 'usual'], $this->asked());
    }

    public function test_it_takes_turns_while_both_are_overloaded(): void
    {
        config(['gemini.retries' => 6]);
        $this->models([
            'usual' => Http::sequence()->pushStatus(503)->pushStatus(503)->push(['from' => 'usual']),
            'spare' => Http::sequence()->pushStatus(503)->pushStatus(503),
        ]);

        $this->assertSame(['from' => 'usual'], $this->ask());
        $this->assertSame(['usual', 'spare', 'usual', 'spare', 'usual'], $this->asked());
    }

    public function test_used_up_quotas_are_not_hammered(): void
    {
        $this->models(['usual' => Http::response([], 429), 'spare' => Http::response([], 429)]);

        try {
            $this->ask();
            $this->fail('No quota left.');
        } catch (AgentException $e) {
            $this->assertSame('RATE_LIMIT', $e->errorCode);
        }
        $this->assertSame(['usual', 'spare'], $this->asked());
    }

    public function test_no_attempt_starts_once_the_time_is_up(): void
    {
        config(['gemini.call_budget' => 0]);
        $this->models(['usual' => Http::response([], 503), 'spare' => Http::response([])]);

        $this->expectException(AgentException::class);
        $this->ask();
    }

    public function test_without_a_spare_the_usual_model_is_retried(): void
    {
        config(['gemini.fallback_model' => '']);
        $this->models(['usual' => Http::sequence()->pushStatus(503)->pushStatus(503)->push(['ok' => true])]);

        $this->assertSame(['ok' => true], $this->ask());
    }
}
