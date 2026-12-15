<?php

use App\Http\Controllers\ServiceWorkerController;
use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
| Laravel serves the built React app, so the whole product deploys as one
| thing on one origin. The frontend is built into public/app by
| `npm run build` (see frontend/vite.config.js).
|
| Everything that is not an API call returns index.html, because the SPA owns
| its own routing. The regex excludes:
|   api   — the JSON API, which must keep returning JSON (including 404s)
|   app   — the built assets, served directly from disk by the web server
|   up    — Laravel's health probe
*/

// Must be served from the root to control the whole app.
Route::get('/sw.js', ServiceWorkerController::class);

// Recipe links (/r/<token>) also get link-preview tags; see SpaController.
Route::get('/{path?}', SpaController::class)
    ->where('path', '^(?!api|app|up).*$')
    ->name('spa');
