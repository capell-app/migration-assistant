<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Contracts;

use Capell\MigrationAssistant\Data\ImportDestinationData;
use Capell\MigrationAssistant\Models\ImportSession;

/**
 * Bound by a package that can keep an import apart from the site until somebody publishes it. It tells the person
 * who imports where their pages are. Without one, an import writes to the pages themselves.
 */
interface PageImportDestination
{
    /** Whether an import that starts now is kept apart, instead of going straight to Pages. */
    public function keepsImportsApart(): bool;

    /**
     * Where the pages of a finished import are and what to do next, or null when they went to Pages.
     *
     * @param  int  $pages  How many of the pages the import wrote are still there.
     */
    public function describe(ImportSession $session, int $pages): ?ImportDestinationData;
}
