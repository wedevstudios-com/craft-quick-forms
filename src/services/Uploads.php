<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\Asset;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use DateTime;
use Throwable;
use WeakMap;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\IncomingFile;
use wedevstudios\quickforms\Plugin;

/**
 * Every file a visitor sends goes through here, whether the script sends it as the visitor picks it or it comes
 * with a post without JavaScript, and so does a drawn signature. In this order, a file must:
 *
 * 1. have arrived whole, within the field's size and PHP's, Craft's and Craft Cloud's limits, and not be empty;
 * 2. have an extension the field takes, which Craft allows too, and never one that runs in a browser or on a
 *    server ({@see DENIED}), here or anywhere else in its name (`invoice.php.pdf`);
 * 3. be what its extension says, both by its content (sniffed) and by the type the browser declared;
 * 4. hold no markup a browser could run near its start, unless it's an image, which is drawn again;
 * 5. if it's an image, be drawn again into a new file, which leaves out its metadata (GPS position, camera) and
 *    anything hidden in it; SVG only when the settings allow it, cleaned;
 * 6. pass the virus scanner, when one is set.
 *
 * Kept files are assets in the uploads volume, under names of their own, linked to the form by a row in
 * `quickforms_uploads`: pending until the form is sent, then attached to the submission. Pending uploads expire
 * and are deleted ({@see deleteAbandoned()}); the browser holds a signed token for each.
 */
final class Uploads extends Component
{
    public const PENDING = 'pending';
    public const ATTACHED = 'attached';
    public const KIND_FILE = 'file';
    public const KIND_SIGNATURE = 'signature';

    /** A token for a pending upload: its UID, then a signature of it and its field's UID. */
    public const TOKEN_PATTERN = '/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.([A-Za-z0-9_-]{43})$/';

    /** Extensions never taken, wherever they are in a file's name: they run in a browser or on a server. */
    public const DENIED = [
        'html', 'htm', 'xhtml', 'xht', 'shtml', 'xml', 'xsl', 'svgz', 'js', 'mjs', 'php', 'php3', 'php4', 'php5', 'php7',
        'php8', 'phtml', 'phar', 'pht', 'phps', 'inc', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx', 'jsp', 'jspx',
        'exe', 'dll', 'com', 'bat', 'cmd', 'msi', 'vbs', 'vbe', 'wsf', 'scr', 'jar', 'hta', 'htaccess', 'swf', 'wasm', 'ps1',
    ];

