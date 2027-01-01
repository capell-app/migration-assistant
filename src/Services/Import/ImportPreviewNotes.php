<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Enums\PackageType;
use Capell\MigrationAssistant\Support\ImporterRights;
use Capell\MigrationAssistant\Support\ImportNotes;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/** Says before an import what will not arrive, by reading every page as the import will. */
final readonly class ImportPreviewNotes
{
    public function __construct(
        private MigrationAssistantContextResolver $context,
        private PageImportService $importer,
        private ImporterRights $rights,
    ) {}

    /**
     * @param  array<array-key, mixed>  $actions  Decided action by page uuid.
     * @param  int|null  $targetContextId  The draft the import will write into, where nothing reaches visitors yet.
     * @return array{warnings: list<string>, blocking: list<string>}
     */
    public function for(PackageReadResult $package, ResolutionMap $map, array $actions, ?int $targetContextId = null): array
    {
        return $this->context->wrap(fn (): array => $this->read($package, $map, $actions), $targetContextId);
    }

    /**
     * @param  array<array-key, mixed>  $actions
     * @return array{warnings: list<string>, blocking: list<string>}
     */
    private function read(PackageReadResult $package, ResolutionMap $map, array $actions): array
    {
        $notes = new ImportNotes;
        $reader = ImportedPageReader::for($package, $map, $notes);
        $createsSites = $this->createsSites($package);
        $blocking = [...$this->missingHere($package, $map, $reader), ...($createsSites ? $this->siteProblems($package, $map, $notes, $reader) : [])];
        $blocking[] = $reader->repeatedPageNumber();

        foreach ($package->payload as $path => $contents) {
            $descriptor = str_starts_with($path, 'pages/') ? $this->decode($contents) : null;

            if ($descriptor === null) {
                continue;
            }

            $uuid = $descriptor['uuid'] ?? null;

            $action = is_string($uuid) ? ($actions[$uuid] ?? null) : null;

            if ($action === PageReviewRow::ACTION_SKIP) {
                continue;
            }

            $updates = $action === PageReviewRow::ACTION_UPDATE;
            $existing = $updates ? $this->existingPage($descriptor, $map, $reader) : null;

            // The import itself says why a page may not be edited at all.
            if ($existing instanceof Page && Gate::allows('update', $existing) && $this->rights->needsReview($existing)) {
                $reader->noteLeftForReview($descriptor);

                continue;
            }

            $blocking[] = $this->importer->layoutRefusal($descriptor, $map, $reader);
            $attributes = is_array($descriptor['attributes'] ?? null) ? array_filter($descriptor['attributes'], is_string(...), ARRAY_FILTER_USE_KEY) : [];
            $reader->cleanAttributes($attributes, $descriptor, $existing);
            $contents = $reader->read($descriptor, ! $updates, $existing);
            $arriving = $updates || ! $contents->complete
                ? null
                : $this->importer->preparedAttributes($descriptor, $map, $createsSites ? ImporterRights::SITE_TO_CREATE : null);

            if ($arriving !== null && $this->importer->waitsForReview($arriving)) {
                $reader->noteDraftForReview($descriptor);
            }
        }

        return ['warnings' => $notes->messages(), 'blocking' => array_values(array_unique(array_filter($blocking, is_string(...))))];
    }

    /** @param  array<string, mixed>  $descriptor */
    private function existingPage(array $descriptor, ResolutionMap $map, ImportedPageReader $reader): ?Page
    {
        $ref = data_get($descriptor, 'shared_relations.site.ref');

        try {
            return $this->importer->matchingPage($descriptor, $map->localIdFor(is_string($ref) ? $ref : ''), $reader);
        } catch (RuntimeException) {
            // The import itself says why it cannot find the page.
            return null;
        }
    }

    /**
     * What the pages cannot do without and this website lacks. The import refuses such a file.
     *
     * @return list<string>
     */
    private function missingHere(PackageReadResult $package, ResolutionMap $map, ImportedPageReader $reader): array
    {
        $createsSites = $this->createsSites($package);
        $messages = [];

        foreach ($package->payload as $path => $contents) {
            $shared = str_starts_with($path, 'pages/') ? data_get($this->decode($contents), 'shared_relations') : null;

            foreach (['site' => 'site_missing', 'layout' => 'layout_missing', 'type' => 'type_missing'] as $kind => $message) {
                $ref = data_get($shared, $kind . '.ref');

                if (! is_string($ref) || $map->localIdFor($ref) !== null || ($kind === 'site' && $createsSites)) {
                    continue;
                }

                $key = Str::limit(strip_tags(Str::after($ref, ':')), 80);
                $name = data_get($reader->relation($ref), 'attributes.name');
                $messages[] = (string) __('migration-assistant::imports.' . $message, ['name' => is_string($name) ? Str::limit(strip_tags($name), 80) : $key, 'key' => $key]);
            }
        }

        return array_values(array_unique($messages));
    }

    /**
     * What stands in the way of the sites this import would create.
     *
     * @return list<string>
     */
    private function siteProblems(PackageReadResult $package, ResolutionMap $map, ImportNotes $notes, ImportedPageReader $reader): array
    {
        $sites = new ImportedSiteReader($notes);
        $problems = [];
        $local = [];

        foreach ($package->payload as $path => $contents) {
            $descriptor = str_starts_with($path, 'relations/sites/') ? $this->decode($contents) : null;
            $sourceId = $descriptor['id'] ?? null;
            $ref = $descriptor['ref'] ?? null;

            if (is_string($ref) && (is_int($sourceId) || is_string($sourceId))) {
                $local[$sourceId] = Site::query()->find($map->localIdFor($ref));
            }
        }

        foreach ($package->payload as $path => $contents) {
            $descriptor = str_starts_with($path, 'relations/site') ? $this->decode($contents) : null;

            if ($descriptor === null || ! is_string($descriptor['ref'] ?? null) || $map->localIdFor($descriptor['ref']) !== null) {
                continue;
            }

            if (str_starts_with($path, 'relations/site-domains/')) {
                $sourceId = data_get($descriptor, 'attributes.site_id');
                $site = is_int($sourceId) || is_string($sourceId) ? ($local[$sourceId] ?? null) : null;

                if (! $site instanceof Site || $sites->mayAddDomain($descriptor, $site)) {
                    $sites->domainLanguage($descriptor);
                }

                continue;
            }

            try {
                $sites->mustBeAllowed($descriptor);
                $sites->references($descriptor);
                $sites->attributes($descriptor, $reader);
            } catch (RuntimeException $exception) {
                $problems[] = $exception->getMessage();
            }
        }

        return $problems;
    }

    private function createsSites(PackageReadResult $package): bool
    {
        return ($package->manifest['package_type'] ?? null) === PackageType::SiteExport->value;
    }

    /** @return array<string, mixed>|null */
    private function decode(string $contents): ?array
    {
        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? array_filter($decoded, is_string(...), ARRAY_FILTER_USE_KEY) : null;
    }
}
