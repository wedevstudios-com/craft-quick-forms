<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;

/**
 * Form health for people who look after the site: the checks shown after an upgrade, how to set up the scheduler,
 * the sender's domain, and the incidents of the last month.
 */
class HealthController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::MANAGE_SETTINGS),
            'run' => Access::change(Permissions::MANAGE_SETTINGS),
        ];
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $health = $plugin->getHealth();
        $health->checkScheduler();
        $checks = $health->checks();
        // Opening the screen is seeing this version's checks.
        $health->checksSeen();
        $from = Compat::mailFrom(Craft::$app->getSites()->getPrimarySite()->id);

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Form health'))
            ->selectedSubnavItem('overview')
            ->addCrumb(Craft::t('quick-forms', 'Overview'), 'quick-forms/overview')
            ->contentTemplate('quick-forms/_overview/health', [
                'checks' => $checks,
                'version' => $plugin->getVersion(),
                'ranAt' => $health->schedulerRanAt(),
                'isCraft6' => Compat::isCraft6(),
                'sender' => $from['email'] !== '' ? $plugin->getSenderCheck()->check($from['email']) : null,
                'history' => $health->history(),
            ]);
    }

    /**
     * Runs every check now, the slow ones too.
     */
    public function actionRun(): ?\yii\web\Response
    {
        $opened = Plugin::getInstance()->getHealth()->check(true);

        return $this->asSuccess(
            Craft::t('quick-forms', '{num, plural, =0{Checked. Nothing new needs attention.} =1{Checked. One new thing needs attention.} other{Checked. # new things need attention.}}', ['num' => count($opened)]),
            ['opened' => count($opened)],
            UrlHelper::cpUrl('quick-forms/health'),
        );
    }
}
