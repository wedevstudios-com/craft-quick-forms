<?php

use craft\db\Query;
use craft\elements\User;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\services\Inbox;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;

/*
 * The inbox: statuses and who may move submissions between them, assignees, notes, replies, approval steps,
 * changing answers in the control panel and by a signed link, the activity log, and submissions shown on the site.
 */

function inbox(): Inbox
{
    return Plugin::getInstance()->getInbox();
}

/** The contact form with inbox settings. */
function inboxForm(array $settings = []): Form
{
    return Plugin::getInstance()->getForms()->save(Forms::contact('inbox' . StringHelper::randomString(6), ['settings' => ['submitLabel' => 'Send message', ...$settings]]), 'console');
}

/** Sends the contact form as a visitor and returns the stored submission. */
function inboxSubmission(Form $form, array $changes = []): Submission
{
    $result = Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'email' => 'ada@example.com',
        'topic' => 'support',
        'message' => 'Hello there.',
        'people' => '3',
        'interests' => ['support'],
        'agree' => '1',
        ...$changes,
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
    expect($result->success)->toBeTrue(json_encode($result->errors));

    return Submission::find()->id($result->submission->id)->status(null)->one();
}

function freshSubmission(Submission $submission): Submission
{
    return Submission::find()->id($submission->id)->status(null)->one();
}

/** @return array<string, mixed> */
function addStatus(string $handle, array $changes = []): array
{
    $statuses = Plugin::getInstance()->getStatuses();
    $uid = $statuses->save(['name' => ucfirst($handle), 'handle' => $handle, 'color' => 'red', ...$changes]);

    return $statuses->get($uid);
}

/** @return list<string> */
function activityOf(Submission $submission): array
{
    return (new Query())->select(['action'])->from(Table::ACTIVITY)->where(['submissionId' => $submission->id])->orderBy(['id' => SORT_ASC])->column();
}

function answerOf(Submission $submission, Form $form, string $handle): mixed
{
    $field = Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, $handle);

    return $submission->getAnswers()[$field['uid']] ?? null;
}

