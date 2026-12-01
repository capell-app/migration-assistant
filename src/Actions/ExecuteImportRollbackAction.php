<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use BackedEnum;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Capell\MigrationAssistant\Data\RollbackExecutionResultData;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportRollbackAudit;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\MigrationAssistant\Support\RollbackPurgeGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\PermissionRegistrar;
use Throwable;
use UnexpectedValueException;

/**
 * @method static RollbackExecutionResultData run(ImportRollbackReport $report, ?Authenticatable $actor = null, bool $dryRun = false)
 */
final class ExecuteImportRollbackAction
{
    use AsFake;
    use AsObject;

    /** @var list<Media> media rows this run purged; their stored files are removed once the purge has committed */
    private array $purgedMedia = [];

    /** @var list<int>|null sites whose cached URLs are marked stale once the rollback has committed; null when none are due */
    private ?array $staleSiteIds = null;

    private bool $staleEverySite = false;

    /** Whether this run removed a role grant or removed or restored a role or permission row, so the permission cache is stale. */
    private bool $permissionsChanged = false;

    public function handle(
        ImportRollbackReport $report,
        ?Authenticatable $actor = null,
        bool $dryRun = false,
    ): RollbackExecutionResultData {
        $provenance = $report->provenance;
        $dedicated = is_array($provenance) && data_get($provenance, 'write_plan.execution_mode') === 'dedicated-process';
        try {
            $result = $this->execute($report, $actor, $dryRun);
            // First, before any step below that can fail after the commit: a rollback without model events never fires
            // the permission models' own cache reset, so the cached role and permission map would still name what the
            // rollback removed until something else reset it.
            if ($this->permissionsChanged && class_exists(PermissionRegistrar::class)) {
                resolve(PermissionRegistrar::class)->forgetCachedPermissions();
            }

            $staleSiteIds = $this->staleSiteIds;

            // Both run only after every guarded transaction has committed, so no worker can re-render from rows the
            // rollback has not yet removed, and no file is removed while its row could still be restored.
            if ($staleSiteIds !== null) {
                InvalidateRollbackCachesAction::run($staleSiteIds, $this->staleEverySite);
            }

            $this->removePurgedMediaFiles($dedicated);

            return $result;
        } finally {
            $this->purgedMedia = [];
            $this->staleSiteIds = null;
            $this->staleEverySite = false;
            $this->permissionsChanged = false;
        }
    }

    private function execute(ImportRollbackReport $report, ?Authenticatable $actor, bool $dryRun): RollbackExecutionResultData
    {
        $provenance = $report->provenance;
        if (is_array($provenance) && array_key_exists('write_plan', $provenance)) {
            if (! RollbackProvenance::hasValidSignature($provenance, $report->provenance_signature)) {
                throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid signed in-place rollback plan.');
            }

            $plan = DatabaseImportWritePlan::fromArray(is_array($provenance['write_plan']) ? $provenance['write_plan'] : []);

            return $plan->within(fn (): RollbackExecutionResultData => $this->executeBound($report, $actor, $dryRun, $plan));
        }

        return $this->executeBound($report, $actor, $dryRun, null);
    }

