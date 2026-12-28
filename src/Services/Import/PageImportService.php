<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\MigrationAssistantRowContributor;
use Capell\MigrationAssistant\Contracts\NullMigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\NullMigrationAssistantRowContributor;
use Capell\MigrationAssistant\Contracts\PageDraftCopier;
use Capell\MigrationAssistant\Data\ImportedPageContents;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Exceptions\UnsupportedImportedMediaException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImporterRights;
use Capell\MigrationAssistant\Support\ImportNotes;
use Capell\MigrationAssistant\Support\ImportTarget;
use Capell\MigrationAssistant\Support\PageTreeTurn;
use Capell\MigrationAssistant\Support\UploadedPicture;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Applies a read page-export package to the local database, writing Page
 * records into the given target context.
 *
 * Write flow per transaction:
 *   1. Pass 1 — per descriptor, create a Page, update the matching one or skip it,
 *      as the reviewed page decision says, recording source-id → local-id.
 *   2. Pass 2 — rewrite parent_id using the source→local table.
 *   3. Per-page, a parent before its children — write the words, restore the page's own
 *      PageUrl rows, add tags and rebind Media owners.
 *   4. Add aliases and redirects, once every page has its own address.
 *
 * What a page brings along is read by {@see ImportedPageReader}, which cleans it and notes
 * everything that does not arrive. A new page without its words stays a draft, and so does one
 * from somebody who may not publish; a page visitors see is not changed for that person at all.
 * Callers that authorised the target themselves hand over prepared pages and skip that reading.
 */
