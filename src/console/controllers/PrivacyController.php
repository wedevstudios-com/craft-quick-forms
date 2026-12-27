<?php

namespace wedevstudios\quickforms\console\controllers;

use craft\console\Controller;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Encryption;
use yii\console\ExitCode;

/**
 * The key for encrypted fields.
 *
 *   php craft quick-forms/privacy/new-key     A new key, for the environment variable
 *   php craft quick-forms/privacy/rotate-key  Everything written with an earlier key, written again with the current one
 *
 * To change the key: put the current key in `QF_ENCRYPTION_KEY_PREVIOUS` and a new one in `QF_ENCRYPTION_KEY`, run
 * `rotate-key`, and once it says nothing is left unreadable, remove the previous key.
 */
class PrivacyController extends Controller
{
    public function actionNewKey(): int
    {
        $this->stdout(Encryption::newKey() . "\n");

        return ExitCode::OK;
    }

    public function actionRotateKey(): int
    {
        $encryption = Plugin::getInstance()->getEncryption();
        $problem = $encryption->problem();
        if ($problem !== null) {
            $this->stderr("$problem\n");

            return ExitCode::CONFIG;
        }
        $done = $encryption->rotate();
        $this->stdout("Rows written again: {$done['rows']}\nValues written again: {$done['values']}\n");
        if ($done['unreadable'] > 0) {
            $this->stderr("Values whose key isn't set, left as they are: {$done['unreadable']}\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout("Nothing is left with an earlier key.\n");

        return ExitCode::OK;
    }
}
