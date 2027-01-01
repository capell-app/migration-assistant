<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PageTree\PageTreePlaces;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\MigrationAssistant\Actions\AuthorizeInPlaceRollbackActorAction;
use Capell\MigrationAssistant\Actions\CreateDatabaseRollbackReportAction;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\InvalidateRollbackCachesAction;
use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Actions\RetryImportSessionAction;
use Capell\MigrationAssistant\Console\Commands\ExecuteMigrationAssistantRollbackCommand;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Data\RollbackExecutionResultData;
use Capell\MigrationAssistant\Data\SourceKeyImportResult;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackAudit;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Capell\MigrationAssistant\Support\PageTreeTurn;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\MigrationAssistant\Tests\Fixtures\FakeDatabaseImportExecutor;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Gate::before(static fn (): bool => true);
});

it('deletes an authorized signed import target and writes an audit record', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $report = migrationAssistantRollbackReport($page, $actor);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    $audit = ImportRollbackAudit::query()->sole();

    expect($result->matched)->toBe(1)
        ->and($result->deleted)->toBe(1)
        ->and($result->skipped)->toBe([])
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeFalse()
        ->and($audit->actor_id)->toBe($actor->getKey())
        ->and($audit->outcome)->toBe('completed')
        ->and($audit->deleted)->toBe(1);
});

it('fails closed when rollback provenance is tampered, including in dry runs', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $report = migrationAssistantRollbackReport($page, $actor);
    $provenance = $report->provenance ?? [];

    if (! is_array($provenance) || ! is_array($provenance['entries'] ?? null) || ! is_array($provenance['entries'][0] ?? null)) {
        throw new LogicException('Expected rollback provenance entries.');
    }

    $provenance['entries'][0]['id'] = 999999;

    $report->forceFill(['provenance' => $provenance])->saveQuietly();

    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor, dryRun: true);

    expect($result->matched)->toBe(0)
        ->and($result->deleted)->toBe(0)
        ->and($result->skipped)->toBe([[
            'type' => 'report',
            'id' => $report->getKey(),
            'reason' => 'invalid_provenance',
        ]])
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeTrue()
        ->and(ImportRollbackAudit::query()->sole()->outcome)->toBe('rejected');
});

it('ignores mutable legacy class and id report rows when choosing deletion targets', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $unrelatedUser = User::factory()->create();
    $report = migrationAssistantRollbackReport($page, $actor);

    $report->forceFill([
        'created_models' => [['class' => User::class, 'id' => $unrelatedUser->getKey()]],
    ])->saveQuietly();

    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);

    expect($result->deleted)->toBe(1)
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeFalse()
        ->and(User::query()->whereKey($unrelatedUser->getKey())->exists())->toBeTrue();
});

it('does not delete a signed target that has moved to another site', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $report = migrationAssistantRollbackReport($page, $actor);
    $otherSite = Site::factory()->create();

    Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->update(['site_id' => $otherSite->getKey()]);

    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);

    expect($result->matched)->toBe(1)
        ->and($result->deleted)->toBe(0)
        ->and($result->skipped)->toBe([[
            'type' => 'page',
            'id' => $page->getKey(),
            'reason' => 'cross_site',
        ]])
        ->and(Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('treats unchanged equal timestamps as rollback-safe and rejects edited targets', function (): void {
    $this->freezeTime();

    $actor = migrationAssistantRollbackActor();
    $safePage = Page::factory()->create();
    $safePage->forceFill(['updated_at' => $safePage->created_at])->saveQuietly();
    $safeReport = migrationAssistantRollbackReport($safePage->refresh(), $actor);

    $safeResult = ExecuteImportRollbackAction::run($safeReport, actor: $actor);

    $editedPage = Page::factory()->create();
    $editedReport = migrationAssistantRollbackReport($editedPage, $actor);
    $editedPage->forceFill(['updated_at' => now()->addSecond()])->saveQuietly();

    $editedResult = ExecuteImportRollbackAction::run($editedReport, actor: $actor);

    expect($safeResult->deleted)->toBe(1)
        ->and(Page::query()->whereKey($safePage->getKey())->exists())->toBeFalse()
        ->and($editedResult->deleted)->toBe(0)
        ->and($editedResult->skipped[0]['reason'] ?? null)->toBe('edited_after_import')
        ->and(Page::query()->whereKey($editedPage->getKey())->exists())->toBeTrue();
});

it('requires an actor with access to the target site before deleting signed import targets', function (): void {
    $page = Page::factory()->create();
    $report = migrationAssistantRollbackReport($page, migrationAssistantRollbackActor());
    $unauthorizedActor = User::factory()->create();
    $unauthorizedActor->givePermissionTo(MigrationAssistantPermission::ImportSessionRollback->value);

    $result = ExecuteImportRollbackAction::run($report, actor: $unauthorizedActor);

    expect($result->matched)->toBe(0)
        ->and($result->deleted)->toBe(0)
        ->and($result->rejected)->toBeTrue()
        ->and($result->skipped[0]['reason'] ?? null)->toBe('unauthorized')
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('requires explicit rollback authority even when the actor may delete the target model', function (): void {
    $actor = migrationAssistantRollbackActor(canRollback: false);
    $page = Page::factory()->create();
    $report = migrationAssistantRollbackReport($page, $actor);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->matched)->toBe(0)
        ->and($result->deleted)->toBe(0)
        ->and($result->rejected)->toBeTrue()
        ->and($result->skipped[0]['reason'] ?? null)->toBe('unauthorized')
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeTrue();
});

function migrationAssistantRollbackActor(bool $canRollback = true): User
{
    Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));

    if ($canRollback) {
        $actor->givePermissionTo(MigrationAssistantPermission::ImportSessionRollback->value);
    }

    return $actor;
}

function migrationAssistantRollbackReport(Page $page, User $actor): ImportRollbackReport
{
    $session = ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $actor->getKey(),
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed,
        'source_filename' => 'pages.zip',
        'executed_at' => now(),
    ]);

    return CreateImportRollbackReportAction::run($session, new ImportExecutionReport(
        pagesCreated: 1,
        pagesSkipped: 0,
        createdPageIds: [migrationAssistantRollbackModelKey($page)],
        errors: [],
    ));
}

function migrationAssistantRollbackModelKey(Model $model): int|string
{
    $key = $model->getKey();

    if (! is_int($key) && ! is_string($key)) {
        throw new LogicException('Expected a scalar model key.');
    }

    return $key;
}

it('restores an imported siteless user from an encrypted before-image', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create(['name' => 'Before']);
    $before = $target->getAttributes();
    $target->forceFill(['name' => 'Imported'])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [
        new DatabaseRollbackChange($target->fresh(), $before),
    ]);
    expect(DB::table('import_rollback_reports')->where('id', $report->id)->value('before_images'))->not->toContain('Before')
        ->and(data_get($report->summary, 'entities.user.updated'))->toBe(1);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($result->rejected)->toBeFalse()->and($result->restored)->toBe(1)->and($target->refresh()->name)->toBe('Before');
});

it('rejects tampered before-images and detects target edits even when timestamps do not change', function (string $tamper): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create(['name' => 'Before']);
    $before = $target->getAttributes();
    $target->forceFill(['name' => 'Imported'])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($target->fresh(), $before)]);
    if ($tamper === 'image') {
        $before['name'] = 'Tampered';
        $report->forceFill(['before_images' => [$before]])->saveQuietly();
    } else {
        DB::table($target->getTable())->where('id', $target->getKey())->update(['name' => 'Local edit']);
    }

    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);
    expect($result->skipped[0]['reason'])->toBe($tamper === 'image' ? 'invalid_provenance' : 'edited_after_import');
    expect($target->refresh()->name)->toBe($tamper === 'image' ? 'Imported' : 'Local edit');
})->with(['image', 'target']);

it('restores the source mapping with an updated target on rollback', function (): void {
    $actor = migrationAssistantRollbackActor();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'mapping-fixture', 'executed_at' => now(),
    ]);
    $importer = resolve(SourceKeyImporter::class);
    $apply = static function (User $user, array $row): User {
        if (! $user->exists) {
            $user->forceFill(User::factory()->make()->getAttributes());
        }

        $user->forceFill(['name' => $row['name']])->save();

        return $user->refresh();
    };
    $first = $importer->import($session, 'user', '1', ['name' => 'Before'], User::class, $apply);
    $changed = $importer->import($session, 'user', '1', ['name' => 'After'], User::class, $apply);
    $user = User::query()->findOrFail($first->targetId);
    $report = CreateDatabaseRollbackReportAction::run($session, [
        new DatabaseRollbackChange($user, $changed->beforeImage, $changed),
    ]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($result->skipped)->toBe([])->and($user->refresh()->name)->toBe('Before');
    $repeat = $importer->import($session, 'user', '1', ['name' => 'Before'], User::class, $apply);
    expect($repeat->outcome)->toBe('skipped');
});

