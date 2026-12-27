<?php

namespace wedevstudios\quickforms\compat\craft6\ai;

use Craft;
use CraftCms\Cms\Ai\Enums\Capability;
use CraftCms\Cms\Ai\Task;

/**
 * Quick Forms' entry in Craft 6's AI settings for spam scoring and routing.
 */
final class ScreenSubmissions extends Task
{
    public const HANDLE = 'quick-forms:screen';

    public static function handle(): string
    {
        return self::HANDLE;
    }

    public static function label(): string
    {
        return Craft::t('quick-forms', 'Screen form submissions');
    }

    public static function description(): ?string
    {
        return Craft::t('quick-forms', 'Says whether a submission looks like spam, and which category it belongs to, from the fields a form allows. Only forms that ask for it use it.');
    }

    /**
     * @return Capability[]
     */
    public static function requirements(): array
    {
        return [Capability::StructuredOutput];
    }
}
