<?php

namespace App\Http\Controllers;

use App\Services\Coffee\TasteProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/taste-profile
 *
 * What the app has learned about this browser's palate, for the profile
 * panel. Reads ratings only; spends no Gemini request.
 */
class TasteProfileController extends Controller
{
    public function __invoke(Request $request, TasteProfile $taste): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string', 'alpha_dash', 'max:64'],
        ]);

        $learned = $taste->learn($validated['client_id']);

        // What a filter brew would change today, overall and per roast, in the
        // same terms as a recipe's taste_profile.
        $preview = fn (array $profile) => $taste->adjustments($profile, 'V60', false);

        return response()->json(['profile' => [
            'rated' => $learned['rated'],
            'needed' => $learned['needed'],
            'counts' => (object) $learned['counts'],
            // Below a full step, but on its way: the panel says it is watching.
            'lean' => [
                'extraction' => $learned['extraction_lean'],
                'strength' => $learned['strength_lean'],
            ],
            'overall' => $preview($taste->overall($learned)),
            'by_roast' => array_map(
                fn (array $roast, string $name) => $preview($roast + ['scope' => $name]),
                $learned['by_roast'],
                array_keys($learned['by_roast']),
            ),
        ]]);
    }
}
