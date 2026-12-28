<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Core\Actions\ContentGraph\RebuildContentGraphForModelAction;
use Capell\Core\Actions\DeleteSiteAction;
use Capell\Core\Actions\RestoreSiteAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\MigrationAssistant\Actions\CreateDatabaseRollbackReportAction;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\RollbackExecutionResultData;
use Capell\MigrationAssistant\Data\SourceKeyImportResult;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Support\PageBelongings;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\MigrationAssistant\Support\RollbackTables;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Capell\UrlManager\Models\RedirectRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\MediaLibrary\HasMedia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
 * One import makes a site with everything on it. Then a person changes, adds or bins one thing, and the import is undone.
 * Each line of the table names what must still be there and not in the bin. Everything else must be in the bin. A redirect
 * has none, so it is always there.
 */

const UNDO_SITE = ['site', 'site_address', 'shown'];
const UNDO_PAGE = [...UNDO_SITE, 'above', 'page', 'words', 'address', 'picture', 'picture_words'];
const UNDO_ARTICLE = [...UNDO_SITE, 'article', 'article_words', 'article_picture'];

/** @var array<string, class-string<Model>> every kind of record in the table, by the name it has there */
const UNDO_KINDS = [
    'site' => Site::class, 'site_address' => SiteDomain::class,
    'above' => Page::class, 'page' => Page::class, 'words' => Translation::class, 'address' => PageUrl::class,
    'picture' => Media::class, 'picture_words' => Translation::class, 'shown' => Media::class,
    'article' => Article::class, 'article_words' => Translation::class, 'article_picture' => Media::class,
    'menu' => Navigation::class, 'redirect' => RedirectRule::class,
];

/** Kind of record, what happened to it, what must still be there. */
const UNDO_TABLE = [
    ['page', 'untouched', []],

    ['site', 'changed', UNDO_SITE],
    ['site', 'binned', []],
    ['site_address', 'changed', UNDO_SITE],
    ['site_address', 'added', UNDO_SITE],
    ['site_address', 'binned', ['site', 'shown']],

    ['above', 'changed', [...UNDO_SITE, 'above']],
    ['above', 'added', [...UNDO_SITE, 'above']],
    ['above', 'binned', []],

    ['page', 'changed', UNDO_PAGE],
    ['page', 'added', UNDO_PAGE],
    ['page', 'binned', []],
    ['words', 'changed', UNDO_PAGE],
    ['words', 'added', UNDO_PAGE],
    ['words', 'binned', ['site', 'site_address', 'shown', 'above', 'page', 'address', 'picture', 'picture_words']],
    ['address', 'changed', UNDO_PAGE],
    ['address', 'added', UNDO_PAGE],
    ['address', 'binned', ['site', 'site_address', 'shown', 'above', 'page', 'words', 'picture', 'picture_words']],
    ['picture', 'changed', UNDO_PAGE],
    ['picture', 'added', UNDO_PAGE],
    ['picture', 'binned', ['site', 'site_address', 'shown', 'above', 'page', 'words', 'address']],
    ['picture_words', 'changed', UNDO_PAGE],
    ['picture_words', 'added', UNDO_PAGE],
    ['picture_words', 'binned', ['site', 'site_address', 'shown', 'above', 'page', 'words', 'address', 'picture']],

    ['shown', 'changed', UNDO_SITE],
    ['shown', 'added', UNDO_SITE],
    ['shown', 'binned', ['site', 'site_address']],

    ['article', 'changed', UNDO_ARTICLE],
    ['article', 'added', UNDO_SITE],
    ['article', 'binned', []],
    ['article_words', 'changed', UNDO_ARTICLE],
    ['article_words', 'added', UNDO_ARTICLE],
    ['article_words', 'binned', ['site', 'site_address', 'shown', 'article', 'article_picture']],
    ['article_picture', 'changed', UNDO_ARTICLE],
    ['article_picture', 'added', UNDO_ARTICLE],
    ['article_picture', 'binned', ['site', 'site_address', 'shown', 'article', 'article_words']],

    ['menu', 'changed', [...UNDO_SITE, 'menu']],
    ['menu', 'added', UNDO_SITE],
    ['menu', 'binned', []],
    ['redirect', 'changed', UNDO_SITE],
    ['redirect', 'added', UNDO_SITE],
];

