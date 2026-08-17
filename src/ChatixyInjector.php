<?php

/**
 * @file
 * The string rewrite that puts the Chatixy loader into a finished response.
 *
 * Kept free of every Statamic AND Laravel API so it can be unit-tested with
 * plain PHPUnit (see integrations/statamic/tests/ChatixyInjectorTest.php)
 * without a Statamic install, a container, or Composer's autoloader. The
 * middleware hands it three plain values - the response Content-Type, the body,
 * and the stored setting - and gets a body back.
 *
 * EVERY decision lives here rather than in the middleware:
 *   - is this response body even HTML                  -> isHtmlContentType()
 *   - is the stored key a usable widget key            -> ChatixyKey::isValid()
 *   - is there a place to inject                       -> the </body> probe
 *   - has this body already been injected into         -> the SENTINEL probe
 * The middleware is then a thin adapter that only knows how to pull those three
 * values off a Symfony response and put one back.
 */

declare(strict_types=1);

namespace Chatixy\AiChat;

require_once __DIR__ . '/ChatixyKey.php';

/**
 * Injects the loader <script> immediately before the closing </body> tag.
 */
final class ChatixyInjector
{
    /**
     * The platform id reported to the Chatixy backend as ?platform=.
     */
    public const PLATFORM = 'statamic';

    /**
     * The tag we inject in front of.
     */
    public const MARKER = '</body>';

    /**
     * The one media type we will rewrite.
     *
     * Deliberately NOT application/xhtml+xml: the tag we emit carries a bare
     * boolean `async` attribute, which is valid HTML and invalid XML, so
     * "supporting" XHTML would mean shipping a document that an XML parser
     * rejects. Statamic serves text/html for every Antlers/Blade view, so this
     * costs nothing real.
     */
    public const HTML_MEDIA_TYPE = 'text/html';

    /**
     * Attribute stamped on the injected tag, and the "already done" sentinel.
     *
     * Doubling as the idempotency marker means the guard cannot drift from the
     * thing it guards: whatever inject() emits is exactly what it looks for.
     */
    public const SENTINEL = 'data-chatixy-source="' . self::PLATFORM . '"';

    /**
     * True when a Content-Type header value means "this body is an HTML page".
     *
     * WHY THIS EXISTS AT ALL, and why it is not redundant with the </body>
     * probe: Statamic routes JSON, RSS/Atom feeds, XML sitemaps and any
     * `Route::statamic(..., ['content_type' => ...])` view through the SAME
     * `statamic.web` middleware group as ordinary pages. Most of those payloads
     * happen to contain no `</body>`, so the marker probe alone would usually
     * save us - but "usually" is not a guarantee. A headless-ish JSON endpoint
     * that returns rendered page HTML inside a string field (`{"html":"...
     * </body></html>"}`) DOES contain the marker, and splicing a <script> tag
     * into it produces malformed JSON that the consumer cannot parse. Checking
     * the media type is the guard that actually closes that case.
     *
     * A missing/empty header is treated as NOT injectable - fail closed. In
     * practice the header is always present by the time middleware sees the
     * response: Laravel's Router::prepareResponse() calls
     * Symfony\...\Response::prepare(), which defaults Content-Type to
     * text/html, at the INNERMOST point of the middleware pipeline, i.e. before
     * our $next($request) returns. So this branch is a safety net, not a
     * routine path.
     *
     * @param mixed $header The raw Content-Type header value, or null.
     */
    public static function isHtmlContentType($header): bool
    {
        if (!is_string($header)) {
            return false;
        }

        // "text/html; charset=UTF-8" -> "text/html". Parameters are irrelevant;
        // only the media type decides. Trim + lowercase because the header is
        // case-insensitive and servers are inconsistent about the space.
        $mediaType = strtolower(trim(explode(';', $header, 2)[0]));

        return $mediaType === self::HTML_MEDIA_TYPE;
    }

    /**
     * The full guard chain: content type, then the body rewrite.
     *
     * This is the single entry point the middleware calls, so that the ordering
     * of the guards is itself covered by the test suite rather than living in
     * framework glue that no unit test can reach.
     *
     * @param mixed $contentType The response Content-Type header value, or null.
     * @param mixed $body        The response body.
     * @param mixed $rawKey      The stored widget key setting, in whatever shape
     *                           an admin pasted it.
     */
    public static function rewrite($contentType, $body, $rawKey): string
    {
        $body = (string) $body;

        if (!self::isHtmlContentType($contentType)) {
            return $body;
        }

        return self::inject($body, $rawKey);
    }

    /**
     * Return $html with the loader tag added, or $html untouched.
     *
     * Untouched means all of: the loader is already present (so a second pass
     * over the same body is a no-op), the configured key is missing or not a
     * 64-hex widget key, or the body has no </body> at all. That last case
     * matters even after the Content-Type guard - a text/html response can be
     * an AJAX fragment or a partial with no document furniture, and there is no
     * correct place to put a script in one. When there is nowhere safe to put
     * the tag we ship nothing.
     *
     * @param mixed $html   The fully rendered body.
     * @param mixed $rawKey The stored widget key setting.
     */
    public static function inject($html, $rawKey): string
    {
        $html = (string) $html;
        if ($html === '') {
            return $html;
        }
        if (strpos($html, self::SENTINEL) !== false) {
            return $html;
        }

        // The stored value is re-sanitised on read rather than trusted: the YAML
        // under resources/addons/ may have been written by an older version, by
        // another addon, by a git-synced deploy or by hand.
        $key = ChatixyKey::sanitize($rawKey);
        if (!ChatixyKey::isValid($key)) {
            return $html;
        }

        // strripos, not strpos: the real closing tag is the LAST one, and a page
        // can legitimately contain the literal "</body>" earlier (a code sample,
        // an escaped snippet in a <textarea>). Splicing at one offset rather
        // than str_replace() also means exactly one tag is added even when the
        // marker appears several times.
        $pos = strripos($html, self::MARKER);
        if ($pos === false) {
            return $html;
        }

        return substr($html, 0, $pos) . self::tag($key) . substr($html, $pos);
    }

    /**
     * The loader tag for a key that has already been validated.
     *
     * The origin is not configurable, but it still goes through sanitizeHost()
     * rather than being used directly, so the allow list stays the single choke
     * point every loader URL passes through if a settable host is ever
     * reintroduced.
     *
     * The src is built from a pinned origin and a 64-hex key, so it cannot carry
     * a quote; htmlspecialchars() is belt and braces around an attribute value
     * either way.
     */
    private static function tag(string $key): string
    {
        $host = ChatixyKey::sanitizeHost(ChatixyKey::DEFAULT_HOST);
        $src = ChatixyKey::embedSrc($host, $key, self::PLATFORM);

        return '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8')
            . '" async ' . self::SENTINEL . '></script>';
    }
}
