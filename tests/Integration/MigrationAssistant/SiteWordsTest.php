<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\MigrationAssistant\Actions\BuildImportValidationSummaryAction;
use Capell\MigrationAssistant\Actions\BuildPageReviewRowsAction;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\SiteImportService;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** A whole site in a file, as an install that does not know the site would read it. */
function siteFile(Site $site, ?callable $change = null): PackageReadResult
{
    $path = resolve(PageExportService::class)->exportSites([$site->id], new ExportOptions);
    $package = new PackageReader()->read($path);
    File::delete($path);
    $payload = [];

    foreach ($package->payload as $entry => $contents) {
        $relation = capell_json_array($contents);

        if (str_starts_with($entry, 'relations/site-domains/')) {
            $relation['attributes'] = [...capell_test_array($relation['attributes'] ?? null), 'domain' => 'new-home.example'];
        }

        $payload[$entry] = json_encode($change === null ? $relation : $change($entry, $relation), JSON_THROW_ON_ERROR);
    }

    return new PackageReadResult($package->archivePath, $package->manifest, $package->integrity, $payload);
}

function newSiteMap(PackageReadResult $package, Site $source): ResolutionMap
{
    $map = PageWordsArchive::mapTo($package, $source);
    $isSite = static fn (string $ref): bool => str_starts_with($ref, 'site:') || str_starts_with($ref, 'site-domain:');

    return new ResolutionMap(
        resolved: array_filter($map->resolved, static fn (string $ref): bool => ! $isSite($ref), ARRAY_FILTER_USE_KEY),
        unresolved: array_values(array_filter(array_keys($map->resolved), $isSite)),
    );
}

function importSite(PackageReadResult $package, Site $source): ImportExecutionReport
{
    return resolve(SiteImportService::class)->import($package, newSiteMap($package, $source));
}

beforeEach(function (): void {
    config()->set('migration-assistant.paths.exports', 'framework/testing/site-words-' . uniqid());
    test()->actingAsAdmin();
});

afterEach(function (): void {
    config(['permission.teams' => false]);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('brings a whole site with its words, languages and theme, whatever their numbers were', function (): void {
    $source = PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']);
    $page = Page::factory()->site($source)->create(['visible_from' => now()->subDay()]);

    foreach ($source->getAllLanguages() as $language) {
        $source->translations()->updateOrCreate(['language_id' => $language->id], ['title' => 'Site ' . $language->code]);
        $page->translations()->create(['language_id' => $language->id, 'title' => 'Page ' . $language->code, 'content' => '<p>x</p>', 'meta' => ['slug' => 'about']]);
    }

    $numbered = static function (string $entry, array $relation): array {
        foreach (['language_id', 'theme_id', 'blueprint_id'] as $column) {
            if (str_starts_with($entry, 'relations/site') && isset($relation['attributes'][$column])) {
                $relation['attributes'][$column] = 987654;
            }
        }

        return $relation;
    };

    $report = importSite(siteFile($source, $numbered), $source);
    $site = Site::query()->with(['translations', 'siteDomains'])->findOrFail($report->createdSiteIds[0]);
    $imported = Page::query()->with('translations')->findOrFail($report->createdPageIds[0]);

    $languages = static fn (Site $of): array => SiteDomain::query()->where('site_id', $of->id)->orderBy('id')->pluck('language_id')->all();

    expect($report->errors)->toBe([])
        ->and($site->only(['language_id', 'theme_id', 'blueprint_id']))->toBe($source->only(['language_id', 'theme_id', 'blueprint_id']))
        ->and($site->translations()->orderBy('id')->pluck('title')->all())->toBe(['Site en', 'Site da'])
        ->and($languages($site))->toBe($languages($source))
        ->and($imported->site_id)->toBe($site->id)
        ->and($imported->translations->pluck('title')->all())->toBe(['Page en', 'Page da'])
        ->and(implode(' ', $report->notes))->toContain('Logos, menus');
});

it('names a language and a theme this website lacks, before and after', function (): void {
    $source = PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']);
    $file = siteFile($source, static function (string $entry, array $relation): array {
        if (str_starts_with($entry, 'relations/sites/')) {
            $relation['theme_key'] = 'midnight';
        }

        if (($relation['language_code'] ?? null) === 'da') {
            $relation['language_code'] = 'is';
        }

        return $relation;
    });

    $before = implode(' ', new BuildImportValidationSummaryAction()->run($file, newSiteMap($file, $source), [])->warnings);
    $report = importSite($file, $source);
    $site = Site::query()->findOrFail($report->createdSiteIds[0]);

    expect($before)->toContain('midnight')->toContain('is')->toContain('new-home.example')
        ->and(implode(' ', $report->notes))->toContain('midnight')->toContain('new-home.example')
        ->and($site->siteDomains()->count())->toBe(1)
        ->and($site->theme_id)->toBe(Theme::getDefault()->id ?? $source->theme_id);
});

it('refuses a site whose own language this website lacks, and says so before the import', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $file = siteFile($source, static fn (string $entry, array $relation): array => str_starts_with($entry, 'relations/sites/')
        ? [...$relation, 'language_code' => 'is']
        : $relation);

    expect(new BuildImportValidationSummaryAction()->run($file, newSiteMap($file, $source), [])->blockingErrors)
        ->toContain((string) __('migration-assistant::imports.site_language_missing', ['language' => 'is']))
        ->and(fn (): ImportExecutionReport => importSite($file, $source))->toThrow(RuntimeException::class, 'does not have the language')
        ->and(Language::query()->where('code', 'is')->exists())->toBeFalse();
});

it('imports the pages of a new site even when another site here has its old number and the same addresses', function (): void {
    // Bug caught: the number of the exported site was read as a site of this website, so every page was skipped as already there.
    $source = PageWordsArchive::site(['en' => 'English']);
    $page = Page::factory()->site($source)->create(['visible_from' => now()->subDay()]);
    $page->translations()->create(['language_id' => $source->language_id, 'title' => 'About', 'content' => '<p>x</p>', 'meta' => ['slug' => 'about']]);
    $file = siteFile($source);
    $rows = (new BuildPageReviewRowsAction)->run($file, newSiteMap($file, $source));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->collisionState)->toBe(PageReviewRow::COLLISION_NONE)
        ->and($rows[0]->suggestedAction)->toBe(PageReviewRow::ACTION_CREATE);
});

