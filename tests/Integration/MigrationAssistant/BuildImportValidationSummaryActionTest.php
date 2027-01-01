<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\BuildImportValidationSummaryAction;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Filament\Pages\ImportPagesPage;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * @param  array<string, mixed>  $overrides
 */
function validationEnvelope(string $uuid, int $siteId, string $url, array $overrides = []): string
{
    return (string) json_encode(array_merge([
        'type' => 'page',
        'uuid' => $uuid,
        'attributes' => ['title' => 'Imported'],
        'owned_relations' => [
            'page_urls' => [
                ['site_id' => $siteId, 'language_id' => 1, 'url' => $url],
            ],
        ],
        'shared_relations' => [
            'site' => ['ref' => 'site:' . $siteId],
        ],
    ], $overrides));
}

function validationPackage(string $uuid, int $siteId, string $url): PackageReadResult
{
    return new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: [sprintf('pages/%s.json', $uuid) => validationEnvelope($uuid, $siteId, $url)],
    );
}

function siteResolvedMap(Site $site): ResolutionMap
{
    return new ResolutionMap(
        resolved: [
            'site:' . $site->getKey() => new MatchResolution(
                localId: (int) $site->getKey(),
                strategy: 'slug',
            ),
        ],
        unresolved: [],
    );
}

it('produces clean counts for a basic package', function (): void {
    $site = Site::factory()->create();
    $uuid = (string) Str::uuid();

    $summary = (new BuildImportValidationSummaryAction)->run(
        package: validationPackage($uuid, (int) $site->getKey(), '/fresh'),
        map: siteResolvedMap($site),
        pageDecisions: [$uuid => ['action' => PageReviewRow::ACTION_CREATE]],
    );

    expect($summary->pages)->toBe(['create' => 1, 'update' => 0, 'skip' => 0])
        ->and($summary->relations['match'])->toBe(1)
        ->and($summary->blockingErrors)->toBe([])
        ->and($summary->isClean())->toBeTrue();
});

it('buckets media into import vs reuse based on resolution', function (): void {
    $site = Site::factory()->create();
    $uuid = (string) Str::uuid();

    $siteRef = 'site:' . $site->getKey();
    $resolvedMediaRef = 'media:100';
    $unresolvedMediaRef = 'media:200';

    $package = new PackageReadResult(
        archivePath: '',
        manifest: [],
        integrity: [],
        payload: [
            sprintf('pages/%s.json', $uuid) => validationEnvelope($uuid, (int) $site->getKey(), '/media'),
            'relations/media/100.json' => (string) json_encode(['ref' => $resolvedMediaRef]),
            'relations/media/200.json' => (string) json_encode(['ref' => $unresolvedMediaRef]),
        ],
    );

    $map = new ResolutionMap(
        resolved: [
            $siteRef => new MatchResolution(localId: (int) $site->getKey(), strategy: 'slug'),
            $resolvedMediaRef => new MatchResolution(localId: 500, strategy: 'checksum'),
        ],
        unresolved: [$unresolvedMediaRef],
    );

    $summary = (new BuildImportValidationSummaryAction)->run(
        package: $package,
        map: $map,
        pageDecisions: [$uuid => ['action' => PageReviewRow::ACTION_CREATE]],
    );

    expect($summary->media)->toBe(['import' => 1, 'reuse' => 1]);
});

it('says that a live page already uses the address, and does not stop the import for it', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->language($language)->withTranslations($language)->create();
    $page = Page::factory()->site($site)->withTranslations($language, slug: '/collision-review')->create();
    $uuid = (string) Str::uuid();
    $map = new ResolutionMap(resolved: [
        'site:' . $site->getKey() => new MatchResolution(localId: (int) $site->getKey(), strategy: 'slug'),
    ], unresolved: []);
    $summary = (new BuildImportValidationSummaryAction)->run(
        validationPackage($uuid, (int) $site->getKey(), '/collision-review'),
        $map,
        [$uuid => ['action' => PageReviewRow::ACTION_CREATE]],
    );

    // The file also holds no words, which adds one warning for the page and one for its age.
    expect($summary->warnings)->toHaveCount(3)
        ->and($summary->warnings)->toContain(__('migration-assistant::imports.address_taken_live', ['page' => 'Imported']))
        ->and($summary->blockingErrors)->toBe([])
        ->and($summary->isClean())->toBeTrue()
        ->and($summary->pages['create'])->toBe(1)
        ->and($page->fresh())->not->toBeNull();

    $this->actingAsAdmin();
    $view = Livewire::test(ImportPagesPage::class)
        ->set('validationSummary', $summary->toArray())
        ->set('step', ImportPagesPage::STEP_VALIDATE);
    foreach ($summary->warnings as $warning) {
        $view->assertSee($warning);
    }

    $view->assertSee(__('migration-assistant::imports.journey.warning_decisions'));
});
