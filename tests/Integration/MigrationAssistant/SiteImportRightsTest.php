<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\SiteImportService;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function useSiteRoles(bool $on): void
{
    config(['permission.teams' => $on]);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = $on;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('migration-assistant.paths.exports', 'framework/testing/site-rights-' . uniqid());
    useSiteRoles(true);
});

afterEach(function (): void {
    auth()->logout();
    useSiteRoles(false);
});

/** A site file whose site is here already, with one page that is gone here, or with none. */
function fileOfSiteHere(Site $site, bool $withPage): string
{
    $page = Page::factory()->site($site)->create(['name' => 'About', 'visible_from' => now()->subDay()]);
    $page->translations()->create(['language_id' => $site->language_id, 'title' => 'About', 'content' => '<p>Text</p>', 'meta' => ['slug' => 'about']]);

    if ($withPage) {
        $archive = resolve(PageExportService::class)->exportSites([$site->id], new ExportOptions);
    }

    $page->translations()->forceDelete();
    PageUrl::query()->withTrashed()->where('pageable_id', $page->id)->forceDelete();
    Page::query()->withTrashed()->whereKey($page->id)->forceDelete();

    return $archive ?? resolve(PageExportService::class)->exportSites([$site->id], new ExportOptions);
}

/** Runs a site import in the request that starts it, or on a worker that has no site selected. */
function runSiteImport(string $archive, User $person, string $queue): ImportSession
{
    $options = ['archive' => $archive, '--kind' => 'site-import', '--actor' => (string) $person->id, '--json' => true];
    Artisan::call('migration-assistant:import', $queue === 'the same request' ? [...$options, '--sync' => true] : $options);
    File::delete($archive);
    $session = ImportSession::query()->latest('id')->firstOrFail();

    if ($queue === 'a worker') {
        $session->forceFill(['status' => ImportSessionStatus::Queued])->save();
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        Auth::forgetGuards();
        dispatch_sync(new ExecuteImportPlanJob($session->id));
    }

    return $session->refresh();
}

it('brings a site import only to a site where the person may import, on every kind of queue', function (string $queue, bool $holdsRole, bool $withPage): void {
    // Bug caught: in the same request, the role on the person's own site counted for every site in the file.
    $mine = PageWordsArchive::site(['en' => 'English']);
    $other = PageWordsArchive::site(['en' => 'English']);
    $role = Role::findOrCreate('site-importer', 'web')->syncPermissions(array_map(
        static fn (string $right): string => Permission::findOrCreate($right, 'web')->name,
        [MigrationAssistantPermission::PageImport->value, 'Create:Page', 'Update:Page'],
    ));
    $person = User::factory()->createOne();
    $person->assignRoleForSite($mine, $role);

    if ($holdsRole) {
        $person->assignRoleForSite($other, $role);
    }

    $archive = fileOfSiteHere($other, $withPage);
    // Access counts for the site a person has selected, as in a page import.
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($holdsRole ? $other->id : $mine->id);
    test()->actingAs($person->refresh());

    $session = runSiteImport($archive, $person, $queue);

    expect($session->status)->toBe($holdsRole ? ImportSessionStatus::Completed : ImportSessionStatus::Failed, (string) $session->failure_reason)
        ->and($session->failure_reason)->toBe($holdsRole ? null : __('migration-assistant::imports.' . ($queue === 'a worker' ? 'execution_permission_revoked' : 'execution_site_access_revoked')))
        ->and(Page::query()->where('site_id', $other->id)->count())->toBe($holdsRole && $withPage ? 1 : 0)
        ->and(Page::query()->where('site_id', $mine->id)->exists())->toBeFalse();
})->with(['the same request', 'a worker'])
    ->with(['may not import there' => false, 'may import there' => true])
    ->with(['with a page' => true, 'with web addresses only' => false]);

it('creates no site from a file with the same page number twice', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $page = Page::factory()->site($source)->create();
    $path = resolve(PageExportService::class)->exportSites([$source->id], new ExportOptions);
    $file = (new PackageReader)->read($path);
    File::delete($path);
    $entry = PageWordsArchive::page($file);
    $file = new PackageReadResult($file->archivePath, $file->manifest, $file->integrity, [...$file->payload, 'pages/second.json' => json_encode([...$entry, 'uuid' => 'second'], JSON_THROW_ON_ERROR)]);
    test()->actingAsAdmin();
    $sites = Site::query()->count();

    $report = resolve(SiteImportService::class)->import($file, new ResolutionMap([], []));

    expect($report->errors)->toBe([__('migration-assistant::imports.page_number_twice', ['pages' => $page->name])])
        ->and(Site::query()->count())->toBe($sites);
});
