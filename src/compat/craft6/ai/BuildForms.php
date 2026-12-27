<?php

namespace wedevstudios\quickforms\compat\craft6\ai;

use Craft;
use CraftCms\Cms\Ai\Enums\Capability;
use CraftCms\Cms\Ai\Task;

/**
 * Quick Forms' entry in Craft 6's AI settings for building and translating forms.
 */
final class BuildForms extends Task
{
    public const HANDLE = 'quick-forms:build';

    public static function handle(): string
    {
        return self::HANDLE;
    }

    public static function label(): string
    {
        return Craft::t('quick-forms', 'Build and translate forms');
    }

    public static function description(): ?string
    {
        return Craft::t('quick-forms', 'Drafts forms from a description, a PDF or a screenshot, changes them as asked, and translates their texts. Nothing is saved until someone accepts it. It’s off until an admin turns AI on in the Quick Forms settings.');
    }

    /**
     * @return Capability[]
     */
    public static function requirements(): array
    {
        return [Capability::StructuredOutput];
    }

    /**
     * @return Capability[]
     */
    public static function optionalCapabilities(): array
    {
        return [Capability::Vision, Capability::DocumentInput];
    }
}
