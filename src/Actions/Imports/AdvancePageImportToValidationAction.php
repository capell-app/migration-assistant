<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions\Imports;

use Capell\MigrationAssistant\Actions\BuildImportValidationSummaryAction;
use Capell\MigrationAssistant\Actions\BuildPageReviewRowsAction;
use Capell\MigrationAssistant\Data\Imports\PageImportDecisionData;
use Capell\MigrationAssistant\Data\Imports\PageImportWizardStateData;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static PageImportWizardStateData run(PageImportDecisionData $decisionData)
 */
final class AdvancePageImportToValidationAction
{
    use AsFake;
    use AsObject;

    public function handle(PageImportDecisionData $decisionData): PageImportWizardStateData
    {
        if ($decisionData->sessionId === null) {
            return $this->state($decisionData, 'upload');
        }

        if ($this->hasBlockingWorkspaceConflict($decisionData)) {
            return $this->state(
                $decisionData,
                'review',
                PageImportWizardStateData::NOTICE_BLOCKED_BY_WORKSPACE_CONFLICT,
            );
        }

        return $this->validatedState($decisionData);
    }

    private function validatedState(PageImportDecisionData $decisionData): PageImportWizardStateData
    {
        $session = ResolvePageImportSessionAction::run($decisionData->sessionId);
        if (! $session instanceof ImportSession) {
            return $this->state($decisionData, 'upload');
        }

        $archivePath = (string) $session->source_package_path;
        throw_unless(BindMigrationArchiveUploadAction::isCanonicalUploadPath($archivePath), RuntimeException::class, 'Import session has an invalid source package.');

        $disk = config('migration-assistant.disk', 'local');
        $package = (new PackageReader)->read(
            Storage::disk(is_string($disk) ? $disk : 'local')->path($archivePath),
        );

        $resolutionMap = $this->hydrateResolutionMap(is_array($session->resolution_map) ? $session->resolution_map : []);
        $pageDecisions = $this->sanitizedPageDecisions($decisionData->pageDecisions);

        // Resolved, so that a package's own address check counts here as it does when the pages are listed.
        $summary = new BuildImportValidationSummaryAction(resolve(BuildPageReviewRowsAction::class))->run(
            package: $package,
            map: $resolutionMap,
            pageDecisions: $pageDecisions,
            targetContextId: $session->targetContextId(),
        );

        $confirmationExpected = ResolvePageImportConfirmationTargetAction::run($session);

        $session->forceFill([
            'page_decisions' => $pageDecisions,
            'relation_decisions' => [],
            'validation_results' => [
                ...$summary->toArray(),
                'confirmation_expected' => $confirmationExpected,
            ],
            'status' => ImportSessionStatus::Validated,
        ])->save();

        return new PageImportWizardStateData(
            step: 'validate',
            sessionId: (int) $session->getKey(),
            reviewRows: $decisionData->reviewRows,
            pageDecisions: $pageDecisions,
            resolveRows: $decisionData->resolveRows,
            validationSummary: [
                ...$summary->toArray(),
                'confirmation_expected' => $confirmationExpected,
            ],
            confirmationExpected: $confirmationExpected,
        );
    }

    private function state(
        PageImportDecisionData $decisionData,
        string $step,
        ?string $notice = null,
    ): PageImportWizardStateData {
        return new PageImportWizardStateData(
            step: $step,
            sessionId: $decisionData->sessionId,
            reviewRows: $decisionData->reviewRows,
            pageDecisions: $decisionData->pageDecisions,
            resolveRows: $decisionData->resolveRows,
            notice: $notice,
        );
    }

    /**
     * @param  array<string, array{action: string, notes?: string}>  $pageDecisions
     * @return array<string, array{action: string, notes?: string}>
     */
    private function sanitizedPageDecisions(array $pageDecisions): array
    {
        $sanitized = [];

        foreach ($pageDecisions as $uuid => $decision) {
            if (! is_string($uuid)) {
                continue;
            }

            if (! is_array($decision)) {
                continue;
            }

            $action = is_string($decision['action']) ? $decision['action'] : PageReviewRow::ACTION_CREATE;
            $entry = ['action' => $action];

            if (isset($decision['notes']) && is_string($decision['notes']) && $decision['notes'] !== '') {
                $entry['notes'] = $decision['notes'];
            }

            $sanitized[$uuid] = $entry;
        }

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $persisted
     */
    private function hydrateResolutionMap(array $persisted): ResolutionMap
    {
        $resolvedSource = is_array($persisted['resolved'] ?? null) ? $persisted['resolved'] : [];
        $unresolvedSource = is_array($persisted['unresolved'] ?? null) ? $persisted['unresolved'] : [];

        $resolved = [];
        foreach ($resolvedSource as $ref => $entry) {
            if (! is_string($ref)) {
                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $resolved[$ref] = $this->matchResolutionFrom($entry);
        }

        $unresolved = array_values(array_filter(
            $unresolvedSource,
            is_string(...),
        ));

        return new ResolutionMap($resolved, $unresolved);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function matchResolutionFrom(array $entry): MatchResolution
    {
        $localId = $entry['local_id'] ?? 0;
        if (! is_int($localId) && ! is_string($localId)) {
            $localId = 0;
        }

        $alternatives = [];
        $alternativesSource = $entry['alternatives'] ?? [];
        if (is_array($alternativesSource)) {
            foreach ($alternativesSource as $alternative) {
                if (is_array($alternative)) {
                    $alternatives[] = $this->matchResolutionFrom($alternative);
                }
            }
        }

        return new MatchResolution(
            localId: $localId,
            strategy: is_string($entry['strategy'] ?? null) ? $entry['strategy'] : '',
            confidence: is_numeric($entry['confidence'] ?? null) ? (float) $entry['confidence'] : 1.0,
            reason: is_string($entry['reason'] ?? null) ? $entry['reason'] : '',
            alternatives: $alternatives,
        );
    }

    private function hasBlockingWorkspaceConflict(PageImportDecisionData $decisionData): bool
    {
        foreach ($decisionData->reviewRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (($row['collision_state'] ?? null) !== PageReviewRow::COLLISION_URL_WORKSPACE) {
                continue;
            }

            $uuid = (string) ($row['uuid'] ?? '');
            $action = $decisionData->pageDecisions[$uuid]['action'] ?? PageReviewRow::ACTION_SKIP;
            if ($action !== PageReviewRow::ACTION_SKIP) {
                return true;
            }
        }

        return false;
    }
}
