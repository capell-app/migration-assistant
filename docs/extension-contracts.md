# Worked extension examples

These developer-facing recipes are kept beside the package contract. Replace the example values with the site-specific records and data objects used by the calling workflow.

<!-- example: contract Capell\MigrationAssistant\Contracts\ImportSessionExecutor -->

```php
<?php
declare(strict_types=1);
final class ExampleImportSessionExecutorImplementation implements \Capell\MigrationAssistant\Contracts\ImportSessionExecutor
{
    public function supports(\Capell\MigrationAssistant\Models\ImportSession $session): bool
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function canRetry(\Capell\MigrationAssistant\Models\ImportSession $session): bool
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function execute(\Capell\MigrationAssistant\Models\ImportSession $session): void
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\ImportSessionExecutor::class, ExampleImportSessionExecutorImplementation::class);
```

An executor that keeps files while an import may still be tried again implements this as well. The clean-up of old imports asks it for their size and has it remove them. Remove only what your importer made for this one import, and throw when the stored path is not such a folder.

<!-- example: contract Capell\MigrationAssistant\Contracts\KeepsImportFiles -->

```php
<?php
declare(strict_types=1);
final class ExampleKeepsImportFilesImplementation implements \Capell\MigrationAssistant\Contracts\ImportSessionExecutor, \Capell\MigrationAssistant\Contracts\KeepsImportFiles
{
    // supports(), canRetry() and execute() as in the example above.
    public function sizeOfFiles(\Capell\MigrationAssistant\Models\ImportSession $session): int
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function removeFiles(\Capell\MigrationAssistant\Models\ImportSession $session): void
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

resolve(\Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry::class)->register(new ExampleKeepsImportFilesImplementation());
```

<!-- example: contract Capell\MigrationAssistant\Contracts\ImportSessionSubNavigationExtender -->

