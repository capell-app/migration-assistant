<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Page;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\MigrationAssistant\Actions\RetryImportSessionAction;
use Capell\MigrationAssistant\Data\RollbackExecutionResultData;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Carbon\CarbonImmutable;

/** What an undo has done to an import, read from its newest report. Null when nobody has undone it. */
final class ImportUndoState
{
    /** Reasons that no later try can change: it is gone already, or somebody changed it for good. */
    private const array FOR_GOOD = ['missing', 'edited_after_import', 'mapping_changed', 'provenance_mismatch', 'cross_site', 'invalid_target', 'grant_kept'];

    /** @param  list<string>  $reasons */
    private function __construct(
        public readonly CarbonImmutable $at,
        public readonly bool $partly,
        private readonly array $reasons,
        private readonly ImportRollbackReport $report,
        private readonly ImportSession $session,
    ) {}

    public static function of(ImportSession $session): ?self
    {
        $report = $session->loadMissing('rollbackReports')->rollbackReports->sortByDesc('id')->first();
        $execution = $report instanceof ImportRollbackReport ? ($report->summary['rollback_execution'] ?? null) : null;
        if (! $report instanceof ImportRollbackReport || ! is_array($execution) || ! is_string($execution['executed_at'] ?? null)) {
            return null;
        }

        $reasons = array_map(
            static fn (mixed $skip): string => is_array($skip) && is_string($skip['reason'] ?? null) ? explode(':', $skip['reason'])[0] : '',
            is_array($execution['skipped'] ?? null) ? $execution['skipped'] : [],
        );
        $kept = array_diff($reasons, ['missing']) !== [];

        return new self(
            CarbonImmutable::parse($execution['executed_at']),
            $kept || ($execution['stays'] ?? []) !== [] || ImportChangedPages::ids($session) !== [],
            array_values($reasons),
            $report,
            $session,
        );
    }

    /** Whether something that was kept could still go, for example once what held it is gone. */
    public function canTryAgain(): bool
    {
        return array_diff($this->reasons, self::FOR_GOOD) !== [] && ! RetryImportSessionAction::rollbackReportIsResolved($this->report);
    }

    /** "Undone on 31 December, 16:55: 4 pages are in the bin, 1 page was kept." Counted as things stand now. */
    public function sentence(): string
    {
        $ids = $this->madePageIds();
        $binned = $this->binned();
        $kept = $ids === [] ? 0 : Page::query()->withoutGlobalScopes()->whereKey($ids)->whereNull('deleted_at')->count();
        $changed = ImportChangedPages::count($this->session);
        $parts = [];
        foreach (['state_binned' => $binned, 'state_kept' => $kept, 'state_changed' => $changed] as $key => $count) {
            if ($count > 0) {
                $parts[] = trans_choice('migration-assistant::rollback.' . $key, $count);
            }
        }

        $heading = (string) __('migration-assistant::rollback.' . ($this->partly ? 'state_partly_on' : 'state_undone_on'), ['date' => DisplayDate::dateTime($this->at)]);

        return $parts === [] ? $heading . '.' : $heading . ': ' . implode(', ', $parts) . '.';
    }

    /**
     * The pages the undo left alone that are still here, each with why, so they can be found after the message has gone.
     *
     * @return list<array{heading: string, lines: list<string>}>
     */
    public function keptGroups(): array
    {
        $execution = $this->report->summary['rollback_execution'] ?? [];
        /** @var list<array{type: string, id: int|string, reason: string}> $skipped */
        $skipped = is_array($execution) && is_array($execution['skipped'] ?? null) ? $execution['skipped'] : [];
        $result = new RollbackExecutionResultData(matched: 0, deleted: 0, skipped: $skipped, dryRun: false);
        $kept = RollbackWording::keptPages($result);
        $pictures = RollbackWording::keptPictures($result);
        $groups = $pictures === null ? [] : [['heading' => $pictures, 'lines' => []]];
        if ($kept === []) {
            return $groups;
        }

        $names = Page::query()->withoutGlobalScopes()->whereKey(array_column($kept, 'id'))->whereNull('deleted_at')->pluck('name', 'id');
        $lines = [];
        foreach ($kept as ['id' => $id, 'because' => $because]) {
            $name = $names->get($id);
            if (is_string($name)) {
                $lines[] = (string) __('migration-assistant::rollback.undo_kept_page', ['name' => $name, 'reason' => $because]);
            }
        }

        if ($lines === []) {
            return $groups;
        }

        $shown = array_slice($lines, 0, 10);
        if (count($lines) > count($shown)) {
            $shown[] = trans_choice('migration-assistant::rollback.undo_more', count($lines) - count($shown));
        }

        return [['heading' => trans_choice('migration-assistant::rollback.undo_stays', count($lines)), 'lines' => $shown], ...$groups];
    }

    /** How many of the pages the import made are in the bin now. */
    public function binned(): int
    {
        $ids = $this->madePageIds();

        return $ids === [] ? 0 : Page::query()->withoutGlobalScopes()->whereKey($ids)->whereNotNull('deleted_at')->count();
    }

    /** @return list<mixed> */
    private function madePageIds(): array
    {
        $entries = is_array($this->report->provenance['entries'] ?? null) ? $this->report->provenance['entries'] : [];
        $ids = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && ($entry['type'] ?? null) === 'page' && ($entry['operation'] ?? 'created') === 'created') {
                $ids[] = $entry['id'];
            }
        }

        return $ids;
    }
}
