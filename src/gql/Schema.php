<?php

namespace wedevstudios\quickforms\gql;

use Craft;
use craft\helpers\Gql as GqlHelper;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\Type;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Headless;

/**
 * The plugin's part of a GraphQL schema: the `quickForm` and `quickForms` queries, and the `quickFormsStart` and
 * `quickFormsSubmit` mutations, each behind a scope per form that a GraphQL schema grants:
 *
 * - `quickForms.<form UID>:read` to describe the form;
 * - `quickForms.<form UID>:submit` to start and send it.
 *
 * A schema that grants neither for any form has none of them, so the public schema gets only what a site
 * chooses. Resolvers only call {@see Headless}, as the JSON endpoints do.
 */
final class Schema
{
    public const PREFIX = 'quickForms';
    public const READ = 'read';
    public const SUBMIT = 'submit';

    /**
     * The scopes to choose from on a GraphQL schema's screen: one to read and one to send, for each form.
     *
     * @return array{queries: array<string, array<string, array{label: string}>>, mutations: array<string, array<string, array{label: string}>>}
     */
    public static function components(): array
    {
        $group = Craft::t('quick-forms', 'Quick Forms');
        $queries = [];
        $mutations = [];
        foreach (Plugin::getInstance()->getForms()->all() as $form) {
            $queries[self::PREFIX . ".$form->uid:" . self::READ] = ['label' => Craft::t('quick-forms', 'Describe the form “{name}”', ['name' => $form->name])];
            $mutations[self::PREFIX . ".$form->uid:" . self::SUBMIT] = ['label' => Craft::t('quick-forms', 'Send the form “{name}”', ['name' => $form->name])];
        }

        return ['queries' => [$group => $queries], 'mutations' => [$group => $mutations]];
    }

    /**
     * The queries, if the active schema may describe any form (or always, without the check).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function queries(bool $checkToken = true): array
    {
        if ($checkToken && self::allowed(self::READ) === []) {
            return [];
        }
        $site = ['type' => Type::string(), 'description' => 'The handle of the site whose language to use; the current site’s by default.'];

        return [
            'quickForm' => [
                'type' => Types::form(),
                'description' => 'A form, by handle or UID, as a front end draws it. Null for a form that’s off, or that the schema may not describe.',
                'args' => [
                    'handle' => ['type' => Type::nonNull(Type::string()), 'description' => 'The form’s handle or UID.'],
                    'site' => $site,
                ],
                'resolve' => static function(mixed $root, array $arguments): ?array {
                    $form = self::formFor($arguments['handle'], self::READ);

                    return $form !== null ? Plugin::getInstance()->getHeadless()->schema($form, self::site($arguments['site'] ?? null)) : null;
                },
            ],
            'quickForms' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull(Types::form()))),
                'description' => 'The forms the schema may describe that are on, by handle if given.',
                'args' => [
                    'handle' => ['type' => Type::listOf(Type::nonNull(Type::string())), 'description' => 'Only the forms with these handles or UIDs.'],
                    'site' => $site,
                ],
                'resolve' => static function(mixed $root, array $arguments): array {
                    $site = self::site($arguments['site'] ?? null);
                    $headless = Plugin::getInstance()->getHeadless();
                    $wanted = $arguments['handle'] ?? null;
                    $forms = [];
                    foreach (Plugin::getInstance()->getForms()->all() as $form) {
                        if ($form->isEnabled() && self::may($form, self::READ) && ($wanted === null || in_array($form->handle, $wanted, true) || in_array($form->uid, $wanted, true))) {
                            $forms[] = $headless->schema($form, $site);
                        }
                    }

                    return $forms;
                },
            ],
        ];
    }

    /**
     * The mutations, if the active schema may send any form (or always, without the check).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function mutations(bool $checkToken = true): array
    {
        if ($checkToken && self::allowed(self::SUBMIT) === []) {
            return [];
        }

        return [
            'quickFormsStart' => [
                'type' => Type::nonNull(Types::start()),
                'description' => 'Starts a form: a start token for one submit, how long to wait at least, and the proof of work to solve.',
                'args' => [
                    'form' => ['type' => Type::nonNull(Type::string()), 'description' => 'The form’s handle or UID.'],
                ],
                'resolve' => static fn(mixed $root, array $arguments): array => Plugin::getInstance()->getHeadless()->start(self::sendable($arguments['form'])),
            ],
            'quickFormsSubmit' => [
                'type' => Type::nonNull(Types::result()),
                'description' => 'Sends a form’s answers. Needs the token from `quickFormsStart`, or the answer to the form’s captcha; the answers pass the same checks as a post from a page.',
                'args' => [
                    'form' => ['type' => Type::nonNull(Type::string()), 'description' => 'The form’s handle or UID.'],
                    'answers' => ['type' => Type::nonNull(Type::string()), 'description' => 'The answers as a JSON object, by field handle.'],
                    'token' => ['type' => Type::string(), 'description' => 'The token from `quickFormsStart`.'],
                    'proof' => ['type' => Type::string(), 'description' => 'The solved proof of work, for forms that ask for one.'],
                    'captcha' => ['type' => Type::string(), 'description' => 'The captcha’s answer, for forms with a captcha.'],
                    'site' => ['type' => Type::string(), 'description' => 'The handle of the site the form is sent from; the current site by default.'],
                ],
                'resolve' => static function(mixed $root, array $arguments): array {
                    $form = self::sendable($arguments['form']);
                    $answers = json_decode((string)$arguments['answers'], true);
                    if (!is_array($answers) || array_is_list($answers) && $answers !== []) {
                        throw new UserError(Craft::t('quick-forms', 'The answers must be a JSON object, by field handle.'));
                    }
                    [$status, $body] = Plugin::getInstance()->getHeadless()->submit($form, $answers, [
                        'token' => $arguments['token'] ?? null,
                        'captcha' => $arguments['captcha'] ?? null,
                        'proof' => $arguments['proof'] ?? null,
                    ], self::site($arguments['site'] ?? null));
                    if ($status === 400) {
                        throw new UserError((string)$body['message']);
                    }

                    return [
                        'success' => Headless::succeeded($body),
                        'message' => $body['message'] ?? null,
                        'redirect' => $body['redirect'] ?? null,
                        'errors' => Headless::errorList($body),
                        'results' => $body['results'] ?? null,
                    ];
                },
            ],
        ];
    }

    /**
     * The UIDs of the forms the active schema allows an action on.
     *
     * @return string[]
     */
    public static function allowed(string $action): array
    {
        return GqlHelper::extractAllowedEntitiesFromSchema($action)[self::PREFIX] ?? [];
    }

    private static function may(Form $form, string $action): bool
    {
        return GqlHelper::canSchema(self::PREFIX . ".$form->uid", $action);
    }

    private static function formFor(string $reference, string $action): ?Form
    {
        $form = Plugin::getInstance()->getHeadless()->form($reference);

        return $form !== null && self::may($form, $action) ? $form : null;
    }

    private static function sendable(string $reference): Form
    {
        return self::formFor($reference, self::SUBMIT)
            ?? throw new UserError(Craft::t('quick-forms', 'This form isn’t available.'));
    }

    private static function site(mixed $handle): \craft\models\Site
    {
        return Plugin::getInstance()->getHeadless()->site($handle)
            ?? throw new UserError(Craft::t('quick-forms', 'There’s no such site.'));
    }
}
