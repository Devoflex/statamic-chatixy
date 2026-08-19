<?php

/**
 * @file
 * Response middleware that splices the Chatixy loader into front-end pages.
 *
 * Thin on purpose. Every "should we / where / has it already happened" decision
 * lives in Chatixy\AiChat\ChatixyInjector, which is framework-free and unit
 * tested. This class only knows how to read a Symfony response and write one
 * back, plus the handful of guards that are inherently request-shaped (CP route,
 * preview token, streamed body).
 */

declare(strict_types=1);

namespace Chatixy\AiChat\Http\Middleware;

use Chatixy\AiChat\ChatixyInjector;
use Chatixy\AiChat\ServiceProvider;
use Closure;
use Illuminate\Http\Request;
use Statamic\Facades\Addon;
use Statamic\Statamic;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pushed onto the `statamic.web` middleware group by the addon's provider.
 */
final class InjectChatixy
{
    /**
     * Rewrite the response body on the way back out.
     *
     * WHY MIDDLEWARE AND NOT A FIRST-PARTY SCRIPT API:
     * Statamic has no front-end script API. AddonServiceProvider's `$scripts`
     * and `$vite` properties look like one, but the assets they register are
     * rendered by the CONTROL PANEL layout only - they never reach a visitor.
     * The documented Hooks system has no page/response hook either.
     *
     * WHY NOT `Statamic\Events\ResponseCreated`:
     * that event is officially blessed and would be the tidier hook, but it is
     * dispatched from exactly one place - Http/Responses/DataResponse.php, the
     * responder for URLs backed by content. `FrontendController@route` (i.e.
     * every developer-defined `Route::statamic()` route) and error responses
     * never dispatch it, so an addon built on it is silently absent from
     * hand-routed pages and 404 pages. Middleware on `statamic.web` covers both,
     * because that group is what Statamic attaches to content URLs AND to
     * `Route::statamic()` routes.
     *
     * WHERE WE SIT RELATIVE TO THE STATIC CACHE, and why it works out:
     * Statamic's AppServiceProvider pushes its own middleware onto
     * `statamic.web` with StaticCaching\Middleware\Cache LAST, and
     * AddonServiceProvider::bootMiddleware() appends addon middleware after
     * that (addons boot inside Statamic::booted()). pushMiddlewareToGroup()
     * appends, and later entries are INNER, so we run inside Cache:
     *   - cache HIT:  Cache returns the stored response before calling $next, so
     *                 we are never invoked and cannot double-inject.
     *   - cache MISS: Cache calls $next, we inject, and Cache then stores what
     *                 we returned - so the loader is baked into the cached HTML,
     *                 including the full-measure static .html files on disk.
     * The corollary is that a key change must FLUSH that cache; see
     * Chatixy\AiChat\Listeners\FlushStaticCache.
     */
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if (!$this->isRewritable($request, $response)) {
            return $response;
        }

        $body = $response->getContent();
        if (!is_string($body) || $body === '') {
            return $response;
        }

        $rewritten = ChatixyInjector::rewrite(
            $response->headers->get('Content-Type'),
            $body,
            $this->widgetKey()
        );

        // Only touch the response when something actually changed. A JsonResponse
        // re-encodes on setContent(), and an untouched body must come back
        // byte-for-byte identical so the static cacher stores the real page.
        if ($rewritten !== $body) {
            $response->setContent($rewritten);
        }

        return $response;
    }

    /**
     * Request/response-shaped guards - the ones ChatixyInjector cannot see.
     *
     * @param mixed $response Whatever the pipeline produced.
     */
    private function isRewritable(Request $request, $response): bool
    {
        // Streamed and file responses have no in-memory body: getContent()
        // returns false for a StreamedResponse and setContent() on one throws.
        if (!$response instanceof Response
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
        ) {
            return false;
        }

        // Redirects carry a courtesy HTML body that no visitor ever sees.
        if ($response->isRedirection()) {
            return false;
        }

        // The Control Panel is not the site. `statamic.web` should not be on CP
        // routes at all, but an addon or a custom route can widen a group, and a
        // support agent inside the CP would be both wrong and confusing.
        if (Statamic::isCpRoute()) {
            return false;
        }

        // Live Preview renders the real front end through a Statamic token
        // (Statamic\Tokens\Handlers\LivePreview), so it DOES reach this
        // middleware. Booting a support agent inside the CP's preview iframe would
        // fire real visitor sessions at the merchant's own editors, so any
        // token-bearing request is skipped.
        //
        // We test for the token's PRESENCE rather than calling the framework's
        // $request->statamicToken() macro: that macro's own condition is exactly
        // `$this->token ?? $this->header('X-Statamic-Token')`, and it then does a
        // repository lookup that Statamic\Http\Middleware\HandleToken has
        // already performed for this request. Matching the condition avoids a
        // duplicate lookup on every page view.
        if ($request->input('token') || $request->hasHeader('X-Statamic-Token')) {
            return false;
        }

        return $this->isEnabled();
    }

    /**
     * The addon's own on/off toggle, from the CP settings screen.
     *
     * Defaults to true: the addon is inert without a key, so the key is the real
     * gate and the toggle exists only to switch a configured support agent off
     * without losing the key. Statamic writes no settings YAML until the first
     * save, so a freshly installed addon reads null here.
     */
    private function isEnabled(): bool
    {
        return (bool) $this->settings('enabled', true);
    }

    /**
     * The raw stored widget key. Sanitising is ChatixyInjector's job.
     */
    private function widgetKey(): string
    {
        return (string) $this->settings('widget_key', '');
    }

    /**
     * Read one addon setting, tolerating "addon not resolvable".
     *
     * Addon::get() returns null if the manifest has not picked the package up
     * (mid-install, a broken composer state). Returning the default rather than
     * exploding keeps a misconfigured addon from 500-ing every page of the site.
     *
     * @param mixed $default Value to use when the setting is absent.
     *
     * @return mixed
     */
    private function settings(string $key, $default)
    {
        $addon = Addon::get(ServiceProvider::PACKAGE);
        if ($addon === null) {
            return $default;
        }

        // ->get() (not ->raw()) so an admin may store `{{ env:CHATIXY_KEY }}`
        // and have Antlers resolve it. Whatever comes back is re-sanitised
        // downstream, so a resolved value is not trusted either.
        $value = $addon->settings()->get($key);

        return $value === null ? $default : $value;
    }
}
