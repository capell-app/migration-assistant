<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\MigrationAssistant\Contracts\PageCollisionDetector;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * The file of one page, exported by a website whose pages and addresses are not on this one.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: string, 1: Page}
 */
function pageFromAnotherWebsite(array $attributes = []): array
{
    $site = PageWordsArchive::site(['en' => 'English']);
    $page = Page::factory()->site($site)->create(['name' => 'Moved', 'visible_from' => now()->subDay(), ...$attributes]);
    $page->translations()->create(['language_id' => $site->language_id, 'title' => 'Moved title', 'content' => '<p>Text</p>', 'meta' => ['slug' => 'moved']]);
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);

    $page->forceDelete();
    SiteDomain::query()->sole()->update(['domain' => 'new-home.example']);

    return [$archive, $page];
}

/** @return array{0: int, 1: array<array-key, mixed>} */
function moveToThisWebsite(string $archive): array
{
    $user = test()->createUserWithRole('super_admin');
    $exit = Artisan::call('migration-assistant:import', [
        'archive' => $archive, '--sync' => true, '--json' => true, '--actor' => $user instanceof User ? (string) $user->id : '',
    ]);
    File::delete($archive);

    return [$exit, capell_json_array(Artisan::output())];
}

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('migration-assistant.disk', 'local');
    config()->set('migration-assistant.paths.exports', 'framework/testing/page-moves-' . uniqid());

    test()->actingAsAdmin();
});

it('moves a page to a website with another address', function (): void {
    // Bug caught: the import asked for the address of the old website here, and refused every such page.
    [$exit, $result] = moveToThisWebsite(pageFromAnotherWebsite()[0]);

    expect([$exit, $result['status'] ?? null])->toBe([0, 'completed']);
    expect(Page::query()->where('name', 'Moved')->sole()->translations()->pluck('title')->all())->toBe(['Moved title']);
    expect(SiteDomain::query()->sole()->domain)->toBe('new-home.example');
});

it('gives a page its own type, not the type of a site with the same key', function (): void {
    // Bug caught: page, site, theme and widget types share the key "default". The import took the first one.
    $forSites = Blueprint::factory()->site()->create(['key' => 'shared-key', 'name' => 'Shared']);
    $forPages = Blueprint::factory()->page()->create(['key' => 'shared-key', 'name' => 'Shared']);
    [$archive] = pageFromAnotherWebsite(['blueprint_id' => $forPages->id]);

    moveToThisWebsite($archive);

    expect($forSites->id)->toBeLessThan($forPages->id)
        ->and(Page::query()->where('name', 'Moved')->sole()->blueprint_id)->toBe($forPages->id);
});

it('names the layout or page type this website lacks and starts no import without it', function (string $model, string $column, string $note): void {
    // Bug caught: the sentence was only a warning, so the import was queued and failed after three tries.
    [$archive, $page] = pageFromAnotherWebsite();
    $lacking = $model::query()->whereKey($page->getAttribute($column))->sole();
    $said = __('migration-assistant::imports.' . $note, ['name' => $lacking->name, 'key' => $lacking->key]);
    $model::query()->whereKey($lacking->id)->update(['key' => 'something-else', 'name' => 'Something else', 'meta' => json_encode(['built' => 'differently'])]);

    [$exit] = moveToThisWebsite($archive);
    $session = ImportSession::query()->latest('id')->firstOrFail();

    expect($exit)->not->toBe(0)
        ->and(data_get($session->validation_results, 'blocking_errors'))->toContain($said)
        ->and($session->status)->toBe(ImportSessionStatus::Validated)
        ->and(Page::query()->where('name', 'Moved')->exists())->toBeFalse();
})->with(['a layout' => [Layout::class, 'layout_id', 'layout_missing'], 'a page type' => [Blueprint::class, 'blueprint_id', 'type_missing']]);

it('asks the same address check before the import as when the pages were first listed', function (): void {
    // Bug caught: the last step asked the plain check, so with Publishing Studio a page in a draft was called live.
    app()->instance(PageCollisionDetector::class, new class implements PageCollisionDetector
    {
        public function detect(array $urls, ?int $resolvedSiteId): array
        {
            return [PageReviewRow::COLLISION_NONE, [], PageReviewRow::ACTION_CREATE];
        }
    });
    [$archive, $page] = pageFromAnotherWebsite();
    $holder = Page::factory()->create(['site_id' => $page->site_id, 'name' => 'Holder']);
    $holder->translations()->create(['language_id' => Language::query()->sole()->id, 'title' => 'Holder', 'content' => '<p>x</p>', 'meta' => ['slug' => 'moved']]);

    $user = test()->createUserWithRole('super_admin');
    Artisan::call('migration-assistant:import', ['archive' => $archive, '--json' => true, '--actor' => $user instanceof User ? (string) $user->id : '']);
    File::delete($archive);
    $warnings = data_get(capell_json_array(Artisan::output()), 'validation.warnings');

    expect($warnings)->toBeArray()
        ->and(json_encode($warnings, JSON_THROW_ON_ERROR))->not->toContain('live page');
});
