<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\importers\DatabaseSource;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;

/**
 * Moving over from another form plugin, for admins: what there is to import, a check of what an import would do,
 * and the import itself, in the background.
 */
class ImportController extends BaseController
{
    public static function access(): array
    {
        return [
            // An import makes forms, statuses and assets: an admin's call.
            'index' => Access::view(Permissions::MANAGE_SETTINGS)->forAdmins(),
            'check' => Access::change(Permissions::MANAGE_SETTINGS)->forAdmins(),
            'run' => Access::change(Permissions::MANAGE_SETTINGS)->forAdmins(),
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $checked Dry runs to show, by importer
     */
    public function actionIndex(array $checked = []): Response
    {
        $importers = Plugin::getInstance()->getImporters();
        $source = new DatabaseSource();
        $present = [];
        foreach ($importers->all() as $handle => $importer) {
            if ($importer->isPresent($source)) {
                $present[] = [
                    'handle' => $handle,
                    'name' => $importer->name(),
                    'forms' => $importer->forms($source),
                    'checked' => $checked[$handle] ?? null,
                    'last' => $importers->lastRun($handle),
                ];
            }
        }

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Import from another plugin'))
            ->selectedSubnavItem('settings')
            ->addCrumb(Craft::t('quick-forms', 'Settings'), 'quick-forms/settings')
            ->contentTemplate('quick-forms/_settings/import', [
                'importers' => $present,
                'hasVolume' => Plugin::getInstance()->getUploads()->volume() !== null,
            ]);
    }

    /**
     * Says what an import would do, keeping nothing.
     */
    public function actionCheck(): ?\yii\web\Response
    {
        [$importer, $keys] = $this->chosen();
        if ($keys === []) {
            return $this->asFailure(Craft::t('quick-forms', 'Choose at least one form.'));
        }
        $reports = Plugin::getInstance()->getImporters()->run($importer, new DatabaseSource(), $keys, true, (int)$this->user()->id);

        return $this->actionIndex([$importer->handle() => $reports]);
    }

    /**
     * Starts an import in the background.
     */
    public function actionRun(): ?\yii\web\Response
    {
        [$importer, $keys] = $this->chosen();
        if ($keys === []) {
            return $this->asFailure(Craft::t('quick-forms', 'Choose at least one form.'));
        }
        Plugin::getInstance()->getImporters()->queue($importer, $keys, (int)$this->user()->id);

        return $this->asSuccess(
            Craft::t('quick-forms', 'The import is running in the background. Its report shows here when it’s done.'),
            [],
            UrlHelper::cpUrl('quick-forms/settings/import'),
        );
    }

    /**
     * The importer and forms the post chose.
     *
     * @return array{0: \wedevstudios\quickforms\importers\Importer, 1: list<string>}
     */
    private function chosen(): array
    {
        $importer = Plugin::getInstance()->getImporters()->get((string)$this->request->getRequiredBodyParam('importer'));
        if ($importer === null || !$importer->isPresent(new DatabaseSource())) {
            throw new \yii\web\BadRequestHttpException('There’s nothing to import from that plugin.');
        }
        $keys = $this->request->getBodyParam('forms');
        $keys = is_array($keys) ? array_values(array_filter(array_map('strval', $keys), static fn(string $key): bool => $key !== '')) : [];

        return [$importer, $keys];
    }
}
