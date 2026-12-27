<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\models\Site;
use Throwable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\SubmitEvent;
use wedevstudios\quickforms\events\ValidateEvent;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;

/**
 * The submission pipeline. A post goes through fixed stages, in this order:
 *
 * 1. decode and verify tokens (the signed start stamp);
 * 2. spam checks that need no answers, and the rate limit ({@see Spam});
 * 3. work out the form's rules and calculations from the answers ({@see Logic}): hidden fields' answers are dropped
 *    and every calculation is worked out again, whatever the page sent;
 * 4. validate the answers that count against the form version, then the spam checks on valid answers;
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
     * After the form's own rules and validation of a post, before the spam checks that ask a service: add errors
     * beside fields.
     *
     * @see ValidateEvent
     */
    public const EVENT_VALIDATE = 'validate';

    /**
     * A post the form accepted and kept, before its payment, emails and integrations.
     *
     * @see SubmitEvent
     */
    public const EVENT_AFTER_SUBMIT = 'afterSubmit';

    /** Whether the post being sent is kept without the signed-in user. */
    private bool $anonymous = false;

    /**
     * @param array<string, mixed> $input The posted body: answers by field handle, and the plugin's own `qf` values
     * @param bool $captchaForStamp Whether the form's captcha stands in for the start stamp, the time trap and the
     * proof of work (a headless submit without a start token): the post needs no stamp, and the captcha must answer
     * yes, so a captcha that can't be asked catches the post rather than letting it through
     * @param bool $anonymous Whether the submission is kept without the signed-in user: headless posts, which other
     * sites can send with the user's cookies, as they have no CSRF token
     */
    public function submit(Form $form, array $input, Site $site, bool $captchaForStamp = false, bool $anonymous = false): SubmitResult
    {
        $this->anonymous = $anonymous;
        $plugin = Plugin::getInstance();
        $translations = $plugin->getTranslations();
        $document = $translations->apply($form->document, $translations->forSite($form->id, $site));
        // Files sent with the post, without the script, join the tokens of those the script sent before.
        $input = $plugin->getUploads()->withFiles($document, $input);

        return Compat::withLanguage($site->language, fn(): SubmitResult => $this->run($form, $document, $input, $site, $captchaForStamp));
    }

    /**
     * Checks answers against the whole form as a post would be, without the spam checks and without storing or
     * sending anything: the errors by field handle, and whether the form's rules let it be sent.
     *
     * @param array<string, mixed> $input Answers by field handle
     * @return array{errors: array<string, string>, submit: bool}
     */
    public function dryRun(Form $form, array $input, Site $site): array
    {
        $translations = Plugin::getInstance()->getTranslations();
        $document = $translations->apply($form->document, $translations->forSite($form->id, $site));

        return Compat::withLanguage($site->language, function() use ($document, $input): array {
            [$logic, $errors] = $this->check($document, $this->answers($document, $input));

            return ['errors' => array_map(static fn(array $messages): string => implode(' ', $messages), array_filter((array)$this->byHandle($document, $errors), 'is_array')), 'submit' => (bool)$logic['submit']];
        });
    }

    /**
     * What a form's script asks for besides sending it, by `qf[do]`, as a status code and JSON:
     *
     * - `validate`: the errors on one page (`qf[page]`), before the visitor goes on;
     * - `save`: keep the answers for a resume link (forms with `allowResume`);
     * - `resume`: the answers and page a resume token (`qf[resume]`) holds;
     * - `partial`: keep unfinished answers under the visit's key (`qf[partial]`, forms with `savePartials`);
     * - `count`: count a step of the funnel (`qf[step]`: `view` or `page:<uid>`);
     * - `upload`: check and keep one file for an upload field (`qf[field]`, the file as `file`), and answer with
     *   a token for the form's post to hold;
     * - `discard`: delete a file sent with `upload` that the visitor took back (`qf[field]`, `qf[token]`).
     *
     * Nothing here stores a submission or runs the spam checks; `save` and `partial` count against the rate limit,
     * and `upload` against a limit of its own, and needs the form's stamp.
     *
     * @param array<string, mixed> $input
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function act(Form $form, string $do, array $input, Site $site): array
    {
        $plugin = Plugin::getInstance();
        $translations = $plugin->getTranslations();
        $document = $translations->apply($form->document, $translations->forSite($form->id, $site));
        $qf = is_array($input['qf'] ?? null) ? $input['qf'] : [];

        return Compat::withLanguage($site->language, function() use ($plugin, $form, $document, $do, $input, $qf, $site): array {
            $settings = $document['settings'];
            $request = Craft::$app->getRequest();
            $ip = $request instanceof \craft\web\Request ? $request->getUserIP() : null;
            switch ($do) {
                case 'validate':
                    $page = is_string($qf['page'] ?? null) ? $qf['page'] : '';
                    // Only the tokens of files sent already: the script sends files one at a time, with the
                    // form's stamp and within its limit, never with this.
                    [, $errors] = $this->check($document, $this->answers($document, $input), $page);
                    if (($qf['edit'] ?? null) !== null && $plugin->getInbox()->submissionForEditToken($form, $qf['edit']) !== null) {
                        $errors = array_diff_key($errors, array_flip($this->keptUids($document)));
                    }

                    return [200, $errors === []
                        ? ['success' => true]
                        : ['success' => false, 'message' => (string)$settings['errorMessage'], 'errors' => $this->byHandle($document, $errors)], ];
                case 'save':
                case 'partial':
                    $allowed = $do === 'save' ? $settings['allowResume'] : $settings['savePartials'];
                    $key = $qf[$do === 'save' ? 'resume' : 'partial'] ?? null;
                    if (!$allowed || ($do === 'partial' && !(is_string($key) && preg_match(Drafts::TOKEN_PATTERN, $key) === 1))) {
                        return [400, ['success' => false, 'message' => Craft::t('quick-forms', 'This form can’t keep answers for later.')]];
                    }
                    $writes = 'draft|' . $form->uid . '|' . ($ip !== null ? $plugin->getTokens()->fingerprint($ip) : '');
                    if ($plugin->getSpam()->rateLimited($form, $settings, $ip) || ($ip !== null && Compat::hits($writes, 3600) >= Drafts::WRITES_PER_HOUR)) {
                        return [429, ['success' => false, 'message' => Craft::t('quick-forms', 'This form has been sent from your connection many times in the last hour. Try again later.')]];
                    }
                    $plugin->getSpam()->count($form, $ip);
                    if ($ip !== null) {
                        Compat::countHit($writes, 3600);
                    }
                    $pages = array_column($document['pages'], 'uid');
                    $page = in_array($qf['page'] ?? null, $pages, true) ? $qf['page'] : null;
                    $answers = $plugin->getUploads()->forDraft($form, $document, $this->answers($document, $input), $do === 'partial');
                    if ($do === 'partial') {
                        $plugin->getDrafts()->savePartial($form, $site, (string)$key, $answers, $page);

                        return [200, ['success' => true]];
                    }
                    $saved = $plugin->getDrafts()->saveForLater($form, $site, $answers, $page, $key);
                    $plugin->getUploads()->keepUntil($document, $answers, $saved['expires']);

                    return [200, [
                        'success' => true,
                        'token' => $saved['token'],
                        'expires' => Craft::$app->getFormatter()->asDate($saved['expires'], 'long'),
                    ]];
                case 'resume':
                    $draft = $plugin->getDrafts()->resume($form, $qf['resume'] ?? null);
                    if ($draft === null) {
                        return [404, ['success' => false, 'message' => Craft::t('quick-forms', 'This link to your saved answers has expired or was already used.')]];
                    }
                    $values = [];
                    foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
                        $type = $plugin->getFieldTypes()->of($field);
                        if ($type::hasValue() && !$type::isComputed() && array_key_exists($uid, $draft['answers'])) {
                            $values[$field['handle']] = match ($field['type']) {
                                // The files still waiting, with what the visitor sees of them.
                                'file' => $plugin->getUploads()->resumeFiles($form, $field, $draft['answers'][$uid]),
                                'signature' => ['typed' => $draft['answers'][$uid]['typed'] ?? null],
                                default => $type->logicValue($draft['answers'][$uid]),
                            };
                        }
                    }

                    return [200, ['success' => true, 'values' => (object)$values, 'page' => $draft['page']]];
                case 'edit':
                    $submission = $settings['storeData'] ? $plugin->getInbox()->submissionForEditToken($form, $qf['edit'] ?? null) : null;
                    if ($submission === null) {
                        return [404, ['success' => false, 'message' => Craft::t('quick-forms', 'This link to change your answers has expired.')]];
                    }
                    $answers = $submission->getAnswers();
                    $values = [];
                    $kept = [];
                    foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
                        $type = $plugin->getFieldTypes()->of($field);
                        if (!$type::hasValue() || $type::isComputed()) {
                            continue;
                        }
                        if (Inbox::keepsAnswer($field)) {
                            $kept[] = $field['handle'];
                        } elseif (array_key_exists($uid, $answers)) {
                            $values[$field['handle']] = $type->logicValue($answers[$uid]);
                        }
                    }

                    return [200, ['success' => true, 'values' => (object)$values, 'kept' => $kept]];
                case 'count':
                    $step = $qf['step'] ?? null;

                    return [200, ['success' => is_string($step) && $step !== 'start' && $step !== 'submit' && $plugin->getFunnel()->count($form, $step)]];
                case 'upload':
                case 'discard':
                    $field = null;
                    foreach ($plugin->getUploads()->fileFields($document) as $candidate) {
                        if ($candidate['type'] === 'file' && $candidate['handle'] === ($qf['field'] ?? null)) {
                            $field = $candidate;
                        }
                    }
                    if ($field === null) {
                        return [400, ['success' => false, 'message' => Craft::t('quick-forms', 'This form can’t do that.')]];
                    }
                    if ($do === 'discard') {
                        return [200, ['success' => $plugin->getUploads()->discard($form, $field['uid'], $qf['token'] ?? null)]];
                    }

                    return $plugin->getUploads()->receive($form, $field, $qf, $ip);
            }

            return [400, ['success' => false, 'message' => Craft::t('quick-forms', 'This form can’t do that.')]];
        });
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
            return array_filter([
                'success' => true,
                'message' => $result->message,
                'redirect' => $result->redirect,
                'results' => $result->results !== null ? Plugin::getInstance()->getResults()->forVisitors($result->results) : null,
            ], static fn($value) => $value !== null);
        }

        return ['success' => false, 'message' => $result->formError, 'errors' => $this->byHandle($form->document, $result->errors)];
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
            // The title is kept in plain text and in the search index, so an encrypted answer is never in it.
            if (!is_string($value) || $value === '' || !empty($field['settings']['encrypt'])) {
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
    private function run(Form $form, array $document, array $input, Site $site, bool $captchaForStamp = false): SubmitResult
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

        // A signed link to change answers sent before: they're checked as any post, and replace the old ones.
        $editing = null;
        if (($qf['edit'] ?? null) !== null) {
            $editing = $settings['storeData'] ? $plugin->getInbox()->submissionForEditToken($form, $qf['edit']) : null;
            if ($editing === null) {
                return new SubmitResult(false, formError: Craft::t('quick-forms', 'This link to change your answers has expired.'));
            }
        }

        // 2. The spam checks that need no answers, and the rate limit.
        if ($spam->rateLimited($form, $settings, $ip)) {
            return new SubmitResult(false, formError: Craft::t('quick-forms', 'This form has been sent from your connection many times in the last hour. Try again later.'));
        }
        $values = $this->answers($document, $input);
        $reasons = $spam->early($captchaForStamp ? ['acceptWithoutScript' => true] + $settings : $settings, $qf, $stamp, $ip);
        if ($reasons !== []) {
            return $this->caught($form, $document, $values, $reasons, $site, $ip);
        }

        // 3 and 4. The rules and calculations, then validation of what shows, against the form as it is now.
        [$logic, $errors] = $this->check($document, $values);
        if ($this->hasEventHandlers(self::EVENT_VALIDATE)) {
            $uids = [];
            foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
                if (($logic['fields'][$uid] ?? true) && array_key_exists($uid, $logic['values'])) {
                    $uids[$field['handle']] = $uid;
                }
            }
            $event = new ValidateEvent(['form' => $form, 'document' => $document, 'values' => $logic['values'], 'errors' => $errors, 'uids' => $uids]);
            $this->trigger(self::EVENT_VALIDATE, $event);
            $errors = array_filter(array_map(static fn($messages): array => array_values(array_filter(array_map('strval', (array)$messages), static fn(string $message): bool => $message !== '')), $event->errors));
        }
        if ($editing !== null) {
            // Files and signatures keep what was sent first.
            $errors = array_diff_key($errors, array_flip($this->keptUids($document)));
        }
        if ($errors !== []) {
            // Files that passed their checks are kept for a while, so a visitor without the script needn't
            // choose them again once they've fixed the other answers.
            return new SubmitResult(false, $plugin->getUploads()->keepChecked($form, $document, $values, $errors, $ip), $errors, (string)$settings['errorMessage']);
        }
        if (!$logic['submit']) {
            return new SubmitResult(false, $values, formError: Craft::t('quick-forms', 'This form can’t be sent with these answers.'));
        }
        $values = $logic['values'];

        // A payment, worked out from the form and the answers it accepted: never from what the browser sends.
        $payments = $plugin->getPayments();
        $due = $editing === null ? $payments->due($document, $logic, $site) : null;
        if (isset($due['errors'])) {
            return new SubmitResult(false, $values, $due['errors'], (string)$settings['errorMessage']);
        }
        if (isset($due['formError'])) {
            return new SubmitResult(false, $values, formError: $due['formError']);
        }
        $plan = $due['plan'] ?? null;
        if ($settings['storeData'] && !$plugin->getEncryption()->isReady() && $plugin->getEncryption()->fieldsOf($document) !== []) {
            Craft::warning("Form {$form->handle} has encrypted fields, but the encryption key isn’t set: posts are refused.", __METHOD__);

            return new SubmitResult(false, $values, formError: Craft::t('quick-forms', 'This form can’t be sent at the moment. Try again later.'));
        }
        if ($plan !== null && (!$settings['storeData'] || $payments->tooMany($ip))) {
            return new SubmitResult(false, $values, formError: $settings['storeData']
                ? Craft::t('quick-forms', 'Several payments have been started from your connection in the last hour. Try again later.')
                : Craft::t('quick-forms', 'This form can’t take payments at the moment.'));
        }

        // The checks on valid answers, which may ask a service. A stamp is used up here, so a visitor can fix
        // errors and send the form again, but a post can't be sent twice.
        $reasons = $spam->late($form, $document, $values, $input, $site, $ip, captchaRequired: $captchaForStamp);
        // AI, when the form asks for it: spam, and a category for routing, from the fields the form lists for AI
        // only. A category never comes from the browser.
        $routeField = $settings['aiRouteField'] !== '' ? $plugin->getDocuments()->fieldByHandle($document, $settings['aiRouteField']) : null;
        if ($routeField !== null) {
            $values[$routeField['uid']] = '';
        }
        if ($reasons === [] && $editing === null && ($settings['aiSpam'] || $routeField !== null)) {
            $screen = $plugin->getAi()->screen($form, $document, $values, $site);
            if ($screen['spam']) {
                $reasons[] = ['reason' => 'ai', 'detail' => $screen['reason']];
            } elseif ($routeField !== null && $screen['category'] !== null) {
                $values[$routeField['uid']] = $screen['category'];
            }
        }
        if (!$spam->claim($stamp['nonce'])) {
            $reasons[] = ['reason' => 'replay'];
        }
        if ($reasons !== []) {
            return $this->caught($form, $document, $values, $reasons, $site, $ip);
        }
        $spam->count($form, $ip);
        if ($editing !== null) {
            $errors = $plugin->getInbox()->saveAnswers($editing, $input, null, Inbox::SOURCE_SITE);
            if ($errors !== []) {
                return new SubmitResult(false, $values, $errors, (string)$settings['errorMessage']);
            }

            return new SubmitResult(true, $values, message: Craft::t('quick-forms', 'Your changes are saved.'), submission: $editing);
        }
        $plugin->getFunnel()->count($form, 'submit');

        // 5. Store, unless the form keeps nothing. A resume link or partial entry for these answers goes.
        $submission = null;
        if ($settings['storeData']) {
            [$values, $uploads] = $plugin->getUploads()->prepare($form, $document, $values);
            $submission = $this->store($form, $document, $values, $site, $logic['status'], $this->parameters($settings, $qf), $plan !== null ? Payments::NEW : null, ($qf['agent'] ?? null) === '1' && $settings['agentTool']);
            $plugin->getUploads()->attach($uploads, (int)$submission->id);
            $plugin->getPrivacy()->recordConsents($submission, $document, $submission->getAnswers());
            try {
                $plugin->getInbox()->startApproval($submission);
            } catch (Throwable $e) {
                Craft::$app->getErrorHandler()->logException($e);
            }
        }
        $plugin->getDrafts()->forget($form, Drafts::RESUME, $qf['resume'] ?? null);
        $plugin->getDrafts()->forget($form, Drafts::PARTIAL, $qf['partial'] ?? null);

        // Products into the visitor's Commerce cart, with the other answers as their options.
        $this->addToCart($form, $document, $values, $submission);

        if ($this->hasEventHandlers(self::EVENT_AFTER_SUBMIT)) {
            $this->trigger(self::EVENT_AFTER_SUBMIT, new SubmitEvent(['form' => $form, 'submission' => $submission, 'values' => $values, 'site' => $site]));
        }

        // A payment: its row, then the provider's page. Notifications and integrations wait until it's paid.
        if ($plan !== null && $submission !== null) {
            $request = Craft::$app->getRequest();
            $payment = $payments->create($form, $submission, $plan, $site, $request instanceof \craft\web\Request ? $request->getAbsoluteUrl() : '', $ip);

            return new SubmitResult(true, $values, redirect: $payments->payUrl($payment), submission: $submission);
        }

        // 6. Notifications: rows now, sent in the background. A problem here never costs the visitor their answers.
        try {
            $plugin->getNotifications()->queue($form, $document, $values, $site, $submission, $ip);
        } catch (Throwable $e) {
            Craft::$app->getErrorHandler()->logException($e);
        }

        // 7. Integrations: the same, so a slow or failing service never slows the visitor down.
        try {
            $plugin->getIntegrations()->queue($form, $document, $values, $site, $submission);
        } catch (Throwable $e) {
            Craft::$app->getErrorHandler()->logException($e);
        }

        [$message, $redirect] = $this->destination($document, $values, $site, $submission, $logic['redirect']);
        // A poll's results so far, with these answers counted.
        $results = $redirect === null ? $plugin->getResults()->public($form, $document, $submission?->id, $values) : null;

        return new SubmitResult(true, $values, message: $message, redirect: $redirect, submission: $submission, results: $results);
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
        [$message, $redirect] = $this->destination($document, $values, $site, null);

        return new SubmitResult(true, message: $message, redirect: $redirect, spamReasons: $reasons);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     * @param array<string, string> $parameters URL parameters to keep with it
     * @param bool $agent Whether the visitor's browser said an AI agent sent it (WebMCP): only as true as the browser
     */
    private function store(Form $form, array $document, array $values, Site $site, ?string $statusUid, array $parameters, ?string $paymentState = null, bool $agent = false): Submission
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
        if ($parameters !== []) {
            $meta['parameters'] = $parameters;
        }
        if ($agent) {
            $meta['agent'] = true;
        }
        // A quiz's score, from the answers to the fields that showed, so lists and results needn't work it out.
        if ($plugin->getResults()->scores($document)) {
            $meta += $plugin->getResults()->score($document, $values, array_keys($values));
        }
        $statuses = $plugin->getStatuses()->all();

        $submission = new Submission();
        $submission->formId = $form->id;
        $submission->formVersion = $form->version;
        $submission->fromSiteId = $site->id;
        $submission->language = $site->language;
        $submission->statusUid = $statusUid !== null && isset($statuses[$statusUid]) ? $statusUid : ($plugin->getStatuses()->default()['uid'] ?? null);
        $submission->userId = $this->anonymous ? null : Craft::$app->getUser()->getId();
        $submission->title = $this->summary($document, $values);
        $submission->paymentState = $paymentState;
        $submission->setAnswers($values);
        $submission->setMeta($meta);
        if (!Craft::$app->getElements()->saveElement($submission)) {
            throw new \RuntimeException('Couldn’t save a submission: ' . implode(' ', array_merge(...array_values(Compat::errors($submission)))));
        }

        return $submission;
    }

    /**
     * Puts the products the visitor chose into their Commerce cart, with the other answers as each line item's
     * options, and keeps the order's number with the submission. A product Commerce turns down (out of stock since
     * the form showed) is noted there, and logged; the answers are kept all the same.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     */
    private function addToCart(Form $form, array $document, array $values, ?Submission $submission): void
    {
        $plugin = Plugin::getInstance();
        $fields = $plugin->getDocuments()->fieldsOf($document);
        $chosen = array_filter($fields, static fn(array $field): bool => $field['type'] === 'product' && isset($values[$field['uid']]['name']));
        if ($chosen === [] || !$plugin->getCart()->isAvailable()) {
            return;
        }
        // Answers people can read in the cart: not files, signatures, consents, hidden or encrypted ones.
        $options = [];
        foreach ($fields as $uid => $field) {
            $type = $plugin->getFieldTypes()->of($field);
            if (!$type::hasValue() || in_array($field['type'], ['product', 'file', 'signature', 'consent', 'hidden', 'payment'], true) || ($field['settings']['encrypt'] ?? false)) {
                continue;
            }
            $text = mb_substr(trim($type->valueAsText($values[$uid] ?? null)), 0, 1000);
            if ($text !== '') {
                $label = $type->label();
                $options[isset($options[$label]) ? "$label ({$field['handle']})" : $label] = $text;
            }
        }
        $cart = null;
        $failed = [];
        foreach ($chosen as $uid => $field) {
            $added = $plugin->getCart()->add((int)$values[$uid]['variant'], (int)$values[$uid]['qty'], $options, (string)$form->name);
            if ($added === null) {
                $failed[] = $field['handle'];
                Craft::warning("Form {$form->handle}: Commerce didn’t take the product in {$field['handle']}.", __METHOD__);
            } else {
                $cart = $added;
            }
        }
        if ($submission !== null) {
            $meta = $submission->getMeta();
            $meta['cart'] = array_filter(['orderId' => $cart['orderId'] ?? null, 'number' => $cart['number'] ?? null, 'failed' => $failed], static fn($value): bool => $value !== null && $value !== []);
            $submission->setMeta($meta);
            \craft\helpers\Db::update(Table::SUBMISSIONS, ['meta' => Compat::json($meta)], ['id' => $submission->id], [], false);
        }
    }

    /**
     * Keeps a submission imported from another plugin, as it was sent then: its answers, site, status and date.
     * Nothing is sent, and no integration runs.
     *
     * @param array<string, mixed> $values Answers by field UID, as {@see answersFrom()} gives them
     * @param array<string, mixed> $meta
     */
    public function import(Form $form, array $values, array $meta, Site $site, ?string $statusUid, ?int $userId, \DateTime $date): Submission
    {
        $plugin = Plugin::getInstance();
        $statuses = $plugin->getStatuses()->all();
        $submission = new Submission();
        $submission->formId = $form->id;
        $submission->formVersion = $form->version;
        $submission->fromSiteId = $site->id;
        $submission->language = $site->language;
        $submission->statusUid = $statusUid !== null && isset($statuses[$statusUid]) ? $statusUid : ($plugin->getStatuses()->default()['uid'] ?? null);
        $submission->userId = $userId;
        $submission->title = $this->summary($form->document, $values);
        $submission->setAnswers($values);
        $submission->setMeta($meta);
        if (!Craft::$app->getElements()->saveElement($submission)) {
            throw new \RuntimeException('Couldn’t save a submission: ' . implode(' ', array_merge(...array_values(Compat::errors($submission)))));
        }
        // Its date is the one it was sent on, there and in the element's rows.
        $when = \craft\helpers\Db::prepareDateForDb($date);
        foreach ([Table::SUBMISSIONS => 'id', \craft\db\Table::ELEMENTS => 'id', \craft\db\Table::ELEMENTS_SITES => 'elementId'] as $table => $column) {
            \craft\helpers\Db::update($table, ['dateCreated' => $when, 'dateUpdated' => $when], [$column => $submission->id], [], false);
        }
        $submission->dateCreated = $date;

        return $submission;
    }

    /**
     * The fields whose answers a change by link keeps: files and signatures.
     *
     * @param array<string, mixed> $document
     * @return list<string> Their UIDs
     */
    private function keptUids(array $document): array
    {
        return array_keys(array_filter(Plugin::getInstance()->getDocuments()->fieldsOf($document), [Inbox::class, 'keepsAnswer']));
    }

    /**
     * The answers a post holds for each field with one, by field UID, for edits in the control panel.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $input By field handle
     * @return array<string, mixed>
     */
    public function answersFrom(array $document, array $input): array
    {
        return $this->answers($document, $input);
    }

    /**
     * Works out the rules and calculations for a set of answers and checks those of the fields that show, as a
     * post would be.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $values By field UID
     * @return array{0: array{fields: array<string, bool>, pages: array<string, bool>, submit: bool, values: array<string, mixed>, redirect: string|null, status: string|null}, 1: array<string, string[]>}
     */
    public function checkAnswers(array $document, array $values): array
    {
        return $this->check($document, $values);
    }

    /**
     * The answers a post holds for each field with one, by UID, as the field types clean them up.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function answers(array $document, array $input): array
    {
        $plugin = Plugin::getInstance();
        $values = [];
        foreach ($plugin->getDocuments()->fieldsOf($document) as $field) {
            $type = $plugin->getFieldTypes()->of($field);
            if ($type::hasValue()) {
                $values[$field['uid']] = $type->normalizeValue($input[$field['handle']] ?? null);
            }
        }

        return $values;
    }

    /**
     * Works out the rules and calculations, then checks the answers of the fields that show: all of them, or
     * one page's.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values By field UID
     * @return array{0: array{fields: array<string, bool>, pages: array<string, bool>, submit: bool, values: array<string, mixed>, redirect: string|null, status: string|null}, 1: array<string, string[]>}
     */
    private function check(array $document, array $values, ?string $pageUid = null): array
    {
        $plugin = Plugin::getInstance();
        $logic = $plugin->getLogic()->resolve($document, $values);
        $errors = [];
        foreach ($document['pages'] as $page) {
            if ($pageUid !== null && $page['uid'] !== $pageUid) {
                continue;
            }
            foreach ($page['rows'] as $row) {
                foreach ($row['fields'] as $field) {
                    if (!($logic['fields'][$field['uid']] ?? true) || !array_key_exists($field['uid'], $logic['values'])) {
                        continue;
                    }
                    $messages = $plugin->getFieldTypes()->of($field)->validateValue($logic['values'][$field['uid']]);
                    if ($messages !== []) {
                        $errors[$field['uid']] = $messages;
                    }
                }
            }
        }

        return [$logic, $errors];
    }

    /**
     * Errors by field handle, which is what the page knows.
     *
     * @param array<string, mixed> $document
     * @param array<string, string[]> $errors By field UID
     * @return object
     */
    private function byHandle(array $document, array $errors): object
    {
        $byHandle = [];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
            if (isset($errors[$uid])) {
                $byHandle[$field['handle']] = $errors[$uid];
            }
        }

        return (object)$byHandle;
    }

    /**
     * The URL parameters a post brought (`qf[params]`) that the form keeps: the five utm_ ones with `captureUtm`,
     * and those `captureParameters` lists. At most 20, as text of 500 characters at most.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $qf
     * @return array<string, string>
     */
    private function parameters(array $settings, array $qf): array
    {
        $allowed = array_filter(preg_split('/[\s,]+/', trim((string)$settings['captureParameters'])) ?: []);
        if ($settings['captureUtm']) {
            array_push($allowed, ...Documents::UTM_PARAMETERS);
        }
        $sent = is_array($qf['params'] ?? null) ? $qf['params'] : [];
        $kept = [];
        foreach (array_unique($allowed) as $name) {
            $value = $sent[$name] ?? null;
            if (is_string($value) && trim($value) !== '' && count($kept) < 20) {
                $kept[$name] = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($value, 'UTF-8'))), 0, 500);
            }
        }

        return $kept;
    }

    /**
     * The message to show, or the address to go to.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     * @return array{0: string|null, 1: string|null}
     */
    public function destination(array $document, array $values, Site $site, ?Submission $submission, ?string $ruleUrl = null): array
    {
        $settings = $document['settings'];
        $context = [
            'document' => $document,
            'values' => $values,
            'site' => $site,
            'payment' => Plugin::getInstance()->getPayments()->placeholders($submission?->id),
            'submission' => array_filter([
                'id' => $submission?->id,
                'uid' => $submission?->uid,
                'date' => $submission?->dateCreated,
            ]) + Plugin::getInstance()->getResults()->placeholders($document, $values),
        ];
        // A redirect rule that holds comes first.
        if ($ruleUrl !== null) {
            $url = $this->redirectUrl($ruleUrl, $context);
            if ($url !== null) {
                return [null, $url];
            }
        }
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
