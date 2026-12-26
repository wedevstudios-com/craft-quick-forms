<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\events\ConfigEvent;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\Plugin;

/**
 * Email layouts: the site's own templates that notification emails can be wrapped in, kept in project config
 * under `quickForms.emailLayouts.{uid}`. A layout names a template file; the file itself isn't in project config.
 * Emails without a layout use the plugin's own.
 */
class EmailLayouts extends Component
{
    public const CONFIG_PATH = Plugin::PROJECT_CONFIG_PATH . '.emailLayouts';

    /** @var array<string, array{uid: string, name: string, handle: string, template: string}>|null */
    private ?array $layouts = null;

    /**
     * @return array<string, array{uid: string, name: string, handle: string, template: string}> By UID, by name
     */
    public function all(): array
    {
        if ($this->layouts === null) {
            $layouts = [];
            foreach ((array)Craft::$app->getProjectConfig()->get(self::CONFIG_PATH) as $uid => $layout) {
                if (is_array($layout)) {
                    $layouts[$uid] = [
                        'uid' => (string)$uid,
                        'name' => (string)($layout['name'] ?? ''),
                        'handle' => (string)($layout['handle'] ?? ''),
                        'template' => (string)($layout['template'] ?? ''),
                    ];
                }
            }
            uasort($layouts, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
            $this->layouts = $layouts;
        }

        return $this->layouts;
    }

    /**
     * @return array{uid: string, name: string, handle: string, template: string}|null
     */
    public function getByHandle(string $handle): ?array
    {
        foreach ($this->all() as $layout) {
            if ($layout['handle'] === $handle) {
                return $layout;
            }
        }

        return null;
    }

    /**
     * Adds a layout, or changes the one with the UID.
     *
     * @param array{uid?: ?string, name: string, handle: string, template: string} $layout
     * @throws InvalidFormException
     */
    public function save(array $layout): string
    {
        $uid = $layout['uid'] ?? null ?: StringHelper::UUID();
        $errors = [];
        $name = trim((string)$layout['name']);
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = Craft::t('quick-forms', 'Give the layout a name of 100 characters at most.');
        }
        $handle = (string)$layout['handle'];
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $handle) !== 1) {
            $errors['handle'] = Craft::t('quick-forms', 'A handle starts with a letter and has only letters, digits and underscores, 64 at most.');
        } elseif (($other = $this->getByHandle($handle)) !== null && $other['uid'] !== $uid) {
            $errors['handle'] = Craft::t('quick-forms', 'Another layout has the handle “{handle}”.', ['handle' => $handle]);
        }
        $template = trim((string)$layout['template']);
        if (!self::isTemplatePath($template)) {
            $errors['template'] = Craft::t('quick-forms', 'Give the path of a template in the site’s templates folder, such as _emails/form.twig.');
        }
        if ($errors !== []) {
            throw new InvalidFormException($errors);
        }
        Craft::$app->getProjectConfig()->set(self::CONFIG_PATH . ".$uid", [
            'name' => $name,
            'handle' => $handle,
            'template' => $template,
        ], "Save email layout “{$handle}”");
        $this->layouts = null;

        return $uid;
    }

    public function delete(string $uid): void
    {
        $layout = $this->all()[$uid] ?? null;
        if ($layout !== null) {
            Craft::$app->getProjectConfig()->remove(self::CONFIG_PATH . ".$uid", "Remove email layout “{$layout['handle']}”");
            $this->layouts = null;
        }
    }

    /**
     * A path inside the templates folder: no way out of it, no hidden files, nothing but path characters.
     */
    public static function isTemplatePath(string $path): bool
    {
        return mb_strlen($path) <= 255
            && preg_match('~^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-][A-Za-z0-9_\-.]*)*(\.twig|\.html)?$~', $path) === 1
            && !str_contains($path, '..');
    }

    /**
     * Project config changed a layout, here or in another environment.
     */
    public function handleChange(ConfigEvent $event): void
    {
        $this->layouts = null;
    }
}
