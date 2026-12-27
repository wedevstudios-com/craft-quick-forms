<?php

namespace wedevstudios\quickforms\widgets;

use Craft;
use craft\base\Widget;
use craft\web\View;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;

/**
 * A small dashboard widget: what of the forms needs attention, each with its one action, or that nothing does.
 */
class NeedsAttention extends Widget
{
    /** Items shown before "and more". */
    private const ITEMS = 4;

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Forms: needs attention');
    }

    public static function isSelectable(): bool
    {
        return Permissions::can(Permissions::VIEW_FORMS) && parent::isSelectable();
    }

    public static function icon(): ?string
    {
        return 'triangle-exclamation';
    }

    public function getTitle(): ?string
    {
        return Craft::t('quick-forms', 'Forms: needs attention');
    }

    public function getBodyHtml(): ?string
    {
        if (!Permissions::can(Permissions::VIEW_FORMS)) {
            return '<p class="light">' . Craft::t('quick-forms', 'You don’t have permission to see this.') . '</p>';
        }
        $health = Plugin::getInstance()->getHealth();
        $health->checkScheduler();
        $items = $health->open();

        return Compat::view()->renderTemplate('quick-forms/_widgets/attention', [
            'items' => array_slice($items, 0, self::ITEMS),
            'more' => max(0, count($items) - self::ITEMS),
        ], View::TEMPLATE_MODE_CP);
    }
}
