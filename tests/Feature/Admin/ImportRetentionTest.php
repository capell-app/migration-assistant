<?php

declare(strict_types=1);

use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Actions\PruneImportEvidenceAction;
use Capell\MigrationAssistant\Console\Commands\PruneImportEvidenceCommand;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportRollbackAudit;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->fakeMigrationAssistantLocalStorage();
    config()->set('migration-assistant.disk', 'local');
});

/** @param array<string, mixed> $attributes */
function retentionSession(array $attributes = []): ImportSession
{
    $session = new ImportSession;
    $session->forceFill(array_merge([
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Failed,
        'updated_at' => now()->subDays(31),
        'source_package_path' => 'migration-assistant/imports/' . Str::uuid() . '.zip',
    ], $attributes));
    $session->save();

    return $session;
}

it('previews expired archives and reports storage without deleting anything', function (): void {
    $expired = retentionSession();
    $recent = retentionSession(['updated_at' => now()]);
    Storage::disk('local')->put(retentionArchivePath($expired), '12345');
    Storage::disk('local')->put(retentionArchivePath($recent), '123');

    $report = PruneImportEvidenceAction::run();

    expect($report->sessions)->toBe(2)->and($report->archiveBytes)->toBe(8)
        ->and($report->eligibleSessionIds)->toBe([$expired->id])
        ->and($report->eligibleBytes)->toBe(5)->and($report->pruned)->toBe(0)
        ->and($expired->fresh())->not->toBeNull();
    Storage::disk('local')->assertExists(retentionArchivePath($expired));
});

it('keeps an old import whose picture somebody put on a page', function (): void {
    // Bug caught: the clean-up put a picture in the bin that a page was showing.
    [$used, $unused] = [retentionSession(), retentionSession()];
    [$shown, $spare] = [Media::factory()->model($used)->create(), Media::factory()->model($unused)->create()];
    $page = Page::factory()->create();
    AssetAttachment::query()->create(['related_type' => $page->getMorphClass(), 'related_id' => (string) $page->getKey(), 'asset_type' => $shown->getMorphClass(), 'asset_id' => (string) $shown->getKey(), 'order' => 1]);

    $report = PruneImportEvidenceAction::run(prune: true);

    expect($report->eligibleSessionIds)->toBe([$unused->id])
        ->and($used->fresh())->not->toBeNull()
        ->and(Media::query()->whereKey($shown->getKey())->exists())->toBeTrue()
        ->and(Media::query()->whereKey($spare->getKey())->exists())->toBeFalse();
});

it('requires an explicit prune flag and honours configured retention', function (): void {
    $expired = retentionSession(['updated_at' => now()->subDays(8)]);
    Storage::disk('local')->put(retentionArchivePath($expired), 'archive');
    expect(PruneImportEvidenceAction::run()->eligibleSessionIds)->toBe([]);
    config()->set('migration-assistant.retention.days', 7);
    expect(Artisan::call('migration-assistant:prune', ['--json' => true]))->toBe(0)
        ->and($expired->fresh())->not->toBeNull();
    expect(Artisan::call('migration-assistant:prune', ['--prune' => true, '--json' => true]))->toBe(0)
        ->and($expired->fresh())->toBeNull();
    Storage::disk('local')->assertMissing(retentionArchivePath($expired));
});

it('protects active imports legal holds and unresolved recovery evidence', function (): void {
    $held = retentionSession(['legal_hold' => true]);
    $active = retentionSession(['status' => ImportSessionStatus::Running]);
    $partial = retentionSession(['result_summary' => ['created_page_ids' => [123]]]);
    $unresolved = retentionSession();
    $report = $unresolved->rollbackReports()->create(['created_models' => [['class' => Page::class, 'id' => 123]], 'manual_instructions' => 'Recover']);
    foreach ([$held, $active, $partial, $unresolved] as $session) {
        Storage::disk('local')->put(retentionArchivePath($session), 'archive');
    }

    expect(PruneImportEvidenceAction::run(prune: true)->pruned)->toBe(0)
        ->and(ImportSession::query()->count())->toBe(4)->and($report->fresh())->not->toBeNull();
    Storage::disk('local')->assertExists(retentionArchivePath($held));
});

