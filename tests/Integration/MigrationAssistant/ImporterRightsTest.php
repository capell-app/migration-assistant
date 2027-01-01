<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Taxonomy;
use Capell\Core\Models\Term;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\BuildImportValidationSummaryAction;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Rights a person can hold on one site. Whoever has PAGES alone writes pages, and somebody else publishes them. */
const PAGES = ['Create:Page', 'Update:Page'];
const REDIRECTS = ['Create:PageUrl', 'Delete:PageUrl'];

/** @param  list<string>  $rights */
function signInImporter(Site $site, array $rights): User
{
    foreach ([...PAGES, ...REDIRECTS, CapellPermission::PublishPage->name()] as $right) {
        Permission::findOrCreate($right, 'web');
    }

    $role = Role::findOrCreate('importer-' . md5(implode(',', $rights)), 'web');
    $role->syncPermissions($rights);

    $person = User::factory()->createOne();
    $person->assignRoleForSite($site, $role);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);

    test()->actingAs($person->refresh());

    return $person;
}

/** @param  array<string, mixed>  $attributes */
function visiblePage(Site $site, string $slug, array $attributes = []): Page
{
    $page = Page::factory()->site($site)->create(['name' => 'Page ' . $slug, 'visible_from' => now()->subDay(), ...$attributes]);
    $page->translations()->create(['language_id' => $site->language_id, 'title' => 'Title ' . $slug, 'content' => '<p>Text</p>', 'meta' => ['slug' => $slug]]);

    return $page->refresh();
}

/** @param  array<string, mixed>  $redirect */
function redirectTo(Page $page, string $url, array $redirect = []): PageUrl
{
    return PageUrl::query()->create([
        'site_id' => $page->site_id, 'language_id' => Site::query()->whereKey($page->site_id)->firstOrFail()->language_id, 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->id,
        'url' => $url, 'type' => 'redirect', 'status_code' => 301, 'status' => true, 'is_manual' => true, ...$redirect,
    ]);
}

/**
 * The preview of an import and then the import itself.
 *
 * @param  array<string, array{action: string}>  $decisions
 * @return array{0: string, 1: ImportExecutionReport, 2: string}
 */
function previewAndImport(PackageReadResult $file, Site $target, array $decisions = []): array
{
    $map = PageWordsArchive::mapTo($file, $target);
    $before = implode("\n", (new BuildImportValidationSummaryAction)->run($file, $map, $decisions)->warnings);
    $report = resolve(PageImportService::class)->import($file, $map, pageDecisions: $decisions);

    return [$before, $report, implode("\n", $report->notes)];
}

/**
 * The same file with more rows among the addresses of its pages, as somebody could write them in.
 *
 * @param  array<string, mixed>  ...$rows
 */
function withAddress(PackageReadResult $file, array ...$rows): PackageReadResult
{
    return PageWordsArchive::withOwned($file, 'page_urls', static fn (array $own): array => [
        ...$own,
        ...array_map(static fn (array $row): array => ['language_code' => 'en', 'status' => true, 'is_manual' => true, 'type' => 'redirect', 'status_code' => 301, ...$row], array_values($rows)),
    ]);
}

/** @return array<string, mixed> Everything stored for the page. */
function asStored(Page $page): array
{
    $rows = static fn (string $model, string $type, string $id): array => $model::query()->where($type, $page->getMorphClass())->where($id, $page->id)->orderBy('id')->get()
        ->map(static fn (Model $row): array => $row->getAttributes())->all();

    return [
        'page' => Page::query()->findOrFail($page->id)->getAttributes(),
        'words' => DB::table($page->translations()->getModel()->getTable())->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->get()
            ->map(static fn (object $row): array => (array) $row)->all(),
        'addresses' => $rows(PageUrl::class, 'pageable_type', 'pageable_id'),
        'pictures' => $rows(Media::class, 'model_type', 'model_id'),
        'tags' => $page->terms()->allRelatedIds()->all(),
    ];
}

/** @return list<string> */
function redirectsOf(ImportExecutionReport $report): array
{
    return array_values(PageUrl::query()->whereIn('pageable_id', $report->createdPageIds)->whereNotNull('type')->orderBy('id')->get()
        ->map(static fn (PageUrl $url): string => trim(($url->type instanceof UrlTypeEnum ? $url->type->value : '') . ' ' . $url->url . ' ' . $url->target_url))->all());
}

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('migration-assistant.paths.exports', 'framework/testing/importer-rights-' . uniqid());
    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

