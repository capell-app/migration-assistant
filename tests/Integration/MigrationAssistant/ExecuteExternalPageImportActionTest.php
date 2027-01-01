<?php

declare(strict_types=1);

use Capell\Admin\Support\SiteScope;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\Imports\ExecuteExternalPageImportAction;
use Capell\MigrationAssistant\Data\ExternalImportPreview;
use Capell\MigrationAssistant\Data\ExternalImportReadResult;
use Capell\MigrationAssistant\Data\ExternalPageImportTargetData;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Events\ImportCompleted;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ExternalImportPreviewBuilder;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Notification::fake();
    $this->actingAsAdmin();
});

it('preserves completed external imports when completion listeners fail', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => 'Completed before notification failure']],
        suggestedTarget: 'page',
    ));
    Event::listen(ImportCompleted::class, static function (): never {
        throw new RuntimeException('Completion listener failed');
    });

    expect(fn () => ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $type)))
        ->toThrow(RuntimeException::class, 'Completion listener failed');

    $session = ImportSession::query()->sole();
    expect($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($session->failure_reason)->toBeNull()
        ->and($session->rollbackReports()->count())->toBe(1)
        ->and($session->result_summary['pages_created'] ?? null)->toBe(1);
});

it('executes external preview rows into pages with an import session and rollback report', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();

    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title', 'content'],
        rows: [
            [
                'title' => 'External imported page',
                'content' => '<p>Imported body</p>',
            ],
        ],
        suggestedTarget: 'page',
    ));

    $result = ExecuteExternalPageImportAction::run(
        $preview,
        migrationAssistantExternalTarget($site, $layout, $type),
        sourceFilename: 'external.csv',
        targetLabel: 'External import target',
    );

    $page = Page::query()
        ->withoutGlobalScopes()
        ->whereKey($result->report->createdPageIds[0])
        ->firstOrFail();
    $rollbackReport = ImportRollbackReport::query()
        ->where('import_session_id', $result->session->getKey())
        ->firstOrFail();

    expect($result->session->status)->toBe(ImportSessionStatus::Completed)
        ->and($result->session->source_environment)->toBe('external')
        ->and($result->session->source_filename)->toBe('external.csv')
        ->and($result->report->pagesCreated)->toBe(1)
        ->and($result->report->errors)->toBe([])
        ->and($page->name)->toBe('External imported page')
        ->and($page->meta['content'] ?? null)->toBe('<p>Imported body</p>')
        ->and(migrationAssistantNumericAttribute($page, 'layout_id'))->toBe(migrationAssistantModelId($layout))
        ->and(migrationAssistantNumericAttribute($page, 'blueprint_id'))->toBe(migrationAssistantModelId($type))
        ->and(migrationAssistantNumericAttribute($page, 'site_id'))->toBe(migrationAssistantModelId($site))
        ->and($rollbackReport->summary['pages_created'] ?? null)->toBe(1)
        ->and($rollbackReport->created_models[0]['id'] ?? null)->toBe($page->getKey());
});

it('gives imported pages a translation so they can be read and rendered', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title', 'content'],
        rows: [['title' => 'Imported title', 'content' => '<p>Imported body</p>']],
        suggestedTarget: 'page',
    ));
    $target = migrationAssistantExternalTarget($site, $layout, $type);

    ExecuteExternalPageImportAction::run($preview, $target);

    /** @var Model $translation */
    $translation = Page::query()->where('name', 'Imported title')->sole()->translations()->sole();
    expect($translation->getAttribute('language_id'))->toBe($target->languageId)
        ->and($translation->getAttribute('title'))->toBe('Imported title')
        ->and($translation->getAttribute('content'))->toBe('<p>Imported body</p>');
});

it('keeps imported HTML renderable on a blocks blueprint', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title', 'content'],
        rows: [['title' => 'Imported title', 'content' => '<p>Imported body</p>']],
        suggestedTarget: 'page',
    ));

    ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $type));

    $page = Page::query()->where('name', 'Imported title')->sole();

    expect($page->content_structure)->toBe(ContentStructure::Html);
});

it('rejects external previews without an authenticated actor before writing', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => 'Missing defaults']],
        suggestedTarget: 'page',
    ));

    auth()->logout();
    $pages = Page::query()->count();

    expect(fn (): mixed => ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $type)))
        ->toThrow(AuthorizationException::class, 'authenticated actor')
        ->and(Page::query()->count())->toBe($pages)
        ->and(ImportSession::query()->count())->toBe(0);
});

