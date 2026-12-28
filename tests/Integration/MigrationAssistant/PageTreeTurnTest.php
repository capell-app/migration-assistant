<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Capell\MigrationAssistant\Support\PageTreeTurn;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Whether the first thing the change did to a page, once its transaction was open, was to wait for its turn. */
function importWaitsItsTurnFirst(Closure $change): bool
{
    $outside = DB::transactionLevel();
    $order = [];
    DB::listen(static function (QueryExecuted $query) use (&$order, $outside): void {
        if ($query->connection->transactionLevel() > $outside && preg_match('/site_domain_claim_locks|["`]pages["`]/', $query->sql, $found) === 1) {
            $order[] = trim($found[0], '"`');
        }
    });
    $change();

    return in_array('pages', $order, true) && $order[0] === 'site_domain_claim_locks';
}

/**
 * @param  array<string, array<string, mixed>>  $pages  attributes by uuid
 * @return array{PackageReadResult, ResolutionMap}
 */
function importPackageOf(Page $like, array $pages): array
{
    $payload = [];
    $id = 9000;

    foreach ($pages as $uuid => $attributes) {
        $id++;
        $payload[sprintf('pages/%s.json', $uuid)] = (string) json_encode([
            'type' => 'page',
            'uuid' => $uuid,
            'id' => $id,
            'attributes' => ['id' => $id, 'uuid' => $uuid, 'parent_id' => null, ...$attributes],
            'owned_relations' => ['page_urls' => []],
            'shared_relations' => ['layout' => ['ref' => 'layout'], 'type' => ['ref' => 'type'], 'site' => ['ref' => 'site']],
            'media_bindings' => [],
        ]);
    }

    return [
        new PackageReadResult(archivePath: '', manifest: [], integrity: [], payload: $payload),
        new ResolutionMap(resolved: [
            'layout' => new MatchResolution(localId: (int) $like->layout_id, strategy: 'key'),
            'type' => new MatchResolution(localId: (int) $like->blueprint_id, strategy: 'key'),
            'site' => new MatchResolution(localId: (int) $like->site_id, strategy: 'slug'),
        ], unresolved: []),
    ];
}

it('waits for its turn before an import locks a page it updates', function (): void {
    Gate::before(static fn (): bool => true);
    test()->actingAs(User::factory()->create());
    $page = Page::factory()->create();
    [$package, $map] = importPackageOf($page, [(string) $page->uuid => ['name' => 'Updated'], (string) Str::uuid() => ['name' => 'Created']]);

    $report = null;
    expect(importWaitsItsTurnFirst(static function () use ($package, $map, $page, &$report): void {
        $report = (new PageImportService)->import($package, $map, pageDecisions: [(string) $page->uuid => ['action' => PageReviewRow::ACTION_UPDATE]]);
    }))->toBeTrue()
        ->and($report?->errors)->toBe([])
        ->and($report?->pagesCreated)->toBe(1);
});

it('stops the whole import when the database has undone it', function (): void {
    $page = Page::factory()->create();
    [$package, $map] = importPackageOf($page, [(string) Str::uuid() => ['name' => 'First'], (string) Str::uuid() => ['name' => 'Second'], (string) Str::uuid() => ['name' => 'Third']]);
    Page::creating(static function (Page $new): void {
        throw_if($new->name === 'Second', new DeadlockException('Deadlock found when trying to get lock; try restarting transaction'));
    });

    expect(static fn (): ImportExecutionReport => (new PageImportService)->import($package, $map))->toThrow(DeadlockException::class)
        ->and(Page::query()->whereIn('name', ['First', 'Second', 'Third'])->count())->toBe(0);
});

it('waits for its turn before a source import looks at the page it brought in earlier', function (): void {
    $site = Site::factory()->create();
    $like = ['site_id' => $site->getKey(), 'layout_id' => Layout::factory()->create()->getKey(), 'blueprint_id' => Blueprint::factory()->page()->create()->getKey()];
    $import = static fn (string $name): mixed => resolve(SourceKeyImporter::class)->import(
        new ImportSession(['source_environment' => 'fixture', 'target_type' => 'site', 'target_id' => $site->getKey()]),
        'page',
        '1',
        ['name' => $name],
        Page::class,
        static function (Page $page, array $row) use ($like): Page {
            $page->forceFill([...$like, ...$row])->save();

            return $page->refresh();
        },
    );
    $import('First');

    expect(importWaitsItsTurnFirst(static fn (): mixed => $import('Second')))->toBeTrue();
});

it('waits for its turn before undoing an import locks its pages', function (): void {
    Gate::before(static fn (): bool => true);
    Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(MigrationAssistantPermission::ImportSessionRollback->value);

    $page = Page::factory()->create();
    $report = CreateImportRollbackReportAction::run(
        ImportSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $actor->getKey(),
            'kind' => ImportSessionKind::PageImport,
            'status' => ImportSessionStatus::Completed,
            'source_filename' => 'pages.zip',
            'executed_at' => now(),
        ]),
        new ImportExecutionReport(1, 0, [$page->getKey()], []),
    );

    expect(importWaitsItsTurnFirst(static fn (): mixed => ExecuteImportRollbackAction::run($report, actor: $actor)))->toBeTrue()
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeFalse();
});

it('names every table a turn writes to, so that a restricted import can plan it', function (): void {
    // Bug caught: an import into the same database was refused, because its plan did not know the table Core takes turns in.
    $written = [];
    DB::listen(static function (QueryExecuted $query) use (&$written): void {
        if (preg_match('/^(?:insert into|update|delete from) ["`](\\w+)["`]/', $query->sql, $found) === 1) {
            $written[] = $found[1];
        }
    });
    PageTreeTurn::take(DB::connection());

    expect(array_unique($written))->toBe([TableName::resolve((string) PageTreeTurn::table([Site::class, Page::class]))])
        ->and(PageTreeTurn::table([Site::class]))->toBeNull();
});
