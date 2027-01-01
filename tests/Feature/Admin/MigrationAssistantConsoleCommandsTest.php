<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Contracts\PageCollisionDetector;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('shows import session status from the console', function (): void {
    $session = ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed,
        'source_filename' => 'pages.zip',
        'executed_at' => now(),
    ]);

    $exitCode = Artisan::call('migration-assistant:status', [
        'session' => $session->uuid,
        '--json' => true,
    ]);

    $rows = migrationAssistantConsoleJsonRows();
    $row = $rows[0] ?? [];

    expect($exitCode)->toBe(0)
        ->and($rows)->toHaveCount(1)
        ->and($row['id'] ?? null)->toBe($session->getKey())
        ->and($row['uuid'] ?? null)->toBe($session->uuid)
        ->and($row['kind'] ?? null)->toBe('page-import')
        ->and($row['status'] ?? null)->toBe('completed')
        ->and($row['source'] ?? null)->toBe('pages.zip');
});

it('returns a failure code when a requested import session cannot be found', function (): void {
    $exitCode = Artisan::call('migration-assistant:status', [
        'session' => 'missing-session',
        '--json' => true,
    ]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('missing-session');
});

it('shows rollback report data from the console', function (): void {
    $page = Page::factory()->create();
    $session = ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed,
        'source_filename' => 'pages.zip',
        'source_package_checksum' => 'sha256-example',
        'executed_at' => now(),
    ]);

    $rollbackReport = CreateImportRollbackReportAction::run(
        $session,
        new ImportExecutionReport(
            pagesCreated: 1,
            pagesSkipped: 0,
            createdPageIds: [migrationAssistantConsoleModelIntKey($page)],
            errors: [],
        ),
    );
    $rollbackReport->forceFill([
        'created_models' => [
            ['class' => Page::class, 'id' => $page->getKey()],
            ['class' => Page::class],
        ],
    ])->saveQuietly();

    $exitCode = Artisan::call('migration-assistant:rollback-report', [
        'session' => migrationAssistantConsoleModelStringKey($session),
        '--json' => true,
    ]);

    $report = migrationAssistantConsoleJsonObject();

    expect($exitCode)->toBe(0)
        ->and($report['session_id'] ?? null)->toBe($session->getKey())
        ->and($report['source_filename'] ?? null)->toBe('pages.zip')
        ->and($report['created_models'] ?? null)->toBe([
            ['class' => Page::class, 'id' => $page->getKey()],
        ])
        ->and($report['manual_instructions'] ?? null)->toContain('roll back');
});

it('executes rollback reports from the console', function (): void {
    $actor = migrationAssistantConsoleRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $actor->getKey(),
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed,
        'source_filename' => 'pages.zip',
        'executed_at' => now()->addMinute(),
    ]);

    CreateImportRollbackReportAction::run(
        $session,
        new ImportExecutionReport(
            pagesCreated: 1,
            pagesSkipped: 0,
            createdPageIds: [migrationAssistantConsoleModelIntKey($page)],
            errors: [],
        ),
    );

    $exitCode = Artisan::call('migration-assistant:rollback-execute', [
        'session' => $session->uuid,
        '--actor' => $actor->getKey(),
        '--json' => true,
        '--force' => true,
    ]);

    $result = migrationAssistantConsoleJsonObject();

    expect($exitCode)->toBe(0)
        ->and($result['matched'] ?? null)->toBe(1)
        ->and($result['deleted'] ?? null)->toBe(1)
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeFalse();
});

