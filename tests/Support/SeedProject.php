<?php

namespace wedevstudios\quickforms\tests\Support;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\assets\AltField;
use craft\fieldlayoutelements\assets\AssetTitleField;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fieldlayoutelements\TitleField;
use craft\fields\Assets as AssetsField;
use craft\fields\PlainText;
use craft\fs\Local;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\models\UserGroup;
use craft\models\Volume;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use DateTime;
use ReflectionClass;
use RuntimeException;
use wedevstudios\quickforms\helpers\Compat;

/**
 * A realistic project for the tests and the development sites: three sites in two languages on two hosts, pages
 * where forms go, events and topics for choice fields, two user groups with a user each, a public image volume,
 * a private volume for uploads and, on Craft 5 with Commerce, a ticket product with two variants.
 *
 * Everything it makes has a handle or username that starts with `qf`.
 */
final class SeedProject
{
    public const SITE_DE = 'qfDe';
    public const SITE_UK = 'qfUk';

    public static function create(string $webPath, string $baseUrl = 'https://test.example.test/', string $ukBaseUrl = 'https://uk.example.test/'): void
    {
        if (Craft::$app->getSites()->getSiteByHandle(self::SITE_DE) !== null) {
            return;
        }

        self::sites($baseUrl, $ukBaseUrl);
        self::volumes($webPath, $baseUrl);
        self::fields();
        self::sections();
        if (!Compat::isCraft6()) {
            self::categories();
            if (self::hasCommerce()) {
                SeedProducts::structure();
            }
        }
        self::userGroups();
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
        self::content();
        if (self::hasCommerce()) {
            SeedProducts::content();
        }
    }

    public static function hasCommerce(): bool
    {
        return class_exists(\craft\commerce\Plugin::class) && \craft\commerce\Plugin::getInstance() !== null;
    }

    /**
     * An element the seeder made: `contact`, `careers`, `openDay`, `springWorkshop`, `autumnWorkshop`, `image`,
     * `alice`, `bob`, on Craft 5 `sales` and `support` (categories) and with Commerce `ticket`.
     */
    public static function element(string $key, string $site = 'default'): ElementInterface
    {
        $entries = [
            'contact' => ['qfPages', 'contact'],
            'careers' => ['qfPages', 'careers'],
            'openDay' => ['qfNews', 'open-day'],
            'springWorkshop' => ['qfEvents', 'spring-workshop'],
            'autumnWorkshop' => ['qfEvents', 'autumn-workshop'],
        ];
        $siteId = self::siteId($site);
        if (isset($entries[$key])) {
            [$section, $slug] = $entries[$key];
            // Slugs differ between sites, so find the entry on the primary site first.
            $id = Entry::find()->section($section)->slug($slug)->siteId(self::siteId('default'))->status(null)->ids()[0] ?? null;
            $element = $id !== null ? Entry::find()->id($id)->siteId($siteId)->status(null)->one() : null;
        } elseif ($key === 'image') {
            $element = Asset::find()->volume('qfImages')->filename('office.png')->siteId($siteId)->one();
        } elseif (in_array($key, ['alice', 'bob'], true)) {
            $element = User::find()->username("qf-$key")->status(null)->one();
        } elseif (in_array($key, ['sales', 'support'], true)) {
            $element = Category::find()->group('qfTopics')->slug($key)->siteId($siteId)->one();
        } elseif ($key === 'ticket') {
            $element = SeedProducts::ticket($siteId);
        } else {
            throw new RuntimeException("Unknown seed element: $key");
        }
        if (!$element instanceof ElementInterface) {
            throw new RuntimeException("The seed element $key is missing on $site.");
        }

        return $element;
    }