it('records the explicit actor when no ambient user is authenticated', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $actor = auth()->user();
    throw_unless($actor instanceof Authenticatable, RuntimeException::class, 'Expected an authenticated actor.');
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => 'Explicit actor import']],
        suggestedTarget: 'page',
    ));

    auth()->logout();

    $result = ExecuteExternalPageImportAction::run(
        $preview,
        migrationAssistantExternalTarget($site, $layout, $type),
        actor: $actor,
    );

    expect($result->session->user_id)->toBe($actor->getAuthIdentifier());
});

it('rejects external previews before writing when page references are missing', function (): void {
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => 'Missing layout']],
        suggestedTarget: 'page',
    ));

    try {
        ExecuteExternalPageImportAction::run($preview, new ExternalPageImportTargetData(
            siteId: (int) $site->getKey(),
            layoutId: 999999,
            blueprintId: (int) $type->getKey(),
            languageId: (int) $site->language_id,
        ));
    } catch (RuntimeException $runtimeException) {
        expect($runtimeException->getMessage())->toContain('layout')
            ->and(ImportSession::query()->count())->toBe(0);

        return;
    }

    Assert::fail('Expected external execution to reject missing page references.');
});

it('creates rollback reports for failed external executions with created pages', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => 'Partially imported page']],
        suggestedTarget: 'page',
    ));

    $this->app->instance(PageImportService::class, new class
    {
        public function import(PackageReadResult $package, ResolutionMap $resolutionMap, ?int $targetContextId = null): ImportExecutionReport
        {
            $page = Page::factory()->create();

            return new ImportExecutionReport(
                pagesCreated: 1,
                pagesSkipped: 0,
                createdPageIds: [$page->getKey()],
                errors: ['Second row failed.'],
            );
        }
    });

    $result = ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $type));

    $rollbackReport = ImportRollbackReport::query()
        ->where('import_session_id', $result->session->getKey())
        ->firstOrFail();

    $summary = $rollbackReport->summary;
    throw_unless(is_array($summary), RuntimeException::class, 'Expected rollback report summary.');

    expect($result->session->status)->toBe(ImportSessionStatus::Failed)
        ->and($rollbackReport->created_models)->toBe([
            ['class' => Page::class, 'id' => $result->report->createdPageIds[0]],
        ])
        ->and($summary['errors'])->toBe(['Second row failed.']);
});

it('rejects a target site outside the actor scope and ignores row supplied target ids', function (): void {
    $authorizedSite = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $authorizedLayout = Layout::factory()->site($authorizedSite)->create();
    $otherLayout = Layout::factory()->site($otherSite)->create();
    $authorizedBlueprint = Blueprint::factory()->page()->create();
    $otherBlueprint = Blueprint::factory()->page()->create();
    $actor = $this->actingAsUser()->authenticatedUser();
    $role = Role::findOrCreate('site_editor');
    $configuredRoleAssignmentsTable = config('permission.table_names.model_has_roles', 'model_has_roles');
    $configuredTeamColumn = config('permission.column_names.team_foreign_key', 'team_id');
    $roleAssignmentsTable = is_string($configuredRoleAssignmentsTable) ? $configuredRoleAssignmentsTable : 'model_has_roles';
    $teamColumn = is_string($configuredTeamColumn) ? $configuredTeamColumn : 'team_id';
    DB::table($roleAssignmentsTable)->insert([
        $teamColumn => $authorizedSite->getKey(),
        'role_id' => $role->getKey(),
        'model_type' => $actor->getMorphClass(),
        'model_id' => $actor->getKey(),
    ]);
    $actor->unsetRelation('roles');

    expect($actor->getAssignedSiteIds()->all())->toBe([$authorizedSite->getKey()])
        ->and(SiteScope::isGlobalActor($actor))->toBeFalse()
        ->and(SiteScope::actorCanUseSite($actor, $otherSite))->toBeFalse();

    $preview = new ExternalImportPreview(
        target: 'page',
        creates: 1,
        skips: 0,
        rows: [[
            'row' => 1,
            'action' => 'create',
            'attributes' => [
                'name' => 'Scoped import',
                'site_id' => $otherSite->getKey(),
                'layout_id' => $otherLayout->getKey(),
                'blueprint_id' => $otherBlueprint->getKey(),
            ],
        ]],
    );

    expect(fn (): mixed => ExecuteExternalPageImportAction::run(
        $preview,
        migrationAssistantExternalTarget($otherSite, $otherLayout, $otherBlueprint),
    ))->toThrow(AuthorizationException::class, __('migration-assistant::imports.external_target_site_not_authorized'));

    $result = ExecuteExternalPageImportAction::run(
        $preview,
        migrationAssistantExternalTarget($authorizedSite, $authorizedLayout, $authorizedBlueprint),
    );
    $page = Page::query()->withoutGlobalScopes()->findOrFail($result->report->createdPageIds[0]);

    expect(migrationAssistantNumericAttribute($page, 'site_id'))->toBe(migrationAssistantModelId($authorizedSite))
        ->and(migrationAssistantNumericAttribute($page, 'layout_id'))->toBe(migrationAssistantModelId($authorizedLayout))
        ->and(migrationAssistantNumericAttribute($page, 'blueprint_id'))->toBe(migrationAssistantModelId($authorizedBlueprint))
        ->and(Page::query()->withoutGlobalScopes()->where('site_id', $otherSite->getKey())->count())->toBe(0);
});

