<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use DateTime;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Bounded;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * Answers kept before a form is sent, in the drafts table, never in a session:
 *
 * - **Resume links.** A visitor who chooses "Save and continue later" gets a link with a random token after `#`, so
 *   neither the site's cache nor its logs see it. Only a keyed hash of the token is stored, and the answers are
 *   encrypted with the site's key. The link works for the form's `resumeDays`, and once the form is sent it's gone.
 * - **Partial entries.** Forms with `savePartials` keep what a visitor has answered each time they go to another page,
 *   under a random key their browser holds for that visit, until they send the form or the form's retention period
 *   ends.
 */
final class Drafts extends Component
{
    public const RESUME = 'resume';
    public const PARTIAL = 'partial';

    /** What a token or key from a browser looks like. */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{22,64}$/';

    /**
     * Saved or partial answers one connection may write to a form in an hour, whatever the form's own limit: they
     * aren't checked, so each is a row.
     */
    public const WRITES_PER_HOUR = 120;

    /**
     * Keeps a visitor's answers for later, under the token they already have for this form, or a new one.
     *
     * @param array<string, mixed> $answers By field UID
     * @return array{token: string, expires: DateTime}
     */
    public function saveForLater(Form $form, Site $site, array $answers, ?string $pageUid, mixed $token = null): array
    {
        $days = (int)$form->document['settings']['resumeDays'];
        $expires = new DateTime("+$days days");
        if (!is_string($token) || $this->find($form, self::RESUME, $token) === null) {
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        }
        $this->write($form, $site, self::RESUME, $token, $answers, $pageUid, $expires);

        return ['token' => $token, 'expires' => $expires];
    }

    /**
     * The answers and page a resume token holds for a form, if it's valid and hasn't expired.
     *
     * @return array{answers: array<string, mixed>, page: string|null}|null
     */
    public function resume(Form $form, mixed $token): ?array
    {
        $row = is_string($token) ? $this->find($form, self::RESUME, $token) : null;
        if ($row === null) {
            return null;
        }
        $json = Compat::decrypt((string)$row['answers']);
        $answers = $json !== null ? json_decode($json, true) : null;

        return is_array($answers) ? ['answers' => $answers, 'page' => $row['pageUid']] : null;
    }

    /**
     * Keeps a visitor's unfinished answers, under the key their browser made for this visit.
     *
     * @param array<string, mixed> $answers By field UID
     */
    public function savePartial(Form $form, Site $site, string $key, array $answers, ?string $pageUid): void
    {
        $settings = $form->document['settings'];
        $days = (int)$settings['retentionDays'];
        $expires = new DateTime("+$days days");
        // A form that keeps answers until a date keeps unfinished ones no longer than its submissions.
        $until = DateTime::createFromFormat('!Y-m-d', (string)($settings['retentionUntil'] ?? ''));
        if ($until !== false && $until->modify('+1 day') < $expires) {
            $expires = $until;
        }
        $this->write($form, $site, self::PARTIAL, $key, $answers, $pageUid, $expires);
    }

    /**
     * Removes a resume link or partial entry, once the form it belongs to has been sent.
     */
    public function forget(Form $form, string $kind, mixed $token): void
    {
        if (is_string($token) && preg_match(self::TOKEN_PATTERN, $token) === 1) {
            Db::delete(Table::DRAFTS, ['formId' => $form->id, 'kind' => $kind, 'tokenHash' => $this->hash($kind, $token)]);
        }
    }

    /**
     * How many partial entries a form has.
     */
    public function countPartials(int $formId): int
    {
        return (int)(new Query())->from(Table::DRAFTS)->where(['formId' => $formId, 'kind' => self::PARTIAL])
            ->andWhere(['>', 'dateExpires', Db::prepareDateForDb(new DateTime())])->count();
    }

    /**
     * Removes what has expired. Run with Craft's garbage collection.
     */
    public function deleteExpired(): int
    {
        return Db::delete(Table::DRAFTS, ['<', 'dateExpires', Db::prepareDateForDb(new DateTime())]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(Form $form, string $kind, string $token): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        $row = (new Query())->from(Table::DRAFTS)
            ->where(['formId' => $form->id, 'kind' => $kind, 'tokenHash' => $this->hash($kind, $token)])
            ->andWhere(['>', 'dateExpires', Db::prepareDateForDb(new DateTime())])
            ->one();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $answers
     */
    private function write(Form $form, Site $site, string $kind, string $token, array $answers, ?string $pageUid, DateTime $expires): void
    {
        $hash = $this->hash($kind, $token);
        $row = [
            'siteId' => $site->id,
            'pageUid' => $pageUid,
            // The answers weren't checked: they're cut to a size a row can hold.
            'answers' => Compat::encrypt((string)json_encode(Bounded::answers($answers), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)),
            'dateExpires' => Db::prepareDateForDb($expires),
        ];
        $updated = Db::update(Table::DRAFTS, $row, ['tokenHash' => $hash, 'formId' => $form->id, 'kind' => $kind]);
        if ($updated === 0) {
            Db::insert(Table::DRAFTS, $row + ['formId' => $form->id, 'kind' => $kind, 'tokenHash' => $hash]);
        }
        $id = (new Query())->select(['id'])->from(Table::DRAFTS)->where(['tokenHash' => $hash, 'formId' => $form->id, 'kind' => $kind])->scalar();
        if ($id !== false && $id !== null) {
            Plugin::getInstance()->getPrivacy()->index(['draftId' => (int)$id], $form->id, $answers);
        }
    }

    /**
     * A draft's answers, for a person's data, or null when it can't be read.
     *
     * @return array<string, mixed>|null
     */
    public function answersOf(int $draftId): ?array
    {
        $encrypted = (new Query())->select(['answers'])->from(Table::DRAFTS)->where(['id' => $draftId])->scalar();
        $json = is_string($encrypted) ? Compat::decrypt($encrypted) : null;
        $answers = $json !== null ? json_decode($json, true) : null;

        return is_array($answers) ? $answers : null;
    }

    private function hash(string $kind, string $token): string
    {
        return hash_hmac('sha256', "$kind|$token", hash_hmac('sha256', 'quick-forms drafts', Compat::siteSecret(), true));
    }
}