final readonly class PageImportService
{
    public function __construct(
        private MigrationAssistantContextResolver $contextResolver = new NullMigrationAssistantContextResolver,
        private MigrationAssistantRowContributor $rowContributor = new NullMigrationAssistantRowContributor,
        private ImporterRights $rights = new ImporterRights,
    ) {}

    /**
     * @param  array<array-key, mixed>  $pageDecisions  Reviewed decisions keyed by page envelope uuid; a page without one is created.
     * @param  Authenticatable|null  $importer  Who imports, when that is not the person signed in, as in a command.
     * @param  (Closure(list<int>): mixed)|null  $afterCreating  Given the new pages before anybody else can see or change them.
     */
    public function import(
        PackageReadResult $package,
        ResolutionMap $resolutionMap,
        ?int $targetContextId = null,
        ?int $authorizedSiteId = null,
        ?int $mediaImportSessionId = null,
        array $pageDecisions = [],
        ?Authenticatable $importer = null,
        ?Closure $afterCreating = null,
    ): ImportExecutionReport {
        $created = [];
        $updated = [];
        $skipped = 0;
        $errors = [];
        $structuredErrors = [];
        $urlsCreated = 0;
        $mediaReassigned = 0;
        $notes = new ImportNotes;
        $reader = $authorizedSiteId === null ? ImportedPageReader::for($package, $resolutionMap, $notes) : null;
        $writer = resolve(ImportedPageWriter::class);
        $refusal = $reader?->repeatedPageNumber();

        if ($refusal !== null) {
            return ImportExecutionReport::refused($refusal);
        }

        return $this->contextResolver->wrap(function () use (
            $reader,
            $writer,
            $notes,
            $package,
            $resolutionMap,
            $authorizedSiteId,
            $mediaImportSessionId,
            $pageDecisions,
            $importer,
            $targetContextId,
            $afterCreating,
            &$created,
            &$updated,
            &$skipped,
            &$errors,
            &$structuredErrors,
            &$urlsCreated,
            &$mediaReassigned,
        ): ImportExecutionReport {
            $write = function () use (
                $reader,
                $writer,
                $notes,
                $package,
                $resolutionMap,
                $authorizedSiteId,
                $mediaImportSessionId,
                $pageDecisions,
                $importer,
                $targetContextId,
                $afterCreating,
                &$created,
                &$updated,
                &$skipped,
                &$errors,
                &$structuredErrors,
                &$urlsCreated,
                &$mediaReassigned,
            ): void {
                PageTreeTurn::take(DB::connection());
                ImportTarget::holdOpen($targetContextId);

                /** @var array<string, array<string, mixed>> $descriptorsByPath */
                $descriptorsByPath = [];
                /** @var array<string, int> $localIdByPath The page each entry was written to. One that was not written has none. */
                $localIdByPath = [];
                /** @var array<int|string, int|string> $sourceIdToLocalId */
                $sourceIdToLocalId = [];
                /** @var array<int|string, int|string> $replacedByLocalId Updated page → the row it was matched as. */
                $replacedByLocalId = [];
                /** @var array<int|string, int|string> $keptBySourceId Skipped page → the page that is here already. */
                $keptBySourceId = [];
                /** @var array<string, ImportedPageContents> $contentsByPath */
                $contentsByPath = [];

                foreach ($package->payload as $entryPath => $contents) {
                    if (! str_starts_with($entryPath, 'pages/')) {
                        continue;
                    }

                    try {
                        $descriptor = $this->decode($contents);
                        $descriptorsByPath[$entryPath] = $descriptor;

                        $action = $this->decidedAction($descriptor, $pageDecisions);
                        $attributes = $action === PageReviewRow::ACTION_SKIP
                            ? null
                            : $this->preparedAttributes($descriptor, $resolutionMap, $authorizedSiteId);
                        $sourceId = $this->extractSourceId($descriptor);
                        if ($attributes === null) {
                            $skipped++;
                            $kept = $sourceId === null ? null : $this->keptPageId($descriptor, $resolutionMap, $reader);

                            if ($kept !== null) {
                                $keptBySourceId[$sourceId] = $kept;
                            }

                            continue;
                        }

                        $existing = $action === PageReviewRow::ACTION_UPDATE
                            ? $this->matchingPage($descriptor, $attributes['site_id'], $reader)
                            : null;

                        if ($existing instanceof Page) {
                            throw_unless(Gate::allows('update', $existing), RuntimeException::class, (string) __('migration-assistant::imports.update_page_forbidden'));

                            if ($this->rights->needsReview($existing)) {
                                $reader?->noteLeftForReview($descriptor);
                                $skipped++;

                                if ($sourceId !== null) {
                                    $keptBySourceId[$sourceId] = $existing->id;
                                }

                                continue;
                            }
                        }

                        if ($reader instanceof ImportedPageReader) {
                            $problem = $this->layoutRefusal($descriptor, $resolutionMap, $reader);
                            throw_if($problem !== null, RuntimeException::class, (string) $problem);
                            $attributes = $reader->cleanAttributes($attributes, $descriptor, $existing);
                            [$attributes, $stored] = $this->withStoredPicture($package, $attributes, $descriptor, $reader, $existing);
                            $mediaReassigned += $stored;
                        }

                        if ($existing instanceof Page) {
                            $contentsByPath[$entryPath] = $reader?->read($descriptor, false, $existing);
                            $pageId = $this->updatePage($existing, $attributes, $writer);
                            $updated[] = $pageId;
                            $replacedByLocalId[$pageId] = $existing->id;
                        } else {
                            $contentsByPath[$entryPath] = $reader?->read($descriptor);

                            // A page that lost its words is not one to show to visitors.
                            if ($contentsByPath[$entryPath]?->complete === false) {
                                $attributes['visible_from'] = PublishSentinel::draftValue();
                            } elseif (($reader instanceof ImportedPageReader || $importer instanceof Authenticatable) && $this->waitsForReview($attributes, $importer)) {
                                $attributes['visible_from'] = PublishSentinel::draftValue();
                                $reader instanceof ImportedPageReader
                                    ? $reader->noteDraftForReview($descriptor)
                                    : $notes->add('review_draft', is_string($attributes['name'] ?? null) ? $attributes['name'] : $entryPath);
                            }

                            $pageId = $this->writePage($descriptor, $attributes, $authorizedSiteId);
                            $created[] = $pageId;
                        }

                        $localIdByPath[$entryPath] = $pageId;

                        if ($sourceId !== null) {
                            $sourceIdToLocalId[$sourceId] = $pageId;
                        }
                    } catch (Throwable $e) {
                        $this->stopIfUndone($e);
                        $this->recordError($errors, $structuredErrors, $entryPath, 'page', $e);
                    }
                }

                // A page's address is made from the pages above it, so those are written first.
                foreach ($this->parentsFirst($descriptorsByPath) as $entryPath => $descriptor) {
                    $localId = $localIdByPath[$entryPath] ?? null;
                    if ($localId === null) {
                        continue;
                    }

                    $replaced = $replacedByLocalId[$localId] ?? null;
                    $contents = $contentsByPath[$entryPath] ?? null;

                    try {
                        // An updated page keeps its place in the page tree.
                        if ($replaced === null) {
                            $this->remapParent($localId, $descriptor, $sourceIdToLocalId + $keptBySourceId, $reader);
                        }

                        if ($contents instanceof ImportedPageContents) {
                            $page = Page::query()->findOrFail($localId);
                            $writer->words($page, $contents);
                            $writer->tags($page, $contents->tagIds);
                            $writer->versionAfter($page);
                        }

                        // Only a caller that checked the site itself has no reader. Everybody else gets what was read, and nothing else.
                        $addresses = $reader instanceof ImportedPageReader ? $contents->addresses ?? [] : ($this->exportedPageUrls($descriptor));
                        $urlsCreated += $this->restorePageUrls($localId, $addresses, $replaced, $contents === null ? null : $writer);
                        $mediaReassigned += $this->rebindMedia($localId, $descriptor, $resolutionMap, $mediaImportSessionId, $replaced, $reader, $writer);
                    } catch (Throwable $e) {
                        $this->stopIfUndone($e);
                        $this->recordError($errors, $structuredErrors, $entryPath, 'owned-relations', $e);

                        if ($replaced === null && $contents instanceof ImportedPageContents) {
                            $writer->hide($localId);
                        }

                        unset($contentsByPath[$entryPath]);
                    }
                }

                foreach (array_keys($descriptorsByPath) as $entryPath) {
                    $localId = $localIdByPath[$entryPath] ?? null;
                    $contents = $contentsByPath[$entryPath] ?? null;

                    if ($localId === null || ! $reader instanceof ImportedPageReader || ! $contents instanceof ImportedPageContents) {
                        continue;
                    }

                    try {
                        $urlsCreated += $this->addExtraAddresses($localId, $contents->extraAddresses, $reader);
                    } catch (Throwable $e) {
                        $this->stopIfUndone($e);
                        $this->recordError($errors, $structuredErrors, $entryPath, 'owned-relations', $e);
                    }
                }

                if ($afterCreating instanceof Closure && $created !== []) {
                    $afterCreating($created);
                }
            };

            // Each page gets one version of how the import leaves it, however often it is saved on the way.
            DB::transaction(static fn () => resolve(PageRevisionBatch::class)->run($write));

            return new ImportExecutionReport(
                pagesCreated: count($created),
                pagesSkipped: $skipped,
                createdPageIds: $created,
                errors: $errors,
                pageUrlsCreated: $urlsCreated,
                mediaReassigned: $mediaReassigned,
                structuredErrors: $structuredErrors,
                updatedPageIds: $updated,
                notes: $notes->messages(),
            );
        }, $targetContextId);
    }

    /**
     * The one page on the target site that is the exported page: the same page by uuid, or the
     * page that holds one of its canonical URLs.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function matchingPage(array $descriptor, mixed $siteId, ?ImportedPageReader $reader): Page
    {
        $pages = $this->matchingPages($descriptor, $siteId, $reader);

        throw_if($pages->isEmpty(), RuntimeException::class, (string) __('migration-assistant::imports.update_page_missing'));
        throw_if($pages->count() > 1, RuntimeException::class, (string) __('migration-assistant::imports.update_page_ambiguous'));

        return $pages->firstOrFail();
    }

    /**
     * Every page on the target site with the uuid or one of the canonical URLs of the exported page.
     *
     * @param  array<string, mixed>  $descriptor
     * @return Collection<int, Page>
     */
    public function matchingPages(array $descriptor, mixed $siteId, ?ImportedPageReader $reader): Collection
    {
        $uuid = $descriptor['uuid'] ?? null;
        $ids = is_string($uuid) && $uuid !== ''
            ? Page::query()->where('site_id', $siteId)->where('uuid', $uuid)->pluck('id')->all()
            : [];

        foreach ($reader?->addressesToFind($descriptor) ?? $this->exportedPageUrls($descriptor) as $url) {
            if (($url['type'] ?? null) !== null) {
                continue;
            }

            array_push($ids, ...PageUrl::query()
                ->where('pageable_type', (new Page)->getMorphClass())
                ->where('site_id', $siteId)
                ->where('language_id', $url['language_id'] ?? null)
                ->where('url', $url['url'] ?? null)
                ->whereNull('type')
                ->pluck('pageable_id')
                ->all());
        }

        return Page::query()->whereKey($ids)->where('site_id', $siteId)->get();
    }

    /**
     * Whether a new page would reach visitors though the person importing may not publish it.
     *
     * @param  array<string, mixed>  $attributes  As {@see self::preparedAttributes()} gives them.
     */
    public function waitsForReview(array $attributes, ?Authenticatable $importer = null): bool
    {
        $page = (new Page)->forceFill($attributes);
        $type = Page::getDefaultType(null);
        $page->blueprint_id ??= $type instanceof Blueprint ? $type->id : null;

        // Without a page type there is no page to publish. Creating it says so.
        return $page->blueprint !== null && $this->rights->needsReview($page, $importer);
    }

    /**
     * Why a page cannot have the layout it asks for, or null. The page editor offers only layouts of
     * the page's own site and shared ones.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function layoutRefusal(array $descriptor, ResolutionMap $map, ImportedPageReader $reader): ?string
    {
        [$layoutId, $siteId] = array_map(static function (string $relation) use ($descriptor, $map): int|string|null {
            $ref = data_get($descriptor, 'shared_relations.' . $relation . '.ref');

            return is_string($ref) ? $map->localIdFor($ref) : null;
        }, ['layout', 'site']);
        $layout = $layoutId === null ? null : Layout::query()->whereKey($layoutId)->first();

        // A site the import still has to create has no layouts yet, so only a shared one fits.
        return $layout instanceof Layout && $layout->site_id !== null && (string) $layout->site_id !== (string) $siteId
            ? (string) __('migration-assistant::imports.layout_other_site', ['name' => Str::limit(strip_tags($layout->name), 80), 'page' => $reader->name($descriptor)])
            : null;
    }

    /**
     * The attributes a descriptor may write, or null when its site, layout or type did not resolve.
     *
     * @param  array<string, mixed>  $descriptor
     * @return array<string, mixed>|null
     */
    public function preparedAttributes(array $descriptor, ResolutionMap $map, ?int $authorizedSiteId): ?array
    {
        $attributes = is_array($descriptor['attributes'] ?? null) ? $descriptor['attributes'] : [];
        $shared = is_array($descriptor['shared_relations'] ?? null) ? $descriptor['shared_relations'] : [];

        // The target site is a security boundary, not an ordinary shared
        // relation: it must ALWAYS come from the archive's `site` ref once
        // resolved through the (human-reviewed, permission-checked)
        // ResolutionMap, never from a raw `attributes['site_id']` value in
        // the untrusted payload. A legitimately exported package always
        // carries this ref (see DependencyGraphBuilder::collectSites()); an
        // archive that omits it, or whose ref never resolved, is either
        // malformed or was crafted to smuggle an arbitrary site_id straight
        // through the whitelist below. Either way the page is refused
        // outright rather than silently written to whatever site_id the
        // payload happens to carry.
        //
        // $authorizedSiteId is a separate, narrow exception: it is never
        // read from the descriptor/payload, only supplied by a caller that
        // has independently authorized a single target site before calling
        // import() at all (see ExecuteExternalPageImportAction, which
        // resolves it via AuthorizeExternalPageImportTargetAction). Archive
        // imports never pass it, so the untrusted-payload refusal above is
        // unchanged for that path.
        $siteRelation = $shared['site'] ?? null;
        $siteRef = is_array($siteRelation) && is_string($siteRelation['ref'] ?? null)
            ? $siteRelation['ref']
            : null;
        $siteId = is_string($siteRef) ? $map->localIdFor($siteRef) : null;
        $siteId ??= $authorizedSiteId;
        if ($siteId === null) {
            return null;
        }

        $rewrites = [
            'layout' => 'layout_id',
            'type' => 'blueprint_id',
        ];

        foreach ($rewrites as $relationKey => $column) {
            $ref = $shared[$relationKey]['ref'] ?? null;
            if (! is_string($ref)) {
                // The number in the file is one of the other install. Only a caller that checked the site itself gives one of ours.
                if ($authorizedSiteId === null || $authorizedSiteId === ImporterRights::SITE_TO_CREATE) {
                    unset($attributes[$column]);
                }

                continue;
            }

            $localId = $map->localIdFor($ref);
            if ($localId === null) {
                return null;
            }

            $attributes[$column] = $localId;
        }

        unset(
            $attributes['id'],
            $attributes['uuid'],
            $attributes['_lft'],
            $attributes['_rgt'],
            $attributes['created_by'],
            $attributes['updated_by'],
            $attributes['deleted_by'],
            $attributes['created_at'],
            $attributes['updated_at'],
            $attributes['deleted_at'],
        );

        $attributes = $this->rowContributor->normalizeIncomingRow($attributes);
        $attributes = array_intersect_key($attributes, array_flip($this->importablePageAttributes()));

        // parent_id is written in pass 2 once the source → local map is built.
        $attributes['parent_id'] = null;

        // The `admin` JSON column holds admin-panel metadata that can flag a page
        // as a protected/system record and seed admin-resource behaviour. It must
        // never be honoured from an untrusted import package — set it server-side
        // to a non-elevated default rather than letting the payload control it.
        $attributes['admin'] = null;

        // site_id is deliberately not part of importablePageAttributes(): it is
        // always the resolved, authorised value computed above, never a value
        // read out of the untrusted payload.
        $attributes['site_id'] = $siteId;

        // Source publication status must remain effective without an editorial package.
        $meta = $attributes['meta'] ?? null;
        if (is_array($meta) && array_key_exists('status', $meta) && (! is_string($meta['status']) || strtolower(trim($meta['status'])) !== 'publish')) {
            $attributes['visible_from'] = PublishSentinel::draftValue();
        }

        return $attributes;
    }

    /**
     * After a deadlock the database has undone every page of this import, so what followed would be written one by
     * one and the report would name pages that are gone.
     */
    private function stopIfUndone(Throwable $throwable): void
    {
        throw_if(resolve(ConcurrencyErrorDetector::class)->causedByConcurrencyError($throwable), $throwable);
    }

    /**
     * @param  array<string, array<string, mixed>>  $descriptorsByPath
     * @return array<string, array<string, mixed>>
     */
    private function parentsFirst(array $descriptorsByPath): array
    {
        $parents = [];

        foreach ($descriptorsByPath as $descriptor) {
            $parents[(string) $this->extractSourceId($descriptor)] = (string) $this->sourceParentId($descriptor);
        }

        $depths = array_map(function (array $descriptor) use ($parents): int {
            $seen = [];
            $id = (string) $this->sourceParentId($descriptor);

            // A file may claim that two pages are above each other.
            while ($id !== '' && ! isset($seen[$id])) {
                $seen[$id] = true;
                $id = $parents[$id] ?? '';
            }

            return count($seen);
        }, $descriptorsByPath);
        asort($depths);

        return array_map(static fn (string $path): array => $descriptorsByPath[$path], array_combine(array_keys($depths), array_keys($depths)));
    }

    /** @param  array<string, mixed>  $descriptor */
    private function sourceParentId(array $descriptor): int|string|null
    {
        $parentId = data_get($descriptor, 'attributes.parent_id');

        return is_int($parentId) || is_string($parentId) ? $parentId : null;
    }

    /**
     * The page here that a skipped page stands for, so new pages below it find their place.
     *
     * @param  array<string, mixed>  $descriptor
     */
    private function keptPageId(array $descriptor, ResolutionMap $map, ?ImportedPageReader $reader): ?int
    {
        $ref = data_get($descriptor, 'shared_relations.site.ref');
        $siteId = is_string($ref) ? $map->localIdFor($ref) : null;

        try {
            return $siteId === null ? null : $this->matchingPage($descriptor, $siteId, $reader)->id;
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @param  list<string>  $errors
     * @param  list<array{entry: string, phase: string, message: string}>  $structuredErrors
     */
    private function recordError(
        array &$errors,
        array &$structuredErrors,
        string $entryPath,
        string $phase,
        Throwable $throwable,
    ): void {
        $message = $throwable->getMessage();
        $errors[] = $phase === 'page'
            ? sprintf('[%s] %s', $entryPath, $message)
            : sprintf('[%s %s] %s', $entryPath, $phase, $message);
        $structuredErrors[] = [
            'entry' => $entryPath,
            'phase' => $phase,
            'message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @param  array<array-key, mixed>  $pageDecisions
     */
    private function decidedAction(array $descriptor, array $pageDecisions): string
    {
        $uuid = $descriptor['uuid'] ?? null;
        $action = is_string($uuid) ? data_get($pageDecisions[$uuid] ?? null, 'action') : null;

        return is_string($action) ? $action : PageReviewRow::ACTION_CREATE;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @param  array<string, mixed>  $attributes
     */
    private function writePage(array $descriptor, array $attributes, ?int $authorizedSiteId): int
    {
        $page = new Page;
        $page->forceFill($attributes);
        $page->save();

        // Only a caller that authorised the target itself supplies translations;
        // archive payloads stay untrusted and never reach this write.
        if ($authorizedSiteId !== null) {
            $this->writeTranslations($page, $descriptor);
        }

        return $page->id;
    }

    /**
     * Stores the picture a page got with "Upload a file", at the path its settings name by now.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $descriptor
     * @return array{array<string, mixed>, int} The attributes, and how many pictures the page got from the file.
     */
    private function withStoredPicture(PackageReadResult $package, array $attributes, array $descriptor, ImportedPageReader $reader, ?Page $existing): array
    {
        $meta = $attributes['meta'] ?? null;
        $carried = $descriptor['uploaded_picture'] ?? null;
        $path = UploadedPicture::pathIn($meta);

        if (! is_array($meta) || ! is_array($carried) || $path === null || $path !== UploadedPicture::pathFor($carried)) {
            return [$attributes, 0];
        }

        try {
            resolve(MediaIngestService::class)->storeUpload($package->archivePath, $carried, $path);
        } catch (UnsupportedImportedMediaException) {
            // The file calls it a picture, but its bytes are not one that Capell stores.
            $attributes['meta'] = $reader->withoutUploadedPicture($meta, $reader->name($descriptor), $existing);

            return [$attributes, 0];
        }

        return [$attributes, 1];
    }

    /**
     * Writes the exported fields onto an existing page. Its site, place in the tree, admin
     * settings and publication dates are not the package's to change.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function updatePage(Page $page, array $attributes, ImportedPageWriter $writer): int
    {
        $writer->versionBefore($page);

        unset(
            $attributes['site_id'],
            $attributes['parent_id'],
            $attributes['admin'],
            $attributes['visible_from'],
            $attributes['visible_until'],
        );

        $page = $this->pageToWrite($page);
        $page->forceFill($attributes)->save();

        return $page->id;
    }

    /** The page itself, or its copy in an open draft: words, tags and pictures written to a live page reach visitors at once. */
    private function pageToWrite(Page $page): Page
    {
        if (app()->bound(PageDraftCopier::class)) {
            return resolve(PageDraftCopier::class)->copyFor($page) ?? $page;
        }

        throw_if(PageReviewGuard::stagesNewRecords() && ! PageReviewGuard::isStagedCopy($page), RuntimeException::class, (string) __('migration-assistant::imports.update_page_no_copy'));

        return $page;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @return list<array<array-key, mixed>>
     */
    private function exportedPageUrls(array $descriptor): array
    {
        $pageUrls = data_get($descriptor, 'owned_relations.page_urls');

        return is_array($pageUrls) ? array_values(array_filter($pageUrls, is_array(...))) : [];
    }

    /**
     * An updated page keeps the addresses it has: an exported one is added only when the page
     * does not hold it and, for a canonical address, has none in that language.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<int|string>  $pageIds
     */
    private function pageAlreadyAddressed(array $attributes, array $pageIds): bool
    {
        return PageUrl::query()
            ->where('pageable_type', $attributes['pageable_type'])
            ->whereIn('pageable_id', $pageIds)
            ->where('site_id', $attributes['site_id'])
            ->where('language_id', $attributes['language_id'] ?? null)
            ->where(function (Builder $query) use ($attributes): void {
                $query->where('url', $attributes['url'] ?? null);

                if (($attributes['type'] ?? null) === null) {
                    $query->orWhereNull('type');
                }
            })
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    private function writeTranslations(Page $page, array $descriptor): void
    {
        $translations = data_get($descriptor, 'owned_relations.translations');

        if (! is_array($translations) || $translations === []) {
            return;
        }

        // Imported bodies are HTML strings; a blocks blueprint would hand them to the block renderer.
        $page->forceFill(['content_structure_override' => ContentStructure::Html->value])->save();

        foreach ($translations as $translation) {
            if (! is_array($translation) || ! is_int($translation['language_id'] ?? null)) {
                continue;
            }

            $page->translations()->updateOrCreate(
                ['language_id' => $translation['language_id']],
                [
                    'title' => is_string($translation['title'] ?? null) ? $translation['title'] : $page->name,
                    'content' => is_string($translation['content'] ?? null) ? $translation['content'] : null,
                ],
            );
        }
    }

    /**
     * @return list<string>
     */
    private function importablePageAttributes(): array
    {
        // `admin` is deliberately excluded: it carries admin-panel/privilege
        // metadata and must be set server-side (see writePage), never honoured
        // from the untrusted import payload.
        //
        // `site_id` is deliberately excluded too: it is a security boundary,
        // not an ordinary attribute, and is always set server-side in
        // writePage() from the resolved `site` shared-relation ref — never
        // taken directly from the untrusted payload.
        return [
            'layout_id',
            'meta',
            'name',
            'order',
            'parent_id',
            'blueprint_id',
            'visible_from',
            'visible_until',
        ];
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @param  array<int|string, int|string>  $sourceIdToLocalId
     */
    private function remapParent(int|string $localId, array $descriptor, array $sourceIdToLocalId, ?ImportedPageReader $reader): void
    {
        $sourceParentId = $this->sourceParentId($descriptor);

        if ($sourceParentId === null) {
            return;
        }

        $page = Page::query()->findOrFail($localId);
        $localParentId = $sourceIdToLocalId[$sourceParentId] ?? $reader?->parentHere($descriptor)?->id;

        if ($localParentId === null) {
            // A parent that was skipped, and is not here either, is in the file, so reading the page did not say it.
            $reader?->noteWithoutParent($descriptor);

            return;
        }

        if ((int) $localParentId === $page->id) {
            return;
        }

        // Saving the page gives it its place in the page tree, which updating the column alone would not.
        $page->setAttribute('parent_id', $localParentId);
        $page->save();
    }

    /**
     * @param  list<array<array-key, mixed>>  $addresses
     */
    private function restorePageUrls(int|string $localId, array $addresses, int|string|null $replacedPageId, ?ImportedPageWriter $writer): int
    {
        $page = Page::query()->findOrFail($localId);
        $count = 0;

        foreach ($addresses as $urlAttributes) {
            $attributes = $this->restorablePageUrlAttributes($urlAttributes, $page);

            if ($replacedPageId !== null && $this->pageAlreadyAddressed($attributes, [$localId, $replacedPageId])) {
                continue;
            }

            if ($replacedPageId === null && ($attributes['type'] ?? null) === null) {
                $writer?->makeRoomForAddress($page, $attributes['language_id'] ?? null, $attributes['url'] ?? null);
            }

            // Creating the page's translations already derives its address, so restoring the exported row must
            // adopt that row rather than add a second one with the same address. A redirect at the same
            // address is another row, which stays what it is.
            $url = PageUrl::query()
                ->where('pageable_type', $attributes['pageable_type'])
                ->where('pageable_id', $attributes['pageable_id'])
                ->where('site_id', $attributes['site_id'])
                ->where('language_id', $attributes['language_id'] ?? null)
                ->where('url', $attributes['url'] ?? null)
                ->where('type', $attributes['type'] ?? null)
                ->first() ?? new PageUrl;
            $url->fill($attributes);
            $url->save();
            $count++;
        }

        return $count;
    }

    /**
     * Aliases and redirects are only ever added. One at an address that is in use by now, such as
     * that of a page this import brought, is left out and named.
     *
     * @param  list<array<array-key, mixed>>  $addresses
     */
    private function addExtraAddresses(int|string $localId, array $addresses, ImportedPageReader $reader): int
    {
        $page = Page::query()->whereKey($localId)->firstOrFail();
        $count = 0;

        foreach ($addresses as $address) {
            if ($reader->addressInUse($page->site_id, $address) instanceof PageUrl) {
                $reader->noteAddressInUse($address, $page->name);

                continue;
            }

            (new PageUrl)->fill($this->restorablePageUrlAttributes($address, $page))->save();
            $count++;
        }

        return $count;
    }

    /**
     * @param  array<array-key, mixed>  $urlAttributes
     * @return array<string, mixed>
     */
    private function restorablePageUrlAttributes(array $urlAttributes, Page $page): array
    {
        $allowed = [
            'language_id',
            'status',
            'type',
            'url',
            'target_url',
            'status_code',
            'is_manual',
            'notes',
        ];

        $attributes = array_intersect_key($urlAttributes, array_flip($allowed));
        $attributes['site_id'] = $page->site_id;
        $attributes['pageable_type'] = $page->getMorphClass();
        $attributes['pageable_id'] = $page->getKey();

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    private function rebindMedia(int|string $localId, array $descriptor, ResolutionMap $map, ?int $mediaImportSessionId, int|string|null $replacedPageId, ?ImportedPageReader $reader, ImportedPageWriter $writer): int
    {
        $bindings = is_array($descriptor['media_bindings'] ?? null) ? $descriptor['media_bindings'] : [];
        $count = 0;

        foreach ($bindings as $binding) {
            if (! is_array($binding)) {
                continue;
            }

            $ref = $binding['ref'] ?? null;
            if (! is_string($ref)) {
                continue;
            }

            if ($reader?->leavesPictureOut($ref) === true) {
                continue;
            }

            $page = Page::query()->withoutGlobalScopes()->findOrFail($localId);
            $relation = $reader?->relation($ref);
            $own = $reader?->ownPicture($ref);

            if ($reader instanceof ImportedPageReader && $relation !== null && $own instanceof Media) {
                $writer->media($own, $relation, $reader->plainWords($relation, $reader->languagesFor($descriptor), $page->name), withDetails: (string) $own->model_id === (string) $localId);

                continue;
            }

            $localMediaId = $map->localIdFor($ref);
            if ($localMediaId === null) {
                $reader?->notePictureNotStored($descriptor, $ref);

                continue;
            }

            $media = Media::query()->findOrFail($localMediaId);
            $owner = $media->model;

            // The updated page's own media stays where it is.
            if ($replacedPageId !== null && $media->model_type === (new Page)->getMorphClass() && (string) $media->model_id === (string) $replacedPageId) {
                continue;
            }

            $sameSite = $owner instanceof Page && (string) $owner->site_id === (string) $page->site_id;
            $ownedByImport = $owner instanceof ImportSession && $mediaImportSessionId !== null
                && $owner->id === $mediaImportSessionId;
            throw_unless($sameSite || $ownedByImport, RuntimeException::class, 'Media owner is outside the importing site or session.');

            if ($sameSite) {
                // The picture stays on the page that has it. This page gets one of its own.
                $media = $media->copy($page, $media->collection_name);
                $count++;
            } else {
                $count += Media::query()
                    ->whereKey($localMediaId)
                    ->where('model_type', $media->model_type)
                    ->where('model_id', $media->model_id)
                    ->update([
                        'model_type' => (new Page)->getMorphClass(),
                        'model_id' => $localId,
                    ]);
            }

            if ($reader instanceof ImportedPageReader && $relation !== null) {
                $stored = Media::query()->whereKey($media->getKey())->firstOrFail();
                $writer->media($stored, $relation, $reader->plainWords($relation, $reader->languagesFor($descriptor), $page->name));
                $writer->sizes($stored->id);
            }
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    private function extractSourceId(array $descriptor): int|string|null
    {
        return $descriptor['id'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $contents): array
    {
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new UnexpectedValueException('Page import descriptor must decode to an object.');
        }

        $result = [];

        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
