<?php

namespace wedevstudios\quickforms\web\twig;

use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;
use wedevstudios\quickforms\Plugin;

/**
 * `quickForms('handle', options)` in templates: a form, ready to print.
 */
final class Extension extends AbstractExtension
{
    /** Whether Twig has it already. */
    public static bool $registered = false;

    public function getFunctions(): array
    {
        return [
            new TwigFunction('quickForms', static fn(mixed $form, array $options = []): Markup => Plugin::getInstance()->getRenderer()->render(is_string($form) ? $form : null, $options)),
        ];
    }
}