it('returns a failure code when a rollback report has been tampered with', function (): void {
    $actor = migrationAssistantConsoleRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $actor->getKey(),
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed,
        'source_filename' => 'pages.zip',
        'executed_at' => now(),
    ]);
    $report = CreateImportRollbackReportAction::run(
        $session,
        new ImportExecutionReport(1, 0, [migrationAssistantConsoleModelIntKey($page)], []),
    );
    $provenance = $report->provenance ?? [];
    $provenance['entries'][0]['id'] = 999999;
    $report->forceFill(['provenance' => $provenance])->saveQuietly();

    $exitCode = Artisan::call('migration-assistant:rollback-execute', [
        'session' => $session->uuid,
        '--actor' => $actor->getKey(),
        '--json' => true,
        '--force' => true,
    ]);

    expect($exitCode)->toBe(1)
        ->and(migrationAssistantConsoleJsonObject()['rejected'] ?? null)->toBeTrue()
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('exports page packages from the console', function (): void {
    $relativeExportDirectory = 'framework/testing/console-export-' . Str::random(8);
    config()->set('migration-assistant.paths.exports', $relativeExportDirectory);

    $site = Site::factory()->hasSiteDomains()->create();
    $page = Page::factory()->recycle($site)->create();

    $exitCode = Artisan::call('migration-assistant:export', [
        '--page' => [migrationAssistantConsoleModelStringKey($page)],
        '--without-media' => true,
        '--json' => true,
    ]);

    $result = migrationAssistantConsoleJsonObject();

    expect($exitCode)->toBe(0)
        ->and($result['type'] ?? null)->toBe('page-export')
        ->and($result['count'] ?? null)->toBe(1)
        ->and(File::exists(migrationAssistantConsoleString($result['path'] ?? null)))->toBeTrue();

    File::deleteDirectory(storage_path('app/' . $relativeExportDirectory));
});

it('creates validated import sessions from the console', function (): void {
    $relativeExportDirectory = 'framework/testing/console-import-export-' . Str::random(8);
    $relativeImportDirectory = 'framework/testing/console-import-' . Str::random(8);
    config()->set('migration-assistant.paths.exports', $relativeExportDirectory);
    config()->set('migration-assistant.paths.imports', $relativeImportDirectory);

    $site = Site::factory()->hasSiteDomains()->create();
    $page = Page::factory()->recycle($site)->create();
    $archivePath = resolve(PageExportService::class)->exportPages([migrationAssistantConsoleModelIntKey($page)], new ExportOptions(
        includeMedia: false,
    ));

    expect(auth()->guest())->toBeTrue();

    $exitCode = Artisan::call('migration-assistant:import', [
        'archive' => $archivePath,
        '--workspace-name' => 'Console Import',
        '--json' => true,
    ]);

    $result = migrationAssistantConsoleJsonObject();

    expect($exitCode)->toBe(0)
        ->and($result['kind'] ?? null)->toBe('page-import')
        ->and($result['status'] ?? null)->toBe('validated')
        ->and(ImportSession::query()->where('uuid', migrationAssistantConsoleString($result['uuid'] ?? null))->exists())->toBeTrue();

    File::deleteDirectory(storage_path('app/' . $relativeExportDirectory));
    File::deleteDirectory(storage_path('app/' . $relativeImportDirectory));
});

/**
 * @return list<array<string, mixed>>
 */
function migrationAssistantConsoleJsonRows(): array
{
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        return [];
    }

    $rows = [];

    foreach ($decoded as $row) {
        if (is_array($row)) {
            $rows[] = migrationAssistantConsoleStringKeyedArray($row);
        }
    }

    return $rows;
}

/**
 * @return array<string, mixed>
 */
function migrationAssistantConsoleJsonObject(): array
{
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    return is_array($decoded) ? migrationAssistantConsoleStringKeyedArray($decoded) : [];
}

/**
 * @param  array<array-key, mixed>  $array
 * @return array<string, mixed>
 */
function migrationAssistantConsoleStringKeyedArray(array $array): array
{
    $normalized = [];

    foreach ($array as $key => $value) {
        if (is_string($key)) {
            $normalized[$key] = $value;
        }
    }

    return $normalized;
}

function migrationAssistantConsoleModelIntKey(Model $model): int
{
    $key = $model->getKey();

    if (is_int($key)) {
        return $key;
    }

    return is_string($key) && ctype_digit($key) ? (int) $key : 0;
}

function migrationAssistantConsoleModelStringKey(Model $model): string
{
    return migrationAssistantConsoleString($model->getKey());
}

function migrationAssistantConsoleString(mixed $value): string
{
    return is_string($value) || is_int($value) || is_float($value)
        ? (string) $value
        : '';
}

function migrationAssistantConsoleRollbackActor(): User
{
    Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(MigrationAssistantPermission::ImportSessionRollback->value);

    return $actor;
}

