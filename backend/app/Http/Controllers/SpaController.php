<?php

namespace App\Http\Controllers;

use App\Models\Brew;
use App\Services\SharePreview;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Serves the built React app for every non-API path.
 *
 * Laravel serves the frontend so the whole product deploys as one thing on one
 * origin. The SPA owns its own routing, so every path gets the same index.html
 * — except that recipe links (/r/<token>) get link-preview tags written into
 * it first, because the apps that build previews read raw HTML and never run
 * the JavaScript that would otherwise set them.
 */
class SpaController extends Controller
{
    public function __construct(private readonly SharePreview $preview) {}

    public function __invoke(?string $path = null): Response
    {
        // Overridable so tests can point at a fixture: CI's backend job does
        // not build the frontend, and the preview logic must be tested anyway.
        $index = (string) config('app.spa_index', public_path('app/index.html'));

        if (! is_file($index)) {
            // A clear message beats a blank 404 when someone deploys the backend
            // without building the frontend — an easy mistake, and otherwise a
            // confusing one to diagnose.
            return response(
                'Frontend not built. Run: cd frontend && npm ci && npm run build',
                Response::HTTP_SERVICE_UNAVAILABLE,
            )->header('Content-Type', 'text/plain');
        }

        $meta = $this->metaFor((string) $path);

        $html = (string) file_get_contents($index);
        $html = preg_replace(
            '#<title>.*?</title>#s',
            '<title>'.e($meta['title']).'</title>',
            $html,
            1,
        ) ?? $html;
        $html = str_replace('</head>', $this->tags($meta)."\n  </head>", $html);

        // The HTML must never be cached: it references hashed asset filenames,
        // and a stale copy would point at assets that no longer exist after a
        // deploy.
        return response($html)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store, must-revalidate');
    }

    /**
     * @return array{title: string, description: string}
     */
    private function metaFor(string $path): array
    {
        if (preg_match('#^r/([A-Za-z0-9]{24})/?$#', $path, $match) !== 1) {
            return $this->preview->forSite();
        }

        try {
            $brew = Brew::query()->where('share_token', $match[1])->first();
        } catch (Throwable $e) {
            // A preview is a nicety. If the database is unreachable the page
            // must still load — the app will show its own error for the recipe.
            Log::warning('Share preview lookup failed', ['message' => $e->getMessage()]);

            return $this->preview->forSite();
        }

        return $brew === null ? $this->preview->forSite() : $this->preview->forBrew($brew);
    }

    /**
     * Every value passes through e(): the recipe name is text a user typed,
     * and here it lands inside an HTML attribute, where React's escaping does
     * not reach.
     *
     * No og:url: it would have to be built from the request's Host header,
     * which a client controls. The tag is optional and the apps fall back to
     * the URL that was pasted.
     *
     * @param  array{title: string, description: string}  $meta
     */
    private function tags(array $meta): string
    {
        $title = e($meta['title']);
        $description = e($meta['description']);
        $site = e($this->preview->forSite()['title']);

        return implode("\n", [
            "    <meta name=\"description\" content=\"{$description}\" />",
            '    <meta property="og:type" content="website" />',
            "    <meta property=\"og:site_name\" content=\"{$site}\" />",
            "    <meta property=\"og:title\" content=\"{$title}\" />",
            "    <meta property=\"og:description\" content=\"{$description}\" />",
            '    <meta name="twitter:card" content="summary" />',
            "    <meta name=\"twitter:title\" content=\"{$title}\" />",
            "    <meta name=\"twitter:description\" content=\"{$description}\" />",
        ]);
    }
}
