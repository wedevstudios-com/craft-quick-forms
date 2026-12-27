<?php

namespace wedevstudios\quickforms\compat\craft5;

use craft\events\RegisterComponentTypesEvent;
use craft\mcp\events\DiscoveringCapability;
use craft\services\Mcp as McpService;
use wedevstudios\quickforms\helpers\ClassEvents;

/**
 * Craft 5 only: adds capability classes to Craft's MCP server (Craft 5.12 and later), and hides those the site
 * hasn't turned on.
 */
final class Mcp
{
    /**
     * @param class-string $class
     * @param callable(string): bool $shows Whether the class's method shows to assistants
     */
    public static function register(string $class, callable $shows): void
    {
        if (!class_exists(McpService::class)) {
            return;
        }
        ClassEvents::on(McpService::class, McpService::EVENT_REGISTER_CAPABILITY_TYPES, static function(RegisterComponentTypesEvent $event) use ($class): void {
            $event->types[] = $class;
        });
        ClassEvents::on(McpService::class, McpService::EVENT_DISCOVERING_CAPABILITY, static function(DiscoveringCapability $event) use ($class, $shows): void {
            $handler = $event->reference->handler;
            if (is_array($handler) && ($handler[0] ?? null) === $class && !$shows((string)($handler[1] ?? ''))) {
                $event->allowed = false;
            }
        });
    }
}
