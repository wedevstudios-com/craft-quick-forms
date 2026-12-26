<?php

namespace wedevstudios\quickforms\elements\actions;

use Craft;
use craft\elements\User;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\Plugin;

/**
 * Assigns the selected submissions to the user, or to no one.
 */
class Assign extends InboxAction
{
    public bool $toMe = true;

    public function getTriggerLabel(): string
    {
        return $this->toMe ? Craft::t('quick-forms', 'Assign to me') : Craft::t('quick-forms', 'Unassign');
    }

    protected function perform(Submission $submission, User $user): bool
    {
        $assigneeId = $this->toMe ? (int)$user->id : null;
        if ($submission->assigneeId === $assigneeId) {
            return true;
        }

        return Plugin::getInstance()->getInbox()->assign($submission, $assigneeId, $user);
    }

    protected function message(int $done, int $refused): string
    {
        return $refused === 0
            ? ($this->toMe ? Craft::t('quick-forms', 'Assigned to you.') : Craft::t('quick-forms', 'Unassigned.'))
            : Craft::t('quick-forms', '{refused, plural, =1{One submission} other{# submissions}} couldn’t be changed.', ['refused' => $refused]);
    }
}