    private function executeBound(ImportRollbackReport $report, ?Authenticatable $actor, bool $dryRun, ?DatabaseImportWritePlan $plan): RollbackExecutionResultData
    {
        $connection = DB::connection($plan?->writerConnection);
        if ($plan instanceof DatabaseImportWritePlan && $actor instanceof Model) {
            $actor = (clone $actor)->setConnection($plan->readerConnection);
        }

        $siteIds = [];
        $everySite = false;
        $result = $connection->transaction(function () use ($report, $actor, $dryRun, &$siteIds, &$everySite, $connection, $plan): RollbackExecutionResultData {
            $actor = $this->freshActor($actor);
            $manualRemaining = null;
            $reportKey = $this->scalarKey($report);
            $lockedReport = ImportRollbackReport::on($plan?->writerConnection)
                ->with('importSession')
                ->lockForUpdate()
                ->find($reportKey);

            if (! $lockedReport instanceof ImportRollbackReport) {
                throw new UnexpectedValueException('Rollback report no longer exists.');
            }

            $provenance = is_array($lockedReport->provenance) ? $lockedReport->provenance : [];

            if (! $this->hasValidProvenance($lockedReport, $provenance)) {
                return $this->rejectedResult($lockedReport, $actor, $dryRun, 'invalid_provenance');
            }

            if ($plan instanceof DatabaseImportWritePlan) {
                $savedManifest = $lockedReport->importSession?->manifest;
                if (! is_array($savedManifest) || ($savedManifest['write_plan'] ?? null) !== $plan->toArray()) {
                    throw InPlaceDatabaseRefusalReason::Invalid->exception('The rollback physical plan does not match the imported session.');
                }
            }

            $entries = $provenance['entries'] ?? null;

            if (! is_array($entries) || ! array_is_list($entries)) {
                return $this->rejectedResult($lockedReport, $actor, $dryRun, 'invalid_provenance');
            }

            $version = $provenance['version'] ?? null;
            if (! is_int($version)) {
                return $this->rejectedResult($lockedReport, $actor, $dryRun, 'invalid_provenance');
            }

            $images = $lockedReport->before_images;
            if ($version === 2 && (! is_array($images) || ! array_is_list($images) || count($images) !== count($entries))) {
                return $this->rejectedResult($lockedReport, $actor, $dryRun, 'invalid_provenance');
            }

            foreach ($entries as $index => $entry) {
                if ($plan instanceof DatabaseImportWritePlan && $plan->executionMode !== 'dedicated-process' && (! is_array($entry) || ($entry['type'] ?? null) !== 'setting' || ($entry['site_id'] ?? null) !== null || count($plan->targets) !== 1)) {
                    throw InPlaceDatabaseRefusalReason::Target->exception('The rollback target is outside the in-place settings plan.');
                }

                if (! is_array($entry) || ! $this->isValidEntry($entry, $version) || ($version === 2 && ((! is_string($entry['before_hash'] ?? null) || ! hash_equals($entry['before_hash'], hash('sha256', json_encode($images[$index], JSON_THROW_ON_ERROR)))) || (($entry['operation'] === 'created') !== ($images[$index] === null)) || ($images[$index] !== null && ! is_array($images[$index]))))) {
                    return $this->rejectedResult($lockedReport, $actor, $dryRun, 'invalid_provenance');
                }
            }

            $authorized = $plan instanceof DatabaseImportWritePlan
                ? $actor instanceof Model && $this->actorIsActive($actor) && resolve(AuthorizeInPlaceRollbackActorAction::class)->handle($plan->readerConnection, $actor)
                : (($version !== 2 || ! (! $actor instanceof Authenticatable || ! $this->isGlobalActor($actor) || ! $this->hasGlobalRollbackPermission($actor))) && $this->actorCanRollbackEntries($actor, $entries));
            if (! $authorized) {
                return $this->rejectedResult($lockedReport, $actor, $dryRun, 'unauthorized');
            }

            $summary = is_array($lockedReport->summary) ? $lockedReport->summary : [];
            $previous = $summary['rollback_execution'] ?? null;
            $resolved = [];
            if ($version === 2 && is_array($previous)) {
                $resolved = $previous['resolved_indices'] ?? null;
                $signature = $previous['resolved_signature'] ?? null;
                if (! is_array($resolved) || ! array_is_list($resolved) || ! is_string($signature) || ! RollbackProvenance::hasValidSignature(['report_uuid' => $lockedReport->uuid, 'resolved_indices' => $resolved], $signature)) {
                    return $this->rejectedResult($lockedReport, $actor, $dryRun, 'invalid_provenance');
                }

                $seenIndices = [];
                foreach ($resolved as $resolvedIndex) {
                    if (! is_int($resolvedIndex) || ! array_key_exists($resolvedIndex, $entries) || isset($seenIndices[$resolvedIndex])) {
                        return $this->rejectedResult($lockedReport, $actor, $dryRun, 'invalid_provenance');
                    }

                    $seenIndices[$resolvedIndex] = true;
                }
            }

            $matched = 0;
            $skipped = [];
            $deletable = [];
            $missing = [];
            $pairs = [];
            // Grants this run does not delete outright, removed only if the run deletes the user or role they connect.
            $orphanCandidates = [];
            $softDeleted = [];

            foreach (array_reverse($entries, true) as $index => $entry) {
                if ($version === 2 && in_array($index, $resolved, true)) {
                    // An earlier run kept this grant and resolved it, but this run may now remove its user or role.
                    if (($entry['type'] ?? null) === RollbackProvenance::ROLE_PAIR && $this->rolePairRow($connection, $entry, lock: true)) {
                        $orphanCandidates[] = [$entry, $index];
                    }

                    continue;
                }

                if (($entry['type'] ?? null) === RollbackProvenance::ROLE_PAIR) {
                    $pairMapping = $entry['mapping'];
                    if ($plan instanceof DatabaseImportWritePlan) {
                        // A signed in-place report names each planned table; an assignment outside it is never touched.
                        $pairTable = $connection->getTablePrefix() . RollbackProvenance::rolePairColumns()['table'];
                        $pairClass = is_array($pairMapping) ? ($pairMapping['target_class'] ?? null) : null;
                        if ($plan->executionMode !== 'dedicated-process' || ! is_string($pairClass) || ($plan->targets[$pairClass] ?? null) !== $pairTable) {
                            throw InPlaceDatabaseRefusalReason::Target->exception('The signed role assignment is outside its original target plan.');
                        }
                    }

                    $pairPresent = $this->rolePairRow($connection, $entry, lock: true);
                    // As for a model, a present assignment needs its source key unchanged; a removed one only an unchanged or absent key.
                    if (is_array($pairMapping) && ! $this->mappingUnchanged($connection, $pairMapping, allowMissing: ! $pairPresent)) {
                        $skipped[] = $this->skip($entry, 'mapping_changed');
                        // Kept, as a later import now claims it, unless the rollback removes the user or role it connects.
                        $orphanCandidates[] = [$entry, $index];

                        continue;
                    }

                    $pairMappingId = is_array($pairMapping) ? $pairMapping['id'] : null;
                    if (! $pairPresent) {
                        $missing[] = [$index, $pairMappingId];
                        $skipped[] = $this->skip($entry, 'missing');

                        continue;
                    }

                    $matched++;
                    $pairs[] = [$entry, $index, $pairMappingId];

                    continue;
                }

                $targetClass = null;
                if ($plan instanceof DatabaseImportWritePlan) {
                    if ($plan->executionMode === 'dedicated-process') {
                        $entryMapping = $entry['mapping'] ?? null;
                        $plannedClass = is_array($entryMapping) ? ($entryMapping['target_class'] ?? null) : null;
                        if (! is_string($plannedClass) || ! isset($plan->targets[$plannedClass])) {
                            throw InPlaceDatabaseRefusalReason::Target->exception('The signed rollback mapping is outside its original target plan.');
                        }

                        $targetClass = $plannedClass;
                    } else {
                        $targetClass = array_key_first($plan->targets);
                    }
                }

                $model = RollbackProvenance::findEntryModel($entry, lockForUpdate: true, connection: $plan?->writerConnection, targetClass: $targetClass);

                if (! $model instanceof Model) {
                    if ($version === 2) {
                        $mapping = $entry['mapping'];
                        if (is_array($mapping)) {
                            $currentMapping = $connection->table(TableName::resolve('import_source_keys'))->where('id', $mapping['id'])->lockForUpdate()->first();
                            if ($currentMapping !== null && ($currentMapping->target_class !== $mapping['target_class'] || $currentMapping->target_id !== $mapping['target_id'] || $currentMapping->source_checksum !== $mapping['source_checksum'] || $currentMapping->target_checksum !== $mapping['target_checksum'])) {
                                $skipped[] = $this->skip($entry, 'mapping_changed');

                                continue;
                            }
                        }

                        $missing[] = [$index, is_array($mapping) ? $mapping['id'] : null];
                    }

                    $skipped[] = $this->skip($entry, 'missing');

                    continue;
                }

                $plan?->assertTarget($model);
                $matched++;
                $reason = RollbackProvenance::matchesEntry($model, $entry, $plan instanceof DatabaseImportWritePlan && ($plan->executionMode !== 'dedicated-process' || $model instanceof SettingsProperty) ? 'setting' : null);

                if ($reason === null && $version === 2 && (! is_string($entry['after_hash'] ?? null) || ! hash_equals($entry['after_hash'], hash('sha256', json_encode($model->getAttributes(), JSON_THROW_ON_ERROR))))) {
                    $reason = 'edited_after_import';
                }

                if ($reason !== null) {
                    $skipped[] = $this->skip($entry, $reason);

                    continue;
                }

                $mapping = $version === 2 ? $entry['mapping'] : null;
                if (is_array($mapping)) {
                    $currentMapping = $connection->table(TableName::resolve('import_source_keys'))->where('id', $mapping['id'])->lockForUpdate()->first();
                    if ($currentMapping === null || $currentMapping->target_class !== $model::class || $currentMapping->target_id !== $mapping['target_id'] || $currentMapping->target_class !== $mapping['target_class'] || $currentMapping->target_id !== $mapping['target_id'] || $currentMapping->source_checksum !== $mapping['source_checksum'] || $currentMapping->target_checksum !== $mapping['target_checksum']) {
                        $skipped[] = $this->skip($entry, 'mapping_changed');

                        continue;
                    }
                }

                $operation = $version === 2 ? $entry['operation'] : 'created';
                if (! $this->actorMayChangeRecord($actor, $operation === 'updated' ? 'updated' : 'created', $model)) {
                    return $this->rejectedResult($lockedReport, $actor, $dryRun, 'unauthorized');
                }

                $deletable[] = [$model, $operation, $version === 2 ? $images[$index] : null, $mapping, $index];
            }

            $deleted = 0;
            $restored = 0;
            // Signed grants the rollback's clean-up removes with their user or role, so a dry run counts what a real run leaves.
            $leaving = [];

            if (! $dryRun) {
                foreach ($missing as [$index, $mappingId]) {
                    if ($mappingId !== null) {
                        $connection->table(TableName::resolve('import_source_keys'))->where('id', $mappingId)->delete();
                    }

                    $resolved[] = $index;
                }

                // A grant made again by hand after the import is identical to the imported one, and no revoke path can be
                // watched completely (raw writes and relation syncs fire no event), so the rollback never deletes a grant:
                // it removes only the source key the import created and leaves the grant as a manual step.
                foreach ($pairs as [, $index, $pairMappingId]) {
                    if ($pairMappingId !== null) {
                        $connection->table(TableName::resolve('import_source_keys'))->where('id', $pairMappingId)->delete();
                    }

                    $resolved[] = $index;
                }

                foreach ($deletable as [$model, $operation, $image, $mapping, $index]) {
                    if ($plan instanceof DatabaseImportWritePlan) {
                        resolve(FinalisePlannedContentGraphAction::class)->handle($plan, $model);
                    }

                    if ($operation === 'updated') {
                        $imageKey = is_array($image) ? ($image[$model->getKeyName()] ?? null) : null;
                        $modelKey = $model->getKey();
                        if ((! is_int($imageKey) && ! is_string($imageKey)) || (! is_int($modelKey) && ! is_string($modelKey)) || (string) $imageKey !== (string) $modelKey) {
                            throw new UnexpectedValueException('Invalid rollback before-image.');
                        }

                        $model->setRawAttributes($image);
                        $model->timestamps = false;
                        if (! $model->save()) {
                            throw new UnexpectedValueException('Rollback target could not be restored.');
                        }

                        $restored++;
                        $this->notePermissionModel($model);
                    } else {
                        // A row the import created is purged, not soft-deleted, so its unique keys are free for a re-import.
                        $soft = in_array(SoftDeletes::class, class_uses_recursive($model), true);
                        $blocker = $soft ? RollbackPurgeGuard::blockingReference($model) : null;
                        try {
                            // A failed observer or constraint must leave this record intact without undoing
                            // other independent creations already recovered by a version-one report.
                            $connection->transaction(static function () use ($model, $soft, $blocker): void {
                                $removed = $soft && $blocker === null ? $model->forceDelete() : $model->delete();
                                throw_unless($removed === true, UnexpectedValueException::class, 'Rollback target could not be deleted.');
                            });
                        } catch (Throwable $exception) {
                            // Planned database rollback remains atomic. Connection/transaction failures and
                            // programming errors also abort; only recoverable deletion failures are reported.
                            if ($version !== 1 || ! $connection->getPdo()->inTransaction()
                                || ($exception instanceof QueryException && ! str_starts_with((string) $exception->getCode(), '23'))
                                || (! $exception instanceof QueryException && ! $exception instanceof RuntimeException)) {
                                throw $exception;
                            }

                            $entry = RollbackProvenance::entryFor($model);
                            $skipped[] = $this->skip($entry, 'delete_failed');
                            Log::warning('Import rollback could not delete a recorded creation.', [
                                'report_uuid' => $lockedReport->uuid,
                                'type' => $entry['type'], 'id' => $entry['id'], 'exception' => $exception::class,
                            ]);

                            continue;
                        }

                        if ($blocker !== null) {
                            $softDeleted[] = ['type' => RollbackProvenance::entryFor($model)['type'], 'id' => $this->scalarKey($model), 'reason' => 'has_references:' . $blocker];
                        }

                        if ($model instanceof Media && $blocker === null) {
                            // A signed in-place rollback runs without model events, so the media observer never removes the file.
                            $this->purgedMedia[] = $model;
                        }

                        $deleted++;
                        $this->notePermissionModel($model);
                    }

                    if ($version === 2) {
                        $resolved[] = $index;
                    }

                    if (is_array($mapping)) {
                        // An adopted row was updated by the import, but its source key is the import's own: with no
                        // earlier checksums to restore, the key goes, so a re-import adopts the restored row again.
                        if ($operation === 'created' || ($mapping['previous_source_checksum'] === null && $mapping['previous_target_checksum'] === null)) {
                            $connection->table(TableName::resolve('import_source_keys'))->where('id', $mapping['id'])->delete();
                        } else {
                            $connection->table(TableName::resolve('import_source_keys'))->where('id', $mapping['id'])->update([
                                'source_checksum' => $mapping['previous_source_checksum'],
                                'target_checksum' => $mapping['previous_target_checksum'],
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }

                // A grant whose user or role this rollback deleted can no longer be anyone's: left behind, its keys could
                // pass a privilege to whatever row reuses them. A rollback without model events never detaches it otherwise.
                foreach ($pairs as [$entry]) {
                    if ($this->rolePairHoldersRemain($connection, $entry)) {
                        $skipped[] = $this->skip($entry, 'grant_kept');
                    } elseif ($this->rolePairQuery($connection, $entry)->delete() > 0) {
                        $deleted++;
                        $this->permissionsChanged = true;
                    }
                }

                foreach ($orphanCandidates as [$entry]) {
                    if (! $this->rolePairHoldersRemain($connection, $entry) && $this->rolePairQuery($connection, $entry)->delete() > 0) {
                        $deleted++;
                        $this->permissionsChanged = true;
                    }
                }

                sort($resolved);
                $summary['rollback_execution'] = [
                    'deleted' => $deleted,
                    'manual_remaining' => $manualRemaining = $this->remainingManualSteps($lockedReport, $provenance, $connection, $plan),
                    'restored' => $restored,
                    'executed_at' => now()->toISOString(),
                    'matched' => $matched,
                    'resolved' => $version === 2 ? count($resolved) : count($deletable),
                    'resolved_indices' => $resolved,
                    'resolved_signature' => RollbackProvenance::sign(['report_uuid' => $lockedReport->uuid, 'resolved_indices' => $resolved]),
                    'skipped' => $skipped,
                    'soft_deleted' => $softDeleted,
                ];

                $lockedReport->forceFill(['summary' => $summary])->save();
            } else {
                // A dry run deletes nothing, so it predicts the users and roles the real run removes and leaves out the
                // grants its clean-up would take with them.
                $removed = $this->holdersRemoved($deletable);
                foreach ($pairs as [$entry, $index]) {
                    if ($this->rolePairHoldersRemain($connection, $entry, $removed)) {
                        $skipped[] = $this->skip($entry, 'grant_kept');
                    } else {
                        $leaving[$index] = true;
                    }
                }

                foreach ($orphanCandidates as [$entry, $index]) {
                    if (! $this->rolePairHoldersRemain($connection, $entry, $removed)) {
                        $leaving[$index] = true;
                    }
                }
            }

            $result = new RollbackExecutionResultData(
                matched: $matched,
                deleted: $deleted,
                skipped: $skipped,
                dryRun: $dryRun,
                restored: $restored,
                manualInstructions: $manualRemaining ?? $this->remainingManualSteps($lockedReport, $provenance, $connection, $plan, $leaving),
            );

            $this->audit($lockedReport, $actor, $result, $skipped === [] ? 'completed' : 'completed_with_skips');
            $siteIds = array_values(array_unique(array_filter(array_column($entries, 'site_id'), is_int(...))));
            $everySite = in_array(null, array_column($entries, 'site_id'), true);

            return $result;
        });
        if (! $dryRun && ! $result->rejected && ($result->deleted + $result->restored) > 0) {
            // Removing or restoring rows quietly leaves the public HTML cache serving the imported pages.
            $this->staleSiteIds = $siteIds;
            $this->staleEverySite = $everySite;
        }

        return $result;
    }

    /**
     * Every purged file is attempted. The rows are already gone and a rerun resolves nothing, so the failures are named
     * for manual removal: logged, or raised together from a dedicated process whose operator must act on them.
     */
    private function removePurgedMediaFiles(bool $dedicated): void
    {
        $failed = [];
        foreach ($this->purgedMedia as $media) {
            try {
                resolve(Filesystem::class)->removeAllFiles($media);
            } catch (Throwable $exception) {
                try {
                    $path = $media->getPathRelativeToRoot();
                } catch (Throwable) {
                    $path = $media->file_name;
                }

                $failed[] = sprintf('media %s on disk %s at %s (%s)', (string) $this->scalarKey($media), $media->disk, $path, $exception::class);
            }
        }

        $this->purgedMedia = [];
        if ($failed === []) {
            return;
        }

        if ($dedicated) {
            throw new RuntimeException('The rollback has committed, but these purged media files could not be removed: ' . implode('; ', $failed) . '.');
        }

        foreach ($failed as $failure) {
            logger()->warning('Import rollback could not remove a purged media file: ' . $failure);
        }
    }

    /**
     * @param  array<array-key, mixed>  $provenance
     */
    private function hasValidProvenance(ImportRollbackReport $report, array $provenance): bool
    {
        $session = $report->importSession;

        return $session !== null
            && $this->hasExactKeys($provenance, [
                'entries',
                'executed_at',
                'report_uuid',
                'session_user_id',
                'session_uuid',
                'version',
                ...(array_key_exists('write_plan', $provenance) ? ['write_plan'] : []),
                ...(array_key_exists('manual', $provenance) ? ['manual'] : []),
            ])
            && in_array($provenance['version'] ?? null, [1, 2], true)
            && ($provenance['report_uuid'] ?? null) === $report->uuid
            && ($provenance['session_uuid'] ?? null) === $session->uuid
            && ($provenance['session_user_id'] ?? null) === $session->user_id
            && is_string($provenance['executed_at'] ?? null)
            && RollbackProvenance::hasValidSignature($provenance, $report->provenance_signature);
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function isValidEntry(array $entry, int $version): bool
    {
        $type = $entry['type'] ?? null;
        if ($type === RollbackProvenance::ROLE_PAIR) {
            return $version === 2 && $this->isValidRolePairEntry($entry);
        }

        $versionOneKeys = ['created_at', 'id', 'site_id', 'type', 'updated_at'];
        $validFingerprint = true;
        if ($version === 1 && array_key_exists('attributes_hash', $entry)) {
            $versionOneKeys[] = 'attributes_hash';
            $validFingerprint = is_string($entry['attributes_hash']) && preg_match('/\A[a-f0-9]{64}\z/', $entry['attributes_hash']) === 1;
        }

        return $validFingerprint && $this->hasExactKeys($entry, $version === 2 ? ['after_hash', 'before_hash', 'created_at', 'id', 'mapping', 'operation', 'site_id', 'type', 'updated_at'] : $versionOneKeys)
            && ($version !== 2 || ($this->validMapping($entry['mapping'] ?? null, $entry['operation'] ?? null) && in_array($entry['operation'] ?? null, ['created', 'updated'], true) && is_string($entry['after_hash'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $entry['after_hash']) === 1 && is_string($entry['before_hash'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $entry['before_hash']) === 1))
            && is_string($type)
            && RollbackProvenance::isAllowedType($type)
            && (is_int($entry['id'] ?? null) || is_string($entry['id'] ?? null))
            && (is_int($entry['site_id'] ?? null) || ($version === 2 && array_key_exists('site_id', $entry) && $entry['site_id'] === null))
            && is_string($entry['created_at'] ?? null)
            && is_string($entry['updated_at'] ?? null);
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function isValidRolePairEntry(array $entry): bool
    {
        $roleId = $entry['role_id'] ?? null;
        $modelType = $entry['model_type'] ?? null;
        $modelId = $entry['model_id'] ?? null;

        $teamId = $entry['team_id'] ?? null;

        $mapping = $entry['mapping'] ?? null;

        return $this->hasExactKeys($entry, ['after_hash', 'before_hash', 'id', 'mapping', 'model_id', 'model_type', 'operation', 'role_id', 'site_id', 'team_id', 'type'])
            && (is_int($roleId) || is_string($roleId)) && is_string($modelType) && $modelType !== '' && (is_int($modelId) || is_string($modelId))
            && ($teamId === null || is_int($teamId) || is_string($teamId))
            && $this->validMapping($mapping, 'created')
            && $entry === RollbackProvenance::rolePairEntry($roleId, $modelType, $modelId, $teamId, is_array($mapping) ? $mapping : null);
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function rolePairRow(ConnectionInterface $connection, array $entry, bool $lock): bool
    {
        $query = $this->rolePairQuery($connection, $entry);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->exists();
    }

    /**
     * The pivot rows of one journalled assignment. With teams enabled, or an assignment journalled under a team, the
     * team key is part of the identity: the same role and user may hold another team's assignment that must stay.
     *
     * @param  array<array-key, mixed>  $entry
     */
    private function rolePairQuery(ConnectionInterface $connection, array $entry): Builder
    {
        $columns = RollbackProvenance::rolePairColumns();
        $query = $connection->table($columns['table'])->where($columns['role'], $entry['role_id'])->where('model_type', $entry['model_type'])->where($columns['model'], $entry['model_id']);
        $teamColumn = $columns['team'];
        if ($teamColumn === null && ($entry['team_id'] ?? null) !== null) {
            $teamColumn = is_string(config('permission.column_names.team_foreign_key')) ? config('permission.column_names.team_foreign_key') : 'team_id';
        }

        if ($teamColumn !== null) {
            ($entry['team_id'] ?? null) === null ? $query->whereNull($teamColumn) : $query->where($teamColumn, $entry['team_id']);
        }

        return $query;
    }

    /**
     * Whether the user and role a journalled grant connects still exist. A holder whose class or table cannot be
     * resolved counts as present, so the grant is kept rather than deleted on a guess.
     *
     * @param  array<array-key, mixed>  $entry
     * @param  array<string, true>  $removed  holders a dry run predicts the real run deletes, keyed by table and key
     */
    private function rolePairHoldersRemain(Connection $connection, array $entry, array $removed = []): bool
    {
        $modelType = $entry['model_type'] ?? null;
        $modelClass = is_string($modelType) ? (Relation::getMorphedModel($modelType) ?? $modelType) : null;
        $roleClass = config('permission.models.role');
        foreach ([[$modelClass, $entry['model_id'] ?? null], [$roleClass, $entry['role_id'] ?? null]] as [$class, $key]) {
            if (! is_string($class) || ! is_a($class, Model::class, true) || (! is_int($key) && ! is_string($key))) {
                continue;
            }

            $holder = new $class;
            if (isset($removed[$holder->getTable() . "\0" . $key])) {
                return false;
            }

            // Checked first: on PostgreSQL a failed query, even one caught here, aborts the rollback's transaction.
            $schema = $connection->getSchemaBuilder();
            if (! $schema->hasTable($holder->getTable()) || ! $schema->hasColumn($holder->getTable(), $holder->getKeyName())) {
                continue;
            }

            try {
                if (! $connection->table($holder->getTable())->where($holder->getKeyName(), $key)->exists()) {
                    return false;
                }
            } catch (QueryException) {
                continue;
            }
        }

        return true;
    }

    private function notePermissionModel(Model $model): void
    {
        foreach (['role', 'permission'] as $name) {
            $class = config('permission.models.' . $name);
            if (is_string($class) && $model instanceof $class) {
                $this->permissionsChanged = true;
            }
        }
    }

    /**
     * The rows the real run purges: created rows, apart from a soft-deletable one something still references, which
     * is only soft-deleted and so keeps its grants.
     *
     * @param  list<array{0: Model, 1: mixed, 2: mixed, 3: mixed, 4: int}>  $deletable
     * @return array<string, true>
     */
    private function holdersRemoved(array $deletable): array
    {
        $removed = [];
        foreach ($deletable as [$model, $operation]) {
            $key = $model->getKey();
            if ($operation !== 'created' || (! is_int($key) && ! is_string($key))) {
                continue;
            }

            if (in_array(SoftDeletes::class, class_uses_recursive($model), true) && RollbackPurgeGuard::blockingReference($model) !== null) {
                continue;
            }

            $removed[$model->getTable() . "\0" . $key] = true;
        }

        return $removed;
    }

    private function validMapping(mixed $mapping, mixed $operation): bool
    {
        if ($mapping === null) {
            return true;
        }

        if (! is_array($mapping) || ! $this->hasExactKeys($mapping, ['id', 'target_class', 'target_id', 'source_checksum', 'target_checksum', 'previous_source_checksum', 'previous_target_checksum'])) {
            return false;
        }

        if ($operation === 'created' && ($mapping['previous_source_checksum'] !== null || $mapping['previous_target_checksum'] !== null)) {
            return false;
        }

        // An update either restores both earlier checksums, or adopted a row with no earlier source key and has neither.
        if ($operation === 'updated' && is_string($mapping['previous_source_checksum']) !== is_string($mapping['previous_target_checksum'])) {
            return false;
        }

        return is_int($mapping['id']) && is_string($mapping['target_class']) && is_string($mapping['target_id'])
            && is_string($mapping['source_checksum']) && is_string($mapping['target_checksum'])
            && (is_string($mapping['previous_source_checksum']) || $mapping['previous_source_checksum'] === null)
            && (is_string($mapping['previous_target_checksum']) || $mapping['previous_target_checksum'] === null);
    }

    /**
     * @param  list<array<array-key, mixed>>  $entries
     */
    private function actorCanRollbackEntries(?Authenticatable $actor, array $entries): bool
    {
        if (! $actor instanceof Authenticatable || ! $this->actorIsActive($actor)) {
            return false;
        }

        if ($entries === []) {
            return $this->isGlobalActor($actor) && $this->hasGlobalRollbackPermission($actor);
        }

        if (array_filter($entries, static fn (array $entry): bool => $entry['site_id'] === null) !== [] && (! $this->isGlobalActor($actor) || ! $this->hasGlobalRollbackPermission($actor))) {
            return false;
        }

        $siteIds = array_values(array_unique(array_filter(array_column($entries, 'site_id'), is_int(...))));

        return array_all($siteIds, fn (int $siteId): bool => $this->actorCanRollbackSite($actor, $siteId));
    }

    /**
     * A record whose model has a registered policy is changed only when that policy allows it; Capell Admin registers
     * policies for roles, users, pages and other admin resources. Records whose model has no registered policy, such as
     * settings properties, permissions and translations, have no per-record rule to apply; the actor has already passed
     * the session checks (active, `import-session.rollback`, global administrator for global rows and site permission
     * for each affected site), which are what authorise reverting them.
     */
    private function actorMayChangeRecord(?Authenticatable $actor, string $operation, Model $model): bool
    {
        if (Gate::getPolicyFor($model) === null) {
            return $actor instanceof Authenticatable;
        }

        return Gate::forUser($actor)->allows($operation === 'updated' ? 'update' : 'delete', $model);
    }

    private function actorCanRollbackSite(Authenticatable $actor, int $siteId): bool
    {
        try {
            if ($this->isGlobalActor($actor)) {
                return $this->hasGlobalRollbackPermission($actor);
            }

            if (! method_exists($actor, 'getAssignedSiteIds')) {
                return false;
            }

            $assignedSiteIds = $actor->getAssignedSiteIds();

            if (! $assignedSiteIds->contains($siteId)) {
                return false;
            }

            if (! method_exists($actor, 'hasPermissionForSite')) {
                return $this->hasGlobalRollbackPermission($actor);
            }

            $site = Site::query()->withoutGlobalScopes()->find($siteId);

            return $site instanceof Site
                && $actor->hasPermissionForSite($site, MigrationAssistantPermission::ImportSessionRollback->value) === true;
        } catch (Throwable) {
            return false;
        }
    }

    private function hasGlobalRollbackPermission(Authenticatable $actor): bool
    {
        if (! method_exists($actor, 'checkPermissionTo')) {
            return false;
        }

        try {
            return $actor->checkPermissionTo(MigrationAssistantPermission::ImportSessionRollback->value) === true;
        } catch (Throwable) {
            return false;
        }
    }

    private function isGlobalActor(Authenticatable $actor): bool
    {
        try {
            return method_exists($actor, 'isGlobalAdmin') && $actor->isGlobalAdmin() === true;
        } catch (Throwable) {
            return false;
        }
    }

    private function actorIsActive(Authenticatable $actor): bool
    {
        if (method_exists($actor, 'isActive') && $actor->isActive() !== true) {
            return false;
        }

        if (! $actor instanceof Model) {
            return true;
        }

        $attributes = $actor->getAttributes();

        foreach (['is_active', 'active'] as $attribute) {
            if (array_key_exists($attribute, $attributes) && $attributes[$attribute] === false) {
                return false;
            }
        }

        if (($attributes['disabled_at'] ?? null) !== null || ($attributes['deactivated_at'] ?? null) !== null) {
            return false;
        }

        $status = $attributes['status'] ?? null;
        $status = $status instanceof BackedEnum ? $status->value : $status;

        return ! is_string($status)
            || ! in_array(mb_strtolower($status), ['disabled', 'inactive', 'suspended', 'blocked'], true);
    }

    private function freshActor(?Authenticatable $actor): ?Authenticatable
    {
        if (! $actor instanceof Model) {
            return $actor;
        }

        $freshActor = $actor->newQuery()->find($actor->getAuthIdentifier());

        return $freshActor instanceof Authenticatable ? $freshActor : null;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $expectedKeys
     */
    private function hasExactKeys(array $value, array $expectedKeys): bool
    {
        $actualKeys = array_keys($value);
        sort($actualKeys);
        sort($expectedKeys);

        return $actualKeys === $expectedKeys;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @return array{type: string, id: int|string, reason: string}
     */
    private function skip(array $entry, string $reason): array
    {
        $type = $entry['type'] ?? null;
        $id = $entry['id'] ?? null;

        if (! is_string($type) || (! is_int($id) && ! is_string($id))) {
            throw new UnexpectedValueException('Expected a validated rollback entry.');
        }

        return [
            'type' => $type,
            'id' => $id,
            'reason' => $reason,
        ];
    }

    private function rejectedResult(
        ImportRollbackReport $report,
        ?Authenticatable $actor,
        bool $dryRun,
        string $reason,
    ): RollbackExecutionResultData {
        $result = new RollbackExecutionResultData(
            matched: 0,
            deleted: 0,
            skipped: [['type' => 'report', 'id' => $this->scalarKey($report), 'reason' => $reason]],
            dryRun: $dryRun,
            rejected: true,
            manualInstructions: $this->manualInstructions($report),
        );

        $this->audit($report, $actor, $result, 'rejected');

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $mapping  a validated mapping
     */
    private function mappingUnchanged(ConnectionInterface $connection, array $mapping, bool $allowMissing): bool
    {
        $current = $connection->table(TableName::resolve('import_source_keys'))->where('id', $mapping['id'])->lockForUpdate()->first();
        if ($current === null) {
            return $allowMissing;
        }

        return $current->target_class === $mapping['target_class'] && $current->target_id === $mapping['target_id'] && $current->source_checksum === $mapping['source_checksum'] && $current->target_checksum === $mapping['target_checksum'];
    }

    /**
     * Counted after the rollback's own deletions, so a step whose row the rollback removed by cascade, or an operator
     * already removed, no longer counts. A step without a row, or a row outside an in-place plan's targets, always does.
     *
     * @param  array<array-key, mixed>  $provenance
     * @param  array<int, true>  $leaving  grants a dry run predicts the clean-up removes, keyed by entry index
     */
    private function remainingManualSteps(ImportRollbackReport $report, array $provenance, Connection $connection, ?DatabaseImportWritePlan $plan, array $leaving = []): int
    {
        $remaining = $this->remainingRoleGrants($provenance, $connection, $leaving);
        $steps = $provenance['manual'] ?? null;
        if (! is_array($steps) || ! array_is_list($steps)) {
            return $remaining + $this->manualInstructions($report);
        }

        foreach ($steps as $step) {
            $table = is_array($step) ? ($step['table'] ?? null) : null;
            $row = is_array($step) ? ($step['row'] ?? null) : null;
            if (! is_string($table) || $table === '' || ! is_array($row) || $row === [] || ($plan instanceof DatabaseImportWritePlan && ! in_array($connection->getTablePrefix() . $table, $plan->targets, true))) {
                $remaining++;

                continue;
            }

            $columns = array_keys($row);
            $schema = $connection->getSchemaBuilder();
            // A table or column dropped or renamed since the import leaves the step for the operator rather than aborting
            // the rollback after its deletions.
            if (array_filter($columns, is_string(...)) !== $columns || ! $schema->hasTable($table) || ! $schema->hasColumns($table, $columns)) {
                $remaining++;

                continue;
            }

            $query = $connection->table($table);
            foreach ($row as $column => $value) {
                $value === null ? $query->whereNull($column) : $query->where($column, $value);
            }

            try {
                $remaining += $query->exists() ? 1 : 0;
            } catch (QueryException) {
                $remaining++;
            }
        }

        return $remaining;
    }

    /**
     * Every signed role assignment whose grant is still there: the rollback never deletes one, so the operator decides
     * whether it is still the import's. Counted from the signed entries, so reports written before grants were kept count
     * them too.
     *
     * @param  array<array-key, mixed>  $provenance
     * @param  array<int, true>  $leaving
     */
    private function remainingRoleGrants(array $provenance, Connection $connection, array $leaving): int
    {
        $entries = $provenance['entries'] ?? null;
        if (! is_array($entries)) {
            return 0;
        }

        $remaining = 0;
        foreach ($entries as $index => $entry) {
            if (! is_array($entry) || ($entry['type'] ?? null) !== RollbackProvenance::ROLE_PAIR || isset($leaving[$index])) {
                continue;
            }

            try {
                $remaining += $this->rolePairRow($connection, $entry, lock: false) ? 1 : 0;
            } catch (QueryException) {
                $remaining++;
            }
        }

        return $remaining;
    }

    /** The changes the report lists for manual recovery; reports written before the count was recorded give none. */
    private function manualInstructions(ImportRollbackReport $report): int
    {
        $count = data_get($report->summary, 'manual_instructions');

        return is_int($count) && $count > 0 ? $count : 0;
    }

    private function scalarKey(Model $model): int|string
    {
        $key = $model->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new UnexpectedValueException('Expected a scalar model key.');
        }

        return $key;
    }

    private function audit(
        ImportRollbackReport $report,
        ?Authenticatable $actor,
        RollbackExecutionResultData $result,
        string $outcome,
    ): void {
        $actorId = $actor?->getAuthIdentifier();

        ImportRollbackAudit::on($report->getConnectionName())->create([
            'import_rollback_report_id' => $report->getKey(),
            'actor_id' => is_int($actorId) ? $actorId : null,
            'dry_run' => $result->dryRun,
            'outcome' => $outcome,
            'matched' => $result->matched,
            'deleted' => $result->deleted,
            'restored' => $result->restored,
            'skipped' => $result->skipped,
        ]);
    }
}
