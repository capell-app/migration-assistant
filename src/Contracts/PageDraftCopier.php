<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Contracts;

use Capell\Core\Models\Page;

/**
 * Bound by a package that keeps an import in a draft. Without one, an import writes to the pages themselves.
 */
interface PageDraftCopier
{
    /**
     * The copy of a live page in the draft the import goes to, with its own words and web addresses, made when
     * the draft has none yet. The import writes everything to that copy, so visitors see nothing of it before the
     * draft is published. Return null when no draft is open, or when the page is a draft copy already.
     */
    public function copyFor(Page $page): ?Page;
}