/** Records that stand alone and have no bin. The test at the end undoes an import of each of them. */
const UNDO_SINGLE = ['user' => User::class, 'role' => Role::class, 'permission' => Permission::class, 'setting' => SettingsProperty::class];

/** Kinds that only another package registers, with the test of that package that undoes them. */
const UNDO_ELSEWHERE = [
    'wordpress_taxonomy' => 'wordpress-importer/tests/Unit/WordPressFidelityTest.php',
    'wordpress_term' => 'wordpress-importer/tests/Unit/WordPressFidelityTest.php',
];

beforeEach(function (): void {
    Gate::before(static fn (): bool => true);
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    app()->register(FrontendServiceProvider::class);
    foreach ([
        'blog/database/migrations/2026_05_10_190842_01_create_articles_table.php',
        'blog/database/migrations/2026_12_09_000001_add_author_id_to_articles_table.php',
        'navigation/database/migrations/2026_05_10_190860_01_create_navigations_table.php',
        'navigation/database/migrations/2026_11_14_000001_scope_navigation_key_uniqueness_to_active_menus.php',
        ...array_map(static fn (string $file): string => 'url-manager/database/migrations/' . basename($file), glob(dirname(__DIR__, 4) . '/url-manager/database/migrations/*redirect_rule*.php') ?: []),
    ] as $migration) {
        (require dirname(__DIR__, 4) . '/' . $migration)->up();
    }
});

function undoActor(): User
{
    Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(MigrationAssistantPermission::ImportSessionRollback->value);

    return $actor;
}

function undoPicture(HasMedia $owner, string $name): Media
{
    $file = UploadedFile::fake()->image($name . '.png', 4, 4);
    $media = $owner->addMedia($file)->toMediaCollection($name, 'public');
    throw_unless($media instanceof Media, LogicException::class);

    return $media;
}

function undoWords(Model $of): Translation
{
    return Translation::query()->withoutGlobalScopes()->where('translatable_type', $of->getMorphClass())->where('translatable_id', $of->getKey())->first()
        ?? Translation::factory()->translatable($of)->create();
}

/** @return array<string, Model> */
function undoWorld(): array
{
    $world = activity()->withoutLogs(static function (): array {
        $site = Site::factory()->create();
        $above = Page::factory()->create(['site_id' => $site->getKey()]);
        $page = Page::factory()->parent($above)->create(['site_id' => $site->getKey()]);
        $words = undoWords($page);
        $picture = undoPicture($page, 'of-the-page');
        $shown = undoPicture($site, 'of-the-site');
        DB::table($words->getTable())->where('id', $words->getKey())->update(['content' => '<p><img src="' . $shown->getUrl() . '" alt=""></p>']);
        $article = Article::withoutEvents(static fn (): Article => Article::query()->create([
            'name' => 'Imported', 'site_id' => $site->getKey(), 'blueprint_id' => Blueprint::factory()->create()->getKey(), 'layout_id' => Layout::factory()->create()->getKey(),
        ]));

        return [
            'site' => $site,
            'site_address' => SiteDomain::query()->withoutGlobalScopes()->where('site_id', $site->getKey())->first() ?? SiteDomain::factory()->create(['site_id' => $site->getKey()]),
            'above' => $above, 'page' => $page, 'words' => $words,
            'address' => PageUrl::query()->withoutGlobalScopes()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->getKey())->first() ?? PageUrl::factory()->create(['pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->getKey(), 'site_id' => $site->getKey()]),
            'picture' => $picture, 'picture_words' => undoWords($picture), 'shown' => $shown,
            'article' => $article, 'article_words' => undoWords($article), 'article_picture' => undoPicture($article, 'of-the-article'),
            'menu' => Navigation::factory()->create(['site_id' => $site->getKey()]),
            'redirect' => RedirectRule::query()->create(['site_id' => $site->getKey(), 'source_url' => '/old', 'source_hash' => hash('sha256', '/old'), 'target_url' => '/new', 'target_hash' => hash('sha256', '/new'), 'status_code' => 301]),
        ];
    });
    throw_unless(is_array($world), LogicException::class);

    $fresh = [];
    foreach ($world as $kind => $model) {
        throw_unless(is_string($kind) && $model instanceof Model, LogicException::class);
        $fresh[$kind] = $model->newQueryWithoutScopes()->whereKey($model->getKey())->firstOrFail();
    }

    return $fresh;
}

/** @param  array<string, mixed>  $names  what it says about the record it belongs to */
function undoUnknownRecord(array $names): bool
{
    Schema::create('undo_unknown_records', static function (TableBlueprint $table): void {
        $table->id();
        $table->string('subject_type')->nullable();
        $table->unsignedBigInteger('subject_id')->nullable();
        $table->unsignedBigInteger('landing_page_id')->nullable();
        $table->unsignedBigInteger('site_id')->nullable();
        $table->timestamps();
    });

    return DB::table('undo_unknown_records')->insert(['created_at' => now(), 'updated_at' => now(), ...$names]);
}

function undoKey(Model $model): int
{
    $key = $model->getKey();

    return is_numeric($key) ? (int) $key : throw new LogicException('Every record here has a number.');
}

function undoFile(Model $picture): string
{
    return $picture instanceof Media ? $picture->getPathRelativeToRoot() : throw new LogicException('Not a picture.');
}

/** @param  array<array-key, Model>  $created */
function undoReport(User $actor, array $created): ImportRollbackReport
{
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'undo', 'executed_at' => now(),
    ]);

    return CreateDatabaseRollbackReportAction::run($session, array_values(array_map(static function (Model $model): DatabaseRollbackChange {
        $values = ['target_class' => $model::class, 'target_id' => (string) undoKey($model), 'source_checksum' => str_repeat('a', 64), 'target_checksum' => str_repeat('a', 64)];
        $id = DB::table('import_source_keys')->insertGetId([...$values, 'site_scope' => 'global', 'source_environment' => 'undo', 'entity_type' => 'fixture', 'source_key_hash' => hash('sha256', (string) Str::uuid()), 'created_at' => now(), 'updated_at' => now()]);

        return new DatabaseRollbackChange($model, null, new SourceKeyImportResult('created', undoKey($model), null, ['id' => $id, ...$values, 'previous_source_checksum' => null, 'previous_target_checksum' => null]));
    }, $created)));
}

