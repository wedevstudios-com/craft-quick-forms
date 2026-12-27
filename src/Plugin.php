<?php

namespace wedevstudios\quickforms;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\console\Application as ConsoleApplication;
use craft\events\ConfigEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\services\Dashboard;
use craft\services\Elements;
use craft\services\Gc;
use craft\services\ProjectConfig;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use wedevstudios\quickforms\commerce\Cart;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\ClassEvents;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\mcp\Tools;
use wedevstudios\quickforms\models\Settings;
use wedevstudios\quickforms\services\Ai;
use wedevstudios\quickforms\services\Alerts;
use wedevstudios\quickforms\services\Builder;
use wedevstudios\quickforms\services\Deliveries;
use wedevstudios\quickforms\services\Documents;
use wedevstudios\quickforms\services\Drafts;
use wedevstudios\quickforms\services\EmailLayouts;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\services\Encryption;
use wedevstudios\quickforms\services\Exports;
use wedevstudios\quickforms\services\FieldTypes;
use wedevstudios\quickforms\services\FormFiles;
use wedevstudios\quickforms\services\Forms;
use wedevstudios\quickforms\services\Funnel;
use wedevstudios\quickforms\services\Headless;
use wedevstudios\quickforms\services\Health;
use wedevstudios\quickforms\services\Importers;
use wedevstudios\quickforms\services\Inbox;
use wedevstudios\quickforms\services\Integrations;
use wedevstudios\quickforms\services\Logic;
use wedevstudios\quickforms\services\Notifications;
use wedevstudios\quickforms\services\Overview;
use wedevstudios\quickforms\services\Payments;
use wedevstudios\quickforms\services\Pdfs;
use wedevstudios\quickforms\services\Placeholders;
use wedevstudios\quickforms\services\Privacy;
use wedevstudios\quickforms\services\Renderer;
use wedevstudios\quickforms\services\Results;
use wedevstudios\quickforms\services\Scanner;
use wedevstudios\quickforms\services\SenderCheck;
use wedevstudios\quickforms\services\Spam;
use wedevstudios\quickforms\services\Starters;
use wedevstudios\quickforms\services\Statuses;
use wedevstudios\quickforms\services\Submit;
use wedevstudios\quickforms\services\Themes;
use wedevstudios\quickforms\services\Tokens;
use wedevstudios\quickforms\services\TranslationFiles;
use wedevstudios\quickforms\services\Translations;
use wedevstudios\quickforms\services\Uploads;
use wedevstudios\quickforms\web\twig\Extension;
use wedevstudios\quickforms\web\twig\Variable;
use wedevstudios\quickforms\widgets\NeedsAttention;
use yii\base\Event;