it('rolls back created and updated database entities', function (string $entity, bool $updated): void {
    $actor = migrationAssistantRollbackActor();
    if ($entity === 'navigation') {
        (require __DIR__ . '/../../../../navigation/database/migrations/2026_05_10_190860_01_create_navigations_table.php')->up();
        (require __DIR__ . '/../../../../navigation/database/migrations/2026_11_14_000001_scope_navigation_key_uniqueness_to_active_menus.php')->up();
    }

    if ($entity === 'article') {
        app()->register(FrontendServiceProvider::class);
        (require __DIR__ . '/../../../../blog/database/migrations/2026_05_10_190842_01_create_articles_table.php')->up();
        (require __DIR__ . '/../../../../blog/database/migrations/2026_12_09_000001_add_author_id_to_articles_table.php')->up();
    }

    $model = match ($entity) {
        'user' => User::factory()->create(),
        'role' => Role::query()->create(['name' => 'imported-test-role', 'guard_name' => 'web']),
        'setting' => SettingsProperty::query()->create(['group' => 'test', 'name' => 'rollback', 'payload' => '"before"', 'locked' => false]),
        'navigation' => Navigation::factory()->create(),
        'media' => Media::factory()->model(Page::factory()->create())->create(),
        'article' => Article::withoutEvents(static fn () => Article::query()->create(['name' => 'Before', 'site_id' => Site::factory()->create()->getKey(), 'blueprint_id' => Blueprint::factory()->create()->getKey(), 'layout_id' => Layout::factory()->create()->getKey()])),
        default => throw new LogicException('Unknown entity.'),
    };
    $field = match ($entity) {
        'setting' => 'payload',
        default => 'name',
    };
    // Read the stored row first: a factory-built model lacks the columns the database defaults.
    $before = $updated ? $model->refresh()->getAttributes() : null;
    if ($updated) {
        $model->forceFill([$field => $entity === 'setting' ? '"after"' : 'After import'])->save();
        $model->refresh();
    }

    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [($updated ? new DatabaseRollbackChange($model, $before) : migrationAssistantCreatedChange($model, $session))]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($result->skipped)->toBe([]);
    $current = $model->newQueryWithoutScopes()->find($model->getKey());
    if ($updated) {
        expect($current)->not->toBeNull()->and($current->getAttributes()[$field])->toBe($before[$field]);
    } else {
        // What has a bin waits there. What has none stays.
        $hasBin = in_array($entity, ['navigation', 'media', 'article'], true);
        expect($current)->not->toBeNull()
            ->and(($current->getAttributes()['deleted_at'] ?? null) !== null)->toBe($hasBin)
            ->and($result->stays)->toBe($hasBin ? [] : [$entity => 1]);
    }
})->with(['user', 'role', 'setting', 'navigation', 'media', 'article'])->with([true, false]);

it('runs a fake database executor through preview, reruns, edit protection and rollback', function (): void {
    config(['database.connections.source_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $sourceDb = DB::connection('source_fixture');
    $sourceDb->getSchemaBuilder()->create('fake_import_rows', function (TableBlueprint $table): void {
        $table->id();
        $table->string('name');
    });
    try {
        $sourceDb->table('fake_import_rows')->insert(['id' => 1, 'name' => 'Original']);
        $source = DatabaseSourceManifest::preview('source_fixture', ['fake_import_rows'], 'fixture');
        resolve(RegisterDatabaseSourceLabelAction::class)->handle('fixture', 'source_fixture', false, false);
        $actor = migrationAssistantRollbackActor();
        $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Queued, 'source_environment' => 'fake-db', 'manifest' => $source->toArray()]);
        $executor = new FakeDatabaseImportExecutor;
        $executor->execute($session);
        expect($executor->outcome)->toBe('created');
        $executor->execute($session);
        expect($executor->outcome)->toBe('skipped');
        $sourceDb->table('fake_import_rows')->where('id', 1)->update(['name' => 'Changed']);
        $executor->execute($session);
        expect($executor->outcome)->toBe('updated');
        $target = User::query()->where('name', 'Changed')->firstOrFail();
        $target->forceFill(['name' => 'Local'])->save();
        $sourceDb->table('fake_import_rows')->where('id', 1)->update(['name' => 'Latest']);
        $executor->execute($session);
        expect($executor->outcome)->toBe('conflict')->and($target->refresh()->name)->toBe('Local');
        $executor->force = true;
        $executor->execute($session);
        expect($executor->outcome)->toBe('updated')->and($target->refresh()->name)->toBe('Latest');
        $report = $executor->report ?? throw new LogicException('Missing rollback report.');
        $result = ExecuteImportRollbackAction::run($report, actor: $actor);
        expect($result->skipped)->toBe([])->and($target->refresh()->name)->toBe('Local');
    } finally {
        $sourceDb->getSchemaBuilder()->dropIfExists('fake_import_rows');
    }
});

it('rejects siteless rollback for a non-global actor despite rollback permission', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture']);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($target, $session)]);
    $other = User::factory()->create();
    $other->givePermissionTo(MigrationAssistantPermission::ImportSessionRollback->value);

    $result = ExecuteImportRollbackAction::run($report, actor: $other);
    expect($result->rejected)->toBeTrue()->and($result->skipped[0]['reason'])->toBe('unauthorized')->and($target->fresh())->not->toBeNull();
});

it('does not roll back a target when a later import changed its source mapping', function (): void {
    $actor = migrationAssistantRollbackActor();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'mapping-conflict']);
    $importer = resolve(SourceKeyImporter::class);
    $apply = static function (User $user, array $row): User {
        if (! $user->exists) {
            $user->forceFill(User::factory()->make()->getAttributes());
        }

        $user->forceFill(['name' => $row['name']])->save();

        return $user->refresh();
    };
    $created = $importer->import($session, 'user', '1', ['name' => 'First'], User::class, $apply);
    $updated = $importer->import($session, 'user', '1', ['name' => 'Second'], User::class, $apply);
    $target = User::query()->findOrFail($created->targetId);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($target, $updated->beforeImage, $updated)]);
    DB::table('import_source_keys')->where('id', $created->mapping['id'] ?? throw new LogicException('Missing mapping.'))->update(['source_checksum' => str_repeat('a', 64)]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($result->skipped[0]['reason'])->toBe('mapping_changed')->and($target->fresh()?->name)->toBe('Second');
});

it('keeps database rollback evidence unresolved until rollback succeeds', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'retention-db']);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($target, $session)]);
    expect(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeTrue();
    ExecuteImportRollbackAction::run($report, actor: $actor);
    expect(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeFalse();
});

it('resumes a partially completed database rollback without repeating restored entries', function (): void {
    $actor = migrationAssistantRollbackActor();
    $first = User::factory()->create(['name' => 'Before first']);
    $second = User::factory()->create(['name' => 'Before second']);
    $beforeFirst = $first->getAttributes();
    $beforeSecond = $second->getAttributes();
    $first->forceFill(['name' => 'Imported first'])->save();
    $second->forceFill(['name' => 'Imported second'])->save();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'partial-db']);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($first, $beforeFirst), new DatabaseRollbackChange($second, $beforeSecond)]);
    $afterSecond = $second->fresh()->getAttributes();
    $second->forceFill(['name' => 'Local edit'])->save();
    $firstResult = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($firstResult->skipped[0]['reason'])->toBe('edited_after_import')->and($first->refresh()->name)->toBe('Before first');
    DB::table($second->getTable())->where('id', $second->getKey())->update($afterSecond);
    $secondResult = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);
    expect($secondResult->skipped)->toBe([])->and($second->refresh()->name)->toBe('Before second')
        ->and(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeFalse();
});

it('does not resolve rollback evidence when a model refuses to go to the bin', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = Page::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'refusal-db', 'executed_at' => now()]);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($target, $session)]);
    Page::deleting(static fn (Page $page): bool => $page->getKey() !== $target->getKey());
    try {
        expect(fn () => ExecuteImportRollbackAction::run($report, actor: $actor))->toThrow(UnexpectedValueException::class, 'could not be deleted');
        expect($target->fresh())->not->toBeNull()->and(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeTrue();
    } finally {
        Event::forget('eloquent.deleting: ' . Page::class);
    }
});

it('does not resolve rollback evidence when a model refuses restoration', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create(['name' => 'Before']);
    $before = $target->getAttributes();
    $target->forceFill(['name' => 'Imported'])->save();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'refusal-db']);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($target, $before)]);
    User::updating(static fn (User $user): bool => $user->getKey() !== $target->getKey());
    try {
        expect(fn () => ExecuteImportRollbackAction::run($report, actor: $actor))->toThrow(UnexpectedValueException::class, 'could not be restored');
        expect($target->fresh()->name)->toBe('Imported')->and(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeTrue();
    } finally {
        Event::forget('eloquent.updating: ' . User::class);
    }
});

