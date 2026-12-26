<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Element\Events\ElementSourceTableAttributesResolving;
use Illuminate\Support\Facades\Event;

/**
 * Craft 6 only: columns an element index offers for one of its sources, through Laravel's event (Craft 5's
 * `defineSourceTableAttributes` isn't bridged).
 */
final class IndexColumns
{
    private static ?object $app = null;

    /** @var array<class-string, callable(string): array<string, array<string, mixed>>> */
    private static array $providers = [];

    /**
     * Listens once per application; a plugin instance made by a reinstall replaces the provider.
     *
     * @param class-string $elementType
     * @param callable(string): array<string, array<string, mixed>> $columns The columns for a source key
     */
    public static function register(string $elementType, callable $columns): void
    {
        $app = app();
        self::$providers[$elementType] = $columns;
        if (self::$app === $app) {
            return;
        }
        self::$app = $app;
        Event::listen(ElementSourceTableAttributesResolving::class, static function(ElementSourceTableAttributesResolving $event): void {
            $provider = self::$providers[$event->elementType] ?? null;
            if ($provider !== null) {
                $event->attributes = $event->attributes->merge($provider($event->source));
            }
        });
    }
}