    /**
     * Takes away everything the seeder made, with its content.
     */
    public static function remove(): void
    {
        $entries = Craft::$app->getEntries();
        foreach (['qfPages', 'qfNews', 'qfEvents'] as $handle) {
            if ($section = $entries->getSectionByHandle($handle)) {
                $entries->deleteSection($section);
            }
        }
        if (self::hasCommerce()) {
            SeedProducts::remove();
        }
        if (!Compat::isCraft6() && $group = Craft::$app->getCategories()->getGroupByHandle('qfTopics')) {
            Craft::$app->getCategories()->deleteGroup($group);
        }
        foreach (['qfPage', 'qfArticle', 'qfEvent'] as $handle) {
            if ($type = $entries->getEntryTypeByHandle($handle)) {
                $entries->deleteEntryType($type);
            }
        }
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if (str_starts_with($field->handle, 'qf')) {
                Craft::$app->getFields()->deleteField($field);
            }
        }
        foreach (User::find()->username('qf-*')->status(null)->all() as $user) {
            Craft::$app->getElements()->deleteElement($user, true);
        }
        foreach (['qfEditors', 'qfReviewers'] as $handle) {
            if ($group = Craft::$app->getUserGroups()->getGroupByHandle($handle)) {
                Craft::$app->getUserGroups()->deleteGroup($group);
            }
        }
        foreach (['qfImages', 'qfUploads'] as $handle) {
            if ($volume = Craft::$app->getVolumes()->getVolumeByHandle($handle)) {
                Craft::$app->getVolumes()->deleteVolume($volume);
            }
            if ($fs = Craft::$app->getFs()->getFilesystemByHandle($handle)) {
                Craft::$app->getFs()->removeFilesystem($fs);
            }
        }
        foreach ([self::SITE_DE, self::SITE_UK] as $handle) {
            if ($site = Craft::$app->getSites()->getSiteByHandle($handle)) {
                Craft::$app->getSites()->deleteSite($site);
            }
        }
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }

    public static function siteId(string $handle): int
    {
        $sites = Craft::$app->getSites();

        return $handle === 'default' ? $sites->getPrimarySite()->id : $sites->getSiteByHandle($handle)->id;
    }

    /**
     * Saves an element, or fails with its errors.
     */
    public static function save(ElementInterface $element, bool $propagate = true): ElementInterface
    {
        if (!Craft::$app->getElements()->saveElement($element, true, $propagate)) {
            throw new RuntimeException($element::class . ' could not be saved: ' . json_encode(Compat::errors($element)));
        }

        return $element;
    }

    public static function field(string $handle): mixed
    {
        return Craft::$app->getFields()->getFieldByHandle($handle) ?? throw new RuntimeException("No field $handle.");
    }

    /**
     * One of Craft's own fields or layout elements, of the class a site on this version has: Craft 6 moved them,
     * and turns the old ones into the new when it upgrades a site.
     *
     * @param class-string $class The class on Craft 5
     * @param array<string, mixed> $config
     */
    public static function craft(string $class, array $config = []): mixed
    {
        if (Compat::isCraft6()) {
            $class = strtr($class, ['craft\\fieldlayoutelements\\assets\\' => 'CraftCms\\Cms\\FieldLayout\\LayoutElements\\Assets\\', 'craft\\fieldlayoutelements\\entries\\' => 'CraftCms\\Cms\\FieldLayout\\LayoutElements\\Entries\\', 'craft\\fields\\' => 'CraftCms\\Cms\\Field\\']);
        }

        return new $class($config);
    }

    public static function check(bool $saved, object $model): void
    {
        if (!$saved) {
            throw new RuntimeException($model::class . ' could not be saved: ' . json_encode(Compat::errors($model)));
        }
    }

    private static function sites(string $baseUrl, string $ukBaseUrl): void
    {
        $sites = Craft::$app->getSites();
        $groupId = $sites->getPrimarySite()->groupId;
        foreach ([
            ['handle' => self::SITE_DE, 'name' => 'Deutsch', 'language' => 'de-DE', 'baseUrl' => $baseUrl . 'de/'],
            ['handle' => self::SITE_UK, 'name' => 'United Kingdom', 'language' => 'en-GB', 'baseUrl' => $ukBaseUrl],
        ] as $config) {
            $site = new Site($config + ['groupId' => $groupId, 'hasUrls' => true, 'primary' => false]);
            self::check($sites->saveSite($site), $site);
        }
        // Craft remembers that there was one site, and would send every query to it.
        Craft::$app->getIsMultiSite(true);
        Craft::$app->getIsMultiSite(true, true);
    }

    /**
     * A public volume for images, and a private one without URLs for what visitors upload.
     */
    private static function volumes(string $webPath, string $baseUrl): void
    {
        self::volume('qfImages', 'Images', true, $baseUrl . 'qf-images/', "$webPath/qf-images");
        self::uploadsVolume($webPath);
    }

    /**
     * The private volume for what visitors upload, outside the web root, made if it isn't there. Returns its UID.
     */
    public static function uploadsVolume(string $webPath): string
    {
        $volume = Craft::$app->getVolumes()->getVolumeByHandle('qfUploads');
        if ($volume === null) {
            self::volume('qfUploads', 'Form uploads', false, null, dirname($webPath) . '/qf-uploads');
            $volume = Craft::$app->getVolumes()->getVolumeByHandle('qfUploads');
        }

        return (string)$volume->uid;
    }

    private static function volume(string $handle, string $name, bool $hasUrls, ?string $url, string $path): void
    {
        if (!is_dir($path)) {
            mkdir($path, 0775, true);
        }
        $fs = new Local(['name' => $name, 'handle' => $handle, 'hasUrls' => $hasUrls, 'url' => $url, 'path' => $path]);
        self::check(Craft::$app->getFs()->saveFilesystem($fs), $fs);
        $volume = new Volume([
            'name' => $name,
            'handle' => $handle,
            'propagationMethod' => PropagationMethod::All,
            'altTranslationMethod' => Compat::isCraft6() ? TranslationMethod::Site : 'site',
            // On Craft 6 it's the volume that says whether its files have URLs, not the filesystem.
            ...(Compat::isCraft6() ? ['hasUrls' => $hasUrls] : []),
        ]);
        $volume->setFsHandle($handle);
        $layout = new FieldLayout(['type' => (new ReflectionClass(Asset::class))->getName()]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([self::craft(AssetTitleField::class), self::craft(AltField::class)]);
        $layout->setTabs([$tab]);
        $volume->setFieldLayout($layout);
        self::check(Craft::$app->getVolumes()->saveVolume($volume), $volume);
    }

    private static function fields(): void
    {
        $volumeUid = Craft::$app->getVolumes()->getVolumeByHandle('qfImages')->uid;
        $save = static function(mixed $field): void {
            self::check(Craft::$app->getFields()->saveField($field), $field);
        };
        $translatable = ['translationMethod' => 'site', 'searchable' => true];
        $save(self::craft(PlainText::class, ['name' => 'Summary', 'handle' => 'qfSummary'] + $translatable));
        $save(self::craft(PlainText::class, ['name' => 'Body', 'handle' => 'qfBody', 'multiline' => true, 'initialRows' => 6] + $translatable));
        $save(self::craft(PlainText::class, ['name' => 'Date and place', 'handle' => 'qfPlace'] + $translatable));
        $save(self::craft(AssetsField::class, ['name' => 'Image', 'handle' => 'qfImage', 'maxRelations' => 1, 'restrictFiles' => true, 'allowedKinds' => ['image'], 'sources' => ["volume:$volumeUid"], 'defaultUploadLocationSource' => "volume:$volumeUid"]));
    }

    private static function sections(): void
    {
        self::section('qfPages', 'Pages', 'structure', '{parent.uri}/{slug}', ['qfPage' => ['Page', ['qfSummary', 'qfBody', 'qfImage']]]);
        self::section('qfNews', 'News', 'channel', 'news/{slug}', ['qfArticle' => ['Article', ['qfSummary', 'qfBody', 'qfImage']]]);
        self::section('qfEvents', 'Events', 'channel', 'events/{slug}', ['qfEvent' => ['Event', ['qfSummary', 'qfPlace']]]);
    }

    /**
     * @param string[] $fields
     */
    private static function entryType(string $handle, string $name, array $fields): EntryType
    {
        $layout = new FieldLayout(['type' => Entry::class]);
        $elements = [self::craft(EntryTitleField::class)];
        foreach ($fields as $field) {
            $elements[] = new CustomField(self::field($field));
        }
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements($elements);
        $layout->setTabs([$tab]);

        $type = new EntryType(['name' => $name, 'handle' => $handle, 'hasTitleField' => true]);
        $type->setFieldLayout($layout);
        self::check(Craft::$app->getEntries()->saveEntryType($type), $type);

        return $type;
    }

    /**
     * @param array<string, array{string, string[]}> $entryTypes
     */
    private static function section(string $handle, string $name, string $type, string $uriFormat, array $entryTypes): void
    {
        $types = [];
        foreach ($entryTypes as $typeHandle => [$typeName, $fields]) {
            $types[] = self::entryType($typeHandle, $typeName, $fields);
        }
        $siteSettings = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteSettings[$site->id] = new Section_SiteSettings([
                'siteId' => $site->id,
                'hasUrls' => true,
                'uriFormat' => $uriFormat,
                'template' => 'qf/entry',
                'enabledByDefault' => true,
            ]);
        }
        $section = new Section(['name' => $name, 'handle' => $handle, 'type' => $type, 'propagationMethod' => 'all']);
        $section->setSiteSettings($siteSettings);
        $section->setEntryTypes($types);
        self::check(Craft::$app->getEntries()->saveSection($section), $section);
    }

    private static function categories(): void
    {
        $siteSettings = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteSettings[$site->id] = new CategoryGroup_SiteSettings(['siteId' => $site->id, 'hasUrls' => false]);
        }
        $group = new CategoryGroup(['name' => 'Topics', 'handle' => 'qfTopics']);
        $group->setSiteSettings($siteSettings);
        $layout = new FieldLayout(['type' => Category::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([new TitleField()]);
        $layout->setTabs([$tab]);
        $group->setFieldLayout($layout);
        self::check(Craft::$app->getCategories()->saveGroup($group), $group);
        foreach (['sales' => 'Sales', 'support' => 'Support'] as $slug => $title) {
            self::save(new Category(['groupId' => $group->id, 'title' => $title, 'slug' => $slug]));
        }
    }

    private static function userGroups(): void
    {
        foreach (['qfEditors' => 'Form editors', 'qfReviewers' => 'Reviewers'] as $handle => $name) {
            $group = new UserGroup(['name' => $name, 'handle' => $handle]);
            self::check(Craft::$app->getUserGroups()->saveGroup($group), $group);
        }
    }

    private static function content(): void
    {
        $image = self::image('office.png', 'The front desk of the office, with a plant', 'Der Empfang des Büros, mit einer Pflanze');

        $contact = self::newEntry('qfPages', 'qfPage', 'Contact us', 'contact', ['qfSummary' => 'Write to us and we answer within two working days.', 'qfImage' => [$image->id]]);
        self::translate($contact, 'Kontakt', ['qfSummary' => 'Schreiben Sie uns, wir antworten innerhalb von zwei Werktagen.'], 'kontakt');
        self::newEntry('qfPages', 'qfPage', 'Careers', 'careers', ['qfSummary' => 'Apply for a job.'], $contact);
        self::newEntry('qfNews', 'qfArticle', 'Open day', 'open-day', ['qfSummary' => 'Come and see the workshop.', 'qfBody' => 'Register below to join a tour.']);
        self::newEntry('qfEvents', 'qfEvent', 'Spring workshop', 'spring-workshop', ['qfSummary' => 'A day of repairs.', 'qfPlace' => '14 March, Market Square 4']);
        self::newEntry('qfEvents', 'qfEvent', 'Autumn workshop', 'autumn-workshop', ['qfSummary' => 'A day of maintenance.', 'qfPlace' => '10 October, Market Square 4']);

        $groups = Craft::$app->getUserGroups();
        foreach (['alice' => ['Alice', 'Andersen', 'qfEditors'], 'bob' => ['Bob', 'Brown', 'qfReviewers']] as $name => [$first, $last, $group]) {
            $user = new User(['username' => "qf-$name", 'email' => "qf-$name@example.test", 'firstName' => $first, 'lastName' => $last, 'active' => true]);
            self::save($user);
            Craft::$app->getUsers()->assignUserToGroups($user->id, [$groups->getGroupByHandle($group)->id]);
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function newEntry(string $section, string $type, string $title, string $slug, array $values = [], ?Entry $parent = null): Entry
    {
        $entry = new Entry();
        $entry->sectionId = Craft::$app->getEntries()->getSectionByHandle($section)->id;
        $entry->setTypeId(Craft::$app->getEntries()->getEntryTypeByHandle($type)->id);
        $entry->setAuthorId(1);
        $entry->title = $title;
        $entry->slug = $slug;
        $entry->postDate = new DateTime('2026-03-02 09:00:00');
        if ($parent !== null) {
            $entry->setParentId($parent->id);
        }
        $entry->setFieldValues($values);
        self::save($entry);

        return $entry;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function translate(Entry $entry, string $title, array $values, ?string $slug = null): void
    {
        $german = Entry::find()->id($entry->id)->siteId(self::siteId(self::SITE_DE))->status(null)->one();
        $german->title = $title;
        if ($slug !== null) {
            $german->slug = $slug;
        }
        $german->setFieldValues($values);
        self::save($german);
    }

    private static function image(string $filename, string $alt, string $germanAlt): Asset
    {
        $path = Craft::$app->getPath()->getTempPath() . '/' . uniqid('qf') . '.png';
        $canvas = imagecreatetruecolor(1200, 800);
        imagefilledrectangle($canvas, 0, 0, 1200, 800, imagecolorallocate($canvas, 62, 210, 167));
        imagefilledellipse($canvas, 600, 400, 400, 400, imagecolorallocate($canvas, 24, 27, 49));
        imagepng($canvas, $path);

        $folder = Craft::$app->getAssets()->getRootFolderByVolumeId(Craft::$app->getVolumes()->getVolumeByHandle('qfImages')->id);
        $asset = new Asset();
        $asset->tempFilePath = $path;
        $asset->setFilename($filename);
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($folder->volumeId);
        $asset->avoidFilenameConflicts = true;
        $asset->title = pathinfo($filename, PATHINFO_FILENAME);
        $asset->alt = $alt;
        self::save($asset);

        $german = Asset::find()->id($asset->id)->siteId(self::siteId(self::SITE_DE))->one();
        if ($german !== null) {
            $german->alt = $germanAlt;
            self::save($german, false);
        }

        return $asset;
    }
}