it('rejects a database report with altered signed rollback progress', function (): void {
    $actor = migrationAssistantRollbackActor();
    $first = Page::factory()->create();
    $second = Page::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'tamper-db', 'executed_at' => now()]);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($first, $session), migrationAssistantCreatedChange($second, $session)]);
    $second->forceFill(['name' => 'Local'])->save();
    ExecuteImportRollbackAction::run($report, actor: $actor);
    $summary = $report->refresh()->summary;
    if (! is_array($summary) || ! is_array($summary['rollback_execution'] ?? null)) {
        throw new LogicException('Expected rollback progress.');
    }

    $summary['rollback_execution']['resolved_indices'] = [0, 1];
    $report->forceFill(['summary' => $summary])->saveQuietly();
    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);
    expect($result->rejected)->toBeTrue()->and($result->skipped[0]['reason'])->toBe('invalid_provenance')
        ->and(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeTrue();
});

it('refuses duplicate and unpersisted targets when making database rollback reports', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'invalid-db']);
    $change = migrationAssistantCreatedChange($target, $session);
    expect(fn () => CreateDatabaseRollbackReportAction::run($session, [$change, $change]))->toThrow(LogicException::class, 'Duplicate rollback target');
    expect(fn () => CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange(new User)]))->toThrow(LogicException::class, 'must exist');
    expect($session->rollbackReports()->count())->toBe(0);
});

it('previews database rollback without restoring a target or resolving evidence', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create(['name' => 'Before']);
    $before = $target->getAttributes();
    $target->forceFill(['name' => 'Imported'])->save();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'dry-run-db']);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($target, $before)]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    expect($result->matched)->toBe(1)->and($result->restored)->toBe(0)->and($target->refresh()->name)->toBe('Imported')
        ->and(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeTrue();
});

it('reports missing database rollback targets without treating them as restored', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create();
    $session = ImportSession::query()->create(['user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'missing-db']);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($target, $session)]);
    $target->delete();
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($result->skipped[0]['reason'])->toBe('missing')->and($result->restored)->toBe(0)
        ->and(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeFalse();
});

it('rejects an existing page without proof that the session created it', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create()->fresh();
    $session = ImportSession::query()->create(['user_id' => $actor->id, 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'unproven']);
    expect(fn () => CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($page)]))->toThrow(LogicException::class, 'created');
    expect($session->rollbackReports()->count())->toBe(0)->and($page->fresh())->not->toBeNull();
});

it('resolves missing database targets and clears their mapping for future imports', function (bool $updated): void {
    $actor = migrationAssistantRollbackActor();
    $session = ImportSession::query()->create(['user_id' => $actor->id, 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'source_environment' => 'missing-mapped']);
    $importer = resolve(SourceKeyImporter::class);
    $apply = static function (User $user, array $row): User {
        if (! $user->exists) {
            $user->forceFill(User::factory()->make()->getAttributes());
        }

        $user->forceFill(['name' => $row['name']])->save();

        return $user;
    };
    $created = $importer->import($session, 'user', '1', ['name' => 'First'], User::class, $apply);
    $change = $updated ? $importer->import($session, 'user', '1', ['name' => 'Second'], User::class, $apply) : $created;
    $target = User::query()->findOrFail($created->targetId);
    $mapping = $change->mapping ?? throw new LogicException('Missing mapping.');
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($target, $change->beforeImage, $change)]);
    $target->delete();
    ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    expect(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeTrue()
        ->and(DB::table('import_source_keys')->where('id', $mapping['id'])->exists())->toBeTrue();
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($result->skipped[0]['reason'])->toBe('missing')->and($result->restored)->toBe(0)
        ->and(RetryImportSessionAction::hasUnresolvedCreatedModels($session))->toBeFalse()
        ->and(DB::table('import_source_keys')->where('id', $mapping['id'])->exists())->toBeFalse();
    expect($importer->import($session, 'user', '1', ['name' => 'Again'], User::class, $apply)->outcome)->toBe('created');
})->with([false, true]);

it('uses configured optional rollback target classes', function (): void {
    config()->set('migration-assistant.rollback_targets', ['custom_user' => User::class]);
    $user = User::factory()->create();
    expect(RollbackProvenance::isAllowedType('custom_user'))->toBeTrue()
        ->and(RollbackProvenance::findEntryModel(['type' => 'custom_user', 'id' => $user->id])?->getKey())->toBe($user->id);
});

it('rolls back an imported Blog article through its default rollback target', function (): void {
    app()->register(FrontendServiceProvider::class);
    (require __DIR__ . '/../../../../blog/database/migrations/2026_05_10_190842_01_create_articles_table.php')->up();
    $actor = migrationAssistantRollbackActor();
    $article = Article::withoutEvents(static fn () => Article::query()->create(['name' => 'Imported', 'site_id' => Site::factory()->create()->getKey(), 'blueprint_id' => Blueprint::factory()->create()->getKey(), 'layout_id' => Layout::factory()->create()->getKey()]));
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);

    expect(RollbackProvenance::isAllowedType('article'))->toBeTrue()
        ->and(RollbackProvenance::findEntryModel(['type' => 'article', 'id' => $article->getKey()]))->toBeInstanceOf(Article::class);

    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($article, $session)]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->skipped)->toBe([])
        ->and(Article::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($article->getKey())->exists())->toBeTrue();
});

it('rolls back an imported Navigation menu through its default rollback target', function (): void {
    (require __DIR__ . '/../../../../navigation/database/migrations/2026_05_10_190860_01_create_navigations_table.php')->up();
    (require __DIR__ . '/../../../../navigation/database/migrations/2026_11_14_000001_scope_navigation_key_uniqueness_to_active_menus.php')->up();
    $actor = migrationAssistantRollbackActor();
    $navigation = Navigation::factory()->create();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);

    expect(RollbackProvenance::isAllowedType('navigation'))->toBeTrue()
        ->and(RollbackProvenance::findEntryModel(['type' => 'navigation', 'id' => $navigation->getKey()]))->toBeInstanceOf(Navigation::class);

    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($navigation, $session)]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->skipped)->toBe([])
        ->and(Navigation::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($navigation->getKey())->exists())->toBeTrue();
});

function migrationAssistantCreatedChange(Model $model, ImportSession $session): DatabaseRollbackChange
{
    $key = migrationAssistantRollbackModelKey($model);
    $checksum = str_repeat('a', 64);
    $id = DB::table('import_source_keys')->insertGetId([
        'site_scope' => 'global', 'source_environment' => $session->source_environment, 'entity_type' => 'fixture',
        'source_key_hash' => hash('sha256', (string) Str::uuid()), 'target_class' => $model::class,
        'target_id' => (string) $key, 'source_checksum' => $checksum, 'target_checksum' => $checksum,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $mapping = ['id' => $id, 'target_class' => $model::class, 'target_id' => (string) $key,
        'source_checksum' => $checksum, 'target_checksum' => $checksum,
        'previous_source_checksum' => null, 'previous_target_checksum' => null];

    return new DatabaseRollbackChange($model, null, new SourceKeyImportResult('created', $key, null, $mapping));
}

it('puts a created menu in the bin on rollback, where it does not block the same key', function (): void {
    $actor = migrationAssistantRollbackActor();
    (require __DIR__ . '/../../../../navigation/database/migrations/2026_05_10_190860_01_create_navigations_table.php')->up();
    (require __DIR__ . '/../../../../navigation/database/migrations/2026_11_14_000001_scope_navigation_key_uniqueness_to_active_menus.php')->up();
    $navigation = Navigation::factory()->create(['key' => 'main']);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($navigation, $session)]);

    ExecuteImportRollbackAction::run($report, actor: $actor);

    expect(Navigation::onlyTrashed()->where('key', 'main')->exists())->toBeTrue()
        ->and(Navigation::factory()->create([...$navigation->only(['site_id', 'language_id']), 'key' => 'main'])->exists)->toBeTrue();
});

it('journals created role assignments and keeps each grant for the operator on rollback', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $kept = Role::findOrCreate('kept-role');
    $imported = Role::findOrCreate('imported-role');
    $user->assignRole($kept);
    $user->assignRole($imported);

    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);

    $report = CreateDatabaseRollbackReportAction::run($session, [], [
        migrationAssistantRolePair($imported, $user),
    ]);

    expect(data_get($report->summary, 'entities.model_has_roles.created'))->toBe(1)
        ->and(data_get($report->summary, 'manual_instructions'))->toBe(1)
        ->and($report->manual_instructions)->toContain('stays in model_has_roles');
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    // A grant made again by hand is identical to the imported one, so the rollback never deletes a grant.
    expect($result->rejected)->toBeFalse()->and($result->deleted)->toBe(0)->and($result->manualInstructions)->toBe(1)
        ->and(array_column($result->skipped, 'reason'))->toBe(['grant_kept'])
        ->and($user->fresh()->roles->pluck('name')->all())->toContain('kept-role')->toContain('imported-role');

    // Once the operator removes it, nothing is left.
    $user->removeRole($imported);
    expect(ExecuteImportRollbackAction::run($report->refresh(), actor: $actor)->manualInstructions)->toBe(0);
});

