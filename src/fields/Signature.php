<?php

namespace wedevstudios\quickforms\fields;

use Craft;
use craft\helpers\FileHelper;
use wedevstudios\quickforms\models\IncomingFile;
use wedevstudios\quickforms\Plugin;

/**
 * A signature: drawn on a pad with a mouse, finger or pen, or typed as a name, which is what works without the
 * script and for people who can't draw one. A drawing comes as a PNG image, which goes through
 * {@see \wedevstudios\quickforms\services\Uploads} like any upload.
 *
 * An answer from a post is `{typed}` or `{drawing}` (an {@see IncomingFile}); a submission keeps `{typed}`,
 * `{drawing: <upload UID>}` or both.
 */
class Signature extends FieldType
{
    /** The longest drawing a post may hold, as a data URL. */
    public const MAX_DATA_URL = 400_000;

    public static function type(): string
    {
        return 'signature';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Signature');
    }

    public static function group(): string
    {
        return 'advanced';
    }

    public static function valueKind(): string
    {
        return 'bool';
    }

    public static function isGroup(): bool
    {
        return true;
    }

    public static function settings(): array
    {
        return [
            'allowDrawing' => ['type' => 'bool', 'default' => true],
            'statement' => ['type' => 'text', 'max' => 1000, 'default' => '', 'translatable' => true],
        ];
    }

    public static function inputTemplate(): string
    {
        return 'signature';
    }

    /**
     * A typed name, and a drawing when the field takes one and it's a PNG image of a sensible size.
     *
     * @return array{typed: string|null, drawing: IncomingFile|null}|null
     */
    public function normalizeValue(mixed $raw): mixed
    {
        if (!is_array($raw)) {
            return null;
        }
        $typed = self::cleanText($raw['typed'] ?? null);
        $drawing = $raw['drawing'] ?? null;
        if ($drawing instanceof IncomingFile) {
            // Already turned into a file, as when answers are checked twice.
        } elseif (is_string($drawing) && $drawing !== '' && $this->setting('allowDrawing')) {
            $drawing = self::fromDataUrl($drawing);
        } else {
            $drawing = null;
        }
        if ($typed === null && $drawing === null) {
            return null;
        }

        return ['typed' => $typed !== null ? mb_substr($typed, 0, 255) : null, 'drawing' => $drawing];
    }

    public function isEmpty(mixed $value): bool
    {
        return !is_array($value) || (($value['typed'] ?? null) === null && ($value['drawing'] ?? null) === null);
    }

    public function logicValue(mixed $value): mixed
    {
        return !$this->isEmpty($value);
    }

    public function valueAsText(mixed $value): string
    {
        if ($this->isEmpty($value)) {
            return '';
        }

        return ($value['drawing'] ?? null) !== null
            ? Craft::t('quick-forms', 'Signed with a drawing')
            : Craft::t('quick-forms', 'Signed as “{name}”', ['name' => (string)$value['typed']]);
    }

    protected function checkValue(mixed $value): array
    {
        $drawing = $value['drawing'] ?? null;
        if ($drawing instanceof IncomingFile) {
            return Plugin::getInstance()->getUploads()->inspect($this->field, $drawing, 'signature')['errors'];
        }

        return [];
    }

    protected function requiredMessage(): string
    {
        return $this->setting('allowDrawing')
            ? Craft::t('quick-forms', 'Sign “{label}”: draw your signature or type your full name.', ['label' => $this->label()])
            : Craft::t('quick-forms', 'Type your full name to sign “{label}”.', ['label' => $this->label()]);
    }

    /**
     * A drawing sent as a `data:image/png;base64,…` URL, written to a file for the checks.
     */
    private static function fromDataUrl(string $url): ?IncomingFile
    {
        if (strlen($url) > self::MAX_DATA_URL || !str_starts_with($url, 'data:image/png;base64,')) {
            return null;
        }
        $bytes = base64_decode(substr($url, 22), true);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        $folder = Craft::$app->getPath()->getTempPath() . '/quick-forms';
        FileHelper::createDirectory($folder);
        $path = $folder . '/' . bin2hex(random_bytes(12)) . '.png';
        file_put_contents($path, $bytes);
        register_shutdown_function(static function() use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        return new IncomingFile('signature.png', $path, 'image/png', strlen($bytes));
    }
}
