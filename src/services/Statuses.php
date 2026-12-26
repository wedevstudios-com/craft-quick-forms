<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\events\ConfigEvent;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\Plugin;

/**
 * Submission statuses, kept in project config under `quickForms.statuses.{uid}`. There's always one default
 * status, which new submissions get.
 *
 * A `restricted` status has a permission of its own ({@see \wedevstudios\quickforms\helpers\Permissions::setStatus()}):
 * moving a submission into it or out of it needs that permission, so "only managers can mark Done". A `public`
 * status is one whose submissions a site's templates may list, for forms that allow it.
 */
class Statuses extends Component
{
    public const CONFIG_PATH = Plugin::PROJECT_CONFIG_PATH . '.statuses';

    /** The colours of Craft's status dots. */
    public const COLORS = ['green', 'orange', 'red', 'yellow', 'pink', 'purple', 'blue', 'turquoise', 'light', 'grey', 'black'];

    /** @var array<string, array{uid: string, name: string, handle: string, color: string, sortOrder: int, isDefault: bool, restricted: bool, public: bool}>|null */
    private ?array $statuses = null;

    /**
     * The statuses in their order, by UID.
     *
     * @return array<string, array{uid: string, name: string, handle: string, color: string, sortOrder: int, isDefault: bool, restricted: bool, public: bool}>
     */
    public function all(): array
    {
        if ($this->statuses === null) {
            $statuses = [];
            foreach ((array)Craft::$app->getProjectConfig()->get(self::CONFIG_PATH) as $uid => $status) {
                if (is_array($status)) {
                    $statuses[$uid] = [
                        'uid' => (string)$uid,
                        'name' => (string)($status['name'] ?? ''),
                        'handle' => (string)($status['handle'] ?? ''),
                        'color' => (string)($status['color'] ?? 'grey'),
                        'sortOrder' => (int)($status['sortOrder'] ?? 0),
                        'isDefault' => (bool)($status['isDefault'] ?? false),
                        'restricted' => (bool)($status['restricted'] ?? false),
                        'public' => (bool)($status['public'] ?? false),
                    ];
                }
            }
            uasort($statuses, static fn(array $a, array $b): int => [$a['sortOrder'], $a['name']] <=> [$b['sortOrder'], $b['name']]);
            $this->statuses = $statuses;
        }

        return $this->statuses;
    }

    /**
     * @return array{uid: string, name: string, handle: string, color: string, sortOrder: int, isDefault: bool, restricted: bool, public: bool}|null
     */
    public function default(): ?array
    {
        foreach ($this->all() as $status) {
            if ($status['isDefault']) {
                return $status;
            }
        }
        $all = $this->all();

        return $all !== [] ? reset($all) : null;
    }

    /**
     * @return array{uid: string, name: string, handle: string, color: string, sortOrder: int, isDefault: bool, restricted: bool, public: bool}|null
     */
    public function getByHandle(string $handle): ?array
    {
        foreach ($this->all() as $status) {
            if ($status['handle'] === $handle) {
                return $status;
            }
        }

        return null;
    }

