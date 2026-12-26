<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\FileHelper;
use Dompdf\Dompdf;
use Dompdf\Options;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;

/**
 * PDFs of submissions, made with Dompdf from a template: the form's own (`pdfTemplate`, a template in the
 * project), else `_quick-forms/pdf`, which the project's `templates/_quick-forms/pdf.twig` replaces. Templates get
 * the answers as data, so Twig escapes what visitors typed.
 *
 * Dompdf reads nothing from the network and runs no PHP or JavaScript; it may read files only from the project's
 * templates and web folders. Signatures go in as images inside the HTML. DejaVu Sans draws Latin, Greek and
 * Cyrillic text.
 */
final class Pdfs extends Component
{
    public const TEMPLATE = Renderer::TEMPLATE_ROOT . '/pdf';

    /**
     * The template a submission's PDF is made from.
     */
    public function template(Submission $submission): string
    {
        $template = trim((string)($submission->getForm()?->document['settings']['pdfTemplate'] ?? ''), '/');
        if ($template !== '' && !Compat::siteTemplateExists($template)) {
            Craft::warning("The PDF template “{$template}” doesn’t exist, so the standard one was used.", 'quick-forms');
            $template = '';
        }

        return $template !== '' ? $template : self::TEMPLATE;
    }

    /**
     * What a submission's PDF template gets: the submission, its form, and each field that has an answer, in
     * order, with the answer as text, and its files and signature.
     *
     * @return array<string, mixed>
     */
    public function variables(Submission $submission): array
    {
        $plugin = Plugin::getInstance();
        $form = $submission->getForm();
        $document = $form->document ?? ['pages' => [], 'name' => ''];
        $answers = $submission->getAnswers();
        $uploads = $plugin->getUploads();
        $fields = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
            $type = $plugin->getFieldTypes()->of($field);
            if (!$type::hasValue() || !array_key_exists($uid, $answers)) {
                continue;
            }
            $value = $answers[$uid];
            $entry = [
                'uid' => $uid,
                'handle' => $field['handle'],
                'type' => $field['type'],
                'label' => $type->label(),
                'text' => $type->valueAsText($value),
                'files' => [],
                'signature' => null,
            ];
            if ($field['type'] === 'file') {
                foreach (is_array($value) ? $value : [] as $file) {
                    if (is_array($file) && isset($file['name'])) {
                        $entry['files'][] = ['name' => (string)$file['name'], 'size' => Uploads::size((int)($file['size'] ?? 0))];
                    }
                }
            } elseif ($field['type'] === 'signature' && is_array($value)) {
                $image = null;
                if (is_string($value['drawing'] ?? null) && ($upload = $uploads->attached($value['drawing'])) !== null) {
                    $contents = $uploads->contents($upload['assetId']);
                    $image = $contents !== null ? 'data:image/png;base64,' . base64_encode($contents) : null;
                }
                $entry['signature'] = ['typed' => $value['typed'] ?? null, 'image' => $image];
            }
            $fields[] = $entry;
        }

        return [
            'submission' => $submission,
            'form' => $form,
            'title' => $form !== null ? Craft::t('site', $form->name) : '',
            'fields' => $fields,
            'date' => $submission->dateCreated,
        ];
    }

    /**
     * A submission's PDF.
     */
    public function render(Submission $submission): string
    {
        $html = Compat::withLanguage($submission->language ?: Craft::$app->language, fn(): string => Compat::renderSiteTemplate($this->template($submission), $this->variables($submission)));

        return $this->pdf($html);
    }

    /**
     * Turns HTML into a PDF.
     */
    public function pdf(string $html): string
    {
        $runtime = Craft::$app->getPath()->getRuntimePath() . '/quick-forms/dompdf';
        $fonts = $runtime . '/fonts';
        FileHelper::createDirectory($fonts);
        $roots = array_values(array_filter([
            Craft::getAlias('@templates', false),
            Craft::getAlias('@webroot', false),
            $fonts,
        ], static fn($path) => is_string($path) && is_dir($path)));
        $dompdf = new Dompdf(new Options([
            'chroot' => $roots,
            'fontDir' => $fonts,
            'fontCache' => $fonts,
            'tempDir' => $runtime,
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'isFontSubsettingEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
            'defaultPaperSize' => 'a4',
        ]));
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return (string)$dompdf->output(['compress' => 1]);
    }

    /**
     * A file name for a submission's PDF.
     */
    public function fileName(Submission $submission): string
    {
        $handle = $submission->getForm()->handle ?? 'submission';

        return "$handle-{$submission->id}.pdf";
    }
}
