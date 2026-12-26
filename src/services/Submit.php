<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\models\Site;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;

/**
 * The submission pipeline. A post goes through fixed stages, in this order:
 *
 * 1. decode and verify tokens (the signed start stamp);
 * 2. spam checks that need no answers, and the rate limit ({@see Spam});
 * 3. validate the answers against the form version, then the spam checks on valid answers;
 * 4. recompute conditions and calculations (phase 5);
 * 5. store;
 * 6. write delivery rows (emails, integrations: phases 7 and 9);
 * 7. queue them by ID.
 *
 * Nothing is created before stage 5, so a rejected post costs no more than reading the form, and spam costs one
 * row in the spam table. What the visitor
 * sees next comes from the form's settings, never from the request.
 */
final class Submit extends Component
{
    /**
     * @param array<string, mixed> $input The posted body: answers by field handle, and the plugin's own `qf` values
     */
    public function submit(Form $form, array $input, Site $site): SubmitResult
    {
        $plugin = Plugin::getInstance();
        $translations = $plugin->getTranslations();
        $document = $translations->apply($form->document, $translations->forSite($form->id, $site));

        return Compat::withLanguage($site->language, fn(): SubmitResult => $this->run($form, $document, $input, $site));
    }

    /**
     * The form a visitor may send, by the UID their post names: one that exists and is on.
     */
    public function postableForm(mixed $uid): ?Form
    {
        $form = is_string($uid) && $uid !== '' ? Plugin::getInstance()->getForms()->getByUid($uid) : null;

        return $form !== null && $form->isEnabled() ? $form : null;
    }

    /**
     * A result as the front-end core reads it. Errors are by field handle, which is what the page knows.
     *
     * @return array<string, mixed>
     */
    public function json(Form $form, SubmitResult $result): array
    {
        if ($result->success) {
            return array_filter(['success' => true, 'message' => $result->message, 'redirect' => $result->redirect], static fn($value) => $value !== null);
        }
        $errors = [];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($form->document) as $field) {
            if (isset($result->errors[$field['uid']])) {
                $errors[$field['handle']] = $result->errors[$field['uid']];
            }
        }

