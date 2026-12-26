<?php

namespace wedevstudios\quickforms\elements\actions;

use Craft;
use craft\elements\User;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\Plugin;

/**
 * Moves the selected submissions to one status. One action per status the user may set.
 */
class ChangeStatus extends InboxAction
{
    public ?string $statusUid = null;

    public function getTriggerLabel(): string
    {
        $status = Plugin::getInstance()->getStatuses()->get($this->statusUid);

        return Craft::t('quick-forms', 'Mark as “{status}”', ['status' => Craft::t('site', $status['name'] ?? '')]);
    }

    protected function perform(Submission $submission, User $user): bool
    {
        $inbox = Plugin::getInstance()->getInbox();
        if ($this->statusUid === null || !$inbox->canSetStatus($submission, $this->statusUid, $user)) {
            return false;
        }
        $inbox->setStatus($submission, $this->statusUid, $user);

        return true;
    }

    protected function message(int $done, int $refused): string
    {
        return $refused === 0
            ? Craft::t('quick-forms', 'Status changed.')
            : Craft::t('quick-forms', '{done, plural, =1{One submission} other{# submissions}} changed. {refused, plural, =1{One} other{#}} couldn’t be: moving into or out of a restricted status needs its own permission.', ['done' => $done, 'refused' => $refused]);
    }
}
