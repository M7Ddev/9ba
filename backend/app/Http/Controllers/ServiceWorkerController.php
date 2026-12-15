<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the service worker (frontend/public/sw.js) from the site root.
 *
 * A worker only controls pages under its own path, and the built file sits in
 * /app/, so it has to be served from "/" to cover the app.
 */
class ServiceWorkerController extends Controller
{
    public function __invoke(): Response
    {
        $file = public_path('app/sw.js');

        abort_unless(is_file($file), 404);

        return response((string) file_get_contents($file))
            ->header('Content-Type', 'text/javascript; charset=UTF-8')
            ->header('Cache-Control', 'no-cache');
    }
}
