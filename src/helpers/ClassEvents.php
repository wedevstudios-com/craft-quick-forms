<?php

namespace wedevstudios\quickforms\helpers;

use yii\base\Event;

/**
 * Class-level event handlers the plugin adds.
 *
 * They outlive the plugin instance that adds them, and Craft makes a new instance when the plugin is
 * reinstalled in the same process. The new instance removes the old handlers first (`detachAll()`), so each
 * handler runs once: otherwise an email would be queued, or a permission listed, once per instance.
 *
 * Every handler is scoped to what the plugin owns, so another plugin's events never change Quick Forms' data.
 */
final class ClassEvents
{
    /**
     * @var array<int, array{string, string, callable}>
     */
    private static array $handlers = [];

    /**
     * @param class-string $class
     */
    public static function on(string $class, string $name, callable $handler): void
    {
        Event::on($class, $name, $handler);
        self::$handlers[] = [$class, $name, $handler];
    }

    public static function detachAll(): void
    {
        foreach (self::$handlers as [$class, $name, $handler]) {
            Event::off($class, $name, $handler);
        }
        self::$handlers = [];
    }
}
