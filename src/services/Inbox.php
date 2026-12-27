<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use DateTime;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\db\SubmissionQuery;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * What the team does with submissions: statuses, assignees, notes, replies to the person who sent one, approval
 * steps, edits to the answers, and the activity log that records them.
 *
 * Every way in (the submission screen, its slide-out, bulk actions in the index, the console) goes through here, so
 * a status's permission is checked in one place, on the server. The log keeps names and labels, never answers.
 */
final class Inbox extends Component
{
    /** @var array<int, string|null> Names of users found during the request, null for no one */
    private array $userNames = [];

    public const SOURCE_CP = 'cp';
    public const SOURCE_SITE = 'site';
    public const SOURCE_CONSOLE = 'console';
    public const SOURCE_QUEUE = 'queue';

    public const NOTE = 'note';
    public const REPLY = 'reply';
    public const APPROVAL = 'approval';

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    /** Replies one person can send in an hour. */
    public const REPLIES_PER_HOUR = 20;

    public const MAX_NOTE = 10000;
    public const MAX_STEPS = 5;
    public const MAX_APPROVERS = 20;

    /** How long a link to change one's answers works, at most. */
    public const MAX_EDIT_DAYS = 90;

    // Statuses
    // -------------------------------------------------------------------------

    /**
     * Whether a user may move a submission from its status to another: they may edit submissions, and hold the
     * permission of each restricted status involved.
     */
    public function canSetStatus(Submission $submission, string $toUid, User $user): bool
    {
        $statuses = Plugin::getInstance()->getStatuses();
        $from = $statuses->of($submission->statusUid);
        $to = $statuses->get($toUid);
        if ($to === null || !Permissions::can(Permissions::EDIT_SUBMISSIONS, $user)) {
            return false;
        }
        foreach ([$from, $to] as $status) {
            if ($status !== null && $status['restricted'] && !Permissions::can(Permissions::setStatus($status['uid']), $user)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The statuses a user may give a submission, with the one it has.
     *
     * @return list<array{uid: string, name: string, handle: string, color: string, sortOrder: int, isDefault: bool, restricted: bool, public: bool}>
     */
    public function statusesFor(Submission $submission, User $user): array
    {
        $current = Plugin::getInstance()->getStatuses()->of($submission->statusUid);
        $allowed = [];
        foreach (Plugin::getInstance()->getStatuses()->all() as $status) {
            if ($status['uid'] === ($current['uid'] ?? null) || $this->canSetStatus($submission, $status['uid'], $user)) {
                $allowed[] = $status;
            }
        }

        return $allowed;
    }

    /**
     * Moves a submission to a status. With a user, their permissions are checked; without one (approval steps, the
     * console), it's the workflow's own doing.
     *
     * @return bool Whether it moved; false when the user may not, or it was there already
     */
    public function setStatus(Submission $submission, string $toUid, ?User $user, string $source = self::SOURCE_CP): bool
    {
        $statuses = Plugin::getInstance()->getStatuses();
        $from = $statuses->of($submission->statusUid);
        $to = $statuses->get($toUid);
        if ($to === null || ($user !== null && !$this->canSetStatus($submission, $toUid, $user))) {
            return false;
        }
        if (($from['uid'] ?? null) === $to['uid']) {
            return false;
        }
        $submission->statusUid = $to['uid'];
        $this->save($submission);
        $this->log('status', $submission, $user, $source, ['from' => $from['name'] ?? '', 'to' => $to['name']]);

        return true;
    }

    // Assignees
    // -------------------------------------------------------------------------

    /**
     * The people a submission can be assigned to: those who may see submissions.
     *
     * @return User[]
     */
    public function assignableUsers(): array
    {
        /** @var User[] $users */
        $users = User::find()->can(Permissions::VIEW_SUBMISSIONS)->status(User::STATUS_ACTIVE)->limit(500)->all();
        usort($users, static fn(User $a, User $b): int => strcasecmp(self::userName($a), self::userName($b)));

        return $users;
    }

    /**
     * Gives a submission to someone, or to no one.
     *
     * @return bool Whether it changed; false when the user may not, or the assignee can't see submissions
     */
    public function assign(Submission $submission, ?int $assigneeId, ?User $user, string $source = self::SOURCE_CP): bool
    {
        if ($user !== null && !Permissions::can(Permissions::EDIT_SUBMISSIONS, $user)) {
            return false;
        }
        $assignee = null;
        if ($assigneeId !== null) {
            $assignee = User::find()->id($assigneeId)->status(User::STATUS_ACTIVE)->one();
            if (!$assignee instanceof User || !Permissions::can(Permissions::VIEW_SUBMISSIONS, $assignee)) {
                return false;
            }
        }
        if ($submission->assigneeId === $assigneeId) {
            return false;
        }
        $submission->assigneeId = $assigneeId;
        $this->save($submission);
        $this->log('assigned', $submission, $user, $source, ['to' => $assignee !== null ? self::userName($assignee) : null]);

        return true;
    }

    // Notes and replies
    // -------------------------------------------------------------------------

    /**
     * Adds a note only the team sees.
     */
    public function addNote(Submission $submission, User $user, string $body): ?int
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        if ($body === '' || mb_strlen($body) > self::MAX_NOTE || !Permissions::can(Permissions::EDIT_SUBMISSIONS, $user)) {
            return null;
        }

        return $this->writeNote($submission, $user, self::NOTE, $body, []);
    }

    /**
     * The submission's notes, replies and approval decisions, oldest first, with who wrote them.
     *
     * @return list<array{id: int, kind: string, body: string, meta: array<string, mixed>, userName: string, date: DateTime}>
     */
    public function notes(Submission $submission): array
    {
        $rows = (new Query())
            ->select(['id', 'userId', 'kind', 'body', 'meta', 'dateCreated'])
            ->from(Table::NOTES)
            ->where(['submissionId' => $submission->id])
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        $names = $this->userNames(array_column($rows, 'userId'));

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'kind' => (string)$row['kind'],
            'body' => (string)$row['body'],
            'meta' => Plugin::getInstance()->getEncryption()->decryptAnswers(is_array($meta = is_string($row['meta']) ? json_decode($row['meta'], true) : $row['meta']) ? $meta : []),
            'userName' => $names[(int)$row['userId']] ?? Craft::t('quick-forms', 'Someone no longer here'),
            'date' => new DateTime((string)$row['dateCreated'], new \DateTimeZone('UTC')),
        ], $rows);
    }

