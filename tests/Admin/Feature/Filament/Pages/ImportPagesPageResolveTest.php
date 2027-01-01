<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Filament\Pages\ImportPagesPage;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Support\ChecksumGenerator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('import-pages-page-resolve');

/**
 * Build a package with an extra layouts relation descriptor so the
 * resolution map surfaces a layout ref alongside the site ref.
 */
function writeImportPackageWithLayoutRef(string $absolutePath, string $pageUuid, int $siteId, int $layoutId, string $url): void
{
    $manifestJson = json_encode([
        'schema_version' => 1,
        'package_type' => 'page-export',
    ], JSON_THROW_ON_ERROR);

    $pageJson = json_encode([
        'type' => 'page',
        'uuid' => $pageUuid,
        'id' => 321,
        'attributes' => ['title' => 'Imported With Layout'],
        'owned_relations' => [
            'page_urls' => [
                ['site_id' => $siteId, 'language_id' => 1, 'url' => $url],
            ],
        ],
        'shared_relations' => [
            'site' => ['ref' => 'site:' . $siteId],
            'layout' => ['ref' => 'layout:' . $layoutId],
        ],
    ], JSON_THROW_ON_ERROR);

    $layoutDescriptorJson = json_encode([
        'ref' => 'layout:' . $layoutId,
        'fingerprint' => 'abc-layout',
        'name' => 'Primary',
    ], JSON_THROW_ON_ERROR);

    $integrity = ['files' => [
        'manifest.json' => ChecksumGenerator::forString($manifestJson),
        sprintf('pages/%s.json', $pageUuid) => ChecksumGenerator::forString($pageJson),
        sprintf('relations/layouts/%d.json', $layoutId) => ChecksumGenerator::forString($layoutDescriptorJson),
    ]];

    $zip = new ZipArchive;
    $zip->open($absolutePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.json', $manifestJson);
    $zip->addFromString('integrity.json', json_encode($integrity, JSON_THROW_ON_ERROR));
    $zip->addFromString(sprintf('pages/%s.json', $pageUuid), $pageJson);
    $zip->addFromString(sprintf('relations/layouts/%d.json', $layoutId), $layoutDescriptorJson);
    $zip->close();
}

function writeBasicImportPackage(string $absolutePath, string $uuid, int $siteId, string $url): void
{
    $manifestJson = json_encode([
        'schema_version' => 1,
        'package_type' => 'page-export',
    ], JSON_THROW_ON_ERROR);

    $pageJson = json_encode([
        'type' => 'page',
        'uuid' => $uuid,
        'id' => 123,
        'attributes' => ['title' => 'Imported Page'],
        'owned_relations' => [
            'page_urls' => [
                ['site_id' => $siteId, 'language_id' => 1, 'url' => $url],
            ],
        ],
        'shared_relations' => [
            'site' => ['ref' => 'site:' . $siteId],
        ],
    ], JSON_THROW_ON_ERROR);

    $integrity = ['files' => [
        'manifest.json' => ChecksumGenerator::forString($manifestJson),
        sprintf('pages/%s.json', $uuid) => ChecksumGenerator::forString($pageJson),
    ]];

    $zip = new ZipArchive;
    $zip->open($absolutePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.json', $manifestJson);
    $zip->addFromString('integrity.json', json_encode($integrity, JSON_THROW_ON_ERROR));
    $zip->addFromString(sprintf('pages/%s.json', $uuid), $pageJson);
    $zip->close();
}

function stageResolvePackage(string $relativePath, string $pageUuid, int $siteId, int $layoutId, string $url): void
{
    $absolutePath = Storage::disk('local')->path($relativePath);
    if (! is_dir(dirname($absolutePath))) {
        mkdir(dirname($absolutePath), 0777, true);
    }

    writeImportPackageWithLayoutRef($absolutePath, $pageUuid, $siteId, $layoutId, $url);
}

beforeEach(function (): void {
    migrationAssistantActingAsImportPagesUser();
    $this->fakeMigrationAssistantLocalStorage();
    Queue::fake();
});

it('goes from the review straight to the last check', function (): void {
    $site = Site::factory()->create();
    $uuid = (string) Str::uuid();

    $relativePath = 'migration-assistant/imports/staged/trivial.zip';
    $absolutePath = Storage::disk('local')->path($relativePath);
    if (! is_dir(dirname($absolutePath))) {
        mkdir(dirname($absolutePath), 0777, true);
    }

    writeBasicImportPackage($absolutePath, $uuid, (int) $site->getKey(), '/trivial-resolve');

    Livewire::test(ImportPagesPage::class)
        ->set('data.archive', migrationAssistantStagedPackageUpload($relativePath))
        ->set('data.workspace_name', 'Trivial')
        ->call('parseAndAdvance')
        ->assertSet('step', ImportPagesPage::STEP_REVIEW)
        ->call('advanceToResolve')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);

    Queue::assertNotPushed(ExecuteImportPlanJob::class);
});

it('refuses to start an import whose layout is missing here', function (): void {
    $site = Site::factory()->create();

    stageResolvePackage('migration-assistant/imports/staged/resolve.zip', (string) Str::uuid(), (int) $site->getKey(), 777, '/resolve-step');

    Livewire::test(ImportPagesPage::class)
        ->set('data.archive', migrationAssistantStagedPackageUpload('migration-assistant/imports/staged/resolve.zip'))
        ->set('data.workspace_name', 'Missing layout')
        ->call('parseAndAdvance')
        ->assertSet('step', ImportPagesPage::STEP_REVIEW)
        ->call('advanceToResolve')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE)
        ->assertSee('777')
        ->set('confirmation', 'Missing layout')
        ->call('dispatchImport')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE)
        ->call('backToResolve')
        ->assertSet('step', ImportPagesPage::STEP_REVIEW);

    Queue::assertNotPushed(ExecuteImportPlanJob::class);
});

it('denies publish-live when the user lacks page.import.publish-live', function (): void {
    test()->actingAsUser();

    expect((new ImportPagesPage)->canPublishLive())->toBeFalse();
});

it('allows publish-live once page.import.publish-live is granted', function (): void {
    migrationAssistantAdminUser()->givePermissionTo(InstallMigrationAssistantPermissionsAction::PERMISSION_PAGE_IMPORT_PUBLISH_LIVE);

    expect((new ImportPagesPage)->canPublishLive())->toBeTrue();
});
