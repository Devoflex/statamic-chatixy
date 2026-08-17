<?php

/**
 * @file
 * Flush Statamic's static page cache when the Chatixy settings change.
 *
 * WHY THIS IS NOT OPTIONAL POLISH.
 * The injection middleware runs INSIDE StaticCaching\Middleware\Cache (see
 * Http/Middleware/InjectChatixy), which is what makes the loader survive into
 * cached pages - the tag is part of the bytes the cacher stores, including the
 * full-measure static .html files written to disk. The flip side is that those
 * stored bytes carry the key that was configured when the page was cached. Paste
 * a new key, or switch the addon off, and every already-cached page keeps
 * serving the old tag with no expiry in sight. The merchant sees "I changed the
 * key and nothing happened" and concludes the addon is broken.
 */

declare(strict_types=1);

namespace Chatixy\AiChat\Listeners;

use Chatixy\AiChat\ServiceProvider;
use Statamic\Events\AddonSettingsSaved;
use Statamic\Facades\StaticCache;

/**
 * Registered via AddonServiceProvider's $listen map.
 */
final class FlushStaticCache
{
    /**
     * Flush, but only for OUR settings and only when static caching is on.
     *
     * AddonSettingsSaved fires for every addon's settings screen, so we filter on
     * the addon id first - flushing a whole site's static cache because some
     * unrelated addon saved a preference would be a rude thing to do.
     *
     * The `strategy` config check mirrors Statamic's own `statamic:static:clear`
     * command, which errors out with "Static caching is not enabled." when the
     * key is unset. With no strategy configured the manager resolves the null
     * driver, so flush() would be a no-op anyway; skipping is just clearer.
     */
    public function handle(AddonSettingsSaved $event): void
    {
        if ($event->settings->addon()->id() !== ServiceProvider::PACKAGE) {
            return;
        }

        if (!config('statamic.static_caching.strategy')) {
            return;
        }

        StaticCache::flush();
    }
}