it('rejects a layout that does not belong to the authorized target site', function (): void {
    $site = Site::factory()->create();
    $otherSite = Site::factory()->create();
    $foreignLayout = Layout::factory()->site($otherSite)->create();
    $type = Blueprint::factory()->page()->create();
    $preview = new ExternalImportPreview(
        target: 'page',
        creates: 1,
        skips: 0,
        rows: [['row' => 1, 'action' => 'create', 'attributes' => ['name' => 'Rejected import']]],
    );

    expect(fn (): mixed => ExecuteExternalPageImportAction::run(
        $preview,
        migrationAssistantExternalTarget($site, $foreignLayout, $type),
    ))->toThrow(RuntimeException::class, 'layout');
});

function migrationAssistantModelId(Model $model): int
{
    $key = $model->getKey();
    throw_unless(is_numeric($key), RuntimeException::class, 'Expected model key to be numeric.');

    return (int) $key;
}

function migrationAssistantNumericAttribute(Model $model, string $attribute): int
{
    $value = $model->getAttribute($attribute);
    throw_unless(is_numeric($value), RuntimeException::class, sprintf('Expected [%s] to be numeric.', $attribute));

    return (int) $value;
}

function migrationAssistantExternalTarget(Site $site, Layout $layout, Blueprint $blueprint): ExternalPageImportTargetData
{
    return new ExternalPageImportTargetData(
        siteId: migrationAssistantModelId($site),
        layoutId: migrationAssistantModelId($layout),
        blueprintId: migrationAssistantModelId($blueprint),
        languageId: (int) $site->language_id,
    );
}

it('keeps WordPress non-public statuses unpublished without Publishing Studio', function (string $status): void {
    $site = Site::factory()->create();
    $layout = Layout::factory()->create();
    $blueprint = Blueprint::factory()->page()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'wordpress-wxr',
        columns: ['post_title', 'post_status', 'post_date'],
        rows: [['post_title' => 'Private imported page', 'post_status' => $status, 'post_date' => '2020-01-01 00:00:00']],
        suggestedTarget: 'page',
    ));
    $result = ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $blueprint));
    expect($result->report->errors)->toBe([]);
    $page = Page::query()->withoutGlobalScopes()->findOrFail($result->report->createdPageIds[0]);
    expect(PublishSentinel::isDraftValue($page->visible_from))->toBeTrue()
        ->and($page->meta['status'] ?? null)->toBe($status);
})->with(['draft', 'private', 'pending', 'trash', 'auto-draft', 'future', 'inherit', 'custom-status', '']);

it('keeps the allow-listed WordPress publish status public', function (): void {
    $site = Site::factory()->create();
    $layout = Layout::factory()->create();
    $blueprint = Blueprint::factory()->page()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'wordpress-wxr',
        columns: ['post_title', 'post_status', 'post_date'],
        rows: [['post_title' => 'Published imported page', 'post_status' => 'publish', 'post_date' => '2020-01-01 00:00:00']],
        suggestedTarget: 'page',
    ));
    $result = ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $blueprint));
    expect($result->report->errors)->toBe([]);
    $page = Page::query()->withoutGlobalScopes()->findOrFail($result->report->createdPageIds[0]);
    expect(PublishSentinel::isDraftValue($page->visible_from))->toBeFalse()
        ->and($page->visible_from?->format('Y-m-d H:i:s'))->toBe('2020-01-01 00:00:00');
});