it('lists recent sessions and explains when there are none', function (): void {
    expect(Artisan::call('migration-assistant:status'))->toBe(0);
    expect(Artisan::output())->toContain((string) __('migration-assistant::commands.status.empty'));

    $session = ImportSession::query()->create(['kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Queued, 'source_filename' => 'queued.zip']);
    expect(Artisan::call('migration-assistant:status'))->toBe(0);
    expect(Artisan::output())->toContain($session->uuid)->toContain('queued.zip');
    expect(Artisan::call('migration-assistant:status', ['--json' => true]))->toBe(0);
    expect(migrationAssistantConsoleJsonRows())->toHaveCount(1);
});

it('requires a report and actor for console rollback and supports a dry run', function (): void {
    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => 'missing']))->toBe(1);
    $actor = migrationAssistantConsoleRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed]);
    CreateImportRollbackReportAction::run($session, new ImportExecutionReport(1, 0, [migrationAssistantConsoleModelIntKey($page)], []));
    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid]))->toBe(1);
    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--dry-run' => true]))->toBe(0);
    expect(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('says how many pages go to the bin and stay, names those, and asks before a real rollback', function (bool $yes): void {
    $actor = migrationAssistantConsoleRollbackActor();
    $page = Page::factory()->create();
    $edited = Page::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'executed_at' => now()]);
    CreateImportRollbackReportAction::run($session, new ImportExecutionReport(2, 0, [migrationAssistantConsoleModelIntKey($page), migrationAssistantConsoleModelIntKey($edited)], []));
    $this->travel(1)->hours();
    $edited->forceFill(['name' => 'By an editor'])->save();

    $command = $this->artisan('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey()]);
    throw_unless($command instanceof PendingCommand, LogicException::class);
    $command->expectsOutputToContain('Pages of this import that go to the bin: 1. Pages that stay: 1.')
        ->expectsOutputToContain('Page ' . migrationAssistantConsoleModelIntKey($edited) . ' stays: somebody changed it.')
        ->expectsConfirmation((string) __('migration-assistant::commands.rollback_execute.confirm'), $yes ? 'yes' : 'no')
        ->assertExitCode($yes ? 0 : 1)
        ->run();

    expect(Page::query()->whereKey($page->getKey())->exists())->toBe(! $yes)
        ->and(Page::query()->whereKey($edited->getKey())->exists())->toBeTrue();
})->with([true, false]);

it('changes nothing when nobody can be asked and --force is missing', function (array $options): void {
    $actor = migrationAssistantConsoleRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed]);
    CreateImportRollbackReportAction::run($session, new ImportExecutionReport(1, 0, [migrationAssistantConsoleModelIntKey($page)], []));

    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), ...$options]))->toBe(1)
        ->and(Artisan::output())->toContain('--force')
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();

    // The person has read it already, or the script takes it on itself.
    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--force' => true, ...$options]))->toBe(0)
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeFalse();
})->with([
    'a script that reads data' => [['--json' => true]],
    'no terminal' => [['--no-interaction' => true]],
]);

it('runs stale session recovery with explicit limits', function (): void {
    Queue::fake();
    $session = static function (int $minutesOld): ImportSession {
        $session = ImportSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'kind' => ImportSessionKind::PageImport,
            'status' => ImportSessionStatus::Running,
            'source_filename' => 'pages.zip',
        ]);
        ImportSession::query()->whereKey($session->getKey())->update(['updated_at' => now()->subMinutes($minutesOld)]);

        return $session;
    };
    $oldest = $session(90);
    $older = $session(80);
    $beyondTheLimit = $session(70);
    $recent = $session(45);

    expect(Artisan::call('migration-assistant:reclaim-stale', ['--minutes' => '60', '--limit' => '2']))->toBe(0)
        ->and($oldest->refresh()->status)->toBe(ImportSessionStatus::Queued)
        ->and($older->refresh()->status)->toBe(ImportSessionStatus::Queued)
        ->and($beyondTheLimit->refresh()->status)->toBe(ImportSessionStatus::Running);

    expect(Artisan::call('migration-assistant:reclaim-stale', ['--minutes' => '60', '--limit' => '2']))->toBe(0)
        ->and($beyondTheLimit->refresh()->status)->toBe(ImportSessionStatus::Queued)
        ->and($recent->refresh()->status)->toBe(ImportSessionStatus::Running);
});