it('rejects a role assignment entry that was altered after signing', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $role = Role::findOrCreate('imported-role');
    $user->assignRole($role);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [], [
        migrationAssistantRolePair($role, $user),
    ]);
    $provenance = $report->provenance;
    $entries = is_array($provenance) ? ($provenance['entries'] ?? null) : null;
    if (! is_array($provenance) || ! is_array($entries) || ! is_array($entries[0] ?? null)) {
        throw new LogicException('Expected rollback provenance entries.');
    }

    $entries[0]['role_id'] = 999;
    $provenance['entries'] = $entries;
    $report->forceFill(['provenance' => $provenance])->saveQuietly();

    expect(ExecuteImportRollbackAction::run($report->refresh(), actor: $actor)->rejected)->toBeTrue()
        ->and($user->fresh()->hasRole('imported-role'))->toBeTrue();
});

/** @return array{role_id: int|string, model_type: string, model_id: int|string} */
function migrationAssistantRolePair(Spatie\Permission\Contracts\Role $role, User $user): array
{
    return ['role_id' => migrationAssistantRollbackModelKey(Role::query()->where('name', $role->name)->firstOrFail()), 'model_type' => $user->getMorphClass(), 'model_id' => migrationAssistantRollbackModelKey($user)];
}

it('counts only the journalled team assignment of a role pair when permission teams are enabled', function (): void {
    $user = User::factory()->create();
    $role = Role::findOrCreate('team-role');
    Schema::dropIfExists('model_has_roles');
    Schema::create('model_has_roles', static function (TableBlueprint $table): void {
        $table->unsignedBigInteger('role_id');
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
        $table->unsignedBigInteger('team_id')->nullable();
    });
    $actor = migrationAssistantRollbackActor();
    config(['permission.teams' => true, 'permission.column_names.team_foreign_key' => 'team_id']);
    foreach ([1, 2] as $team) {
        DB::table('model_has_roles')->insert(['role_id' => $role->getKey(), 'model_type' => $user->getMorphClass(), 'model_id' => $user->getKey(), 'team_id' => $team]);
    }

    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [], [[...migrationAssistantRolePair($role, $user), 'team_id' => 1]]);
    expect($report->manual_instructions)->toContain('#' . $user->getKey() . ' (team 1) stays in model_has_roles');

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    DB::table('model_has_roles')->where('team_id', 2)->delete();

    // The other team's assignment is not the import's, so removing it leaves the journalled one still to review.
    expect($result->deleted)->toBe(0)->and($result->manualInstructions)->toBe(1)
        ->and(ExecuteImportRollbackAction::run($report->refresh(), actor: $actor)->manualInstructions)->toBe(1);
    DB::table('model_has_roles')->where('team_id', 1)->delete();
    expect(ExecuteImportRollbackAction::run($report->refresh(), actor: $actor)->manualInstructions)->toBe(0);
});

it('keeps a role grant made again by hand after the import and leaves it as a manual step', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $role = Role::findOrCreate('recreated-role');
    $user->assignRole($role);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [], [migrationAssistantRolePair($role, $user)]);
    // Revoked and granted again by hand: the row is identical to the one the import wrote.
    $user->removeRole($role);
    $user->assignRole($role);

    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--force' => true]))->toBe(ExecuteMigrationAssistantRollbackCommand::MANUAL_STEPS_REMAIN)
        ->and($user->fresh()?->hasRole('recreated-role'))->toBeTrue();
});

it('resets the permission cache even when a step after the commit fails', function (): void {
    $actor = migrationAssistantRollbackActor();
    Role::findOrCreate('imported-reviewer')->givePermissionTo(Permission::findOrCreate('rollback.fixture.reviewed'));
    $role = Role::query()->where('name', 'imported-reviewer')->sole();
    $before = $role->getAttributes();
    DB::table('roles')->where('id', $role->getKey())->update(['name' => 'renamed-by-import']);
    $role->refresh();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($role, $before)]);
    $registrar = resolve(PermissionRegistrar::class);
    $cachedRoles = static function () use ($registrar): array {
        $permission = $registrar->getPermissions(['name' => 'rollback.fixture.reviewed'])->first();

        return $permission instanceof Permission ? $permission->roles->pluck('name')->all() : [];
    };
    expect($cachedRoles())->toBe(['renamed-by-import']);
    // The action is final, so it cannot be mocked; `run()` resolves it from the container, so a stand-in replaces it.
    app()->instance(InvalidateRollbackCachesAction::class, new class
    {
        /** @param list<int> $siteIds */
        public function handle(array $siteIds, bool $everySite = false): int
        {
            throw new RuntimeException('The page cache store is down.');
        }
    });

    // The rollback has committed when the page cache step fails; the permission cache must not wait on it.
    expect(static fn (): RollbackExecutionResultData => Model::withoutEvents(static fn (): RollbackExecutionResultData => ExecuteImportRollbackAction::run($report, actor: $actor)))
        ->toThrow(RuntimeException::class, 'The page cache store is down.');
    expect($cachedRoles())->toBe(['imported-reviewer']);
});

it('flags a kept super administrator grant even when the role name is configured as null', function (): void {
    config(['capell.roles.super_admin' => null, 'filament-shield.super_admin.name' => null]);
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $role = Role::findOrCreate('super_admin');
    $user->assignRole($role);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);

    $report = CreateDatabaseRollbackReportAction::run($session, [], [migrationAssistantRolePair($role, $user)]);

    // The role holds no permission row, so only its name marks it; a null setting must fall back to `super_admin`.
    expect($report->manual_instructions)->toContain('Review this first: role ' . migrationAssistantRollbackModelKey(Role::query()->where('name', 'super_admin')->sole()) . ' (super_admin)');
});

it('looks a role up by its own key, so a role keyed by uuid is not flagged on a failed lookup', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    Role::findOrCreate('uuid-reader');
    Schema::table('roles', static function (TableBlueprint $table): void {
        $table->string('uuid')->nullable();
    });
    DB::table('roles')->where('name', 'uuid-reader')->update(['uuid' => 'role-uuid-reader']);
    $uuidRole = new class extends Role
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        public $incrementing = false;

        protected $primaryKey = 'uuid';

        protected $keyType = 'string';
    };
    config(['permission.models.role' => $uuidRole::class]);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);

    $report = CreateDatabaseRollbackReportAction::run($session, [], [['role_id' => 'role-uuid-reader', 'model_type' => $user->getMorphClass(), 'model_id' => migrationAssistantRollbackModelKey($user)]]);

    // A role holding no permission gives no admin access; looked up by `id`, it would be unreadable and flagged.
    expect($report->manual_instructions)->toContain('Role role-uuid-reader on ')->not->toContain('Review this first');
});

it('lists a kept grant that gives admin access before every other manual step', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $reader = Role::findOrCreate('plain-reader');
    $editor = Role::findOrCreate('content-editor');
    $editor->givePermissionTo(Permission::findOrCreate('ViewAny:Page'));

    $super = Role::query()->where('name', 'super_admin')->sole();
    [$superKey, $editorKey, $readerKey] = array_map(static fn (string $name): int|string => migrationAssistantRollbackModelKey(Role::query()->where('name', $name)->sole()), ['super_admin', 'content-editor', 'plain-reader']);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);

    $report = CreateDatabaseRollbackReportAction::run($session, [], [migrationAssistantRolePair($reader, $user), migrationAssistantRolePair($super, $user), migrationAssistantRolePair($editor, $user)], ['Restore the imported redirect by hand.']);
    // The general note and the heading come first, then one line per step.
    $steps = array_slice(explode("\n", $report->manual_instructions), 2);

    // The super administrator and a role holding an admin permission come before every other step, named as such.
    expect($steps)->toHaveCount(4)
        ->and($steps[0])->toStartWith('Review this first: role ' . $superKey . ' (super_admin) gives admin access')
        ->and($steps[1])->toStartWith('Review this first: role ' . $editorKey . ' (content-editor) gives admin access')
        ->and($steps[2])->toBe('Restore the imported redirect by hand.')
        ->and($steps[3])->toStartWith('Role ' . $readerKey . ' on ')
        ->and(data_get($report->summary, 'manual_instructions'))->toBe(4);
});

