<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use Capell\Core\Models\Media;
use Capell\Core\Support\Media\MediaUse;
use Capell\MigrationAssistant\Contracts\KeepsImportFiles;
use Capell\MigrationAssistant\Data\ImportRetentionReportData;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry;
use Capell\MigrationAssistant\Support\RollbackDecision;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/** @method static ImportRetentionReportData run(bool $prune = false) */
final class PruneImportEvidenceAction
{
    use AsFake;
    use AsObject;

    public function handle(bool $prune = false): ImportRetentionReportData
    {
        $days = config('migration-assistant.retention.days', 30);
        $days = is_numeric($days) ? max(1, (int) $days) : 30;

        $report = new ImportRetentionReportData($days, ! $prune);
        $diskName = config('migration-assistant.disk', 'local');
        $disk = Storage::disk(is_string($diskName) ? $diskName : 'local');
        $cutoff = now()->subDays($days);

        $countedPaths = [];

        foreach (ImportSession::query()->lazyById() as $candidate) {
            $report->sessions++;
            try {
                $pruned = DB::transaction(function () use ($candidate, $report, $disk, $cutoff, $prune, &$countedPaths): bool {
                    $session = ImportSession::query()->lockForUpdate()->find($candidate->id);
                    if (! $session instanceof ImportSession) {
                        return false;
                    }

                    $path = $session->source_package_path;
                    $exists = is_string($path) && $path !== '' && $disk->exists($path);
                    $bytes = $exists ? $disk->size($path) : 0;
                    if (is_string($path) && ! isset($countedPaths[$path])) {
                        $report->archiveBytes += $bytes;
                        $countedPaths[$path] = true;
                    }

                    // An import that nobody confirmed has written nothing, and its screen cannot be opened again.
                    if ($session->legal_hold || $session->status->isInProgress()
                        || $session->updated_at === null || $session->updated_at->greaterThanOrEqualTo($cutoff)
                        || RetryImportSessionAction::hasUnresolvedCreatedModels($session)) {
                        return false;
                    }

                    // Somebody may have put a picture of an import that failed on a page since. It stays then, and its import too.
                    $pictures = $this->pictures($session);

                    if ($this->areInUse($pictures)) {
                        return false;
                    }

                    // A folder is removed only by the importer that made it. One that nobody answers for stays.
                    $keeper = null;

                    if ($session->working_dir !== null && $session->working_dir !== '') {
                        $keeper = resolve(ImportSessionExecutorRegistry::class)->executorFor($session);

                        if (! $keeper instanceof KeepsImportFiles) {
                            throw new RuntimeException('Unmanaged import working directory.');
                        }

                        $bytes = $keeper->sizeOfFiles($session);
                    }

                    if (! $keeper instanceof KeepsImportFiles && is_string($path) && $path !== '') {
                        $root = config('migration-assistant.paths.imports', 'migration-assistant/imports');
                        if (! is_string($root) || $root === '' || ! str_starts_with($path, trim($root, '/') . '/')
                            || str_contains($path, '..') || str_contains($path, '\\') || str_starts_with($path, '/')) {
                            throw new RuntimeException('Archive is outside the import directory.');
                        }

                        // Paths are encrypted, so compare hydrated values. Shared sources
                        // must remain available to every other session, regardless of age.
                        foreach (ImportSession::query()->whereKeyNot($session->id)->lazyById() as $other) {
                            if ($other->source_package_path === $path) {
                                throw new RuntimeException('Archive is shared by another session.');
                            }
                        }
                    }

                    $report->eligibleSessionIds[] = $session->id;
                    $report->eligibleBytes += $bytes;
                    if (! $prune) {
                        return false;
                    }

                    // Delete files first: a storage failure must retain the complete
                    // recovery trail. A missing file on a later attempt is harmless.
                    $keeper?->removeFiles($session);

                    if (! $keeper instanceof KeepsImportFiles && $exists && (! $disk->delete($path) || $disk->exists($path))) {
                        throw new RuntimeException('Import archive could not be deleted.');
                    }

                    // Pictures an import brought in before it failed belong to no page, and nothing shows them.
                    $pictures->each(static fn (Media $media): ?bool => $media->delete());

                    $session->rollbackReports()->delete();
                    if ($session->delete() !== true) {
                        throw new RuntimeException('Import session could not be deleted.');
                    }

                    return true;
                });
                if ($pruned) {
                    $report->pruned++;
                }
            } catch (Throwable $exception) {
                report($exception);
                $report->failedSessionIds[] = $candidate->id;
            }
        }

        return $report;
    }

    /** @return Collection<int, Media> */
    private function pictures(ImportSession $session): Collection
    {
        return Media::query()
            ->where('model_type', $session->getMorphClass())
            ->where('model_id', $session->getKey())
            ->get()
            ->toBase();
    }

    /** @param  Collection<int, Media>  $pictures */
    private function areInUse(Collection $pictures): bool
    {
        // Attached to a page, held by one of its fields, or shown in any stored text.
        return $pictures->contains(static fn (Media $picture): bool => MediaUse::isNeededInTrash($picture))
            || RollbackDecision::anyShownInTexts(array_values($pictures->all()));
    }
}
