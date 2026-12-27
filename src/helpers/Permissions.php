<?php

namespace wedevstudios\quickforms\helpers;

use Craft;
use craft\elements\User;
use wedevstudios\quickforms\Plugin;

/**
 * Permission names used by Quick Forms, and their control-panel definitions.
 *
 * Craft stores permission names in lowercase, so every constant is lowercase. A nested permission also needs
 * the permissions it's nested under ({@see can()}), so taking a parent away takes its children too.
 */
final class Permissions
{
    public const VIEW_FORMS = 'quick-forms:viewforms';
    public const CREATE_FORMS = 'quick-forms:createforms';
    public const EDIT_FORMS = 'quick-forms:editforms';
    public const EDIT_ADVANCED = 'quick-forms:editadvanced';
    public const DELETE_FORMS = 'quick-forms:deleteforms';

    public const VIEW_SUBMISSIONS = 'quick-forms:viewsubmissions';
    public const EDIT_SUBMISSIONS = 'quick-forms:editsubmissions';
    public const DELETE_SUBMISSIONS = 'quick-forms:deletesubmissions';
    public const EXPORT_SUBMISSIONS = 'quick-forms:exportsubmissions';
    public const MANAGE_SPAM = 'quick-forms:managespam';

    /** The start of the permission each restricted status has: moving submissions into or out of it. */
    public const SET_STATUS_PREFIX = 'quick-forms:setstatus:';

    public const MANAGE_SETTINGS = 'quick-forms:managesettings';
    public const MANAGE_PRIVACY = 'quick-forms:manageprivacy';
    public const USE_AI = 'quick-forms:useai';

    /** @var array<string, string>|null Each nested permission's parent. */
    private static ?array $parents = null;

    private static ?string $parentsKey = null;

    /**
     * Permission tree for the control panel's user-permission screens.
     *
     * @return array<string, array{label: string, info?: string, warning?: string, nested?: array<string, mixed>}>
     */
    public static function definitions(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);

        return [
            self::VIEW_FORMS => [
                'label' => $t('View forms'),
                'nested' => [
                    self::CREATE_FORMS => ['label' => $t('Create forms')],
                    self::EDIT_FORMS => [
                        'label' => $t('Edit forms'),
                        'nested' => [
                            self::EDIT_ADVANCED => [
                                'label' => $t('Change advanced form settings'),
                                'info' => $t('Spam protection, privacy, integrations, payments, redirects and anything that sends data elsewhere.'),
                            ],
                        ],
                    ],
                    self::DELETE_FORMS => ['label' => $t('Delete forms')],
                ],
            ],
            self::VIEW_SUBMISSIONS => [
                'label' => $t('View submissions'),
                'nested' => [
                    self::EDIT_SUBMISSIONS => array_filter([
                        'label' => $t('Edit submissions, notes and statuses'),
                        'nested' => self::statusPermissions() ?: null,
                    ]),
                    self::DELETE_SUBMISSIONS => ['label' => $t('Delete submissions')],
                    self::EXPORT_SUBMISSIONS => ['label' => $t('Export submissions')],
                    self::MANAGE_SPAM => ['label' => $t('Review the spam folder')],
                ],
            ],
            self::USE_AI => [
                'label' => $t('Use AI'),
                'info' => $t('Drafting and changing forms from a description, translating them, and summarizing answers, with the other permissions each needs, once an admin has turned AI on.'),
            ],
            self::MANAGE_SETTINGS => [
                'label' => $t('Manage Quick Forms settings'),
                'nested' => [
                    self::MANAGE_PRIVACY => [
                        'label' => $t('Search, export and erase personal data'),
                        'warning' => $t('This includes every submission of every form.'),
                    ],
                ],
            ],
        ];
    }

    /**
     * The permission to move submissions into or out of a status, or null when anyone who may edit submissions may.
     */
    public static function setStatus(string $statusUid): string
    {
        return self::SET_STATUS_PREFIX . strtolower($statusUid);
    }

    /**
     * One permission for each restricted status.
     *
     * @return array<string, array{label: string}>
     */
    private static function statusPermissions(): array
    {
        $permissions = [];
        foreach (Plugin::getInstance()?->getStatuses()->all() ?? [] as $status) {
            if ($status['restricted']) {
                $permissions[self::setStatus($status['uid'])] = [
                    'label' => Craft::t('quick-forms', 'Move submissions into and out of “{status}”', ['status' => Craft::t('site', $status['name'])]),
                ];
            }
        }

        return $permissions;
    }

    /**
     * Every permission the plugin defines.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return array_keys(self::parents());
    }

    /**
     * Whether a user (the signed-in user by default) holds a permission and every permission it's nested under.
     * Admins hold them all.
     */
    public static function can(string $permission, ?User $user = null): bool
    {
        $user ??= Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return false;
        }
        $parents = self::parents();
        // A status's permission, whether or not the status is restricted now, sits under editing submissions.
        if (str_starts_with($permission, self::SET_STATUS_PREFIX) && !isset($parents[$permission])) {
            $parents[$permission] = self::EDIT_SUBMISSIONS;
        }
        for ($name = $permission; $name !== ''; $name = $parents[$name] ?? '') {
            if (!$user->can($name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string> Each permission's parent, or '' at the top
     */
    private static function parents(): array
    {
        // Statuses can change during a request (saved in settings, or by a test), and with them the tree.
        $restricted = array_filter(Plugin::getInstance()?->getStatuses()->all() ?? [], static fn(array $status): bool => $status['restricted']);
        $key = implode(',', array_keys($restricted));
        if (self::$parents === null || self::$parentsKey !== $key) {
            self::$parentsKey = $key;
            self::$parents = [];
            $walk = static function(array $tree, string $parent) use (&$walk): void {
                foreach ($tree as $name => $definition) {
                    self::$parents[$name] = $parent;
                    $walk($definition['nested'] ?? [], $name);
                }
            };
            $walk(self::definitions(), '');
        }

        return self::$parents;
    }
}
