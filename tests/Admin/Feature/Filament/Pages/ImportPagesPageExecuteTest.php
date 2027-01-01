<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Pages\ImportPagesPage;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Support\ChecksumGenerator;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('import-pages-page-execute');

function writeExecutePackage(string $absolutePath, string $uuid, int $siteId, string $url): void
{
    $manifestJson = json_encode([
        'schema_version' => 1,
        'package_type' => 'page-export',
    ], JSON_THROW_ON_ERROR);

    $pageJson = json_encode([
        'type' => 'page',
        'uuid' => $uuid,
        'id' => 123,
        'attributes' => ['title' => 'Execute Page'],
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

function stageExecutePackage(string $relativePath, string $uuid, int $siteId, string $url): void
{
    $absolutePath = Storage::disk('local')->path($relativePath);
    if (! is_dir(dirname($absolutePath))) {
        mkdir(dirname($absolutePath), 0777, true);
    }

    writeExecutePackage($absolutePath, $uuid, $siteId, $url);
}

beforeEach(function (): void {
    migrationAssistantActingAsImportPagesUser();
    $this->fakeMigrationAssistantLocalStorage();
    Queue::fake();
});

function bootExecuteWizardToDispatch(string $archiveName, string $workspaceName): Testable
{
    $site = Site::factory()->create(['name' => 'Execute Site']);
    $uuid = (string) Str::uuid();

    stageExecutePackage(
        sprintf('migration-assistant/imports/staged/%s', $archiveName),
        $uuid,
        (int) $site->getKey(),
        '/execute-' . Str::random(6),
    );

    $component = Livewire::test(ImportPagesPage::class)
        ->set('data.archive', migrationAssistantStagedPackageUpload(sprintf('migration-assistant/imports/staged/%s', $archiveName)))
        ->set('data.workspace_name', $workspaceName)
        ->call('parseAndAdvance')
        ->call('advanceToResolve')
        ->assertSet('step', ImportPagesPage::STEP_VALIDATE);

    $component->set('confirmation', 'Execute Site');
    $component->call('dispatchImport')
        ->assertSet('step', ImportPagesPage::STEP_EXECUTING);

    Queue::assertPushed(ExecuteImportPlanJob::class, 1);

    return $component;
}

it('transitions to the executing step after dispatchImport with session id captured', function (): void {
    $component = bootExecuteWizardToDispatch('execute-basic.zip', 'Execute WS');

    expect($component->get('sessionId'))->toBeInt()
        ->and($component->get('sessionId'))->toBeGreaterThan(0)
        ->and($component->get('sessionStatus'))->toBe(ImportSessionStatus::Queued->value);

    $component->call('refreshStatus')
        ->assertSet('step', ImportPagesPage::STEP_EXECUTING);
});

it('keeps the executing step and exposes running progress when reloaded', function (): void {
    $component = bootExecuteWizardToDispatch('execute-running.zip', 'Running WS');

    $sessionId = $component->get('sessionId');
    throw_unless(is_numeric($sessionId), RuntimeException::class, 'Expected import session id to be numeric.');

    ImportSession::query()
        ->whereKey((int) $sessionId)
        ->update(['status' => ImportSessionStatus::Running]);

    $component->call('refreshStatus')
        ->assertSet('step', ImportPagesPage::STEP_EXECUTING)
        ->assertSet('sessionStatus', ImportSessionStatus::Running->value);

    $page = $component->instance();
    throw_unless($page instanceof ImportPagesPage, RuntimeException::class, 'Expected the import page component.');

    expect($page->getProgressPercent())->toBe(50);
});

it('transitions to completed step with result_summary surfaced', function (): void {
    $component = bootExecuteWizardToDispatch('execute-complete.zip', 'Complete WS');

    $sessionId = $component->get('sessionId');
    throw_unless(is_numeric($sessionId), RuntimeException::class, 'Expected import session id to be numeric.');

    $session = ImportSession::query()
        ->whereKey((int) $sessionId)
        ->firstOrFail();
    $session->forceFill([
        'status' => ImportSessionStatus::Completed,
        'result_summary' => [
            'pages_imported' => 7,
            'relations_resolved' => 3,
            'media_ingested' => 2,
            'notes' => ['The polls on <b>About</b> are not in the file.'],
        ],
    ])->save();

    $component->call('refreshStatus')
        ->assertSet('step', ImportPagesPage::STEP_COMPLETED)
        // What did not arrive stands on the page itself, and a page name in it is only text.
        ->assertSee(__('migration-assistant::imports.result_notes_heading'))
        ->assertSee('The polls on <b>About</b> are not in the file.')
        ->assertDontSeeHtml('<b>About</b>');

    expect($component->get('resultSummary'))->toMatchArray([
        'pages_imported' => 7,
        'relations_resolved' => 3,
        'media_ingested' => 2,
    ])->and($component->get('sessionStatus'))->toBe(ImportSessionStatus::Completed->value);
});

it('shows how many pages and pictures the import really wrote', function (): void {
    // Bug caught: the screen read other names than the import stores, and always said 0.
    $component = bootExecuteWizardToDispatch('execute-counts.zip', 'Counting WS');
    ImportSession::query()->whereKey($component->get('sessionId'))->sole()->forceFill([
        'status' => ImportSessionStatus::Completed,
        'result_summary' => new ImportExecutionReport(21, 0, [], [], mediaReassigned: 34, updatedPageIds: [5, 6])->toArray(),
    ])->save();

    $text = preg_replace('/\s+/', ' ', strip_tags($component->call('refreshStatus')->html()));

    expect($text)->toContain(__('capell-admin::exchanger.result_pages_imported') . ' 23')
        ->toContain(__('capell-admin::exchanger.result_media_ingested') . ' 34');
});

it('says on the finished screen where the pages are, with a way to them', function (): void {
    // Bug caught: the screen said that the import was completed and left it to the reader to find the pages.
    $page = Page::factory()->create(['visible_from' => now()->subDay()]);
    $component = bootExecuteWizardToDispatch('execute-where.zip', 'Where WS');
    ImportSession::query()->whereKey($component->get('sessionId'))->sole()->forceFill([
        'status' => ImportSessionStatus::Completed,
        'result_summary' => new ImportExecutionReport(1, 0, [$page->id], [])->toArray(),
    ])->save();

    $component->call('refreshStatus')
        ->assertSee(__('migration-assistant::imports.destination.heading'))
        ->assertSee(__('migration-assistant::imports.destination.live', ['live' => 1]))
        ->assertSee(PageResource::getUrl('index'), false);
});

it('transitions to failed step when the session status is Failed', function (): void {
    $component = bootExecuteWizardToDispatch('execute-fail.zip', 'Failing WS');

    $sessionId = $component->get('sessionId');
    throw_unless(is_numeric($sessionId), RuntimeException::class, 'Expected import session id to be numeric.');

    $session = ImportSession::query()
        ->whereKey((int) $sessionId)
        ->firstOrFail();
    $session->forceFill([
        'status' => ImportSessionStatus::Failed,
        'failure_reason' => 'something went wrong inside the job',
    ])->save();

    $component->call('refreshStatus')
        ->assertSet('step', ImportPagesPage::STEP_FAILED);

    expect($component->get('failureReason'))->toBe('something went wrong inside the job')
        ->and($component->get('sessionStatus'))->toBe(ImportSessionStatus::Failed->value);
});
