<?php

declare(strict_types=1);

use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages\ListImportSessions;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('import-session-resource');

beforeEach(function (): void {
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('View:ImportSessionResource', 'web');
    InstallMigrationAssistantPermissionsAction::run();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    $admin = test()->createUserWithRole('super_admin');
    assert($admin instanceof User);
    $admin->givePermissionTo(['View:ImportSessionResource', InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_VIEW]);
    test()->actingAs($admin);
});

function importTabRecord(ImportSessionStatus $status): ImportSession
{
    return ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => auth()->id(),
        'kind' => ImportSessionKind::SiteImport,
        'status' => $status,
        'source_package_path' => 'migration-assistant/imports/' . Str::random(6) . '.zip',
    ]);
}

it('splits import history into running and failed imports, counting only the failed ones', function (): void {
    // Bug caught: a failed import sat among completed ones with only a status badge to tell it apart, so nobody noticed it had stopped.
    $queued = importTabRecord(ImportSessionStatus::Queued);
    $running = importTabRecord(ImportSessionStatus::Running);
    $failed = importTabRecord(ImportSessionStatus::Failed);
    $completed = importTabRecord(ImportSessionStatus::Completed);

    $page = Livewire::test(ListImportSessions::class)
        ->assertSeeText(['All', 'In progress', 'Failed'])
        ->assertCanSeeTableRecords([$queued, $running, $failed, $completed])
        ->set('activeTab', 'in_progress')
        ->assertCanSeeTableRecords([$queued, $running])
        ->assertCanNotSeeTableRecords([$failed, $completed])
        ->set('activeTab', 'failed')
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$queued, $running, $completed]);

    $instance = $page->instance();
    assert($instance instanceof ListImportSessions);
    $tabs = $instance->getTabs();

    expect($tabs['failed']->getBadge())->toBe('1')
        ->and($tabs['in_progress']->getBadge())->toBeNull()
        ->and($tabs['all']->getBadge())->toBeNull();
});
