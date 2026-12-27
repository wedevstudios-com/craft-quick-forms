<?php

namespace wedevstudios\quickforms\importers;

use Closure;

/**
 * A form an importer read from another plugin, as a Quick Forms document, with its submissions.
 */
final class ImportedForm
{
    /**
     * @param string $key The other plugin's ID for the form, which a second import recognises
     * @param array<string, mixed> $document A Quick Forms document, notifications included
     * @param list<string> $notes What needs a look after the import, such as Twig turned into plain text
     * @param Closure(): iterable<array{key: string, date: string, siteId: ?int, status: ?string, ip: ?string, userId: ?int, values: array<string, mixed>, files: array<string, list<int>>}> $submissions
     *   The submissions to import, oldest first: answers by the new fields' handles, as a post would send them, and
     *   the asset IDs of files by the new fields' handles
     * @param array{spam: int, incomplete: int, trashed: int} $left Submissions not imported, by why
     * @param array<string, array{name: string, color: string}> $statuses The other plugin's statuses by handle, to add
     *   those Quick Forms doesn't have
     */
    public function __construct(
        public readonly string $key,
        public array $document,
        public readonly bool $enabled,
        public array $notes,
        public readonly Closure $submissions,
        public readonly array $left = ['spam' => 0, 'incomplete' => 0, 'trashed' => 0],
        public readonly array $statuses = [],
    ) {
    }
}
