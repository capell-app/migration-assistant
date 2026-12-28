<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Contracts\PageCollisionDetector;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Enums\PackageType;
use Capell\MigrationAssistant\Services\Import\ImportedPageReader;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageUrlCollisionDetector;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Support\ImportNotes;
use Illuminate\Support\Str;
use JsonException;

/**
 * Decodes the `pages/*.json` entries in an import package into the per-row
 * data shown in the H2.1 wizard "Review" step.
 *
 * Core is collision-agnostic — it extracts URL/site data and defers to an
 * injected {@see PageCollisionDetector} to compute collision state. The
 * default {@see NullPageCollisionDetector} reports no collisions; packages
 * that care about live/draft overlap bind their own detector.
 *
 * The incoming site is looked up via the shared-relation ref in the
 * page's envelope (`shared_relations.site.ref`) and resolved through
 * {@see ResolutionMap} so tuple-level (site, language, url) matching can
 * happen once site imports are supported.
 */
final readonly class BuildPageReviewRowsAction
{
    public function __construct(
        private PageCollisionDetector $detector = new PageUrlCollisionDetector,
    ) {}

    /**
     * @return list<PageReviewRow>
     */
    public function run(PackageReadResult $package, ResolutionMap $map): array
    {
        $rows = [];
        $siteNames = [];
        $createsSites = ($package->manifest['package_type'] ?? null) === PackageType::SiteExport->value;
        // What cannot arrive is said once, in the validation step, so the notes made here are dropped.
        $reader = ImportedPageReader::for($package, $map, new ImportNotes);

        foreach ($package->payload as $entryPath => $contents) {
            if (! str_starts_with($entryPath, 'pages/')) {
                continue;
            }

            if (! str_ends_with($entryPath, '.json')) {
                continue;
            }

            try {
                /** @var array<string, mixed> $envelope */
                $envelope = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (($envelope['type'] ?? null) !== 'page') {
                continue;
            }

            $uuid = is_string($envelope['uuid'] ?? null) ? $envelope['uuid'] : null;
            if ($uuid === null) {
                continue;
            }

            $attributes = is_array($envelope['attributes'] ?? null) ? $envelope['attributes'] : [];
            $title = array_find(
                [$attributes['title'] ?? null, data_get($envelope, 'owned_relations.translations.0.title'), $attributes['name'] ?? null],
                static fn (mixed $value): bool => is_string($value) && trim($value) !== '',
            );

            $siteRef = null;
            $sharedRelations = $envelope['shared_relations'] ?? null;
            if (is_array($sharedRelations) && is_array($sharedRelations['site'] ?? null)) {
                $candidate = $sharedRelations['site']['ref'] ?? null;
                $siteRef = is_string($candidate) ? $candidate : null;
            }

            $resolvedSiteId = null;
            if ($siteRef !== null) {
                $localId = $map->localIdFor($siteRef);
                if (is_int($localId)) {
                    $resolvedSiteId = $localId;
                } elseif (is_string($localId) && ctype_digit($localId)) {
                    $resolvedSiteId = (int) $localId;
                }
            }

            if ($siteRef !== null) {
                $siteNames[$siteRef] ??= $this->siteName($siteRef, $resolvedSiteId, $reader);
            }

            $urls = $this->extractUrls($reader->addressesToFind($envelope));
            $primaryUrl = $urls === [] ? null : $urls[0]['url'];

            // The import creates this site, so nothing here can have its addresses yet. The site number
            // in the file belongs to the other install, and may be a different site on this one.
            [$collisionState, $conflictMessages, $suggestedAction] = $createsSites && $resolvedSiteId === null
                ? [PageReviewRow::COLLISION_NONE, [], PageReviewRow::ACTION_CREATE]
                : $this->detector->detect($urls, $resolvedSiteId);

            $rows[] = new PageReviewRow(
                uuid: $uuid,
                title: $title,
                primaryUrl: $primaryUrl,
                resolvedSiteId: $resolvedSiteId,
                siteRef: $siteRef,
                urls: $urls,
                collisionState: $collisionState,
                conflictMessages: $conflictMessages,
                suggestedAction: $suggestedAction,
                siteName: $siteRef === null ? null : $siteNames[$siteRef],
            );
        }

        return $rows;
    }

    /** The site here that the page goes to, or else the name the file has for its own. */
    private function siteName(string $ref, ?int $siteId, ImportedPageReader $reader): ?string
    {
        $name = $siteId === null ? data_get($reader->relation($ref), 'attributes.name') : Site::query()->whereKey($siteId)->value('name');

        return is_string($name) && trim($name) !== '' ? Str::limit(strip_tags($name), 80) : null;
    }

    /**
     * @param  list<array<array-key, mixed>>  $addresses  With the language ids of this install.
     * @return list<array{site_id: int|null, language_id: int|null, url: string}>
     */
    private function extractUrls(array $addresses): array
    {
        $urls = [];
        foreach ($addresses as $row) {
            $url = $row['url'] ?? null;
            if (! is_string($url)) {
                continue;
            }

            if ($url === '') {
                continue;
            }

            $siteId = is_int($row['site_id'] ?? null) ? $row['site_id'] : null;
            $languageId = is_int($row['language_id'] ?? null) ? $row['language_id'] : null;

            $urls[] = [
                'site_id' => $siteId,
                'language_id' => $languageId,
                'url' => $url,
            ];
        }

        return $urls;
    }
}
