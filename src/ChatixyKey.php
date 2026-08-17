<?php

/**
 * @file
 * Pure, Statamic-independent helpers (key sanitisation + URL building) so they
 * can be unit-tested with plain PHPUnit (see integrations/statamic/tests/)
 * without a Statamic install, a Laravel container or Composer's autoloader.
 *
 * Mirrors the WordPress/Drupal/Moodle/Joomla/Grav/October/Craft helpers - same
 * contract, same method names as the other camelCase ports.
 */

declare(strict_types=1);

namespace Chatixy\AiChat;

/**
 * Stateless widget-key + URL utilities.
 */
final class ChatixyKey
{
    /**
     * Chatixy's default public origin, and the fallback for anything rejected.
     */
    public const DEFAULT_HOST = 'https://chatixy.com';

    /**
     * The single registrable domain this addon is ever allowed to talk to.
     *
     * The only sink that consumes a host is the loader <script src> spliced into
     * every front-end page of the site, so it must resolve to this domain (or a
     * subdomain of it) over https. See self::isAllowedHost().
     */
    public const CANONICAL_DOMAIN = 'chatixy.com';

    /**
     * Where site owners without a Chatixy account can create one.
     */
    public const SIGNUP_URL = 'https://chatixy.com/register';

    /**
     * Extract a clean 64-char key from a bare key, "<key>.js", or a full snippet.
     *
     * Site owners paste whatever their Chatixy dashboard gave them, so we simply
     * take the first 64-hex run. Returns '' when there is none, which callers
     * treat as "not configured".
     *
     * @param mixed $raw Raw user input.
     */
    public static function sanitize($raw): string
    {
        $value = strtolower(trim((string) $raw));
        if ($value === '') {
            return '';
        }
        if (preg_match('/[a-f0-9]{64}/', $value, $matches)) {
            return $matches[0];
        }

        return '';
    }

    /**
     * True when $key is exactly a 64-char lowercase hex string.
     *
     * @param mixed $key Candidate key.
     */
    public static function isValid($key): bool
    {
        return (bool) preg_match('/^[a-f0-9]{64}$/D', (string) $key);
    }

    /**
     * True when $origin is an origin this addon may load from.
     *
     * Two conditions, both required: the scheme is https, and the host is either
     * CANONICAL_DOMAIN itself or a subdomain of it. The pattern is anchored at
     * BOTH ends and only ever grows the host to the LEFT of a literal dot, so a
     * lookalike registration such as "evilchatixy.com" (no dot boundary) and a
     * suffix trick such as "chatixy.com.evil.example" (canonical domain used as
     * a prefix) are both rejected. This mirrors the origin pinning the Chatixy
     * API applies server side.
     *
     * There is deliberately no override - no settings field, no config key, no
     * environment variable. An escape hatch is exactly the thing an attacker
     * would reach for, and Chatixy is SaaS-only, so there is no self-hosting
     * story that would need one.
     *
     * @param mixed $origin A normalised scheme://host[:port] origin.
     */
    public static function isAllowedHost($origin): bool
    {
        $parts = parse_url((string) $origin);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        if ($scheme !== 'https') {
            return false;
        }
        $host = strtolower($parts['host']);

        return (bool) preg_match(
            '/^([a-z0-9-]+\.)*' . preg_quote(self::CANONICAL_DOMAIN, '/') . '$/',
            $host
        );
    }

    /**
     * Normalise a host to a bare scheme://host[:port] origin, pinned to Chatixy.
     *
     * SECURITY: the returned value is interpolated into the loader <script src>
     * this addon emits on every front-end page. A host an attacker chose would
     * therefore be arbitrary first-party JavaScript in front of every visitor.
     * Stored settings are not a trust boundary here - Statamic addon settings
     * live in a YAML file under resources/addons/ that any other addon, a CLI
     * script, a git-synced deploy or a compromised CP session can write - so
     * anything that is not an https Chatixy origin is DROPPED and replaced with
     * DEFAULT_HOST. This function never returns an unvetted origin.
     *
     * Empty or malformed input falls back to DEFAULT_HOST, a bare host is
     * assumed to be https, and any path/query/fragment is discarded.
     *
     * @param mixed $raw Raw host input.
     */
    public static function sanitizeHost($raw): string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return self::DEFAULT_HOST;
        }
        if (!preg_match('#^https?://#i', $value)) {
            $value = 'https://' . $value;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || empty($parts['host'])) {
            return self::DEFAULT_HOST;
        }
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : 'https';
        $origin = $scheme . '://' . strtolower($parts['host']);
        if (!empty($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return self::isAllowedHost($origin) ? $origin : self::DEFAULT_HOST;
    }

    /**
     * The public loader URL: <host>/source/<key>.js
     *
     * When $platform is a non-empty string it is appended as a ?platform=<id>
     * query so the backend can detect the hosting system. A 2-arg call returns
     * the bare URL.
     *
     * @param string $host     Clean origin (run through self::sanitizeHost()).
     * @param string $key      Clean key (run through self::sanitize()).
     * @param string $platform Optional platform id; appended as ?platform= when set.
     */
    public static function embedSrc(string $host, string $key, string $platform = ''): string
    {
        $src = rtrim($host, '/') . '/source/' . $key . '.js';
        if ($platform !== '') {
            $src .= '?platform=' . rawurlencode($platform);
        }

        return $src;
    }

    /**
     * The handshake URL to verify a key: <host>/api/v1/widget/verify/<key>
     */
    public static function verifyUrl(string $host, string $key): string
    {
        return rtrim($host, '/') . '/api/v1/widget/verify/' . $key;
    }
}
