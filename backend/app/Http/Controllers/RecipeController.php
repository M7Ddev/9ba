<?php

namespace App\Http\Controllers;

use App\Exceptions\AgentException;
use App\Http\Requests\AdjustRecipeRequest;
use App\Http\Requests\GenerateRecipeRequest;
use App\Http\Requests\TranslateRecipeRequest;
use App\Models\Brew;
use App\Services\Gemini\GeminiAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The two recipe endpoints.
 *
 * Both answer in exactly one of two shapes, so the frontend has a single thing
 * to handle:
 *   success -> { "recipe": { ... } }
 *   failure -> { "error": "MODEL_NOT_FOUND", "message": "..." }
 *
 * `message` is a short developer-facing hint. The user-facing sentence is chosen
 * by the frontend from `error`, which is why nothing here is translated.
 */
class RecipeController extends Controller
{
    public function __construct(private readonly GeminiAgent $agent) {}

    /** POST /api/recipes/generate */
    public function generate(GenerateRecipeRequest $request): JsonResponse
    {
        $setup = $request->setup();

        $language = $request->string('language')->toString();
        $this->reportProgressTo($request->input('progress_id'));

        return $this->respond(
            fn () => $this->agent->generate($setup, $language),
            $setup,
            $language,
        );
    }

    /** POST /api/recipes/adjust */
    public function adjust(AdjustRecipeRequest $request): JsonResponse
    {
        $setup = $request->setup();
        $language = $request->string('language')->toString();
        $this->reportProgressTo($request->input('progress_id'));

        return $this->respond(
            fn () => $this->agent->adjust(
                $setup,
                $request->recipe(),
                $request->string('feedback')->toString(),
                $language,
            ),
            $setup,
            $language,
        );
    }

    /** Whether this request gave the agent a progress listener. */
    private bool $reporting = false;

    /** How long a progress record outlives its last step. */
    private const PROGRESS_SECONDS = 120;

    private static function progressKey(string $id): string
    {
        return "recipe-progress:{$id}";
    }

    /**
     * Keep a record of the agent's steps under $id while this request runs, for
     * GET /api/progress/{id}. The id is random and chosen by the browser, so it
     * is as private as the request itself; the record holds only stage names
     * and the few numbers the animation shows.
     */
    private function reportProgressTo(?string $id): void
    {
        if ($id === null || $id === '') {
            return;
        }

        $steps = [];
        $data = [];
        $this->reporting = true;

        $this->agent->onProgress(function (string $stage, array $found) use ($id, &$steps, &$data) {
            $steps[] = $stage;
            $data = array_merge($data, $found);

            Cache::put(self::progressKey($id), ['steps' => $steps, 'data' => $data], self::PROGRESS_SECONDS);
        });
    }

    /**
     * GET /api/progress/{id}
     *
     * The steps the agent has taken so far for a recipe request in flight.
     * Unknown ids answer with no steps rather than a 404: the first poll often
     * arrives before the request has reported anything.
     */
    public function progress(string $id): JsonResponse
    {
        $record = Cache::get(self::progressKey($id));

        return response()->json([
            'steps' => $record['steps'] ?? [],
            'data' => (object) ($record['data'] ?? []),
        ]);
    }

    /**
     * POST /api/brews/{brew}/feedback
     *
     * Records how the cup actually tasted. This is what `get_brew_history` later
     * aggregates, so the agent can pre-correct for the user's tendencies.
     */
    public function feedback(Request $request, int $brew): JsonResponse
    {
        $validated = $request->validate([
            'feedback' => ['required', 'string', Rule::in(['sour', 'bitter', 'weak', 'strong', 'perfect'])],
            'client_id' => ['required', 'string', 'alpha_dash', 'max:64'],
        ]);

        // Looked up by hand rather than through route-model binding. Binding is
        // resolved before route middleware, so a bound model would 404 on a
        // missing id *before* the access-code gate ran — telling an
        // unauthenticated caller which brew ids exist.
        $record = Brew::find($brew);

        // One response for "no such brew" and "not yours", so the API never
        // confirms the existence of another client's brew either.
        if ($record === null || ! hash_equals($record->client_id, $validated['client_id'])) {
            return response()->json(['error' => 'VALIDATION', 'message' => 'Unknown brew.'], 404);
        }

        $record->update(['feedback' => $validated['feedback']]);

        return response()->json(['ok' => true]);
    }

