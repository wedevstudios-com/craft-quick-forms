<?php

namespace wedevstudios\quickforms;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\console\Application as ConsoleApplication;
use craft\events\ConfigEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\services\Gc;
use craft\services\ProjectConfig;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\ClassEvents;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Settings;
use wedevstudios\quickforms\services\Documents;
use wedevstudios\quickforms\services\EmailLayouts;
use wedevstudios\quickforms\services\FieldTypes;
use wedevstudios\quickforms\services\FormFiles;
use wedevstudios\quickforms\services\Forms;
use wedevstudios\quickforms\services\Placeholders;
use wedevstudios\quickforms\services\Statuses;
use wedevstudios\quickforms\services\Translations;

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
                'documents' => Documents::class,
                'emailLayouts' => EmailLayouts::class,
                'fieldTypes' => FieldTypes::class,
                'formFiles' => FormFiles::class,
                'forms' => Forms::class,
                'placeholders' => Placeholders::class,
                'statuses' => Statuses::class,
                'translations' => Translations::class,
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
        $this->registerCpRoutes();
        $this->registerProjectConfigHandlers();
        $this->registerGarbageCollection();
    }

    public function getDocuments(): Documents
    {
        return $this->get('documents');
    }

    public function getEmailLayouts(): EmailLayouts
    {
        return $this->get('emailLayouts');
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

    public function getPlaceholders(): Placeholders
    {
        return $this->get('placeholders');
    }

    public function getStatuses(): Statuses
    {
        return $this->get('statuses');
    }

    public function getTranslations(): Translations
    {
        return $this->get('translations');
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
        $item['url'] = reset($subnav)['url'];
        $item['subnav'] = $subnav;

        return $item;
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
            $items['forms'] = ['label' => Craft::t(self::HANDLE, 'Forms'), 'url' => 'quick-forms/forms'];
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
                $event->rules['quick-forms'] = 'quick-forms/forms/index';
                $event->rules['quick-forms/forms'] = 'quick-forms/forms/index';
                $event->rules['quick-forms/forms/trash'] = 'quick-forms/forms/trash';
                $event->rules['quick-forms/forms/new'] = 'quick-forms/forms/new';
                $event->rules['quick-forms/forms/<formId:\\d+>/versions'] = 'quick-forms/forms/versions';
                $event->rules['quick-forms/settings'] = 'quick-forms/settings/index';
            }
        );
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
        ClassEvents::on(Gc::class, Gc::EVENT_RUN, static function(): void {
            Compat::hardDelete(Table::FORMS);
        });
    }
}
