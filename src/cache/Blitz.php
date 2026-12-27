<?php

namespace wedevstudios\quickforms\cache;

use Craft;
use putyourlightson\blitz\Blitz as BlitzPlugin;
use Throwable;

/**
 * Works with the Blitz plugin, when it's installed: the one place that knows its API.
 *
 * - A page that shows a form is tagged with the form, so saving the form or moving it to the trash refreshes just
 *   the pages that show it.
 * - A page that shows a visitor's own state (a form's answer after a post, or how a payment went) is never cached.
 *   Forms are the same for every visitor otherwise: answers to resume or change come from the link's `#` part,
 *   which never reaches the server, and the start token comes from a request of the page's script.
 */
final class Blitz
{
    public const TAG = 'quick-forms';

    public static function isInstalled(): bool
    {
        return class_exists(BlitzPlugin::class) && BlitzPlugin::$plugin !== null;
    }

    /**
     * The tag of the pages that show a form.
     */
    public static function tag(int $formId): string
    {
        return self::TAG . ':' . $formId;
    }

    /**
     * Tags the page being made with a form it shows.
     */
    public static function tagPage(int $formId): void
    {
        if (self::isInstalled()) {
            self::attempt(static fn() => BlitzPlugin::$plugin->generateCache->options->addTags([self::TAG, self::tag($formId)]));
        }
    }

    /**
     * Keeps the page being made out of the cache: it shows what only one visitor should see.
     */
    public static function dontCachePage(): void
    {
        if (self::isInstalled()) {
            self::attempt(static fn() => BlitzPlugin::$plugin->generateCache->options->cachingEnabled(false));
        }
    }

    /**
     * Refreshes the cached pages that show a form, as Blitz's refresh mode says: cleared, expired or made again.
     */
    public static function refreshForm(int $formId): void
    {
        if (self::isInstalled()) {
            self::attempt(static fn() => BlitzPlugin::$plugin->refreshCache->refreshCacheTags([self::tag($formId)]));
        }
    }

    /**
     * A problem in Blitz is logged, never passed on: a form still saves and still shows.
     */
    private static function attempt(callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            Craft::warning('Blitz: ' . $e->getMessage(), 'quick-forms');
        }
    }
}
