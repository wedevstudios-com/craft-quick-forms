<?php

namespace wedevstudios\quickforms\models;

use craft\helpers\DateTimeHelper;
use DateTime;

/**
 * A saved form: its row in `quickforms_forms`, with the document it holds. Change it through the Forms service.
 */
final class Form
{
    /**
     * @param array<string, mixed> $document
     */
    public function __construct(
        public readonly int $id,
        public readonly string $uid,
        public readonly string $handle,
        public readonly string $name,
        public readonly ?string $groupName,
        public readonly string $status,
        public readonly array $document,
        public readonly int $version,
        public readonly DateTime $dateCreated,
        public readonly DateTime $dateUpdated,
        public readonly ?DateTime $dateDeleted,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $document The row's document, decoded and normalised
     */
    public static function fromRow(array $row, array $document): self
    {
        return new self(
            (int)$row['id'],
            (string)$row['uid'],
            (string)$row['handle'],
            (string)$row['name'],
            $row['groupName'] !== null && $row['groupName'] !== '' ? (string)$row['groupName'] : null,
            (string)$row['status'],
            $document,
            (int)$row['version'],
            DateTimeHelper::toDateTime($row['dateCreated']) ?: new DateTime(),
            DateTimeHelper::toDateTime($row['dateUpdated']) ?: new DateTime(),
            $row['dateDeleted'] !== null ? (DateTimeHelper::toDateTime($row['dateDeleted']) ?: null) : null,
        );
    }

    public function isTrashed(): bool
    {
        return $this->dateDeleted !== null;
    }

    public function isEnabled(): bool
    {
        return $this->status === 'enabled';
    }

    /** How many fields people answer. */
    public function fieldCount(): int
    {
        $count = 0;
        foreach ($this->document['pages'] as $page) {
            foreach ($page['rows'] as $row) {
                $count += count($row['fields']);
            }
        }

        return $count;
    }
}