/**
 * Everything the factories made along with the records of the table is part of the import too.
 *
 * @param  array<string, Model>  $world
 * @return array<array-key, Model>
 */
function undoEverythingOf(array $world): array
{
    $all = $world;
    foreach ([Translation::class => 'translatable', PageUrl::class => 'pageable', Media::class => 'model'] as $class => $owner) {
        foreach ($class::query()->withoutGlobalScopes()->get() as $part) {
            foreach ($world as $model) {
                if (in_array($part->getAttribute($owner . '_type'), RollbackTables::typesOf($model), true) && $part->getAttribute($owner . '_id') === undoKey($model) && ! array_any($all, static fn (Model $known): bool => $known->is($part))) {
                    $all[] = $part;
                }
            }
        }
    }

    foreach (isset($world['site']) ? SiteDomain::query()->withoutGlobalScopes()->where('site_id', $world['site']->getKey())->get() : [] as $domain) {
        $domain->is($world['site_address']) || $all[] = $domain;
    }

    return $all;
}

/**
 * An archive holds a site with its pages.
 *
 * @return array<string, Model>
 */
function undoArchiveWorld(): array
{
    $world = array_diff_key(undoWorld(), array_flip(['article', 'article_words', 'article_picture', 'menu', 'redirect', 'shown']));
    foreach ([Article::class, Navigation::class, RedirectRule::class] as $class) {
        $class::query()->withoutGlobalScopes()->forceDelete();
    }

    return $world;
}

/** @param  array<string, Model>  $world */
function undoArchiveReport(User $actor, array $world): ImportRollbackReport
{
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Completed, 'source_filename' => 'site.zip', 'executed_at' => now(),
    ]);

    return CreateImportRollbackReportAction::run($session, new ImportExecutionReport(
        pagesCreated: 2,
        pagesSkipped: 0,
        createdPageIds: [undoKey($world['above']), undoKey($world['page'])],
        errors: [],
        createdSiteIds: [undoKey($world['site'])],
        createdSiteDomainIds: [undoKey($world['site_address'])],
    ));
}

/**
 * What a person does to one record an hour after the import.
 *
 * @param  array<string, Model>  $world
 */
