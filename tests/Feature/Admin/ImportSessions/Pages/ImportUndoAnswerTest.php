<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Blog\Models\Article;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\MigrationAssistant\Actions\AppendImportRollbackModelsAction;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Pages\ImportPagesPage;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages\ViewImportSession;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Permission::findOrCreate('View:ImportSessionResource', 'web');
    InstallMigrationAssistantPermissionsAction::run();
    $admin = test()->createUserWithRole('super_admin');
    if (! $admin instanceof User) {
        throw new UnexpectedValueException('Expected an admin fixture.');
    }

    $admin->givePermissionTo(['View:ImportSessionResource', InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_VIEW, InstallMigrationAssistantPermissionsAction::PERMISSION_IMPORT_SESSION_ROLLBACK]);
    test()->actingAs($admin);
});

/**
 * @param  list<int>  $pages
 * @param  list<int>  $sites
 */
function importToUndo(array $pages, array $sites = []): ImportRollbackReport
{
    $session = ImportSession::query()->create(['uuid' => (string) Str::uuid(), 'user_id' => auth()->id(), 'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Completed, 'executed_at' => now(), 'source_filename' => 'site.zip', 'source_package_path' => 'x/site.zip']);

    return CreateImportRollbackReportAction::run($session, new ImportExecutionReport(pagesCreated: count($pages), pagesSkipped: 0, createdPageIds: $pages, errors: [], createdSiteIds: $sites));
}

it('names a website of the import that stays because somebody made a page on it', function (): void {
    $site = Site::factory()->create(['name' => 'Harbour Cafe']);
    $page = Page::factory()->create(['site_id' => $site->id]);
    $report = importToUndo([$page->id], [$site->id]);
    Date::setTestNow(now()->addMinutes(5));
    Page::factory()->create(['site_id' => $site->id]);

    Livewire::test(ViewImportSession::class, ['record' => $report->importSession?->getRouteKey()])
        ->mountAction('undoImport')
        ->assertMountedActionModalSee('Harbour Cafe')
        ->callMountedAction()
        ->assertNotified(__('migration-assistant::rollback.undo_partly'));

    expect(Site::query()->whereKey($site->id)->exists())->toBeTrue();
});

it('names an article that somebody edited since the import', function (): void {
    app()->bind(PublicRenderDataContributorRegistry::class, static fn (): PublicRenderDataContributorRegistry => new PublicRenderDataContributorRegistry([], resolve(ExtensionContributionReceiptRegistry::class)));
    if (! Schema::hasTable('articles')) {
        (require dirname(__DIR__, 7) . '/packages/blog/database/migrations/2026_05_10_190842_01_create_articles_table.php')->up();
    }

    $base = Page::factory()->create();
    [$going, $edited] = array_map(static fn (string $name): Article => Article::withoutEvents(static fn (): Article => Article::query()->create(['name' => $name, 'site_id' => $base->site_id, 'blueprint_id' => $base->blueprint_id, 'layout_id' => $base->layout_id])->refresh()), ['Untouched post', 'Edited post']);
    $report = AppendImportRollbackModelsAction::run(importToUndo([]), [$going, $edited]);
    Date::setTestNow(now()->addMinutes(5));
    Article::withoutEvents(static fn (): bool => $edited->update(['name' => 'Edited by hand']));

    Livewire::test(ViewImportSession::class, ['record' => $report->importSession?->getRouteKey()])
        ->mountAction('undoImport')
        ->assertMountedActionModalSee('Edited by hand')
        ->callMountedAction()
        ->assertNotified(__('migration-assistant::rollback.undo_partly'));

    expect(Article::query()->whereKey($edited->id)->exists())->toBeTrue()
        ->and(Article::onlyTrashed()->whereKey($going->id)->exists())->toBeTrue();
});

it('says that the import was undone when a step after it fails', function (): void {
    $page = Page::factory()->create();
    $report = importToUndo([$page->id]);
    Event::listen('eloquent.deleted: ' . Page::class, static function (): void {
        DB::afterCommit(static fn () => throw new RuntimeException('The search index does not answer.'));
    });

    Livewire::test(ViewImportSession::class, ['record' => $report->importSession?->getRouteKey()])
        ->mountAction('undoImport')
        ->callMountedAction()
        ->assertNotified(__('migration-assistant::rollback.undo_done'));

    expect(Page::onlyTrashed()->whereKey($page->id)->exists())->toBeTrue();
});

it('names the website that stays on the command line too', function (): void {
    $site = Site::factory()->create(['name' => 'Harbour Cafe']);
    $page = Page::factory()->create(['site_id' => $site->id]);
    $report = importToUndo([$page->id], [$site->id]);
    Date::setTestNow(now()->addMinutes(5));
    Page::factory()->create(['site_id' => $site->id]);

    Artisan::call('migration-assistant:rollback-execute', ['session' => $report->importSession?->uuid, '--actor' => auth()->id(), '--force' => true]);

    expect(Artisan::output())->toContain('Harbour Cafe');
});

/**
 * @param  list<int>  $made
 * @param  list<int>  $changed
 */
function importThatChanged(array $made, array $changed): ImportSession
{
    $session = ImportSession::query()->create(['uuid' => (string) Str::uuid(), 'user_id' => auth()->id(), 'kind' => ImportSessionKind::PageImport, 'status' => ImportSessionStatus::Completed, 'executed_at' => now(), 'source_filename' => 'pages.zip', 'source_package_path' => 'x/pages.zip', 'result_summary' => ['created_page_ids' => $made, 'updated_page_ids' => $changed]]);
    // As the import does it: one that made nothing keeps no report.
    if ($made !== []) {
        CreateImportRollbackReportAction::run($session, new ImportExecutionReport(pagesCreated: count($made), pagesSkipped: 0, createdPageIds: $made, errors: [], updatedPageIds: $changed));
    }

    return $session;
}

it('names the pages an import changed, with their History, before and after undoing it', function (): void {
    $made = Page::factory()->count(2)->create();
    $changed = Page::factory()->create(['name' => 'Opening hours']);
    $session = importThatChanged([$made[0]->id, $made[1]->id], [$changed->id]);
    $history = PageResource::getUrl('edit', ['record' => $changed->id, 'action' => 'versionHistory']);

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee(['1 page', 'changed by this import'])
        ->assertSeeHtml(e($history))
        ->mountAction('undoImport')
        ->assertMountedActionModalSee(['History of', 'Opening hours'])
        ->callMountedAction()
        ->assertNotified(__('migration-assistant::rollback.undo_partly'))
        ->assertSee(['Partly undone', '2 pages', '1 changed page'])
        ->assertDontSee((string) __('migration-assistant::rollback.status_undone'), escape: false);

    Page::onlyTrashed()->get()->each->restore();

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee('2 pages were kept')
        ->assertDontSee(['0 pages', (string) __('migration-assistant::rollback.open_bin')]);
});

it('greys the undo of an import that only changed pages, and says why on the screen', function (): void {
    $changed = Page::factory()->create(['name' => 'Warm bread']);
    $session = importThatChanged([], [$changed->id]);

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertActionVisible('undoImport')
        ->assertActionDisabled('undoImport')
        ->assertSee([(string) __('migration-assistant::rollback.only_changed'), 'Warm bread'])
        ->assertSeeHtml(e(PageResource::getUrl('edit', ['record' => $changed->id, 'action' => 'versionHistory'])));
});

it('says on the command line that an import which only changed pages has nothing to bin', function (): void {
    $changed = Page::factory()->create(['name' => 'Warm bread']);
    $session = importThatChanged([], [$changed->id]);

    Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => auth()->id(), '--force' => true]);

    expect(Artisan::output())->toContain('nothing to put in the bin', 'History of “Warm bread”');
});

