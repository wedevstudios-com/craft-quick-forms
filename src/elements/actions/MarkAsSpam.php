<?php

namespace wedevstudios\quickforms\elements\actions;

use Craft;
use craft\elements\User;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;

/**
 * Moves the selected submissions to the spam folder: their answers go there, and the submissions and their files
 * are deleted. "Not spam" in the folder brings the answers back as a new submission, without the files.
 */
class MarkAsSpam extends InboxAction
{
    public static function isDestructive(): bool
    {
        return true;
    }

    public function getTriggerLabel(): string
    {
        return Craft::t('quick-forms', 'Move to the spam folder');
    }

    public function getConfirmationMessage(): ?string
    {
        return Craft::t('quick-forms', 'Move the selected submissions to the spam folder? Their answers go there; the submissions, their files, notes and history are deleted.');
    }

    protected function perform(Submission $submission, User $user): bool
    {
        if (!Permissions::can(Permissions::MANAGE_SPAM, $user) || !Permissions::can(Permissions::DELETE_SUBMISSIONS, $user)) {
            return false;
        }

        return Plugin::getInstance()->getSpam()->demote($submission, $user) !== null;
    }

    protected function message(int $done, int $refused): string
    {
        return $refused === 0
            ? Craft::t('quick-forms', 'Moved to the spam folder.')
            : Craft::t('quick-forms', '{refused, plural, =1{One submission} other{# submissions}} couldn’t be moved: that needs permission to review the spam folder and to delete submissions.', ['refused' => $refused]);
    }
}