/**
 * Quick Forms plugin.
 *
 * Accessible, cache-proof forms for Craft CMS.
 *
 * @method static Plugin getInstance()
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'quick-forms';

    /** Where the plugin keeps its settings structure in project config. */
    public const PROJECT_CONFIG_PATH = 'quickForms';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    /**
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return [
            'components' => [
                'alerts' => Alerts::class,
                'builder' => Builder::class,
                'documents' => Documents::class,
                'drafts' => Drafts::class,
                'emailLayouts' => EmailLayouts::class,
                'emails' => Emails::class,
                'encryption' => Encryption::class,
                'fieldTypes' => FieldTypes::class,
                'formFiles' => FormFiles::class,
                'funnel' => Funnel::class,
                'forms' => Forms::class,
                'inbox' => Inbox::class,
                'exports' => Exports::class,
                'integrations' => Integrations::class,
                'deliveries' => Deliveries::class,
                'logic' => Logic::class,
                'notifications' => Notifications::class,
                'payments' => Payments::class,
                'pdfs' => Pdfs::class,
                'placeholders' => Placeholders::class,
                'privacy' => Privacy::class,
                'renderer' => Renderer::class,
                'results' => Results::class,
                'headless' => Headless::class,
                'ai' => Ai::class,
                'health' => Health::class,
                'importers' => Importers::class,
                'cart' => Cart::class,
                'overview' => Overview::class,
                'translationFiles' => TranslationFiles::class,
                'scanner' => Scanner::class,
                'senderCheck' => SenderCheck::class,
                'spam' => Spam::class,
                'starters' => Starters::class,
                'statuses' => Statuses::class,
                'submit' => Submit::class,
                'themes' => Themes::class,
                'tokens' => Tokens::class,
                'translations' => Translations::class,
                'uploads' => Uploads::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();
        // A reinstall in the same process makes a new instance; its predecessor's handlers must go first.
        ClassEvents::detachAll();

        if (Craft::$app instanceof ConsoleApplication) {
            $this->controllerNamespace = 'wedevstudios\\quickforms\\console\\controllers';
        }

        $this->registerPermissions();
        ClassEvents::on(Dashboard::class, Dashboard::EVENT_REGISTER_WIDGET_TYPES, static function(RegisterComponentTypesEvent $event): void {
            $event->types[] = NeedsAttention::class;
        });
        Compat::registerMcpCapability(Tools::class, Tools::shows(...));
        Compat::registerAiTasks();
        $this->registerElementTypes();
        $this->registerCpRoutes();
        Compat::registerSiteRoutes();
        Compat::registerGql();
        $this->registerTemplates();
        $this->registerProjectConfigHandlers();
        $this->registerGarbageCollection();
        // Craft 6 runs the scheduler's work itself; Craft 5 sites run `php craft quick-forms/schedule` from cron.
        Compat::scheduleEveryFiveMinutes('quick-forms', static fn() => self::getInstance()->runScheduled());
    }

    /**
     * The work that runs every five minutes, by task, each with its own console command
     * (`php craft quick-forms/schedule/<task>`), in the order the scheduler runs them.
     *
     * @return array<string, string> Descriptions, by task
     */
    public function scheduledTasks(): array
    {
        return [
            'emails' => 'Sends emails whose job was lost, marks stuck ones as failed, and deletes old ones that belong to no submission.',
            'deliveries' => 'Sends integration deliveries whose job was lost, marks stuck ones as failed, and deletes old finished ones.',
            'payments' => 'Asks payment providers about payments that are still waiting.',
            'exports' => 'Runs scheduled exports, queues lost export jobs again, and deletes old exports with their files.',
            'digest' => 'Sends yesterday’s digest of new submissions, once a day, when the digest is on.',
            'retention' => 'Deletes submissions older than their form keeps them.',
            'cleanup' => 'Deletes expired spam, saved drafts, abandoned uploads and old AI usage counts.',
            'health' => 'Checks the plugin’s health and opens incidents for problems.',
        ];
    }

    /**
     * Runs one scheduled task now.
     *
     * @return array<string, int> What it did, as counts
     * @throws \InvalidArgumentException For a task that isn't one of {@see scheduledTasks()}
     */
    public function runScheduledTask(string $task): array
    {
        switch ($task) {
            case 'emails':
                $swept = $this->getEmails()->sweep();

                return ['emailsRequeued' => $swept['requeued'], 'emailsStuck' => $swept['stuck'], 'emailsDeleted' => $swept['deleted']];
            case 'deliveries':
                $swept = $this->getDeliveries()->sweep();

                return ['deliveriesRequeued' => $swept['requeued'], 'deliveriesStuck' => $swept['stuck'], 'deliveriesDeleted' => $swept['deleted']];
            case 'payments':
                $payments = $this->getPayments()->reconcile();

                return ['paymentsChecked' => $payments['checked'], 'paymentsPaid' => $payments['paid'], 'paymentsClosed' => $payments['closed']];
            case 'exports':
                return $this->getExports()->sweep() + ['exportsScheduled' => $this->getExports()->runScheduled()];
            case 'digest':
                return ['digest' => $this->getAlerts()->digest() !== null ? 1 : 0];
            case 'retention':
                return ['retentionDeleted' => $this->getPrivacy()->sweep()['submissions']];
            case 'cleanup':
                return [
                    'spam' => $this->getSpam()->deleteExpired(),
                    'drafts' => $this->getDrafts()->deleteExpired(),
                    'uploads' => $this->getUploads()->deleteAbandoned(),
                    'aiUsage' => $this->getAi()->purge(),
                ];
            case 'health':
                return ['incidentsOpened' => count($this->getHealth()->check())];
        }

        throw new \InvalidArgumentException("There's no scheduled task called “{$task}”.");
    }

    /**
     * Every scheduled task, in order: health last, so it sees what the rest did. The health screen counts this run
     * as the scheduler's, so a single task from the command line doesn't hide a scheduler that stopped.
     *
     * @return array<string, int>
     */
    public function runScheduled(): array
    {
        $this->getHealth()->schedulerRan();
        $counts = [];
        foreach (array_keys($this->scheduledTasks()) as $task) {
            $counts += $this->runScheduledTask($task);
        }

        return $counts;
    }

    public function getAlerts(): Alerts
    {
        return $this->get('alerts');
    }

    public function getExports(): Exports
    {
        return $this->get('exports');
    }

    public function getIntegrations(): Integrations
    {
        return $this->get('integrations');
    }

    public function getDeliveries(): Deliveries
    {
        return $this->get('deliveries');
    }

    public function getPayments(): Payments
    {
        return $this->get('payments');
    }

    public function getEncryption(): Encryption
    {
        return $this->get('encryption');
    }

    public function getPrivacy(): Privacy
    {
        return $this->get('privacy');
    }

    public function getResults(): Results
    {
        return $this->get('results');
    }

    public function getAi(): Ai
    {
        return $this->get('ai');
    }

    public function getHealth(): Health
    {
        return $this->get('health');
    }

    public function getImporters(): Importers
    {
        return $this->get('importers');
    }

    /** Craft Commerce, for the add-to-cart field. */
    public function getCart(): Cart
    {
        return $this->get('cart');
    }

    public function getOverview(): Overview
    {
        return $this->get('overview');
    }

    public function getHeadless(): Headless
    {
        return $this->get('headless');
    }

    public function getTranslationFiles(): TranslationFiles
    {
        return $this->get('translationFiles');
    }

    public function getBuilder(): Builder
    {
        return $this->get('builder');
    }

    public function getDocuments(): Documents
    {
        return $this->get('documents');
    }

    public function getDrafts(): Drafts
    {
        return $this->get('drafts');
    }

    public function getFunnel(): Funnel
    {
        return $this->get('funnel');
    }

    public function getEmailLayouts(): EmailLayouts
    {
        return $this->get('emailLayouts');
    }

    public function getEmails(): Emails
    {
        return $this->get('emails');
    }

    public function getInbox(): Inbox
    {
        return $this->get('inbox');
    }

    public function getFieldTypes(): FieldTypes
    {
        return $this->get('fieldTypes');
    }

    public function getFormFiles(): FormFiles
    {
        return $this->get('formFiles');
    }

    public function getForms(): Forms
    {
        return $this->get('forms');
    }

    public function getLogic(): Logic
    {
        return $this->get('logic');
    }

    public function getNotifications(): Notifications
    {
        return $this->get('notifications');
    }

    public function getPdfs(): Pdfs
    {
        return $this->get('pdfs');
    }

    public function getPlaceholders(): Placeholders
    {
        return $this->get('placeholders');
    }

    public function getRenderer(): Renderer
    {
        return $this->get('renderer');
    }

    public function getStarters(): Starters
    {
        return $this->get('starters');
    }

    public function getStatuses(): Statuses
    {
        return $this->get('statuses');
    }

    public function getScanner(): Scanner
    {
        return $this->get('scanner');
    }

    public function getSenderCheck(): SenderCheck
    {
        return $this->get('senderCheck');
    }

    public function getSpam(): Spam
    {
        return $this->get('spam');
    }

    public function getSubmit(): Submit
    {
        return $this->get('submit');
    }

    public function getThemes(): Themes
    {
        return $this->get('themes');
    }

    public function getTokens(): Tokens
    {
        return $this->get('tokens');
    }

    public function getTranslations(): Translations
    {
        return $this->get('translations');
    }

    public function getUploads(): Uploads
    {
        return $this->get('uploads');
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        if ($item === null) {
            return null;
        }
        $subnav = $this->cpSubnav();
        if ($subnav === []) {
            return null;
        }
        $item['label'] = Craft::t(self::HANDLE, 'Forms');
        // The section's own address, which sends people on to their first screen: Craft opens the section in the
        // sidebar only on screens under the item's address.
        $item['url'] = self::HANDLE;
        $item['subnav'] = $subnav;

        return $item;
    }

    /**
     * The address of the first of the section's screens the user may open, or null when there's none.
     */
    public function firstScreen(): ?string
    {
        $subnav = $this->cpSubnav();

        return $subnav === [] ? null : reset($subnav)['url'];
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('quick-forms/settings'));
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * Subnav items the current user may see.
     *
     * @return array<string, array{label: string, url: string}>
     */
    private function cpSubnav(): array
    {
        $items = [];
        if (Permissions::can(Permissions::VIEW_FORMS)) {
            $items['overview'] = ['label' => Craft::t(self::HANDLE, 'Overview'), 'url' => 'quick-forms/overview'];
            $items['forms'] = ['label' => Craft::t(self::HANDLE, 'Forms'), 'url' => 'quick-forms/forms'];
        }
        if (Permissions::can(Permissions::VIEW_SUBMISSIONS)) {
            $items['submissions'] = ['label' => Craft::t(self::HANDLE, 'Submissions'), 'url' => 'quick-forms/submissions'];
        }
        if (Permissions::can(Permissions::MANAGE_SPAM)) {
            $items['spam'] = ['label' => Craft::t(self::HANDLE, 'Spam folder'), 'url' => 'quick-forms/spam'];
        }
        if (Permissions::can(Permissions::VIEW_SUBMISSIONS)) {
            $items['emails'] = ['label' => Craft::t(self::HANDLE, 'Emails'), 'url' => 'quick-forms/emails'];
        }
        if (Permissions::can(Permissions::VIEW_SUBMISSIONS) && Permissions::can(Permissions::EXPORT_SUBMISSIONS)) {
            $items['exports'] = ['label' => Craft::t(self::HANDLE, 'Exports'), 'url' => 'quick-forms/exports'];
        }
        if (Permissions::can(Permissions::EDIT_FORMS) || Permissions::can(Permissions::VIEW_SUBMISSIONS)) {
            $items['integrations'] = ['label' => Craft::t(self::HANDLE, 'Integrations'), 'url' => 'quick-forms/integrations'];
        }
        if (Permissions::can(Permissions::MANAGE_PRIVACY)) {
            $items['privacy'] = ['label' => Craft::t(self::HANDLE, 'Privacy'), 'url' => 'quick-forms/privacy'];
        }
        if (Permissions::can(Permissions::MANAGE_SETTINGS)) {
            $items['settings'] = ['label' => Craft::t(self::HANDLE, 'Settings'), 'url' => 'quick-forms/settings'];
        }

        return $items;
    }

    private function registerPermissions(): void
    {
        ClassEvents::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            static function(RegisterUserPermissionsEvent $event): void {
                $event->permissions[] = [
                    'heading' => Craft::t(self::HANDLE, 'Quick Forms'),
                    'permissions' => Permissions::definitions(),
                ];
            }
        );
    }

    private function registerCpRoutes(): void
    {
        ClassEvents::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function(RegisterUrlRulesEvent $event): void {
                $event->rules['quick-forms'] = 'quick-forms/section/index';
                $event->rules['quick-forms/overview'] = 'quick-forms/overview/index';
                $event->rules['quick-forms/health'] = 'quick-forms/health/index';
                $event->rules['quick-forms/setup'] = 'quick-forms/setup/index';
                $event->rules['quick-forms/setup/<step:(uploads|email|scheduler|import|form)>'] = 'quick-forms/setup/index';
                $event->rules['quick-forms/spam'] = 'quick-forms/spam/index';
                $event->rules['quick-forms/forms'] = 'quick-forms/forms/index';
                $event->rules['quick-forms/forms/trash'] = 'quick-forms/forms/trash';
                $event->rules['quick-forms/forms/new'] = 'quick-forms/forms/new';
                $event->rules['quick-forms/forms/new-ai'] = 'quick-forms/ai/new';
                $event->rules['quick-forms/forms/<formId:\\d+>'] = 'quick-forms/builder/edit';
                $event->rules['quick-forms/forms/<formId:\\d+>/settings'] = 'quick-forms/forms/settings';
                $event->rules['quick-forms/forms/<formId:\\d+>/settings/<section:[a-z]+>'] = 'quick-forms/forms/settings';
                $event->rules['quick-forms/forms/<formId:\\d+>/versions'] = 'quick-forms/forms/versions';
                $event->rules['quick-forms/forms/<formId:\\d+>/notifications'] = 'quick-forms/builder/notifications';
                $event->rules['quick-forms/forms/<formId:\\d+>/integrations'] = 'quick-forms/builder/integrations';
                $event->rules['quick-forms/forms/<formId:\\d+>/results'] = 'quick-forms/results/index';
                $event->rules['quick-forms/forms/<formId:\\d+>/translations'] = 'quick-forms/translations/index';
                $event->rules['quick-forms/integrations'] = 'quick-forms/integrations/index';
                $event->rules['quick-forms/integrations/calls/<deliveryId:\\d+>'] = 'quick-forms/integrations/call';
                $event->rules['quick-forms/integrations/constant-contact'] = 'quick-forms/integrations/constant-contact';
                $event->rules['quick-forms/emails'] = 'quick-forms/emails/index';
                $event->rules['quick-forms/exports'] = 'quick-forms/exports/index';
                $event->rules['quick-forms/exports/new'] = 'quick-forms/exports/new';
                $event->rules['quick-forms/exports/<exportId:\\d+>/status'] = 'quick-forms/exports/status';
                $event->rules['quick-forms/exports/<exportId:\\d+>/download'] = 'quick-forms/exports/download';
                $event->rules['quick-forms/emails/<emailId:\\d+>'] = 'quick-forms/emails/view';
                $event->rules['quick-forms/settings/layouts'] = 'quick-forms/settings/layouts';
                $event->rules['quick-forms/settings/statuses'] = 'quick-forms/settings/statuses';
                $event->rules['quick-forms/settings/payments'] = 'quick-forms/settings/payments';
                $event->rules['quick-forms/settings/import'] = 'quick-forms/import/index';
                $event->rules['quick-forms/submissions'] = 'quick-forms/submissions/index';
                $event->rules['quick-forms/uploads/<uid:[0-9a-f-]{36}>'] = 'quick-forms/uploads/download';
                $event->rules['quick-forms/submissions/<submissionId:\\d+>/pdf'] = 'quick-forms/submissions/pdf';
                $event->rules['quick-forms/submissions/<submissionId:\\d+>'] = 'quick-forms/submissions/view';
                $event->rules['quick-forms/submissions/<submissionId:\\d+>/edit'] = 'quick-forms/submissions/edit';
                $event->rules['quick-forms/settings'] = 'quick-forms/settings/index';
                $event->rules['quick-forms/privacy'] = 'quick-forms/privacy/index';
            }
        );
    }

    private function registerElementTypes(): void
    {
        ClassEvents::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, static function(RegisterComponentTypesEvent $event): void {
            $event->types[] = Submission::class;
        });
        // A user's submissions keep no link to a deleted account, or go with it, as the privacy settings say. Which
        // they are is noted before the account goes, as a hard delete clears the link.
        ClassEvents::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, static function(Event $event): void {
            $element = $event->element ?? null;
            if ($element instanceof \craft\elements\User && $element->id !== null) {
                self::getInstance()->getPrivacy()->userDeleting((int)$element->id);
            }
        });
        ClassEvents::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, static function(Event $event): void {
            $element = $event->element ?? null;
            if ($element instanceof \craft\elements\User && $element->id !== null) {
                self::getInstance()->getPrivacy()->userDeleted((int)$element->id);
            }
        });
        // A form's source offers its answers as columns.
        Compat::registerSourceColumns(Submission::class, static fn(string $source): array => ($form = Submission::formOfSource($source)) !== null ? Submission::answerColumns($form) : []);
    }

    /**
     * The form templates under `_quick-forms/`, the `quickForms()` function and `craft.quickForms`.
     */
    private function registerTemplates(): void
    {
        Compat::registerTemplateRoot(Renderer::TEMPLATE_ROOT, $this->getBasePath() . '/templates/_front');
        // Twig takes an extension once per process, and the plugin can be installed again in the same one (tests).
        if (!Extension::$registered) {
            Extension::$registered = true;
            Compat::registerTwigExtension(new Extension());
        }
        ClassEvents::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function(Event $event): void {
            /** @var CraftVariable $variable */
            $variable = $event->sender;
            $variable->set('quickForms', Variable::class);
        });
    }

    private function registerProjectConfigHandlers(): void
    {
        // Resolve services when an event fires, not now, so handlers never hold a replaced instance.
        $statuses = static fn(ConfigEvent $event) => self::getInstance()->getStatuses()->handleChange($event);
        $layouts = static fn(ConfigEvent $event) => self::getInstance()->getEmailLayouts()->handleChange($event);
        Craft::$app->getProjectConfig()
            ->onAdd(Statuses::CONFIG_PATH . '.{uid}', $statuses)
            ->onUpdate(Statuses::CONFIG_PATH . '.{uid}', $statuses)
            ->onRemove(Statuses::CONFIG_PATH . '.{uid}', $statuses)
            ->onAdd(EmailLayouts::CONFIG_PATH . '.{uid}', $layouts)
            ->onUpdate(EmailLayouts::CONFIG_PATH . '.{uid}', $layouts)
            ->onRemove(EmailLayouts::CONFIG_PATH . '.{uid}', $layouts);

        // What the plugin keeps in project config is only there, so a rebuild carries it over as it is.
        ClassEvents::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, static function(RebuildConfigEvent $event): void {
            $config = Craft::$app->getProjectConfig()->get(self::PROJECT_CONFIG_PATH);
            if (is_array($config) && $config !== []) {
                $event->config[self::PROJECT_CONFIG_PATH] = $config;
            }
        });
    }

    private function registerGarbageCollection(): void
    {
        // Forms in the trash longer than `softDeleteDuration` go for good, with their versions and translations.
        // The spam folder keeps what it caught for `spamRetentionDays`; resume links and partial entries go when they
        // expire. Uploads whose form was never sent go once they expire, with their files.
        ClassEvents::on(Gc::class, Gc::EVENT_RUN, static function(): void {
            Compat::hardDelete(Table::FORMS);
            Plugin::getInstance()->getSpam()->deleteExpired();
            Plugin::getInstance()->getDrafts()->deleteExpired();
            while (Plugin::getInstance()->getUploads()->deleteAbandoned() === 500) {
                // Another batch.
            }
            // A site whose scheduler doesn't run still gets lost emails sent, later, and old exports deleted.
            Plugin::getInstance()->getEmails()->sweep();
            Plugin::getInstance()->getExports()->sweep();
            Plugin::getInstance()->getDeliveries()->sweep();
        });
    }
}