it('records rollback provenance before returning an unfinalised external import', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => 'Unfinalised page']],
        suggestedTarget: 'page',
    ));
    $result = ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $type), finalize: false);
    $report = $result->session->rollbackReports()->sole();

    expect($report->created_models)->toContain(['class' => Page::class, 'id' => $result->report->createdPageIds[0]])
        ->and(RollbackProvenance::hasValidSignature((array) $report->provenance, $report->provenance_signature))->toBeTrue();
});

it('keeps earlier rollback snapshots immutable when another unfinalised chunk creates pages', function (): void {
    $site = Site::factory()->create();
    $target = migrationAssistantExternalTarget($site, Layout::factory()->create(), Blueprint::factory()->page()->create());
    $preview = static fn (string $title): ExternalImportPreview => (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => $title]],
        suggestedTarget: 'page',
    ));
    $first = ExecuteExternalPageImportAction::run($preview('First chunk'), $target, sourceFilename: 'chunks.csv', finalize: false);
    $original = $first->session->rollbackReports()->sole();
    $provenance = $original->provenance;
    ExecuteExternalPageImportAction::run($preview('Second chunk'), $target, existingSession: $first->session, finalize: false);
    $latest = $first->session->rollbackReports()->latest('id')->firstOrFail();

    expect($original->refresh()->provenance)->toBe($provenance)
        ->and($latest->is($original))->toBeFalse()
        ->and($latest->created_models)->toHaveCount(2)
        ->and($latest->source_filename)->toBe('chunks.csv')
        ->and(RollbackProvenance::hasValidSignature((array) $latest->provenance, $latest->provenance_signature))->toBeTrue();
});

it('keeps an appended creation when an editor changes it within the captured timestamp', function (): void {
    $site = Site::factory()->create();
    $target = migrationAssistantExternalTarget($site, Layout::factory()->create(), Blueprint::factory()->page()->create());
    $preview = static fn (string $title): ExternalImportPreview => (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title'],
        rows: [['title' => $title]],
        suggestedTarget: 'page',
    ));
    $first = ExecuteExternalPageImportAction::run($preview('Initial chunk'), $target, finalize: false);
    $second = ExecuteExternalPageImportAction::run($preview('Appended chunk'), $target, existingSession: $first->session, finalize: false);
    $report = $second->session->rollbackReports()->latest('id')->firstOrFail();
    $page = Page::query()->withoutGlobalScopes()->findOrFail($second->report->createdPageIds[0]);
    $stamp = $page->getRawOriginal('updated_at');
    // Simulate a second write at the same database timestamp precision.
    $page->timestamps = false;
    $page->forceFill(['name' => 'Editorial work'])->save();
    expect($page->refresh()->getRawOriginal('updated_at'))->toBe($stamp);
    $actor = $this->authenticatedUser();
    $actor->givePermissionTo(Permission::findOrCreate('import-session.rollback', 'web'));
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->rejected)->toBeFalse()
        ->and(Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->exists())->toBeTrue()
        ->and(array_column($result->skipped, 'reason'))->toContain('edited_after_import');
});

it('adopts the address a page already has instead of restoring a second row for it', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->page()->create();
    $site = Site::factory()->create();
    $preview = (new ExternalImportPreviewBuilder)->build(new ExternalImportReadResult(
        sourceType: 'csv',
        columns: ['title', 'slug'],
        rows: [['title' => 'First address', 'slug' => 'first-address'], ['title' => 'Second address', 'slug' => 'second-address']],
        suggestedTarget: 'page',
    ));

    $result = ExecuteExternalPageImportAction::run($preview, migrationAssistantExternalTarget($site, $layout, $type));
    $pageIds = $result->report->createdPageIds;
    $rows = DB::table('page_urls')->whereIn('pageable_id', $pageIds)->where('pageable_type', (new Page)->getMorphClass())->whereNull('deleted_at');

    expect($result->report->errors)->toBe([])
        ->and($pageIds)->toHaveCount(2)
        ->and($rows->count())->toBe(2)
        ->and($rows->pluck('url')->sort()->values()->all())->toBe(['/first-address', '/second-address']);
});