it('removes the file of an import that nobody confirmed, but not of one that waits for a worker', function (): void {
    // Bug caught: the package of every import somebody started and left stayed on the server for good.
    $left = array_map(
        static fn (ImportSessionStatus $status): ImportSession => retentionSession(['status' => $status]),
        [ImportSessionStatus::Parsed, ImportSessionStatus::Mapped, ImportSessionStatus::Validated],
    );
    $waiting = retentionSession(['status' => ImportSessionStatus::Queued]);
    $today = retentionSession(['status' => ImportSessionStatus::Validated, 'updated_at' => now()]);
    foreach ([...$left, $waiting, $today] as $session) {
        Storage::disk('local')->put(retentionArchivePath($session), 'archive');
    }

    PruneImportEvidenceAction::run(prune: true);

    foreach ($left as $session) {
        Storage::disk('local')->assertMissing(retentionArchivePath($session));
    }

    Storage::disk('local')->assertExists(retentionArchivePath($waiting));
    Storage::disk('local')->assertExists(retentionArchivePath($today));
});

it('removes the pictures of an import that failed, and no picture of a page', function (): void {
    // Bug caught: pictures are stored before the pages, so an import that failed left them behind for good.
    $failed = retentionSession();
    $unused = Media::factory()->model($failed)->create();
    $kept = Media::factory()->model(Page::factory()->create())->create();

    PruneImportEvidenceAction::run(prune: true);

    expect(ImportSession::query()->whereKey($failed->id)->exists())->toBeFalse()
        ->and(Media::query()->whereKey($unused->getKey())->exists())->toBeFalse()
        ->and(Media::query()->whereKey($kept->getKey())->exists())->toBeTrue();
});

it('prunes resolved reports and audits coherently and tolerates missing files and retries', function (): void {
    $session = retentionSession();
    $report = $session->rollbackReports()->create(['created_models' => [], 'manual_instructions' => 'None']);
    ImportRollbackAudit::query()->create(['import_rollback_report_id' => $report->id, 'dry_run' => true, 'outcome' => 'completed', 'matched' => 0, 'deleted' => 0, 'skipped' => []]);
    expect(PruneImportEvidenceAction::run(prune: true)->pruned)->toBe(1)
        ->and(ImportRollbackReport::query()->count())->toBe(0)
        ->and(ImportRollbackAudit::query()->count())->toBe(0)
        ->and(PruneImportEvidenceAction::run(prune: true)->pruned)->toBe(0);
});

it('retains all evidence after a failed file delete and succeeds on a later retry', function (): void {
    $session = retentionSession();
    $report = $session->rollbackReports()->create(['created_models' => [], 'manual_instructions' => 'None']);
    $disk = Storage::disk('local');
    $disk->put(retentionArchivePath($session), 'archive');

    $failingDisk = Mockery::mock($disk);
    $failingDisk->shouldReceive('delete')->with(retentionArchivePath($session))->andReturn(false);
    Storage::shouldReceive('disk')->with('local')->once()->andReturn($failingDisk);

    expect(PruneImportEvidenceAction::run(prune: true)->failedSessionIds)->toBe([$session->id])
        ->and($session->fresh())->not->toBeNull()->and($report->fresh())->not->toBeNull()
        ->and($disk->exists(retentionArchivePath($session)))->toBeTrue();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    expect(PruneImportEvidenceAction::run(prune: true)->pruned)->toBe(1)
        ->and($report->fresh())->toBeNull();
});

it('retains edited rollback skips but prunes fully resolved partial imports', function (): void {
    $session = retentionSession(['result_summary' => ['created_page_ids' => [123]]]);
    $report = $session->rollbackReports()->create([
        'created_models' => [['class' => Page::class, 'id' => 123]],
        'manual_instructions' => 'Recover',
        'summary' => ['rollback_execution' => ['deleted' => 0, 'skipped' => [['reason' => 'changed']]]],
    ]);
    expect(PruneImportEvidenceAction::run(prune: true)->pruned)->toBe(0);
    $report->forceFill(['summary' => ['rollback_execution' => ['deleted' => 0, 'skipped' => [['reason' => 'missing']]]]])->save();
    expect(PruneImportEvidenceAction::run(prune: true)->pruned)->toBe(1);
});