it('refuses to execute a console import without an actor who may import pages', function (): void {
    $relativeExportDirectory = 'framework/testing/console-import-actor-export-' . Str::random(8);
    config()->set('migration-assistant.paths.exports', $relativeExportDirectory);
    $site = Site::factory()->hasSiteDomains()->create();
    $page = Page::factory()->recycle($site)->create();
    $archivePath = resolve(PageExportService::class)->exportPages([migrationAssistantConsoleModelIntKey($page)], new ExportOptions(includeMedia: false));
    $sessions = ImportSession::query()->count();
    $unprivileged = User::factory()->create();

    expect(Artisan::call('migration-assistant:import', ['archive' => $archivePath, '--sync' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('--actor')
        ->and(Artisan::call('migration-assistant:import', ['archive' => $archivePath, '--execute' => true, '--actor' => '999999']))->toBe(1)
        ->and(Artisan::call('migration-assistant:import', ['archive' => $archivePath, '--execute' => true, '--actor' => migrationAssistantConsoleModelStringKey($unprivileged)]))->toBe(1)
        ->and(ImportSession::query()->count())->toBe($sessions)
        ->and(auth()->guest())->toBeTrue();

    File::deleteDirectory(storage_path('app/' . $relativeExportDirectory));
});

it('records the console actor on the import session it creates', function (): void {
    $relativeExportDirectory = 'framework/testing/console-import-actor-export-' . Str::random(8);
    $relativeImportDirectory = 'framework/testing/console-import-actor-' . Str::random(8);
    config()->set('migration-assistant.paths.exports', $relativeExportDirectory);
    config()->set('migration-assistant.paths.imports', $relativeImportDirectory);

    $site = Site::factory()->hasSiteDomains()->create();
    $page = Page::factory()->recycle($site)->create();
    $archivePath = resolve(PageExportService::class)->exportPages([migrationAssistantConsoleModelIntKey($page)], new ExportOptions(includeMedia: false));
    Permission::findOrCreate(MigrationAssistantPermission::PageImport->value);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(MigrationAssistantPermission::PageImport->value);

    expect(Artisan::call('migration-assistant:import', ['archive' => $archivePath, '--actor' => migrationAssistantConsoleModelStringKey($actor), '--json' => true]))->toBe(0);
    $result = migrationAssistantConsoleJsonObject();
    $session = ImportSession::query()->where('uuid', migrationAssistantConsoleString($result['uuid'] ?? null))->sole();

    expect($session->user_id)->toBe($actor->getKey())
        ->and(auth()->guest())->toBeTrue();

    File::deleteDirectory(storage_path('app/' . $relativeExportDirectory));
    File::deleteDirectory(storage_path('app/' . $relativeImportDirectory));
});

it('refuses invalid import and export inputs before creating sessions', function (): void {
    expect(Artisan::call('migration-assistant:import', ['archive' => '/missing/archive.zip']))->toBe(1);
    $path = tempnam(sys_get_temp_dir(), 'capell-import-');
    if (! is_string($path)) {
        throw new LogicException('Could not create test archive.');
    }

    try {
        expect(Artisan::call('migration-assistant:import', ['archive' => $path, '--kind' => 'unknown']))->toBe(1);
        expect(ImportSession::query()->count())->toBe(0);
        expect(Artisan::call('migration-assistant:export'))->toBe(1);
        expect(Artisan::call('migration-assistant:export', ['--page' => ['1'], '--site' => ['1']]))->toBe(1);
        expect(Artisan::call('migration-assistant:rollback-report', ['session' => 'missing']))->toBe(1);
    } finally {
        unlink($path);
    }
});

it('refuses a console package larger than the upload limit before creating a session', function (): void {
    config()->set('migration-assistant.limits.max_package_upload_kilobytes', 1);
    $path = tempnam(sys_get_temp_dir(), 'capell-import-');
    if (! is_string($path)) {
        throw new LogicException('Could not create test archive.');
    }

    try {
        file_put_contents($path, str_repeat('x', 2048));

        expect(Artisan::call('migration-assistant:import', ['archive' => $path]))->toBe(1)
            ->and(ImportSession::query()->count())->toBe(0);
    } finally {
        unlink($path);
    }
});

it('shows rollback instructions and imported model identifiers in the human-readable report', function (): void {
    $page = Page::factory()->create();
    $session = ImportSession::query()->create(['kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed]);
    $report = CreateImportRollbackReportAction::run($session, new ImportExecutionReport(1, 0, [migrationAssistantConsoleModelIntKey($page)], []));
    expect(Artisan::call('migration-assistant:rollback-report', ['session' => $session->uuid]))->toBe(0);
    expect(Artisan::output())->toContain($report->manual_instructions)->toContain(Page::class)->toContain(migrationAssistantConsoleModelStringKey($page));
});

it('lists the recorded changes of a database import report that has no created models', function (): void {
    $session = ImportSession::query()->create(['kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed]);
    $report = CreateImportRollbackReportAction::run($session, new ImportExecutionReport(0, 0, [], []));
    $report->forceFill(['created_models' => [], 'provenance' => ['version' => 2, 'entries' => [
        ['type' => 'page', 'id' => 11, 'site_id' => 1, 'operation' => 'created'],
        ['type' => 'setting', 'id' => 4, 'site_id' => null, 'operation' => 'updated'],
        ['type' => 'broken'],
    ]]])->saveQuietly();

    expect(Artisan::call('migration-assistant:rollback-report', ['session' => $session->uuid, '--json' => true]))->toBe(0)
        ->and(migrationAssistantConsoleJsonObject()['changes'] ?? null)->toBe([
            ['type' => 'page', 'id' => 11, 'site_id' => 1, 'operation' => 'created'],
            ['type' => 'setting', 'id' => 4, 'site_id' => null, 'operation' => 'updated'],
        ]);
    expect(Artisan::call('migration-assistant:rollback-report', ['session' => $session->uuid]))->toBe(0);
    expect(Artisan::output())->toContain('page')->toContain('11')->toContain('setting')->toContain('updated')
        ->toContain((string) __('migration-assistant::commands.rollback_report.global'))
        ->not->toContain((string) __('migration-assistant::commands.rollback_report.columns.model'));
});

it('explains a rejected rollback without changing its target', function (): void {
    $actor = migrationAssistantConsoleRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed]);
    $report = CreateImportRollbackReportAction::run($session, new ImportExecutionReport(1, 0, [migrationAssistantConsoleModelIntKey($page)], []));
    $report->forceFill(['provenance_signature' => str_repeat('0', 64)])->saveQuietly();
    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--force' => true]))->toBe(1);
    expect(Artisan::output())->toContain((string) __('migration-assistant::commands.rollback_execute.rejected'))
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('overwrites an existing page from the console only with --update-existing', function (): void {
    // Bug caught: the console took the suggested "update" for a page nobody had reviewed.
    $relativeExportDirectory = 'framework/testing/console-import-update-export-' . Str::random(8);
    $relativeImportDirectory = 'framework/testing/console-import-update-' . Str::random(8);
    config()->set('migration-assistant.paths.exports', $relativeExportDirectory);
    config()->set('migration-assistant.paths.imports', $relativeImportDirectory);

    $site = Site::factory()->hasSiteDomains()->create();
    $language = Language::factory()->create();
    $page = Page::factory()->recycle($site)->create(['name' => 'Exported name']);
    PageUrl::factory()->create([
        'site_id' => $site->getKey(),
        'language_id' => $language->getKey(),
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'url' => '/console-re-imported',
        'type' => null,
    ]);
    $archivePath = resolve(PageExportService::class)->exportPages([migrationAssistantConsoleModelIntKey($page)], new ExportOptions(includeMedia: false));
    $page->update(['name' => 'Edited since export']);
    $actor = migrationAssistantConsoleRollbackActor();
    Permission::findOrCreate(MigrationAssistantPermission::PageImport->value);
    $actor->givePermissionTo(MigrationAssistantPermission::PageImport->value);
    $arguments = ['archive' => $archivePath, '--sync' => true, '--actor' => migrationAssistantConsoleModelStringKey($actor)];

    expect(Artisan::call('migration-assistant:import', $arguments))->toBe(0)
        ->and(Artisan::output())->toContain('--update-existing')
        ->and($page->fresh()?->name)->toBe('Edited since export');

    expect(Artisan::call('migration-assistant:import', [...$arguments, '--update-existing' => true]))->toBe(0)
        ->and($page->fresh()?->name)->toBe('Exported name');

    File::deleteDirectory(storage_path('app/' . $relativeExportDirectory));
    File::deleteDirectory(storage_path('app/' . $relativeImportDirectory));
});

it('imports the same archive again after an undo, and brings the undone page back whole', function (): void {
    $relativeExportDirectory = 'framework/testing/console-import-undo-export-' . Str::random(8);
    $relativeImportDirectory = 'framework/testing/console-import-undo-' . Str::random(8);
    config()->set('migration-assistant.paths.exports', $relativeExportDirectory);
    config()->set('migration-assistant.paths.imports', $relativeImportDirectory);

    $site = Site::factory()->hasSiteDomains()->create();
    $exported = Page::factory()->recycle($site)->create(['name' => 'Undone and imported again']);
    Translation::factory()->translatable($exported)->create(['language_id' => $site->language_id, 'title' => 'Words that come back']);
    $exported->pageUrls()->withTrashed()->forceDelete();
    PageUrl::factory()->create([
        'site_id' => $site->getKey(),
        'language_id' => $site->language_id,
        'pageable_type' => $exported->getMorphClass(),
        'pageable_id' => $exported->getKey(),
        'url' => '/undone-and-imported-again',
        'type' => null,
    ]);
    $archivePath = resolve(PageExportService::class)->exportPages([migrationAssistantConsoleModelIntKey($exported)], new ExportOptions(includeMedia: false));
    $exported->pageUrls()->withTrashed()->forceDelete();
    $exported->translations()->withTrashed()->forceDelete();
    $exported->forceDelete();
    $actor = migrationAssistantConsoleRollbackActor();
    Permission::findOrCreate(MigrationAssistantPermission::PageImport->value);
    $actor->givePermissionTo(MigrationAssistantPermission::PageImport->value);
    $import = ['archive' => $archivePath, '--sync' => true, '--actor' => migrationAssistantConsoleModelStringKey($actor)];
    $words = static fn (Page $page): array => [$page->pageUrls()->pluck('url')->sort()->values()->all(), $page->translations()->pluck('title')->sort()->values()->all()];
    $undo = static function () use ($actor): void {
        $session = ImportSession::query()->latest('id')->firstOrFail();
        expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--force' => true]))->toBe(0, Artisan::output());
    };

    expect(Artisan::call('migration-assistant:import', $import))->toBe(0, Artisan::output());
    $first = Page::query()->where('name', 'Undone and imported again')->sole();
    $before = $words($first);
    expect($before[0])->toContain('/undone-and-imported-again')->and($before[1])->toContain('Words that come back');

    $undo();
    expect(Page::query()->where('name', 'Undone and imported again')->exists())->toBeFalse()
        ->and(Page::query()->onlyTrashed()->whereKey($first->getKey())->exists())->toBeTrue();

    expect(Artisan::call('migration-assistant:import', $import))->toBe(0, Artisan::output());
    $second = Page::query()->where('name', 'Undone and imported again')->sole();
    expect($second->getKey())->not->toBe($first->getKey())->and($words($second))->toBe($before);

    $undo();
    expect(Page::query()->onlyTrashed()->whereKey($first->getKey())->sole()->restore())->toBeTrue()
        ->and($words($first->refresh()))->toBe($before);

    File::deleteDirectory(storage_path('app/' . $relativeExportDirectory));
    File::deleteDirectory(storage_path('app/' . $relativeImportDirectory));
});

it('names the pages it skips because an open draft has their address', function (bool $update): void {
    // Bug caught: the import said it was completed and never mentioned the page.
    app()->instance(PageCollisionDetector::class, new class implements PageCollisionDetector
    {
        public function detect(array $urls, ?int $resolvedSiteId): array
        {
            return [PageReviewRow::COLLISION_URL_WORKSPACE, ['Claimed by a draft.'], PageReviewRow::ACTION_SKIP];
        }
    });
    config()->set('migration-assistant.paths.exports', 'framework/testing/console-draft-export-' . Str::random(8));
    config()->set('migration-assistant.paths.imports', 'framework/testing/console-draft-import-' . Str::random(8));
    $page = Page::factory()->recycle(Site::factory()->hasSiteDomains()->create())->create(['name' => 'In a draft']);
    $archivePath = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions(includeMedia: false));
    $actor = migrationAssistantConsoleRollbackActor();
    Permission::findOrCreate(MigrationAssistantPermission::PageImport->value);
    $actor->givePermissionTo(MigrationAssistantPermission::PageImport->value);

    expect(Artisan::call('migration-assistant:import', ['archive' => $archivePath, '--sync' => true, '--actor' => migrationAssistantConsoleModelStringKey($actor), '--update-existing' => $update]))->toBe(0)
        ->and(Artisan::output())->toContain(__('migration-assistant::commands.import.draft_skipped', ['pages' => 'In a draft']));

    File::deleteDirectory(dirname($archivePath));
})->with(['without updating' => false, 'when updating' => true]);
