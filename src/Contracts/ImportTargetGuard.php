<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Contracts;

use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Exceptions\ImportExecutionAuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bound by a package that keeps imports in a draft which somebody approves. An approval covers what the draft held at
 * that moment, so an import that runs later, such as a retry, may not add to it.
 */
interface ImportTargetGuard
{
    /**
     * Refuses unless the draft still takes changes. The question is about the state of the draft and not about the right
     * of a person, so an administrator gets the same answer. Inside a transaction the draft stays as it is until that ends.
     *
     * @throws ImportExecutionAuthorizationException with a sentence that says what to do
     */
    public function holdOpen(int $targetContextId): void;

    /**
     * Leaves out the pages of a draft that was thrown away. Nobody can open those, so they are not "here already".
     *
     * @param  Builder<Page>  $pages
     * @return Builder<Page>
     */
    public function withoutDiscarded(Builder $pages): Builder;
}
