<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Support\ImportNotes;
use Capell\MigrationAssistant\Support\PageBelongings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Relations that name a person or the thing that ran, never the page a record is about. */
const PAGE_BELONGINGS_PEOPLE = [
    'acceptor', 'actor', 'assigned_by', 'assignee', 'authenticatable', 'author', 'created_by', 'edited_by', 'issued_by', 'mentioned',
    'mentioned_by', 'owner', 'published_actor', 'published_by', 'requested_by', 'requester', 'resolver', 'reviewer', 'source', 'user', 'verified_by',
];

/** Records of a visitor or customer: their subject is that person. */
const PAGE_BELONGINGS_PEOPLE_RECORDS = [
    'contact_activities', 'privacy_consent_records', 'privacy_policy_acceptances', 'privacy_requests', 'privacy_review_candidates', 'privacy_review_deliveries',
];

// Outcome: an import never leaves something of a page behind without saying so. Only the migrations know every table.
/** @return array<string, string> table => migration that ties it to a page */
function tablesTiedToPages(): array
{
    $tables = [];

    foreach ([...(glob(dirname(__DIR__, 5) . '/packages/*/database/migrations/*.php') ?: []), ...(glob(base_path('../../../../vendor/capell-app/*/database/migrations/*.php')) ?: [])] as $file) {
        // Adds indexes to tables that other migrations make.
        if (str_ends_with($file, '_looks_up.php')) {
            continue;
        }

        // Each part starts with the table it creates or changes.
        foreach (array_slice(preg_split('/Schema::(?:create|table)\(/', (string) file_get_contents($file)) ?: [], 1) as $part) {
            preg_match_all('/[mM]orphs\(\'([a-z_]+)\'/', $part, $morphs);

            $tied = preg_match('/\'(?:pageable|(?:[a-z]+_)?page)_(?:id|uuid)\'|\'record_type\'|constrained\(TableName::resolve\(\'pages\'\)/', $part) === 1
                || array_diff($morphs[1], PAGE_BELONGINGS_PEOPLE) !== [];

            if (! $tied) {
                continue;
            }

            $table = preg_match('/^\s*(?:TableName::resolve\()?\'([a-z_]+)\'/', $part, $name) === 1
                ? $name[1]
                : (string) preg_replace('/^[\d_]+(?:create|add)_(?:.+_to_)?(.+)_table$/', '$1', basename($file, '.php'));
            $tables[$table] ??= basename($file);
        }
    }

    return $tables;
}

it('knows for every table that can belong to a page whether a file carries it, names it or has no need to', function (): void {
    $known = [
        ...PageBelongings::CARRIED,
        ...array_column(PageBelongings::LEFT_BEHIND, 'table'),
        ...array_keys(PageBelongings::NOT_CONTENT),
        ...PAGE_BELONGINGS_PEOPLE_RECORDS,
        // Makes page_role_restrictions on an install that lives inside another application.
        '2026_12_16_000010_add_embedded_install_tables_and_user_columns',
        // Adds indexes to tables that are there already.
        '2026_12_30_000010_index_the_columns_core_looks_up',
    ];
    $unknown = array_diff_key(tablesTiedToPages(), array_flip($known));

    expect($unknown)->toBe([], 'A new table belongs to pages. Carry it in the export, or add it to PageBelongings so the import says it is missing.');
});

it('knows every column of the tables a file carries', function (string $table, array $columns): void {
    $present = array_values(array_diff(Schema::getColumnListing(TableName::resolve($table)), $columns));

    expect($present)->toBe([], 'A new column. Carry it in OwnedWordsSerializer and ImportedPageReader, or say why it stays behind.');
})->with([
    'pages' => ['pages', [
        // Carried.
        'blueprint_id', 'content_structure_override', 'layout_id', 'meta', 'name', 'order', 'parent_id', 'site_id', 'visible_from', 'visible_until',
        // Set by the site the page arrives at.
        'id', 'uuid', '_lft', '_rgt', 'depth', 'admin', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'deleted_by', 'workspace_id',
    ]],
    'translations' => ['translations', [
        'content', 'language_id', 'meta', 'title',
        'id', 'uuid', 'translatable_id', 'translatable_type', 'source_fingerprint', 'source_fingerprints', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'deleted_by', 'workspace_id',
    ]],
    'page_urls' => ['page_urls', [
        'is_manual', 'language_id', 'notes', 'status', 'status_code', 'target_url', 'type', 'url',
        'id', 'uuid', 'site_id', 'pageable_id', 'pageable_type', 'hit_count', 'last_hit_at', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'deleted_by', 'workspace_id',
    ]],
    'media' => ['media', [
        'collection_name', 'custom_properties', 'file_name', 'mime_type', 'order_column', 'size',
        'id', 'uuid', 'model_id', 'model_type', 'name', 'disk', 'conversions_disk', 'manipulations', 'generated_conversions', 'responsive_images', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'workspace_id',
    ]],
]);

