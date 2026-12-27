<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Json;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\fields\ChoiceField;
use wedevstudios\quickforms\fields\Scale;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * Quiz scores and survey results.
 *
 * A quiz score is the sum of the scores of the choices someone picked, worked out on the server from the answers
 * it checked. Results count the answers to choice fields and ratings across a form's submissions: counts only,
 * never anyone's answers. Choice fields and ratings can't be encrypted, so the answers are read as they are stored.
 */
final class Results extends Component
{
    /** How many submissions are read at a time. */
    private const BATCH = 1000;

    /** How long counts are kept before they're counted again, in seconds. */
    private const CACHE_SECONDS = 120;

    /**
     * Whether a form scores its answers.
     *
     * @param array<string, mixed> $document
     */
    public function scores(array $document): bool
    {
        return (bool)($document['settings']['scoring'] ?? false);
    }

    /**
     * The score of a set of answers, and the most anyone can score. Only fields that were shown count, so the most
     * possible is what the person could have scored on the questions they saw.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values Answers by field UID
     * @param string[]|null $shown UIDs of the fields that were shown; null for all
     * @return array{score: int|float, maxScore: int|float}
     */
    public function score(array $document, array $values, ?array $shown = null): array
    {
        $score = 0;
        $most = 0;
        $types = Plugin::getInstance()->getFieldTypes();
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
            $type = $types->of($field);
            if (!$type instanceof ChoiceField || ($shown !== null && !in_array($uid, $shown, true))) {
                continue;
            }
            $scores = [];
            foreach ($field['settings']['options'] ?? [] as $option) {
                if (isset($option['score'])) {
                    $scores[(string)$option['value']] = $option['score'];
                }
            }
            if ($scores === []) {
                continue;
            }
            $chosen = $values[$uid] ?? null;
            foreach (is_array($chosen) ? $chosen : [$chosen] as $value) {
                $score += is_scalar($value) ? ($scores[(string)$value] ?? 0) : 0;
            }
            $most += $type::allowsMany()
                ? array_sum(array_filter($scores, static fn($points) => $points > 0))
                : max(0, ...array_values($scores));
        }