it('leaves a created row that a record it does not know names, and bins one that only the server names', function (string $names): void {
    $actor = migrationAssistantRollbackActor();
    (require __DIR__ . '/../../../../navigation/database/migrations/2026_05_10_190860_01_create_navigations_table.php')->up();
    (require __DIR__ . '/../../../../navigation/database/migrations/2026_11_14_000001_scope_navigation_key_uniqueness_to_active_menus.php')->up();
    Schema::dropIfExists($names);
    Schema::create($names, static function (TableBlueprint $table): void {
        $table->id();
        $table->string('owner_type');
        $table->unsignedBigInteger('owner_id');
    });
    $navigation = Navigation::factory()->create(['key' => 'referenced']);
    DB::table($names)->insert(['owner_type' => Navigation::class, 'owner_id' => $navigation->getKey()]);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($navigation, $session)]);

    ExecuteImportRollbackAction::run($report, actor: $actor);

    $isKnown = $names === 'metric_events';
    expect(Navigation::onlyTrashed()->whereKey($navigation->getKey())->exists())->toBe($isKnown)
        ->and(data_get($report->refresh()->summary, 'rollback_execution.soft_deleted.0.type'))->toBe($isKnown ? 'navigation' : null)
        ->and(data_get($report->summary, 'rollback_execution.skipped.0.reason'))->toBe($isKnown ? null : 'has_references:purge_probe');
})->with(['purge_probe', 'metric_events']);

/** @param  list<Model>  $created */
function migrationAssistantReportOfCreated(User $actor, array $created): ImportRollbackReport
{
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);

    return CreateDatabaseRollbackReportAction::run($session, array_map(static fn (Model $model): DatabaseRollbackChange => migrationAssistantCreatedChange($model, $session), $created));
}

/** The report as it was made before it named the columns it compares. */
function migrationAssistantReportWithoutColumns(ImportRollbackReport $report): void
{
    $provenance = (array) $report->provenance;
    $entries = [];
    foreach ((array) $provenance['entries'] as $entry) {
        $entry = (array) $entry;
        $model = RollbackProvenance::findEntryModel($entry);
        expect($entry)->toHaveKey('columns')->and($model)->not->toBeNull();
        unset($entry['columns']);
        $entry['after_hash'] = hash('sha256', json_encode($model?->getAttributes(), JSON_THROW_ON_ERROR));
        $entries[] = $entry;
    }

    $provenance['entries'] = $entries;
    $report->forceFill(['provenance' => $provenance, 'provenance_signature' => RollbackProvenance::sign($provenance)])->saveQuietly();
}

function migrationAssistantIsLive(Model $model): bool
{
    return $model->newQueryWithoutScopes()->whereKey($model->getKey())->when(in_array(SoftDeletes::class, class_uses_recursive($model), true), static fn (Builder $query): Builder => $query->whereNull('deleted_at'))->exists();
}

it('leaves a page that stays its words and its picture', function (string $change): void {
    // Bug caught: the page stayed because it had changed, and the undo still removed its unchanged words and picture.
    $actor = migrationAssistantRollbackActor();
    $older = Page::factory()->create();
    $page = Page::factory()->create();
    $translation = Translation::factory()->translatable($page)->create();
    $picture = Media::factory()->model($page)->create();
    Schema::table($page->getTable(), static fn (TableBlueprint $table) => $table->string('imported_too')->nullable());
    $report = migrationAssistantReportOfCreated($actor, [$page, $translation, $picture]);
    if ($change === 'renamed') {
        DB::table($page->getTable())->where('id', $page->getKey())->update(['name' => 'Renamed by an editor']);
    } elseif ($change === 'a column of the import is gone') {
        Schema::table($page->getTable(), static fn (TableBlueprint $table) => $table->dropColumn('imported_too'));
    } else {
        // An earlier report compares the numbers of the tree too, and a new page beneath an earlier one changes those.
        migrationAssistantReportWithoutColumns($report);
        Page::factory()->parent($older)->create();
    }

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->deleted)->toBe(0)
        ->and(array_count_values(array_column($result->skipped, 'reason')))->toBe(['edited_after_import' => 1, 'owner_kept' => 2])
        ->and(array_map(migrationAssistantIsLive(...), [$page, $translation, $picture]))->toBe([true, true, true]);
})->with(['renamed', 'a column of the import is gone', 'an earlier report, and another page placed before it']);

it('leaves a picture of the site that words which stay still show', function (bool $sameImport): void {
    // Bug caught: Voyager keeps pictures with the site, so nothing tied one to the page that stays, and its file was removed.
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $site = Site::query()->findOrFail($page->site_id);
    $words = Translation::factory()->translatable($page)->create();
    [$shown, $unused] = [Media::factory()->model($site)->create(), Media::factory()->model($site)->create()];
    DB::table($words->getTable())->where('id', $words->getKey())->update(['content' => '<p><img src="' . $shown->getUrl() . '" alt=""></p>']);
    $report = migrationAssistantReportOfCreated($actor, [$shown, $unused, ...($sameImport ? [$page, $words] : [])]);
    DB::table($page->getTable())->where('id', $page->getKey())->update(['name' => 'Renamed by an editor']);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->deleted)->toBe(1)
        ->and(array_column($result->skipped, 'reason'))->toContain('picture_in_use')
        ->and(array_map(migrationAssistantIsLive(...), [$page, $words, $shown, $unused]))->toBe([true, true, true, false]);
})->with(['pages and pictures in one import' => true, 'pictures imported on their own' => false]);

it('leaves a picture that a page in the bin still shows', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $words = Translation::factory()->translatable($page)->create();
    $picture = Media::factory()->model(Site::query()->findOrFail($page->site_id))->create();
    DB::table($words->getTable())->where('id', $words->getKey())->update(['content' => '<p><img src="' . $picture->getUrl() . '" alt=""></p>']);
    $report = migrationAssistantReportOfCreated($actor, [$picture, $page, $words]);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    // This report does not name the address of the page, so the page goes to the bin and can come back.
    expect(array_column($result->skipped, 'reason'))->toBe(['picture_in_use'])
        ->and(array_map(migrationAssistantIsLive(...), [$page, $words, $picture]))->toBe([false, false, true])
        ->and(Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->exists())->toBeTrue();
});

it('does not take a page out of the bin for good with the imported page above it', function (): void {
    // Bug caught: removing the page above for good removed the page somebody had put in the bin as well.
    $actor = migrationAssistantRollbackActor();
    // A record in the activity log would keep the page from being removed for good.
    $imported = activity()->withoutLogs(static fn (): Page => Page::factory()->create());
    throw_unless($imported instanceof Page, LogicException::class);
    $report = migrationAssistantReportOfCreated($actor, [$imported]);
    $binned = Page::factory()->parent($imported)->create();
    $binned->delete();

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->deleted)->toBe(1)
        ->and(migrationAssistantIsLive($imported))->toBeFalse()
        ->and(Page::query()->withoutGlobalScopes()->whereKey([$imported->getKey(), $binned->getKey()])->count())->toBe(2);
});

it('undoes a page that only other changes touched', function (string $change): void {
    // Bug caught: another page before it, or an update that adds a column, made every imported page count as edited.
    $actor = migrationAssistantRollbackActor();
    $older = Page::factory()->create();
    $parent = Page::factory()->create();
    $child = Page::factory()->parent($parent)->create();
    $translation = Translation::factory()->translatable($child)->create();
    $before = DB::table($child->getTable())->where('id', $child->getKey())->value('_lft');
    $report = migrationAssistantReportOfCreated($actor, [$parent, $child, $translation]);
    if ($change === 'a page placed before it') {
        Page::factory()->parent($older)->create();
        expect(DB::table($child->getTable())->where('id', $child->getKey())->value('_lft'))->not->toBe($before);
    } else {
        Schema::table($child->getTable(), static fn (TableBlueprint $table) => $table->string('added_later')->default('new'));
    }

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->skipped)->toBe([])
        ->and($result->deleted)->toBe(3)
        ->and(array_map(migrationAssistantIsLive(...), [$parent, $child, $translation, $older]))->toBe([false, false, false, true]);
})->with(['a page placed before it', 'a column added by an update']);

it('keeps the pages above one that stays, and undoes the others', function (string $below): void {
    // Bug caught: undoing the page above removed the page beneath it as well, for good.
    $actor = migrationAssistantRollbackActor();
    $top = Page::factory()->create();
    $middle = Page::factory()->parent($top)->create();
    $words = Translation::factory()->translatable($top)->create();
    $other = Page::factory()->create();
    $lowest = Page::factory()->parent($middle)->create();
    $created = [$top, $middle, $words, $other, ...($below === 'imported and edited' ? [$lowest] : [])];
    $report = migrationAssistantReportOfCreated($actor, $created);
    if ($below === 'imported and edited') {
        DB::table($lowest->getTable())->where('id', $lowest->getKey())->update(['name' => 'Renamed by an editor']);
    }

    $foretold = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect(array_map(migrationAssistantIsLive(...), [$top, $middle, $words, $lowest]))->toBe([true, true, true, true])
        ->and(migrationAssistantIsLive($other))->toBeFalse()
        ->and($result->deleted)->toBe(1)
        ->and(array_count_values(array_column($result->skipped, 'reason')))->toEqualCanonicalizing([...($below === 'imported and edited' ? ['edited_after_import' => 1] : []), 'page_beneath_kept' => 2, 'owner_kept' => 1])
        ->and($foretold->skipped)->toBe($result->skipped);
})->with(['imported and edited', 'added by an editor']);

