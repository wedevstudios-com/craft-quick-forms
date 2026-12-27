<?php

namespace wedevstudios\quickforms\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Health;
use yii\console\ExitCode;

/**
 * Form health from the command line, for monitoring and deploy scripts. Each command exits with an error when
 * something needs attention, so a monitor can watch it.
 */
class HealthController extends Controller
{
    /**
     * @var string|null The handle of the site to show the form on; the primary site when it's left out.
     */
    public ?string $site = null;

    public function options($actionID): array
    {
        return [...parent::options($actionID), ...($actionID === 'test-submit' ? ['site'] : [])];
    }

    /**
     * Runs the alert checks and the checks shown after an upgrade, and lists what needs attention: the checks that
     * fail and the open alerts.
     */
    public function actionCheck(): int
    {
        $health = Plugin::getInstance()->getHealth();
        $health->check(true);
        $problems = 0;
        foreach ($health->checks() as $check) {
            if ($check['ok'] === false) {
                $problems++;
                $this->stdout('✗ ', Console::FG_RED);
                $this->stdout("{$check['name']}: {$check['text']}\n");
            } else {
                $this->stdout('✓ ', Console::FG_GREEN);
                $this->stdout("{$check['name']}\n");
            }
        }

        foreach ($health->open(true) as $item) {
            // The checks above cover these.
            if (in_array($item['kind'], [Health::KIND_SCHEDULER, Health::KIND_SENDER], true)) {
                continue;
            }
            $problems++;
            $this->stdout('✗ ', Console::FG_RED);
            $this->stdout("{$item['title']}: {$item['text']}\n");
        }

        return $this->report($problems);
    }

    /**
     * Shows a form, checks sample answers against it without sending anything, and lists what needs attention.
     *
     * @param string $handle The form's handle
     */
    public function actionTestSubmit(string $handle): int
    {
        $plugin = Plugin::getInstance();
        $form = $plugin->getForms()->getByHandle($handle);
        if ($form === null) {
            $this->stderr("No form has the handle “{$handle}”.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $site = $this->site !== null ? Craft::$app->getSites()->getSiteByHandle($this->site) : Craft::$app->getSites()->getPrimarySite();
        if ($site === null) {
            $this->stderr("No site has the handle “{$this->site}”.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $problems = 0;
        if ($form->status !== 'enabled') {
            $problems++;
            $this->stdout("✗ The form is off.\n", Console::FG_RED);
        }

        try {
            $html = Compat::withSite($site, fn(): string => $plugin->getRenderer()->html($form, ['includeJs' => false, 'includeCss' => false]));
            $this->stdout('✓ ', Console::FG_GREEN);
            $this->stdout(sprintf("It shows (%d characters of HTML).\n", strlen($html)));
        } catch (\Throwable $e) {
            $problems++;
            $this->stdout("✗ It can’t be shown: {$e->getMessage()}\n", Console::FG_RED);
        }

        $byHandle = [];
        $documents = $plugin->getDocuments();
        foreach ($plugin->getBuilder()->sampleValues($form->document) as $uid => $value) {
            $field = $documents->fieldsOf($form->document)[$uid] ?? null;
            if ($field !== null) {
                $byHandle[$field['handle']] = $value;
            }
        }
        $result = $plugin->getSubmit()->dryRun($form, $byHandle, $site);
        $errors = (array)$result['errors'];
        if ($errors === [] && $result['submit']) {
            $this->stdout('✓ ', Console::FG_GREEN);
            $this->stdout("Sample answers pass its rules. Nothing was stored or sent.\n");
        } elseif (!$result['submit']) {
            $problems++;
            $this->stdout("✗ Its rules don’t let it be sent with sample answers.\n", Console::FG_RED);
        } else {
            // Sample answers can't match every rule (a pattern, an exact number): a warning, not a failure.
            $this->stdout("! Sample answers don’t pass every rule, which can be the samples’ fault:\n", Console::FG_YELLOW);
            foreach ($errors as $fieldHandle => $error) {
                $this->stdout("    {$fieldHandle}: " . implode(' ', array_map('strval', (array)$error)) . "\n");
            }
        }

        foreach ($plugin->getHealth()->open(true) as $item) {
            if ($item['formId'] === null || $item['formId'] === $form->id) {
                $problems++;
                $this->stdout("✗ {$item['title']}\n", Console::FG_RED);
            }
        }

        return $this->report($problems);
    }

    private function report(int $problems): int
    {
        if ($problems === 0) {
            $this->stdout("Nothing needs attention.\n", Console::FG_GREEN);

            return ExitCode::OK;
        }
        $this->stdout(sprintf("%d %s attention.\n", $problems, $problems === 1 ? 'thing needs' : 'things need'), Console::FG_RED);

        return ExitCode::UNSPECIFIED_ERROR;
    }
}