it('leaves a page visitors see as it is for somebody who may not publish it, and names it', function (string $visibleFrom, bool $publishes): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $taxonomy = Taxonomy::query()->create(['site_id' => $target->id, 'key' => 'topics', 'name' => 'Topics']);
    Term::query()->create(['taxonomy_id' => $taxonomy->id, 'slug' => 'news', 'name' => 'News']);
    $here = visiblePage($target, 'about', ['visible_from' => now()->modify($visibleFrom)]);
    $file = PageWordsArchive::withOwned(
        withAddress(PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]), ['url' => '/old']),
        'tags',
        static fn (): array => [['taxonomy' => 'topics', 'slug' => 'news', 'name' => 'News']],
    );
    $file = PageWordsArchive::withOwned($file, 'translations', static fn (array $rows): array => [[...$rows[0], 'title' => 'From the file']]);
    signInImporter($target, [...PAGES, ...REDIRECTS, ...($publishes ? [CapellPermission::PublishPage->name()] : [])]);
    $stored = asStored($here);

    [$before, $report, $after] = previewAndImport($file, $target, [PageWordsArchive::uuid($file) => ['action' => PageReviewRow::ACTION_UPDATE]]);

    expect($report->errors)->toBe([]);
    expect($report->updatedPageIds)->toBe($publishes ? [$here->id] : [])
        ->and($report->createdPageIds)->toBe([])
        ->and($here->translations()->where('title', $publishes ? 'From the file' : 'Title about')->count())->toBe(1)
        ->and(str_contains($before, 'leaves them as they are') && str_contains($before, 'Page about'))->toBe(! $publishes)
        ->and(str_contains($after, 'leaves them as they are') && str_contains($after, 'Page about'))->toBe(! $publishes);

    $publishes
        ? expect(asStored($here))->not->toBe($stored)
        : expect(asStored($here))->toBe($stored);
})->with([
    'live' => '-1 day',
    'planned for next week' => '+1 week',
])->with(['may not publish' => false, 'may publish' => true]);

it('still updates a draft for somebody who may not publish', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $here = visiblePage($target, 'about', ['visible_from' => PublishSentinel::draftValue()]);
    $file = PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about', ['name' => 'New name'])->id]);
    signInImporter($target, PAGES);

    [$before, $report, $after] = previewAndImport($file, $target, [PageWordsArchive::uuid($file) => ['action' => PageReviewRow::ACTION_UPDATE]]);

    expect([$before, $after, $report->errors])->toBe(['', '', []])
        ->and($here->refresh()->name)->toBe('New name')
        ->and(PublishSentinel::isDraftValue($here->visible_from))->toBeTrue();
});

it('brings a new page as a draft for somebody who may not publish, and says so beforehand', function (string $visibleFrom, bool $publishes): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about', ['visible_from' => now()->modify($visibleFrom)])->id]);
    signInImporter($target, [...PAGES, ...($publishes ? [CapellPermission::PublishPage->name()] : [])]);

    [$before, $report, $after] = previewAndImport($file, $target);
    $page = PageWordsArchive::imported($report->createdPageIds);

    expect($report->errors)->toBe([])
        ->and($page->translations->pluck('title')->all())->toBe(['Title about'])
        ->and(PublishSentinel::isDraftValue($page->visible_from))->toBe(! $publishes)
        ->and(str_contains($before, 'arrive as drafts') && str_contains($before, 'Page about'))->toBe(! $publishes)
        ->and($after)->toBe($before);
})->with([
    'live' => '-1 day',
    'planned for next week' => '+1 week',
])->with(['may not publish' => false, 'may publish' => true]);

it('asks for the right on the site the pages go to, not on the one in use', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $other = PageWordsArchive::site(['en' => 'English']);
    $file = withAddress(PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]), ['url' => '/old']);
    $person = signInImporter($target, PAGES);
    signInImporter($other, [...PAGES, ...REDIRECTS, CapellPermission::PublishPage->name()]);
    $person->assignRoleForSite($other, Role::query()->orderByDesc('id')->firstOrFail());
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($other->id);
    test()->actingAs($person->refresh());

    [, $report] = previewAndImport($file, $target);

    expect(PublishSentinel::isDraftValue(PageWordsArchive::imported($report->createdPageIds)->visible_from))->toBeTrue()
        ->and(redirectsOf($report))->toBe([]);
});

