<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every table that ties a record to a page, and what an export does with it: the file carries
 * it, the file names it as left behind, or it is not something a person put on the page.
 *
 * A table that is in none of the three lists fails PageBelongingsTest, so a new kind of page
 * content cannot be dropped on the way without anyone being told. Tables of packages that are
 * not installed are skipped.
 */
final class PageBelongings
{
    /** @var list<string> */
    public const array CARRIED = ['media', 'page_term', 'page_urls', 'translations'];

    /**
     * What the file only counts, so the import can say it is missing.
     *
     * @var array<string, array{table: string, id: string, type: string|null}>
     */
    public const array LEFT_BEHIND = [
        'ai_search' => ['table' => 'ai_discovery_page_profiles', 'id' => 'page_id', 'type' => null],
        'attachments' => ['table' => 'asset_attachments', 'id' => 'related_id', 'type' => 'related_type'],
        'campaigns' => ['table' => 'campaign_landing_pages', 'id' => 'page_id', 'type' => null],
        'comments' => ['table' => 'comments', 'id' => 'commentable_id', 'type' => 'commentable_type'],
        'documents' => ['table' => 'document_lifecycle_documents', 'id' => 'documentable_id', 'type' => 'documentable_type'],
        'menus' => ['table' => 'navigation_page_references', 'id' => 'pageable_id', 'type' => 'pageable_type'],
        'notes' => ['table' => 'notes', 'id' => 'subject_id', 'type' => 'subject_type'],
        'polls' => ['table' => 'capell_polls', 'id' => 'pageable_id', 'type' => 'pageable_type'],
        'products' => ['table' => 'shop_product_pages', 'id' => 'page_id', 'type' => null],
        'properties' => ['table' => 'page_property_values', 'id' => 'page_id', 'type' => null],
        'waiting_changes' => ['table' => 'page_drafts', 'id' => 'record_id', 'type' => 'record_type'],
        'sections' => ['table' => 'widget_assets', 'id' => 'pageable_id', 'type' => 'pageable_type'],
    ];

    /**
     * Records about a page that hold nothing a person wrote or chose for its visitors.
     *
     * @var array<string, string>
     */
    public const array NOT_CONTENT = [
        'aeo_pre_publication_captures' => 'measurement',
        'aeo_publish_observation_requests' => 'measurement',
        'ai_discovery_snapshots' => 'measurement',
        'ai_generation_histories' => 'history',
        'broken_links' => 'measurement',
        'cached_model_urls' => 'cache',
        'campaign_conversions' => 'measurement',
        'capell_ai_creator_draft_operations' => 'history',
        'capell_ai_provenance' => 'history',
        'capell_public_render_contract_events' => 'measurement',
        'content_graph_edges' => 'worked out again when the page is saved',
        'editor_scratch_drafts' => 'what one person typed and has not saved',
        'extension_cookbook_entries' => 'an example record that points at a page',
        'frontend_authoring_field_revisions' => 'versions stay with the page they belong to',
        'html_cache_model_withdrawals' => 'cache',
        'legal_acceptances' => 'who accepted what, on the other site',
        'page_revisions' => 'versions stay with the page they belong to',
        'page_role_restrictions' => 'limits a page type, not a page',
        'page_seo_snapshots' => 'measurement',
        'page_speed_audit_results' => 'measurement',
        'page_workflow_states' => 'a review on the other site',
        'privacy_retention_rules' => 'a rule for a kind of record',
        'public_widget_snapshots' => 'cache',
        'publishing_approval_requests' => 'a review on the other site',
        'publishing_revisions' => 'versions stay with the page they belong to',
        'term_property_values' => 'a tag that points at a page',
        'workspace_approvals' => 'a review on the other site',
    ];

    /** Layout Builder keeps the items of a removed widget at a position no widget has. No page shows them. */
    private const int KEPT_ASIDE_FROM = 1_000_000;

    /**
     * How many records of each kind stay behind, by page. One query a kind, however many pages.
     *
     * @param  list<int|string>  $pageIds
     * @return array<int|string, array<string, int>>
     */
    public function leftBehind(array $pageIds): array
    {
        $counts = [];

        foreach (self::LEFT_BEHIND as $kind => $relation) {
            $table = TableName::resolve($relation['table']);

            if ($pageIds === []) {
                continue;
            }

            if (! Schema::hasColumn($table, $relation['id'])) {
                continue;
            }

            $live = Schema::hasColumn($table, 'deleted_at');

            foreach (array_chunk($pageIds, 1000) as $ids) {
                $query = DB::table($table)
                    // Some of these tables keep the page's number as text.
                    ->whereIn($relation['id'], array_map(strval(...), $ids))
                    ->groupBy($relation['id'])
                    ->select($relation['id'] . ' as page_key')
                    ->selectRaw('count(*) as records');

                if ($relation['type'] !== null) {
                    $query->where($relation['type'], (new Page)->getMorphClass());
                }

                if ($live) {
                    $query->whereNull('deleted_at');
                }

                if ($kind === 'sections') {
                    $this->onlyShown($query, $table);
                }

                foreach ($query->get() as $row) {
                    $counts[(string) $row->page_key][$kind] = (int) $row->records;
                }

                if ($kind === 'sections') {
                    foreach ($this->sectionPictures($table, $ids) as $page => $pictures) {
                        $counts[$page]['section_pictures'] = $pictures;
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * How many pictures the sections of each page hold. A page that is shown in a layout keeps its own
     * pictures, so those are not counted.
     *
     * @param  list<int|string>  $pageIds
     * @return array<int|string, int>
     */
    private function sectionPictures(string $table, array $pageIds): array
    {
        $query = DB::table($table)
            ->where('pageable_type', (new Page)->getMorphClass())
            ->whereIn('pageable_id', $pageIds)
            ->where('asset_type', '!=', (new Page)->getMorphClass());
        $this->onlyShown($query, $table);
        $sections = $query->get(['pageable_id', 'asset_type', 'asset_id']);
        $pictures = [];

        foreach ($sections->groupBy('asset_type') as $type => $rows) {
            $held = [];
            $owners = Media::query()
                ->where('model_type', $type)
                ->whereIn('model_id', $rows->pluck('asset_id')->filter(static fn (mixed $id): bool => is_numeric($id))->map(static fn (mixed $id): int => (int) $id)->unique()->all())
                ->toBase()
                ->pluck('model_id');

            foreach ($owners as $owner) {
                if (is_scalar($owner)) {
                    $held[(string) $owner] = ($held[(string) $owner] ?? 0) + 1;
                }
            }

            foreach ($rows as $row) {
                $page = (string) $row->pageable_id;
                $pictures[$page] = ($pictures[$page] ?? 0) + ($held[(string) $row->asset_id] ?? 0);
            }
        }

        return array_filter($pictures);
    }

    private function onlyShown(Builder $query, string $table): void
    {
        if (Schema::hasColumn($table, 'occurrence')) {
            $query->where(static fn (Builder $shown): Builder => $shown->whereNull('occurrence')->orWhere('occurrence', '<', self::KEPT_ASIDE_FROM));
        }
    }
}
