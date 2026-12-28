<?php

declare(strict_types=1);

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * @param  array<string, mixed>  $overrides
 */
function makePageDescriptor(Layout $layout, Blueprint $type, Site $site, int $sourceId = 9001, array $overrides = []): string
{
    $attributes = array_merge([
        'id' => $sourceId,
        'uuid' => (string) Str::uuid(),
        'name' => 'Imported Page ' . $sourceId,
        'layout_id' => $layout->getKey(),
        'blueprint_id' => $type->getKey(),
        'site_id' => $site->getKey(),
        'parent_id' => null,
    ], $overrides);

    $descriptor = [
        'type' => 'page',
        'uuid' => $attributes['uuid'],
        'id' => $sourceId,
        'attributes' => $attributes,
        'owned_relations' => ['page_urls' => []],
        'shared_relations' => [
            'layout' => ['ref' => 'layout:' . $layout->getKey()],
            'type' => ['ref' => 'type:' . $type->getKey()],
            'site' => ['ref' => 'site:' . $site->getKey()],
        ],
        'media_bindings' => [],
    ];

    return (string) json_encode($descriptor);
}

function fullyResolvedMap(Layout $layout, Blueprint $type, Site $site): ResolutionMap
{
    return new ResolutionMap(
        resolved: [
            'layout:' . $layout->getKey() => new MatchResolution(localId: (int) $layout->getKey(), strategy: 'key'),
            'type:' . $type->getKey() => new MatchResolution(localId: (int) $type->getKey(), strategy: 'key'),
            'site:' . $site->getKey() => new MatchResolution(localId: (int) $site->getKey(), strategy: 'slug'),
        ],
        unresolved: [],
    );
}

it('imports a page and rewrites shared refs', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/abc.json' => makePageDescriptor($layout, $type, $site)],
    );

    $report = (new PageImportService)->import($package, fullyResolvedMap($layout, $type, $site));

    expect($report->errors)->toBe([])
        ->and($report->isSuccess())->toBeTrue()
        ->and($report->pagesCreated)->toBe(1)
        ->and($report->pagesSkipped)->toBe(0);

    $page = Page::query()->withoutGlobalScopes()->whereKey($report->createdPageIds[0])->first();
    $page = migrationAssistantImportedPage($page);

    expect($page)->not->toBeNull()
        ->and((int) $page->getAttribute('layout_id'))->toBe((int) $layout->getKey())
        ->and((int) $page->getAttribute('site_id'))->toBe((int) $site->getKey());
});

it('remaps parent_id to the local id when both parent and child are imported', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();

    $parentJson = makePageDescriptor($layout, $type, $site, sourceId: 501);
    $childJson = makePageDescriptor($layout, $type, $site, sourceId: 502, overrides: ['parent_id' => 501]);

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: [
            'pages/parent.json' => $parentJson,
            'pages/child.json' => $childJson,
        ],
    );

    $report = (new PageImportService)->import($package, fullyResolvedMap($layout, $type, $site));

    expect($report->pagesCreated)->toBe(2);

    $pages = Page::query()->withoutGlobalScopes()->whereIn('id', $report->createdPageIds)->get();

    $child = $pages->first(fn (Page $page): bool => $page->getAttribute('parent_id') !== null);
    $parent = $pages->first(fn (Page $page): bool => $page->getAttribute('parent_id') === null);
    $child = migrationAssistantImportedPage($child);
    $parent = migrationAssistantImportedPage($parent);

    expect($child)->not->toBeNull()
        ->and($parent)->not->toBeNull()
        ->and((int) $child->getAttribute('parent_id'))->toBe((int) $parent->getKey())
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and($child->isDescendantOf($parent))->toBeTrue()
        ->and(DB::table('pages')->where('id', $child->getKey())->value('depth'))->toBe(1);
});

it('skips pages whose shared relations are unresolved', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/orphan.json' => makePageDescriptor($layout, $type, $site)],
    );

    $emptyMap = new ResolutionMap(resolved: [], unresolved: ['layout:' . $layout->getKey()]);

    $report = (new PageImportService)->import($package, $emptyMap);

    expect($report->pagesCreated)->toBe(0)
        ->and($report->pagesSkipped)->toBe(1);
});

