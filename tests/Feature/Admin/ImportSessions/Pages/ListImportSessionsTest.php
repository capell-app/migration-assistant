<?php

declare(strict_types=1);

use Capell\Admin\Support\Filament\PlainLabel;
use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages\ListImportSessions;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Tables\ImportSessionsTable;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Tables\Table;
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

/** @param  array<array-key, mixed>  $attributes */
function importHistoryRecord(array $attributes): ImportSession
{
    return ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => auth()->id(),
        'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Completed,
        'source_package_path' => 'migration-assistant/imports/' . Str::random(6) . '.zip',
        ...$attributes,
    ]);
}

it('lists imports in words a site owner reads, with the reference kept out of the table', function (): void {
    $withContent = importHistoryRecord([
        'source_filename' => 'old-site-export.zip',
        'result_summary' => ['pages_imported' => 3, 'media_ingested' => 1, 'created_site_ids' => [4], 'relations_resolved' => 0],
    ]);
    $empty = importHistoryRecord([
        'result_summary' => ['pages_imported' => 0, 'media_ingested' => 0, 'relations_resolved' => 0],
    ]);
    importHistoryRecord(['status' => ImportSessionStatus::Draft, 'source_filename' => 'draft.zip']);
    importHistoryRecord(['status' => ImportSessionStatus::Failed, 'source_filename' => 'broken.zip']);

    Livewire::test(ListImportSessions::class)
        ->assertSee('Import history')
        ->assertSee('Every page and site import brought into this website')
        ->assertSee('3 pages, 1 media file, 1 site')
        ->assertSee('Nothing imported')
        ->assertSee('Not run yet')
        ->assertSee('Stopped before anything was imported')
        ->assertSee('old-site-export.zip')
        ->assertSee('Not recorded')
        ->assertDontSee('P:3')
        ->assertDontSee('P:0')
        ->assertDontSee(Str::limit($withContent->uuid, 8, ''))
        ->assertDontSee(Str::limit($empty->uuid, 8, ''));
});

it('files import history under Settings with its wizards as tabs above the table', function (): void {
    $labels = collect(ImportSessionResource::getSubNavigation())->map(fn (mixed $item): string => $item instanceof NavigationItem ? PlainLabel::from($item->getLabel()) : '')->all();

    expect(ImportSessionResource::getNavigationLabel())->toBe('Import history')
        ->and(ImportSessionResource::getNavigationGroup()->getLabel())->toBe('Settings')
        ->and(ImportSessionResource::getSubNavigationPosition())->toBe(SubNavigationPosition::Top)
        ->and($labels[0] ?? null)->toBe('Import history');
});

it('titles the page in sentence case, shows when each import started and says plainly when there are none', function (): void {
    Livewire::test(ListImportSessions::class)
        ->assertSee('Nothing imported yet')
        ->assertDontSee('No import sessions');

    $started = ImportSessionsTable::configure(Table::make(new ListImportSessions))->getColumn('created_at');

    expect((new ListImportSessions)->getTitle())->toBe('Import history')
        ->and($started)->not->toBeNull()
        ->and($started?->isToggledHiddenByDefault())->toBeFalse();
});
