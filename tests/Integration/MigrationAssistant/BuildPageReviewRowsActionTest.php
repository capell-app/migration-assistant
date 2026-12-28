<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\BuildPageReviewRowsAction;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * @param  array<string, mixed>  $overrides
 */
function pageReviewEnvelope(string $uuid, int $siteId, string $url, array $overrides = []): string
{
    $envelope = array_merge([
        'type' => 'page',
        'uuid' => $uuid,
        'id' => 101,
        'attributes' => ['title' => 'Imported Page'],
        'owned_relations' => [
            'page_urls' => [
                ['site_id' => $siteId, 'language_id' => 1, 'url' => $url],
            ],
        ],
        'shared_relations' => [
            'site' => ['ref' => 'site:' . $siteId],
        ],
        'media_bindings' => [],
    ], $overrides);

    return (string) json_encode($envelope);
}

function pageReviewPackage(string $path, string $contents): PackageReadResult
{
    return new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: [$path => $contents],
    );
}

function resolvedSiteMap(Site $site): ResolutionMap
{
    $siteKey = $site->getKey();

    if (! is_int($siteKey)) {
        throw new LogicException('Expected an integer site key.');
    }

    return new ResolutionMap(
        resolved: [
            'site:' . $siteKey => new MatchResolution(
                localId: $siteKey,
                strategy: 'slug',
            ),
        ],
        unresolved: [],
    );
}

it('marks row as create when no URL collision exists', function (): void {
    $site = Site::factory()->create();
    $uuid = (string) Str::uuid();

    $package = pageReviewPackage(
        sprintf('pages/%s.json', $uuid),
        pageReviewEnvelope($uuid, (int) $site->getKey(), '/fresh-page'),
    );

    $rows = (new BuildPageReviewRowsAction)->run($package, resolvedSiteMap($site));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->uuid)->toBe($uuid)
        ->and($rows[0]->primaryUrl)->toBe('/fresh-page')
        ->and($rows[0]->resolvedSiteId)->toBe((int) $site->getKey())
        ->and($rows[0]->collisionState)->toBe(PageReviewRow::COLLISION_NONE)
        ->and($rows[0]->suggestedAction)->toBe(PageReviewRow::ACTION_CREATE)
        ->and($rows[0]->conflictMessages)->toBe([]);
});

it('flags URL collisions against live pages and suggests update', function (): void {
    $site = Site::factory()->create();
    $uuid = (string) Str::uuid();

    $row = [
        'site_id' => $site->getKey(),
        'language_id' => 1,
        'url' => '/already-live',
        'status' => true,
        'pageable_type' => 'page',
        'pageable_id' => 9999,
        'type' => 'alias',
        'is_manual' => 0,
        'status_code' => 200,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    if (Schema::hasColumn('page_urls', 'workspace_id')) {
        $row['workspace_id'] = 0;
    }

    DB::table('page_urls')->insert($row);

    $package = pageReviewPackage(
        sprintf('pages/%s.json', $uuid),
        pageReviewEnvelope($uuid, (int) $site->getKey(), '/already-live'),
    );

    $rows = (new BuildPageReviewRowsAction)->run($package, resolvedSiteMap($site));

    expect($rows[0]->collisionState)->toBe(PageReviewRow::COLLISION_URL_LIVE)
        ->and($rows[0]->suggestedAction)->toBe(PageReviewRow::ACTION_UPDATE)
        ->and($rows[0]->conflictMessages)->not->toBeEmpty();
});

it('names the site a page goes to, and the site in the file when it is not here', function (): void {
    $site = Site::factory()->create(['name' => 'Acme Weddings']);
    $uuid = (string) Str::uuid();
    $ref = 'site:' . $site->getKey();
    $package = new PackageReadResult(archivePath: '', manifest: [], integrity: [], payload: [
        sprintf('pages/%s.json', $uuid) => pageReviewEnvelope($uuid, (int) $site->getKey(), '/about'),
        'relations/sites/1.json' => (string) json_encode(['type' => 'site', 'ref' => $ref, 'id' => 1, 'attributes' => ['name' => 'Acme before the move']]),
    ]);

    $here = (new BuildPageReviewRowsAction)->run($package, resolvedSiteMap($site));
    $missing = (new BuildPageReviewRowsAction)->run($package, new ResolutionMap(resolved: [], unresolved: []));

    expect($here[0]->toArray()['site_name'])->toBe('Acme Weddings')
        ->and($missing[0]->toArray()['site_name'])->toBe('Acme before the move');
});