```php
<?php
declare(strict_types=1);
final class ExampleImportSessionSubNavigationExtenderImplementation implements \Capell\MigrationAssistant\Contracts\ImportSessionSubNavigationExtender
{
    /** @return array<int, NavigationItem> */
    public function getItems(): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\ImportSessionSubNavigationExtender::class, ExampleImportSessionSubNavigationExtenderImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\ImportSourceReader -->

```php
<?php
declare(strict_types=1);
final class ExampleImportSourceReaderImplementation implements \Capell\MigrationAssistant\Contracts\ImportSourceReader
{
    public function supports(string $extension): bool
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function read(string $path): \Capell\MigrationAssistant\Data\ExternalImportReadResult
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\ImportSourceReader::class, ExampleImportSourceReaderImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver -->

```php
<?php
declare(strict_types=1);
final class ExampleMigrationAssistantContextResolverImplementation implements \Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver
{
    /**
     * Execute $callback inside any ambient scope the resolver manages.
     * The resolver decides what state to set up before the callback and
     * tears it down after.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function wrap(\Closure $callback, ?int $sourceWorkspaceId = null): mixed
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * @param  array<int, int|string>  $pageIds
     * @return array<int, int|string>
     */
    public function resolvePageIds(array $pageIds, ?int $sourceWorkspaceId = null): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver::class, ExampleMigrationAssistantContextResolverImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\MigrationAssistantRowContributor -->

```php
<?php
declare(strict_types=1);
final class ExampleMigrationAssistantRowContributorImplementation implements \Capell\MigrationAssistant\Contracts\MigrationAssistantRowContributor
{
    /**
     * Extra attributes to include in an exported row. Return [] when no
     * extra columns exist on the model's table.
     *
     * @return array<string, mixed>
     */
    public function extraAttributes(\Illuminate\Database\Eloquent\Model $model): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * Strip attributes from an incoming imported row that core cannot persist.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function normalizeIncomingRow(array $attributes): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * Apply any filtering the contributor requires to restrict the query
     * to rows that should be exportable. Core calls this and does not
     * describe what the contributor should filter by.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function scopeExportable(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\MigrationAssistantRowContributor::class, ExampleMigrationAssistantRowContributorImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\PageCollisionDetector -->

```php
<?php
declare(strict_types=1);
final class ExamplePageCollisionDetectorImplementation implements \Capell\MigrationAssistant\Contracts\PageCollisionDetector
{
    /**
     * @param  list<array{site_id: int|null, language_id: int|null, url: string}>  $urls
     * @return array{0: string, 1: list<string>, 2: string} [collisionState, conflictMessages, suggestedAction]
     */
    public function detect(array $urls, ?int $resolvedSiteId): array
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\PageCollisionDetector::class, ExamplePageCollisionDetectorImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\ImportTargetGuard -->

```php
<?php
declare(strict_types=1);
final class ExampleImportTargetGuardImplementation implements \Capell\MigrationAssistant\Contracts\ImportTargetGuard
{
    /** Refuses with an ImportExecutionAuthorizationException that says what to do when the draft takes no more changes. */
    public function holdOpen(int $targetContextId): void
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /** Leaves out the pages of drafts that were thrown away. */
    public function withoutDiscarded(\Illuminate\Database\Eloquent\Builder $pages): \Illuminate\Database\Eloquent\Builder
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\ImportTargetGuard::class, ExampleImportTargetGuardImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\PageDraftCopier -->

```php
<?php
declare(strict_types=1);
final class ExamplePageDraftCopierImplementation implements \Capell\MigrationAssistant\Contracts\PageDraftCopier
{
    /**
     * The copy of a live page in the draft the import goes to, with its own words and web addresses, made when
     * the draft has none yet. The import writes everything to that copy, so visitors see nothing of it before the
     * draft is published. Return null when no draft is open, or when the page is a draft copy already.
     */
    public function copyFor(\Capell\Core\Models\Page $page): ?\Capell\Core\Models\Page
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\PageDraftCopier::class, ExamplePageDraftCopierImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\PageImportDestination -->

```php
<?php
declare(strict_types=1);
final class ExamplePageImportDestinationImplementation implements \Capell\MigrationAssistant\Contracts\PageImportDestination
{
    /** Whether an import that starts now is kept apart, instead of going straight to Pages. */
    public function keepsImportsApart(): bool
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    /**
     * Where the pages of a finished import are and what to do next, or null when they went to Pages.
     *
     * @param  int  $pages  How many of the pages the import wrote are still there.
     */
    public function describe(\Capell\MigrationAssistant\Models\ImportSession $session, int $pages): ?\Capell\MigrationAssistant\Data\ImportDestinationData
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\PageImportDestination::class, ExamplePageImportDestinationImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\PageImportTargetResolver -->

```php
<?php
declare(strict_types=1);
final class ExamplePageImportTargetResolverImplementation implements \Capell\MigrationAssistant\Contracts\PageImportTargetResolver
{
    public function create(string $name): \Capell\MigrationAssistant\Data\PageImportTargetData
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
    public function resolve(\Capell\MigrationAssistant\Models\ImportSession $session): \Capell\MigrationAssistant\Data\PageImportTargetData
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\PageImportTargetResolver::class, ExamplePageImportTargetResolverImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\PathAwareImportSourceReader -->

```php
<?php
declare(strict_types=1);
final class ExamplePathAwareImportSourceReaderImplementation implements \Capell\MigrationAssistant\Contracts\PathAwareImportSourceReader
{
    public function supportsPath(string $path): bool
    {
        throw new LogicException('Implement this package contract for the calling site.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\PathAwareImportSourceReader::class, ExamplePathAwareImportSourceReaderImplementation::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\SafeDatabaseFailureContext -->

```php
<?php
declare(strict_types=1);
final class ExampleSafeDatabaseFailureContext extends \RuntimeException implements \Capell\MigrationAssistant\Contracts\SafeDatabaseFailureContext
{
    public function __construct(private readonly string $entity, private readonly string $sourceId)
    {
        parent::__construct('A source row could not be imported.');
    }

    public function safeFailureContext(): array
    {
        return ['entity' => $this->entity, 'source_id' => $this->sourceId];
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\SafeDatabaseFailureContext::class, ExampleSafeDatabaseFailureContext::class);
```

<!-- example: contract Capell\MigrationAssistant\Contracts\SafeFailureMessage -->

```php
<?php
declare(strict_types=1);
final class ExampleSafeFailureMessage extends \LogicException implements \Capell\MigrationAssistant\Contracts\SafeFailureMessage
{
    public function __construct()
    {
        // Fixed text only: never interpolate a source value into the message.
        parent::__construct('A destination record already exists.');
    }
}

app()->bind(\Capell\MigrationAssistant\Contracts\SafeFailureMessage::class, ExampleSafeFailureMessage::class);
```

Capell runs the install action when the package is installed. It creates the Migration Assistant permission matrix once, instead of on every boot. Sites installed before this change get the same permissions from the `migration-assistant.install-permissions` step of `capell:upgrade`.

<!-- example: action install -->

```php
<?php
declare(strict_types=1);

namespace App\CapellExamples\MigrationAssistant;

function runInstall(\Capell\Core\Data\PackageData $package, array $arguments = [], ?\Capell\Core\Contracts\ProgressReporter $reporter = null): void
{
    \Capell\MigrationAssistant\Actions\InstallMigrationAssistantPackageAction::run($package, $arguments, $reporter);
}
```