it('reports partial import failures with structured error details', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: [
            'pages/valid.json' => makePageDescriptor($layout, $type, $site),
            'pages/broken.json' => '{invalid-json',
        ],
    );

    $report = (new PageImportService)->import($package, fullyResolvedMap($layout, $type, $site));

    expect($report->pagesCreated)->toBe(1)
        ->and($report->errors)->toHaveCount(1)
        ->and($report->structuredErrors)->toBe([
            [
                'entry' => 'pages/broken.json',
                'phase' => 'page',
                'message' => 'Syntax error',
            ],
        ])
        ->and($report->toArray()['structured_errors'])->toBe($report->structuredErrors);
});

it('gives the imported page its own copy of a picture another page has', function (): void {
    Storage::fake('public');
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();

    $holder = Page::factory()->create(['site_id' => $site->getKey()]);
    $media = $holder->addMedia(UploadedFile::fake()->image('img.png'))->toMediaCollection('hero');

    $descriptor = json_decode(makePageDescriptor($layout, $type, $site), true);
    $descriptor['media_bindings'] = [
        ['collection' => 'hero', 'ref' => 'media:' . $media->getKey()],
    ];

    $map = new ResolutionMap(
        resolved: [
            'layout:' . $layout->getKey() => new MatchResolution(localId: (int) $layout->getKey(), strategy: 'key'),
            'type:' . $type->getKey() => new MatchResolution(localId: (int) $type->getKey(), strategy: 'key'),
            'site:' . $site->getKey() => new MatchResolution(localId: (int) $site->getKey(), strategy: 'slug'),
            'media:' . $media->getKey() => new MatchResolution(localId: (int) $media->getKey(), strategy: 'checksum'),
        ],
        unresolved: [],
    );

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/media.json' => (string) json_encode($descriptor)],
    );

    $report = (new PageImportService)->import($package, $map);

    expect($report->mediaReassigned)->toBe(1);

    expect((int) $media->refresh()->getAttribute('model_id'))->toBe($holder->getKey())
        ->and(Page::query()->findOrFail($report->createdPageIds[0])->getMedia('hero'))->toHaveCount(1);
});

it('restores imported page urls onto the newly imported page', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();
    $language = $site->language;
    $sourceId = 9001;

    $existingLocalPage = Page::factory()
        ->site($site)
        ->type($type)
        ->layout($layout)
        ->create(['id' => $sourceId]);

    $descriptor = json_decode(makePageDescriptor($layout, $type, $site, sourceId: $sourceId), true, 512, JSON_THROW_ON_ERROR);
    $descriptor['owned_relations']['page_urls'] = [
        [
            'id' => 12345,
            'site_id' => $otherSite->getKey(),
            'language_id' => $language->getKey(),
            'pageable_type' => $existingLocalPage->getMorphClass(),
            'pageable_id' => $sourceId,
            'url' => '/imported-page',
            'target_url' => null,
            'status_code' => 301,
            'is_manual' => false,
            'notes' => 'Imported URL',
            'type' => null,
            'status' => true,
            'created_by' => 999,
            'updated_by' => 999,
            'deleted_by' => 999,
            'created_at' => '2001-01-01 00:00:00',
            'updated_at' => '2001-01-01 00:00:00',
            'deleted_at' => '2001-01-01 00:00:00',
        ],
    ];

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/with-url.json' => json_encode($descriptor, JSON_THROW_ON_ERROR)],
    );

    $report = (new PageImportService)->import($package, fullyResolvedMap($layout, $type, $site));

    expect($report->errors)->toBe([])
        ->and($report->pageUrlsCreated)->toBe(1);

    $importedPageId = $report->createdPageIds[0];
    $pageUrl = PageUrl::query()->where('url', '/imported-page')->firstOrFail();

    expect((int) $pageUrl->getAttribute('pageable_id'))->toBe((int) $importedPageId)
        ->and($pageUrl->getAttribute('pageable_type'))->toBe((new Page)->getMorphClass())
        ->and((int) $pageUrl->getAttribute('site_id'))->toBe((int) $site->getKey())
        ->and((int) $pageUrl->getAttribute('pageable_id'))->not->toBe((int) $existingLocalPage->getKey())
        ->and($pageUrl->getAttribute('created_by'))->not->toBe(999)
        ->and($pageUrl->trashed())->toBeFalse();
});