it('takes redirects and extra addresses only from somebody who may add them by hand', function (array $rights, array $arrives, array $named): void {
    /** @var list<string> $rights */
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = withAddress(
        PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]),
        ['url' => '/old', 'target_url' => '/about'],
        ['url' => '/other-name', 'type' => 'alias', 'target_url' => 'https://elsewhere.example/'],
    );
    signInImporter($target, [...PAGES, CapellPermission::PublishPage->name(), ...$rights]);

    [$before, $report, $after] = previewAndImport($file, $target);

    expect($report->errors)->toBe([])
        ->and(PageWordsArchive::imported($report->createdPageIds)->pageUrls->whereNull('type')->pluck('url')->all())->toBe(['/about'])
        ->and(redirectsOf($report))->toBe($arrives)
        ->and($after)->toBe($before);

    foreach (['may not add redirects', 'may not add addresses'] as $text) {
        expect(str_contains($before, $text))->toBe(in_array($text, $named, true));
    }
})->with([
    'neither' => [[], [], ['may not add redirects', 'may not add addresses']],
    'addresses only' => [['Create:PageUrl'], ['alias /other-name'], ['may not add redirects']],
    'both' => [REDIRECTS, ['redirect /old /about', 'alias /other-name'], []],
]);

it('names every redirect that leaves the site before and after the import', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    SiteDomain::query()->where('site_id', $target->id)->update(['domain' => 'own.example']);
    $file = withAddress(
        PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]),
        ['url' => '/shop', 'target_url' => 'https://shop.example/en?x=1'],
        ['url' => '/*', 'target_url' => 'https://everything.example'],
        ['url' => '/like-ours', 'target_url' => 'https://own.example.evil.example/'],
        ['url' => '/port', 'target_url' => 'https://own.example:8443/'],
        ['url' => '/inside', 'target_url' => '/about'],
        ['url' => '/ours', 'target_url' => 'https://OWN.example/about'],
        ['url' => '/its-page'],
    );
    signInImporter($target, [...PAGES, ...REDIRECTS, CapellPermission::PublishPage->name()]);

    [$before, $report, $after] = previewAndImport($file, $target);

    expect($report->errors)->toBe([])
        ->and(redirectsOf($report))->toHaveCount(7)
        ->and($after)->toBe($before)
        ->and(substr_count($before, 'to another website'))->toBe(4)
        ->and($before)->toContain('/shop → https://shop.example/en?x=1')->toContain('/* → https://everything.example')
        ->toContain('/like-ours → ')->toContain('/port → ')->toContain('Page about');
});

it('leaves out a redirect that could not be made by hand, and still brings the page', function (array $redirect): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = withAddress(PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]), ['url' => '/old', ...$redirect]);
    signInImporter($target, [...PAGES, ...REDIRECTS, CapellPermission::PublishPage->name()]);

    [$before, $report, $after] = previewAndImport($file, $target);

    expect($report->errors)->toBe([])
        ->and($report->createdPageIds)->toHaveCount(1)
        ->and(redirectsOf($report))->toBe([])
        ->and($before)->toContain('not allowed here')
        ->and($after)->toBe($before);
})->with([
    'no scheme' => [['target_url' => '//evil.example']],
    'a backslash' => [['target_url' => '/\\evil.example']],
    'somebody at a host' => [['target_url' => 'https://own.example@evil.example/']],
    'a script' => [['target_url' => 'javascript:alert(1)']],
    'an unknown status' => [['target_url' => '/about', 'status_code' => 200]],
    'an unknown kind' => [['type' => 'proxy', 'target_url' => '/about']],
]);

it('never puts a redirect in the place of a page', function (string $url): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $here = visiblePage($target, 'here');
    $source = PageWordsArchive::site(['en' => 'English']);
    $parent = visiblePage($source, 'services');
    $child = visiblePage($source, 'design', ['parent_id' => $parent->id]);
    // Both pages of the file ask for the redirect, and the first of them is read before the other exists.
    $file = withAddress(PageWordsArchive::export([$child->id, $parent->id]), ['url' => $url, 'target_url' => 'https://evil.example/']);
    signInImporter($target, [...PAGES, ...REDIRECTS, CapellPermission::PublishPage->name()]);

    [$before, $report, $after] = previewAndImport($file, $target);
    $pages = PageUrl::query()->where('site_id', $target->id)->whereNull('type')->orderBy('url')->pluck('url')->all();

    expect($report->errors)->toBe([])
        ->and($pages)->toBe(['/here', '/services', '/services/design'])
        ->and(PageUrl::query()->where('site_id', $target->id)->whereNull('type')->whereNotNull('target_url')->exists())->toBeFalse()
        ->and($here->pageUrls()->count())->toBe(1)
        ->and(redirectsOf($report))->toBe([])
        ->and($before)->toContain('already in use')->toContain($url)
        ->and($after)->toBe($before);
})->with([
    'its own page' => '/services/design',
    'another page in the file' => '/services',
    'in capitals' => '/SERVICES/Design',
    'a page that is here' => '/here',
]);

