<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

it('opens the page of an import at its own address', function (ImportSessionStatus $status, int $imported, string $undo): void {
    Permission::findOrCreate('View:ImportSessionResource', 'web');
    InstallMigrationAssistantPermissionsAction::run();
    $admin = test()->createUserWithRole('super_admin');
    if (! $admin instanceof User) {
        throw new UnexpectedValueException('Expected an admin fixture.');
    }

    $admin->givePermissionTo(['View:ImportSessionResource', InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_VIEW, InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_ROLLBACK]);
    test()->actingAs($admin);

    $pages = Page::factory()->count($imported)->create()->all();
    $ids = array_values(array_map(static fn (Page $page): int => $page->id, $pages));
    $session = ImportSession::query()->create(['uuid' => (string) Str::uuid(), 'user_id' => $admin->id, 'kind' => ImportSessionKind::PageImport, 'status' => $status, 'executed_at' => now(), 'source_filename' => 'pages.zip', 'source_package_path' => 'x/pages.zip', 'result_summary' => $imported === 0 ? null : ['pages_imported' => $imported, 'created_page_ids' => $ids], 'failure_reason' => $status === ImportSessionStatus::Failed ? 'The file stops in the middle.' : null]);

    if ($imported > 0) {
        $report = CreateImportRollbackReportAction::run($session, new ImportExecutionReport(pagesCreated: $imported, pagesSkipped: 0, createdPageIds: $ids, errors: []));
        if ($undo === 'partly') {
            Date::setTestNow(now()->addMinutes(5));
            $pages[0]->forceFill(['updated_at' => now()])->saveQuietly();
        }

        if ($undo !== 'none') {
            ExecuteImportRollbackAction::run($report, actor: $admin);
        }
    }

    $response = test()->get(ImportSessionResource::getUrl('view', ['record' => $session]));

    if (! $response instanceof TestResponse) {
        throw new UnexpectedValueException('Expected a response.');
    }

    $response->assertOk()->assertSee('Import of pages.zip');
    if ($undo !== 'none') {
        $response->assertSee((string) __('migration-assistant::rollback.' . ($undo === 'partly' ? 'status_partly' : 'status_undone')));
    }
})->with([
    'finished' => [ImportSessionStatus::Completed, 2, 'none'],
    'failed' => [ImportSessionStatus::Failed, 0, 'none'],
    'stopped half way' => [ImportSessionStatus::Failed, 1, 'none'],
    'partly undone' => [ImportSessionStatus::Completed, 2, 'partly'],
    'wholly undone' => [ImportSessionStatus::Completed, 2, 'wholly'],
]);
