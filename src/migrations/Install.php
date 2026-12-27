<?php

namespace wedevstudios\quickforms\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Table as CraftTable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\Plugin;

/**
 * Creates the complete Quick Forms schema.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(Table::FORMS, [
            'id' => $this->primaryKey(),
            'handle' => $this->string(64)->notNull(),
            'name' => $this->string(255)->notNull(),
            'groupName' => $this->string(255),
            'status' => $this->string(20)->notNull()->defaultValue('enabled'),
            // The whole form; see services\Documents.
            'document' => $this->json()->notNull(),
            'schemaVersion' => $this->smallInteger()->notNull(),
            // The number of the version that the document is.
            'version' => $this->integer()->notNull()->defaultValue(1),
            'dateDeleted' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::FORMS, ['uid'], true);
        $this->createIndex(null, Table::FORMS, ['handle']);
        $this->createIndex(null, Table::FORMS, ['dateDeleted']);

        $this->createTable(Table::FORM_VERSIONS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            'num' => $this->integer()->notNull(),
            'document' => $this->json()->notNull(),
            'authorId' => $this->integer(),
            // Where the change came from: cp, console, import, restore, duplicate.
            'source' => $this->string(20)->notNull(),
            'note' => $this->string(255),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::FORM_VERSIONS, ['formId', 'num'], true);
        $this->addForeignKey(null, Table::FORM_VERSIONS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::FORM_VERSIONS, ['authorId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->createTable(Table::TRANSLATIONS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            // Either a site, for text that one site shows, or a language, for every site in it.
            'siteId' => $this->integer(),
            'language' => $this->string(12),
            // A UID in the form and a property, such as `…uid….label` or `…uid….options.yes`.
            'textKey' => $this->string(300)->notNull(),
            'text' => $this->text()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::TRANSLATIONS, ['formId', 'language']);
        $this->createIndex(null, Table::TRANSLATIONS, ['formId', 'siteId']);
        $this->addForeignKey(null, Table::TRANSLATIONS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::TRANSLATIONS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE');

        $this->createTable(Table::SUBMISSIONS, [
            'id' => $this->integer()->notNull(),
            'formId' => $this->integer()->notNull(),
            // The number of the form version it was sent to.
            'formVersion' => $this->integer()->notNull(),
            // The site it was sent from.
            'fromSiteId' => $this->integer(),
            'language' => $this->string(12)->notNull(),
            // A submission status in project config (quickForms.statuses).
            'statusUid' => $this->uid()->null(),
            'assigneeId' => $this->integer(),
            'userId' => $this->integer(),
            // The answers, by field UID; see elements\Submission.
            'answers' => $this->json()->notNull(),
            // Where and how it was sent (page, and the IP address when a form keeps it).
            'meta' => $this->json()->notNull(),
            // The form's approval steps: `pending` (at step `approvalStep`, from 0), `approved` or `rejected`.
            'approvalState' => $this->string(10),
            'approvalStep' => $this->smallInteger(),
            // The form's payment, if it takes one: `pending`, `paid`, `failed`, `cancelled` or `refunded`; the
            // details are in the payments table.
            'paymentState' => $this->string(10),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[id]])',
        ]);
        $this->createIndex(null, Table::SUBMISSIONS, ['formId', 'statusUid']);
        $this->createIndex(null, Table::SUBMISSIONS, ['formId', 'id']);
        // Each form's submissions newest first, a page at a time, without sorting them all.
        $this->createIndex(null, Table::SUBMISSIONS, ['formId', 'dateCreated']);
        $this->createIndex(null, Table::SUBMISSIONS, ['assigneeId']);
        $this->createIndex(null, Table::SUBMISSIONS, ['approvalState', 'formId', 'approvalStep']);
        $this->addForeignKey(null, Table::SUBMISSIONS, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::SUBMISSIONS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::SUBMISSIONS, ['fromSiteId'], CraftTable::SITES, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::SUBMISSIONS, ['assigneeId'], CraftTable::USERS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::SUBMISSIONS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        // Posts the spam checks caught. A plain table, so a flood of spam costs one insert a post and nothing else.
        $this->createTable(Table::SPAM, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            'formVersion' => $this->integer()->notNull(),
            'fromSiteId' => $this->integer(),
            'language' => $this->string(12)->notNull(),
            // Why it was caught: a list of reasons such as `honeypot` or `blockedWord`, with details.
            'reasons' => $this->json()->notNull(),
            // The answers by field UID, cleaned up but not checked; none when the form keeps nothing.
            'answers' => $this->json()->notNull(),
            // Where and how it was sent, as for submissions.
            'meta' => $this->json()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::SPAM, ['formId', 'dateCreated']);
        $this->createIndex(null, Table::SPAM, ['dateCreated']);
        $this->addForeignKey(null, Table::SPAM, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::SPAM, ['fromSiteId'], CraftTable::SITES, ['id'], 'SET NULL');

        // Answers kept before a form is sent: for a resume link, or as a partial entry. Never in a session.
        $this->createTable(Table::DRAFTS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            // `resume` (the visitor asked to carry on later) or `partial` (the form keeps unfinished answers).
            'kind' => $this->string(10)->notNull(),
            // A keyed hash of the resume link's token or of the visitor's partial-entry key; never the token.
            'tokenHash' => $this->char(64)->notNull(),
            'siteId' => $this->integer(),
            // The page the visitor was on.
            'pageUid' => $this->uid()->null(),
            // The answers by field UID, as JSON, encrypted with the site's key.
            'answers' => $this->text()->notNull(),
            'dateExpires' => $this->dateTime()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::DRAFTS, ['tokenHash'], true);
        $this->createIndex(null, Table::DRAFTS, ['formId', 'kind']);
        $this->createIndex(null, Table::DRAFTS, ['dateExpires']);
        $this->addForeignKey(null, Table::DRAFTS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DRAFTS, ['siteId'], CraftTable::SITES, ['id'], 'SET NULL');

        // Files visitors sent, and drawn signatures: each an asset in the uploads volume. An upload is `pending` from
        // when it's sent until its form is, and is deleted once it expires; then `attached` to its submission. A
        // submission that's gone leaves its uploads unattached, and the cleanup deletes them too.
        $this->createTable(Table::UPLOADS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            'fieldUid' => $this->uid()->notNull(),
            'submissionId' => $this->integer(),
            'assetId' => $this->integer(),
            // `pending` or `attached`.
            'state' => $this->string(10)->notNull(),
            // `file` or `signature`.
            'kind' => $this->string(10)->notNull(),
            // The file's name on the visitor's device, for people; the asset has a name of its own.
            'name' => $this->string(255)->notNull(),
            'mimeType' => $this->string(100)->notNull(),
            'size' => $this->bigInteger()->notNull(),
            'dateExpires' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::UPLOADS, ['uid'], true);
        $this->createIndex(null, Table::UPLOADS, ['state', 'dateExpires']);
        $this->createIndex(null, Table::UPLOADS, ['submissionId']);
        $this->addForeignKey(null, Table::UPLOADS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::UPLOADS, ['submissionId'], Table::SUBMISSIONS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::UPLOADS, ['assetId'], CraftTable::ELEMENTS, ['id'], 'SET NULL');

        // Every email the plugin sends, written before it's queued by its ID, and kept as it went out for the log.
        $this->createTable(Table::EMAILS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer(),
            'submissionId' => $this->integer(),
            'notificationUid' => $this->string(36),
            // `notification`, `test`, `alert` or `digest`.
            'kind' => $this->string(20)->notNull(),
            // `queued`, `sending`, `sent`, `failed` or `skipped`.
            'state' => $this->string(10)->notNull(),
            'siteId' => $this->integer(),
            'language' => $this->string(12),
            'fromName' => $this->string(255)->notNull()->defaultValue(''),
            'fromEmail' => $this->string(255)->notNull(),
            // A JSON list of `{email, visitor}`: whether the address came from an answer.
            'recipients' => $this->text()->notNull(),
            // Text, not strings: kept encrypted for forms with encrypted fields.
            'replyTo' => $this->text(),
            'subject' => $this->text()->notNull(),
            'htmlBody' => $this->mediumText(),
            'textBody' => $this->mediumText(),
            // A JSON list of what to attach when it's sent: `pdf` and `files`.
            'attachments' => $this->string(255),
            // Whether the copy goes once it's sent, for forms that keep no answers.
            'forget' => $this->boolean()->notNull()->defaultValue(false),
            'attempts' => $this->smallInteger()->notNull()->defaultValue(0),
            'error' => $this->text(),
            'resendOf' => $this->integer(),
            'userId' => $this->integer(),
            'dateSent' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::EMAILS, ['state', 'dateUpdated']);
        $this->createIndex(null, Table::EMAILS, ['formId', 'dateCreated']);
        $this->createIndex(null, Table::EMAILS, ['submissionId']);
        $this->addForeignKey(null, Table::EMAILS, ['formId'], Table::FORMS, ['id'], 'CASCADE');

        // The team's notes on a submission, replies to the person who sent it, and decisions on approval steps.
        $this->createTable(Table::NOTES, [
            'id' => $this->primaryKey(),
            'submissionId' => $this->integer()->notNull(),
            'userId' => $this->integer(),
            // `note`, `reply` or `approval`.
            'kind' => $this->string(10)->notNull(),
            'body' => $this->text()->notNull(),
            // A reply's email row and subject; an approval's step and decision.
            'meta' => $this->json()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::NOTES, ['submissionId', 'dateCreated']);
        $this->addForeignKey(null, Table::NOTES, ['submissionId'], Table::SUBMISSIONS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::NOTES, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        // What happened to submissions, and who did it: a status or an assignee changed, answers edited, exported.
        $this->createTable(Table::ACTIVITY, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer(),
            'submissionId' => $this->integer(),
            'userId' => $this->integer(),
            'action' => $this->string(40)->notNull(),
            // `cp`, `site`, `console` or `queue`.
            'source' => $this->string(20)->notNull(),
            // What changed, without answers: field labels, status names.
            'details' => $this->json()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::ACTIVITY, ['submissionId', 'dateCreated']);
        $this->createIndex(null, Table::ACTIVITY, ['formId', 'dateCreated']);
        $this->addForeignKey(null, Table::ACTIVITY, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::ACTIVITY, ['submissionId'], Table::SUBMISSIONS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::ACTIVITY, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        // Saved exports, which can run on a schedule and email a link to the file.
        $this->createTable(Table::EXPORT_PROFILES, [
            'id' => $this->primaryKey(),
            'name' => $this->string(255)->notNull(),
            'userId' => $this->integer(),
            'formId' => $this->integer()->notNull(),
            'format' => $this->string(10)->notNull(),
            // The columns, statuses and period.
            'settings' => $this->json()->notNull(),
            // ``, `daily`, `weekly` or `monthly`.
            'schedule' => $this->string(10)->notNull()->defaultValue(''),
            // A JSON list of user IDs.
            'recipients' => $this->text()->notNull(),
            'lastRunAt' => $this->dateTime(),
            'nextRunAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::EXPORT_PROFILES, ['nextRunAt']);
        $this->addForeignKey(null, Table::EXPORT_PROFILES, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::EXPORT_PROFILES, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        // Each export, written before it's queued, with how far it got, so an interrupted one carries on.
        $this->createTable(Table::EXPORTS, [
            'id' => $this->primaryKey(),
            'userId' => $this->integer(),
            'profileId' => $this->integer(),
            'formId' => $this->integer(),
            'format' => $this->string(10)->notNull(),
            // `queued`, `running`, `done` or `failed`.
            'state' => $this->string(10)->notNull(),
            // Which submissions and columns.
            'criteria' => $this->json()->notNull(),
            'total' => $this->integer()->notNull()->defaultValue(0),
            'done' => $this->integer()->notNull()->defaultValue(0),
            // The last submission written, and the file's size after it.
            'lastId' => $this->integer()->notNull()->defaultValue(0),
            'bytes' => $this->bigInteger()->notNull()->defaultValue(0),
            'fileName' => $this->string(255)->notNull(),
            'error' => $this->text(),
            'dateCompleted' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::EXPORTS, ['state', 'dateUpdated']);
        $this->createIndex(null, Table::EXPORTS, ['userId', 'dateCreated']);
        $this->addForeignKey(null, Table::EXPORTS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::EXPORTS, ['profileId'], Table::EXPORT_PROFILES, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::EXPORTS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::EMAILS, ['submissionId'], Table::SUBMISSIONS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::EMAILS, ['resendOf'], Table::EMAILS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::EMAILS, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        // Each call to an integration: written when the form is sent, then sent by a queue job, tried again with
        // longer and longer waits. The payload is what goes, already mapped; the response is a short summary.
        $this->createTable(Table::DELIVERIES, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer(),
            'submissionId' => $this->integer(),
            'integrationUid' => $this->string(36)->notNull(),
            // The provider's handle, such as `hubspot` or `webhook`, and where the data goes, such as its host.
            'provider' => $this->string(40)->notNull(),
            'target' => $this->string(255)->notNull()->defaultValue(''),
            // `queued`, `sending`, `retrying`, `done`, `failed`, `stopped` or `skipped`.
            'state' => $this->string(10)->notNull(),
            'payload' => $this->mediumText(),
            'payloadHash' => $this->string(64),
            // What the provider's calls have done so far, so a retry doesn't repeat them (such as a contact's ID).
            'progress' => $this->text(),
            'attempts' => $this->smallInteger()->notNull()->defaultValue(0),
            'nextAttemptAt' => $this->dateTime(),
            'responseCode' => $this->smallInteger(),
            'summary' => $this->string(255),
            'error' => $this->text(),
            // Whether the payload goes once it's final, for forms that keep no answers.
            'forget' => $this->boolean()->notNull()->defaultValue(false),
            'resendOf' => $this->integer(),
            'userId' => $this->integer(),
            'dateDone' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::DELIVERIES, ['state', 'nextAttemptAt']);
        $this->createIndex(null, Table::DELIVERIES, ['formId', 'integrationUid', 'dateCreated']);
        $this->createIndex(null, Table::DELIVERIES, ['submissionId']);
        $this->addForeignKey(null, Table::DELIVERIES, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DELIVERIES, ['submissionId'], Table::SUBMISSIONS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::DELIVERIES, ['resendOf'], Table::DELIVERIES, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::DELIVERIES, ['userId'], CraftTable::USERS, ['id'], 'SET NULL');

        // How each integration of each form is doing: its last good call and last failure, and whether it stopped
        // because the receiver said it's gone (HTTP 410).
        $this->createTable(Table::INTEGRATION_STATE, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            'integrationUid' => $this->string(36)->notNull(),
            'lastOkAt' => $this->dateTime(),
            'lastErrorAt' => $this->dateTime(),
            'lastError' => $this->string(255),
            'stoppedAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::INTEGRATION_STATE, ['formId', 'integrationUid'], true);
        $this->addForeignKey(null, Table::INTEGRATION_STATE, ['formId'], Table::FORMS, ['id'], 'CASCADE');

        // Each payment a submission started: the amount the server worked out, and where the provider has it. The
        // submission's own `paymentState` follows `state`. A payment outlives a submission deleted for good, as a
        // record of the money.
        $this->createTable(Table::PAYMENTS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer(),
            'submissionId' => $this->integer(),
            'siteId' => $this->integer(),
            'fieldUid' => $this->string(36)->notNull(),
            // `stripe`, `paypal`, `mollie` or `square`.
            'gateway' => $this->string(20)->notNull(),
            // `week`, `month` or `year` for a subscription; null for one payment.
            'repeats' => $this->string(5),
            'amount' => $this->bigInteger()->notNull(),
            'currency' => $this->string(3)->notNull(),
            'description' => $this->string(255)->notNull(),
            // `new` (no page yet), `pending`, `paid`, `failed`, `cancelled` or `refunded`.
            'state' => $this->string(10)->notNull(),
            // The provider's checkout, session or order, and the money taken.
            'providerId' => $this->string(255),
            'providerPaymentId' => $this->string(255),
            'checkoutUrl' => $this->text(),
            'subscriptionId' => $this->string(255),
            'subscriptionStatus' => $this->string(30),
            // How many payment pages were started for it.
            'attempts' => $this->smallInteger()->notNull()->defaultValue(0),
            'refunded' => $this->bigInteger()->notNull()->defaultValue(0),
            'payerName' => $this->string(255),
            'payerEmail' => $this->string(255),
            'error' => $this->text(),
            // The page the form was on, to come back to.
            'pageUrl' => $this->text(),
            'datePaid' => $this->dateTime(),
            'dateChecked' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::PAYMENTS, ['gateway', 'providerId']);
        $this->createIndex(null, Table::PAYMENTS, ['gateway', 'providerPaymentId']);
        $this->createIndex(null, Table::PAYMENTS, ['gateway', 'subscriptionId']);
        $this->createIndex(null, Table::PAYMENTS, ['state', 'dateCreated']);
        $this->createIndex(null, Table::PAYMENTS, ['submissionId']);
        $this->createIndex(null, Table::PAYMENTS, ['formId', 'dateCreated']);
        $this->addForeignKey(null, Table::PAYMENTS, ['formId'], Table::FORMS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::PAYMENTS, ['submissionId'], Table::SUBMISSIONS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::PAYMENTS, ['siteId'], CraftTable::SITES, ['id'], 'SET NULL');

        // Providers' notifications, so one that comes twice is handled once.
        $this->createTable(Table::PAYMENT_EVENTS, [
            'id' => $this->primaryKey(),
            'gateway' => $this->string(20)->notNull(),
            'eventId' => $this->string(255)->notNull(),
            'eventType' => $this->string(100),
            // `received`, `processed`, `unmatched` (not one of ours) or `failed` (to be sent again).
            'status' => $this->string(10)->notNull(),
            'attempts' => $this->smallInteger()->notNull()->defaultValue(1),
            'error' => $this->text(),
            'dateProcessed' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::PAYMENT_EVENTS, ['gateway', 'eventId'], true);
        $this->createIndex(null, Table::PAYMENT_EVENTS, ['dateCreated']);

        // How far visitors get, counted per form and day without cookies: `view`, `start`, `page:<uid>`, `submit`.
        $this->createTable(Table::FUNNEL, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            'day' => $this->date()->notNull(),
            'step' => $this->string(50)->notNull(),
            'hits' => $this->integer()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::FUNNEL, ['formId', 'day', 'step'], true);
        $this->addForeignKey(null, Table::FUNNEL, ['formId'], Table::FORMS, ['id'], 'CASCADE');

        // Email addresses in answers, as keyed hashes, so a person's data can be found even in encrypted answers.
        $this->createTable(Table::PEOPLE, [
            'id' => $this->primaryKey(),
            'hash' => $this->char(64)->notNull(),
            'formId' => $this->integer(),
            'submissionId' => $this->integer(),
            'draftId' => $this->integer(),
            'spamId' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::PEOPLE, ['hash']);
        $this->createIndex(null, Table::PEOPLE, ['submissionId']);
        $this->createIndex(null, Table::PEOPLE, ['draftId']);
        $this->createIndex(null, Table::PEOPLE, ['spamId']);
        $this->addForeignKey(null, Table::PEOPLE, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::PEOPLE, ['submissionId'], Table::SUBMISSIONS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::PEOPLE, ['draftId'], Table::DRAFTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::PEOPLE, ['spamId'], Table::SPAM, ['id'], 'CASCADE');

        // What people agreed to and when, with the wording they saw. An erase removes who; the record of consent stays.
        $this->createTable(Table::CONSENTS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer(),
            'formVersion' => $this->integer(),
            'submissionId' => $this->integer(),
            'fieldUid' => $this->string(36)->notNull(),
            'text' => $this->text()->notNull(),
            'noticeVersion' => $this->string(50),
            'language' => $this->string(12),
            'emailHash' => $this->char(64),
            'dateGiven' => $this->dateTime()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::CONSENTS, ['emailHash']);
        $this->createIndex(null, Table::CONSENTS, ['submissionId']);
        $this->createIndex(null, Table::CONSENTS, ['formId', 'dateGiven']);
        $this->addForeignKey(null, Table::CONSENTS, ['formId'], Table::FORMS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::CONSENTS, ['submissionId'], Table::SUBMISSIONS, ['id'], 'SET NULL');

        // Form health: each incident opens once, is emailed once, and resolves when what caused it has gone. Only one
        // incident per key is open at a time; resolved ones stay as the history.
        $this->createTable(Table::ALERTS, [
            'id' => $this->primaryKey(),
            'key' => $this->string(100)->notNull(),
            'kind' => $this->string(20)->notNull(),
            'formId' => $this->integer(),
            'details' => $this->json()->notNull(),
            'dateOpened' => $this->dateTime()->notNull(),
            'dateResolved' => $this->dateTime(),
            'dateNotified' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::ALERTS, ['key', 'dateResolved']);
        $this->createIndex(null, Table::ALERTS, ['dateOpened']);
        $this->addForeignKey(null, Table::ALERTS, ['formId'], Table::FORMS, ['id'], 'CASCADE');

        // A few values the plugin keeps for itself: when the scheduler last ran, and the version whose checks were seen.
        $this->createTable(Table::STATE, [
            'id' => $this->primaryKey(),
            'name' => $this->string(100)->notNull(),
            'value' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::STATE, ['name'], true);

        // AI calls by day, user and site, against the caps. 0 is no user (work the site does itself, such as spam
        // scoring) or no site, so the unique index holds on every database.
        $this->createTable(Table::AI_USAGE, [
            'id' => $this->primaryKey(),
            'day' => $this->date()->notNull(),
            'userId' => $this->integer()->notNull()->defaultValue(0),
            'siteId' => $this->integer()->notNull()->defaultValue(0),
            'feature' => $this->string(20)->notNull(),
            'calls' => $this->integer()->notNull()->defaultValue(0),
            'inputTokens' => $this->integer()->notNull()->defaultValue(0),
            'outputTokens' => $this->integer()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::AI_USAGE, ['day', 'userId', 'siteId', 'feature'], true);

        // What was imported from other form plugins, by where it came from, so an import run again brings only what's new.
        $this->createTable(Table::IMPORTS, [
            'id' => $this->primaryKey(),
            'source' => $this->string(50)->notNull(),
            'kind' => $this->string(20)->notNull(),
            'sourceKey' => $this->string(100)->notNull(),
            'targetId' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
        ]);
        $this->createIndex(null, Table::IMPORTS, ['source', 'kind', 'sourceKey'], true);

        Plugin::getInstance()->getStatuses()->installDefaults();

        return true;
    }

    public function safeDown(): bool
    {
        // Submissions live in Craft's own tables too.
        $this->delete(CraftTable::ELEMENTS, ['type' => [Submission::class]]);
        foreach (Table::all() as $table) {
            $this->dropTableIfExists($table);
        }
        Craft::$app->getProjectConfig()->remove(Plugin::PROJECT_CONFIG_PATH, 'Uninstall Quick Forms');

        return true;
    }
}
