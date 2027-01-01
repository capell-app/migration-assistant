<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Jobs;

use Capell\Core\Models\Media;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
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
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Services\Import\MediaIngestService;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Capell\MigrationAssistant\Services\Import\SiteImportService;
use Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry;
use Capell\MigrationAssistant\Support\ImportTarget;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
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
        $queueName = config('migration-assistant.queue.name');
        if (is_string($queueName) && $queueName !== '') {
            $this->onQueue($queueName);
        }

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
            // The checks below ask what the person who started the import may do, not whoever runs the queue.
            $actor = ReauthorizeImportSessionActorAction::run($session);
            Auth::guard()->setUser($actor);

            $this->onSiteOfPages($actor, $session->kind, $package, $map, function () use ($session, $package, $map, $mediaIngester, $pageImporter, $siteImporter): void {
                ReauthorizeImportSessionExecutionAction::run($session, $package, $map);
                ImportTarget::mustBeOpen($session);
                $map = $this->ingestMediaBinaries($package, $map, $mediaIngester, $session);

                $this->assertNoBlockingUnresolvedReferences($package, $map, $session->kind);

                $importer = $this->importerFor($session->kind, $pageImporter, $siteImporter);
                $targetContextId = $session->targetContextId();
                $pageDecisions = is_array($session->page_decisions) ? $session->page_decisions : [];
                // The two importers order their parameters differently, so each is called as its own type.
                $report = $this->importOnce($session, static fn (): ImportExecutionReport => $importer instanceof SiteImportService
                    ? $importer->import($package, $map, $targetContextId, mediaImportSessionId: $session->id, pageDecisions: $pageDecisions)
                    : $importer->import($package, $map, $targetContextId, mediaImportSessionId: $session->id, pageDecisions: $pageDecisions));

                $this->finish($session, $report);
            });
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

    private static function failureReason(ImportExecutionReport $report): ?string
    {
        return $report->isSuccess() ? null : implode(' / ', array_slice($report->errors, 0, 5));
    }

    /**
     * Roles belong to a site, and a queue worker has none selected, so somebody with a role on one
     * site would hold no right at all. When everything goes to one site, every check runs there. It asks
     * for the roles this person holds on that site, and gives nobody more than those.
     *
     * @param  Closure(): void  $run
     */
    private function onSiteOfPages(Authenticatable $actor, ImportSessionKind $kind, PackageReadResult $package, ResolutionMap $map, Closure $run): void
    {
        $siteIds = [];

        foreach ($package->payload as $entryPath => $contents) {
            $isSite = $kind === ImportSessionKind::SiteImport && str_starts_with($entryPath, 'relations/sites/');

            if ($isSite || str_starts_with($entryPath, 'pages/')) {
                $ref = data_get(json_decode($contents, true), $isSite ? 'ref' : 'shared_relations.site.ref');
                $siteIds[] = is_string($ref) ? $map->localIdFor($ref) : null;
            }
        }

        $siteId = count(array_unique($siteIds)) === 1 ? $siteIds[0] : null;

        if ($siteId === null || config('permission.teams') !== true || PermissionTeamContext::activeTeamId() !== null || SiteAccess::forActor($actor)->isGlobal()) {
            $run();

            return;
        }

        PermissionTeamContext::run($siteId, $run, $actor instanceof Model ? $actor : null);
    }

    /**
     * The pages and the record that they were written are stored together or not at all. Whatever
     * fails later, and even a worker that dies, no retry finds an import that still has to run.
     *
     * @param  Closure(): ImportExecutionReport  $import
     */
    private function importOnce(ImportSession $session, Closure $import): ImportExecutionReport
    {
        $report = null;

        try {
            DB::transaction(static function () use ($session, $import, &$report): void {
                $report = $import();

                // Created identifiers must survive a rollback-report write failure;
                // archive replay requires matching resolved rollback evidence.
                $session->forceFill([
                    'result_summary' => $report->toArray(),
                    'status' => $report->isSuccess() ? ImportSessionStatus::Completed : ImportSessionStatus::Failed,
                    'failure_reason' => self::failureReason($report),
                    'executed_at' => now(),
                ])->save();
            });
        } catch (Throwable $throwable) {
            $session->refresh();

            // Work that waits for the commit can still fail, and by then the pages are here.
            if (! $report instanceof ImportExecutionReport || $session->status === ImportSessionStatus::Running) {
                throw $throwable;
            }

            report($throwable);
        }

        return $report instanceof ImportExecutionReport ? $report : throw new LogicException('An import returns a report.');
    }

    /** What follows an import that is stored. A step that fails is reported, and the others still run. */
    private function finish(ImportSession $session, ImportExecutionReport $report): void
    {
        if ($report->createdModels() !== [] && ! rescue(static fn (): ImportRollbackReport => CreateImportRollbackReportAction::run($session, $report)) instanceof ImportRollbackReport) {
            rescue(static fn (): bool => $session->forceFill(['result_summary' => [...$session->result_summary ?? [], 'rollback_report_missing' => true]])->save());
        }

        if ($report->isSuccess()) {
            rescue(static fn (): ?array => event(new ImportCompleted($session)));
            rescue(fn () => $this->deleteCompletedArchive($session));
        } else {
            rescue(static fn (): ?array => event(new ImportFailed($session, (string) self::failureReason($report))));
        }

        rescue(fn () => $this->removeUnusedMedia($session));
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

        $unresolved = array_values(array_diff($map->unresolved, $this->refsNotNeededHere($package, $kind)));

        throw_if(
            $unresolved !== [],
            RuntimeException::class,
            'Refusing to execute import with unresolved references.',
        );
    }

    /**
     * What an import can do without: a site import creates its sites and their addresses, and pages
     * that move to a site here take that site's addresses, not those of the website they came from.
     *
     * @return list<string>
     */
    private function refsNotNeededHere(PackageReadResult $package, ImportSessionKind $kind): array
    {
        $refs = [];

        foreach ($package->payload as $entryPath => $contents) {
            if (! str_starts_with($entryPath, 'relations/sites/') && ! str_starts_with($entryPath, 'relations/site-domains/')) {
                continue;
            }

            /** @var array<string, mixed> $descriptor */
            $descriptor = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $ref = $descriptor['ref'] ?? null;

            if (is_string($ref) && $this->isNotNeededHere($entryPath, $ref, $kind)) {
                $refs[] = $ref;
            }
        }

        return array_values(array_unique($refs));
    }

    private function isNotNeededHere(string $entryPath, string $ref, ImportSessionKind $kind): bool
    {
        if (str_starts_with($entryPath, 'relations/sites/')) {
            return $kind === ImportSessionKind::SiteImport && str_starts_with($ref, 'site:');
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

            // A match by itself says that a page here has this very picture. That page keeps it,
            // so the file's own copy is stored. Only a picture somebody chose is taken from here.
            $chosen = isset($resolved[$ref]) && ! in_array($resolved[$ref]->strategy, ['checksum', 'file_name'], true);

            if ($chosen || (isset($resolved[$ref]) && ! is_string($descriptor['checksum'] ?? null))) {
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
        }

        // A picture that could not be stored is named in the result. The pages arrive without it.
        $unresolved = array_values(array_filter($unresolved, static fn (string $ref): bool => ! in_array($ref, array_column($descriptors, 'ref'), true)));

        return new ResolutionMap(resolved: $resolved, unresolved: $unresolved);
    }

    /** Pictures of pages that were skipped, or that kept their own, stay with nobody. */
    private function removeUnusedMedia(ImportSession $session): void
    {
        Media::query()
            ->where('model_type', $session->getMorphClass())
            ->where('model_id', $session->getKey())
            ->get()
            ->each(static fn (Media $media) => rescue(static fn (): ?bool => $media->delete()));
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
