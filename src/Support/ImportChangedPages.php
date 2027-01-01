<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Throwable;

/**
 * The pages that were there before an import and that it wrote over. An undo does not bring their old text back, so
 * every place that speaks of undoing names them and leads to their History.
 */
final class ImportChangedPages
{
    private const int NAMED = 10;

    /** @return list<int|string> */
    public static function ids(ImportSession $session): array
    {
        $summaries = [$session->result_summary];
        foreach ($session->loadMissing('rollbackReports')->rollbackReports as $report) {
            $summaries[] = $report->summary;
        }

        $ids = ['updated_page_ids' => [], 'created_page_ids' => []];
        foreach ($summaries as $summary) {
            foreach (array_keys($ids) as $key) {
                foreach (is_array($summary) && is_array($summary[$key] ?? null) ? $summary[$key] : [] as $id) {
                    if (is_int($id) || is_string($id)) {
                        $ids[$key][] = $id;
                    }
                }
            }
        }

        // A retry can write again to a page that the first try made; that one goes to the bin with the others.
        return array_values(array_diff(array_unique($ids['updated_page_ids']), $ids['created_page_ids']));
    }

    /**
     * Whether the import made nothing at all, so there is nothing an undo could put in the bin. An import that only
     * changed pages has no rollback report; its result still has to say that it made no page or site.
     */
    public static function isAllOfIt(ImportSession $session): bool
    {
        $report = $session->loadMissing('rollbackReports')->rollbackReports->sortByDesc('id')->first();
        $result = $session->result_summary ?? [];

        return self::ids($session) !== []
            && ($result['created_page_ids'] ?? []) === []
            && ($result['created_site_ids'] ?? []) === []
            && (! $report instanceof ImportRollbackReport || $report->created_models === []);
    }

    public static function count(ImportSession $session): int
    {
        $ids = self::ids($session);

        return $ids === [] ? 0 : Page::query()->withoutGlobalScopes()->whereKey($ids)->whereNull('deleted_at')->count();
    }

    /** @return array{heading: string, lines: list<array{text: string, url: ?string}>}|null */
    public static function group(ImportSession $session): ?array
    {
        $count = self::count($session);
        if ($count === 0) {
            return null;
        }

        $pages = Page::query()->withoutGlobalScopes()->whereKey(self::ids($session))->whereNull('deleted_at')->orderBy('id')->limit(self::NAMED)->get(['id', 'name']);
        $lines = [];
        foreach ($pages as $page) {
            $lines[] = [
                'text' => (string) __('migration-assistant::rollback.changed_page', ['name' => (string) $page->name]),
                'url' => self::historyUrl($page),
            ];
        }

        if ($count > count($lines)) {
            $lines[] = ['text' => trans_choice('migration-assistant::rollback.undo_more', $count - count($lines)), 'url' => null];
        }

        return ['heading' => trans_choice('migration-assistant::rollback.changed', $count), 'lines' => $lines];
    }

    private static function historyUrl(Page $page): ?string
    {
        try {
            return PageResource::getUrl('edit', ['record' => $page->getKey(), 'action' => EditPage::VERSION_HISTORY_ACTION]);
        } catch (Throwable) {
            // A command can run without an admin panel. The name still says which page to open.
            return null;
        }
    }
}