        return ['score' => self::tidy($score), 'maxScore' => self::tidy($most)];
    }

    /**
     * `score` and `maxScore` for placeholders, as text, when the form scores its answers.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values The answers to the fields that showed, by UID
     * @return array<string, string>
     */
    public function placeholders(array $document, array $values): array
    {
        if (!$this->scores($document)) {
            return [];
        }
        $score = $this->score($document, $values, array_keys($values));
        $formatter = Craft::$app->getFormatter();

        return [
            'score' => $formatter->asDecimal($score['score'], is_int($score['score']) ? 0 : null),
            'maxScore' => $formatter->asDecimal($score['maxScore'], is_int($score['maxScore']) ? 0 : null),
        ];
    }

    /**
     * The answers to a form's choice fields and ratings, counted.
     *
     * Each field gives its label, how many people answered it, and a row for each choice with its count and its
     * share of those who answered. Checkboxes' shares add up to more than 100%, as each person can pick several.
     * Ratings add their average. Quizzes add the average score.
     *
     * Counts are kept for a few minutes. A submission newer than the kept counts can be added with `$extra`, so
     * someone who has just answered a poll sees their own answer counted.
     *
     * @param array<string, mixed>|null $document The form in the site's language, for the labels; the form's own when null
     * @param array{id: int, answers: array<string, mixed>, score?: int|float|null}|null $extra
     * @return array{total: int, fields: list<array<string, mixed>>, score: array<string, mixed>|null}
     */
    public function of(Form $form, ?array $document = null, bool $cached = true, ?array $extra = null): array
    {
        $document ??= $form->document;
        $key = "results:$form->id:$form->version";
        $tally = $cached ? Compat::cacheGet($key) : null;
        if (!is_array($tally)) {
            $tally = $this->tally($form);
            Compat::cacheSet($key, $tally, self::CACHE_SECONDS);
        }
        if ($extra !== null && $extra['id'] > $tally['upTo']) {
            $this->add($tally, $extra['answers'], $extra['score'] ?? null);
        }

        $types = Plugin::getInstance()->getFieldTypes();
        $fields = [];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
            $type = $types->of($field);
            if (isset($tally['fields'][$uid]) && ($type instanceof ChoiceField || $type instanceof Scale)) {
                $fields[] = $this->field($field, $type, $tally['fields'][$uid]);
            }
        }
        $scoring = $this->scores($document);

        return [
            'total' => $tally['total'],
            'fields' => $fields,
            'score' => $scoring ? [
                'count' => $tally['scored'],
                'average' => $tally['scored'] > 0 ? round($tally['scoreSum'] / $tally['scored'], 2) : null,
                'maxScore' => $this->score($document, [])['maxScore'],
                'scores' => self::sortedScores($tally['scores'] ?? []),
            ] : null,
        ];
    }

    /**
     * How many submissions had each score, from the lowest score.
     *
     * @param array<int|string, int> $scores
     * @return list<array{score: string, count: int}>
     */
    private static function sortedScores(array $scores): array
    {
        uksort($scores, static fn($a, $b) => (float)$a <=> (float)$b);
        $rows = [];
        foreach ($scores as $score => $count) {
            $rows[] = ['score' => (string)$score, 'count' => $count];
        }

        return $rows;
    }

    /**
     * Results that may be shown to the public after a post: only when the form shows them and enough people have
     * answered, and only counts of its choice fields and ratings, never anyone's score.
     *
     * @param array<string, mixed> $document The form in the site's language
     * @param array<string, mixed> $values The answers just sent, by field UID
     * @return array{total: int, fields: list<array<string, mixed>>, score: null}|null
     */
    public function public(Form $form, array $document, ?int $submissionId, array $values): ?array
    {
        $settings = $document['settings'];
        if (!($settings['showResults'] ?? false) || !$settings['storeData']) {
            return null;
        }
        $results = $this->of($form, $document, true, $submissionId !== null ? ['id' => $submissionId, 'answers' => $values] : null);
        if ($results['total'] < max(1, (int)($settings['resultsMinimum'] ?? 5)) || $results['fields'] === []) {
            return null;
        }
        $results['score'] = null;

        return $results;
    }

    /**
     * Public results as visitors get them: the title, and for each field its label, how many answered, and each
     * choice's label and share, with the words a screen reader and the table need.
     *
     * @param array{total: int, fields: list<array<string, mixed>>, score: mixed} $results
     * @return array{title: string, choice: string, share: string, fields: list<array<string, mixed>>}
     */
    public function forVisitors(array $results): array
    {
        $formatter = Craft::$app->getFormatter();
        $fields = [];
        foreach ($results['fields'] as $field) {
            $fields[] = [
                'label' => $field['label'],
                'answered' => Craft::t('quick-forms', '{num, plural, =1{# answer} other{# answers}}', ['num' => $field['answered']])
                    . ($field['average'] !== null ? ' · ' . Craft::t('quick-forms', 'Average {average}', ['average' => $formatter->asDecimal($field['average'], 1)]) : ''),
                'rows' => array_map(static fn(array $row) => [
                    'label' => $row['label'],
                    'percent' => $row['percent'],
                    'share' => $formatter->asPercent($row['percent'] / 100, 0),
                ], $field['rows']),
            ];
        }

        return [
            'title' => Craft::t('quick-forms', 'Results so far, from {num, plural, =1{# person} other{# people}}', ['num' => $results['total']]),
            'choice' => Craft::t('quick-forms', 'Answer'),
            'share' => Craft::t('quick-forms', 'Share'),
            'fields' => $fields,
        ];
    }

    /**
     * Counts the answers of every submission of a form that isn't in the trash, a thousand at a time.
     *
     * @return array{total: int, upTo: int, scoreSum: int|float, scored: int, scores: array<int|string, int>, fields: array<string, array{answered: int, counts: array<int|string, int>, sum: int|float}>}
     */
    private function tally(Form $form): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $tally = ['total' => 0, 'upTo' => 0, 'scoreSum' => 0, 'scored' => 0, 'scores' => [], 'fields' => []];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($form->document) as $uid => $field) {
            $type = $types->of($field);
            if ($type instanceof ChoiceField || $type instanceof Scale) {
                $tally['fields'][$uid] = ['answered' => 0, 'counts' => [], 'sum' => 0];
            }
        }
        $scoring = $this->scores($form->document);
        // In steps by ID, so a large form is read a thousand rows at a time on every database.
        while (true) {
            $rows = (new Query())
                ->select(['s.id', 's.answers', 's.meta'])
                ->from(['s' => Table::SUBMISSIONS])
                ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[s.id]]')
                ->where(['s.formId' => $form->id, 'e.dateDeleted' => null])
                ->andWhere(['>', 's.id', $tally['upTo']])
                ->orderBy(['s.id' => SORT_ASC])
                ->limit(self::BATCH)
                ->all();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $meta = self::decode($row['meta']);
                $score = $scoring && isset($meta['score']) && is_numeric($meta['score']) ? $meta['score'] + 0 : null;
                $this->add($tally, self::decode($row['answers']), $score);
                $tally['upTo'] = (int)$row['id'];
            }
        }

        return $tally;
    }

    /**
     * Adds one submission's answers to the counts.
     *
     * @param array{total: int, upTo: int, scoreSum: int|float, scored: int, scores: array<int|string, int>, fields: array<string, array{answered: int, counts: array<int|string, int>, sum: int|float}>} $tally
     * @param array<mixed> $answers By field UID
     */
    private function add(array &$tally, array $answers, int|float|null $score): void
    {
        $tally['total']++;
        foreach ($tally['fields'] as $uid => &$entry) {
            $value = $answers[$uid] ?? null;
            $values = array_values(array_filter(is_array($value) ? $value : [$value], static fn($item) => is_scalar($item) && $item !== ''));
            if ($values === []) {
                continue;
            }
            $entry['answered']++;
            foreach ($values as $item) {
                $entry['counts'][(string)$item] = ($entry['counts'][(string)$item] ?? 0) + 1;
                $entry['sum'] += is_numeric($item) ? $item + 0 : 0;
            }
        }
        unset($entry);
        if ($score !== null) {
            $tally['scoreSum'] += $score;
            $tally['scored']++;
            $key = (string)self::tidy($score);
            $tally['scores'][$key] = ($tally['scores'][$key] ?? 0) + 1;
        }
    }

    /**
     * @return array<mixed>
     */
    private static function decode(mixed $json): array
    {
        $value = is_string($json) && $json !== '' ? Json::decode($json) : $json;

        return is_array($value) ? $value : [];
    }

    /**
     * One field's counts as rows, in the order of its choices; answers to choices that have since been removed
     * are added together as "Other".
     *
     * @param array<string, mixed> $field
     * @param array{answered: int, counts: array<int|string, int>, sum: int|float} $entry
     * @return array<string, mixed>
     */
    private function field(array $field, ChoiceField|Scale $type, array $entry): array
    {
        $answered = $entry['answered'];
        $counts = $entry['counts'];
        $rows = [];
        if ($type instanceof Scale) {
            // Each number, with the words for the two ends.
            $points = $type->points();
            $stars = ($field['settings']['style'] ?? '') === 'stars';
            foreach ($points as $i => $point) {
                $label = $stars ? Craft::t('quick-forms', '{num, plural, =1{# star} other{# stars}}', ['num' => $point]) : (string)$point;
                $end = trim((string)($field['settings'][$i === 0 ? 'lowLabel' : 'highLabel'] ?? ''));
                if (($i === 0 || $i === count($points) - 1) && $end !== '') {
                    $label .= " ($end)";
                }
                $rows[] = ['value' => (string)$point, 'label' => $label, 'count' => $counts[(string)$point] ?? 0];
                unset($counts[(string)$point]);
            }
        } else {
            foreach ($field['settings']['options'] ?? [] as $option) {
                $value = (string)$option['value'];
                $rows[] = ['value' => $value, 'label' => (string)$option['label'], 'count' => $counts[$value] ?? 0];
                unset($counts[$value]);
            }
        }
        if ($counts !== []) {
            $rows[] = ['value' => null, 'label' => Craft::t('quick-forms', 'Other (choices no longer in the form)'), 'count' => array_sum($counts)];
        }
        foreach ($rows as &$row) {
            $row['percent'] = $answered > 0 ? round($row['count'] * 100 / $answered, 1) : 0.0;
        }
        unset($row);

        return [
            'uid' => $field['uid'],
            'handle' => $field['handle'],
            'label' => trim((string)$field['label']) !== '' ? (string)$field['label'] : (string)$field['handle'],
            'type' => $field['type'],
            'many' => $type instanceof ChoiceField && $type::allowsMany(),
            'answered' => $answered,
            'rows' => $rows,
            'average' => $type instanceof Scale && $answered > 0 ? round($entry['sum'] / $answered, 2) : null,
        ];
    }

    /** A whole number as an integer, and anything else to two decimals. */
    private static function tidy(int|float $number): int|float
    {
        if (is_int($number)) {
            return $number;
        }

        return floor($number) == $number && abs($number) < PHP_INT_MAX ? (int)$number : round($number, 2);
    }
}
