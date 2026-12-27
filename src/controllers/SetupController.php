<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\Html;
use craft\web\Response;
use Throwable;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\importers\DatabaseSource;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The setup: five short steps that open once after installing, for people who may change the settings. Each says
 * what a site needs for its forms and where that's changed; the volume for uploads is chosen in it, and a test email
 * sent from it. Nothing in it is needed: every step can be skipped and found again in the settings or form health.
 */
class SetupController extends BaseController
{
    /** The version whose setup was opened, kept so it opens by itself only once. */
    public const STATE_SEEN = 'setupSeen';

    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::MANAGE_SETTINGS),
            'test-email' => Access::change(Permissions::MANAGE_SETTINGS),
        ];
    }

    /**
     * The steps, in order, by their name in the URL.
     *
     * @return array<string, string>
     */
    public static function steps(): array
    {
        return [
            'uploads' => Craft::t('quick-forms', 'Files'),
            'email' => Craft::t('quick-forms', 'Email'),
            'scheduler' => Craft::t('quick-forms', 'Scheduler'),
            'import' => Craft::t('quick-forms', 'Other form plugins'),
            'form' => Craft::t('quick-forms', 'Your first form'),
        ];
    }

    /**
     * Whether the setup should open by itself: nobody who may change the settings has opened it yet.
     */
    public static function pending(): bool
    {
        return Permissions::can(Permissions::MANAGE_SETTINGS) && Plugin::getInstance()->getHealth()->state(self::STATE_SEEN) === null;
    }

    public function actionIndex(string $step = ''): Response
    {
        $plugin = Plugin::getInstance();
        $steps = self::steps();
        $step = $step !== '' ? $step : (string)array_key_first($steps);
        if (!isset($steps[$step])) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That step doesn’t exist.'));
        }
        $names = array_keys($steps);
        $at = (int)array_search($step, $names, true);
        $plugin->getHealth()->setState(self::STATE_SEEN, $plugin->getVersion());

        $screen = $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Set up Quick Forms'))
            ->selectedSubnavItem('overview');
        if (Permissions::can(Permissions::VIEW_FORMS)) {
            $screen->addCrumb(Craft::t('quick-forms', 'Overview'), 'quick-forms/overview');
        }

        return $screen
            ->contentTemplate("quick-forms/_setup/$step", [
                'steps' => $steps,
                'step' => $step,
                'number' => $at + 1,
                'previous' => $names[$at - 1] ?? null,
                'next' => $names[$at + 1] ?? null,
                ...$this->variables($step),
            ]);
    }

    /**
     * Sends a short email to the person, from the site's sender, to show emails leave the site.
     */
    public function actionTestEmail(): ?YiiResponse
    {
        $user = $this->user();
        $site = Craft::$app->getSites()->getPrimarySite();
        $from = Compat::mailFrom($site->id);
        if ($from['email'] === '') {
            return $this->asFailure(Craft::t('quick-forms', 'The site has no address to send email from. Set one in Settings → Email.'));
        }
        $text = Craft::t('quick-forms', 'This email shows that {site} can send the emails of its forms. Nothing needs doing.', ['site' => $site->getName()]);
        try {
            Compat::sendEmail([
                'siteId' => $site->id,
                'from' => [$from['email'] => $from['name']],
                'to' => [(string)$user->email],
                'replyTo' => null,
                'subject' => Craft::t('quick-forms', 'A test email from Quick Forms'),
                'html' => '<p>' . Html::encode($text) . '</p>',
                'text' => $text,
                'attachments' => [],
            ]);
        } catch (Throwable $e) {
            // What the mailer says can name its server: it's for the logs.
            Craft::error('The setup’s test email failed: ' . $e->getMessage(), __METHOD__);

            return $this->asFailure(Craft::t('quick-forms', 'The email couldn’t be sent. Why is in Craft’s logs.'));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Sent to {email}. If it hasn’t arrived in a few minutes, look in the spam folder, then at the sender’s domain.', ['email' => (string)$user->email]));
    }

    /**
     * What a step shows.
     *
     * @return array<string, mixed>
     */
    private function variables(string $step): array
    {
        $plugin = Plugin::getInstance();

        return match ($step) {
            'uploads' => [
                'volumes' => SettingsController::volumes(),
                'chosen' => $plugin->getSettings()->uploadVolume,
                'readOnly' => !$this->allowsAdminChanges(),
            ],
            'email' => (function() use ($plugin): array {
                $from = Compat::mailFrom(Craft::$app->getSites()->getPrimarySite()->id);

                return [
                    'from' => $from,
                    'sender' => $from['email'] !== '' ? $plugin->getSenderCheck()->check($from['email']) : null,
                    'email' => (string)$this->user()->email,
                    'isAdmin' => (bool)$this->user()->admin,
                ];
            }
            )(),
            'scheduler' => [
                'ranAt' => $plugin->getHealth()->schedulerRanAt(),
                'isCraft6' => Compat::isCraft6(),
            ],
            'import' => [
                'found' => $this->otherPlugins(),
                'canImport' => (bool)$this->user()->admin,
            ],
            'form' => [
                'starters' => $plugin->getStarters()->all(),
                'canCreate' => Permissions::can(Permissions::CREATE_FORMS),
            ],
            default => [],
        };
    }

    /**
     * The form plugins whose data is in the database, with how many forms each has.
     *
     * @return list<array{name: string, forms: int}>
     */
    private function otherPlugins(): array
    {
        $source = new DatabaseSource();
        $found = [];
        foreach (Plugin::getInstance()->getImporters()->all() as $importer) {
            if ($importer->isPresent($source)) {
                $found[] = ['name' => $importer->name(), 'forms' => count($importer->forms($source))];
            }
        }

        return $found;
    }
}