        return ['success' => false, 'message' => $result->formError, 'errors' => (object)$errors];
    }

    /**
     * Where a form's address after submitting leads, with its placeholders filled in, or null if the filled-in
     * address isn't one the form may send visitors to. Answers can only change the path and query: they're
     * encoded, and the result must keep the address's own host.
     *
     * @param array<string, mixed> $context As for {@see Placeholders::resolve()}
     */
    public function redirectUrl(string $template, array $context): ?string
    {
        $plugin = Plugin::getInstance();
        $documents = $plugin->getDocuments();
        if (!$documents->isRedirectUrl($template)) {
            return null;
        }
        $url = $plugin->getPlaceholders()->resolve($template, $context, Placeholders::URL);
        if (!$documents->isRedirectUrl($url)) {
            return null;
        }
        if (str_starts_with($template, '/')) {
            return str_starts_with($url, '/') && !str_starts_with($url, '//') ? $url : null;
        }
        preg_match('~^https?://[^/?#]+~i', $template, $authority);

        return isset($authority[0]) && preg_match('~^' . preg_quote($authority[0], '~') . '(?:[/?#]|$)~i', $url) === 1 ? $url : null;
    }

    /**
     * The submission's title for lists: the first email address, else the first name, else the first line of
     * text in the answers; the form's name when there's none.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values By field UID
     */
    public function summary(array $document, array $values): string
    {
        $plugin = Plugin::getInstance();
        $candidates = ['email' => null, 'name' => null, 'text' => null];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $field) {
            $value = $values[$field['uid']] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $kind = match (true) {
                $field['type'] === 'email' => 'email',
                $field['type'] === 'text' && in_array($field['settings']['autocomplete'] ?? '', ['name', 'given-name', 'family-name', 'nickname'], true) => 'name',
                $field['type'] === 'text' => 'text',
                default => null,
            };
            if ($kind !== null) {
                $candidates[$kind] ??= $value;
            }
        }
        $summary = $candidates['email'] ?? $candidates['name'] ?? $candidates['text'] ?? (string)$document['name'];

        return mb_substr($summary, 0, 255);
    }

    /**
     * @param array<string, mixed> $document In the site's language
     * @param array<string, mixed> $input
     */
    private function run(Form $form, array $document, array $input, Site $site): SubmitResult
    {
        $plugin = Plugin::getInstance();
        $spam = $plugin->getSpam();
        $settings = $document['settings'];
        $request = Craft::$app->getRequest();
        $ip = $request instanceof \craft\web\Request ? $request->getUserIP() : null;

        // 1. Tokens. A stamp older than a day is a visitor's old tab, not a bot.
        $qf = is_array($input['qf'] ?? null) ? $input['qf'] : [];
        $stamp = $spam->stamp($form, $qf);
        if ($stamp['status'] === 'stale') {
            return new SubmitResult(false, formError: Craft::t('quick-forms', 'We couldn’t check your answers. Reload the page and try again.'));
        }

        // 2. The spam checks that need no answers, and the rate limit.
        if ($spam->rateLimited($form, $settings, $ip)) {
            return new SubmitResult(false, formError: Craft::t('quick-forms', 'This form has been sent from your connection many times in the last hour. Try again later.'));
        }
        $values = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $field) {
            $type = $plugin->getFieldTypes()->of($field);
            if ($type::hasValue()) {
                $values[$field['uid']] = $type->normalizeValue($input[$field['handle']] ?? null);
            }
        }
        $reasons = $spam->early($settings, $qf, $stamp, $ip);
        if ($reasons !== []) {
            return $this->caught($form, $document, $values, $reasons, $site, $ip);
        }

        // 3. Validation, against the form as it is now (its current version).
        $errors = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $field) {
            if (!array_key_exists($field['uid'], $values)) {
                continue;
            }
            $messages = $plugin->getFieldTypes()->of($field)->validateValue($values[$field['uid']]);
            if ($messages !== []) {
                $errors[$field['uid']] = $messages;
            }
        }
        if ($errors !== []) {
            return new SubmitResult(false, $values, $errors, (string)$settings['errorMessage']);
        }

        // The checks on valid answers, which may ask a service. A stamp is used up here, so a visitor can fix
        // errors and send the form again, but a post can't be sent twice.
        $reasons = $spam->late($form, $document, $values, $input, $site, $ip);
        if (!$spam->claim($stamp['nonce'])) {
            $reasons[] = ['reason' => 'replay'];
        }
        if ($reasons !== []) {
            return $this->caught($form, $document, $values, $reasons, $site, $ip);
        }
        $spam->count($form, $ip);

        // 5. Store, unless the form keeps nothing.
        $submission = null;
        if ($settings['storeData']) {
            $submission = $this->store($form, $document, $values, $site);
        }

        [$message, $redirect] = $this->next($document, $values, $site, $submission);

        return new SubmitResult(true, $values, message: $message, redirect: $redirect, submission: $submission);
    }

    /**
     * A post the spam checks caught: into the spam folder, and the visitor sees what the form says. By default
     * that's the usual success, so a bot learns nothing.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     * @param list<array{reason: string, detail?: string}> $reasons
     */
    private function caught(Form $form, array $document, array $values, array $reasons, Site $site, ?string $ip): SubmitResult
    {
        $spam = Plugin::getInstance()->getSpam();
        $spam->count($form, $ip);
        $spam->store($form, $document, $values, $reasons, $site, $ip);
        $settings = $document['settings'];
        if ($settings['spamResponse'] === 'message') {
            return new SubmitResult(false, formError: (string)$settings['spamMessage'], spamReasons: $reasons);
        }
        [$message, $redirect] = $this->next($document, $values, $site, null);

        return new SubmitResult(true, message: $message, redirect: $redirect, spamReasons: $reasons);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     */
    private function store(Form $form, array $document, array $values, Site $site): Submission
    {
        $plugin = Plugin::getInstance();
        $request = Craft::$app->getRequest();
        $meta = [];
        if ($request instanceof \craft\web\Request) {
            $meta['page'] = mb_substr('/' . ltrim((string)parse_url($request->getUrl(), PHP_URL_PATH), '/'), 0, 2000);
            if ($document['settings']['storeIp'] && $plugin->getSettings()->storeIpAddresses) {
                $meta['ip'] = $request->getUserIP();
            }
        }

        $submission = new Submission();
        $submission->formId = $form->id;
        $submission->formVersion = $form->version;
        $submission->fromSiteId = $site->id;
        $submission->language = $site->language;
        $submission->statusUid = $plugin->getStatuses()->default()['uid'] ?? null;
        $submission->userId = Craft::$app->getUser()->getId();
        $submission->title = $this->summary($document, $values);
        $submission->setAnswers($values);
        $submission->setMeta($meta);
        if (!Craft::$app->getElements()->saveElement($submission)) {
            throw new \RuntimeException('Couldn’t save a submission: ' . implode(' ', array_merge(...array_values(Compat::errors($submission)))));
        }

        return $submission;
    }

    /**
     * The message to show, or the address to go to.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     * @return array{0: string|null, 1: string|null}
     */
    private function next(array $document, array $values, Site $site, ?Submission $submission): array
    {
        $settings = $document['settings'];
        $context = [
            'document' => $document,
            'values' => $values,
            'site' => $site,
            'submission' => $submission !== null ? array_filter([
                'id' => $submission->id,
                'uid' => $submission->uid,
                'date' => $submission->dateCreated,
            ]) : [],
        ];
        if ($settings['afterSubmit'] === 'entry' && is_string($settings['redirectEntry'])) {
            $url = Entry::find()->uid($settings['redirectEntry'])->siteId($site->id)->one()?->getUrl();
            if ($url !== null) {
                return [null, $url];
            }
        }
        if ($settings['afterSubmit'] === 'url') {
            $url = $this->redirectUrl((string)$settings['redirectUrl'], $context);
            if ($url !== null) {
                return [null, $url];
            }
        }
        $message = trim(Plugin::getInstance()->getPlaceholders()->resolve((string)$settings['successMessage'], $context));

        return [$message !== '' ? $message : Craft::t('quick-forms', 'Thank you. We’ve received your answers.'), null];
    }
}