it('undoes an ordinary import of pages beneath each other, whichever of them it created first', function (bool $childFirst): void {
    $actor = migrationAssistantRollbackActor();
    $parent = Page::factory()->create();
    $child = Page::factory()->create();
    $child->forceFill(['parent_id' => $parent->getKey()])->save();
    $ids = array_map(static fn (Page $page): int => (int) $page->id, $childFirst ? [$child, $parent] : [$parent, $child]);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_filename' => 'pages.zip', 'executed_at' => now(),
    ]);
    $report = CreateImportRollbackReportAction::run($session, new ImportExecutionReport(pagesCreated: 2, pagesSkipped: 0, createdPageIds: $ids, errors: []));

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->skipped)->toBe([])
        ->and($result->deleted)->toBe(2)
        ->and(array_map(migrationAssistantIsLive(...), [$parent, $child]))->toBe([false, false]);
})->with(['parent first' => false, 'child first' => true]);

it("puts an updated page back as it was without giving it another page's place", function (bool $moved): void {
    // Bug caught: with the tree left out of the comparison, the old numbers would be written over those of another page.
    $actor = migrationAssistantRollbackActor();
    $first = Page::factory()->create();
    $second = Page::factory()->create(['name' => 'Before']);
    $before = (array) DB::table($second->getTable())->where('id', $second->getKey())->first();
    $second->forceFill(['name' => 'Imported', ...($moved ? ['parent_id' => $first->getKey()] : [])])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($second, $before)]);
    Page::factory()->parent($first)->create();

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    $now = Page::query()->withoutGlobalScopes()->whereKey($second->getKey())->firstOrFail();

    expect($result->restored)->toBe(1)
        ->and($now->name)->toBe('Before')
        ->and($now->parent_id)->toBeNull()
        ->and(PageTreePlaces::read(DB::connection())->health()->isSound())->toBeTrue();
})->with(['same parent' => false, 'moved by the import' => true]);

it('leaves a page where it is when the parent it had is in the bin', function (): void {
    $actor = migrationAssistantRollbackActor();
    $old = Page::factory()->create();
    $new = Page::factory()->create(['site_id' => $old->site_id]);
    $page = Page::factory()->parent($old)->create(['name' => 'Before', 'site_id' => $old->site_id]);
    $before = (array) DB::table($page->getTable())->where('id', $page->getKey())->first();
    $page->forceFill(['name' => 'Imported', 'parent_id' => $new->getKey()])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($page, $before)]);
    $old->refresh()->delete();

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    $now = Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->firstOrFail();

    expect($result->restored)->toBe(1)
        ->and($now->name)->toBe('Before')
        ->and((int) $now->parent_id)->toBe((int) $new->id)
        ->and(PageTreePlaces::read(DB::connection())->health()->isSound())->toBeTrue();
});

it('marks the cached URLs of the rolled-back site stale', function (): void {
    $actor = migrationAssistantRollbackActor();
    CapellCore::registerPackage('capell-app/html-cache');
    CapellCore::getPackage('capell-app/html-cache')->installed = true;
    foreach (['2026_05_10_190854_01_create_cached_model_urls_table.php', '2026_05_14_000001_create_stale_cached_urls_table.php', '2026_06_07_000001_add_telemetry_to_cached_model_urls_table.php'] as $migration) {
        (require __DIR__ . '/../../../../html-cache/database/migrations/' . $migration)->up();
    }

    $page = Page::factory()->create();
    $other = Site::factory()->create();
    foreach ([$page->site_id, $other->id] as $siteId) {
        DB::table('cached_model_urls')->insert(['url' => '/c-' . $siteId, 'url_hash' => hash('sha256', '/c-' . $siteId), 'path' => '/c-' . $siteId, 'site_id' => $siteId, 'cacheable_type' => $page->getMorphClass(), 'cacheable_id' => $page->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    $report = migrationAssistantRollbackReport($page, $actor);

    ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    expect(DB::table('stale_cached_urls')->count())->toBe(0);
    ExecuteImportRollbackAction::run($report, actor: $actor);

    expect(DB::table('stale_cached_urls')->where('site_id', $page->site_id)->where('reason', 'import_rollback')->count())->toBe(1)
        ->and(DB::table('stale_cached_urls')->where('site_id', $other->id)->count())->toBe(0);
});

it('marks every cached site stale when a rollback puts a global setting back', function (): void {
    $actor = migrationAssistantRollbackActor();
    CapellCore::registerPackage('capell-app/html-cache');
    CapellCore::getPackage('capell-app/html-cache')->installed = true;
    foreach (['2026_05_10_190854_01_create_cached_model_urls_table.php', '2026_05_14_000001_create_stale_cached_urls_table.php', '2026_06_07_000001_add_telemetry_to_cached_model_urls_table.php'] as $migration) {
        (require __DIR__ . '/../../../../html-cache/database/migrations/' . $migration)->up();
    }

    $page = Page::factory()->create();
    $other = Site::factory()->create();
    foreach ([$page->site_id, $other->id] as $siteId) {
        DB::table('cached_model_urls')->insert(['url' => '/c-' . $siteId, 'url_hash' => hash('sha256', '/c-' . $siteId), 'path' => '/c-' . $siteId, 'site_id' => $siteId, 'cacheable_type' => $page->getMorphClass(), 'cacheable_id' => $page->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    // A URL cached without a site still renders the global setting.
    DB::table('cached_model_urls')->insert(['url' => '/c-global', 'url_hash' => hash('sha256', '/c-global'), 'path' => '/c-global', 'site_id' => null, 'cacheable_type' => $page->getMorphClass(), 'cacheable_id' => $page->id, 'created_at' => now(), 'updated_at' => now()]);
    $setting = SettingsProperty::query()->create(['group' => 'test', 'name' => 'global_rollback', 'payload' => '"before"', 'locked' => false])->refresh();
    $before = $setting->getAttributes();
    $setting->forceFill(['payload' => '"imported"'])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($setting->refresh(), $before)]);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->restored)->toBe(1)
        ->and(data_get($report->refresh()->provenance, 'entries.0.site_id'))->toBeNull()
        ->and(DB::table('stale_cached_urls')->where('site_id', $page->site_id)->where('reason', 'import_rollback')->count())->toBe(1)
        ->and(DB::table('stale_cached_urls')->where('site_id', $other->id)->where('reason', 'import_rollback')->count())->toBe(1)
        ->and(DB::table('stale_cached_urls')->whereNull('site_id')->where('url', '/c-global')->where('reason', 'import_rollback')->count())->toBe(1);
});

it('keeps the files of pictures that go to the bin', function (): void {
    $actor = migrationAssistantRollbackActor();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $first = Media::factory()->model(Page::factory()->create())->create();
    $second = Media::factory()->model(Page::factory()->create())->create();
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($first, $session), migrationAssistantCreatedChange($second, $session)]);
    $filesystem = Mockery::mock(Filesystem::class);
    $filesystem->shouldNotReceive('removeAllFiles');

    app()->instance(Filesystem::class, $filesystem);

    // As in a signed in-place rollback, no model events fire.
    $result = Model::withoutEvents(static fn (): RollbackExecutionResultData => ExecuteImportRollbackAction::run($report, actor: $actor));

    expect($result->deleted)->toBe(2)
        ->and(Media::query()->withoutGlobalScopes()->onlyTrashed()->whereKey([$first->getKey(), $second->getKey()])->count())->toBe(2);
});

it('reports a failed deletion while recovering the other recorded creations', function (): void {
    $actor = migrationAssistantRollbackActor();
    $kept = Page::factory()->create();
    $removed = activity()->withoutLogs(static fn (): Page => Page::factory()->create());
    throw_unless($removed instanceof Page, LogicException::class);
    $session = ImportSession::query()->create([
        'uuid' => (string) Str::uuid(), 'user_id' => $actor->getKey(),
        'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed,
    ]);
    $report = CreateImportRollbackReportAction::run($session, new ImportExecutionReport(
        pagesCreated: 2,
        pagesSkipped: 0,
        createdPageIds: [$kept->id, $removed->id],
        errors: [],
    ));
    Page::deleting(static function (Page $page) use ($kept): void {
        if ($page->is($kept)) {
            throw new RuntimeException('Deletion refused.');
        }
    });

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->deleted)->toBe(1)
        ->and(array_column($result->skipped, 'reason'))->toContain('delete_failed')
        ->and(Page::query()->withoutGlobalScopes()->whereKey($kept->getKey())->exists())->toBeTrue()
        ->and(Page::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($removed->getKey())->exists())->toBeTrue();
    $exit = Artisan::call('migration-assistant:rollback-execute', [
        'session' => $session->uuid, '--actor' => $actor->getKey(), '--json' => true,
        '--force' => true,
    ]);
    expect($exit)->toBe(1);
});

