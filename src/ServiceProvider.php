<?php

/**
 * @file
 * The addon's only entry point.
 *
 * Statamic identifies an addon from composer.json's `extra.statamic` block and
 * boots it through `extra.laravel.providers`. Everything this class does is
 * declarative: one middleware group entry, one event listener, one settings
 * blueprint. All behaviour lives in Chatixy\AiChat\ChatixyInjector and
 * Chatixy\AiChat\ChatixyKey, which are framework-free and unit tested.
 */

declare(strict_types=1);

namespace Chatixy\AiChat;

use Chatixy\AiChat\Http\Middleware\InjectChatixy;
use Chatixy\AiChat\Listeners\FlushStaticCache;
use Statamic\Events\AddonSettingsSaved;
use Statamic\Providers\AddonServiceProvider;

/**
 * Chatixy AI Support Agent - Statamic addon.
 *
 * NOTE ON THE NAMESPACE. This is `Chatixy\AiChat`, not the `Chatixy\Statamic`
 * you might expect from the sibling `Chatixy\Craft` port. Inside a namespace
 * called `Chatixy\Statamic`, an unqualified reference such as
 * `Statamic\Facades\Addon::get(...)` resolves relative to the current namespace,
 * i.e. to `Chatixy\Statamic\Statamic\Facades\Addon` - a class-not-found at
 * runtime that no linter and no static pass flags. Consistent `use` imports
 * avoid it, but the trap only has to be stepped in once. Sidestepped rather than
 * commented around.
 *
 * MUST extend Statamic's AddonServiceProvider, not Laravel's ServiceProvider:
 * the addon lifecycle (settings blueprint, middleware groups, $listen, the
 * manifest lookup) is implemented there.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Composer package id, as Statamic and Packagist know it.
     *
     * Single source of truth: the middleware reads settings with it and the
     * cache-flush listener filters on it. Must match composer.json's `name`.
     */
    public const PACKAGE = 'chatixy/statamic-chatixy';

    /**
     * Push the response rewriter onto Statamic's front-end middleware group.
     *
     * `statamic.web` is the documented seam and it is the RIGHT one here: it
     * covers content-backed URLs and developer-defined `Route::statamic()`
     * routes alike. See InjectChatixy for the full "why middleware, and why not
     * ResponseCreated / $scripts / Hooks" argument, and for where we land
     * relative to the static cache.
     *
     * @var array<string, class-string[]>
     */
    protected $middlewareGroups = [
        'statamic.web' => [
            InjectChatixy::class,
        ],
    ];

    /**
     * Keep cached pages honest when the key changes.
     *
     * @var array<class-string, class-string[]>
     */
    protected $listen = [
        AddonSettingsSaved::class => [
            FlushStaticCache::class,
        ],
    ];

    /**
     * bootAddon(), not boot().
     *
     * Per Statamic's docs the two "are the same except that it makes sure to
     * boot after Statamic has booted" - and registerSettingsBlueprint() binds
     * into a container key that Addon::settingsBlueprint() reads, so it has to
     * run inside that window.
     */
    public function bootAddon(): void
    {
        $this->registerSettingsBlueprint([
            'tabs' => [
                'main' => [
                    'sections' => [
                        [
                            'display' => 'Chatixy AI Support Agent',
                            'instructions' => 'Paste the widget key from your Chatixy dashboard. '
                                . 'The loader script is then added to every front-end page - no '
                                . 'template edits, no theme cooperation.',
                            'fields' => [
                                [
                                    'handle' => 'widget_key',
                                    'field' => [
                                        'type' => 'text',
                                        'display' => 'Widget key',
                                        'instructions' => 'The bare 64-character key, `<key>.js`, or the '
                                            . 'whole `<script>` snippet - the key is extracted from '
                                            . 'whatever you paste. Leave empty to install nothing.',
                                        // Deliberately NOT 'validate' => 'required', which the docs'
                                        // own example uses. A required field makes the screen
                                        // unsaveable until a key exists, and - worse - makes it
                                        // impossible to ever clear one. The addon is inert on an
                                        // empty key, so "no key" is a legitimate saved state.
                                        'width' => 100,
                                    ],
                                ],
                                [
                                    'handle' => 'enabled',
                                    'field' => [
                                        'type' => 'toggle',
                                        'display' => 'Enable the support agent',
                                        'instructions' => 'Switch the support agent off without losing the key.',
                                        'default' => true,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }
}
