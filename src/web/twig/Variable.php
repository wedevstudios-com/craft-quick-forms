<?php

namespace wedevstudios\quickforms\web\twig;

use Twig\Markup;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * `craft.quickForms` in templates.
 */
final class Variable
{
    /**
     * A form, ready to print, as `quickForms()` gives it.
     *
     * @param array<array-key, mixed> $options `theme`, `classes`, `templates`, `includeCss`, `includeJs`
     */
    public function render(string $handle, array $options = []): Markup
    {
        return Plugin::getInstance()->getRenderer()->render($handle, $options);
    }

    /**
     * A form that's on, by handle, for templates that check it exists first.
     */
    public function form(string $handle): ?Form
    {
        $form = Plugin::getInstance()->getForms()->getByHandle($handle);

        return $form !== null && $form->isEnabled() ? $form : null;
    }
}
