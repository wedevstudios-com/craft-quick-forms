<?php

namespace wedevstudios\quickforms\compat\craft6;

use craft\elements\User;
use CraftCms\Cms\Support\Facades\Users as UsersFacade;

/**
 * Craft 6 only: the account emails Craft sends itself.
 */
final class Users
{
    /**
     * Craft's activation email, which lets a new user without a password choose one. (The adapter's
     * `sendActivationEmail()` sends the email verification instead.)
     */
    public static function sendActivationEmail(User $user): void
    {
        UsersFacade::sendActivationEmail($user);
    }
}
