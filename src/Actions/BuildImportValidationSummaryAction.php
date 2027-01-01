<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use Capell\MigrationAssistant\Data\ImportValidationSummary;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Services\Import\ImportPreviewNotes;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Illuminate\Support\Facades\Date;
use JsonException;

/**
 * Re-runs the resolver outputs against the user's decisions to produce a
 * dry-run summary for the H2.1 wizard Validate step (§6.4). The summary is
 * stored on `import_sessions.validation_results` and drives the final
 * confirmation gate before dispatch.
 *
 * Pure — no DB writes. It also lists what the file cannot bring along, page by page, so nobody
 * finds out after the import. Collisions for pages are derived from the already
 * computed {@see PageReviewRow} set so no extra queries fire here.
 */
final readonly class BuildImportValidationSummaryAction
{
    public function __construct(private BuildPageReviewRowsAction $buildPageReviewRows = new BuildPageReviewRowsAction) {}

    /**
     * @param  array<string, array{action: string, target_id?: int|string|null, notes?: string}>  $pageDecisions
     * @param  int|null  $targetContextId  The draft the import will write into, if any.
     */
    public function run(
        PackageReadResult $package,
        ResolutionMap $map,
        array $pageDecisions,
        ?int $targetContextId = null,
    ): ImportValidationSummary {
        $reviewRows = $this->buildPageReviewRows->run($package, $map);

        [$pagesBuckets, $pageBlockers, $pageWarnings] = $this->summarizePages($reviewRows, $pageDecisions);
        $mediaBuckets = $this->summarizeMedia($package, $map);

        $actions = [];

        foreach ($reviewRows as $row) {
            $actions[$row->uuid] = $pageDecisions[$row->uuid]['action'] ?? $row->suggestedAction;
        }

        $preview = resolve(ImportPreviewNotes::class)->for($package, $map, $actions, $targetContextId);
        $warnings = array_values(array_filter(
            array_merge($pageWarnings, $preview['warnings']),
            static fn (string $entry): bool => $entry !== '',
        ));

        return new ImportValidationSummary(
            pages: $pagesBuckets,
            relations: ['match' => count($map->resolved), 'create' => 0, 'clone' => 0, 'update' => 0, 'skip' => 0],
            media: $mediaBuckets,
            blockingErrors: array_values(array_merge($pageBlockers, $preview['blocking'])),
            warnings: $warnings,
            generatedAt: Date::now()->toIso8601String(),
        );
    }

    /**
     * @param  list<PageReviewRow>  $reviewRows
     * @param  array<string, array{action: string, target_id?: int|string|null, notes?: string}>  $pageDecisions
     * @return array{0: array{create: int, update: int, skip: int}, 1: list<string>, 2: list<string>}
     */
    private function summarizePages(array $reviewRows, array $pageDecisions): array
    {
        $buckets = ['create' => 0, 'update' => 0, 'skip' => 0];
        $blockingErrors = [];
        $warnings = [];

        foreach ($reviewRows as $row) {
            $decision = $pageDecisions[$row->uuid] ?? ['action' => $row->suggestedAction];
            $action = is_string($decision['action'])
                ? $decision['action']
                : $row->suggestedAction;

            if (isset($buckets[$action])) {
                $buckets[$action]++;
            }

            if ($action === PageReviewRow::ACTION_CREATE
                && $row->collisionState === PageReviewRow::COLLISION_URL_WORKSPACE) {
                $blockingErrors[] = (string) __('migration-assistant::imports.address_taken_in_draft', ['page' => $row->title ?? $row->uuid]);
            }

            if ($action === PageReviewRow::ACTION_CREATE
                && $row->collisionState === PageReviewRow::COLLISION_URL_LIVE) {
                $warnings[] = (string) __('migration-assistant::imports.address_taken_live', ['page' => $row->title ?? $row->uuid]);
            }

        }

        return [$buckets, $blockingErrors, $warnings];
    }

    /**
     * @return array{import: int, reuse: int}
     */
    private function summarizeMedia(PackageReadResult $package, ResolutionMap $map): array
    {
        $buckets = ['import' => 0, 'reuse' => 0];

        foreach ($package->payload as $entryPath => $contents) {
            if (! str_starts_with($entryPath, 'relations/media/')) {
                continue;
            }

            if (! str_ends_with($entryPath, '.json')) {
                continue;
            }

            try {
                /** @var array<string, mixed> $descriptor */
                $descriptor = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            $ref = is_string($descriptor['ref'] ?? null) ? $descriptor['ref'] : null;
            if ($ref === null) {
                $buckets['import']++;

                continue;
            }

            if (isset($map->resolved[$ref])) {
                $buckets['reuse']++;

                continue;
            }

            $buckets['import']++;
        }

        return $buckets;
    }
}