describe('statuses', function() {
    it('lets only people with a restricted status’s permission move submissions into or out of it', function() {
        $form = inboxForm();
        $submission = inboxSubmission($form);
        $closed = addStatus('closed', ['restricted' => true]);
        $editor = savedUserWith('qf-editor-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS);
        $closer = savedUserWith('qf-closer-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS, Permissions::setStatus($closed['uid']));

        expect(inbox()->canSetStatus($submission, $closed['uid'], $editor))->toBeFalse()
            ->and(inbox()->setStatus($submission, $closed['uid'], $editor))->toBeFalse()
            ->and(array_column(inbox()->statusesFor($submission, $editor), 'handle'))->not->toContain('closed')
            ->and(inbox()->setStatus($submission, $closed['uid'], $closer))->toBeTrue();

        $submission = freshSubmission($submission);
        $default = Plugin::getInstance()->getStatuses()->default();
        expect($submission->statusUid)->toBe($closed['uid'])
            // Out of it again needs the permission too.
            ->and(inbox()->canSetStatus($submission, $default['uid'], $editor))->toBeFalse()
            ->and(inbox()->canSetStatus($submission, $default['uid'], $closer))->toBeTrue()
            ->and(activityOf($submission))->toBe(['status']);
    });

    it('nests a permission for each restricted status under editing submissions', function() {
        $closed = addStatus('closed', ['restricted' => true]);
        addStatus('open');
        $permissions = json_encode(Permissions::all());

        expect($permissions)->toContain(Permissions::setStatus($closed['uid']))
            ->and(substr_count($permissions, Permissions::SET_STATUS_PREFIX))->toBe(1);
    });

    it('counts a submission whose status was removed as having the default one', function() {
        $form = inboxForm();
        $submission = inboxSubmission($form);
        $gone = addStatus('gone');
        inbox()->setStatus($submission, $gone['uid'], null);
        Plugin::getInstance()->getStatuses()->delete($gone['uid']);
        $default = Plugin::getInstance()->getStatuses()->default();

        expect(Submission::find()->id($submission->id)->status($default['handle'])->count())->toEqual(1);
    });

    it('reorders statuses', function() {
        $statuses = Plugin::getInstance()->getStatuses();
        addStatus('later');
        $uids = array_keys($statuses->all());
        $statuses->reorder(array_reverse($uids));

        expect(array_keys($statuses->all()))->toBe(array_reverse($uids));
    });
});

describe('assignees, notes and replies', function() {
    it('assigns only to people who can see submissions, and logs it', function() {
        $form = inboxForm();
        $submission = inboxSubmission($form);
        $editor = savedUserWith('qf-editor-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS);
        $outsider = savedUserWith('qf-outsider-' . StringHelper::randomString(5));

        expect(inbox()->assign($submission, (int)$outsider->id, $editor))->toBeFalse()
            ->and(inbox()->assign($submission, (int)$editor->id, $editor))->toBeTrue()
            ->and(freshSubmission($submission)->assigneeId)->toBe((int)$editor->id)
            ->and(Submission::find()->assigneeId($editor->id)->id($submission->id)->count())->toEqual(1)
            ->and(inbox()->assign($submission, null, $editor))->toBeTrue()
            ->and(activityOf($submission))->toBe(['assigned', 'assigned']);
    });

    it('keeps notes for the team, and refuses empty or long ones', function() {
        $submission = inboxSubmission(inboxForm());
        $editor = savedUserWith('qf-editor-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS);
        $viewer = savedUserWith('qf-viewer-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS);

        expect(inbox()->addNote($submission, $editor, "Called back.\r\nAll good."))->toBeInt()
            ->and(inbox()->addNote($submission, $editor, '   '))->toBeNull()
            ->and(inbox()->addNote($submission, $editor, str_repeat('x', Inbox::MAX_NOTE + 1)))->toBeNull()
            ->and(inbox()->addNote($submission, $viewer, 'Not mine to write'))->toBeNull();

        $notes = inbox()->notes($submission);
        expect($notes)->toHaveCount(1)
            ->and($notes[0]['body'])->toBe("Called back.\nAll good.")
            ->and($notes[0]['kind'])->toBe(Inbox::NOTE);
    });

    it('replies to the address in the answers, from the site, with the team member to answer to', function() {
        $submission = inboxSubmission(inboxForm());
        $editor = savedUserWith('qf-editor-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS);

        expect(inbox()->replyAddress($submission))->toBe('ada@example.com');
        $id = inbox()->reply($submission, $editor, "Re: your message\r\nBcc: x@example.com", 'Thanks, **{field:firstName}**.');
        expect($id)->toBeInt();

        $email = Plugin::getInstance()->getEmails()->one($id);
        expect($email['kind'])->toBe(Emails::KIND_REPLY)
            ->and(array_column($email['recipients'], 'email'))->toBe(['ada@example.com'])
            ->and($email['replyTo'])->toBe($editor->email)
            ->and($email['subject'])->toBe('Re: your message Bcc: x@example.com')
            ->and($email['textBody'])->toContain('Thanks, Ada.')
            ->and($email['htmlBody'])->toContain('<strong>Ada</strong>')
            ->and(inbox()->notes($submission)[0]['kind'])->toBe(Inbox::REPLY)
            ->and(activityOf($submission))->toBe(['reply'])
            ->and(inbox()->reply($submission, $editor, '', 'No subject'))->toBeNull();
    });

    it('lets each person send a limited number of replies an hour', function() {
        $id = 900000 + random_int(1, 99999);
        $allowed = 0;
        for ($i = 0; $i < Inbox::REPLIES_PER_HOUR + 2; $i++) {
            $allowed += inbox()->allowReply($id) ? 1 : 0;
        }

        expect($allowed)->toBe(Inbox::REPLIES_PER_HOUR);
    });

    it('shows what happened in order, emails included', function() {
        $submission = inboxSubmission(inboxForm());
        $editor = savedUserWith('qf-editor-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS);
        inbox()->assign($submission, (int)$editor->id, $editor);
        inbox()->reply($submission, $editor, 'Hello', 'Hello again.');

        $kinds = array_column(inbox()->timeline($submission), 'kind');
        expect($kinds[0])->toBe('sent')
            ->and($kinds)->toContain('assigned', 'reply', 'email');
    });
});

describe('approval steps', function() {
    it('takes steps with a name and approvers, five at most', function() {
        $documents = Plugin::getInstance()->getDocuments();
        $step = fn(array $changes = []) => ['uid' => StringHelper::UUID(), 'name' => 'Manager', 'approvers' => [StringHelper::UUID()], ...$changes];
        $check = fn(array $steps) => $documents->check(Forms::contact('steps', ['settings' => ['approvalSteps' => $steps]]));

        expect($check([$step(), $step()]))->toBe([])
            ->and($check([$step(['name' => ''])]))->toHaveKey('settings.approvalSteps')
            ->and($check([$step(['approvers' => []])]))->toHaveKey('settings.approvalSteps')
            ->and($check([$step(['approvers' => ['nobody']])]))->toHaveKey('settings.approvalSteps')
            ->and($check(array_map(fn() => $step(), range(1, Inbox::MAX_STEPS + 1))))->toHaveKey('settings.approvalSteps')
            ->and($documents->check(Forms::contact('steps', ['settings' => ['approvedStatus' => 'open']])))->toHaveKey('settings.approvedStatus');
    });

    it('takes a submission through each step to the status it ends in', function() {
        $manager = savedUserWith('qf-manager-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS);
        $finance = savedUserWith('qf-finance-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS);
        $approved = addStatus('approved');
        $form = inboxForm([
            'approvalSteps' => [
                ['uid' => StringHelper::UUID(), 'name' => 'Manager', 'approvers' => [$manager->uid]],
                ['uid' => StringHelper::UUID(), 'name' => 'Finance', 'approvers' => [$finance->uid]],
            ],
            'approvedStatus' => $approved['uid'],
        ]);
        $submission = inboxSubmission($form);
        $asked = fn() => (new Query())->select(['recipients'])->from(Table::EMAILS)->where(['submissionId' => $submission->id, 'kind' => Emails::KIND_APPROVAL])->orderBy(['id' => SORT_ASC])->column();

        expect($submission->approvalState)->toBe(Inbox::PENDING)
            ->and($submission->approvalStep)->toBe(0)
            ->and($asked())->toHaveCount(1)
            ->and($asked()[0])->toContain($manager->email)
            ->and(inbox()->canApprove($submission, $finance))->toBeFalse()
            ->and(inbox()->decide($submission, $finance, true))->toBeFalse()
            ->and(Submission::find()->approvableBy($manager->id)->id($submission->id)->count())->toEqual(1)
            ->and(Submission::find()->approvableBy($finance->id)->id($submission->id)->count())->toEqual(0)
            ->and(inbox()->decide($submission, $manager, true, 'Fine by me.'))->toBeTrue();

        $submission = freshSubmission($submission);
        expect($submission->approvalStep)->toBe(1)
            ->and($asked())->toHaveCount(2)
            ->and($asked()[1])->toContain($finance->email)
            ->and(Submission::find()->approvableBy($finance->id)->id($submission->id)->count())->toEqual(1)
            ->and(inbox()->decide($submission, $finance, true))->toBeTrue();

        $submission = freshSubmission($submission);
        expect($submission->approvalState)->toBe(Inbox::APPROVED)
            ->and($submission->approvalStep)->toBeNull()
            ->and($submission->statusUid)->toBe($approved['uid'])
            ->and(array_column(inbox()->notes($submission), 'kind'))->toBe([Inbox::APPROVAL, Inbox::APPROVAL])
            ->and(activityOf($submission))->toBe(['approval', 'approval', 'status']);
    });

    it('ends at the first rejection', function() {
        $manager = savedUserWith('qf-manager-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS);
        $rejected = addStatus('rejected');
        $form = inboxForm([
            'approvalSteps' => [
                ['uid' => StringHelper::UUID(), 'name' => 'Manager', 'approvers' => [$manager->uid]],
                ['uid' => StringHelper::UUID(), 'name' => 'Finance', 'approvers' => [$manager->uid]],
            ],
            'rejectedStatus' => $rejected['uid'],
        ]);
        $submission = inboxSubmission($form);
        inbox()->decide($submission, $manager, false, 'Not this time.');

        $submission = freshSubmission($submission);
        expect($submission->approvalState)->toBe(Inbox::REJECTED)
            ->and($submission->statusUid)->toBe($rejected['uid'])
            ->and(inbox()->canApprove($submission, $manager))->toBeFalse()
            ->and(Submission::find()->approvalState(Inbox::REJECTED)->id($submission->id)->count())->toEqual(1);
    });

    it('lets admins decide any step', function() {
        $form = inboxForm(['approvalSteps' => [['uid' => StringHelper::UUID(), 'name' => 'Manager', 'approvers' => [StringHelper::UUID()]]]]);
        $submission = inboxSubmission($form);
        $admin = User::find()->admin()->status(null)->one();

        expect(inbox()->canApprove($submission, $admin))->toBeTrue();
    });
});

describe('changing answers', function() {
    it('changes answers in the control panel, checked as a post, and logs which', function() {
        $form = inboxForm();
        $submission = inboxSubmission($form);
        $editor = savedUserWith('qf-editor-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS);

        $errors = inbox()->saveAnswers($submission, ['email' => 'not an address'], $editor, Inbox::SOURCE_CP, true);
        expect($errors)->not->toBe([])
            ->and(answerOf(freshSubmission($submission), $form, 'email'))->toBe('ada@example.com');

        expect(inbox()->saveAnswers($submission, ['firstName' => 'Grace', 'interests' => ''], $editor, Inbox::SOURCE_CP, true))->toBe([]);
        $submission = freshSubmission($submission);
        expect(answerOf($submission, $form, 'firstName'))->toBe('Grace')
            // What wasn't sent stays.
            ->and(answerOf($submission, $form, 'message'))->toBe('Hello there.')
            ->and(answerOf($submission, $form, 'interests'))->toBeNull()
            ->and(activityOf($submission))->toBe(['edited']);
        $details = json_decode((string)(new Query())->select(['details'])->from(Table::ACTIVITY)->where(['submissionId' => $submission->id])->scalar(), true);
        expect($details['fields'])->toBe(['First name', 'Interests']);
    });

    it('signs links to change answers, and refuses any other', function() {
        $form = inboxForm(['allowEditing' => true, 'editDays' => 3]);
        $submission = inboxSubmission($form);
        $token = inbox()->editToken($submission);
        $other = inboxSubmission($form);

        expect(strlen($token))->toBe(32)
            ->and(inbox()->submissionForEditToken($form, $token)?->id)->toBe($submission->id)
            ->and(inbox()->submissionForEditToken($form, inbox()->editToken($other))?->id)->toBe($other->id)
            ->and(inbox()->submissionForEditToken($form, substr($token, 0, 31) . ($token[31] === 'A' ? 'B' : 'A')))->toBeNull()
            ->and(inbox()->submissionForEditToken($form, inbox()->editToken($submission, time() - 1)))->toBeNull()
            ->and(inbox()->submissionForEditToken($form, 'x'))->toBeNull()
            ->and(inbox()->submissionForEditToken(inboxForm(['allowEditing' => true]), $token))->toBeNull();

        $closed = inboxForm();
        expect(inbox()->submissionForEditToken($closed, inbox()->editToken(inboxSubmission($closed))))->toBeNull();

        // Copies of emails that others read, in the log and in previews, keep the link but not its token.
        $link = 'https://example.test/contact#qf-edit=' . substr($form->uid, 0, 8) . '.' . $token;
        expect(Inbox::withoutEditTokens("Change them: $link."))->toBe('Change them: https://example.test/contact#qf-edit=….')
            ->and(Inbox::withoutEditTokens("<a href=\"$link\">change</a>"))->not->toContain($token);
    });

    it('lets the person who sent the form change their answers by the link, without a new submission', function() {
        $form = inboxForm(['allowEditing' => true]);
        $submission = inboxSubmission($form);
        $token = inbox()->editToken($submission);
        $site = Craft::$app->getSites()->getPrimarySite();
        $submit = Plugin::getInstance()->getSubmit();

        [$status, $data] = $submit->act($form, 'edit', ['qf' => ['edit' => $token]], $site);
        expect($status)->toBe(200)
            ->and((array)$data['values'])->toMatchArray(['firstName' => 'Ada', 'email' => 'ada@example.com']);

        $count = Submission::find()->formId($form->id)->status(null)->count();
        $result = $submit->submit($form, [
            'firstName' => 'Ada',
            'lastName' => 'King',
            'email' => 'ada@example.com',
            'message' => 'Changed my mind.',
            'agree' => '1',
            'qf' => Visitor::qf($form) + ['edit' => $token],
        ], $site);

        expect($result->success)->toBeTrue()
            ->and($result->submission?->id)->toBe($submission->id)
            ->and(Submission::find()->formId($form->id)->status(null)->count())->toBe($count)
            ->and(answerOf(freshSubmission($submission), $form, 'message'))->toBe('Changed my mind.')
            ->and((new Query())->select(['source'])->from(Table::ACTIVITY)->where(['submissionId' => $submission->id, 'action' => 'edited'])->scalar())->toBe(Inbox::SOURCE_SITE);

        $bad = $submit->submit($form, ['firstName' => 'Eve', 'email' => 'eve@example.com', 'message' => 'x', 'agree' => '1', 'qf' => Visitor::qf($form) + ['edit' => str_repeat('A', 32)]], $site);
        expect($bad->success)->toBeFalse()
            ->and($bad->formError)->toContain('expired');
    });

    it('puts the link in notifications for forms that allow it', function() {
        $form = inboxForm(['allowEditing' => true]);
        $submission = inboxSubmission($form);
        $submission->setMeta(['page' => '/contact']);

        expect(inbox()->editUrl($submission))->toMatch('~/contact#qf-edit=' . substr($form->uid, 0, 8) . '\.[A-Za-z0-9_-]{32}$~')
            ->and(inbox()->editUrl(inboxSubmission(inboxForm())))->toBeNull();
    });
});

describe('finding submissions', function() {
    it('filters by an answer, without regard to case', function() {
        $form = inboxForm();
        $a = inboxSubmission($form, ['firstName' => 'Ada', 'people' => '3', 'interests' => ['support', 'sales']]);
        $b = inboxSubmission($form, ['firstName' => 'Grace', 'people' => '12', 'interests' => ['sales'], 'topic' => '']);
        $field = fn(string $handle) => Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, $handle)['uid'];
        $ids = fn(string $handle, string $op, mixed $value = null) => Submission::find()->formId($form->id)->answer($field($handle), $op, $value)->ids();

        expect($ids('firstName', '=', 'ADA'))->toBe([$a->id])
            ->and($ids('firstName', '!=', 'ada'))->toBe([$b->id])
            ->and($ids('firstName', 'contains', 'rac'))->toBe([$b->id])
            ->and($ids('firstName', 'starts', 'gr'))->toBe([$b->id])
            ->and($ids('people', '>', '5'))->toBe([$b->id])
            ->and($ids('people', '<', '5'))->toBe([$a->id])
            ->and($ids('interests', 'includes', 'support'))->toBe([$a->id])
            ->and($ids('topic', 'empty'))->toBe([$b->id])
            ->and($ids('topic', 'notEmpty'))->toBe([$a->id]);
    });

    it('refuses an answer filter on a field that isn’t a UID', function() {
        expect(fn() => Submission::find()->answer('x\' OR 1=1 --', '=', 'a')->ids())->toThrow(InvalidArgumentException::class);
    });
});

describe('submissions on the site', function() {
    it('shows only public statuses’ submissions, and only the fields the form lists', function() {
        $published = addStatus('published', ['public' => true]);
        $form = inboxForm(['publicSubmissions' => true, 'publicFields' => 'firstName, message, email']);
        $shown = inboxSubmission($form, ['firstName' => 'Ada']);
        inboxSubmission($form, ['firstName' => 'Grace']);
        inbox()->setStatus($shown, $published['uid'], null);

        $list = inbox()->publicSubmissions($form);
        expect($list)->toHaveCount(1)
            ->and($list[0]['answers'])->toBe(['firstName' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hello there.'])
            ->and(inbox()->publicCount($form))->toBe(1)
            ->and(inbox()->publicSubmissions(inboxForm(['publicFields' => 'firstName'])))->toBe([]);
    });
});

describe('the spam folder', function() {
    it('moves a submission into the spam folder, marked by whom', function() {
        $form = inboxForm();
        $submission = inboxSubmission($form);
        $editor = savedUserWith('qf-editor-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::DELETE_SUBMISSIONS, Permissions::MANAGE_SPAM);

        $id = Plugin::getInstance()->getSpam()->demote($submission, $editor);
        expect($id)->toBeInt()
            ->and(Submission::find()->id($submission->id)->status(null)->trashed(null)->exists())->toBeFalse();
        $reasons = json_decode((string)(new Query())->select(['reasons'])->from(Table::SPAM)->where(['id' => $id])->scalar(), true);
        expect($reasons[0]['reason'])->toBe('marked');
    });
});
