<?php

namespace wedevstudios\quickforms\elements\actions;

use Craft;
use craft\base\ElementAction;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use wedevstudios\quickforms\elements\Submission;

/**
 * An index action on submissions that the signed-in user performs, one submission at a time, so each one's
 * permissions are checked. It never runs in the queue: Craft 6 would run it there without a user.
 */
abstract class InboxAction extends ElementAction
{
    public function supportsQueue(): bool
    {
        return false;
    }

    public function performAction(ElementQueryInterface $query): bool
    {
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user instanceof User) {
            return false;
        }
        $done = 0;
        $refused = 0;
        foreach ($query->status(null)->all() as $submission) {
            if ($submission instanceof Submission && $this->perform($submission, $user)) {
                $done++;
            } else {
                $refused++;
            }
        }
        $this->setMessage($this->message($done, $refused));

        return $done > 0 || $refused === 0;
    }

    /**
     * @return bool Whether it was done
     */
    abstract protected function perform(Submission $submission, User $user): bool;

    abstract protected function message(int $done, int $refused): string;
}
