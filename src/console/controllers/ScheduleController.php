<?php

namespace wedevstudios\quickforms\console\controllers;

use craft\console\Controller;
use wedevstudios\quickforms\Plugin;
use yii\console\ExitCode;

/**
 * The plugin's scheduled work. Craft 6 runs it from its own scheduler; on Craft 5, run it from cron every five
 * minutes: `*\/5 * * * * php craft quick-forms/schedule`. Each task has its own command too, to run one now or on
 * a schedule of its own.
 */
class ScheduleController extends Controller
{
    /**
     * Runs every scheduled task: emails, deliveries, payments, exports, the digest, retention, cleanup and health.
     */
    public function actionIndex(): int
    {
        return $this->report(Plugin::getInstance()->runScheduled());
    }

    /**
     * Sends emails whose job was lost, marks stuck ones as failed, and deletes old ones that belong to no submission.
     */
    public function actionEmails(): int
    {
        return $this->task('emails');
    }

    /**
     * Sends integration deliveries whose job was lost, marks stuck ones as failed, and deletes old finished ones.
     */
    public function actionDeliveries(): int
    {
        return $this->task('deliveries');
    }

    /**
     * Asks payment providers about payments that are still waiting.
     */
    public function actionPayments(): int
    {
        return $this->task('payments');
    }

    /**
     * Runs scheduled exports, queues lost export jobs again, and deletes old exports with their files.
     */
    public function actionExports(): int
    {
        return $this->task('exports');
    }

    /**
     * Sends yesterday’s digest of new submissions, once a day, when the digest is on.
     */
    public function actionDigest(): int
    {
        return $this->task('digest');
    }

    /**
     * Deletes submissions older than their form keeps them.
     */
    public function actionRetention(): int
    {
        return $this->task('retention');
    }

    /**
     * Deletes expired spam, saved drafts, abandoned uploads and old AI usage counts.
     */
    public function actionCleanup(): int
    {
        return $this->task('cleanup');
    }

    /**
     * Checks the plugin’s health and opens incidents for problems.
     */
    public function actionHealth(): int
    {
        return $this->task('health');
    }

    private function task(string $task): int
    {
        return $this->report(Plugin::getInstance()->runScheduledTask($task));
    }

    /**
     * @param array<string, int> $counts
     */
    private function report(array $counts): int
    {
        foreach ($counts as $what => $count) {
            $this->stdout("$what: $count\n");
        }

        return ExitCode::OK;
    }
}
