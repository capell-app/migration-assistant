<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Data;

use Spatie\LaravelData\Data;

final class RollbackExecutionResultData extends Data
{
    /**
     * @param  list<array{type: string, id: int|string, reason: string}>  $skipped
     * @param  int  $manualInstructions  changes the import made that this rollback cannot undo; the report's recovery instructions list them
     * @param  int  $binned  created records that go, or in a dry run would go, to the bin
     * @param  int  $pagesBinned  how many of those are pages
     * @param  int  $pagesKept  pages of the import that stay as they are
     * @param  array<string, int>  $stays  created records that stay because their kind has no bin, by kind
     * @param  list<int|string>  $binnedPageIds  the pages that go, or in a dry run would go, to the bin
     */
    public function __construct(
        public int $matched,
        public int $deleted,
        public array $skipped,
        public bool $dryRun,
        public bool $rejected = false,
        public int $restored = 0,
        public int $manualInstructions = 0,
        public int $binned = 0,
        public int $pagesBinned = 0,
        public int $pagesKept = 0,
        public array $stays = [],
        public array $binnedPageIds = [],
    ) {}

    public function hasFailures(): bool
    {
        return $this->rejected || array_any($this->skipped, static fn (array $entry): bool => $entry['reason'] === 'delete_failed');
    }
}