    /**
     * Adds a status, or changes the one with the UID. Making one the default takes that from the others.
     *
     * @param array{uid?: ?string, name: string, handle: string, color?: string, sortOrder?: int, isDefault?: bool, restricted?: bool, public?: bool} $status
     * @return string The status's UID
     * @throws InvalidFormException
     */
    public function save(array $status): string
    {
        $uid = $status['uid'] ?? null ?: StringHelper::UUID();
        $errors = [];
        $name = trim((string)$status['name']);
        if ($name === '' || mb_strlen($name) > 50) {
            $errors['name'] = Craft::t('quick-forms', 'Give the status a name of 50 characters at most.');
        }
        $handle = (string)$status['handle'];
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $handle) !== 1) {
            $errors['handle'] = Craft::t('quick-forms', 'A handle starts with a letter and has only letters, digits and underscores, 64 at most.');
        } elseif (($other = $this->getByHandle($handle)) !== null && $other['uid'] !== $uid) {
            $errors['handle'] = Craft::t('quick-forms', 'Another status has the handle “{handle}”.', ['handle' => $handle]);
        }
        $color = $status['color'] ?? 'grey';
        if (!in_array($color, self::COLORS, true)) {
            $errors['color'] = Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', self::COLORS)]);
        }
        if ($errors !== []) {
            throw new InvalidFormException($errors);
        }
        $isDefault = (bool)($status['isDefault'] ?? false) || $this->all() === [] || ($this->all()[$uid]['isDefault'] ?? false);
        $projectConfig = Craft::$app->getProjectConfig();
        if ($isDefault) {
            foreach ($this->all() as $other) {
                if ($other['uid'] !== $uid && $other['isDefault']) {
                    $projectConfig->set(self::CONFIG_PATH . ".{$other['uid']}.isDefault", false, 'Change the default submission status');
                }
            }
        }
        $projectConfig->set(self::CONFIG_PATH . ".$uid", [
            'name' => $name,
            'handle' => $handle,
            'color' => $color,
            'sortOrder' => (int)($status['sortOrder'] ?? count($this->all()) + 1),
            'isDefault' => $isDefault,
            'restricted' => (bool)($status['restricted'] ?? false),
            'public' => (bool)($status['public'] ?? false),
        ], "Save submission status “{$handle}”");
        $this->statuses = null;

        return $uid;
    }

    /**
     * Removes a status. The default can't be removed.
     *
     * @throws InvalidFormException
     */
    public function delete(string $uid): void
    {
        $status = $this->all()[$uid] ?? null;
        if ($status === null) {
            return;
        }
        if ($status['isDefault']) {
            throw new InvalidFormException(['' => Craft::t('quick-forms', 'Make another status the default before removing this one.')]);
        }
        Craft::$app->getProjectConfig()->remove(self::CONFIG_PATH . ".$uid", "Remove submission status “{$status['handle']}”");
        $this->statuses = null;
    }

    /**
     * @return array{uid: string, name: string, handle: string, color: string, sortOrder: int, isDefault: bool, restricted: bool, public: bool}|null
     */
    public function get(?string $uid): ?array
    {
        return $uid !== null ? ($this->all()[$uid] ?? null) : null;
    }

    /**
     * The status a submission has: the one it names, or the default.
     *
     * @return array{uid: string, name: string, handle: string, color: string, sortOrder: int, isDefault: bool, restricted: bool, public: bool}|null
     */
    public function of(?string $uid): ?array
    {
        return $this->get($uid) ?? $this->default();
    }

    /**
     * Puts the statuses in the given order.
     *
     * @param string[] $uids
     */
    public function reorder(array $uids): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $order = 1;
        foreach ($uids as $uid) {
            if (isset($this->all()[$uid])) {
                $projectConfig->set(self::CONFIG_PATH . ".$uid.sortOrder", $order++, 'Reorder submission statuses');
            }
        }
        $this->statuses = null;
    }

    /**
     * The statuses a new install starts with.
     */
    public function installDefaults(): void
    {
        if ($this->all() !== [] || Craft::$app->getProjectConfig()->readOnly) {
            return;
        }
        $this->save(['name' => Craft::t('quick-forms', 'New'), 'handle' => 'new', 'color' => 'blue', 'sortOrder' => 1, 'isDefault' => true]);
        $this->save(['name' => Craft::t('quick-forms', 'In progress'), 'handle' => 'inProgress', 'color' => 'orange', 'sortOrder' => 2]);
        $this->save(['name' => Craft::t('quick-forms', 'Done'), 'handle' => 'done', 'color' => 'green', 'sortOrder' => 3]);
    }

    /**
     * Project config changed a status, here or in another environment.
     */
    public function handleChange(ConfigEvent $event): void
    {
        $this->statuses = null;
    }
}
