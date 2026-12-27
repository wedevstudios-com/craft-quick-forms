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

    /**
     * The forms that are on, as the control panel lists them, for templates that list them.
     *
     * @return list<Form>
     */
    public function forms(): array
    {
        return array_values(array_filter(Plugin::getInstance()->getForms()->all(), static fn(Form $form): bool => $form->isEnabled()));
    }

    /**
     * A form's submissions that may show on the site, newest first: for a form whose settings allow it, those with a
     * public status, each as `id`, `date` and `answers` (text, by field handle) of only the fields the form lists.
     *
     * @param array{limit?: int, offset?: int} $options `limit` (at most 100, 20 by default) and `offset`
     * @return list<array{id: int, date: \DateTime|null, answers: array<string, string>}>
     */
    public function publicSubmissions(string $handle, array $options = []): array
    {
        $form = $this->form($handle);

        return $form !== null ? Plugin::getInstance()->getInbox()->publicSubmissions($form, (int)($options['limit'] ?? 20), (int)($options['offset'] ?? 0)) : [];
    }

    /**
     * How many submissions {@see publicSubmissions()} can list, for paging.
     */
    public function publicSubmissionCount(string $handle): int
    {
        $form = $this->form($handle);

        return $form !== null ? Plugin::getInstance()->getInbox()->publicCount($form) : 0;
    }
}
