<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use DateTimeZone;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;

/**
 * Emails about the forms themselves, to the addresses in the plugin's settings: an alert when a notification
 * can't be sent (one an hour at most), and a digest each morning of the day before.
 */
class Alerts extends Component
{
    /** The hour, in the site's time zone, from which the day's digest goes. */
    public const DIGEST_HOUR = 7;

    /** Days without a submission after which a form that had some counts as quiet. */
    public const QUIET_DAYS = 7;

    /**
     * Who gets alerts and digests.
     *
     * @return string[]
     */
    public function recipients(): array
    {
        $addresses = [];
        foreach (Notifications::entries(Plugin::getInstance()->getSettings()->alertRecipients) as $entry) {
            array_push($addresses, ...Notifications::validAddresses(str_starts_with($entry, '$') ? Compat::env($entry) : $entry));
        }

        return array_values(array_unique($addresses));
    }

    /**
     * An email failed for good: tell the people who get alerts, unless they were told in the last hour.
     *
     * @param array<string, mixed> $email The failed row
     */
    public function failed(array $email): ?int
    {
        $to = $this->recipients();
        if ($to === [] || !Compat::claimOnce('alert-failed|' . intdiv(time(), 3600), 3700)) {
            return null;
        }
        $form = $email['formId'] !== null ? Plugin::getInstance()->getForms()->getById((int)$email['formId']) : null;
        $site = Craft::$app->getSites()->getPrimarySite();
        $subject = Craft::t('quick-forms', 'An email from {site} didn’t go out', ['site' => $site->getName()]);
        $lines = [
            Craft::t('quick-forms', 'An email that {form} sends couldn’t be sent, after {count} tries.', ['form' => $form->name ?? '—', 'count' => $email['attempts']]),
            Craft::t('quick-forms', 'Subject: {subject}', ['subject' => $email['subject'] !== '' ? $email['subject'] : '—']),
            Craft::t('quick-forms', 'What went wrong: {error}', ['error' => (string)$email['error']]),
            Craft::t('quick-forms', 'Later failures in the next hour aren’t sent separately. The log shows them all: {url}', ['url' => UrlHelper::cpUrl('quick-forms/emails', ['state' => Emails::FAILED])]),
        ];

        return $this->message(Emails::KIND_ALERT, $to, $subject, $lines);
    }

