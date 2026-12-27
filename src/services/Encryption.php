<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use RuntimeException;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;

/**
 * Encrypts the answers of fields set to "Encrypt in the database", with a key of the site's own in an environment
 * variable (`$QF_ENCRYPTION_KEY` unless the settings name another). A value is stored as
 * `qfenc:v1:<key ID>:<base64 of IV, tag and ciphertext>`: AES-256-GCM through OpenSSL, of the value as JSON, so lists
 * and composite answers are kept whole. The key ID says which key wrote it, so a value written with a previous key
 * (in `$QF_ENCRYPTION_KEY_PREVIOUS`, comma-separated) can still be read until `quick-forms/privacy/rotate-key` has
 * written everything again with the current one.
 *
 * Answers are encrypted on their way into the database and decrypted on their way out, whatever the form says now,
 * so a field whose setting changed later still reads. Without the key, encrypted answers read as null and nothing new
 * can be stored for those fields: the visitor's post is refused rather than kept in plain text.
 */
class Encryption extends Component
{
    public const PREFIX = 'qfenc:v1:';
    private const CIPHER = 'aes-256-gcm';
    private const MIN_KEY_LENGTH = 32;

    /** @var array<string, string>|null Keys by ID, the current one first */
    private ?array $keys = null;

    /**
     * Whether a current key is set, so encrypted fields can be stored.
     */
    public function isReady(): bool
    {
        return $this->keys() !== [];
    }

    /**
     * Why the key can't be used, or null when it can.
     */
    public function problem(): ?string
    {
        $setting = Plugin::getInstance()->getSettings()->encryptionKey;
        $material = Compat::env($setting);
        if ($material === '') {
            return Craft::t('quick-forms', 'Set the environment variable {name} to a key, such as one from {command}.', [
                'name' => $setting,
                'command' => 'php craft quick-forms/privacy/new-key',
            ]);
        }
        if (strlen($this->material($material)) < self::MIN_KEY_LENGTH) {
            return Craft::t('quick-forms', 'The key in {name} is too short: use at least 32 random bytes, such as one from {command}.', [
                'name' => $setting,
                'command' => 'php craft quick-forms/privacy/new-key',
            ]);
        }

        return null;
    }

    /**
     * The current key's ID, or null without one.
     */
    public function keyId(): ?string
    {
        $ids = array_keys($this->keys());

        return $ids[0] ?? null;
    }

    /**
     * A new random key, as a value for the environment variable.
     */
    public static function newKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    public function isToken(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    /**
     * A value as a token, with the current key.
     *
     * @throws RuntimeException without a key
     */
    public function encryptValue(mixed $value): string
    {
        $keys = $this->keys();
        if ($keys === []) {
            throw new RuntimeException((string)$this->problem());
        }
        $id = (string)array_key_first($keys);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), self::CIPHER, $keys[$id], OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('The value couldn’t be encrypted.');
        }