it('retains shared archives and unmanaged paths rather than deleting other data', function (): void {
    $shared = retentionSession();
    $other = retentionSession(['legal_hold' => true, 'source_package_path' => $shared->source_package_path]);
    $outside = retentionSession(['source_package_path' => 'private/unrelated.zip']);
    $working = retentionSession(['working_dir' => '/tmp/legacy-working']);
    Storage::disk('local')->put(retentionArchivePath($shared), 'archive');
    Storage::disk('local')->put(retentionArchivePath($outside), 'private');
    expect(PruneImportEvidenceAction::run(prune: true)->failedSessionIds)->toBe([$shared->id, $outside->id, $working->id])
        ->and(ImportSession::query()->count())->toBe(4);
    Storage::disk('local')->assertExists(retentionArchivePath($shared));
    Storage::disk('local')->assertExists(retentionArchivePath($outside));
});

function retentionArchivePath(ImportSession $session): string
{
    $path = $session->source_package_path;
    if (! is_string($path) || $path === '') {
        throw new UnexpectedValueException('Expected a fixture archive path.');
    }

    return $path;
}

it('reports preview details and returns a failing command status for unmanaged evidence', function (): void {
    $session = retentionSession();
    Storage::disk('local')->put(retentionArchivePath($session), '12345');
    expect(Artisan::call('migration-assistant:prune'))->toBe(0)
        ->and(Artisan::output())->toContain('Preview (30 days)', '5 archive bytes', 'Eligible session: ' . $session->id)
        ->and((new PruneImportEvidenceCommand)->getDescription())->toContain('Preview import evidence');
    retentionSession(['working_dir' => '/tmp/legacy']);
    expect(Artisan::call('migration-assistant:prune', ['--prune' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('evidence retained');
});

it('counts shared archive storage once', function (): void {
    $session = retentionSession();
    retentionSession(['legal_hold' => true, 'source_package_path' => $session->source_package_path]);
    Storage::disk('local')->put(retentionArchivePath($session), '12345');
    expect(PruneImportEvidenceAction::run()->archiveBytes)->toBe(5);
});

it('rolls database evidence back after a vetoed session delete and can retry with the archive already missing', function (): void {
    $session = retentionSession();
    $report = $session->rollbackReports()->create(['created_models' => [], 'manual_instructions' => 'None']);
    Storage::disk('local')->put(retentionArchivePath($session), 'archive');
    $guard = new class
    {
        public bool $blocked = true;
    };
    ImportSession::deleting(static fn (ImportSession $deleting): ?bool => $guard->blocked && $deleting->id === $session->id ? false : null);
    $result = PruneImportEvidenceAction::run(prune: true);
    expect($result->pruned)->toBe(0)->and($result->failedSessionIds)->toBe([$session->id])
        ->and($session->fresh())->not->toBeNull()->and($report->fresh())->not->toBeNull();
    $guard->blocked = false;
    expect(PruneImportEvidenceAction::run(prune: true)->pruned)->toBe(1)
        ->and($report->fresh())->toBeNull();
});

it('keeps a picture that a text or a field of a page shows', function (string $how): void {
    $session = retentionSession();
    $picture = Media::factory()->model($session)->create();
    $page = Page::factory()->create();
    if ($how === 'text') {
        Translation::factory()->create(['translatable_type' => $page->getMorphClass(), 'translatable_id' => $page->id, 'content' => '<p><img src="' . $picture->getUrl() . '" alt=""></p>']);
    } else {
        PagePropertyValue::factory()->create(['site_id' => $page->site_id, 'page_id' => $page->id, 'media_id' => $picture->id]);
    }
    PruneImportEvidenceAction::run(prune: true);
    expect(Media::query()->whereKey($picture->getKey())->exists())->toBeTrue();
})->with(['text', 'field']);