it('stamps imported pages and page urls with the authenticated importer', function (): void {
    // The imported page is live at once, so the importer is somebody who may publish it.
    $user = User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));
    $this->actingAs($user);

    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->withTranslations()->create();
    $language = $site->language;

    $descriptor = json_decode(makePageDescriptor($layout, $type, $site), true, 512, JSON_THROW_ON_ERROR);
    $descriptor['owned_relations']['page_urls'] = [
        [
            'language_id' => $language->getKey(),
            'url' => '/stamped-import',
            'status' => true,
        ],
    ];

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/stamped.json' => json_encode($descriptor, JSON_THROW_ON_ERROR)],
    );

    $report = (new PageImportService)->import($package, fullyResolvedMap($layout, $type, $site));

    $page = Page::query()->withoutGlobalScopes()->whereKey($report->createdPageIds[0])->firstOrFail();
    $pageUrl = PageUrl::query()->where('url', '/stamped-import')->firstOrFail();

    expect((int) $page->getAttribute('created_by'))->toBe((int) $user->getKey())
        ->and((int) $page->getAttribute('updated_by'))->toBe((int) $user->getKey())
        ->and((int) $pageUrl->getAttribute('created_by'))->toBe((int) $user->getKey())
        ->and((int) $pageUrl->getAttribute('updated_by'))->toBe((int) $user->getKey());
});

it('never writes a raw payload site_id when the site ref is missing', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $authorisedSite = Site::factory()->create();
    $victimSite = Site::factory()->create();

    // Crafted/malformed archive: the `site` shared-relation ref is omitted
    // entirely, but the untrusted attributes still carry a site_id for a
    // site the import was never authorised against.
    $descriptor = json_decode(makePageDescriptor($layout, $type, $authorisedSite, overrides: [
        'site_id' => $victimSite->getKey(),
    ]), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($descriptor) || ! is_array($descriptor['shared_relations'] ?? null)) {
        throw new LogicException('Expected page descriptor shared relations.');
    }

    unset($descriptor['shared_relations']['site']);

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/spoofed-site.json' => json_encode($descriptor, JSON_THROW_ON_ERROR)],
    );

    $map = new ResolutionMap(
        resolved: [
            'layout:' . $layout->getKey() => new MatchResolution(localId: (int) $layout->getKey(), strategy: 'key'),
            'type:' . $type->getKey() => new MatchResolution(localId: (int) $type->getKey(), strategy: 'key'),
        ],
        unresolved: [],
    );

    $report = (new PageImportService)->import($package, $map);

    expect($report->pagesCreated)->toBe(0)
        ->and($report->pagesSkipped)->toBe(1);

    expect(Page::query()->withoutGlobalScopes()->where('site_id', $victimSite->getKey())->exists())->toBeFalse();
});

it('never writes a raw payload site_id when the site ref does not resolve', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $authorisedSite = Site::factory()->create();
    $victimSite = Site::factory()->create();

    // Crafted/malformed archive: the `site` ref is present but points at a
    // ref the ResolutionMap never resolved (e.g. an unknown/forged ref),
    // while attributes.site_id still carries an unauthorised site.
    $descriptor = json_decode(makePageDescriptor($layout, $type, $authorisedSite, overrides: [
        'site_id' => $victimSite->getKey(),
    ]), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($descriptor) || ! is_array($descriptor['shared_relations'] ?? null) || ! is_array($descriptor['shared_relations']['site'] ?? null)) {
        throw new LogicException('Expected page descriptor site relation.');
    }

    $descriptor['shared_relations']['site']['ref'] = 'site:does-not-exist';

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/unresolved-site.json' => json_encode($descriptor, JSON_THROW_ON_ERROR)],
    );

    $map = new ResolutionMap(
        resolved: [
            'layout:' . $layout->getKey() => new MatchResolution(localId: (int) $layout->getKey(), strategy: 'key'),
            'type:' . $type->getKey() => new MatchResolution(localId: (int) $type->getKey(), strategy: 'key'),
        ],
        unresolved: ['site:does-not-exist'],
    );

    $report = (new PageImportService)->import($package, $map);

    expect($report->pagesCreated)->toBe(0)
        ->and($report->pagesSkipped)->toBe(1);

    expect(Page::query()->withoutGlobalScopes()->where('site_id', $victimSite->getKey())->exists())->toBeFalse();
});

