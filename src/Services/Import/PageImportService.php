<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\MigrationAssistantRowContributor;
use Capell\MigrationAssistant\Contracts\NullMigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\NullMigrationAssistantRowContributor;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Models\ImportSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
 *   3. Per-page — restore owned PageUrl rows and rebind Media owners.
 */
final readonly class PageImportService
{
    public function __construct(
        private MigrationAssistantContextResolver $contextResolver = new NullMigrationAssistantContextResolver,
        private MigrationAssistantRowContributor $rowContributor = new NullMigrationAssistantRowContributor,
    ) {}

    /**
     * @param  array<array-key, mixed>  $pageDecisions  Reviewed decisions keyed by page envelope uuid; a page without one is created.
     */
    public function import(
        PackageReadResult $package,
        ResolutionMap $resolutionMap,
        ?int $targetContextId = null,
        ?int $authorizedSiteId = null,
        ?int $mediaImportSessionId = null,
        array $pageDecisions = [],
    ): ImportExecutionReport {
        $created = [];
        $updated = [];
        $skipped = 0;
        $errors = [];
        $structuredErrors = [];
        $urlsCreated = 0;
        $mediaReassigned = 0;

        return $this->contextResolver->wrap(function () use (
            $package,
            $resolutionMap,
            $authorizedSiteId,
            $mediaImportSessionId,
            $pageDecisions,
            &$created,
            &$updated,
            &$skipped,
            &$errors,
            &$structuredErrors,
            &$urlsCreated,
            &$mediaReassigned,
        ): ImportExecutionReport {
            DB::transaction(function () use (
                $package,
                $resolutionMap,
                $authorizedSiteId,
                $mediaImportSessionId,
                $pageDecisions,
                &$created,
                &$updated,
                &$skipped,
                &$errors,
                &$structuredErrors,
                &$urlsCreated,
                &$mediaReassigned,
            ): void {
                /** @var array<string, array<string, mixed>> $descriptorsByPath */
                $descriptorsByPath = [];
                /** @var array<int|string, int|string> $sourceIdToLocalId */
                $sourceIdToLocalId = [];
                /** @var array<int|string, int|string> $replacedByLocalId Updated page → the row it was matched as. */
                $replacedByLocalId = [];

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
                        if ($attributes === null) {
                            $skipped++;

                            continue;
                        }

                        if ($action === PageReviewRow::ACTION_UPDATE) {
                            $existing = $this->matchingPage($descriptor, $attributes['site_id']);
                            $pageId = $this->updatePage($existing, $attributes);
                            $updated[] = $pageId;
                            $replacedByLocalId[$pageId] = $existing->id;
                        } else {
                            $pageId = $this->writePage($descriptor, $attributes, $authorizedSiteId);
                            $created[] = $pageId;
                        }

                        $sourceId = $this->extractSourceId($descriptor);
                        if ($sourceId !== null) {
                            $sourceIdToLocalId[$sourceId] = $pageId;
                        }
                    } catch (Throwable $e) {
                        $this->recordError($errors, $structuredErrors, $entryPath, 'page', $e);
                    }
                }

                foreach ($descriptorsByPath as $entryPath => $descriptor) {
                    $sourceId = $this->extractSourceId($descriptor);
                    $localId = $sourceId === null ? null : ($sourceIdToLocalId[$sourceId] ?? null);
                    if ($localId === null) {
                        continue;
                    }

                    $replaced = $replacedByLocalId[$localId] ?? null;

                    try {
                        // An updated page keeps its place in the page tree.
                        if ($replaced === null) {
                            $this->remapParent($localId, $descriptor, $sourceIdToLocalId);
                        }

                        $urlsCreated += $this->restorePageUrls($localId, $descriptor, $replaced);
                        $mediaReassigned += $this->rebindMedia($localId, $descriptor, $resolutionMap, $mediaImportSessionId, $replaced);
                    } catch (Throwable $e) {
                        $this->recordError($errors, $structuredErrors, $entryPath, 'owned-relations', $e);
                    }
                }
            });

            return new ImportExecutionReport(
                pagesCreated: count($created),
                pagesSkipped: $skipped,
                createdPageIds: $created,
                errors: $errors,
                pageUrlsCreated: $urlsCreated,
                mediaReassigned: $mediaReassigned,
                structuredErrors: $structuredErrors,
                updatedPageIds: $updated,
            );
        }, $targetContextId);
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
     * The attributes a descriptor may write, or null when its site, layout or type did not resolve.
     *
     * @param  array<string, mixed>  $descriptor
     * @return array<string, mixed>|null
     */
    private function preparedAttributes(array $descriptor, ResolutionMap $map, ?int $authorizedSiteId): ?array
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
     * The one page on the target site that is the exported page: the same page by uuid, or the
     * page that holds one of its canonical URLs.
     *
     * @param  array<string, mixed>  $descriptor
     */
    private function matchingPage(array $descriptor, mixed $siteId): Page
    {
        $uuid = $descriptor['uuid'] ?? null;
        $ids = is_string($uuid) && $uuid !== ''
            ? Page::query()->where('site_id', $siteId)->where('uuid', $uuid)->pluck('id')->all()
            : [];

        foreach ($this->exportedPageUrls($descriptor) as $url) {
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

        $pages = Page::query()->whereKey($ids)->where('site_id', $siteId)->get();

        throw_if($pages->isEmpty(), RuntimeException::class, (string) __('migration-assistant::imports.update_page_missing'));
        throw_if($pages->count() > 1, RuntimeException::class, (string) __('migration-assistant::imports.update_page_ambiguous'));

        return $pages->firstOrFail();
    }

    /**
     * Writes the exported fields onto an existing page. Its site, place in the tree, admin
     * settings and publication dates are not the package's to change.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function updatePage(Page $page, array $attributes): int
    {
        throw_unless(Gate::allows('update', $page), RuntimeException::class, (string) __('migration-assistant::imports.update_page_forbidden'));

        unset(
            $attributes['site_id'],
            $attributes['parent_id'],
            $attributes['admin'],
            $attributes['visible_from'],
            $attributes['visible_until'],
        );

        if ($page->forceFill($attributes)->save()) {
            return $page->id;
        }

        // A drafting context cancels the save and stages a copy with the same uuid instead.
        return Page::query()
            ->where('site_id', $page->site_id)
            ->where('uuid', $page->uuid)
            ->whereKeyNot($page->id)
            ->firstOrFail()
            ->id;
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
    private function remapParent(int|string $localId, array $descriptor, array $sourceIdToLocalId): void
    {
        $attributes = is_array($descriptor['attributes'] ?? null) ? $descriptor['attributes'] : [];
        $sourceParentId = $attributes['parent_id'] ?? null;

        if ($sourceParentId === null) {
            return;
        }

        $localParentId = $sourceIdToLocalId[$sourceParentId] ?? null;
        if ($localParentId === null) {
            return;
        }

        Page::query()->whereKey($localId)->update(['parent_id' => $localParentId]);
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    private function restorePageUrls(int|string $localId, array $descriptor, int|string|null $replacedPageId): int
    {
        $page = Page::query()->findOrFail($localId);
        $count = 0;

        foreach ($this->exportedPageUrls($descriptor) as $urlAttributes) {
            $attributes = $this->restorablePageUrlAttributes($urlAttributes, $page);

            if ($replacedPageId !== null && $this->pageAlreadyAddressed($attributes, [$localId, $replacedPageId])) {
                continue;
            }

            // Creating the page's translations already derives its address, so restoring the exported row must
            // adopt that row rather than add a second one with the same address.
            $url = PageUrl::query()
                ->where('pageable_type', $attributes['pageable_type'])
                ->where('pageable_id', $attributes['pageable_id'])
                ->where('site_id', $attributes['site_id'])
                ->where('language_id', $attributes['language_id'] ?? null)
                ->where('url', $attributes['url'] ?? null)
                ->first() ?? new PageUrl;
            $url->fill($attributes);
            $url->save();
            $count++;
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $urlAttributes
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
    private function rebindMedia(int|string $localId, array $descriptor, ResolutionMap $map, ?int $mediaImportSessionId, int|string|null $replacedPageId): int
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

            $localMediaId = $map->localIdFor($ref);
            if ($localMediaId === null) {
                continue;
            }

            $media = Media::query()->findOrFail($localMediaId);
            $page = Page::query()->withoutGlobalScopes()->findOrFail($localId);
            $owner = $media->model;

            // The updated page's own media stays where it is.
            if ($replacedPageId !== null && $media->model_type === (new Page)->getMorphClass() && (string) $media->model_id === (string) $replacedPageId) {
                continue;
            }

            $sameSite = $owner instanceof Page && (string) $owner->site_id === (string) $page->site_id;
            $ownedByImport = $owner instanceof ImportSession && $mediaImportSessionId !== null
                && $owner->id === $mediaImportSessionId;
            throw_unless($sameSite || $ownedByImport, RuntimeException::class, 'Media owner is outside the importing site or session.');

            $count += Media::query()
                ->whereKey($localMediaId)
                ->where('model_type', $media->model_type)
                ->where('model_id', $media->model_id)
                ->update([
                    'model_type' => (new Page)->getMorphClass(),
                    'model_id' => $localId,
                ]);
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