    /** The extensions a field can take, each with the types its content may be sniffed as. */
    public const TYPES = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'svg' => ['image/svg+xml', 'image/svg'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'rtf' => ['text/rtf', 'application/rtf'],
        'doc' => ['application/msword', 'application/CDFV2', 'application/x-ole-storage', 'application/vnd.ms-office'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage', 'application/vnd.ms-office'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/CDFV2', 'application/x-ole-storage', 'application/vnd.ms-office'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'odp' => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],
        'zip' => ['application/zip'],
        'mp3' => ['audio/mpeg'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'mp4' => ['video/mp4'],
        'mov' => ['video/quicktime'],
    ];

    /** Types browsers declare for some extensions besides those in {@see TYPES}. */
    private const DECLARED = [
        'jpg' => ['image/pjpeg'],
        'jpeg' => ['image/pjpeg'],
        'png' => ['image/x-png'],
        'csv' => ['application/vnd.ms-excel', 'text/x-csv', 'text/comma-separated-values'],
        'zip' => ['application/x-zip-compressed', 'multipart/x-zip'],
        'mp3' => ['audio/mp3'],
        'rtf' => ['text/richtext'],
    ];

    /** Images drawn again before they're kept. */
    public const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** How many files one connection may send to a form in an hour, with the script. */
    public const UPLOADS_PER_HOUR = 60;

    /** The most pixels an image may have: drawing a bigger one could take more memory than PHP has. */
    public const MAX_PIXELS = 25_000_000;

    /** @var WeakMap<IncomingFile, array<string, mixed>> What {@see inspect()} found, so a file is checked once. */
    private WeakMap $inspected;

    /** @var list<string> Copies made while checking, deleted at the end of the request. */
    private array $temporary = [];

    public function init(): void
    {
        parent::init();
        $this->inspected = new WeakMap();
        register_shutdown_function(function(): void {
            foreach ($this->temporary as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        });
    }

    /**
     * The volume uploads go to, if one is chosen and it still exists.
     */
    public function volume(): ?object
    {
        $uid = Plugin::getInstance()->getSettings()->uploadVolume;

        return $uid !== '' ? Craft::$app->getVolumes()->getVolumeByUid($uid) : null;
    }

    /**
     * The extensions a field takes: those it lists that Craft allows, that a field can take at all, and, for SVG,
     * only when the settings allow it.
     *
     * @param array<string, mixed> $field
     * @return list<string>
     */
    public function extensions(array $field): array
    {
        return array_values(array_filter(self::listed((string)($field['settings']['extensions'] ?? '')), fn(string $extension) => $this->problemWith($extension) === null));
    }

    /**
     * Why a field can't take an extension, or null when it can.
     */
    public function problemWith(string $extension): ?string
    {
        $allowed = Compat::allowedFileExtensions();

        return match (true) {
            in_array($extension, self::DENIED, true) || !isset(self::TYPES[$extension]) => Craft::t('quick-forms', 'Visitors can’t upload “{extension}” files.', ['extension' => $extension]),
            $extension === 'svg' && !Plugin::getInstance()->getSettings()->allowSvgUploads => Craft::t('quick-forms', 'SVG images can hold scripts, so they need “Allow SVG images” in the Quick Forms settings.'),
            !in_array($extension, $allowed, true) => Craft::t('quick-forms', 'Craft’s `allowedFileExtensions` setting doesn’t allow “{extension}” files.', ['extension' => $extension]),
            default => null,
        };
    }

    /**
     * The extensions in a field's setting, as a list.
     *
     * @return list<string>
     */
    public static function listed(string $setting): array
    {
        return array_values(array_unique(array_filter(preg_split('/[\s,;.]+/', strtolower($setting)) ?: [])));
    }

    /**
     * Checks a file for a field, and prepares the copy that will be kept. Checking the same file again gives the
     * same answer without doing the work again.
     *
     * @param array<string, mixed> $field
     * @return array{errors: list<string>, path?: string, extension?: string, mimeType?: string, size?: int, name?: string}
     */
    public function inspect(array $field, IncomingFile $file, string $kind = self::KIND_FILE): array
    {
        return $this->inspected[$file] ??= $this->check($field, $file, $kind);
    }

    /**
     * Keeps a checked file: an asset in the uploads volume and a row that waits for its form to be sent.
     *
     * @param array<string, mixed> $field
     * @param array{path: string, extension: string, mimeType: string, size: int, name: string} $checked From {@see inspect()}
     * @return array{uid: string, token: string, name: string, size: int, mimeType: string}
     */
    public function store(Form $form, array $field, array $checked, string $kind = self::KIND_FILE, ?DateTime $expires = null): array
    {
        $volume = $this->volume() ?? throw new \RuntimeException('No volume for uploads is chosen.');
        $folder = Craft::$app->getAssets()->ensureFolderByFullPathAndVolume('quick-forms/' . $form->handle, $volume);
        $asset = new Asset();
        $asset->tempFilePath = $checked['path'];
        // A name of its own: nothing the visitor chose ends up in a path.
        $asset->setFilename(bin2hex(random_bytes(16)) . '.' . $checked['extension']);
        $asset->newFolderId = $folder->id;
        $asset->avoidFilenameConflicts = true;
        $asset->title = $checked['name'];
        Compat::prepareNewAsset($asset, (int)$volume->id);
        if (!Craft::$app->getElements()->saveElement($asset)) {
            throw new \RuntimeException('Couldn’t keep an upload: ' . implode(' ', array_merge(...array_values(Compat::errors($asset)))));
        }
        // Craft may clean an image again as it saves it, so the size is the kept file's.
        $checked['size'] = (int)($asset->size ?? $checked['size']);
        $uid = StringHelper::UUID();
        $now = Db::prepareDateForDb(new DateTime());
        Db::insert(Table::UPLOADS, [
            'formId' => $form->id,
            'fieldUid' => $field['uid'],
            'assetId' => $asset->id,
            'state' => self::PENDING,
            'kind' => $kind,
            'name' => $checked['name'],
            'mimeType' => $checked['mimeType'],
            'size' => $checked['size'],
            'dateExpires' => Db::prepareDateForDb($expires ?? $this->pendingUntil()),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => $uid,
        ]);

        return ['uid' => $uid, 'token' => $this->token($uid, $field['uid']), 'name' => $checked['name'], 'size' => $checked['size'], 'mimeType' => $checked['mimeType']];
    }

    /** When a new pending upload expires. */
    public function pendingUntil(): DateTime
    {
        return new DateTime('+' . Plugin::getInstance()->getSettings()->pendingUploadHours . ' hours');
    }

    /**
     * A token the browser holds for a pending upload, bound to the upload and its field.
     */
    public function token(string $uid, string $fieldUid): string
    {
        return $uid . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', "upload|$uid|$fieldUid", Compat::siteSecret(), true)), '+/', '-_'), '=');
    }

    /**
     * The upload UID in a token, if the token is one this site made for the field.
     */
    public function verify(mixed $token, string $fieldUid): ?string
    {
        if (!is_string($token) || preg_match(self::TOKEN_PATTERN, $token, $match) !== 1) {
            return null;
        }

        return hash_equals($this->token($match[1], $fieldUid), $token) ? $match[1] : null;
    }

    /**
     * The pending uploads of a form's field that a post may attach, by UID: not expired, not attached already.
     *
     * @param list<string> $uids
     * @return array<string, array{uid: string, name: string, size: int, mimeType: string, kind: string}>
     */
    public function pending(int $formId, string $fieldUid, array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $rows = (new Query())->select(['uid', 'name', 'size', 'mimeType', 'kind'])->from(Table::UPLOADS)
            ->where(['uid' => $uids, 'formId' => $formId, 'fieldUid' => $fieldUid, 'state' => self::PENDING])
            ->andWhere(['>', 'dateExpires', Db::prepareDateForDb(new DateTime())])
            ->all();
        $byUid = [];
        foreach ($rows as $row) {
            $byUid[$row['uid']] = ['uid' => $row['uid'], 'name' => $row['name'], 'size' => (int)$row['size'], 'mimeType' => $row['mimeType'], 'kind' => $row['kind']];
        }

        return $byUid;
    }

    /**
     * The pending uploads of a field among the given UIDs, wherever the post came from: for checking a post's
     * tokens before it's stored.
     *
     * @param list<string> $uids
     * @return array<string, array{uid: string, name: string, size: int, mimeType: string, kind: string}>
     */
    public function pendingFor(string $fieldUid, array $uids): array
    {
        $formId = (new Query())->select(['formId'])->from(Table::UPLOADS)->where(['uid' => $uids, 'fieldUid' => $fieldUid])->scalar();

        return $formId === false || $formId === null ? [] : $this->pending((int)$formId, $fieldUid, $uids);
    }

    /**
     * Keeps the pending uploads a resume link refers to for as long as the link lasts.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values Answers by field UID, as a post holds them
     */
    public function keepUntil(array $document, array $values, DateTime $until): void
    {
        $uids = [];
        foreach ($this->fileFields($document) as $uid => $field) {
            foreach ((array)($values[$uid] ?? []) as $token) {
                if (($upload = $this->verify($token, $uid)) !== null) {
                    $uids[] = $upload;
                }
            }
        }
        if ($uids !== []) {
            Db::update(Table::UPLOADS, ['dateExpires' => Db::prepareDateForDb($until)], ['uid' => $uids, 'state' => self::PENDING]);
        }
    }

    /**
     * Takes one file the script sends as the visitor picks it (`qf[do]=upload`): the post needs the form's stamp,
     * and counts against a limit per connection. Answers with a status code and the token for the file.
     *
     * @param array<string, mixed> $field
     * @param array<array-key, mixed> $qf
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(Form $form, array $field, array $qf, ?string $ip): array
    {
        $plugin = Plugin::getInstance();
        $stamp = $plugin->getSpam()->stamp($form, $qf);
        if ($stamp['status'] !== 'ok' || (isset($qf['url']) && $qf['url'] !== '')) {
            return [400, ['success' => false, 'message' => Craft::t('quick-forms', 'We couldn’t check your answers. Reload the page and try again.')]];
        }
        if (!$this->countUpload($form, $ip)) {
            return [429, ['success' => false, 'message' => Craft::t('quick-forms', 'Too many files have been sent from your connection in the last hour. Try again later.')]];
        }
        $files = Compat::uploadedFiles('file');
        if (count($files) !== 1) {
            return [400, ['success' => false, 'message' => Craft::t('quick-forms', 'Choose a file to send.')]];
        }
        $checked = $this->inspect($field, $files[0]);
        if ($checked['errors'] !== []) {
            return [422, ['success' => false, 'message' => $checked['errors'][0]]];
        }
        $stored = $this->store($form, $field, $checked);

        return [200, ['success' => true, 'token' => $stored['token'], 'name' => $stored['name'], 'size' => self::size($stored['size'])]];
    }

    /**
     * Counts a file a visitor sends against the limit per connection and form: false once the hour's limit is
     * reached.
     */
    private function countUpload(Form $form, ?string $ip): bool
    {
        if ($ip === null) {
            return true;
        }
        $key = 'upload|' . $form->uid . '|' . Plugin::getInstance()->getTokens()->fingerprint($ip);
        if (Compat::hits($key, 3600) >= self::UPLOADS_PER_HOUR) {
            return false;
        }
        Compat::countHit($key, 3600);

        return true;
    }

    /**
     * What a resume link or partial entry keeps of a post's answers to upload and signature fields: for a resume
     * link, the tokens of files sent already, which then last as long as the link; for a partial entry, only
     * their names. A drawn signature is never kept, only a typed one.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values By field UID
     * @return array<string, mixed>
     */
    public function forDraft(Form $form, array $document, array $values, bool $partial): array
    {
        foreach ($this->fileFields($document) as $uid => $field) {
            if (!array_key_exists($uid, $values)) {
                continue;
            }
            if ($field['type'] === 'signature') {
                $typed = is_array($values[$uid]) ? ($values[$uid]['typed'] ?? null) : null;
                $values[$uid] = $typed !== null ? ['typed' => $typed] : null;
                continue;
            }
            $tokens = array_values(array_filter((array)$values[$uid], fn($item) => is_string($item) && $this->verify($item, $uid) !== null));
            if ($partial) {
                $uids = array_map(fn(string $token) => (string)$this->verify($token, $uid), $tokens);
                $values[$uid] = array_values(array_map(static fn(array $row) => ['name' => $row['name'], 'size' => $row['size']], $this->pending($form->id, $uid, $uids)));
            } else {
                $values[$uid] = $tokens;
            }
        }

        return $values;
    }

    /**
     * The files a resume link still has for a field, as the script shows them.
     *
     * @param array<string, mixed> $field
     * @return list<array{token: string, name: string, size: string}>
     */
    public function resumeFiles(Form $form, array $field, mixed $tokens): array
    {
        $byUid = [];
        foreach (is_array($tokens) ? $tokens : [] as $token) {
            if (($uid = $this->verify($token, $field['uid'])) !== null) {
                $byUid[$uid] = $token;
            }
        }
        $files = [];
        foreach ($this->pending($form->id, $field['uid'], array_keys($byUid)) as $uid => $row) {
            $files[] = ['token' => $byUid[$uid], 'name' => $row['name'], 'size' => self::size($row['size'])];
        }

        return $files;
    }

    /**
     * After a post without the script didn't pass its checks: keeps the files that came with it and passed
     * theirs, as pending uploads, so the form can show them again with their tokens.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values By field UID
     * @param array<string, mixed> $errors By field UID
     * @return array<string, mixed>
     */
    public function keepChecked(Form $form, array $document, array $values, array $errors, ?string $ip = null): array
    {
        foreach ($this->fileFields($document) as $uid => $field) {
            if ($field['type'] !== 'file' || !is_array($values[$uid] ?? null)) {
                continue;
            }
            $kept = [];
            // No more than the field takes, each counted as a file the script sends is: a post that fails its
            // checks over and over can't fill the volume.
            $room = max(1, (int)($field['settings']['maxFiles'] ?? 1));
            foreach ($values[$uid] as $item) {
                if (is_string($item)) {
                    $kept[] = $item;
                } elseif ($item instanceof IncomingFile && $this->volume() !== null && $room > 0 && $this->countUpload($form, $ip)) {
                    $room--;
                    $checked = $this->inspect($field, $item);
                    if ($checked['errors'] === []) {
                        $kept[] = $this->store($form, $field, $checked)['token'];
                    }
                }
            }
            $values[$uid] = $kept;
        }

        return $values;
    }

    /**
     * What the form shows of a field's files sent already: those of its tokens still waiting.
     *
     * @param array<string, mixed> $field
     * @return list<array{token: string, name: string, size: string}>
     */
    public function shown(array $field, mixed $value): array
    {
        $byUid = [];
        foreach (is_array($value) ? $value : [] as $token) {
            if (is_string($token) && ($uid = $this->verify($token, $field['uid'])) !== null) {
                $byUid[$uid] = $token;
            }
        }
        $files = [];
        foreach ($byUid === [] ? [] : $this->pendingFor($field['uid'], array_keys($byUid)) as $uid => $row) {
            $files[] = ['token' => $byUid[$uid], 'name' => $row['name'], 'size' => self::size($row['size'])];
        }

        return $files;
    }

    /**
     * Turns a post's answers to upload and signature fields into what a submission keeps, storing the files that
     * came with the post: a list of `{uid, name, size, mimeType}` for an upload field; `{typed}`, `{drawing}`
     * (the upload's UID) or both for a signature. Returns the answers and the UIDs of the uploads to attach once
     * the submission is saved.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function prepare(Form $form, array $document, array $values): array
    {
        $uids = [];
        foreach ($this->fileFields($document) as $fieldUid => $field) {
            if (!array_key_exists($fieldUid, $values) || $values[$fieldUid] === null) {
                continue;
            }
            if ($field['type'] === 'signature') {
                $value = is_array($values[$fieldUid]) ? $values[$fieldUid] : [];
                $kept = isset($value['typed']) ? ['typed' => $value['typed']] : [];
                if (($value['drawing'] ?? null) instanceof IncomingFile) {
                    $checked = $this->inspect($field, $value['drawing'], self::KIND_SIGNATURE);
                    $stored = $this->store($form, $field, $checked, self::KIND_SIGNATURE);
                    $uids[] = $stored['uid'];
                    $kept['drawing'] = $stored['uid'];
                }
                $values[$fieldUid] = $kept !== [] ? $kept : null;
                continue;
            }
            $tokens = [];
            $files = [];
            foreach ((array)$values[$fieldUid] as $item) {
                if ($item instanceof IncomingFile) {
                    $stored = $this->store($form, $field, $this->inspect($field, $item));
                    $files[] = ['uid' => $stored['uid'], 'name' => $stored['name'], 'size' => $stored['size'], 'mimeType' => $stored['mimeType']];
                    $uids[] = $stored['uid'];
                } elseif (($uid = $this->verify($item, $fieldUid)) !== null) {
                    $tokens[] = $uid;
                }
            }
            foreach ($this->pending($form->id, $fieldUid, $tokens) as $row) {
                $files[] = ['uid' => $row['uid'], 'name' => $row['name'], 'size' => $row['size'], 'mimeType' => $row['mimeType']];
                $uids[] = $row['uid'];
            }
            $values[$fieldUid] = $files;
        }

        return [$values, $uids];
    }

    /**
     * Attaches uploads to the submission they came with: they're no longer pending, and don't expire.
     *
     * @param list<string> $uids
     */
    public function attach(array $uids, int $submissionId): void
    {
        if ($uids !== []) {
            Db::update(Table::UPLOADS, ['state' => self::ATTACHED, 'submissionId' => $submissionId, 'dateExpires' => null], ['uid' => $uids, 'state' => self::PENDING]);
        }
    }

    /**
     * Deletes a pending upload the visitor took back.
     */
    public function discard(Form $form, string $fieldUid, mixed $token): bool
    {
        $uid = $this->verify($token, $fieldUid);
        if ($uid === null) {
            return false;
        }
        $row = (new Query())->select(['id', 'assetId'])->from(Table::UPLOADS)
            ->where(['uid' => $uid, 'formId' => $form->id, 'state' => self::PENDING])->one();
        if ($row === null) {
            return false;
        }
        $this->delete([$row]);

        return true;
    }

    /**
     * Deletes uploads whose form was never sent in time, and those of submissions that are gone, with their
     * files. Runs with Craft's garbage collection.
     */
    public function deleteAbandoned(): int
    {
        $rows = (new Query())->select(['id', 'assetId'])->from(Table::UPLOADS)
            ->where(['and', ['state' => self::PENDING], ['<', 'dateExpires', Db::prepareDateForDb(new DateTime())]])
            ->orWhere(['and', ['state' => self::ATTACHED], ['submissionId' => null]])
            ->limit(500)
            ->all();
        $this->delete($rows);

        return count($rows);
    }

    /**
     * Deletes the files a draft's answers refer to, with the draft.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values A draft's answers, as a post holds them
     */
    public function deleteOfDraft(array $document, array $values): int
    {
        $uids = [];
        foreach ($this->fileFields($document) as $uid => $field) {
            foreach ((array)($values[$uid] ?? []) as $token) {
                if (is_string($token) && ($upload = $this->verify($token, $uid)) !== null) {
                    $uids[] = $upload;
                }
            }
        }
        $rows = $uids === [] ? [] : (new Query())->select(['id', 'assetId'])->from(Table::UPLOADS)->where(['uid' => $uids, 'state' => self::PENDING])->all();
        $this->delete($rows);

        return count($rows);
    }

    /**
     * The uploads of submissions, for {@see delete()}.
     *
     * @param list<int> $submissionIds
     * @return list<array{id: int|string, assetId: int|string|null}>
     */
    public function ofSubmissions(array $submissionIds): array
    {
        return $submissionIds === [] ? [] : (new Query())->select(['id', 'assetId'])->from(Table::UPLOADS)->where(['submissionId' => $submissionIds])->all();
    }

    /**
     * Deletes uploads with their files.
     *
     * @param list<array{id: int|string, assetId: int|string|null}> $rows From {@see ofSubmissions()}
     */
    public function delete(array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['assetId'] !== null && ($asset = Asset::find()->id((int)$row['assetId'])->status(null)->one()) !== null) {
                Craft::$app->getElements()->deleteElement($asset, true);
            }
            Db::delete(Table::UPLOADS, ['id' => (int)$row['id']]);
        }
    }

