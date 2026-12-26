<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use craft\elements\User;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Registers a user from the answers, pending until they activate their account with Craft's own activation email,
 * in the groups chosen. Never an admin, never with a password from the form, and an address that already has an
 * account is left alone. Only admins may add or change it.
 */
final class RegisterUser extends Provider
{
    public function handle(): string
    {
        return 'user';
    }

    public function name(): string
    {
        return Craft::t('quick-forms', 'Register a user');
    }

    public function group(): string
    {
        return self::ELEMENTS;
    }

    public function adminOnly(): bool
    {
        return true;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'this site');
    }

    public function settings(): array
    {
        return [
            ['key' => 'groups', 'label' => Craft::t('quick-forms', 'User groups'), 'kind' => self::TEXT, 'pattern' => '/^[0-9a-f-]{36}(\s*,\s*[0-9a-f-]{36})*$/', 'source' => 'userGroups'],
            ['key' => 'activate', 'label' => Craft::t('quick-forms', 'Send Craft’s activation email'), 'kind' => self::BOOL, 'default' => true],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'username', 'label' => Craft::t('quick-forms', 'Username')],
            ['key' => 'firstName', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'lastName', 'label' => Craft::t('quick-forms', 'Last name')],
        ];
    }

    public function checkSettings(array $settings): array
    {
        foreach (self::items((string)($settings['groups'] ?? '')) as $uid) {
            if (Craft::$app->getUserGroups()->getGroupByUid($uid) === null) {
                return ['groups' => Craft::t('quick-forms', 'One of the user groups doesn’t exist.')];
            }
        }

        return [];
    }

    public function send(Call $call): Outcome
    {
        if (isset($call->progress['userId'])) {
            return Outcome::ok(Craft::t('quick-forms', 'Already registered'));
        }
        $email = trim($call->field('email'));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return Outcome::fail(Craft::t('quick-forms', 'There’s no valid email address to register.'));
        }
        if (User::find()->email($email)->status(null)->exists()) {
            return Outcome::ok(Craft::t('quick-forms', 'This address already has an account; nothing was changed.'));
        }
        $user = new User();
        $user->email = $email;
        $user->username = $call->field('username') !== '' ? $call->field('username') : $email;
        $user->firstName = $call->field('firstName') !== '' ? $call->field('firstName') : null;
        $user->lastName = $call->field('lastName') !== '' ? $call->field('lastName') : null;
        $user->pending = true;
        $user->admin = false;
        $layout = $user->getFieldLayout();
        foreach ($call->otherFields(['email', 'username', 'firstName', 'lastName']) as $handle => $value) {
            if ($layout?->getFieldByHandle((string)$handle) === null) {
                return Outcome::fail(Craft::t('quick-forms', 'Users have no field “{handle}”.', ['handle' => $handle]));
            }
            $user->setFieldValue((string)$handle, $value);
        }
        if (!Craft::$app->getElements()->saveElement($user)) {
            return Outcome::fail(Craft::t('quick-forms', 'The user wasn’t saved: {errors}', ['errors' => implode(' ', $user->getFirstErrors())]));
        }
        $call->progress['userId'] = (int)$user->id;
        $groups = [];
        foreach (self::items($call->setting('groups')) as $uid) {
            $group = Craft::$app->getUserGroups()->getGroupByUid($uid);
            if ($group !== null) {
                $groups[] = (int)$group->id;
            }
        }
        if ($groups !== []) {
            Craft::$app->getUsers()->assignUserToGroups((int)$user->id, $groups);
        }
        if ($call->setting('activate') !== '') {
            Compat::sendActivationEmail($user);

            return Outcome::ok(Craft::t('quick-forms', 'User registered; activation email sent'));
        }

        return Outcome::ok(Craft::t('quick-forms', 'User registered, pending'));
    }
}
