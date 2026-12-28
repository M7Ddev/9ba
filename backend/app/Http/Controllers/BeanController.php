<?php

namespace App\Http\Controllers;

use App\Models\Bean;
use App\Support\DisplayText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The bean shelf: bags the user has scanned or typed in once, so the next
 * recipe starts from a tap instead of another photo.
 *
 * No Gemini call anywhere here. Ownership works like the brew log: rows belong
 * to a client_id, and "missing" and "not yours" are answered identically.
 */
class BeanController extends Controller
{
    /** Far more bags than anyone has open; it only stops runaway growth. */
    private const SHELF_LIMIT = 30;

    /** GET /api/beans?client_id=... */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['client_id' => $this->clientIdRule()]);

        $beans = Bean::query()
            ->where('client_id', $validated['client_id'])
            ->latest('id')
            ->get()
            ->map(fn (Bean $bean) => $this->present($bean));

        return response()->json(['beans' => $beans]);
    }

    /** POST /api/beans */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => $this->clientIdRule(),
            ...$this->labelRules(),
            'origin' => ['required', 'string', Rule::in(array_keys(config('coffee.origins')))],
            'process' => ['required', 'string', Rule::in(array_keys(config('coffee.processes')))],
            'roast' => ['required', 'string', Rule::in(config('coffee.roasts'))],
            'flavor_notes' => ['nullable', 'string', 'max:200'],
        ]);

        if (Bean::query()->where('client_id', $validated['client_id'])->count() >= self::SHELF_LIMIT) {
            return response()->json([
                'error' => 'SHELF_FULL',
                'message' => 'Remove a bag before adding another.',
            ], 409);
        }

        $bean = Bean::create([
            ...$validated,
            'label' => DisplayText::tidy($validated['label']),
            'roaster' => DisplayText::tidy($validated['roaster'] ?? ''),
            'flavor_notes' => DisplayText::tidy($validated['flavor_notes'] ?? ''),
        ]);

        return response()->json(['bean' => $this->present($bean)], 201);
    }

    /** PATCH /api/beans/{bean} — its label, roastery and roast date. */
    public function update(Request $request, int $bean): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => $this->clientIdRule(),
            ...$this->labelRules(),
        ]);

        $record = $this->owned($bean, $validated['client_id']);

        if ($record === null) {
            return $this->unknown();
        }

        $record->update([
            'label' => DisplayText::tidy($validated['label']),
            'roasted_on' => $validated['roasted_on'] ?? null,
            // Installed copies of the app from before this field do not send it;
            // that must not erase it.
            ...array_key_exists('roaster', $validated)
                ? ['roaster' => DisplayText::tidy($validated['roaster'] ?? '')]
                : [],
        ]);

        return response()->json(['bean' => $this->present($record)]);
    }

    /** DELETE /api/beans/{bean} */
    public function destroy(Request $request, int $bean): JsonResponse
    {
        $validated = $request->validate(['client_id' => $this->clientIdRule()]);

        $record = $this->owned($bean, $validated['client_id']);

        if ($record === null) {
            return $this->unknown();
        }

        $record->delete();

        return response()->json(['ok' => true]);
    }

    /** @return list<string> */
    private function clientIdRule(): array
    {
        return ['required', 'string', 'alpha_dash', 'max:64'];
    }

    /** @return array<string, list<string>> */
    private function labelRules(): array
    {
        return [
            'label' => ['required', 'string', 'max:60', 'regex:'.DisplayText::PATTERN],
            'roaster' => ['nullable', 'string', 'max:60', 'regex:'.DisplayText::PATTERN],
            // Tomorrow is allowed: the user's date can be ahead of the server's.
            'roasted_on' => ['nullable', 'date_format:Y-m-d', 'after:2015-01-01', 'before_or_equal:tomorrow'],
        ];
    }

    private function owned(int $id, string $clientId): ?Bean
    {
        $record = Bean::find($id);

        return $record !== null && hash_equals($record->client_id, $clientId) ? $record : null;
    }

    /** @return array<string, mixed> */
    private function present(Bean $bean): array
    {
        return [
            'id' => $bean->id,
            'label' => $bean->label,
            // Null on a bag created moments ago without one.
            'roaster' => $bean->roaster ?? '',
            'origin' => $bean->origin,
            'process' => $bean->process,
            'roast' => $bean->roast,
            'flavor_notes' => $bean->flavor_notes,
            'roasted_on' => $bean->roasted_on?->toDateString(),
        ];
    }

    private function unknown(): JsonResponse
    {
        return response()->json(['error' => 'NOT_FOUND', 'message' => 'Unknown beans.'], 404);
    }
}