function undoPersonDoes(string $what, string $kind, array $world): void
{
    $model = $world[$kind];
    if ($what === 'binned' && $model instanceof Site) {
        DeleteSiteAction::run(Site::query()->withoutGlobalScopes()->whereKey($model->getKey())->firstOrFail());
    } elseif ($what === 'binned') {
        $model->newQueryWithoutScopes()->whereKey($model->getKey())->firstOrFail()->delete();
    } elseif ($what === 'changed') {
        // Written as a bulk edit would, so that no saved event helps the undo.
        $column = array_values(array_intersect(['title', 'name', 'notes', 'target_url', 'domain'], array_keys($model->getAttributes())))[0];
        DB::table($model->getTable())->where('id', $model->getKey())->update([$column => 'by-an-editor.test', 'updated_at' => now()]);
    } elseif ($what === 'added' && $model instanceof Media) {
        $owner = $model->model()->withoutGlobalScopes()->firstOrFail();
        undoPicture($owner instanceof HasMedia ? $owner : throw new LogicException('It holds no pictures.'), 'by-an-editor');
    } elseif ($what === 'added') {
        $row = array_diff_key($model->getAttributes(), ['id' => true]);
        $row = [...$row, 'created_at' => now(), 'updated_at' => now(), ...array_key_exists('uuid', $row) ? ['uuid' => (string) Str::uuid()] : []];
        match ($model::class) {
            Translation::class => Translation::factory()->translatable($model->translatable()->withoutGlobalScopes()->firstOrFail())->create(['created_at' => now(), 'updated_at' => now()]),
            PageUrl::class => DB::table($model->getTable())->insert([...$row, 'url' => '/by-an-editor']),
            SiteDomain::class => SiteDomain::factory()->create(['site_id' => $model->getAttribute('site_id')]),
            Navigation::class => Navigation::factory()->create(['site_id' => $model->getAttribute('site_id'), 'key' => 'by-an-editor']),
            RedirectRule::class => DB::table($model->getTable())->insert([...$row, 'source_url' => '/x', 'source_hash' => hash('sha256', '/x')]),
            Article::class => DB::table($model->getTable())->insert($row),
            default => Page::factory()->parent($model)->create(['site_id' => $model->getAttribute('site_id')]),
        };
    }
}

/** @param  array<string, Model>  $world */
function undoStillThere(array $world): string
{
    return undoInOrder(array_keys(array_filter($world, static function (Model $model): bool {
        $stored = $model->newQueryWithoutScopes()->find($model->getKey());
        $live = $stored instanceof Model && (! in_array(SoftDeletes::class, class_uses_recursive($stored), true) || $stored->getAttribute('deleted_at') === null);
        // A picture and the words of a page wait with it in the bin, though they are not marked themselves.
        $owner = match (true) {
            $live && $stored instanceof Media => $stored->model()->withoutGlobalScopes()->first(),
            $live && $stored instanceof Translation => $stored->translatable()->withoutGlobalScopes()->first(),
            default => null,
        };
        while ($owner instanceof Media && $owner->getAttribute('deleted_at') === null) {
            $owner = $owner->model()->withoutGlobalScopes()->first();
        }

        $live = $live && $owner?->getAttribute('deleted_at') === null;
        if ($live && $stored instanceof Media) {
            expect(Storage::disk('public')->exists($stored->getPathRelativeToRoot()))->toBeTrue('The file of a picture that stays is gone.');
        }

        return $live;
    })));
}

/** @param  array<array-key, string>  $names */
function undoInOrder(array $names): string
{
    return implode(', ', array_intersect(array_keys(UNDO_KINDS), $names));
}

/** @return list<string> */
function undoReasons(RollbackExecutionResultData $result): array
{
    return array_values(array_unique(array_column($result->skipped, 'reason')));
}

it('undoes a whole page or leaves it whole', function (string $kind, string $what, array $stays): void {
    $actor = undoActor();
    $world = undoWorld();
    $report = undoReport($actor, undoEverythingOf($world));
    $files = Storage::disk('public')->allFiles();
    $this->travel(1)->hours();
    undoPersonDoes($what, $kind, $world);

    $preview = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);

    expect(undoStillThere($world))->toBe(undoInOrder([...$stays, 'redirect']))
        // Nothing is ever deleted for good, and every undo names what stays.
        ->and(array_filter($world, static fn (Model $model): bool => ! $model->newQueryWithoutScopes()->whereKey($model->getKey())->exists()))->toBe([])
        ->and([$preview->stays, $result->stays])->toBe([['wordpress_redirect' => 1], ['wordpress_redirect' => 1]])
        // A trial run names the same records as the real one.
        ->and(undoReasons($preview))->toEqualCanonicalizing(undoReasons($result));

    if ($what === 'untouched') {
        expect($result->skipped)->toBe([])
            ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing($files);
    } else {
        expect($result->skipped)->not->toBe([]);
    }

    if (in_array($what, ['changed', 'binned'], true) && UNDO_KINDS[$kind] === Media::class) {
        expect($files)->toContain(undoFile($world[$kind]))
            ->and(Storage::disk('public')->exists(undoFile($world[$kind])))->toBeTrue();
    }
})->with(UNDO_TABLE);

