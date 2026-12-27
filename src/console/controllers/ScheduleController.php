<?php

namespace wedevstudios\quickforms\console\controllers;

use craft\console\Controller;
use wedevstudios\quickforms\Plugin;
use yii\console\ExitCode;

/**
 * The plugin's scheduled work. Craft 6 runs it from its own scheduler; on Craft 5, run it from cron every five
 * minutes: `*\/5 * * * * php craft quick-forms/schedule`.
 */
class ScheduleController extends Controller
{
    /**
     * Sends emails whose job was lost, marks stuck ones, sends the daily digest, asks payment providers about
     * payments still waiting, and cleans up what has expired.
     */
    public function actionIndex(): int
    {
        foreach (Plugin::getInstance()->runScheduled() as $what => $count) {
            $this->stdout("$what: $count\n");
        }

        return ExitCode::OK;
    }
}
