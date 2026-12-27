<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use craft\web\UploadedFile;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\TranslationFiles;
use wedevstudios\quickforms\web\Access;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * A form's texts in other languages: side by side with the form's own, for a site or for every site in a language,
 * and as XLIFF or CSV files for translators.
 */
class TranslationsController extends BaseController
{
    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::EDIT_FORMS),
            'export' => Access::view(Permissions::EDIT_FORMS),
            'save' => Access::change(Permissions::EDIT_FORMS),
            'import' => Access::change(Permissions::EDIT_FORMS),
        ];
    }

    public function actionIndex(int $formId, ?string $target = null, ?array $errors = null, ?array $texts = null): Response
    {
        $form = $this->form($formId);
        $targets = self::targets();
        $target ??= $this->request->getQueryParam('target');
        if (!is_string($target) || TranslationFiles::target($target) === null) {
            $target = self::firstTarget($targets);
        }
        $chosen = is_string($target) ? TranslationFiles::target($target) : null;
        $translations = Plugin::getInstance()->getTranslations();
        $stored = $chosen !== null ? $translations->stored($form->id, $chosen['siteId'], $chosen['language']) : [];
        // A site falls back to its language's texts: shown as hints in the empty boxes.
        $fallback = $chosen['site'] ?? null ? array_diff_key($translations->forSite($form->id, $chosen['site']), $stored) : [];

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Translations of “{name}”', ['name' => $form->name]))
            ->selectedSubnavItem('forms')
            ->addCrumb(Craft::t('quick-forms', 'Forms'), 'quick-forms/forms')
            ->contentTemplate('quick-forms/_forms/translations', [
                'form' => $form,
                'groups' => Plugin::getInstance()->getTranslationFiles()->described($form->document),
                'targets' => $targets,
                'target' => $target,
                'chosen' => $chosen,
                'texts' => $texts ?? $stored,
                'fallback' => $fallback,
                'errors' => $errors ?? [],
                'sourceLanguage' => Craft::$app->getSites()->getPrimarySite()->language,
                'aiOn' => Plugin::getInstance()->getAi()->isFor(),
            ]);
    }

    public function actionSave(): ?YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $target = (string)$this->request->getRequiredBodyParam('target');
        $chosen = TranslationFiles::target($target) ?? throw new BadRequestHttpException('Unknown target.');
        $posted = $this->request->getBodyParam('texts');
        $texts = [];
        foreach (is_array($posted) ? $posted : [] as $key => $text) {
            if (is_string($key) && is_string($text)) {
                $texts[$key] = str_replace(["\r\n", "\r"], "\n", $text);
            }
        }
        try {
            Plugin::getInstance()->getTranslations()->set($form->id, $chosen['siteId'], $chosen['language'], $texts);
        } catch (InvalidFormException $e) {
            return $this->asFailure(Craft::t('quick-forms', 'Couldn’t save the translations.'), $e->errors, routeParams: [
                'formId' => $form->id, 'target' => $target, 'errors' => $e->errors, 'texts' => $texts,
            ]);
        }

        return $this->asSuccess(Craft::t('quick-forms', 'Translations saved.'), redirect: "quick-forms/forms/$form->id/translations?target=" . rawurlencode($target));
    }

    public function actionExport(int $formId, string $target, string $format = TranslationFiles::XLIFF): YiiResponse
    {
        $form = $this->form($formId);
        $chosen = TranslationFiles::target($target) ?? throw new BadRequestHttpException('Unknown target.');
        $file = Plugin::getInstance()->getTranslationFiles()->export(
            $form->document,
            $format === TranslationFiles::CSV ? TranslationFiles::CSV : TranslationFiles::XLIFF,
            $chosen['code'] . ($chosen['siteId'] !== null ? '-site-' . $chosen['siteId'] : ''),
            $chosen['code'],
            Plugin::getInstance()->getTranslations()->stored($form->id, $chosen['siteId'], $chosen['language']),
        );
        Compat::setHeader('Cache-Control', 'no-store');

        return Craft::$app->getResponse()->sendContentAsFile($file['body'], $file['name'], ['mimeType' => $file['mimeType']]);
    }

    public function actionImport(): ?YiiResponse
    {
        $form = $this->form((int)$this->request->getRequiredBodyParam('formId'));
        $target = (string)$this->request->getRequiredBodyParam('target');
        $chosen = TranslationFiles::target($target) ?? throw new BadRequestHttpException('Unknown target.');
        $file = UploadedFile::getInstanceByName('file');
        $contents = $file !== null && $file->size <= TranslationFiles::MAX_BYTES ? file_get_contents($file->tempName) : false;
        if ($contents === false) {
            return $this->asFailure(Craft::t('quick-forms', 'Choose an XLIFF or CSV file of 2 MB at most.'));
        }
        $translations = Plugin::getInstance()->getTranslations();
        try {
            $read = Plugin::getInstance()->getTranslationFiles()->read($form->document, $contents);
            // The file fills in and replaces texts; texts it leaves empty stay as they were.
            $texts = $read['texts'] + $translations->stored($form->id, $chosen['siteId'], $chosen['language']);
            $translations->set($form->id, $chosen['siteId'], $chosen['language'], $texts);
        } catch (\InvalidArgumentException|InvalidFormException $e) {
            return $this->asFailure(Craft::t('quick-forms', 'The file wasn’t imported: {errors}', ['errors' => $e->getMessage()]));
        }
        $message = Craft::t('quick-forms', '{num, plural, =1{# translation} other{# translations}} imported.', ['num' => count($read['texts'])]);
        if ($read['skipped'] > 0) {
            $message .= ' ' . Craft::t('quick-forms', '{num, plural, =1{# text is} other{# texts are}} no longer in the form and were left out.', ['num' => $read['skipped']]);
        }

        return $this->asSuccess($message, ['imported' => count($read['texts']), 'skipped' => $read['skipped']], "quick-forms/forms/$form->id/translations?target=" . rawurlencode($target));
    }

    private function form(int $formId): Form
    {
        return Plugin::getInstance()->getForms()->getById($formId)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'There’s no such form.'));
    }

    /**
     * Where the screen starts: the first site in another language than the primary site's, or else the first such
     * language, or else the first site.
     *
     * @param array{sites: array<string, string>, languages: array<string, string>} $targets
     */
    private static function firstTarget(array $targets): ?string
    {
        $source = Craft::$app->getSites()->getPrimarySite()->language;
        $base = strtolower(explode('-', $source)[0]);
        foreach (array_keys($targets['sites']) as $target) {
            $chosen = TranslationFiles::target($target);
            if ($chosen !== null && strtolower(explode('-', $chosen['code'])[0]) !== $base) {
                return $target;
            }
        }
        foreach (array_keys($targets['languages']) as $target) {
            if (strtolower(explode('-', substr($target, strlen('language:')))[0]) !== $base) {
                return $target;
            }
        }

        return array_key_first($targets['sites']) ?? array_key_first($targets['languages']);
    }

    /**
     * What texts can be for: each site, and each language the sites use, with the language alone when a site's
     * has a region.
     *
     * @return array{sites: array<string, string>, languages: array<string, string>}
     */
    private static function targets(): array
    {
        $sites = [];
        $languages = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $sites["site:$site->id"] = Craft::t('quick-forms', '{site} ({language})', ['site' => $site->getName(), 'language' => $site->language]);
            foreach (array_unique([$site->language, strtolower(explode('-', $site->language)[0])]) as $code) {
                $languages["language:$code"] = Craft::t('quick-forms', 'Every site in {language}', ['language' => $code]);
            }
        }
        ksort($languages);

        return ['sites' => $sites, 'languages' => $languages];
    }
}
