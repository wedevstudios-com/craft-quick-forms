<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Mcp\Events\DiscoveringCapability;
use Illuminate\Support\Facades\Event;

/**
 * Craft 6 only: adds capability classes to Craft's MCP server, and hides those the site hasn't turned on.
 */
final class Mcp
{
    /**
     * @param class-string $class
     * @param callable(string): bool $shows Whether the class's method shows to assistants
     */
    public static function register(string $class, callable $shows): void
    {
        app(CapabilityRegistry::class)->register($class);
        Event::listen(DiscoveringCapability::class, static function(DiscoveringCapability $event) use ($class, $shows): void {
            $handler = $event->reference->handler;
            if (is_array($handler) && ($handler[0] ?? null) === $class && !$shows((string)($handler[1] ?? ''))) {
                $event->allowed = false;
            }
        });
    }
}