it('names the changed pages on the command line', function (): void {
    $made = Page::factory()->create();
    $changed = Page::factory()->create(['name' => 'Opening hours']);
    $session = importThatChanged([$made->id], [$changed->id]);

    Artisan::call('migration-assistant:rollback-execute', ['session' => $session->uuid, '--actor' => auth()->id(), '--force' => true]);

    expect(Artisan::output())->toContain('was changed by this import', 'History of “Opening hours”');
});

it('links the result of an import to the screen where it can be undone', function (): void {
    $session = importThatChanged([Page::factory()->create()->id], []);
    $admin = auth()->user();
    if ($admin instanceof User) {
        $admin->givePermissionTo(InstallMigrationAssistantPermissionsAction::PERMISSION_PAGE_IMPORT);
    }

    // The wizard locks its session, so the finished step is rendered from a page that starts there.
    $finished = new class extends ImportPagesPage
    {
        public static int $finishedSession = 0;

        public function booted(): void
        {
            $this->sessionId = self::$finishedSession;
            $this->step = 'completed';
        }
    };
    $finished::$finishedSession = (int) $session->id;

    Livewire::test($finished::class)
        ->assertSee((string) __('migration-assistant::imports.journey.open_import'))
        ->assertSeeHtml(ImportSessionResource::getUrl('view', ['record' => $session->id]));
});

it('promises no undo on the result of an import that only changed pages', function (): void {
    $session = importThatChanged([], [Page::factory()->create()->id]);
    $admin = auth()->user();
    if ($admin instanceof User) {
        $admin->givePermissionTo(InstallMigrationAssistantPermissionsAction::PERMISSION_PAGE_IMPORT);
    }

    // The wizard locks its session, so the finished step is rendered from a page that starts there.
    $finished = new class extends ImportPagesPage
    {
        public static int $finishedSession = 0;

        public function booted(): void
        {
            $this->sessionId = self::$finishedSession;
            $this->step = 'completed';
        }
    };
    $finished::$finishedSession = (int) $session->id;

    Livewire::test($finished::class)
        ->assertSee((string) __('migration-assistant::imports.journey.old_texts_reference'))
        ->assertDontSee((string) __('migration-assistant::imports.journey.rollback_report_reference'))
        ->assertSeeHtml(ImportSessionResource::getUrl('view', ['record' => $session->id]));
});

it('still names the page an undo kept after the message has gone', function (): void {
    $pages = Page::factory()->count(2)->sequence(['name' => 'Apple cake'], ['name' => 'Plum jam'])->create();
    $session = importThatChanged([$pages[0]->id, $pages[1]->id], []);
    Date::setTestNow(now()->addMinutes(5));
    $pages[0]->forceFill(['updated_at' => now()])->saveQuietly();

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])->mountAction('undoImport')->callMountedAction();

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee(['Apple cake', 'somebody changed it']);
});

it('says that a picture stays, when the undo keeps one that a page still shows', function (): void {
    $session = importThatChanged([Page::factory()->create()->id], []);
    $report = $session->rollbackReports()->firstOrFail();
    $report->forceFill(['summary' => [...$report->summary ?? [], 'rollback_execution' => ['executed_at' => now()->toISOString(), 'skipped' => [['type' => 'media', 'id' => 1, 'reason' => 'picture_in_use']]]]])->save();

    Livewire::test(ViewImportSession::class, ['record' => $session->getRouteKey()])
        ->assertSee(trans_choice('migration-assistant::rollback.pictures_stay', 1));
});
