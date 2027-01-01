<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Pages\ImportPagesPage;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ChecksumGenerator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('import-pages-page-validate');

function writeValidatePackage(string $absolutePath, string $uuid, int $siteId, string $url): void
{
    $manifestJson = json_encode([
        'schema_version' => 1,
        'package_type' => 'page-export',
    ], JSON_THROW_ON_ERROR);

    $pageJson = json_encode([
        'type' => 'page',
        'uuid' => $uuid,
        'id' => 123,
        'attributes' => ['title' => 'Validate Page'],
        'owned_relations' => [
            'page_urls' => [
                ['site_id' => $siteId, 'language_id' => 1, 'url' => $url],
            ],
        ],
        'shared_relations' => [
            'site' => ['ref' => 'site:' . $siteId],
        ],
    ], JSON_THROW_ON_ERROR);

    // Only a website that is known here can take the page.
    $siteJson = json_encode(['type' => 'site', 'ref' => 'site:' . $siteId, 'id' => $siteId, 'attributes' => ['name' => Site::query()->whereKey($siteId)->value('name')]], JSON_THROW_ON_ERROR);

    $integrity = ['files' => [
        'relations/sites/site.json' => ChecksumGenerator::forString($siteJson),
        'manifest.json' => ChecksumGenerator::forString($manifestJson),
        sprintf('pages/%s.json', $uuid) => ChecksumGenerator::forString($pageJson),
    ]];

    $zip = new ZipArchive;
    $zip->open($absolutePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.json', $manifestJson);
    $zip->addFromString('integrity.json', json_encode($integrity, JSON_THROW_ON_ERROR));
    $zip->addFromString(sprintf('pages/%s.json', $uuid), $pageJson);
    $zip->addFromString('relations/sites/site.json', $siteJson);
    $zip->close();
}

function stageValidatePackage(string $relativePath, string $uuid, int $siteId, string $url): void
{
    $absolutePath = Storage::disk('local')->path($relativePath);
    if (! is_dir(dirname($absolutePath))) {
        mkdir(dirname($absolutePath), 0777, true);
    }

    writeValidatePackage($absolutePath, $uuid, $siteId, $url);
}

beforeEach(function (): void {
    migrationAssistantActingAsImportPagesUser();
    $this->fakeMigrationAssistantLocalStorage();
    Queue::fake();
});

it('advances from review (trivial map) to validate and stores the summary', function (): void {
    $site = Site::factory()->create(['name' => 'Acme Site']);
    $uuid = (string) Str::uuid();
    $pageCountBeforeValidation = Page::query()->withoutGlobalScopes()->count();

    stageValidatePackage('migration-assistant/imports/staged/validate-basic.zip', $uuid, (int) $site->getKey(), '/validate-basic');

    $component = Livewire::test(ImportPagesPage::class)
        ->set('data.archive', migrationAssistantStagedPackageUpload('migration-assistant/imports/staged/validate-basic.zip'))
        ->set('data.workspace_name', 'Validate WS')
        ->call('parseAndAdvance')
        ->assertSet('step', ImportPagesPage::STEP_REVIEW)
        ->call('advanceToResolve')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);

    expect($component->get('validationSummary'))->toBeArray()
        ->and($component->get('validationSummary')['pages'] ?? null)->toBeArray()
        ->and($component->get('confirmationExpected'))->toBe('Acme Site');

    $session = ImportSession::query()->latest('id')->firstOrFail();
    expect($session->status)->toBe(ImportSessionStatus::Validated)
        ->and($session->validation_results)->toBeArray()
        ->and($session->validation_results['pages'] ?? null)->toBeArray()
        ->and(Page::query()->withoutGlobalScopes()->count())->toBe($pageCountBeforeValidation);
});

it('blocks dispatch without a matching confirmation string', function (): void {
    $site = Site::factory()->create(['name' => 'Beta Site']);
    $uuid = (string) Str::uuid();

    stageValidatePackage('migration-assistant/imports/staged/validate-confirm.zip', $uuid, (int) $site->getKey(), '/validate-confirm');

    $component = Livewire::test(ImportPagesPage::class)
        ->set('data.archive', migrationAssistantStagedPackageUpload('migration-assistant/imports/staged/validate-confirm.zip'))
        ->set('data.workspace_name', 'Confirm WS')
        ->call('parseAndAdvance')
        ->call('advanceToResolve')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);

    // No confirmation typed
    $component->call('dispatchImport')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);
    Queue::assertNotPushed(ExecuteImportPlanJob::class);

    // Wrong confirmation
    $component->set('confirmation', 'not the site');
    $component->call('dispatchImport')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);
    Queue::assertNotPushed(ExecuteImportPlanJob::class);

    // Correct confirmation (the name of the website, in any case)
    $component->set('confirmation', 'beta site');
    $component->call('dispatchImport')
        ->assertSet('step', ImportPagesPage::STEP_EXECUTING);
    Queue::assertPushed(ExecuteImportPlanJob::class, 1);
});

it('blocks dispatch while blocking_errors present and succeeds when clean', function (): void {
    $site = Site::factory()->create(['name' => 'Gamma Site']);
    $uuid = (string) Str::uuid();

    stageValidatePackage('migration-assistant/imports/staged/validate-clean.zip', $uuid, (int) $site->getKey(), '/validate-clean');

    $component = Livewire::test(ImportPagesPage::class)
        ->set('data.archive', migrationAssistantStagedPackageUpload('migration-assistant/imports/staged/validate-clean.zip'))
        ->set('data.workspace_name', 'Clean WS')
        ->call('parseAndAdvance')
        ->call('advanceToResolve')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);

    // Inject blocking errors on the persisted summary.
    $session = ImportSession::query()->latest('id')->firstOrFail();
    $session->forceFill([
        'validation_results' => array_merge(
            $component->get('validationSummary'),
            ['blocking_errors' => ['forced blocker']],
        ),
    ])->save();

    $component->set('confirmation', 'Gamma Site');
    $component->call('dispatchImport')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);
    Queue::assertNotPushed(ExecuteImportPlanJob::class);

    // Clear blocking_errors, dispatch cleanly.
    $session->forceFill([
        'validation_results' => array_merge(
            $component->get('validationSummary'),
            ['blocking_errors' => []],
        ),
    ])->save();

    $component->call('dispatchImport')
        ->assertSet('step', ImportPagesPage::STEP_EXECUTING);

    Queue::assertPushed(ExecuteImportPlanJob::class, 1);

    $session->refresh();
    expect($session->status)->toBe(ImportSessionStatus::Queued)
        ->and($session->validation_results)->toBeArray();
});