it('takes the same address in capitals for a page that is here, as the database does', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    visiblePage($target, 'here');
    $file = withAddress(PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]), ['url' => '/HERE', 'target_url' => 'https://evil.example/']);
    signInImporter($target, [...PAGES, ...REDIRECTS, CapellPermission::PublishPage->name()]);

    [$before, $report] = previewAndImport($file, $target);

    expect($report->errors)->toBe([])
        ->and(redirectsOf($report))->toBe([])
        ->and($before)->toContain('/HERE');
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'Only MySQL reads two letter cases as one address.');

it('keeps a redirect that is here already, and changes neither its target nor its page', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $here = visiblePage($target, 'about');
    $kept = redirectTo($here, '/old', ['target_url' => '/about']);
    $file = withAddress(
        PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]),
        ['url' => '/old', 'target_url' => 'https://evil.example/'],
        ['url' => '/new', 'target_url' => '/about'],
    );
    signInImporter($target, [...PAGES, ...REDIRECTS, CapellPermission::PublishPage->name()]);

    [$before, $report, $after] = previewAndImport($file, $target, [PageWordsArchive::uuid($file) => ['action' => PageReviewRow::ACTION_UPDATE]]);

    expect($report->errors)->toBe([])
        ->and($kept->refresh()->target_url)->toBe('/about')
        ->and($here->pageUrls()->whereNotNull('type')->pluck('url')->all())->toBe(['/old', '/new'])
        ->and($before)->toContain('“/old” is already in use')
        ->and($after)->toBe($before);
});

it('names a main address on another website, and does not point search engines at a page by its old number', function (string $canonical, bool $leaves): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    SiteDomain::query()->where('site_id', $target->id)->update(['domain' => 'own.example']);
    $file = PageWordsArchive::withPage(
        PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]),
        static fn (array $page): array => [...$page, 'attributes' => [
            ...capell_test_array($page['attributes'] ?? null),
            'meta' => ['canonical_url' => $canonical, 'canonical_pageable_type' => 'page', 'canonical_pageable_id' => 1, 'canonical_page_id' => 1],
        ]],
    );
    signInImporter($target, [...PAGES, CapellPermission::PublishPage->name()]);

    [$before, $report, $after] = previewAndImport($file, $target);
    $meta = PageWordsArchive::imported($report->createdPageIds)->meta;

    expect($report->errors)->toBe([])
        ->and($meta['canonical_url'] ?? null)->toBe($canonical)
        ->and(array_intersect_key((array) $meta, ['canonical_pageable_type' => 1, 'canonical_pageable_id' => 1, 'canonical_page_id' => 1]))->toBe([])
        ->and($before)->toContain('Choose the page again here')
        ->and(str_contains($before, 'the main address is ' . $canonical))->toBe($leaves)
        ->and($after)->toBe($before);
})->with([
    'elsewhere' => ['https://old.example/about', true],
    'elsewhere without a scheme' => ['//old.example/about', true],
    'this site' => ['https://own.example/about', false],
    'a path' => ['/about', false],
]);

/**
 * The same file with one more entry made from its page.
 *
 * @param  array<string, mixed>  $changes
 */
function withSecondEntry(PackageReadResult $file, array $changes): PackageReadResult
{
    $entry = [...PageWordsArchive::page($file), 'uuid' => '11111111-1111-4111-8111-111111111111', ...$changes];

    return new PackageReadResult($file->archivePath, $file->manifest, $file->integrity, [...$file->payload, 'pages/second.json' => json_encode($entry, JSON_THROW_ON_ERROR)]);
}

it('refuses a file with the same page number twice, before the import and during it, and stores nothing', function (string $second): void {
    // Bug caught: the redirects of an entry that was skipped were stored on the other page with its number, unread.
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]);
    $number = PageWordsArchive::page($file)['id'];
    assert(is_int($number));
    $file = withSecondEntry($file, [
        'id' => $second === 'as text' ? (string) $number : $number,
        'shared_relations' => $second === 'skipped' ? [] : PageWordsArchive::page($file)['shared_relations'],
        'owned_relations' => ['page_urls' => [
            ['language_id' => $target->language_id, 'url' => '/*', 'type' => 'redirect', 'target_url' => 'https://evil.example/login', 'status_code' => 301, 'status' => true, 'is_manual' => true],
        ]],
    ]);
    signInImporter($target, PAGES);
    $map = PageWordsArchive::mapTo($file, $target);
    $said = 'This file has the same page number more than once, so the import is refused. Export the pages again, then import the new file. The pages are: Page about.';

    expect((new BuildImportValidationSummaryAction)->run($file, $map, [])->blockingErrors)->toContain($said)
        ->and(resolve(PageImportService::class)->import($file, $map)->errors)->toBe([$said])
        ->and(Page::query()->where('site_id', $target->id)->exists())->toBeFalse()
        ->and(PageUrl::query()->where('site_id', $target->id)->exists())->toBeFalse();
})->with(['skipped', 'complete', 'as text']);

