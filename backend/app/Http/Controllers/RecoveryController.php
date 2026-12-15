<?php

namespace App\Http\Controllers;

use App\Models\Bean;
use App\Models\Brew;
use App\Models\RecoveryCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Getting your recipes and bean shelf back on another phone, without accounts.
 *
 * Rows belong to a client_id that lives in one browser. A recovery code leads
 * back to it. Whoever holds the code holds the recipes, so it can be replaced,
 * and replacing it also changes the client_id: otherwise someone who had used
 * a leaked code would keep their access.
 */
class RecoveryController extends Controller
{
    /** GET /api/recovery?client_id=... — is there a code? Never the code itself. */
    public function show(Request $request): JsonResponse
    {
        $clientId = $this->clientId($request);

        return response()->json([
            'exists' => RecoveryCode::query()->where('client_id', $clientId)->exists(),
        ]);
    }

    /**
     * POST /api/recovery  { client_id, new_client_id? }
     *
     * The only response that ever contains the code. Replacing an existing one
     * must be asked for, because it signs the user's other devices out. The
     * browser picks the new id, so that if this response is lost on the way it
     * still knows where its recipes went.
     */
    public function store(Request $request): JsonResponse
    {
        $clientId = $this->clientId($request);
        $newId = $request->validate([
            'new_client_id' => ['nullable', 'string', 'uuid', 'different:client_id'],
        ])['new_client_id'] ?? null;

        if ($newId !== null && $this->inUse($newId)) {
            return response()->json(['error' => 'VALIDATION', 'message' => 'That id is taken.'], 422);
        }

        $code = RecoveryCode::generate();

        $owner = DB::transaction(function () use ($clientId, $newId, $code): ?string {
            $existing = RecoveryCode::query()->where('client_id', $clientId)->lockForUpdate()->first();

            if ($existing === null) {
                RecoveryCode::create(['client_id' => $clientId, 'code_hash' => RecoveryCode::hash($code)]);

                return $clientId;
            }

            if ($newId === null) {
                return null;
            }

            $this->moveRows($clientId, $newId);
            $existing->update(['client_id' => $newId, 'code_hash' => RecoveryCode::hash($code)]);

            return $newId;
        });

        if ($owner === null) {
            return response()->json([
                'error' => 'CODE_EXISTS',
                'message' => 'There is already a recovery code.',
            ], 409);
        }

        return response()->json(['code' => $code, 'client_id' => $owner], 201);
    }

    /**
     * POST /api/recovery/restore  { client_id, code }
     *
     * Answers with the client_id this browser should use from now on. Anything
     * already saved here comes along, unless it has a code of its own: then it
     * stays reachable through that one, and other devices may be using it.
     */
    public function restore(Request $request): JsonResponse
    {
        $clientId = $this->clientId($request);
        $code = $request->validate(['code' => ['required', 'string', 'max:60']])['code'];

        $target = RecoveryCode::query()->where('code_hash', RecoveryCode::hash($code))->value('client_id');

        if ($target === null) {
            return response()->json(['error' => 'BAD_CODE', 'message' => 'Unknown recovery code.'], 404);
        }

        $merge = $target !== $clientId
            && ! RecoveryCode::query()->where('client_id', $clientId)->exists();

        if ($merge) {
            DB::transaction(fn () => $this->moveRows($clientId, $target));
        }

        return response()->json([
            'client_id' => $target,
            'recipes' => Brew::query()->where('client_id', $target)->count(),
            'beans' => Bean::query()->where('client_id', $target)->count(),
        ]);
    }

    private function inUse(string $clientId): bool
    {
        return Brew::query()->where('client_id', $clientId)->exists()
            || Bean::query()->where('client_id', $clientId)->exists()
            || RecoveryCode::query()->where('client_id', $clientId)->exists();
    }

    private function moveRows(string $from, string $to): void
    {
        Brew::query()->where('client_id', $from)->update(['client_id' => $to]);
        Bean::query()->where('client_id', $from)->update(['client_id' => $to]);
    }

    /**
     * 'anonymous' is what every browser with storage blocked sends, so its rows
     * belong to nobody in particular and must never be claimed or moved.
     */
    private function clientId(Request $request): string
    {
        return $request->validate([
            'client_id' => ['required', 'string', 'alpha_dash', 'max:64', 'not_in:anonymous'],
        ])['client_id'];
    }
}
