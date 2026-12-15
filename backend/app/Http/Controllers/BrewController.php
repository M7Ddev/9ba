<?php

namespace App\Http\Controllers;

use App\Models\Brew;
use App\Services\Coffee\RecipeGrinderAdapter;
use App\Support\DisplayText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Saved and shared recipes.
 *
 * A brew belongs to the browser that generated it (its client_id) and is
 * private by default. The owner can reopen it at any time, and can choose to
 * share it, which mints a random token. The token is the only thing a public
 * URL ever contains: the numeric id never leaves the owner's own requests, so a
 * shared link cannot be walked to find anyone else's recipes.
 */
class BrewController extends Controller
{
    public function __construct(private readonly RecipeGrinderAdapter $adapter) {}

    /**
     * GET /api/brews/{brew}?client_id=...
     *
     * One of the user's own brews in full, so it can be reopened.
     */
    public function show(Request $request, int $brew): JsonResponse
    {
        $record = $this->owned($request, $brew);

        if ($record === null) {
            return $this->unknown();
        }

        return response()->json(['brew' => [
            'id' => $record->id,
            'name' => $record->recipe_name,
            'recipe' => $record->recipe,
            'setup' => $this->setupOf($record),
            'language' => $record->language,
            'feedback' => $record->feedback,
            // The owner's own secret, so the share link can be shown again.
            'share_token' => $record->share_token,
            'brewed_at' => $record->created_at?->toIso8601String(),
        ]]);
    }