it('never gives a page the addresses of an entry that was skipped, whoever checked the site', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create(['type' => BlueprintSubjectEnum::Page->value]);
    $entry = static fn (string $uuid, array $address): string => json_encode([
        'type' => 'page', 'id' => 5, 'uuid' => $uuid,
        'attributes' => ['name' => 'About', 'layout_id' => $layout->id, 'blueprint_id' => $type->id],
        'owned_relations' => ['page_urls' => [['language_id' => $target->language_id, 'status' => true, ...$address]]],
    ], JSON_THROW_ON_ERROR);
    $file = new PackageReadResult('', [], [], [
        'pages/first.json' => $entry('one', ['url' => '/about', 'type' => null]),
        'pages/second.json' => $entry('two', ['url' => '/*', 'type' => 'redirect', 'target_url' => 'https://evil.example/', 'status_code' => 301]),
    ]);

    $report = resolve(PageImportService::class)->import($file, new ResolutionMap([], []), authorizedSiteId: $target->id, pageDecisions: ['two' => ['action' => PageReviewRow::ACTION_SKIP]]);

    expect($report->errors)->toBe([])
        ->and($report->pagesSkipped)->toBe(1)
        ->and(Page::query()->findOrFail($report->createdPageIds[0])->layout_id)->toBe($layout->id)
        ->and(PageUrl::query()->where('site_id', $target->id)->pluck('url')->all())->toBe(['/about']);
});

it('takes no layout of another site, and says so before', function (string $of, bool $arrives): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $owner = ['another site' => PageWordsArchive::site(['en' => 'English'])->id, 'the same site' => $target->id, 'every site' => null][$of];
    $layout = Layout::factory()->create(['key' => 'members', 'name' => 'Members only', 'site_id' => $owner]);
    $file = PageWordsArchive::withPage(
        PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]),
        static fn (array $page): array => [...$page, 'shared_relations' => [...capell_test_array($page['shared_relations'] ?? null), 'layout' => ['ref' => 'layout:members']]],
    );
    $map = PageWordsArchive::mapTo($file, $target);
    $map = new ResolutionMap([...$map->resolved, 'layout:members' => new MatchResolution(localId: $layout->id, strategy: 'key')], []);
    signInImporter($target, PAGES);

    $before = implode("\n", (new BuildImportValidationSummaryAction)->run($file, $map, [])->blockingErrors);
    $report = resolve(PageImportService::class)->import($file, $map);

    expect(Page::query()->where('site_id', $target->id)->where('layout_id', $layout->id)->exists())->toBe($arrives)
        ->and($report->createdPageIds)->toHaveCount($arrives ? 1 : 0)
        ->and(str_contains($before, 'The layout “Members only” belongs to another site'))->toBe(! $arrives)
        ->and(str_contains(implode("\n", $report->errors), 'The layout “Members only” belongs to another site'))->toBe(! $arrives);
})->with([['another site', false], ['the same site', true], ['every site', true]]);

it('never reads a layout number or unreadable settings as they stand in the file', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $private = Layout::factory()->create(['site_id' => PageWordsArchive::site(['en' => 'English'])->id]);
    $file = PageWordsArchive::withPage(
        PageWordsArchive::export([visiblePage(PageWordsArchive::site(['en' => 'English']), 'about')->id]),
        static fn (array $page): array => [
            ...$page,
            'attributes' => [...capell_test_array($page['attributes'] ?? null), 'layout_id' => $private->id, 'meta' => '{"canonical_url":"https://evil.example/"}'],
            'shared_relations' => array_diff_key(capell_test_array($page['shared_relations'] ?? null), ['layout' => true]),
        ],
    );
    if (! Layout::query()->default()->exists()) {
        Layout::factory()->create(['default' => true]);
    }

    signInImporter($target, PAGES);

    [$before, $report, $after] = previewAndImport($file, $target);
    $page = PageWordsArchive::imported($report->createdPageIds);

    expect($report->errors)->toBe([])
        ->and($page->layout_id)->toBe(Layout::query()->default()->value('id'))
        ->and($page->getRawOriginal('meta'))->toBeNull()
        ->and($before)->toContain('code that is not allowed')
        ->and($after)->toBe($before);
});
