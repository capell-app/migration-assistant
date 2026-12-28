<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Data;

use Capell\Core\Enums\ContentStructure;

/** Everything a page brings along from a file, after it was checked against the site it goes to. */
final readonly class ImportedPageContents
{
    /**
     * @param  list<ImportedWords>  $words
     * @param  list<array<array-key, mixed>>  $addresses  The page's own addresses, with this install's language ids.
     * @param  list<array<array-key, mixed>>  $extraAddresses  Its aliases and redirects, for once every page has its own address.
     * @param  list<int>  $tagIds
     */
    public function __construct(
        public ContentStructure $structure,
        public array $words,
        public array $addresses,
        public array $extraAddresses,
        public array $tagIds,
        public bool $complete,
    ) {}
}