it('undoes an import from an archive the same way, though its report names no words', function (string $kind, string $what, array $stays): void {
    $actor = undoActor();
    $world = undoArchiveWorld();
    $report = undoArchiveReport($actor, $world);
    $this->travel(1)->hours();
    undoPersonDoes($what, $kind, $world);

    ExecuteImportRollbackAction::run($report, actor: $actor);

    expect(undoStillThere($world))->toBe(undoInOrder($stays))
        // Such a report cannot say that nobody touched the words, so nothing is removed for good.
        ->and(array_filter($world, static fn (Model $model): bool => ! $model->newQueryWithoutScopes()->whereKey($model->getKey())->exists()))->toBe([]);
})->with([
    ['page', 'untouched', []],
    ['page', 'changed', array_diff(UNDO_PAGE, ['shown'])],
    ['page', 'added', array_diff(UNDO_PAGE, ['shown'])],
    ['words', 'changed', array_diff(UNDO_PAGE, ['shown'])],
    ['words', 'added', array_diff(UNDO_PAGE, ['shown'])],
    ['words', 'binned', array_diff(UNDO_PAGE, ['shown', 'words'])],
    ['address', 'changed', array_diff(UNDO_PAGE, ['shown'])],
    ['address', 'added', array_diff(UNDO_PAGE, ['shown'])],
    ['picture', 'added', array_diff(UNDO_PAGE, ['shown'])],
    ['picture', 'changed', []],
    ['picture_words', 'changed', array_diff(UNDO_PAGE, ['shown'])],
    ['picture_words', 'added', array_diff(UNDO_PAGE, ['shown'])],
    ['site_address', 'added', ['site', 'site_address']],
    ['site', 'changed', ['site', 'site_address']],
    ['above', 'changed', ['site', 'site_address', 'above']],
]);

it('brings a page back from the bin with its words, address and picture', function (string $report): void {
    $actor = undoActor();
    $world = $report === 'archive' ? undoArchiveWorld() : undoWorld();
    $made = $report === 'archive' ? undoArchiveReport($actor, $world) : undoReport($actor, undoEverythingOf($world));
    ExecuteImportRollbackAction::run($made, actor: $actor);
    expect(Page::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($world['page']->getKey())->exists())->toBeTrue();

    // The site went to the bin with everything on it, so it comes back in one step too.
    expect(RestoreSiteAction::run(Site::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($world['site']->getKey())->firstOrFail()))->toBeTrue()
        ->and(undoStillThere(array_intersect_key($world, array_flip(UNDO_PAGE))))->toBe(undoInOrder(array_intersect(UNDO_PAGE, array_keys($world))));
})->with(['database', 'archive']);

it('brings one page of an undone import back from the bin with everything it had', function (): void {
    $actor = undoActor();
    $world = undoWorld();
    $page = array_diff_key(array_flip(UNDO_PAGE), array_flip(UNDO_SITE), ['above' => true]);
    ExecuteImportRollbackAction::run(undoReport($actor, undoEverythingOf(array_intersect_key($world, $page + ['above' => true]))), actor: $actor);
    expect(undoStillThere(array_intersect_key($world, $page)))->toBe('');

    Page::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($world['above']->getKey())->firstOrFail()->restore();
    Page::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($world['page']->getKey())->first()?->restore();

    expect(undoStillThere(array_intersect_key($world, $page)))->toBe(undoInOrder(array_keys($page)))
        ->and(Storage::disk('public')->exists(undoFile($world['picture'])))->toBeTrue();
});

