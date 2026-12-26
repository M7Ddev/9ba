<?php

use App\Http\Controllers\BeanController;
use App\Http\Controllers\BeanScanController;
use App\Http\Controllers\BrewController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\RecoveryController;
use App\Http\Controllers\TasteProfileController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes
|--------------------------------------------------------------------------
| Rate limited, because every recipe and every scan costs a Gemini request.
| The bag scanner gets a tighter limit: image requests are the most expensive
| thing here.
|
| Everything that spends money also sits behind the access code (see
| config/security.php). /api/health stays open so the frontend can boot and
| discover whether a code is required — it returns booleans and a model name,
| never a secret.
*/

Route::middleware('throttle:30,1')->group(function () {
    Route::get('/health', HealthController::class);
});

Route::middleware(['throttle:30,1', 'access.code'])->group(function () {
    // Cheap endpoint whose only job is to tell the frontend the code is valid.
    Route::get('/access/check', fn () => response()->json(['ok' => true]));

    Route::post('/recipes/generate', [RecipeController::class, 'generate']);
    Route::post('/recipes/adjust', [RecipeController::class, 'adjust']);
    Route::post('/recipes/translate', [RecipeController::class, 'translate']);

    // Brew log.
    Route::get('/brews', [RecipeController::class, 'index']);
    // What the ratings have taught the app about this palate; reads only.
    Route::get('/taste-profile', TasteProfileController::class);
    Route::get('/brews/{brew}', [BrewController::class, 'show'])->whereNumber('brew');
    Route::patch('/brews/{brew}', [BrewController::class, 'update'])->whereNumber('brew');
    Route::delete('/brews/{brew}', [BrewController::class, 'destroy'])->whereNumber('brew');
    Route::post('/brews/{brew}/feedback', [RecipeController::class, 'feedback']);
    Route::post('/brews/{brew}/share', [BrewController::class, 'share'])->whereNumber('brew');
    Route::delete('/brews/{brew}/share', [BrewController::class, 'unshare'])->whereNumber('brew');

    // Bean shelf: plain storage, no Gemini call.
    Route::get('/beans', [BeanController::class, 'index']);
    Route::post('/beans', [BeanController::class, 'store']);
    Route::patch('/beans/{bean}', [BeanController::class, 'update'])->whereNumber('bean');
    Route::delete('/beans/{bean}', [BeanController::class, 'destroy'])->whereNumber('bean');

    // Recovery code: is there one, make one.
    Route::get('/recovery', [RecoveryController::class, 'show']);
    Route::post('/recovery', [RecoveryController::class, 'store']);

    // Copy a shared recipe into your own log. It writes, so it sits with the
    // other writes behind the access code; it never calls Gemini.
    Route::post('/shared/{token}/save', [BrewController::class, 'save'])
        ->where('token', '[A-Za-z0-9]{24}');
});

// A shared recipe is read by whoever holds the link — usually someone who has
// never opened the app — so it sits outside the access code. It spends nothing:
// one indexed lookup, no Gemini call. The token pattern rejects anything that
// could not be a token before the database is touched.
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/shared/{token}', [BrewController::class, 'shared'])
        ->where('token', '[A-Za-z0-9]{24}');
});

// These two count separately (the third throttle argument). Without it every
// limit shares one counter per visitor, so ten ordinary requests in a minute
// would already have used up the tighter allowance.
Route::middleware(['throttle:10,1,scan', 'access.code'])->group(function () {
    Route::post('/beans/scan', BeanScanController::class);
});

// Tight, because this is where a code could be guessed at.
// Polled about once a second while a recipe is being made, so it has its own,
// larger allowance: watching must not use up the requests that make recipes.
Route::middleware(['throttle:120,1,progress', 'access.code'])->group(function () {
    Route::get('/progress/{id}', [RecipeController::class, 'progress'])
        ->where('id', '[A-Za-z0-9-]{16,64}');
});

Route::middleware(['throttle:10,1,recovery', 'access.code'])->group(function () {
    Route::post('/recovery/restore', [RecoveryController::class, 'restore']);
});
