<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;

/**
 * The section's overview: what needs attention, and how the forms did this week. People who may not see
 * submissions get the list of forms without its figures.
 */
class OverviewController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::VIEW_FORMS),
        ];
    }

    public function actionIndex(): Response
    {
        $health = Plugin::getInstance()->getHealth();
        // A scheduler that doesn't run can't say so itself.
        $health->checkScheduler();
        $figures = Plugin::getInstance()->getOverview()->figures();
        $seesFigures = Permissions::can(Permissions::VIEW_SUBMISSIONS);

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Overview'))
            ->selectedSubnavItem('overview')
            ->contentTemplate('quick-forms/_overview/index', [
                'attention' => $health->open(),
                'figures' => $figures,
                'seesFigures' => $seesFigures,
                'checksPending' => Permissions::can(Permissions::MANAGE_SETTINGS) && $health->checksPending(),
                'setupPending' => SetupController::pending(),
                'canSpam' => Permissions::can(Permissions::MANAGE_SPAM),
                'canSettings' => Permissions::can(Permissions::MANAGE_SETTINGS),
                'days' => \wedevstudios\quickforms\services\Overview::DAYS,
            ]);
    }
}