    /**
     * The address a reply goes to: the first email field's answer.
     */
    public function replyAddress(Submission $submission): ?string
    {
        $form = $submission->getForm();
        if ($form === null) {
            return null;
        }
        $answers = $submission->getAnswers();
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($form->document) as $uid => $field) {
            $answer = $answers[$uid] ?? null;
            if ($field['type'] === 'email' && is_string($answer) && Notifications::validAddresses($answer) === [trim($answer)]) {
                return trim($answer);
            }
        }

        return null;
    }

    /**
     * Whether the user can send another reply this hour. Counts the attempt.
     */
    public function allowReply(int $userId): bool
    {
        return Compat::countHit("reply|$userId", 3600) <= self::REPLIES_PER_HOUR;
    }

    /**
     * Sends a reply to the person who sent the submission, from the site's sender with the user's own address to
     * answer to, and keeps it with the submission. The message has the same formatting and placeholders as
     * notifications.
     *
     * @return int|null The email's row, or null when there's no address or the user may not
     */
    public function reply(Submission $submission, User $user, string $subject, string $message): ?int
    {
        $plugin = Plugin::getInstance();
        $to = $this->replyAddress($submission);
        $form = $submission->getForm();
        $subject = Notifications::oneLine($subject);
        $message = trim(str_replace(["\r\n", "\r"], "\n", $message));
        if ($to === null || $form === null || $subject === '' || $message === '' || mb_strlen($message) > Notifications::MAX_BODY
            || !Permissions::can(Permissions::EDIT_SUBMISSIONS, $user)) {
            return null;
        }
        $site = ($submission->fromSiteId !== null ? Craft::$app->getSites()->getSiteById($submission->fromSiteId) : null)
            ?? Craft::$app->getSites()->getPrimarySite();
        $notifications = $plugin->getNotifications();
        $document = $plugin->getDocuments()->normalize($form->document);
        $context = $notifications->context($document, $submission->getAnswers(), $site, $submission);
        $from = Compat::mailFrom($site->id);
        $replyTo = is_string($user->email) && Notifications::validAddresses($user->email) === [$user->email] ? $user->email : null;
        $emails = $plugin->getEmails();
        $html = Compat::withLanguage($submission->language ?: $site->language, static fn(): string => $notifications->layout('', $subject, $notifications->bodyHtml($message, $context), $document, $site));
        $id = $emails->create([
            'formId' => $form->id,
            'submissionId' => $submission->id,
            'kind' => Emails::KIND_REPLY,
            'siteId' => $site->id,
            'language' => $submission->language ?: $site->language,
            'fromName' => $from['name'],
            'fromEmail' => $from['email'],
            'recipients' => [['email' => $to, 'visitor' => true]],
            'replyTo' => $replyTo,
            'subject' => $subject,
            'htmlBody' => $html,
            'textBody' => $notifications->bodyText($message, $context),
            'userId' => $user->id,
        ]);
        $emails->queue($id);
        // The address may be an encrypted field's answer.
        $encryption = Plugin::getInstance()->getEncryption();
        $this->writeNote($submission, $user, self::REPLY, $message, ['emailId' => $id, 'subject' => $subject, 'to' => $encryption->coversForm($submission->formId) ? $encryption->encryptValue($to) : $to]);
        $this->log('reply', $submission, $user, self::SOURCE_CP, ['subject' => $subject]);

        return $id;
    }

    // Approvals
    // -------------------------------------------------------------------------

    /**
     * A form's approval steps, each with the users who may approve it.
     *
     * @return list<array{uid: string, name: string, approvers: string[]}>
     */
    public function steps(Form $form): array
    {
        $steps = $form->document['settings']['approvalSteps'] ?? [];

        return is_array($steps) ? array_values(array_filter($steps, 'is_array')) : [];
    }

    /**
     * Starts the form's approval steps for a new submission, and asks the first step's approvers.
     */
    public function startApproval(Submission $submission): void
    {
        $form = $submission->getForm();
        if ($form === null || $this->steps($form) === []) {
            return;
        }
        $submission->approvalState = self::PENDING;
        $submission->approvalStep = 0;
        $this->save($submission);
        $this->askApprovers($submission, $form, 0);
    }

    /**
     * The people who may decide a step: its approvers who may see submissions.
     *
     * @return User[]
     */
    public function approvers(Form $form, int $step): array
    {
        $uids = $this->steps($form)[$step]['approvers'] ?? [];
        if ($uids === []) {
            return [];
        }
        /** @var User[] $users */
        $users = User::find()->uid($uids)->status(User::STATUS_ACTIVE)->all();

        return array_values(array_filter($users, static fn(User $user): bool => Permissions::can(Permissions::VIEW_SUBMISSIONS, $user)));
    }

    /**
     * Whether the user may decide the submission's current step: one of its approvers, or an admin.
     */
    public function canApprove(Submission $submission, User $user): bool
    {
        $form = $submission->getForm();
        if ($form === null || $submission->approvalState !== self::PENDING || $submission->approvalStep === null
            || !Permissions::can(Permissions::VIEW_SUBMISSIONS, $user)) {
            return false;
        }
        if ($user->admin) {
            return true;
        }

        return in_array($user->uid, $this->steps($form)[$submission->approvalStep]['approvers'] ?? [], true);
    }

    /**
     * Approves or rejects the current step. Approving moves on to the next step and asks its approvers, or ends the
     * steps; either end can set a status, which the workflow sets whatever the user's status permissions.
     */
    public function decide(Submission $submission, User $user, bool $approve, string $note = ''): bool
    {
        $form = $submission->getForm();
        if ($form === null || !$this->canApprove($submission, $user)) {
            return false;
        }
        $steps = $this->steps($form);
        $step = (int)$submission->approvalStep;
        $note = mb_substr(trim(str_replace(["\r\n", "\r"], "\n", $note)), 0, self::MAX_NOTE);
        $this->writeNote($submission, $user, self::APPROVAL, $note, [
            'step' => $step,
            'stepName' => (string)($steps[$step]['name'] ?? ''),
            'decision' => $approve ? self::APPROVED : self::REJECTED,
        ]);
        $this->log('approval', $submission, $user, self::SOURCE_CP, [
            'step' => (string)($steps[$step]['name'] ?? ''),
            'decision' => $approve ? self::APPROVED : self::REJECTED,
        ]);
        $settings = $form->document['settings'];
        if ($approve && isset($steps[$step + 1])) {
            $submission->approvalStep = $step + 1;
            $this->save($submission);
            $this->askApprovers($submission, $form, $step + 1);

            return true;
        }
        $submission->approvalState = $approve ? self::APPROVED : self::REJECTED;
        $submission->approvalStep = null;
        $this->save($submission);
        $statusUid = (string)($settings[$approve ? 'approvedStatus' : 'rejectedStatus'] ?? '');
        if ($statusUid !== '') {
            $this->setStatus($submission, $statusUid, null, self::SOURCE_QUEUE);
        }

        return true;
    }

    /**
     * Pairs of form and step that a user approves, for the "Waiting for my approval" list.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function approvableBy(User $user): array
    {
        $pairs = [];
        foreach (Plugin::getInstance()->getForms()->all() as $form) {
            foreach ($this->steps($form) as $i => $step) {
                if ($user->admin || in_array($user->uid, $step['approvers'] ?? [], true)) {
                    $pairs[] = [(int)$form->id, $i];
                }
            }
        }

        return $pairs;
    }

    private function askApprovers(Submission $submission, Form $form, int $step): void
    {
        $to = array_values(array_filter(array_map(static fn(User $user): ?string => is_string($user->email) && $user->email !== '' ? $user->email : null, $this->approvers($form, $step))));
        if ($to === []) {
            return;
        }
        $steps = $this->steps($form);
        $formName = Craft::t('site', $form->name);
        Plugin::getInstance()->getAlerts()->message(Emails::KIND_APPROVAL, $to, Craft::t('quick-forms', 'A submission to “{form}” is waiting for your approval', ['form' => $formName]), [
            Craft::t('quick-forms', '“{submission}”, sent to {form}, is at step {step} of {steps}: {name}.', [
                'submission' => (string)$submission->title,
                'form' => $formName,
                'step' => $step + 1,
                'steps' => count($steps),
                'name' => (string)($steps[$step]['name'] ?? ''),
            ]),
            Craft::t('quick-forms', 'Approve or reject it here: {url}', ['url' => UrlHelper::cpUrl("quick-forms/submissions/$submission->id")]),
        ], (int)$form->id, (int)$submission->id);
    }

    // Editing answers
    // -------------------------------------------------------------------------

    /**
     * Changes a submission's answers from posted ones (by field handle), checked as a post to the form would be
     * against the form as it is now. Files and signatures keep what they were; answers to fields the form no longer
     * has are kept as they are. With `$onlySent`, as from the control panel's form, a field that wasn't posted
     * keeps its answer too.
     *
     * @param array<string, mixed> $input
     * @return array<string, string[]> Errors by field UID; empty when it was saved
     */
    public function saveAnswers(Submission $submission, array $input, ?User $user, string $source = self::SOURCE_CP, bool $onlySent = false): array
    {
        $plugin = Plugin::getInstance();
        $form = $submission->getForm();
        if ($form === null) {
            return ['' => [Craft::t('quick-forms', 'This submission’s form no longer exists.')]];
        }
        $document = $plugin->getDocuments()->normalize($form->document);
        $old = $submission->getAnswers();
        $kept = [];
        $values = $plugin->getSubmit()->answersFrom($document, $input);
        foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
            $sent = array_key_exists((string)$field['handle'], $input) && ($input[$field['handle']] !== null);
            if (self::keepsAnswer($field) || ($onlySent && !$sent && !$plugin->getFieldTypes()->of($field)::isComputed())) {
                $kept[] = $uid;
                $values[$uid] = $old[$uid] ?? null;
            }
        }
        [$logic, $errors] = $plugin->getSubmit()->checkAnswers($document, $values);
        $errors = array_diff_key($errors, array_flip($kept));
        if ($errors !== []) {
            return $errors;
        }
        $new = $logic['values'];
        foreach ($kept as $uid) {
            if (array_key_exists($uid, $old)) {
                $new[$uid] = $old[$uid];
            }
        }
        $answers = $old;
        $changed = [];
        $fields = $plugin->getDocuments()->fieldsOf($document);
        foreach ($fields as $uid => $field) {
            if (!$plugin->getFieldTypes()->of($field)::hasValue()) {
                continue;
            }
            $before = $old[$uid] ?? null;
            $after = $new[$uid] ?? null;
            if (json_encode($before) !== json_encode($after)) {
                $changed[] = (string)($field['label'] ?? $field['handle']);
            }
            if ($after === null) {
                unset($answers[$uid]);
            } else {
                $answers[$uid] = $after;
            }
        }
        if ($changed === []) {
            return [];
        }
        $submission->setAnswers($answers);
        $submission->title = $plugin->getSubmit()->summary($document, $answers);
        $this->save($submission);
        $this->log('edited', $submission, $user, $source, ['fields' => array_slice($changed, 0, 50)]);

        return [];
    }

    /**
     * Whether a field's answer stays as it is when the answers are edited: files and signatures, which only come
     * with a visitor's post, and products, which went to the cart as they were.
     *
     * @param array<string, mixed> $field
     */
    public static function keepsAnswer(array $field): bool
    {
        // A product went to the cart as it was first chosen.
        return in_array($field['type'] ?? '', ['file', 'signature', 'product'], true);
    }

    /**
     * Whether the control panel's form can change a field's answer: one of plain text, a number, a date, choices
     * or a consent box. Groups, repeaters, tables, files, signatures and calculations keep theirs there.
     *
     * @param array<string, mixed> $field
     */
    public static function editableInCp(array $field): bool
    {
        if (self::keepsAnswer($field)) {
            return false;
        }
        $type = Plugin::getInstance()->getFieldTypes()->of($field);

        return !$type::isComputed() && in_array($type::valueKind(), ['text', 'number', 'date', 'choice', 'list', 'bool'], true);
    }

    /**
     * A token for the link that lets the person who sent a submission change their answers until it expires:
     * the submission's ID, the expiry and a signature of both with the submission's UID, in 32 characters.
     */
    public function editToken(Submission $submission, ?int $expires = null): string
    {
        $form = $submission->getForm();
        $days = (int)($form->document['settings']['editDays'] ?? 7);
        $expires ??= time() + max(1, min(self::MAX_EDIT_DAYS, $days)) * 86400;
        $data = pack('NN', (int)$submission->id, $expires);

        return rtrim(strtr(base64_encode($data . $this->editSignature($data, (string)$submission->uid)), '+/', '-_'), '=');
    }

    /**
     * The submission an edit token is for, if it's genuine, unexpired, and of a form that still allows editing.
     */
    public function submissionForEditToken(Form $form, mixed $token): ?Submission
    {
        if (!is_string($token) || preg_match('/^[A-Za-z0-9_-]{32}$/', $token) !== 1 || !($form->document['settings']['allowEditing'] ?? false)) {
            return null;
        }
        // A payment was worked out from the answers: they can't change after it.
        if (Plugin::getInstance()->getPayments()->fieldOf($form->document) !== null) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== 24) {
            return null;
        }
        $unpacked = unpack('Nid/Nexpires', substr($raw, 0, 8));
        if ($unpacked === false || $unpacked['expires'] < time()) {
            return null;
        }
        $submission = Submission::find()->id($unpacked['id'])->formId($form->id)->status(null)->one();
        if (!$submission instanceof Submission || !hash_equals($this->editSignature(substr($raw, 0, 8), (string)$submission->uid), substr($raw, 8))) {
            return null;
        }

        return $submission;
    }

    /**
     * The link to change a submission's answers: the page it was sent from, with the token in the fragment, so it
     * never reaches a server's log or a cache. Null when the form doesn't allow it.
     */
    public function editUrl(Submission $submission): ?string
    {
        $form = $submission->getForm();
        $page = $submission->getMeta()['page'] ?? null;
        if ($form === null || !($form->document['settings']['allowEditing'] ?? false) || !is_string($page) || $page === '') {
            return null;
        }
        $site = $submission->fromSiteId !== null ? Craft::$app->getSites()->getSiteById($submission->fromSiteId) : null;
        $base = rtrim((string)($site ?? Craft::$app->getSites()->getPrimarySite())->getBaseUrl(), '/');
        $origin = preg_match('#^(https?://[^/]+)#i', $base, $match) === 1 ? $match[1] : $base;

        return $origin . $page . '#qf-edit=' . substr((string)$form->uid, 0, 8) . '.' . $this->editToken($submission);
    }

    /**
     * Text with the tokens of links to change answers taken out: for copies of emails that people other than the
     * visitor read, such as the email log and previews. Anyone with a token could change the answers.
     */
    public static function withoutEditTokens(string $text): string
    {
        return (string)preg_replace('/(#qf-edit=)[A-Za-z0-9]{8}\.[A-Za-z0-9_-]{32}/', '$1…', $text);
    }

    private function editSignature(string $data, string $uid): string
    {
        return substr(hash_hmac('sha256', $data . '|' . $uid, hash_hmac('sha256', 'quick-forms|edit', Compat::siteSecret(), true), true), 0, 16);
    }

    // Public submissions
    // -------------------------------------------------------------------------

    /**
     * A form's submissions that may show on the site: only for forms that allow it, only those with a public status,
     * newest first, and only the answers to the fields the form lists, as text. Files and signatures never show.
     *
     * @return list<array{id: int, date: \DateTime|null, answers: array<string, string>}>
     */
    public function publicSubmissions(Form $form, int $limit = 20, int $offset = 0): array
    {
        $query = $this->publicQuery($form);
        if ($query === null) {
            return [];
        }
        $plugin = Plugin::getInstance();
        $fields = $this->publicFields($form);
        $list = [];
        /** @var Submission $submission */
        foreach ($query->limit(max(1, min(100, $limit)))->offset(max(0, $offset))->all() as $submission) {
            $answers = $submission->getAnswers();
            $shown = [];
            foreach ($fields as $uid => $field) {
                $shown[$field['handle']] = $plugin->getFieldTypes()->of($field)->valueAsText($answers[$uid] ?? null);
            }
            $list[] = ['id' => (int)$submission->id, 'date' => $submission->dateCreated, 'answers' => $shown];
        }

        return $list;
    }

    /**
     * How many submissions {@see publicSubmissions()} can list.
     */
    public function publicCount(Form $form): int
    {
        return (int)($this->publicQuery($form)?->count() ?? 0);
    }

    /**
     * @return SubmissionQuery<Submission>|null
     */
    private function publicQuery(Form $form): ?SubmissionQuery
    {
        $handles = array_values(array_column(array_filter(Plugin::getInstance()->getStatuses()->all(), static fn(array $status): bool => $status['public']), 'handle'));
        if (!($form->document['settings']['publicSubmissions'] ?? false) || $handles === [] || $this->publicFields($form) === []) {
            return null;
        }

        return Submission::find()->formId($form->id)->status($handles)->newestFirst();
    }

    /**
     * The fields a form lets show on the site, by UID: those it lists, leaving out files and signatures.
     *
     * @return array<string, array<string, mixed>>
     */
    private function publicFields(Form $form): array
    {
        $plugin = Plugin::getInstance();
        $handles = array_filter(array_map('trim', explode(',', (string)($form->document['settings']['publicFields'] ?? ''))));
        $fields = [];
        foreach ($plugin->getDocuments()->fieldsOf($form->document) as $uid => $field) {
            if (in_array($field['handle'], $handles, true) && !self::keepsAnswer($field) && $plugin->getFieldTypes()->of($field)::hasValue()) {
                $fields[$uid] = $field;
            }
        }

        return $fields;
    }

    // Activity
    // -------------------------------------------------------------------------

    /**
     * Records what happened to a submission, or to a form's submissions.
     *
     * @param array<string, mixed> $details Names and labels, never answers
     */
    public function log(string $action, ?Submission $submission, ?User $user, string $source, array $details = [], ?int $formId = null): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        Db::insert(Table::ACTIVITY, [
            'formId' => $formId ?? $submission?->formId,
            'submissionId' => $submission?->id,
            'userId' => $user?->id,
            'action' => mb_substr($action, 0, 40),
            'source' => $source,
            'details' => Compat::json($details),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);
    }

    /**
     * Everything that happened to a submission, oldest first: when and where it was sent, its emails, and the log.
     *
     * @return list<array{date: DateTime, text: string, kind: string}>
     */
    public function timeline(Submission $submission): array
    {
        $items = [];
        $page = $submission->getMeta()['page'] ?? null;
        $items[] = [
            'date' => $submission->dateCreated ?? new DateTime(),
            'kind' => 'sent',
            'text' => is_string($page) && $page !== ''
                ? Craft::t('quick-forms', 'Sent from {page}', ['page' => $page])
                : Craft::t('quick-forms', 'Sent'),
        ];
        $emails = (new Query())
            ->select(['id', 'kind', 'state', 'subject', 'recipients', 'error', 'dateCreated', 'dateSent'])
            ->from(Table::EMAILS)
            ->where(['submissionId' => $submission->id])
            ->orderBy(['id' => SORT_ASC])
            ->limit(200)
            ->all();
        $log = Plugin::getInstance()->getEmails();
        foreach ($emails as $email) {
            $email['subject'] = (string)$log->readBody($email['subject']);
            $to = implode(', ', array_column(json_decode((string)$log->readBody($email['recipients']), true) ?: [], 'email'));
            $items[] = [
                'date' => new DateTime((string)($email['dateSent'] ?? $email['dateCreated']), new \DateTimeZone('UTC')),
                'kind' => 'email',
                'emailId' => (int)$email['id'],
                'text' => match ($email['state']) {
                    Emails::SENT => Craft::t('quick-forms', 'Email “{subject}” sent to {to}', ['subject' => $email['subject'], 'to' => $to]),
                    Emails::FAILED => Craft::t('quick-forms', 'Email “{subject}” to {to} failed: {error}', ['subject' => $email['subject'], 'to' => $to, 'error' => (string)$email['error']]),
                    Emails::SKIPPED => Craft::t('quick-forms', 'Email “{subject}” not sent: {error}', ['subject' => $email['subject'], 'error' => (string)$email['error']]),
                    default => Craft::t('quick-forms', 'Email “{subject}” to {to} waiting to be sent', ['subject' => $email['subject'], 'to' => $to]),
                },
            ];
        }
        $rows = (new Query())
            ->select(['userId', 'action', 'source', 'details', 'dateCreated'])
            ->from(Table::ACTIVITY)
            ->where(['submissionId' => $submission->id])
            ->orderBy(['id' => SORT_ASC])
            ->limit(500)
            ->all();
        $names = $this->userNames(array_column($rows, 'userId'));
        foreach ($rows as $row) {
            $details = is_array($row['details']) ? $row['details'] : (json_decode((string)$row['details'], true) ?: []);
            $who = $row['userId'] !== null
                ? ($names[(int)$row['userId']] ?? Craft::t('quick-forms', 'Someone no longer here'))
                : ($row['source'] === self::SOURCE_SITE ? Craft::t('quick-forms', 'the person who sent it') : Craft::t('quick-forms', 'the approval steps'));
            $text = match ($row['action']) {
                'status' => Craft::t('quick-forms', 'Status changed from “{from}” to “{to}” by {who}', ['from' => $details['from'] ?? '', 'to' => $details['to'] ?? '', 'who' => $who]),
                'assigned' => ($details['to'] ?? null) !== null
                    ? Craft::t('quick-forms', 'Assigned to {name} by {who}', ['name' => $details['to'], 'who' => $who])
                    : Craft::t('quick-forms', 'Unassigned by {who}', ['who' => $who]),
                'edited' => Craft::t('quick-forms', 'Answers changed by {who}: {fields}', ['who' => $who, 'fields' => implode(', ', (array)($details['fields'] ?? []))]),
                'reply' => Craft::t('quick-forms', 'Reply “{subject}” sent by {who}', ['subject' => $details['subject'] ?? '', 'who' => $who]),
                'approval' => ($details['decision'] ?? '') === self::APPROVED
                    ? Craft::t('quick-forms', '“{step}” approved by {who}', ['step' => $details['step'] ?? '', 'who' => $who])
                    : Craft::t('quick-forms', '“{step}” rejected by {who}', ['step' => $details['step'] ?? '', 'who' => $who]),
                'resent' => Craft::t('quick-forms', 'Notifications sent again by {who}', ['who' => $who]),
                'paid' => Craft::t('quick-forms', '{amount} paid with {provider}', ['amount' => $details['amount'] ?? '', 'provider' => $details['provider'] ?? '']),
                'paymentFailed' => Craft::t('quick-forms', 'Payment of {amount} with {provider} failed', ['amount' => $details['amount'] ?? '', 'provider' => $details['provider'] ?? '']),
                'paymentCancelled' => Craft::t('quick-forms', 'Payment of {amount} with {provider} cancelled', ['amount' => $details['amount'] ?? '', 'provider' => $details['provider'] ?? '']),
                'paymentRefunded' => Craft::t('quick-forms', '{amount} refunded with {provider}', ['amount' => $details['amount'] ?? '', 'provider' => $details['provider'] ?? '']),
                default => (string)$row['action'],
            };
            $items[] = ['date' => new DateTime((string)$row['dateCreated'], new \DateTimeZone('UTC')), 'kind' => (string)$row['action'], 'text' => $text];
        }
        usort($items, static fn(array $a, array $b): int => $a['date'] <=> $b['date']);

        return $items;
    }

    /**
     * Sends a submission's notifications again, as they went: a copy of the last email of each.
     *
     * @return int How many were queued
     */
    public function resendNotifications(Submission $submission, User $user): int
    {
        if (!Permissions::can(Permissions::EDIT_SUBMISSIONS, $user)) {
            return 0;
        }
        $last = (new Query())
            ->select(['MAX([[id]])'])
            ->from(Table::EMAILS)
            ->where(['submissionId' => $submission->id, 'kind' => Emails::KIND_NOTIFICATION, 'forget' => false])
            ->groupBy(['notificationUid'])
            ->column();
        $count = 0;
        foreach ($last as $id) {
            if (Plugin::getInstance()->getEmails()->resend((int)$id, (int)$user->id) !== null) {
                $count++;
            }
        }
        if ($count > 0) {
            $this->log('resent', $submission, $user, self::SOURCE_CP);
        }

        return $count;
    }

    // Helpers
    // -------------------------------------------------------------------------

    public static function userName(User $user): string
    {
        $name = trim((string)($user->fullName ?? ''));

        return $name !== '' ? $name : (string)$user->username;
    }

    /**
     * @param array<int|string|null> $ids
     * @return array<int, string>
     */
    public function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $missing = array_values(array_diff($ids, array_keys($this->userNames)));
        if ($missing !== []) {
            // Remembered for the request: an index page asks for each row's.
            $this->userNames += array_fill_keys($missing, null);
            /** @var User $user */
            foreach (User::find()->id($missing)->status(null)->all() as $user) {
                $this->userNames[(int)$user->id] = self::userName($user);
            }
        }

        return array_filter(array_intersect_key($this->userNames, array_flip($ids)), is_string(...));
    }

    private function save(Submission $submission): void
    {
        if (!Craft::$app->getElements()->saveElement($submission, false)) {
            throw new \RuntimeException("Couldn’t save submission $submission->id.");
        }
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function writeNote(Submission $submission, User $user, string $kind, string $body, array $meta): int
    {
        $now = Db::prepareDateForDb(new DateTime());
        Db::insert(Table::NOTES, [
            'submissionId' => $submission->id,
            'userId' => $user->id,
            'kind' => $kind,
            'body' => $body,
            'meta' => Compat::json($meta),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);

        return (int)Craft::$app->getDb()->getLastInsertID(Table::NOTES);
    }
}