        return self::PREFIX . $id . ':' . base64_encode($iv . $tag . $cipher);
    }

    /**
     * A token's value; anything that isn't a token as it is. Null when the key that wrote it isn't set, or the token
     * was changed.
     */
    public function decryptValue(mixed $value): mixed
    {
        if (!$this->isToken($value)) {
            return $value;
        }
        $parts = explode(':', substr($value, strlen(self::PREFIX)), 2);
        $key = $this->keys()[$parts[0]] ?? null;
        $raw = base64_decode($parts[1] ?? '', true);
        if ($key === null || $raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            return null;
        }
        try {
            return json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * The key ID of a token, or null.
     */
    public function keyIdOf(mixed $value): ?string
    {
        return $this->isToken($value) ? explode(':', substr($value, strlen(self::PREFIX)), 2)[0] : null;
    }

    /**
     * Whether what a form sends and logs (emails, integration calls) is kept encrypted: when it has encrypted fields
     * and the key is set.
     */
    public function coversForm(?int $formId): bool
    {
        if ($formId === null || !$this->isReady()) {
            return false;
        }
        $form = Plugin::getInstance()->getForms()->getById($formId, true);

        return $form !== null && $this->fieldsOf($form->document) !== [];
    }

    /**
     * Errors by path for a form whose encrypted fields can't be stored: without a key, every visitor's post would be
     * refused.
     *
     * @param array<string, mixed> $document A normalized document
     * @return array<string, string>
     */
    public function check(array $document): array
    {
        $problem = $this->problem();
        if ($problem === null) {
            return [];
        }
        $errors = [];
        foreach ($document['pages'] as $p => $page) {
            foreach ($page['rows'] as $r => $row) {
                foreach ($row['fields'] as $f => $field) {
                    if (!empty($field['settings']['encrypt'])) {
                        $errors["pages.$p.rows.$r.fields.$f.settings.encrypt"] = $problem;
                    }
                    foreach ($field['settings']['fields'] ?? [] as $i => $sub) {
                        if (!empty($sub['settings']['encrypt'])) {
                            $errors["pages.$p.rows.$r.fields.$f.settings.fields.$i.settings.encrypt"] = $problem;
                        }
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * The UIDs of a document's fields that are encrypted, at any depth.
     *
     * @param array<string, mixed> $document
     * @return string[]
     */
    public function fieldsOf(array $document): array
    {
        $uids = [];
        $walk = function(array $fields) use (&$walk, &$uids): void {
            foreach ($fields as $field) {
                if (!empty($field['settings']['encrypt'])) {
                    $uids[] = (string)$field['uid'];
                }
                if (is_array($field['settings']['fields'] ?? null)) {
                    $walk($field['settings']['fields']);
                }
            }
        };
        foreach ($document['pages'] ?? [] as $page) {
            foreach ($page['rows'] ?? [] as $row) {
                $walk($row['fields'] ?? []);
            }
        }

        return $uids;
    }

    /**
     * Answers with the values of the given fields as tokens, at any depth (in groups, repeaters and tables).
     *
     * @param array<string, mixed> $answers
     * @param string[] $uids
     * @return array<string, mixed>
     * @throws RuntimeException without a key, when there's something to encrypt
     */
    public function encryptAnswers(array $answers, array $uids): array
    {
        if ($uids === []) {
            return $answers;
        }
        $wanted = array_flip($uids);
        $walk = function(array $values) use (&$walk, $wanted): array {
            foreach ($values as $key => $value) {
                if (is_string($key) && isset($wanted[$key])) {
                    $values[$key] = $value === null || $value === '' || $value === [] || $this->isToken($value) ? $value : $this->encryptValue($value);
                } elseif (is_array($value)) {
                    $values[$key] = $walk($value);
                }
            }

            return $values;
        };

        return $walk($answers);
    }

    /**
     * Answers as {@see encryptAnswers()} keeps them, except that without a key the encrypted fields' answers are left
     * out rather than kept in plain text: for copies, such as caught spam, that mustn't stop the visitor's post.
     *
     * @param array<string, mixed> $answers
     * @param string[] $uids
     * @return array<string, mixed>
     */
    public function encryptOrDrop(array $answers, array $uids): array
    {
        if ($uids === [] || $this->isReady()) {
            return $this->encryptAnswers($answers, $uids);
        }
        $wanted = array_flip($uids);
        $walk = static function(array $values) use (&$walk, $wanted): array {
            foreach ($values as $key => $value) {
                if (is_string($key) && isset($wanted[$key])) {
                    $values[$key] = null;
                } elseif (is_array($value)) {
                    $values[$key] = $walk($value);
                }
            }

            return $values;
        };

        return $walk($answers);
    }

    /**
     * Answers with every token read back, at any depth.
     *
     * @param array<mixed> $answers
     * @return array<mixed>
     */
    public function decryptAnswers(array $answers): array
    {
        foreach ($answers as $key => $value) {
            if ($this->isToken($value)) {
                $answers[$key] = $this->decryptValue($value);
            } elseif (is_array($value)) {
                $answers[$key] = $this->decryptAnswers($value);
            }
        }

        return $answers;
    }

    /**
     * Answers whose tokens were written with an older key, written again with the current one. Tokens whose key isn't
     * set stay as they are.
     *
     * @param array<mixed> $answers
     * @return array<mixed>
     */
    public function reencryptAnswers(array $answers, int &$changed): array
    {
        $current = $this->keyId();
        foreach ($answers as $key => $value) {
            if ($this->isToken($value) && $current !== null && $this->keyIdOf($value) !== $current) {
                $plain = $this->decryptValue($value);
                if ($plain !== null) {
                    $answers[$key] = $this->encryptValue($plain);
                    $changed++;
                }
            } elseif (is_array($value)) {
                $answers[$key] = $this->reencryptAnswers($value, $changed);
            }
        }

        return $answers;
    }

    /**
     * Writes every encrypted value made with an earlier key again with the current one: answers of submissions and
     * caught spam, reply notes, logged emails and integration calls. A value whose key is no longer set is left as it
     * is and counted, so it can be found.
     *
     * @return array{rows: int, values: int, unreadable: int}
     */
    public function rotate(): array
    {
        if (!$this->isReady()) {
            throw new RuntimeException((string)$this->problem());
        }
        $done = ['rows' => 0, 'values' => 0, 'unreadable' => 0];
        $columns = [
            [Table::SUBMISSIONS, 'answers', true],
            [Table::SPAM, 'answers', true],
            [Table::NOTES, 'meta', true],
            [Table::EMAILS, 'subject', false],
            [Table::EMAILS, 'htmlBody', false],
            [Table::EMAILS, 'textBody', false],
            [Table::EMAILS, 'replyTo', false],
            [Table::EMAILS, 'recipients', false],
            [Table::DELIVERIES, 'payload', false],
        ];
        foreach ($columns as [$table, $column, $isJson]) {
            $lastId = 0;
            do {
                $rows = (new Query())->select(['id', $column])->from($table)->where(['>', 'id', $lastId])->orderBy(['id' => SORT_ASC])->limit(500)->all();
                foreach ($rows as $row) {
                    $lastId = (int)$row['id'];
                    $value = $row[$column];
                    if (!is_string($value) || !str_contains($value, self::PREFIX)) {
                        continue;
                    }
                    $changed = 0;
                    if ($isJson) {
                        $decoded = json_decode($value, true);
                        if (!is_array($decoded)) {
                            continue;
                        }
                        $done['unreadable'] += $this->countUnreadable($decoded);
                        $new = Compat::json($this->reencryptAnswers($decoded, $changed));
                    } else {
                        $new = $value;
                        if ($this->keyIdOf($value) !== $this->keyId()) {
                            $plain = $this->decryptValue($value);
                            if ($plain === null) {
                                $done['unreadable']++;
                            } else {
                                $new = $this->encryptValue($plain);
                                $changed = 1;
                            }
                        }
                    }
                    if ($changed > 0) {
                        Db::update($table, [$column => $new], ['id' => $lastId], [], false);
                        $done['rows']++;
                        $done['values'] += $changed;
                    }
                }
            } while (count($rows) === 500);
        }

        return $done;
    }

    /**
     * @param array<mixed> $values
     */
    private function countUnreadable(array $values): int
    {
        $count = 0;
        foreach ($values as $value) {
            if ($this->isToken($value) && $this->decryptValue($value) === null) {
                $count++;
            } elseif (is_array($value)) {
                $count += $this->countUnreadable($value);
            }
        }

        return $count;
    }

    /**
     * Forgets the keys, after the settings or the environment changed.
     */
    public function reset(): void
    {
        $this->keys = null;
    }

    /**
     * @return array<string, string>
     */
    private function keys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        $settings = Plugin::getInstance()->getSettings();
        $this->keys = [];
        if ($this->problem() !== null) {
            return $this->keys;
        }
        $all = array_merge([Compat::env($settings->encryptionKey)], explode(',', Compat::env($settings->previousEncryptionKeys)));
        foreach ($all as $value) {
            $material = $this->material(trim($value));
            if (strlen($material) < self::MIN_KEY_LENGTH) {
                continue;
            }
            $id = substr(hash_hmac('sha256', 'quick-forms key id', $material), 0, 8);
            $this->keys[$id] ??= hash_hmac('sha256', 'quick-forms field encryption', $material, true);
        }

        return $this->keys;
    }

    private function material(string $value): string
    {
        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);

            return $decoded === false ? '' : $decoded;
        }

        return $value;
    }
}
