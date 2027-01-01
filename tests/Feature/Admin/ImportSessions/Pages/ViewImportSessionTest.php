<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Actions\CancelImportSessionAction;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Actions\PrepareMigrationScreenshotDetailAction;
use Capell\MigrationAssistant\Actions\RetryImportSessionAction;
use Capell\MigrationAssistant\Actions\SetImportLegalHoldAction;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages\ViewImportSession;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('import-session-resource');

// Outcome: the screenshot fixture shows a reader the validation report and why two pages were skipped
it('prepares visible validation and signed rollback screenshot sections', function (): void {
    $previousPath = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    try {
        $session = (new PrepareMigrationScreenshotDetailAction)->handle();
        Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
            ->assertSee('Validation report')
            ->assertSee('Two existing pages were deliberately skipped.')
            ->assertSee('Signed rollback reports');
        expect($session->rollbackReports()->count())->toBe(1);
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv($previousPath === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $previousPath);
    }
});

beforeEach(function (): void {
    if (! class_exists(ImportSession::class)) {
        test()->markTestSkipped('capell-app/migration-assistant is not installed in this checkout.');
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    Permission::findOrCreate('View:ImportSessionResource', 'web');
    InstallMigrationAssistantPermissionsAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    config()->set('migration-assistant.disk', 'local');
    Storage::fake(migrationAssistantArchiveDisk());
    Queue::fake();

    $adminUser = test()->createUserWithRole('super_admin');
    $adminUser->givePermissionTo([
        'View:ImportSessionResource',
        InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_VIEW,
        InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_CANCEL,
        InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_RETRY,
    ]);
    test()->actingAs($adminUser);
});

afterEach(function (): void {
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * @param  array<array-key, mixed>  $overrides
 */
function makeImportSession(array $overrides = []): ImportSession
{
    return ImportSession::query()->create(array_merge([
        'uuid' => (string) Str::uuid(),
        'user_id' => auth()->id(),
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Queued,
        'source_filename' => 'package.zip',
        'source_package_path' => 'migration-assistant/imports/package-' . Str::random(6) . '.zip',
    ], $overrides));
}

function migrationAssistantArchiveDisk(): string
{
    $diskName = config('migration-assistant.disk', 'local');

    return is_string($diskName) ? $diskName : 'local';
}

/**
 * The signed report of an import that made these pages, for somebody who may undo it.
 *
 * @param  list<Page>  $pages
 */
function makeUndoableImport(array $pages, ImportSessionStatus $status = ImportSessionStatus::Completed): ImportRollbackReport
{
    $admin = auth()->user();
    if (! $admin instanceof User) {
        throw new UnexpectedValueException('Expected an admin fixture.');
    }

    $admin->givePermissionTo(InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_ROLLBACK);

    return CreateImportRollbackReportAction::run(
        makeImportSession(['status' => $status, 'executed_at' => now()]),
        new ImportExecutionReport(
            pagesCreated: count($pages),
            pagesSkipped: 0,
            createdPageIds: array_map(static fn (Page $page): int => $page->id, $pages),
            errors: [],
        ),
    );
}

function viewedImport(ImportRollbackReport $report): string
{
    $key = $report->importSession?->getRouteKey();

    return is_string($key) || is_int($key) ? (string) $key : throw new UnexpectedValueException('Expected an import to view.');
}

it('undoes an import from its own screen, and offers it no longer afterwards', function (ImportSessionStatus $status): void {
    $page = Page::factory()->create(['name' => 'Opening hours']);
    $before = Page::factory()->create();
    $report = makeUndoableImport([$page], $status);

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->assertActionVisible('undoImport')
        ->mountAction('undoImport')
        ->assertMountedActionModalSee('Opening hours')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('migration-assistant::rollback.undo_done'))
        ->assertActionHidden('undoImport');

    expect(Page::onlyTrashed()->whereKey($page->getKey())->exists())->toBeTrue()
        ->and(Page::query()->whereKey($before->getKey())->exists())->toBeTrue();
})->with(['finished' => ImportSessionStatus::Completed, 'stopped half way' => ImportSessionStatus::Failed]);

it('changes nothing when somebody only opens the undo window', function (): void {
    $page = Page::factory()->create();
    $report = makeUndoableImport([$page]);

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->mountAction('undoImport')
        ->assertActionMounted('undoImport');

    expect(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('names a page that somebody edited since the import, and leaves it when the rest goes', function (): void {
    $untouched = Page::factory()->create();
    $edited = Page::factory()->create(['name' => 'Opening <b>hours</b>']);
    $report = makeUndoableImport([$untouched, $edited]);
    $edited->forceFill(['updated_at' => now()->addSecond()])->saveQuietly();

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->mountAction('undoImport')
        ->assertMountedActionModalSee('Opening <b>hours</b>')
        ->callMountedAction()
        ->assertNotified(__('migration-assistant::rollback.undo_partly'));

    expect(Page::onlyTrashed()->whereKey($untouched->getKey())->exists())->toBeTrue()
        ->and(Page::query()->whereKey($edited->getKey())->exists())->toBeTrue();
});

it('shows what was undone and offers no undo for a page that somebody edited', function (): void {
    $gone = Page::factory()->create();
    $edited = Page::factory()->create();
    $report = makeUndoableImport([$gone, $edited]);
    $edited->forceFill(['updated_at' => now()->addSecond()])->saveQuietly();
    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])->mountAction('undoImport')->callMountedAction();

    // What is left was changed by somebody, so there is nothing to offer again; the page says what happened.
    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->assertActionHidden('undoImport')
        ->assertActionHidden('undoRest')
        ->assertSee(__('migration-assistant::rollback.status_partly'));

    expect(ExecuteImportRollbackAction::run($report->refresh(), actor: auth()->user(), dryRun: true)->pagesKept)->toBe(1)
        ->and(Page::onlyTrashed()->whereKey($gone->getKey())->exists())->toBeTrue()
        ->and(Page::query()->whereKey($edited->getKey())->exists())->toBeTrue();
});

it('leaves a page that somebody edits while the undo window is open', function (): void {
    $page = Page::factory()->create();
    $other = Page::factory()->create();
    $window = Livewire::test(ViewImportSession::class, ['record' => viewedImport(makeUndoableImport([$page, $other]))])->mountAction('undoImport');
    $page->forceFill(['updated_at' => now()->addSecond()])->saveQuietly();

    $window->callMountedAction();

    expect(Page::query()->whereKey($page->getKey())->exists())->toBeTrue()
        ->and(Page::onlyTrashed()->whereKey($other->getKey())->exists())->toBeTrue();
});

it('changes nothing at a second yes, and says so', function (): void {
    $page = Page::factory()->create();
    $report = makeUndoableImport([$page]);
    $first = Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])->mountAction('undoImport');
    $second = Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])->mountAction('undoImport');

    $first->callMountedAction();
    // Somebody wants the page after all.
    Page::onlyTrashed()->whereKey($page->getKey())->firstOrFail()->restore();
    $second->callMountedAction()->assertNotified(__('migration-assistant::rollback.undo_nothing'));

    expect(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('asks nothing when no part of the import can be undone', function (): void {
    $page = Page::factory()->create();
    $report = makeUndoableImport([$page]);
    $page->forceFill(['updated_at' => now()->addSecond()])->saveQuietly();

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->mountAction('undoImport')
        ->assertActionNotMounted('undoImport')
        ->assertNotified(__('migration-assistant::rollback.undo_nothing'));

    expect(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('changes nothing for somebody who may no longer delete the pages of the import', function (): void {
    $pages = Page::factory()->count(2)->create()->all();
    $window = Livewire::test(ViewImportSession::class, ['record' => viewedImport(makeUndoableImport(array_values($pages)))])->mountAction('undoImport');
    // They still hold the right to undo an import, but no longer look after every site.
    $admin = auth()->user();
    if (! $admin instanceof User) {
        throw new UnexpectedValueException('Expected an admin fixture.');
    }

    $admin->removeRole('super_admin');

    // The screen is for people who look after every site, so the yes is turned away.
    $window->callMountedAction()->assertForbidden();

    expect(Page::query()->whereKey(array_column($pages, 'id'))->count())->toBe(2);
});

it('offers no undo without the right to roll back', function (): void {
    $report = makeUndoableImport([Page::factory()->create()]);
    $admin = auth()->user();
    if (! $admin instanceof User) {
        throw new UnexpectedValueException('Expected an admin fixture.');
    }

    $admin->revokePermissionTo(InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_ROLLBACK);

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->assertActionHidden('undoImport');
});

it('offers no undo while an import can still add to its report', function (ImportSessionStatus $status): void {
    $report = makeUndoableImport([Page::factory()->create()], $status);

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->assertActionHidden('undoImport');
})->with([ImportSessionStatus::Queued, ImportSessionStatus::Running]);

it('leaves an import with restricted database accounts to the command', function (): void {
    $report = makeUndoableImport([Page::factory()->create()]);
    $report->forceFill(['provenance' => [...($report->provenance ?? []), 'write_plan' => []]])->saveQuietly();

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->assertActionHidden('undoImport');
});

it('shows the download archive action when the source archive exists on disk', function (): void {
    $session = makeImportSession();
    Storage::disk(migrationAssistantArchiveDisk())->put((string) $session->source_package_path, 'zip-bytes');

    Storage::disk(migrationAssistantArchiveDisk())->assertExists((string) $session->source_package_path);

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionVisible('downloadArchive');
});

it('keeps what an import left out or changed to read later, and shows nothing when all arrived', function (): void {
    $session = makeImportSession(['status' => ImportSessionStatus::Completed, 'result_summary' => ['pages_created' => 1, 'notes' => ['The comments on About are not in the file.']]]);
    $heading = __('migration-assistant::imports.result_notes_heading');

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee($heading)
        ->assertSee('The comments on About are not in the file.');

    $session->forceFill(['result_summary' => ['pages_created' => 1, 'notes' => []]])->save();

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])->assertDontSee($heading);
});

it('reloads an in-flight session without dispatching another import', function (ImportSessionStatus $status): void {
    $session = makeImportSession(['status' => $status, 'result_summary' => ['pages_imported' => 2]]);

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee($status->getLabel())
        ->assertSee('package.zip');

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee($status->getLabel())
        ->assertSee('package.zip');

    expect($session->fresh()?->status)->toBe($status);
    Queue::assertNothingPushed();
})->with([ImportSessionStatus::Queued, ImportSessionStatus::Running]);

it('inspects its signed rollback report without executing recovery or exposing another session report', function (): void {
    $session = makeImportSession(['status' => ImportSessionStatus::Completed, 'executed_at' => now()]);
    $report = CreateImportRollbackReportAction::run($session, new ImportExecutionReport(0, 0, [], []));
    $other = makeImportSession(['status' => ImportSessionStatus::Completed, 'executed_at' => now()]);
    $otherReport = CreateImportRollbackReportAction::run($other, new ImportExecutionReport(0, 0, [], []));
    // Compare two database reads so strict equality uses the same column order.
    $original = $report->refresh()->getRawOriginal();

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee($report->uuid)
        ->assertSee($report->manual_instructions)
        ->assertSee($report->provenance_signature)
        ->assertDontSee($otherReport->uuid);

    expect($report->fresh()?->getRawOriginal())->toBe($original)
        ->and(RollbackProvenance::hasValidSignature($report->provenance ?? [], $report->provenance_signature))->toBeTrue();
    Queue::assertNothingPushed();
});

it('uses the installed import-session view permission for global admin resource access', function (): void {
    $user = test()->createUserWithRole('super_admin');
    $user->givePermissionTo(InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_VIEW);

    test()->actingAs($user);

    expect(ImportSessionResource::canViewAny())->toBeTrue();
});

it('denies import session resource access to non-global users with the view permission', function (): void {
    $user = test()->createUserWithPermission(InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_VIEW);
    test()->actingAs($user);

    expect(ImportSessionResource::canViewAny())->toBeFalse();
});

it('hides the download archive action when the source archive is missing', function (): void {
    $session = makeImportSession();
    // File not present on disk.

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionHidden('downloadArchive');
});

it('hides the cancel action for terminal sessions', function (): void {
    $session = makeImportSession(['status' => ImportSessionStatus::Completed]);

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionHidden('cancelSession');
});

it('shows cancel for queued sessions and flips status to abandoned on confirm', function (): void {
    $session = makeImportSession(['status' => ImportSessionStatus::Queued]);

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionVisible('cancelSession')
        ->callAction('cancelSession');

    expect($session->refresh()->status)->toBe(ImportSessionStatus::Abandoned);
});

it('does not cancel a stale queued snapshot after execution has advanced', function (ImportSessionStatus $status): void {
    $session = makeImportSession(['status' => ImportSessionStatus::Queued]);
    $stale = ImportSession::query()->findOrFail($session->getKey());
    $session->forceFill(['status' => $status, 'failure_reason' => 'Existing result'])->save();

    $result = CancelImportSessionAction::run($stale);

    expect($result->status)->toBe($status)
        ->and($result->failure_reason)->toBe('Existing result');
})->with([ImportSessionStatus::Running, ImportSessionStatus::Completed, ImportSessionStatus::Failed, ImportSessionStatus::Abandoned]);

it('hides the retry action unless the session is failed', function (): void {
    $session = makeImportSession(['status' => ImportSessionStatus::Queued]);

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionHidden('retrySession');
});

it('hides the retry action when a failed session is missing its decisions', function (): void {
    $session = makeImportSession([
        'status' => ImportSessionStatus::Failed,
        'failure_reason' => 'boom',
        'resolution_map' => null,
        'page_decisions' => null,
        'relation_decisions' => null,
    ]);
    Storage::disk(migrationAssistantArchiveDisk())->put((string) $session->source_package_path, 'zip-bytes');

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionHidden('retrySession');
});

it('retries a failed session, clearing the failure reason and dispatching the execute job', function (): void {
    $session = makeImportSession([
        'status' => ImportSessionStatus::Failed,
        'failure_reason' => 'previous failure',
        'resolution_map' => ['resolved' => [], 'unresolved' => []],
        'page_decisions' => ['uuid-1' => ['action' => 'create']],
        'relation_decisions' => ['site:1' => ['action' => 'use_existing']],
    ]);
    Storage::disk(migrationAssistantArchiveDisk())->put((string) $session->source_package_path, 'zip-bytes');

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionVisible('retrySession')
        ->callAction('retrySession');

    $session->refresh();

    expect($session->status)->toBe(ImportSessionStatus::Queued)
        ->and($session->failure_reason)->toBeNull();

    Queue::assertPushed(ExecuteImportPlanJob::class, 1);
});

it('does not queue duplicate retry jobs from stale failed session models', function (): void {
    $session = makeImportSession([
        'status' => ImportSessionStatus::Failed,
        'failure_reason' => 'previous failure',
        'resolution_map' => ['resolved' => [], 'unresolved' => []],
        'page_decisions' => ['uuid-1' => ['action' => 'create']],
        'relation_decisions' => ['site:1' => ['action' => 'use_existing']],
    ]);
    Storage::disk(migrationAssistantArchiveDisk())->put((string) $session->source_package_path, 'zip-bytes');

    $staleSession = ImportSession::query()->findOrFail($session->getKey());

    RetryImportSessionAction::run($session);
    $secondResult = RetryImportSessionAction::run($staleSession);

    expect($secondResult->status)->toBe(ImportSessionStatus::Queued)
        ->and($secondResult->failure_reason)->toBeNull();

    Queue::assertPushed(ExecuteImportPlanJob::class, 1);
});

it('lets an authorised global administrator place and release a legal hold without resetting retention age', function (): void {
    $admin = test()->createUserWithRole('super_admin');
    if (! $admin instanceof User) {
        throw new UnexpectedValueException('Expected an admin fixture.');
    }

    $admin->givePermissionTo('import-session.legal-hold');

    test()->actingAs($admin);
    $session = makeImportSession();
    $session->forceFill(['updated_at' => now()->subDays(40)])->save();
    $updatedAt = $session->updated_at;

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->callAction('legalHold')->assertHasNoActionErrors();
    expect($session->refresh()->legal_hold)->toBeTrue()
        ->and($session->updated_at?->toISOString())->toBe($updatedAt?->toISOString());
    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->callAction('legalHold')->assertHasNoActionErrors();
    expect($session->refresh()->legal_hold)->toBeFalse()
        ->and($session->updated_at?->toISOString())->toBe($updatedAt?->toISOString());
});

it('denies legal hold changes for non-global actors', function (): void {
    $session = makeImportSession();
    $user = test()->createUserWithPermission('import-session.legal-hold');
    test()->actingAs($user);
    expect(fn (): mixed => SetImportLegalHoldAction::run($session, true))
        ->toThrow(AuthorizationException::class);
    expect($session->refresh()->legal_hold)->toBeFalse();
});

it('says in words that a very large import cannot be undone here, and changes nothing', function (): void {
    $page = Page::factory()->create();
    $report = makeUndoableImport([$page]);
    $provenance = $report->provenance ?? [];
    $entries = is_array($provenance['entries'] ?? null) ? array_values($provenance['entries']) : [];
    $report->forceFill(['provenance' => [...$provenance, 'entries' => array_fill(0, ViewImportSession::RECORDS_UNDONE_HERE + 1, $entries[0] ?? null)]])->saveQuietly();

    Livewire::test(ViewImportSession::class, ['record' => viewedImport($report)])
        ->mountAction('undoImport')
        ->assertActionNotMounted('undoImport')
        ->assertNotified(__('migration-assistant::rollback.undo_nothing'));

    expect(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});
