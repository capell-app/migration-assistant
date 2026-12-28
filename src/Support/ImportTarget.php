<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Contracts\ImportTargetGuard;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\NullMigrationAssistantContextResolver;
use Capell\MigrationAssistant\Exceptions\ImportExecutionAuthorizationException;
use Capell\MigrationAssistant\Models\ImportSession;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one way for an import to write to the draft it goes to. Each write asks again whether the draft still takes
 * changes, because an import can run, or be retried, long after somebody approved what the draft held.
 */
final class ImportTarget
{
    /** The draft this import goes to, or null when it writes to the pages themselves. */
    public static function draftOf(ImportSession $session): ?int
    {
        // An import that writes to one site keeps the number of that site in the same column.
        return $session->target_type === 'site' ? null : $session->targetContextId();
    }

    /** @throws ImportExecutionAuthorizationException */
    public static function mustBeOpen(ImportSession $session): void
    {
        $draft = self::draftOf($session);

        if ($draft !== null) {
            // Without the package that keeps drafts, everything would be written to the live pages.
            if (resolve(MigrationAssistantContextResolver::class) instanceof NullMigrationAssistantContextResolver) {
                throw new ImportExecutionAuthorizationException((string) __('migration-assistant::imports.execution_draft_unavailable'));
            }

            self::holdOpen($draft);

            return;
        }

        if ($session->target_type === 'live' && DescribeImportDestinationAction::keepsImportsApart()) {
            throw new ImportExecutionAuthorizationException((string) __('migration-assistant::imports.execution_live_needs_approval'));
        }
    }

    /** @throws ImportExecutionAuthorizationException */
    public static function holdOpen(?int $draft): void
    {
        if ($draft !== null && app()->bound(ImportTargetGuard::class)) {
            resolve(ImportTargetGuard::class)->holdOpen($draft);
        }
    }

    /**
     * Writes to the draft, and keeps somebody who sends it for approval waiting until the write is stored.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     *
     * @throws ImportExecutionAuthorizationException
     */
    public static function write(ImportSession $session, Closure $write): mixed
    {
        return DB::transaction(static function () use ($session, $write): mixed {
            // Asked for before the draft is locked, in the order in which publishing asks.
            PageTreeTurn::take(DB::connection());
            self::mustBeOpen($session);

            return self::within($session, $write);
        });
    }

    /**
     * Reads as the draft shows it: its own pages and words, and the live ones it does not change.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    public static function within(ImportSession $session, Closure $read): mixed
    {
        return resolve(MigrationAssistantContextResolver::class)->wrap($read, self::draftOf($session));
    }

    /**
     * @param  Builder<Page>  $pages
     * @return Builder<Page>
     */
    public static function withoutDiscarded(Builder $pages): Builder
    {
        return app()->bound(ImportTargetGuard::class) ? resolve(ImportTargetGuard::class)->withoutDiscarded($pages) : $pages;
    }
}
