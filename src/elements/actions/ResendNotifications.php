<?php

namespace wedevstudios\quickforms\elements\actions;

use Craft;
use craft\elements\User;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\Plugin;

/**
 * Sends the selected submissions' notifications again, as they went the last time.
 */
class ResendNotifications extends InboxAction
{
    private int $emails = 0;

    public function getTriggerLabel(): string
    {
        return Craft::t('quick-forms', 'Send notifications again');
    }

    public function getConfirmationMessage(): ?string
    {
        return Craft::t('quick-forms', 'Send the selected submissions’ notifications again, to the same people?');
    }

    protected function perform(Submission $submission, User $user): bool
    {
        $count = Plugin::getInstance()->getInbox()->resendNotifications($submission, $user);
        $this->emails += $count;

        return $count > 0;
    }

    protected function message(int $done, int $refused): string
    {
        return Craft::t('quick-forms', '{count, plural, =0{No emails to send again.} =1{One email queued.} other{# emails queued.}}', ['count' => $this->emails]);
    }
}
