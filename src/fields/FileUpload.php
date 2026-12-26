<?php

namespace wedevstudios\quickforms\fields;

use Craft;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\IncomingFile;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Uploads;

/**
 * Files a visitor sends with their answers. Each goes through {@see Uploads}, which checks it and keeps it in the
 * uploads volume under a name of its own; the submission keeps what each file was called.
 *
 * An answer from a post is a list of files that came with it ({@see IncomingFile}) and tokens of files the
 * script sent before; a submission keeps a list of `{uid, name, size, mimeType}`.
 */
class FileUpload extends FieldType
{
    /** The extensions a new field takes. */
    public const DEFAULT_EXTENSIONS = 'pdf, jpg, jpeg, png, webp, docx';

    public static function type(): string
    {
        return 'file';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'File upload');
    }

    public static function group(): string
    {
        return 'advanced';
    }

    public static function valueKind(): string
    {
        return 'items';
    }

    public static function settings(): array
    {
        return [
            'extensions' => ['type' => 'string', 'max' => 500, 'default' => self::DEFAULT_EXTENSIONS],
            'maxSize' => ['type' => 'number', 'min' => 0.1, 'max' => 2048, 'default' => 5],
            'maxFiles' => ['type' => 'int', 'min' => 1, 'max' => 20, 'default' => 1],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        $extensions = Uploads::listed($settings['extensions']);
        if ($extensions === []) {
            return ['extensions' => Craft::t('quick-forms', 'List the kinds of file this field takes, such as {example}.', ['example' => self::DEFAULT_EXTENSIONS])];
        }
        foreach ($extensions as $extension) {
            $problem = Plugin::getInstance()->getUploads()->problemWith($extension);
            if ($problem !== null) {
                return ['extensions' => $problem];
            }
        }

        return [];
    }

    public static function inputTemplate(): string
    {
        return 'file';
    }

    public function defaultValue(): mixed
    {
        return [];
    }

    /**
     * The files that came with the post and the tokens of those the script sent; anything else is dropped.
     */
    public function normalizeValue(mixed $raw): mixed
    {
        $items = [];
        foreach (is_array($raw) ? $raw : ($raw === null ? [] : [$raw]) as $item) {
            if ($item instanceof IncomingFile || (is_string($item) && preg_match(Uploads::TOKEN_PATTERN, $item) === 1)) {
                $items[] = $item;
            }
        }

        return array_slice($items, 0, 50);
    }

    public function logicValue(mixed $value): mixed
    {
        return is_array($value) ? array_values(array_map(static fn($item) => is_array($item) ? (string)($item['name'] ?? '') : ($item instanceof IncomingFile ? $item->name : (string)$item), $value)) : [];
    }

    public function valueAsText(mixed $value): string
    {
        $names = [];
        foreach (is_array($value) ? $value : [] as $item) {
            $names[] = match (true) {
                $item instanceof IncomingFile => $item->name,
                is_array($item) => (string)($item['name'] ?? ''),
                default => '',
            };
        }

        return implode(', ', array_filter($names));
    }

    public function inputAttributes(): array
    {
        $extensions = Plugin::getInstance()->getUploads()->extensions($this->field);

        return [
            'type' => 'file',
            'accept' => implode(',', array_map(static fn($extension) => ".$extension", $extensions)) ?: null,
            'multiple' => $this->maxFiles() > 1,
        ];
    }

    /** How many files the field takes. */
    public function maxFiles(): int
    {
        return (int)$this->setting('maxFiles');
    }

    /** The biggest file it takes, in bytes: its own limit, or the site's when that's lower. */
    public function maxBytes(): int
    {
        return min((int)round((float)$this->setting('maxSize') * 1024 * 1024), Compat::maxUploadBytes());
    }

    /**
     * Instructions for the visitor: which files, how big, how many.
     */
    public function rules(): string
    {
        $extensions = array_map('strtoupper', Plugin::getInstance()->getUploads()->extensions($this->field));
        $max = Uploads::size($this->maxBytes());

        return $this->maxFiles() > 1
            ? Craft::t('quick-forms', 'Up to {count, number} files: {types}, at most {max} each.', ['count' => $this->maxFiles(), 'types' => implode(', ', $extensions), 'max' => $max])
            : Craft::t('quick-forms', 'One file: {types}, at most {max}.', ['types' => implode(', ', $extensions), 'max' => $max]);
    }

    protected function checkValue(mixed $value): array
    {
        if (count($value) > $this->maxFiles()) {
            return [Craft::t('quick-forms', '“{label}” takes {count, plural, =1{one file} other{# files}} at most.', ['label' => $this->label(), 'count' => $this->maxFiles()])];
        }
        $uploads = Plugin::getInstance()->getUploads();
        $errors = [];
        $tokens = [];
        foreach ($value as $item) {
            if ($item instanceof IncomingFile) {
                $errors = [...$errors, ...$uploads->inspect($this->field, $item)['errors']];
            } elseif (($uid = $uploads->verify($item, $this->field['uid'])) !== null) {
                $tokens[] = $uid;
            } else {
                $errors[] = Craft::t('quick-forms', 'A file sent earlier has expired. Choose it again.');
            }
        }
        if ($tokens !== [] && count($uploads->pendingFor($this->field['uid'], $tokens)) !== count(array_unique($tokens))) {
            $errors[] = Craft::t('quick-forms', 'A file sent earlier has expired. Choose it again.');
        }

        return array_values(array_unique($errors));
    }

    protected function requiredMessage(): string
    {
        return Craft::t('quick-forms', 'Choose a file for “{label}”.', ['label' => $this->label()]);
    }
}