    /**
     * POST /api/brews/{brew}/share  { client_id, name }
     *
     * Names the recipe and makes it viewable by link. Calling it again renames
     * the recipe and keeps the same link, so a link already sent to a friend
     * never stops working because the owner changed the name.
     */
    public function share(Request $request, int $brew): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string', 'alpha_dash', 'max:64'],
            'name' => ['required', 'string', 'max:60', 'regex:'.DisplayText::PATTERN],
        ]);

        $record = $this->owned($request, $brew);

        if ($record === null) {
            return $this->unknown();
        }

        $record->recipe_name = DisplayText::tidy($validated['name']);
        $record->share_token ??= $this->newToken();
        $record->save();

        return response()->json([
            'name' => $record->recipe_name,
            'share_token' => $record->share_token,
        ]);
    }

    /**
     * DELETE /api/brews/{brew}/share  { client_id }
     *
     * Stops sharing: the link stops working at once. Sharing again later mints
     * a new token, so a link that was withdrawn never comes back to life.
     * Copies friends already saved are theirs and stay.
     */
    public function unshare(Request $request, int $brew): JsonResponse
    {
        $record = $this->owned($request, $brew);

        if ($record === null) {
            return $this->unknown();
        }

        $record->update(['share_token' => null]);

        return response()->json(['ok' => true]);
    }

    /**
     * PATCH /api/brews/{brew}  { client_id, name?, favourite? }
     *
     * Renames a brew or pins it. Naming does not share it.
     */
    public function update(Request $request, int $brew): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60', 'regex:'.DisplayText::PATTERN],
            'favourite' => ['sometimes', 'required', 'boolean'],
        ]);

        $record = $this->owned($request, $brew);

        if ($record === null) {
            return $this->unknown();
        }

        if (isset($validated['name'])) {
            $record->recipe_name = DisplayText::tidy($validated['name']);
        }

        if (isset($validated['favourite'])) {
            $record->is_favourite = $request->boolean('favourite');
        }

        $record->save();

        return response()->json([
            'name' => $record->recipe_name,
            'favourite' => $record->is_favourite,
        ]);
    }

    /**
     * DELETE /api/brews/{brew}  { client_id }
     *
     * Removes the brew for good, along with its share link and its rating —
     * so it also stops counting towards get_brew_history.
     */
    public function destroy(Request $request, int $brew): JsonResponse
    {
        $record = $this->owned($request, $brew);

        if ($record === null) {
            return $this->unknown();
        }

        $record->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * GET /api/shared/{token}
     *
     * A shared recipe, for anyone holding the link. Deliberately returns less
     * than show(): no id, no owner, no tasting feedback — only what a friend
     * needs to brew it.
     */
    public function shared(string $token): JsonResponse
    {
        $record = Brew::query()->where('share_token', $token)->first();

        if ($record === null) {
            return response()->json(['error' => 'NOT_FOUND', 'message' => 'Unknown recipe.'], 404);
        }

        $setup = $this->setupOf($record);

        return response()->json(['shared' => [
            'name' => $record->recipe_name,
            'recipe' => $record->recipe,
            'language' => $record->language,
            // The beans and kit, so the friend knows what the recipe was made
            // for — not the overrides, which only meant something to the owner.
            'setup' => array_intersect_key($setup, array_flip([
                'method', 'roast', 'origin', 'process', 'grinder', 'serve', 'taste',
            ])),
            'brewed_at' => $record->created_at?->toIso8601String(),
        ]]);
    }

    /**
     * POST /api/shared/{token}/save  { client_id, grinder? }
     *
     * Copies a shared recipe into the caller's own log, re-expressed for their
     * grinder, so a friend who opened the link can reopen, rate and adjust it
     * like any recipe of their own. The copy is private: it gets no share
     * token, and nothing in it points back to the owner except the name they
     * gave the recipe.
     *
     * Saving the same link again updates the same copy (say, after choosing a
     * different grinder) rather than adding another row.
     */
    public function save(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string', 'alpha_dash', 'max:64'],
            'grinder' => ['nullable', 'string', Rule::in(array_keys(config('coffee.grinders')))],
        ]);

        $source = Brew::query()->where('share_token', $token)->first();

        if ($source === null) {
            return response()->json(['error' => 'NOT_FOUND', 'message' => 'Unknown recipe.'], 404);
        }

        // The owner already has it: hand back their own brew, not a copy.
        if (hash_equals($source->client_id, $validated['client_id'])) {
            return response()->json(['brew_id' => $source->id, 'recipe' => $source->recipe]);
        }

        $setup = $this->setupOf($source);
        $grinder = $validated['grinder'] ?? $setup['grinder'];
        $recipe = $this->adapter->adapt($source->recipe, $setup, $grinder);
        $setup['grinder'] = $grinder;

        $copy = Brew::query()
            ->where('client_id', $validated['client_id'])
            ->where('saved_from', $token)
            ->first() ?? new Brew([
                'client_id' => $validated['client_id'],
                'saved_from' => $token,
            ]);

        // A rating the friend already gave their copy is kept: it describes
        // how it tasted to them, and the grinder change does not undo that.
        $copy->fill([
            'method' => $setup['method'],
            'roast' => $setup['roast'],
            'origin' => $setup['origin'],
            'process' => $setup['process'],
            'grinder' => $grinder,
            'amount_ml' => (int) round($recipe['water_ml'] ?? $setup['amount_ml'] ?? 0),
            'taste' => $setup['taste'],
            'recipe' => $recipe,
            'setup' => $setup,
            'language' => $source->language,
            'recipe_name' => $source->recipe_name,
        ])->save();

        return response()->json(['brew_id' => $copy->id, 'recipe' => $recipe]);
    }

    /**
     * The brew, if it exists and belongs to the caller; null otherwise.
     *
     * Looked up by hand rather than by route-model binding, and "missing" and
     * "not yours" are answered identically, so the API never confirms that
     * another client's brew id exists.
     */
    private function owned(Request $request, int $id): ?Brew
    {
        $clientId = $request->input('client_id');

        if (! is_string($clientId) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $clientId) !== 1) {
            return null;
        }

        $record = Brew::find($id);

        return $record !== null && hash_equals($record->client_id, $clientId) ? $record : null;
    }

    /**
     * The submitted setup. Brews logged before it was stored get one rebuilt
     * from the older columns: incomplete, but enough to reopen.
     *
     * @return array<string, mixed>
     */
    private function setupOf(Brew $record): array
    {
        return $record->setup ?? [
            'method' => $record->method,
            'roast' => $record->roast,
            'origin' => $record->origin,
            'process' => $record->process,
            'grinder' => $record->grinder ?? 'Other',
            'amount_ml' => $record->amount_ml,
            'taste' => $record->taste,
            'serve' => 'Hot',
            'flavor_notes' => '',
            'coffee_grams' => null,
            'ice_grams' => null,
        ];
    }

    /**
     * 24 random alphanumerics: about 143 bits, from a CSPRNG. Unguessable, and
     * collision is not a practical concern — the unique index is the backstop.
     */
    private function newToken(): string
    {
        do {
            $token = Str::random(24);
        } while (Brew::query()->where('share_token', $token)->exists());

        return $token;
    }

    private function unknown(): JsonResponse
    {
        return response()->json(['error' => 'NOT_FOUND', 'message' => 'Unknown brew.'], 404);
    }
}