    /**
     * The digest of yesterday, once a day from {@see DIGEST_HOUR}, when it's turned on.
     */
    public function digest(?DateTime $now = null): ?int
    {
        $settings = Plugin::getInstance()->getSettings();
        $to = $this->recipients();
        if (!$settings->sendDigest || $to === []) {
            return null;
        }
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $now = (clone ($now ?? new DateTime()))->setTimezone($zone);
        if ((int)$now->format('G') < self::DIGEST_HOUR) {
            return null;
        }
        $today = (clone $now)->setTime(0, 0);
        $yesterday = (clone $today)->modify('-1 day');
        $sent = (new Query())->from(Table::EMAILS)
            ->where(['kind' => Emails::KIND_DIGEST])
            ->andWhere(['>=', 'dateCreated', Db::prepareDateForDb($today)])
            ->exists();
        if ($sent || !Compat::claimOnce('digest|' . $today->format('Y-m-d'), 2 * 86400)) {
            return null;
        }

        $site = Craft::$app->getSites()->getPrimarySite();
        $range = ['and', ['>=', 'dateCreated', Db::prepareDateForDb($yesterday)], ['<', 'dateCreated', Db::prepareDateForDb($today)]];
        $submissions = (new Query())->select(['formId', 'count' => 'COUNT(*)'])->from(Table::SUBMISSIONS)->where($range)->groupBy(['formId'])->pairs();
        $spam = (new Query())->select(['formId', 'count' => 'COUNT(*)'])->from(Table::SPAM)->where($range)->groupBy(['formId'])->pairs();
        $failed = (int)(new Query())->from(Table::EMAILS)->where($range)->andWhere(['state' => Emails::FAILED])->count();
        $quietSince = Db::prepareDateForDb((clone $today)->modify('-' . self::QUIET_DAYS . ' days'));
        $recent = (new Query())->select(['formId'])->distinct()->from(Table::SUBMISSIONS)->where(['>=', 'dateCreated', $quietSince])->column();
        $before = (new Query())->select(['formId'])->distinct()->from(Table::SUBMISSIONS)
            ->where(['<', 'dateCreated', $quietSince])
            ->andWhere(['>=', 'dateCreated', Db::prepareDateForDb((clone $today)->modify('-' . (self::QUIET_DAYS + 30) . ' days'))])
            ->column();
        $quiet = array_diff(array_map('intval', $before), array_map('intval', $recent));

        $forms = (new Query())->select(['id', 'name', 'status'])->from(Table::FORMS)->where(['dateDeleted' => null])->orderBy(['name' => SORT_ASC])->all();
        $lines = [Craft::t('quick-forms', 'What your forms had on {date}:', ['date' => Craft::$app->getFormatter()->asDate($yesterday, 'long')])];
        $any = false;
        foreach ($forms as $form) {
            $count = (int)($submissions[$form['id']] ?? 0);
            $caught = (int)($spam[$form['id']] ?? 0);
            if ($count === 0 && $caught === 0) {
                continue;
            }
            $any = true;
            $lines[] = '- ' . Craft::t('quick-forms', '{form}: {count, plural, =1{one submission} other{# submissions}}, {spam, plural, =0{no spam} =1{one caught as spam} other{# caught as spam}}', [
                'form' => $form['name'],
                'count' => $count,
                'spam' => $caught,
            ]);
        }
        if (!$any) {
            $lines[] = '- ' . Craft::t('quick-forms', 'No form was sent.');
        }
        if ($failed > 0) {
            $lines[] = Craft::t('quick-forms', '{count, plural, =1{One email} other{# emails}} couldn’t be sent: {url}', ['count' => $failed, 'url' => UrlHelper::cpUrl('quick-forms/emails', ['state' => Emails::FAILED])]);
        }
        $names = array_column(array_filter($forms, static fn(array $form): bool => $form['status'] === 'enabled' && in_array((int)$form['id'], $quiet, true)), 'name');
        if ($names !== []) {
            $lines[] = Craft::t('quick-forms', 'These forms had answers before but none in the last {days} days, so they may be broken: {forms}', ['days' => self::QUIET_DAYS, 'forms' => implode(', ', $names)]);
        }

        return $this->message(Emails::KIND_DIGEST, $to, Craft::t('quick-forms', 'Your forms on {site} yesterday', ['site' => $site->getName()]), $lines);
    }

    /**
     * Queues a short message to the site's own people (alerts, the digest, approval requests): plain lines, with web
     * addresses as links, in the default layout, from the site's sender.
     *
     * @param string[] $to
     * @param string[] $lines Paragraphs, or list items that start with `- `
     */
    public function message(string $kind, array $to, string $subject, array $lines, ?int $formId = null, ?int $submissionId = null): int
    {
        $plugin = Plugin::getInstance();
        $site = Craft::$app->getSites()->getPrimarySite();
        $document = ['name' => $site->getName(), 'pages' => []];
        $body = '';
        foreach ($lines as $i => $line) {
            $isItem = str_starts_with($line, '- ');
            $previousIsItem = $i > 0 && str_starts_with($lines[$i - 1], '- ');
            $body .= ($i === 0 ? '' : ($isItem && $previousIsItem ? "\n" : "\n\n")) . $line;
        }
        $html = '';
        $text = $body;
        foreach (preg_split('/\n\n/', $body) ?: [] as $block) {
            $items = explode("\n", $block);
            $html .= str_starts_with($block, '- ')
                ? '<ul>' . implode('', array_map(static fn(string $item): string => '<li>' . self::linked(substr($item, 2)) . '</li>', $items)) . '</ul>'
                : '<p>' . self::linked($block) . '</p>';
        }
        $from = Compat::mailFrom($site->id);
        $id = $plugin->getEmails()->create([
            'formId' => $formId,
            'submissionId' => $submissionId,
            'kind' => $kind,
            'siteId' => $site->id,
            'language' => $site->language,
            'fromName' => $from['name'],
            'fromEmail' => $from['email'],
            'recipients' => array_map(static fn(string $email): array => ['email' => $email, 'visitor' => false], $to),
            'subject' => $subject,
            'htmlBody' => $plugin->getNotifications()->layout('', $subject, $html, $document, $site),
            'textBody' => $text,
        ]);
        $plugin->getEmails()->queue($id);

        return $id;
    }

    /**
     * Escaped text with its web addresses as links.
     */
    private static function linked(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return (string)preg_replace('~https?://[^\s<>"]+~', '<a href="$0">$0</a>', $escaped);
    }
}
