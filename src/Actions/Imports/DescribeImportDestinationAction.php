<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions\Imports;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Contracts\MigrationAssistantContextResolver;
use Capell\MigrationAssistant\Contracts\PageImportDestination;
use Capell\MigrationAssistant\Data\ImportDestinationData;
use Capell\MigrationAssistant\Models\ImportSession;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Says where the pages of a finished import are now and what to do next. "Completed" alone left people
 * looking for pages that waited in a draft.
 *
 * @method static ImportDestinationData|null run(ImportSession $session)
 */
final class DescribeImportDestinationAction
{
    use AsFake;
    use AsObject;

    /** Whether an import that starts now waits apart from the site until somebody publishes it. */
    public static function keepsImportsApart(): bool
    {
        return app()->bound(PageImportDestination::class) && resolve(PageImportDestination::class)->keepsImportsApart();
    }

    public function handle(ImportSession $session): ?ImportDestinationData
    {
        $ids = $this->pageIds($session);

        if ($ids === []) {
            return null;
        }

        $apart = app()->bound(PageImportDestination::class)
            ? resolve(PageImportDestination::class)->describe($session, $this->stillHere($ids))
            : null;

        // Whoever looks may have a draft open, but these pages are on the site itself.
        return $apart ?? resolve(MigrationAssistantContextResolver::class)->wrap(fn (): ImportDestinationData => $this->inPages($ids));
    }

    /** @param  list<int|string>  $ids */
    private function inPages(array $ids): ImportDestinationData
    {
        $live = 0;
        $waiting = 0;

        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (Page::query()->whereKey($chunk)->get(['id', 'visible_from', 'visible_until', 'deleted_at']) as $page) {
                $page->publishVisibilityState() === PublishVisibilityStateEnum::published ? $live++ : $waiting++;
            }
        }

        if ($live + $waiting === 0) {
            return new ImportDestinationData((string) __('migration-assistant::imports.destination.gone'));
        }

        $url = $this->pagesUrl();

        return new ImportDestinationData(
            message: $waiting === 0
                ? (string) __('migration-assistant::imports.destination.live', ['live' => $live])
                : (string) __('migration-assistant::imports.destination.waiting', ['live' => $live, 'waiting' => $waiting]),
            url: $url,
            urlLabel: $url === null ? null : (string) __('migration-assistant::imports.destination.open_pages'),
        );
    }

    /**
     * How many of these pages were not deleted since, on the site or in a draft.
     *
     * @param  list<int|string>  $ids
     */
    private function stillHere(array $ids): int
    {
        return array_sum(array_map(
            static fn (array $chunk): int => Page::query()->withoutGlobalScopes()->whereKey($chunk)->whereNull('deleted_at')->count(),
            array_chunk($ids, 1000),
        ));
    }

    /** @return list<int|string> */
    private function pageIds(ImportSession $session): array
    {
        $summary = is_array($session->result_summary) ? $session->result_summary : [];
        $ids = [];

        foreach (['created_page_ids', 'updated_page_ids'] as $key) {
            foreach (is_array($summary[$key] ?? null) ? $summary[$key] : [] as $id) {
                if (is_int($id) || is_string($id)) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function pagesUrl(): ?string
    {
        try {
            return PageResource::canAccess() ? PageResource::getUrl('index') : null;
        } catch (Throwable) {
            // A command can run without an admin panel. The words alone still say where to look.
            return null;
        }
    }
}