/**
 * A source key row as an in-place importer writes it, with the mapping shape a rollback entry carries.
 *
 * @return array{id: int, target_class: string, target_id: string, source_checksum: string, target_checksum: string, previous_source_checksum: null, previous_target_checksum: null}
 */
function migrationAssistantInsertedMapping(ImportSession $session, string $entity, string $targetClass, string $targetId): array
{
    $mapping = ['target_class' => $targetClass, 'target_id' => $targetId, 'source_checksum' => hash('sha256', 'source:' . $targetId), 'target_checksum' => hash('sha256', 'target:' . $targetId)];
    $id = DB::table('import_source_keys')->insertGetId([
        'site_scope' => 'global', 'source_environment' => $session->source_environment, 'entity_type' => $entity,
        'source_key_hash' => hash('sha256', $entity . ':' . $targetId), ...$mapping, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['id' => $id, ...$mapping, 'previous_source_checksum' => null, 'previous_target_checksum' => null];
}

it('keeps a journalled role grant and the source mapping it was imported under', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $role = Role::findOrCreate('imported-super-role');
    $user->assignRole($role);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $pair = migrationAssistantRolePair($role, $user);
    $mapping = migrationAssistantInsertedMapping($session, 'user_role', 'ImportedRoleAssignment', json_encode($pair, JSON_THROW_ON_ERROR));

    $report = CreateDatabaseRollbackReportAction::run($session, [], [[...$pair, 'mapping' => $mapping]]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    // The grant stays for the operator, who may have made it again by hand, and the same import finds it by its mapping.
    expect($result->rejected)->toBeFalse()->and($result->deleted)->toBe(0)->and($result->manualInstructions)->toBe(1)
        ->and($user->fresh()?->hasRole('imported-super-role'))->toBeTrue()
        ->and(DB::table('import_source_keys')->where('id', $mapping['id'])->exists())->toBeTrue();
});

it('keeps a role assignment whose source mapping changed after the import', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $role = Role::findOrCreate('remapped-role');
    $user->assignRole($role);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $pair = migrationAssistantRolePair($role, $user);
    $mapping = migrationAssistantInsertedMapping($session, 'user_role', 'ImportedRoleAssignment', json_encode($pair, JSON_THROW_ON_ERROR));
    $report = CreateDatabaseRollbackReportAction::run($session, [], [[...$pair, 'mapping' => $mapping]]);
    DB::table('import_source_keys')->where('id', $mapping['id'])->update(['source_checksum' => hash('sha256', 'a later import')]);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->deleted)->toBe(0)->and($result->skipped[0]['reason'] ?? null)->toBe('mapping_changed')
        ->and($user->fresh()?->hasRole('remapped-role'))->toBeTrue();
});

it('refuses a role assignment mapping that belongs to another session scope', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $role = Role::findOrCreate('foreign-mapped-role');
    $user->assignRole($role);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $pair = migrationAssistantRolePair($role, $user);
    $mapping = migrationAssistantInsertedMapping($session, 'user_role', 'ImportedRoleAssignment', json_encode($pair, JSON_THROW_ON_ERROR));
    DB::table('import_source_keys')->where('id', $mapping['id'])->update(['source_environment' => 'another-source']);

    expect(fn (): ImportRollbackReport => CreateDatabaseRollbackReportAction::run($session, [], [[...$pair, 'mapping' => $mapping]]))
        ->toThrow(LogicException::class, 'does not match the session');
});

it('restores an adopted row from its before-image and removes the mapping the adoption created', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create(['name' => 'Migration default']);
    $before = $target->getAttributes();
    $target->forceFill(['name' => 'Imported'])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $key = migrationAssistantRollbackModelKey($target);
    // An adoption takes over a row that already existed, so its mapping has no previous checksums to restore.
    $mapping = migrationAssistantInsertedMapping($session, 'adopted_setting', User::class, (string) $key);
    $adopted = new SourceKeyImportResult('updated', $key, $before, $mapping);

    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($target->fresh(), $before, $adopted)]);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->rejected)->toBeFalse()->and($result->restored)->toBe(1)->and($result->skipped)->toBe([])
        ->and($target->refresh()->name)->toBe('Migration default')
        ->and(DB::table('import_source_keys')->where('id', $mapping['id'])->exists())->toBeFalse();
});

it('rejects an updated entry whose mapping names only one previous checksum', function (): void {
    $actor = migrationAssistantRollbackActor();
    $target = User::factory()->create(['name' => 'Before']);
    $before = $target->getAttributes();
    $target->forceFill(['name' => 'Imported'])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $key = migrationAssistantRollbackModelKey($target);
    $mapping = array_replace(migrationAssistantInsertedMapping($session, 'user', User::class, (string) $key), ['previous_source_checksum' => hash('sha256', 'half')]);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($target->fresh(), $before, new SourceKeyImportResult('updated', $key, $before, $mapping))]);

    expect(ExecuteImportRollbackAction::run($report, actor: $actor)->rejected)->toBeTrue()
        ->and($target->refresh()->name)->toBe('Imported');
});

it('lists what stays for lack of a bin, by number and kind, before and after the undo', function (string $locale, string $records, string $where): void {
    app()->setLocale($locale);
    $actor = migrationAssistantRollbackActor();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $setting = static fn (string $name): SettingsProperty => SettingsProperty::query()->create(['group' => 'test', 'name' => $name, 'payload' => '"imported"', 'locked' => false]);
    CreateDatabaseRollbackReportAction::run($session, array_map(
        static fn (Model $model): DatabaseRollbackChange => migrationAssistantCreatedChange($model, $session),
        [User::factory()->create(), Role::query()->create(['name' => 'imported', 'guard_name' => 'web']), $setting('one'), $setting('two')],
    ));
    $undo = static function (string $option) use ($session, $actor): array {
        $exit = Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), $option => true]);

        return [$exit, (string) preg_replace('/\s+/', ' ', Artisan::output())];
    };

    [$tried, $plan] = $undo('--dry-run');
    [$done, $result] = $undo('--force');

    // The import is not fully undone while these are there, so a script must not read the run as done.
    expect([$tried, $done])->toBe([0, ExecuteMigrationAssistantRollbackCommand::MANUAL_STEPS_REMAIN])
        ->and($plan)->toContain($records, $where)
        ->and($result)->toContain($records, $where);
})->with([
    ['en', 'These stay, because they cannot be brought back: 2 settings, 1 role, 1 person.', 'Roles: remove them in the admin under Roles.'],
    ['de', 'Diese Datensätze bleiben, weil sie sich nicht zurückholen ließen: 2 Einstellungen, 1 Rolle, 1 Person.', 'Rollen: Entfernen Sie sie in der Verwaltung unter „Rollen“.'],
]);

it('reports how many manual instructions a rollback leaves, in the result and the JSON output', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($page, $session)], [], [
        'Remove the permission row {"role_id":1,"permission_id":2} from role_has_permissions.',
        'Remove the permission row {"role_id":1,"permission_id":3} from role_has_permissions.',
    ]);

    expect(data_get($report->summary, 'manual_instructions'))->toBe(2)
        ->and((string) $report->manual_instructions)->toContain('"permission_id":3');

    $dryRun = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    expect($dryRun->manualInstructions)->toBe(2);

    // A rollback that removed every row it could still leaves the operator steps, so `rejected: false` is not "complete".
    $exit = Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--json' => true, '--force' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    // The import is not fully reversed, so a script checking only for success must not read the run as done.
    expect($exit)->toBe(ExecuteMigrationAssistantRollbackCommand::MANUAL_STEPS_REMAIN)
        ->and(data_get($output, 'rejected'))->toBeFalse()
        ->and(data_get($output, 'deleted'))->toBe(1)
        ->and(data_get($output, 'manualInstructions'))->toBe(2);
});

it('reports no manual instructions for a report that has none', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $report = migrationAssistantRollbackReport($page, $actor);

    expect(ExecuteImportRollbackAction::run($report, actor: $actor)->manualInstructions)->toBe(0);
});

it('warns an operator reading the command output that manual steps remain after the rollback', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($page, $session)], [], ['Remove the permission row by hand.']);

    // A dry run changes nothing, so it succeeds; the real run leaves the step and says so in its exit code.
    expect(Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--dry-run' => true]))->toBe(0);

    $exit = Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => $actor->getKey(), '--force' => true]);

    expect($exit)->toBe(ExecuteMigrationAssistantRollbackCommand::MANUAL_STEPS_REMAIN)
        // The warning wraps at the terminal width, which differs between a local shell and a CI lane, so compare the words rather than the line breaks.
        ->and(preg_replace('/\s+/', ' ', Artisan::output()))->toContain('the rollback cannot undo: 1. Undo them by hand');
});