it('writes the resolved site_id from the ref even when it differs from the raw payload attribute', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $authorisedSite = Site::factory()->create();
    $victimSite = Site::factory()->create();

    // The ref is present and resolves correctly to the authorised site, but
    // the raw (attacker-controlled) attributes.site_id disagrees. The
    // resolved ref must win, never the raw attribute.
    $descriptor = json_decode(makePageDescriptor($layout, $type, $authorisedSite, overrides: [
        'site_id' => $victimSite->getKey(),
    ]), true, 512, JSON_THROW_ON_ERROR);

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: ['pages/mismatched-site.json' => json_encode($descriptor, JSON_THROW_ON_ERROR)],
    );

    $report = (new PageImportService)->import($package, fullyResolvedMap($layout, $type, $authorisedSite));

    expect($report->pagesCreated)->toBe(1);

    $page = Page::query()->withoutGlobalScopes()->whereKey($report->createdPageIds[0])->firstOrFail();

    expect((int) $page->getAttribute('site_id'))->toBe((int) $authorisedSite->getKey())
        ->and((int) $page->getAttribute('site_id'))->not->toBe((int) $victimSite->getKey());
});

it('does not import internal page state from package attributes', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: [
            'pages/internal-state.json' => makePageDescriptor(
                $layout,
                $type,
                $site,
                overrides: [
                    '_lft' => 777,
                    '_rgt' => 888,
                    'created_by' => 999,
                    'updated_by' => 999,
                    'deleted_by' => 999,
                ],
            ),
        ],
    );

    $report = (new PageImportService)->import($package, fullyResolvedMap($layout, $type, $site));

    $page = Page::query()->withoutGlobalScopes()->whereKey($report->createdPageIds[0])->firstOrFail();

    $left = $page->getAttribute('_lft');
    $right = $page->getAttribute('_rgt');

    if (! is_numeric($left) || ! is_numeric($right)) {
        throw new LogicException('Expected imported nested-set bounds to be numeric.');
    }

    expect((int) $left)->not->toBe(777)
        ->and((int) $right)->not->toBe(888)
        ->and($page->getAttribute('created_by'))->not->toBe(999)
        ->and($page->getAttribute('updated_by'))->not->toBe(999)
        ->and($page->getAttribute('deleted_by'))->not->toBe(999);
});

it('never reassigns media from another site even through an explicit resolution', function (): void {
    $layout = Layout::factory()->create();
    $type = Blueprint::factory()->create();
    $site = Site::factory()->create();
    $foreignPage = Page::factory()->create();
    $media = new Media;
    $media->forceFill([
        'model_type' => $foreignPage->getMorphClass(), 'model_id' => $foreignPage->getKey(),
        'collection_name' => 'default', 'name' => 'foreign', 'file_name' => 'foreign.png',
        'mime_type' => 'image/png', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => 10,
        'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => [],
    ])->save();
    $descriptor = capell_json_array(makePageDescriptor($layout, $type, $site));
    $descriptor['media_bindings'] = [['ref' => 'media:foreign']];
    $map = fullyResolvedMap($layout, $type, $site);
    $mediaId = $media->getKey();
    throw_unless(is_int($mediaId) || is_string($mediaId), RuntimeException::class);
    $map = new ResolutionMap(resolved: [...$map->resolved, 'media:foreign' => new MatchResolution(localId: $mediaId, strategy: 'manual')], unresolved: []);
    $package = new PackageReadResult(archivePath: '', manifest: [], integrity: [], payload: ['pages/foreign.json' => json_encode($descriptor, JSON_THROW_ON_ERROR)]);
    $report = (new PageImportService)->import($package, $map);
    expect($report->mediaReassigned)->toBe(0)
        ->and($report->errors)->not->toBe([])
        ->and($media->refresh()->model_id)->toBe($foreignPage->getKey());
});
