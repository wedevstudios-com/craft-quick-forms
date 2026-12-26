<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Twig\Twig;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateResolver;
use Twig\Extension\ExtensionInterface;

/**
 * Craft 6 only: site templates and Twig extensions, without the adapter's deprecated view methods.
 */
final class Templates
{
    /**
     * @param array<string, mixed> $variables
     */
    public static function render(string $template, array $variables): string
    {
        return app(TemplateManager::class)->renderTemplate($template, $variables, TemplateMode::Site);
    }

    /**
     * Renders a site template in Craft's Twig sandbox.
     *
     * @param array<string, mixed> $variables
     */
    public static function renderSandboxed(string $template, array $variables): string
    {
        return app(TemplateManager::class)->renderSandboxedTemplate($template, $variables, TemplateMode::Site);
    }

    public static function exists(string $template): bool
    {
        return app(TemplateResolver::class)->exists($template, TemplateMode::Site);
    }

    public static function registerExtension(ExtensionInterface $extension): void
    {
        app(Twig::class)->registerExtension($extension);
    }
}