it('refuses a role assignment whose mapping names a different assignment', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $other = User::factory()->create();
    $role = Role::findOrCreate('mismatched-role');
    $user->assignRole($role);
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    // The mapping was imported for another user's assignment, so signing it with this pair would remove the wrong source key.
    $mapping = migrationAssistantInsertedMapping($session, 'user_role', 'ImportedRoleAssignment', json_encode(migrationAssistantRolePair($role, $other), JSON_THROW_ON_ERROR));

    expect(fn (): ImportRollbackReport => CreateDatabaseRollbackReportAction::run($session, [], [[...migrationAssistantRolePair($role, $user), 'mapping' => $mapping]]))
        ->toThrow(LogicException::class, 'does not match the assignment');
});

it('recounts at rollback the manual steps whose rows are still there', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    $role = Role::query()->create(['name' => 'manual-recount', 'guard_name' => 'web']);
    $kept = Permission::query()->create(['name' => 'manual.kept', 'guard_name' => 'web']);
    $removed = Permission::query()->create(['name' => 'manual.removed', 'guard_name' => 'web']);
    $role->givePermissionTo([$kept, $removed]);
    $table = config()->string('permission.table_names.role_has_permissions');
    $step = static fn (Permission $permission): array => ['instruction' => 'Remove ' . $permission->name . ' from the role.', 'table' => $table, 'row' => ['role_id' => migrationAssistantRollbackModelKey($role), 'permission_id' => migrationAssistantRollbackModelKey($permission)]];
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($page, $session)], [], [$step($kept), $step($removed), 'A step that names no row.']);
    expect(data_get($report->summary, 'manual_instructions'))->toBe(3);

    // A row removed after the report was written, by an operator or by a cascade from the rollback's own deletions, no
    // longer needs a manual step; a step that names no row always does.
    $role->revokePermissionTo($removed);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->rejected)->toBeFalse()
        ->and($result->manualInstructions)->toBe(2)
        ->and(data_get($report->refresh()->summary, 'rollback_execution.manual_remaining'))->toBe(2);
});

it('counts a manual step whose table was dropped after the import instead of aborting the rollback', function (): void {
    $actor = migrationAssistantRollbackActor();
    $page = Page::factory()->create();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'fixture', 'executed_at' => now(),
    ]);
    Schema::create('manual_step_dropped', static function (TableBlueprint $table): void {
        $table->id();
    });
    $report = CreateDatabaseRollbackReportAction::run($session, [migrationAssistantCreatedChange($page, $session)], [], [['instruction' => 'Remove the row.', 'table' => 'manual_step_dropped', 'row' => ['id' => 1]]]);
    Schema::drop('manual_step_dropped');

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->rejected)->toBeFalse()
        ->and($result->deleted)->toBe(1)
        ->and($result->manualInstructions)->toBe(1)
        ->and(Page::query()->whereKey($page->getKey())->exists())->toBeFalse();
});

/** @param array<class-string<Model>, string> $targets */
function migrationAssistantInPlaceSession(User $actor, array $targets, string $executionMode): ImportSession
{
    // A settings plan may only read its source settings table; a dedicated plan reads the tables it names.
    $source = $executionMode === 'dedicated-process' ? 'in_place_guard_source' : 'settings';
    if (! Schema::hasTable($source)) {
        Schema::create($source, static function (TableBlueprint $table): void {
            $table->id();
        });
    }

    $connection = DB::getDefaultConnection();
    // As an import records it: one that writes pages also plans the table in which Core takes turns.
    $turns = PageTreeTurn::table(array_keys($targets));
    $plan = new DatabaseImportWritePlan($connection, $connection, $connection, [DB::connection()->getTablePrefix() . $source], $targets, ['local' => 'local', ...($turns === null ? [] : [$turns => DB::connection()->getTablePrefix() . $turns])], [$source], ['database.default'], str_repeat('0', 64), $executionMode);

    return ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Completed,
        'source_environment' => 'fixture', 'executed_at' => now(),
        'manifest' => DatabaseSourceManifest::preview($connection, [$source], 'in-place-guard', $plan)->toArray(),
    ]);
}

it('refuses to journal an in-place role assignment unless its table is a planned target of a dedicated process', function (): void {
    $actor = migrationAssistantRollbackActor();
    $role = Role::findOrCreate('in-place-journal-guard');
    $prefix = DB::connection()->getTablePrefix();
    $roleTable = $prefix . RollbackProvenance::rolePairColumns()['table'];

    // A dedicated plan that never planned the role table, and a settings plan that did: neither may sign the assignment.
    foreach ([['dedicated-process', [Page::class => $prefix . 'pages']], ['explicit-profiles', [User::class => $roleTable]]] as [$mode, $targets]) {
        $user = User::factory()->create();
        $user->assignRole($role);
        $session = migrationAssistantInPlaceSession($actor, $targets, $mode);
        $mapping = migrationAssistantInsertedMapping($session, 'user_role', User::class, json_encode(migrationAssistantRolePair($role, $user), JSON_THROW_ON_ERROR));

        expect(fn (): ImportRollbackReport => CreateDatabaseRollbackReportAction::run($session, [], [[...migrationAssistantRolePair($role, $user), 'mapping' => $mapping]]))
            ->toThrow(LogicException::class, 'can only be journalled when their table is a planned target of a dedicated process');
    }
});

it('refuses to remove a signed in-place role assignment whose table is outside the plan', function (): void {
    $actor = migrationAssistantRollbackActor();
    $user = User::factory()->create();
    $role = Role::findOrCreate('in-place-execute-guard');
    $user->assignRole($role);
    $session = migrationAssistantInPlaceSession($actor, [Page::class => DB::connection()->getTablePrefix() . 'pages'], 'dedicated-process');
    $pair = migrationAssistantRolePair($role, $user);
    $mapping = migrationAssistantInsertedMapping($session, 'user_role', User::class, json_encode($pair, JSON_THROW_ON_ERROR));
    // Signed directly: the report action already refuses this plan, so only the executor's own check stands here.
    $uuid = (string) Str::uuid();
    $provenance = [
        'version' => 2, 'report_uuid' => $uuid, 'session_uuid' => $session->uuid, 'session_user_id' => $session->user_id,
        'executed_at' => now()->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
        'entries' => [RollbackProvenance::rolePairEntry($pair['role_id'], $pair['model_type'], $pair['model_id'], null, $mapping)],
        'write_plan' => data_get($session->manifest, 'write_plan'),
    ];
    $report = new ImportRollbackReport(['uuid' => $uuid, 'import_session_id' => $session->getKey(), 'user_id' => $session->user_id, 'created_models' => [], 'summary' => [], 'manual_instructions' => '', 'executed_at' => now()]);
    $report->forceFill(['before_images' => [null], 'provenance' => $provenance, 'provenance_signature' => RollbackProvenance::sign($provenance)])->save();
    // SQLite cannot prove a restricted MariaDB writer, so the guard and the in-place actor check pass straight through.
    app()->instance(DatabaseImportWriteGuard::class, new class
    {
        public function handle(DatabaseImportWritePlan $plan, Closure $callback): mixed
        {
            return $callback();
        }
    });
    app()->instance(AuthorizeInPlaceRollbackActorAction::class, new class
    {
        public function handle(string $reader, Model $actor): bool
        {
            return true;
        }
    });

    expect(fn (): RollbackExecutionResultData => ExecuteImportRollbackAction::run($report, actor: $actor))
        ->toThrow(ImportRefusedException::class, 'outside its original target plan')
        ->and($user->fresh()?->hasRole($role))->toBeTrue();
});

it('says why an undo was refused without the name of a class', function (string $locale, string $kind): void {
    app()->setLocale($locale);
    $actor = migrationAssistantRollbackActor();
    $report = migrationAssistantRollbackReport(Page::factory()->create(), $actor);
    $refusal = $kind === 'busy'
        ? new PageTreeBusyException
        : InPlaceDatabaseRefusalReason::Privilege->exception((string) __('migration-assistant::commands.in_place.writer_lacks', ['rights' => 'INSERT']));
    // The action is final, so a stand-in replaces it in the container.
    app()->instance(ExecuteImportRollbackAction::class, new readonly class($refusal)
    {
        public function __construct(private ImportRefusedException|PageTreeBusyException $refusal) {}

        public function handle(ImportRollbackReport $report, ?Authenticatable $actor = null, bool $dryRun = false): RollbackExecutionResultData
        {
            throw $this->refusal;
        }
    });

    $exit = Artisan::call('migration-assistant:rollback-execute', ['session' => $report->importSession?->uuid, '--actor' => $actor->getKey(), '--force' => true]);
    $words = (string) preg_replace('/\s+/', ' ', Artisan::output());

    expect($exit)->toBe(1)
        ->and($words)->toContain($refusal->getMessage())
        ->and($words)->not->toContain('Exception');
})->with([
    'English, a missing right' => ['en', 'right'],
    'German, a missing right' => ['de', 'right'],
    'English, somebody else is moving pages' => ['en', 'busy'],
]);