    /**
     * GET /api/brews
     *
     * The user's recent brew log, for the history panel.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string', 'alpha_dash', 'max:64'],
        ]);

        $brews = Brew::query()
            ->where('client_id', $validated['client_id'])
            // Favourites first, so the limit below can never push one out.
            ->orderByDesc('is_favourite')
            ->latest('id')
            // Every recipe stays reopenable, so the log is the user's recipe
            // book rather than a short recent list.
            ->limit(50)
            ->get()
            ->map(fn (Brew $brew) => [
                'id' => $brew->id,
                'name' => $brew->recipe_name,
                'shared' => $brew->share_token !== null,
                'favourite' => $brew->is_favourite,
                'method' => $brew->method,
                'origin' => $brew->origin,
                'process' => $brew->process,
                'roast' => $brew->roast,
                'coffee_grams' => $brew->recipe['coffee_grams'] ?? null,
                'water_ml' => $brew->amount_ml,
                'feedback' => $brew->feedback,
                'brewed_at' => $brew->created_at?->toIso8601String(),
                // Whole, so the app can keep a copy that opens without internet.
                'details' => $brew->details(),
            ]);

        return response()->json(['brews' => $brews]);
    }

    /**
     * Write a successful recipe to the brew log.
     *
     * Logging must never break a recipe the user is waiting for, so a failure
     * here is recorded and swallowed rather than surfaced.
     *
     * @param  array<string, mixed>  $setup
     * @param  array<string, mixed>  $recipe
     */
    private function logBrew(array $setup, array $recipe, ?string $language): ?int
    {
        if (blank($setup['client_id'] ?? null)) {
            return null;
        }

        try {
            return Brew::create([
                'client_id' => $setup['client_id'],
                'method' => $setup['method'],
                'roast' => $setup['roast'],
                'origin' => $setup['origin'],
                'process' => $setup['process'],
                'grinder' => $setup['grinder'] ?? null,
                // The RESOLVED volume, not the raw input. The user may have left
                // the amount blank and had it derived, in which case
                // $setup['amount_ml'] is null — and this column is NOT NULL.
                // That silently failed the insert, which cost the brew its id,
                // which stopped feedback being recordable at all.
                'amount_ml' => (int) round($recipe['water_ml'] ?? $setup['amount_ml'] ?? 0),
                'taste' => $setup['taste'],
                'recipe' => $recipe,
                // Kept whole so reopening the brew puts the form back exactly.
                // client_id is already its own column and has no place in it.
                'setup' => Arr::except($setup, ['client_id']),
                'language' => $language,
            ])->id;
        } catch (Throwable $e) {
            Log::warning('Could not write to the brew log', ['message' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * POST /api/recipes/translate
     *
     * Rewrites an existing recipe in the other language, keeping every brewing
     * number identical. Used when the user switches language with a recipe on
     * screen: the prose is model output and cannot be retranslated client-side.
     */
    public function translate(TranslateRecipeRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->agent->translate(
            $request->recipe(),
            $request->string('language')->toString(),
        ));
    }

    /**
     * Run an agent call and convert any failure into the standard error shape.
     *
     * When $setup is given the successful recipe is also written to the brew log,
     * and its id is returned so the browser can attach feedback to it later.
     *
     * @param  callable(): array<string, mixed>  $work
     * @param  array<string, mixed>|null  $setup
     */
    private function respond(callable $work, ?array $setup = null, ?string $language = null): JsonResponse
    {
        // One agent request chains several Gemini calls, which on Windows counts
        // against PHP's wall-clock max_execution_time (30s by default). Without
        // this the process is killed mid-flight and none of the error handling
        // below ever runs.
        set_time_limit(config('gemini.request_time_limit'));

        try {
            $recipe = $work();

            return response()->json(array_filter([
                'recipe' => $recipe,
                'brew_id' => $setup === null ? null : $this->logBrew($setup, $recipe, $language),
            ], fn ($value) => $value !== null));
        } catch (AgentException $e) {
            // Expected, classified failures — the code is safe to show.
            return response()->json([
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
            ], $e->httpStatus);
        } catch (Throwable $e) {
            // Anything unexpected: log the detail, tell the client nothing.
            Log::error('Unhandled recipe failure', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'UNKNOWN',
                'message' => 'An unexpected error occurred.',
            ], 500);
        } finally {
            // The agent may outlive this request (a long-running worker, or a
            // test), and the next request must not report into this one's record.
            if ($this->reporting) {
                $this->agent->onProgress(null);
                $this->reporting = false;
            }
        }
    }
}
