<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Illuminate\Database\Connection;

/**
 * Pages of every site share one tree, and Core gives everybody who changes it a turn that lasts until they commit.
 * Take it before locking any page: asked for later, it could wait for somebody who waits for a page locked here.
 */
final class PageTreeTurn
{
    /** Base names; the callers resolve them, as they do for the import's own tables. */
    private const array STORAGE_TABLES = ['site_domain_claim_locks'];

    public static function take(Connection $connection): void
    {
        // An older Core has no turns to wait for.
        if (class_exists(PageTreeLock::class)) {
            PageTreeLock::run($connection, static fn (): bool => true);
        }
    }

    /** @param  list<string>  $targetClasses */
    public static function takeFor(Connection $connection, array $targetClasses): void
    {
        if (self::table($targetClasses) !== null) {
            self::take($connection);
        }
    }

    /**
     * The table a turn writes to, or null when none of these classes needs one. A restricted import has to plan it.
     *
     * @param  list<string>  $targetClasses
     */
    public static function table(array $targetClasses): ?string
    {
        return class_exists(PageTreeLock::class) && array_any($targetClasses, static fn (string $class): bool => is_a($class, Page::class, true))
            ? self::STORAGE_TABLES[0]
            : null;
    }
}