it('leaves a page whole when somebody gave it something the import never writes', function (Closure $give): void {
    $actor = undoActor();
    // Publishing Studio adds this column. A draft is a copy of the page with the same identity in a workspace.
    Schema::hasColumn((new Page)->getTable(), 'workspace_id') || Schema::table((new Page)->getTable(), static fn (TableBlueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
    $world = undoWorld();
    $report = undoReport($actor, undoEverythingOf($world));
    $this->travel(1)->hours();
    $give($world['page']);

    ExecuteImportRollbackAction::run($report, actor: $actor);

    expect(undoStillThere(array_intersect_key($world, array_flip(UNDO_PAGE))))->toBe(undoInOrder(UNDO_PAGE));
})->with([
    'a tag' => [static fn (Page $page) => DB::table(TableName::resolve('page_term'))->insert(['page_id' => $page->getKey(), 'term_id' => Term::factory()->create()->getKey(), 'created_at' => now(), 'updated_at' => now()])],
    'a detail' => [static fn (Page $page) => PagePropertyValue::factory()->create(['page_id' => $page->getKey(), 'site_id' => $page->site_id])],
    'an attachment' => [static fn (Page $page) => DB::table(TableName::resolve('asset_attachments'))->insert(['related_type' => $page->getMorphClass(), 'related_id' => $page->getKey(), 'asset_type' => 'section', 'asset_id' => 1, 'created_at' => now(), 'updated_at' => now()])],
    'a draft the editor keeps' => [static fn (Page $page) => DB::table(TableName::resolve('page_drafts'))->insert(['site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->getKey(), 'revision' => (string) Str::uuid(), 'parts' => '{}', 'saved_at' => now(), 'created_at' => now(), 'updated_at' => now()])],
    'a record of a package the undo does not know' => [static fn (Page $page) => undoUnknownRecord(['subject_type' => $page->getMorphClass(), 'subject_id' => $page->getKey()])],
    'a record without a real key' => [static fn (Page $page) => undoUnknownRecord(['landing_page_id' => $page->getKey()])],
    'a record that does not say when it was made' => [static fn (Page $page) => undoUnknownRecord(['landing_page_id' => $page->getKey(), 'created_at' => null, 'updated_at' => null])],
    'a record made while the import ran' => [static fn (Page $page) => undoUnknownRecord(['landing_page_id' => $page->getKey(), 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)])],
    'a real key over two columns' => [static function (Page $page): void {
        Schema::table($page->getTable(), static fn (TableBlueprint $table) => $table->unique(['id', 'site_id'], 'undo_page_on_site'));
        Schema::create('undo_two_columns', static function (TableBlueprint $table) use ($page): void {
            $table->unsignedBigInteger('one');
            $table->unsignedBigInteger('two');
            $table->foreign(['one', 'two'])->references(['id', 'site_id'])->on($page->getTable());
        });
        DB::table('undo_two_columns')->insert(['one' => $page->getKey(), 'two' => $page->site_id]);
    }],
    'a draft' => [static fn (Page $page) => DB::table($page->getTable())->insert([...array_diff_key($page->getAttributes(), ['id' => true]), 'parent_id' => null, 'workspace_id' => 7])],
]);

it('leaves a site when somebody made something on it that the import never writes', function (Closure $make): void {
    $actor = undoActor();
    $world = undoWorld();
    $report = undoReport($actor, undoEverythingOf($world));
    $this->travel(1)->hours();
    $make($world['site']);

    $preview = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);

    expect(undoStillThere($world))->toBe(undoInOrder([...UNDO_SITE, 'redirect']))
        ->and(undoReasons($preview))->toEqualCanonicalizing(undoReasons($result))
        ->and([$preview->binned, $preview->pagesBinned, $preview->pagesKept])->toBe([$result->binned, $result->pagesBinned, $result->pagesKept])
        ->and([$result->pagesBinned, $result->pagesKept])->toBe([2, 0]);
})->with([
    'a layout' => [static fn (Site $site) => Layout::factory()->create(['site_id' => $site->getKey(), 'created_at' => now(), 'updated_at' => now()])],
    'a booking service, which has no real key' => [static fn (Site $site) => undoUnknownRecord(['site_id' => $site->getKey()])],
]);

it('puts a page in the bin when only the server wrote about it', function (): void {
    $actor = undoActor();
    $world = undoWorld();
    $report = undoReport($actor, undoEverythingOf($world));
    $this->travel(1)->hours();
    DB::table(TableName::resolve('content_locks'))->insert(['user_id' => $actor->getKey(), 'model_type' => $world['page']->getMorphClass(), 'model_id' => $world['page']->getKey(), 'expires_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $preview = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);

    expect($preview->pagesBinned)->toBe(2)
        ->and(Page::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($world['page']->getKey())->exists())->toBeTrue();
});

it('puts the address of an article in the bin with it, and brings both back', function (): void {
    $actor = undoActor();
    $world = undoWorld();
    $article = $world['article'];
    $world = array_intersect_key($world, array_flip(['article', 'article_words', 'article_picture']));
    $address = PageUrl::factory()->create(['pageable_type' => $article->getMorphClass(), 'pageable_id' => $article->getKey(), 'site_id' => $article->getAttribute('site_id'), 'url' => '/news/imported']);
    $address = PageUrl::query()->whereKey($address->getKey())->firstOrFail();
    $live = static fn (): bool => PageUrl::query()->whereKey($address->getKey())->exists();

    $result = ExecuteImportRollbackAction::run(undoReport($actor, undoEverythingOf($world)), actor: $actor);

    expect($result->skipped)->toBe([])
        ->and($live())->toBeFalse()
        ->and(PageUrl::onlyTrashed()->whereKey($address->getKey())->exists())->toBeTrue();

    Article::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($article->getKey())->firstOrFail()->restore();

    expect($live())->toBeTrue();
});

it('names the page that something still points at', function (Closure $point, string $table): void {
    $actor = undoActor();
    $world = undoWorld();
    $other = activity()->withoutLogs(static fn (): Page => Page::factory()->type(Blueprint::factory()->contentStructure(ContentStructure::Blocks)->createOne())->create());
    $report = undoReport($actor, undoEverythingOf($world));
    $this->travel(1)->hours();
    $point($world['page'], $other);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect(undoStillThere(array_intersect_key($world, array_flip(UNDO_PAGE))))->toBe(undoInOrder(UNDO_PAGE))
        ->and($result->skipped)->toContain(['type' => 'page', 'id' => undoKey($world['page']), 'reason' => 'has_references:' . TableName::resolve($table)])
        ->and($result->pagesKept)->toBe(2);
})->with([
    'the words of another page' => [static fn (Page $page, Page $other) => Translation::factory()->translatable($other)->create(['language_id' => Language::factory()->create()->getKey(), 'content' => [['type' => 'listing', 'data' => ['page_ids' => [$page->getKey()]]]]]) && RebuildContentGraphForModelAction::run($other), 'content_graph_edges'],
    'the related pages of another page' => [static fn (Page $page, Page $other) => $other->forceFill(['meta' => ['related' => [$page->getKey()]]])->save() && RebuildContentGraphForModelAction::run($other), 'content_graph_edges'],
    'a detail of another page' => [static fn (Page $page, Page $other) => DB::table(TableName::resolve('asset_attachments'))->insert(['related_type' => $other->getMorphClass(), 'related_id' => $other->getKey(), 'asset_type' => $page->getMorphClass(), 'asset_id' => $page->getKey(), 'created_at' => now(), 'updated_at' => now()]), 'asset_attachments'],
]);

it('leaves a page that the import wrote over when somebody added words since', function (bool $added): void {
    $actor = undoActor();
    $page = undoWorld()['page'];
    $before = (array) DB::table($page->getTable())->where('id', $page->getKey())->first();
    $page->forceFill(['name' => 'Imported'])->save();
    $session = ImportSession::query()->create([
        'user_id' => $actor->getKey(), 'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed, 'source_environment' => 'undo', 'executed_at' => now(),
    ]);
    $report = CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($page, $before)]);
    $this->travel(1)->hours();
    if ($added) {
        DB::table((new Translation)->getTable())->insert([...array_diff_key(undoWords($page)->getAttributes(), ['id' => true]), 'language_id' => Language::factory()->create()->getKey(), 'created_at' => now(), 'updated_at' => now()]);
    }

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect(undoReasons($result))->toBe($added ? ['part_added'] : [])
        ->and(Page::query()->withoutGlobalScopes()->whereKey($page->getKey())->firstOrFail()->name)->toBe($added ? 'Imported' : $before['name']);
})->with([true, false]);

it('counts everything as later when it is not known when the import ended', function (): void {
    $actor = undoActor();
    $world = undoWorld();
    $report = undoReport($actor, undoEverythingOf($world));
    DB::table($report->getTable())->update(['created_at' => null]);
    DB::table((new ImportSession)->getTable())->update(['executed_at' => null]);
    DB::table(TableName::resolve('page_urls'))->insert([...array_diff_key($world['address']->getAttributes(), ['id' => true, 'uuid' => true]), 'url' => '/unknown', ...array_key_exists('uuid', $world['address']->getAttributes()) ? ['uuid' => (string) Str::uuid()] : []]);

    ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);

    expect(undoStillThere(array_intersect_key($world, array_flip(UNDO_PAGE))))->toBe(undoInOrder(UNDO_PAGE));
});

it('does not take visits or smaller copies of a picture for the work of a person', function (): void {
    $actor = undoActor();
    $world = undoWorld();
    $report = undoReport($actor, undoEverythingOf($world));
    $this->travel(1)->hours();
    DB::table($world['picture']->getTable())->where('id', $world['picture']->getKey())->update(['generated_conversions' => '{"thumb":true}', 'updated_at' => now()]);
    DB::table($world['address']->getTable())->where('id', $world['address']->getKey())->update(['hit_count' => 3, 'last_hit_at' => now(), 'updated_at' => now()]);

    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    expect($result->skipped)->toBe([])->and(undoStillThere($world))->toBe('redirect');
});

it('leaves what has no bin, names it by kind and keeps the source key it was imported under', function (string $kind, bool $changed): void {
    config(['migration-assistant.rollback_targets.term' => Term::class]);
    $actor = undoActor();
    $model = match ($kind) {
        'user' => User::factory()->create(),
        'role' => Role::query()->create(['name' => 'imported', 'guard_name' => 'web']),
        'permission' => Permission::query()->create(['name' => 'imported', 'guard_name' => 'web']),
        'setting' => SettingsProperty::query()->create(['group' => 'undo', 'name' => 'imported', 'payload' => '"imported"', 'locked' => false]),
        'term' => Term::factory()->create(),
        'translation' => undoWords(Page::factory()->create()),
        default => throw new LogicException('Unknown kind.'),
    };
    $report = undoReport($actor, [$model]);
    if ($changed) {
        DB::table($model->getTable())->where('id', $model->getKey())->update([['setting' => 'payload', 'translation' => 'title'][$kind] ?? 'name' => '"by an editor"']);
    }

    $preview = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
    $result = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);
    $again = ExecuteImportRollbackAction::run($report->refresh(), actor: $actor);

    // Words that somebody changed are named with the changed records instead.
    $stays = $changed && $kind === 'translation' ? [] : [$kind => 1];
    expect($model->newQueryWithoutScopes()->whereKey($model->getKey())->exists())->toBeTrue()
        ->and([$preview->stays, $result->stays, $again->stays])->toBe([$stays, $stays, $stays])
        ->and($result->deleted)->toBe(0)
        ->and(DB::table('import_source_keys')->where('target_class', $model::class)->where('target_id', $model->getKey())->exists())->toBeTrue();
})->with([...array_keys(UNDO_SINGLE), 'term', 'translation'])->with([true, false]);

it('has a line in the table for every kind of record an import can write', function (): void {
    // Anyone who lets an import write a new kind of record decides here what an undo does with it.
    foreach (array_keys(UNDO_KINDS) as $kind) {
        $lines = array_column(array_filter(UNDO_TABLE, static fn (array $line): bool => $line[0] === $kind), 1);
        // A site that somebody adds is not this one, and there is no bin for a redirect.
        expect(array_values(array_diff(['changed', 'added', 'binned'], $lines)))->toBe(['site' => ['added'], 'redirect' => ['binned']][$kind] ?? [], $kind);
    }

    $covered = [...array_values(UNDO_KINDS), ...array_values(UNDO_SINGLE)];
    expect(array_values(array_diff(RollbackProvenance::targetClasses(), $covered)))->toBe([]);

    $registered = [];
    foreach (glob(dirname(__DIR__, 4) . '/*/src/Providers/*.php') ?: [] as $file) {
        preg_match_all('/migration-assistant\.rollback_targets\.([a-z_]+)/', (string) file_get_contents($file), $names);
        $registered = [...$registered, ...$names[1]];
    }

    expect(array_values(array_diff($registered, array_keys(UNDO_ELSEWHERE))))->toBe([]);
    foreach (UNDO_ELSEWHERE as $test) {
        expect(is_file(dirname(__DIR__, 4) . '/' . $test))->toBeTrue($test);
    }

    // An import from an archive names only pages, sites and their domains in its report. It also writes these.
    $written = array_map(static fn (string $class): string => (new $class)->getTable(), $covered);
    $archive = array_map(TableName::resolve(...), array_diff(PageBelongings::CARRIED, ['page_term']));
    expect(array_values(array_diff($archive, $written)))->toBe([]);
});