it('counts what stays behind for each page, and nothing of other pages or other records', function (): void {
    $page = Page::factory()->create();
    $other = Page::factory()->create();
    $attach = static fn (string $type, int $id): bool => DB::table(TableName::resolve('asset_attachments'))->insert([
        'related_type' => $type, 'related_id' => $id, 'asset_type' => 'thing', 'asset_id' => (string) Str::uuid(), 'order' => 0,
    ]);
    $attach($page->getMorphClass(), $page->id);
    $attach($page->getMorphClass(), $page->id);
    $attach('something-else', $other->id);

    expect(new PageBelongings()->leftBehind([$page->id, $other->id]))->toEqual([$page->id => ['attachments' => 2]]);
});

it('counts the saved changes of a page that are not live yet', function (): void {
    $page = Page::factory()->create();
    PageDraft::query()->create(['site_id' => $page->site_id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->id, 'revision' => (string) Str::uuid(), 'parts' => [], 'saved_at' => now()]);
    $notes = new ImportNotes;
    $notes->add('waiting_changes', 'About us');

    expect(new PageBelongings()->leftBehind([$page->id]))->toEqual([$page->id => ['waiting_changes' => 1]])
        ->and(implode(' ', $notes->messages()))->toContain('About us');
});

it('counts the sections in the layout of a page and the pictures they hold', function (): void {
    if (! Schema::hasTable(TableName::resolve('widget_assets'))) {
        Schema::create(TableName::resolve('widget_assets'), function (Blueprint $table): void {
            $table->string('pageable_type');
            $table->unsignedBigInteger('pageable_id');
            $table->string('asset_type');
            $table->string('asset_id');
            $table->unsignedInteger('occurrence')->nullable()->default(1);
        });
    }

    $page = Page::factory()->create();
    // Any record that holds pictures will do: only its type and number count.
    $section = Site::factory()->create();
    $shownPage = Page::factory()->create();
    Media::factory()->count(2)->model($section)->create();
    Media::factory()->model($shownPage)->create();
    $rows = [
        [$section->getMorphClass(), $section->id, 1],
        [$section->getMorphClass(), $section->id + 1000, 1],
        // A page in a list keeps its own picture, and items of a removed widget are on no page.
        [$shownPage->getMorphClass(), $shownPage->id, 1],
        [$section->getMorphClass(), $section->id, 1_000_007],
    ];
    Schema::withoutForeignKeyConstraints(static fn (): bool => DB::table(TableName::resolve('widget_assets'))->insert(array_map(static fn (array $row): array => [
        'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->id, 'asset_type' => $row[0], 'asset_id' => (string) $row[1], 'occurrence' => $row[2],
        ...(Schema::hasColumn(TableName::resolve('widget_assets'), 'widget_id') ? ['widget_id' => 1] : []),
    ], $rows)));

    expect(new PageBelongings()->leftBehind([$page->id]))->toEqual([$page->id => ['sections' => 3, 'section_pictures' => 2]]);
});

it('has a sentence in every language for each kind of content that stays behind', function (string $locale): void {
    app()->setLocale($locale);
    $notes = new ImportNotes;

    foreach (array_keys(PageBelongings::LEFT_BEHIND) as $kind) {
        $notes->add($kind, 'Contact');
    }

    expect($notes->messages())->toHaveCount(count(PageBelongings::LEFT_BEHIND));

    foreach ($notes->messages() as $message) {
        expect($message)->toContain('Contact')->not->toBe('Contact')->not->toContain('migration-assistant::');
    }
})->with(['en', 'de']);