it('keeps the port of a site address, and leaves out one that cannot be a port', function (mixed $port, ?int $kept): void {
    // Bug caught: a site on its own port came without it, and visitors were sent to another site.
    $source = PageWordsArchive::site(['en' => 'English']);
    $report = importSite(siteFile($source, static fn (string $entry, array $relation): array => str_starts_with($entry, 'relations/site-domains/')
        ? [...$relation, 'attributes' => [...capell_test_array($relation['attributes'] ?? null), 'port' => $port]]
        : $relation), $source);

    expect(SiteDomain::query()->where('site_id', $report->createdSiteIds[0])->sole()->port)->toBe($kept);
})->with(['a port' => [8443, 8443], 'too high' => [99999, null], 'not a number' => ['80; drop', null]]);

it('gives a site that is here another web address only for somebody who may edit that site', function (bool $may): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $file = siteFile($source);
    $target = PageWordsArchive::site(['en' => 'English']);
    // The site is here, and the address in the file is not.
    $map = new ResolutionMap(
        resolved: array_filter(PageWordsArchive::mapTo($file, $target)->resolved, static fn (string $ref): bool => ! str_starts_with($ref, 'site-domain:'), ARRAY_FILTER_USE_KEY),
        unresolved: [],
    );
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $person = User::factory()->createOne();
    $person->assignRoleForSite($target, Role::findOrCreate('site-colleague', 'web')->syncPermissions($may ? [Permission::findOrCreate('Update:Site', 'web')] : []));

    test()->actingAs($person->refresh());
    $before = implode(' ', new BuildImportValidationSummaryAction()->run($file, $map, [])->warnings);

    $report = resolve(SiteImportService::class)->import($file, $map);

    expect($report->errors)->toBe([])
        ->and(SiteDomain::query()->where('site_id', $target->id)->where('domain', 'new-home.example')->exists())->toBe($may)
        ->and(str_contains($before, 'You may not add web addresses to this site, so new-home.example'))->toBe(! $may)
        ->and(str_contains(implode(' ', $report->notes), 'You may not add web addresses to this site, so new-home.example'))->toBe(! $may);
})->with(['may not edit the site' => false, 'may edit the site' => true]);

// Outcome: before anything runs, the person is told which site is refused and whom to ask
it('refuses a new site and its web addresses from somebody who may not add sites, and says so before', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $file = siteFile($source);
    test()->actingAs(test()->createUserWithPermission(Permission::findOrCreate('Update:Site', 'web')->name));
    $sites = Site::query()->count();

    expect(new BuildImportValidationSummaryAction()->run($file, newSiteMap($file, $source), [])->blockingErrors)
        ->toContain('You may not add sites, so the import will be refused. Ask somebody who may to import “' . $source->name . '”.')
        ->and(fn (): ImportExecutionReport => importSite($file, $source))->toThrow(RuntimeException::class, 'You may not add sites')
        ->and(Site::query()->count())->toBe($sites)
        ->and(SiteDomain::query()->where('domain', 'new-home.example')->exists())->toBeFalse();
});

it('cleans the settings of a new site, and takes no number or admin setting of the other install', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $source->update(['default' => true]);

    $other = Theme::factory()->create(['key' => 'not-the-default', 'default' => false]);
    $file = siteFile($source, static function (string $entry, array $relation) use ($other): array {
        if (! str_starts_with($entry, 'relations/sites/')) {
            return $relation;
        }

        return [
            ...array_diff_key($relation, ['theme_key' => true, 'type_key' => true]),
            'attributes' => [
                ...capell_test_array($relation['attributes'] ?? null),
                'theme_id' => $other->id, 'blueprint_id' => 987654, 'default' => true, 'admin' => ['timezone' => 'Mars/Base'],
                'meta' => ['strapline' => '<p>Hello</p><script>alert(1)</script>', 'colour' => 'teal', 'address_id' => 1, 'contact' => ['address_ids' => [1], 'open' => true]],
            ],
        ];
    });

    $before = implode(' ', new BuildImportValidationSummaryAction()->run($file, newSiteMap($file, $source), [])->warnings);
    $report = importSite($file, $source);
    $site = Site::query()->findOrFail($report->createdSiteIds[0]);

    expect($site->theme_id)->not->toBe($other->id)
        ->and($site->blueprint_id)->toBe($source->blueprint_id)
        ->and($site->admin)->toBeNull()
        ->and($site->default)->toBeFalse()
        ->and($site->meta['colour'] ?? null)->toBe('teal')
        ->and($site->meta['strapline'] ?? null)->toBe('<p>Hello</p>')
        ->and($site->meta['contact'] ?? null)->toBe(['open' => true])
        ->and($site->meta)->not->toHaveKey('address_id')
        ->and($before)->toContain('only as a number of the other website')->toContain('code that is not allowed')
        ->and(implode(' ', $report->notes))->toContain('only as a number of the other website')->toContain('code that is not allowed');
});