    /**
     * An attached upload, with its submission's ID, for a download.
     *
     * @return array{uid: string, name: string, mimeType: string, size: int, submissionId: int, assetId: int|null, kind: string}|null
     */
    public function attached(string $uid): ?array
    {
        $row = (new Query())->select(['uid', 'name', 'mimeType', 'size', 'submissionId', 'assetId', 'kind'])->from(Table::UPLOADS)
            ->where(['uid' => $uid, 'state' => self::ATTACHED])->andWhere(['not', ['submissionId' => null]])->one();

        return $row === null ? null : [
            'uid' => $row['uid'],
            'name' => $row['name'],
            'mimeType' => $row['mimeType'],
            'size' => (int)$row['size'],
            'submissionId' => (int)$row['submissionId'],
            'assetId' => $row['assetId'] !== null ? (int)$row['assetId'] : null,
            'kind' => $row['kind'],
        ];
    }

    /**
     * Where people who may see the submission download an upload, in the control panel.
     */
    public static function downloadUrl(string $uid): string
    {
        return \craft\helpers\UrlHelper::cpUrl("quick-forms/uploads/$uid");
    }

    /**
     * The contents of an upload's file, or null when its asset is gone.
     */
    public function contents(?int $assetId): ?string
    {
        $asset = $assetId !== null ? Asset::find()->id($assetId)->status(null)->one() : null;
        if ($asset === null) {
            return null;
        }
        try {
            return $asset->getContents();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Turns the files a post sent without the script into answers: each upload field's files join the tokens the
     * post holds for it, as {@see IncomingFile}s for the field to check.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function withFiles(array $document, array $input): array
    {
        foreach ($this->fileFields($document) as $field) {
            if ($field['type'] !== 'file') {
                continue;
            }
            $files = Compat::uploadedFiles($field['handle']);
            if ($files !== []) {
                $sent = $input[$field['handle']] ?? [];
                $input[$field['handle']] = [...array_values(array_filter(is_array($sent) ? $sent : [$sent], 'is_string')), ...$files];
            }
        }

        return $input;
    }

    /**
     * A form's upload and signature fields, by UID. They can't be inside groups, repeaters or tables.
     *
     * @param array<string, mixed> $document
     * @return array<string, array<string, mixed>>
     */
    public function fileFields(array $document): array
    {
        $fields = [];
        foreach ($document['pages'] as $page) {
            foreach ($page['rows'] as $row) {
                foreach ($row['fields'] as $field) {
                    if (in_array($field['type'], ['file', 'signature'], true)) {
                        $fields[$field['uid']] = $field;
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * A size for people, such as “2.4 MB”.
     */
    public static function size(int $bytes): string
    {
        $formatter = Craft::$app->getFormatter();
        $number = static fn(float $value): string => $formatter->asDecimal($value, $value >= 10 || floor($value) === $value ? 0 : 1);

        return match (true) {
            $bytes >= 1024 ** 3 => Craft::t('quick-forms', '{number} GB', ['number' => $number($bytes / 1024 ** 3)]),
            $bytes >= 1024 ** 2 => Craft::t('quick-forms', '{number} MB', ['number' => $number($bytes / 1024 ** 2)]),
            $bytes >= 1024 => Craft::t('quick-forms', '{number} KB', ['number' => $number($bytes / 1024)]),
            default => Craft::t('quick-forms', '{number} bytes', ['number' => $bytes]),
        };
    }

    /**
     * @param array<string, mixed> $field
     * @return array{errors: list<string>, path?: string, extension?: string, mimeType?: string, size?: int, name?: string}
     */
    private function check(array $field, IncomingFile $file, string $kind): array
    {
        $name = self::visitorName($file->name);
        $refuse = static fn(string $message): array => ['errors' => [$message]];
        if ($this->volume() === null) {
            return $refuse(Craft::t('quick-forms', 'This form can’t take files right now.', ['name' => $name]));
        }

        // 1. It arrived whole, and isn't too big or empty.
        $max = $kind === self::KIND_SIGNATURE ? 512 * 1024 : min(Compat::maxUploadBytes(), (int)round(max(0.1, (float)($field['settings']['maxSize'] ?? 5)) * 1024 * 1024));
        if (in_array($file->error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return $refuse(Craft::t('quick-forms', '“{name}” is too big. Files can be at most {max}.', ['name' => $name, 'max' => self::size($max)]));
        }
        if ($file->error !== UPLOAD_ERR_OK || !is_file($file->path)) {
            return $refuse(Craft::t('quick-forms', '“{name}” didn’t arrive whole. Try sending it again.', ['name' => $name]));
        }
        $size = (int)filesize($file->path);
        if ($size === 0) {
            return $refuse(Craft::t('quick-forms', '“{name}” is empty.', ['name' => $name]));
        }
        if ($size > $max) {
            return $refuse(Craft::t('quick-forms', '“{name}” is {size}. Files can be at most {max}.', ['name' => $name, 'size' => self::size($size), 'max' => self::size($max)]));
        }

        // 2. An extension the field takes, and nothing that runs anywhere in its name.
        $parts = explode('.', strtolower(basename(str_replace('\\', '/', $file->name))));
        $extension = $kind === self::KIND_SIGNATURE ? 'png' : (count($parts) > 1 ? (string)end($parts) : '');
        $extensions = $kind === self::KIND_SIGNATURE ? ['png'] : $this->extensions($field);
        if ($extension === '' || !in_array($extension, $extensions, true)) {
            return $refuse(Craft::t('quick-forms', '“{name}” isn’t a kind of file this field takes. It takes {list}.', ['name' => $name, 'list' => implode(', ', array_map(static fn($item) => ".$item", $extensions))]));
        }
        foreach (array_slice($parts, 1, -1) as $part) {
            if (in_array(trim($part), self::DENIED, true)) {
                return $refuse(Craft::t('quick-forms', '“{name}” has a second kind of file in its name. Rename it, then try again.', ['name' => $name]));
            }
        }

        // 3. Its content, and the type the browser declared, agree with its extension.
        $sniffed = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($file->path);
        $declared = strtolower(trim(explode(';', $file->declaredType)[0]));
        $types = self::TYPES[$extension];
        $declaredOk = $kind === self::KIND_SIGNATURE || in_array($declared, ['', 'application/octet-stream'], true) || in_array($declared, array_map('strtolower', [...$types, ...(self::DECLARED[$extension] ?? [])]), true);
        if (!in_array($sniffed, $types, true) || !$declaredOk) {
            Craft::info("An upload named as .$extension was refused: its content is $sniffed and the browser said $declared.", 'quick-forms');

            return $refuse(Craft::t('quick-forms', '“{name}” isn’t the kind of file its name says it is.', ['name' => $name]));
        }

        // 4 and 5. Images are drawn again; anything else may hold no markup near its start, where browsers look.
        $copy = $this->temporaryPath($extension);
        if (in_array($extension, self::IMAGES, true)) {
            $problem = $this->redraw($file->path, $copy, $extension, $name);
            if ($problem !== null) {
                return $refuse($problem);
            }
        } elseif ($extension === 'svg') {
            if (!$this->cleanSvg($file->path, $copy)) {
                return $refuse(Craft::t('quick-forms', '“{name}” couldn’t be read as an image.', ['name' => $name]));
            }
        } else {
            $start = (string)file_get_contents($file->path, false, null, 0, 1024);
            if (preg_match('/<\s*(?:script|html|body|head|iframe|object|embed|svg|meta|\?php)\b/i', $start) === 1) {
                return $refuse(Craft::t('quick-forms', '“{name}” holds code a browser could run, so it can’t be uploaded.', ['name' => $name]));
            }
            if (!copy($file->path, $copy)) {
                return $refuse(Craft::t('quick-forms', '“{name}” didn’t arrive whole. Try sending it again.', ['name' => $name]));
            }
        }

        // 6. The virus scanner, when there is one.
        $scan = Plugin::getInstance()->getScanner()->scan($copy);
        if ($scan === Scanner::INFECTED) {
            Craft::warning("An upload was refused by the virus scanner.", 'quick-forms');

            return $refuse(Craft::t('quick-forms', '“{name}” looks like it holds a virus, so it wasn’t kept.', ['name' => $name]));
        }
        if ($scan === Scanner::UNAVAILABLE && Plugin::getInstance()->getSettings()->whenScannerFails !== 'accept') {
            return $refuse(Craft::t('quick-forms', 'Files can’t be checked for viruses right now. Try again later.', ['name' => $name]));
        }

        return [
            'errors' => [],
            'path' => $copy,
            'extension' => $extension,
            'mimeType' => $sniffed === 'image/svg' ? 'image/svg+xml' : $sniffed,
            'size' => (int)filesize($copy),
            'name' => $kind === self::KIND_SIGNATURE ? 'signature.png' : $name,
        ];
    }

    /**
     * Draws an image again into a new file of the same type, upright, without its metadata or anything else that
     * isn't pixels. Null when it worked, else what's wrong, for the visitor.
     */
    private function redraw(string $from, string $to, string $extension, string $name): ?string
    {
        $unreadable = Craft::t('quick-forms', '“{name}” couldn’t be read as an image.', ['name' => $name]);
        $info = @getimagesize($from);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return $unreadable;
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            return Craft::t('quick-forms', '“{name}” has too many pixels to check. Make it smaller, then try again.', ['name' => $name]);
        }
        if (function_exists('imagecreatefromstring')) {
            $image = @imagecreatefromstring((string)file_get_contents($from));
            if ($image === false) {
                return $unreadable;
            }
            // Turn it the way the camera said, since that note goes with the metadata.
            $orientation = in_array($extension, ['jpg', 'jpeg'], true) && function_exists('exif_read_data') ? (int)(@exif_read_data($from)['Orientation'] ?? 1) : 1;
            $image = match ($orientation) {
                3 => imagerotate($image, 180, 0) ?: $image,
                6 => imagerotate($image, -90, 0) ?: $image,
                8 => imagerotate($image, 90, 0) ?: $image,
                default => $image,
            };
            if (in_array($extension, ['png', 'gif', 'webp'], true)) {
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            $written = match ($extension) {
                'png' => imagepng($image, $to, 6),
                'gif' => imagegif($image, $to),
                'webp' => imagewebp($image, $to, 90),
                default => imagejpeg($image, $to, 90),
            };

            return $written ? null : $unreadable;
        }
        if (class_exists(\Imagick::class)) {
            try {
                $image = new \Imagick($from);
                $image->autoOrient();
                $image->stripImage();
                $image->writeImage($to);

                return null;
            } catch (Throwable) {
                return $unreadable;
            }
        }

        return $unreadable;
    }

    /**
     * Writes an SVG image without scripts, event handlers or outside references, as Craft cleans SVG files.
     */
    private function cleanSvg(string $from, string $to): bool
    {
        if (!class_exists(\enshrined\svgSanitize\Sanitizer::class)) {
            return false;
        }
        $sanitizer = new \enshrined\svgSanitize\Sanitizer();
        $sanitizer->removeRemoteReferences(true);
        $clean = $sanitizer->sanitize((string)file_get_contents($from));

        return is_string($clean) && $clean !== '' && file_put_contents($to, $clean) !== false;
    }

    /**
     * A new file name in Craft's temp folder, which Craft accepts as an asset's source.
     */
    private function temporaryPath(string $extension): string
    {
        $folder = Craft::$app->getPath()->getTempPath() . '/quick-forms';
        FileHelper::createDirectory($folder);
        $path = $folder . '/' . bin2hex(random_bytes(12)) . '.' . $extension;
        $this->temporary[] = $path;

        return $path;
    }

    /**
     * A file's name as people see it: no folders, control characters or invisible marks, and not too long.
     */
    private static function visitorName(string $name): string
    {
        $name = basename(str_replace('\\', '/', mb_scrub($name, 'UTF-8')));
        $name = trim((string)preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name));

        return $name === '' ? 'file' : mb_substr($name, -200);
    }
}
