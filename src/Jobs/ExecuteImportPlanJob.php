<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Jobs;

use Capell\MigrationAssistant\Actions\ClaimImportSessionForExecutionAction;
use Capell\MigrationAssistant\Actions\CreateImportRollbackReportAction;
use Capell\MigrationAssistant\Actions\Imports\BindMigrationArchiveUploadAction;
use Capell\MigrationAssistant\Actions\ReauthorizeImportSessionActorAction;
use Capell\MigrationAssistant\Actions\ReauthorizeImportSessionExecutionAction;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Events\ImportCompleted;
use Capell\MigrationAssistant\Events\ImportFailed;
use Capell\MigrationAssistant\Exceptions\DatabaseImportFailureException;
use Capell\MigrationAssistant\Exceptions\ImportExecutionAuthorizationException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\MediaIngestService;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Capell\MigrationAssistant\Services\Import\SiteImportService;
use Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Runs the page-import execute phase on the migration-assistant queue. The
 * session has already been parsed and mapped by the wizard; this job
 * re-reads the archive, reassembles the ResolutionMap from the stored
 * decisions, and hands off to PageImportService. Status transitions
 * Queued → Running → Completed|Failed drive the Livewire progress bar.
 */
final class ExecuteImportPlanJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;

    public int $tries = 3;

    public function __construct(public int $importSessionId)
    {
        $this->afterCommit();
        $queueName = config('migration-assistant.queue.name', 'migration-assistant');
        $this->onQueue(is_string($queueName) ? $queueName : 'migration-assistant');

        $connection = config('migration-assistant.queue.connection');
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(
        PackageReader $reader,
        PageImportService $pageImporter,
        MediaIngestService $mediaIngester,
        ?SiteImportService $siteImporter = null,
        ?ImportSessionExecutorRegistry $executorRegistry = null,
    ): void {
        $session = ImportSession::query()->findOrFail($this->importSessionId);
        $session = ClaimImportSessionForExecutionAction::run(
            $session,
            ImportSessionStatus::Running,
            [ImportSessionStatus::Queued],
        );

        if (! $session instanceof ImportSession) {
            return;
        }

        $previousUser = Auth::user();

        try {
            $executor = ($executorRegistry ?? resolve(ImportSessionExecutorRegistry::class))->executorFor($session);

            if ($executor !== null) {
                $actor = ReauthorizeImportSessionActorAction::run($session);

                Auth::guard()->setUser($actor);
                $executor->execute($session);

                return;
            }

            $archivePath = (string) $session->source_package_path;
            if (! BindMigrationArchiveUploadAction::isCanonicalUploadPath($archivePath)) {
                $this->markFailed($session, 'Import session has no source package path.');

                return;
            }

            $disk = config('migration-assistant.disk', 'local');
            $absolutePath = Storage::disk(is_string($disk) ? $disk : 'local')->path($archivePath);
            $package = $reader->read($absolutePath);
            $map = $this->hydrateResolutionMap($session);
            $actor = ReauthorizeImportSessionExecutionAction::run($session, $package, $map);
            Auth::guard()->setUser($actor);

            $map = $this->ingestMediaBinaries($package, $map, $mediaIngester, $session);

            $this->assertNoBlockingUnresolvedReferences($package, $map, $session->kind);

            $importer = $this->importerFor($session->kind, $pageImporter, $siteImporter);
            $targetContextId = $this->targetContextId($session);
            $pageDecisions = is_array($session->page_decisions) ? $session->page_decisions : [];
            // The two importers order their parameters differently, so each is called as its own type.
            $report = $importer instanceof SiteImportService
                ? $importer->import($package, $map, $targetContextId, mediaImportSessionId: $session->id, pageDecisions: $pageDecisions)
                : $importer->import($package, $map, $targetContextId, mediaImportSessionId: $session->id, pageDecisions: $pageDecisions);

            $failureReason = $report->isSuccess() ? null : implode(' / ', array_slice($report->errors, 0, 5));

            // Created identifiers must survive a rollback-report write failure;
            // archive replay requires matching resolved rollback evidence.
            $session->forceFill([
                'result_summary' => $report->toArray(),
                'status' => $report->isSuccess() ? ImportSessionStatus::Completed : ImportSessionStatus::Failed,
                'failure_reason' => $failureReason,
                'executed_at' => now(),
            ])->save();

            if ($report->createdModels() !== []) {
                CreateImportRollbackReportAction::run($session, $report);
            }

            if ($report->isSuccess()) {
                event(new ImportCompleted($session));
                $this->deleteCompletedArchive($session);
            } else {
                event(new ImportFailed($session, (string) $failureReason));
            }
        } catch (ImportExecutionAuthorizationException $exception) {
            $this->markFailed($session, $exception->getMessage());

            return;
        } catch (Throwable $throwable) {
            if ($this->hasQueuedRetryAttemptRemaining()) {
                $this->releaseSessionForRetry($session);

                throw $throwable;
            }

            $this->markFailed($session, $throwable instanceof DatabaseImportFailureException ? $throwable->failureReason() : $throwable->getMessage());

            throw $throwable;
        } finally {
            $this->restoreAuthenticatedUser($previousUser);
        }
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping('migration-assistant:import-session:' . $this->importSessionId)
                ->expireAfter(1200)
                ->dontRelease(),
        ];
    }

    public function failed(Throwable $exception): void
    {
        $session = ImportSession::query()->find($this->importSessionId);

        if (! $session instanceof ImportSession) {
            return;
        }

        $this->markFailed($session, $exception instanceof DatabaseImportFailureException ? $exception->failureReason() : $exception->getMessage());
    }

    private function targetContextId(ImportSession $session): ?int
    {
        $targetId = $session->getRawOriginal('target_id');
        if (is_numeric($targetId)) {
            return (int) $targetId;
        }

        $workspaceId = $session->getRawOriginal('workspace_id');

        return is_numeric($workspaceId) ? (int) $workspaceId : null;
    }

    private function importerFor(
        ImportSessionKind $kind,
        PageImportService $pageImporter,
        ?SiteImportService $siteImporter,
    ): PageImportService|SiteImportService {
        if ($kind === ImportSessionKind::SiteImport) {
            return $siteImporter ?? resolve(SiteImportService::class);
        }

        return $pageImporter;
    }

    private function assertNoBlockingUnresolvedReferences(
        PackageReadResult $package,
        ResolutionMap $map,
        ImportSessionKind $kind,
    ): void {
        if (! $map->hasUnresolved()) {
            return;
        }

        $unresolved = $kind === ImportSessionKind::SiteImport
            ? array_values(array_diff($map->unresolved, $this->siteImportCreatedRefs($package)))
            : $map->unresolved;

        throw_if(
            $unresolved !== [],
            RuntimeException::class,
            'Refusing to execute import with unresolved references.',
        );
    }

    /**
     * @return list<string>
     */
    private function siteImportCreatedRefs(PackageReadResult $package): array
    {
        $refs = [];

        foreach ($package->payload as $entryPath => $contents) {
            if (! str_starts_with($entryPath, 'relations/sites/') && ! str_starts_with($entryPath, 'relations/site-domains/')) {
                continue;
            }

            /** @var array<string, mixed> $descriptor */
            $descriptor = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $ref = $descriptor['ref'] ?? null;

            if (is_string($ref) && $this->isSiteImportCreatedRef($entryPath, $ref)) {
                $refs[] = $ref;
            }
        }

        return array_values(array_unique($refs));
    }

    private function isSiteImportCreatedRef(string $entryPath, string $ref): bool
    {
        if (str_starts_with($entryPath, 'relations/sites/')) {
            return str_starts_with($ref, 'site:');
        }

        if (str_starts_with($entryPath, 'relations/site-domains/')) {
            return str_starts_with($ref, 'site-domain:');
        }

        return false;
    }

    /**
     * Scan relations/media/*.json descriptors in the package and ingest any
     * binary whose ref is still unresolved — the resulting local Media id is
     * folded into the resolution map so PageImportService::rebindMedia() can
     * point freshly-created Media rows at the imported Pages in the second
     * pass. Runs outside the import transaction; MediaIngestService keys
     * idempotency on the sha256 checksum, so a retried job is safe.
     */
    private function ingestMediaBinaries(
        PackageReadResult $package,
        ResolutionMap $map,
        MediaIngestService $mediaIngester,
        ImportSession $session,
    ): ResolutionMap {
        $resolved = $map->resolved;
        $unresolved = $map->unresolved;
        $descriptors = [];

        foreach ($package->payload as $entryPath => $contents) {
            if (! str_starts_with($entryPath, 'relations/media/')) {
                continue;
            }

            /** @var array<string, mixed> $descriptor */
            $descriptor = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $ref = $descriptor['ref'] ?? null;
            if (! is_string($ref)) {
                continue;
            }

            if (array_key_exists($ref, $resolved)) {
                continue;
            }

            $descriptors[] = $descriptor;
        }

        foreach ($mediaIngester->ingestMany($package->archivePath, $descriptors, $session) as $ref => $localId) {
            $resolved[$ref] = new MatchResolution(
                localId: $localId,
                strategy: 'ingest.checksum',
                confidence: 1.0,
            );
            $unresolved = array_values(array_filter($unresolved, static fn (string $value): bool => $value !== $ref));
        }

        return new ResolutionMap(resolved: $resolved, unresolved: $unresolved);
    }

    private function hydrateResolutionMap(ImportSession $session): ResolutionMap
    {
        $raw = is_array($session->resolution_map) ? $session->resolution_map : [];
        $resolvedRaw = is_array($raw['resolved'] ?? null) ? $raw['resolved'] : [];
        $unresolved = is_array($raw['unresolved'] ?? null) ? array_values(array_filter($raw['unresolved'], is_string(...))) : [];

        $resolved = [];
        foreach ($resolvedRaw as $ref => $entry) {
            if (! is_string($ref)) {
                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $resolution = $this->decodeResolution($entry);
            if (! $resolution instanceof MatchResolution) {
                continue;
            }

            $resolved[$ref] = $resolution;
        }

        return new ResolutionMap(resolved: $resolved, unresolved: $unresolved);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function decodeResolution(array $entry): ?MatchResolution
    {
        $localId = $entry['local_id'] ?? null;
        if (! is_int($localId) && ! is_string($localId)) {
            return null;
        }

        $alternativesRaw = is_array($entry['alternatives'] ?? null) ? $entry['alternatives'] : [];
        $alternatives = [];
        foreach ($alternativesRaw as $alternativeEntry) {
            if (! is_array($alternativeEntry)) {
                continue;
            }

            $alternative = $this->decodeResolution($alternativeEntry);
            if ($alternative instanceof MatchResolution) {
                $alternatives[] = $alternative;
            }
        }

        return new MatchResolution(
            localId: $localId,
            strategy: is_string($entry['strategy'] ?? null) ? $entry['strategy'] : 'unknown',
            confidence: is_numeric($entry['confidence'] ?? null) ? (float) $entry['confidence'] : 1.0,
            reason: is_string($entry['reason'] ?? null) ? $entry['reason'] : '',
            alternatives: $alternatives,
        );
    }

    private function markFailed(ImportSession $session, string $reason): void
    {
        $failedSession = ClaimImportSessionForExecutionAction::run(
            $session,
            ImportSessionStatus::Failed,
            [ImportSessionStatus::Queued, ImportSessionStatus::Running],
            $reason,
        );

        if ($failedSession instanceof ImportSession) {
            event(new ImportFailed($failedSession, $reason));
        }
    }

    private function deleteCompletedArchive(ImportSession $session): void
    {
        $archivePath = (string) $session->source_package_path;

        if (! str_starts_with($archivePath, 'migration-assistant/imports/uploads/')) {
            return;
        }

        $disk = config('migration-assistant.disk', 'local');
        Storage::disk(is_string($disk) ? $disk : 'local')->delete($archivePath);
    }

    private function hasQueuedRetryAttemptRemaining(): bool
    {
        return $this->job !== null && $this->attempts() < $this->tries;
    }

    private function releaseSessionForRetry(ImportSession $session): void
    {
        ClaimImportSessionForExecutionAction::run(
            $session,
            ImportSessionStatus::Queued,
            [ImportSessionStatus::Running],
        );
    }

    private function restoreAuthenticatedUser(?Authenticatable $previousUser): void
    {
        if ($previousUser instanceof Authenticatable) {
            Auth::guard()->setUser($previousUser);

            return;
        }

        Auth::forgetGuards();
    }
}
