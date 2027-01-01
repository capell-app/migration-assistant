<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\StoredText;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Throwable;

/**
 * Decides what an undo does with each record of an import, before it changes anything.
 *
 * It decides for a whole at once: a page with its words, addresses and pictures, or a site with its addresses. When
 * somebody changed or added any part since the import, or something that remains points at it, the whole stays, with the
 * pages above it and its site. Everything else goes to the bin and can come back whole, so a pointer that nobody finds
 * costs nothing. A record without a bin, such as a category or a redirect, always stays.
 */
final class RollbackDecision
{
    /** Pairs of columns that name something a record shows, comes from or was done by, not what it belongs to. */
    private const array NOT_OWNERS = ['asset', 'causer', 'source', 'subject', 'target'];

    private const array IMPORT_TABLES = ['import_rollback_audits', 'import_rollback_reports', 'import_sessions', 'import_source_keys'];

    /** Tables the server fills by itself, besides those PageBelongings names. A row in them is not the work of a person. */
    private const array SERVER_TABLES = [
        'activity_buckets', 'activity_source_days', 'activity_subject_days', 'activity_visitors', 'capell_admin_report_findings',
        'capell_extension_health_alerts', 'content_locks', 'curator_structured_usages', 'deletion_batch_records', 'deletion_batches',
        'html_cache_generation_runs', 'html_cache_request_observations', 'insights_daily_rollups', 'insights_daily_visitors', 'insights_events',
        'insights_visits', 'layout_content_snapshots', 'metric_daily_rollups', 'metric_events', 'public_read_owed_withdrawals',
        'public_read_projection_watermarks', 'redirect_health_snapshots', 'redirect_hit_days', 'referer_daily_counts', 'referer_source_totals',
        'search_console_query_metrics', 'search_console_url_metrics', 'search_logs', 'seo_audit_runs', 'stale_cached_urls',
        'url_manager_not_found_opportunities', 'url_manager_redirect_hits',
    ];

    /** An address ends at a space, a quote or a tag. */
    private const string ADDRESS = '~[^\x00-\x20"\'<>()\\\\]*/[^\x00-\x20"\'<>\\\\?#/]+~';

    private readonly RollbackTables $tables;

    /** @var array<int, array{model: Model, created: bool, changed: bool}> by the place of the record in the report */
    private array $records = [];

    /** @var array<string, int> the place of a record in the report, by its table and key */
    private array $at = [];

    /** @var array<string, true> records of the report that this run does not decide about, because an earlier one did */
    private array $settled = [];

    /** @var array<int, string> what each record is a part of: a table and key, its own when it stands alone */
    private array $wholes = [];

    /** @var array<string, string> other rows that are part of a whole, such as words an older report does not name */
    private array $parts = [];

    /** @var array<string, string> why a whole stays */
    private array $stays = [];

    /** @var array<int, list<array{row: string, binned: bool, reason: string}>> records that stand on a page or site */
    private array $standing = [];

    /** @var array<int, list<array{table: string, row: string|null, later: bool}>> rows that point at a record, and whether somebody made them since the import */
    private array $pointing = [];

    /** @var array<int, list<string|null>> rows that show a picture, null for one that has no key */
    private array $showing = [];

    private readonly ?string $importedUntil;

    public function __construct(Connection $connection, private readonly ?DatabaseImportWritePlan $plan, private readonly bool $namesEveryRecord, ?CarbonInterface $importedUntil)
    {
        $this->tables = new RollbackTables($connection, $plan);
        $timezone = config('app.timezone');
        $this->importedUntil = $importedUntil?->avoidMutation()->setTimezone(is_string($timezone) ? $timezone : 'UTC')->format('Y-m-d H:i:s');
    }

    /** Whether an undo can put a record in the bin. People, their rights and settings are single records without one. */
    public static function hasBin(Model $model): bool
    {
        $single = [SettingsProperty::class, Authenticatable::class, config('permission.models.role'), config('permission.models.permission')];

        return in_array(SoftDeletes::class, class_uses_recursive($model), true)
            && ! array_any($single, static fn (mixed $class): bool => is_string($class) && $model instanceof $class);
    }

    /** @param  list<Media>  $pictures */
    public static function anyShownInTexts(array $pictures): bool
    {
        if ($pictures === []) {
            return false;
        }

        $own = array_map(static fn (Media $picture): ?string => self::rowName($picture->getTable(), $picture->getKey()), $pictures);

        foreach (self::shownInTexts($pictures) as [, $row]) {
            // The record of a picture names the picture itself.
            if ($row === null || ! in_array($row, $own, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param  bool  $changed  whether the record is no longer the one the import left */
    public function add(int $index, Model $model, bool $created, bool $changed): void
    {
        $this->records[$index] = ['model' => $model, 'created' => $created, 'changed' => $changed];
        $this->at[self::nameOf($model)] = $index;
    }

    /** @param  class-string<Model>  $class */
    public function settled(string $class, int|string $key): void
    {
        $this->settled[(new $class)->getTable() . "\0" . $key] = true;
    }

    public function decide(): void
    {
        foreach ($this->records as $index => $record) {
            $this->wholes[$index] = $this->wholeOf($record['model']);
        }

        foreach ($this->records as $index => $record) {
            if ($record['changed']) {
                $this->stays[$this->wholes[$index]] ??= 'part_kept';
            }
        }

        $this->findAdditions();
        $this->findStanding();
        $this->findPointers();
        $this->findPictures();

        do {
            $decided = count($this->stays);
            foreach (array_keys($this->records) as $index) {
                $this->weigh($index);
            }
        } while (count($this->stays) > $decided);
    }

    /** Why a record stays, or null when it goes. */
    public function staysBecause(int $index): ?string
    {
        $whole = $this->wholes[$index];
        $reason = $this->stays[$whole] ?? null;

        return $reason !== null && $whole !== self::nameOf($this->records[$index]['model']) && $reason !== 'picture_in_use' ? 'owner_kept' : $reason;
    }

    /**
     * Whether a created record goes to the bin. Words the import added to a page that stays have no place there: the page has
     * room for one text in a language, so the same import could not write them again.
     */
    public function goesToBin(int $index): bool
    {
        ['model' => $model, 'created' => $created] = $this->records[$index];

        return $created && self::hasBin($model) && ! ($model instanceof Translation && $this->limitOf($index) === self::nameOf($model));
    }

    /**
     * Whether a record needs no step of its own, because the page or site it is part of goes to the bin. That record takes
     * along what Core brings back with it, and the rest stays with it, as when a person puts it in the bin.
     */
    public function goesWithItsWhole(int $index): bool
    {
        $model = $this->records[$index]['model'];
        $whole = $this->limitOf($index);
        if (! $this->goesToBin($index) || $whole === self::nameOf($model)) {
            return false;
        }

        // Nothing takes the address of an article along, and one left behind would stop the same import.
        if ($model instanceof PageUrl && ! $this->records[$this->at[$whole]]['model'] instanceof Page) {
            return false;
        }

        // An import into the same database is undone without the events that take the words and addresses of a page along.
        return ! $this->plan instanceof DatabaseImportWritePlan
            || ! $this->records[$this->at[$whole]]['model'] instanceof Page
            || ! ($model instanceof Translation || $model instanceof PageUrl)
            || $this->ownerOf($model) !== $whole;
    }

    /**
     * @param  non-empty-array<int, Media>  $pictures
     * @return iterable<array{int, string|null}> a picture, and a row whose text shows it
     */
    private static function shownInTexts(array $pictures): iterable
    {
        $folders = [];
        $identities = [];
        foreach ($pictures as $index => $picture) {
            $identities[(string) $picture->uuid] = $index;
            $paths = PathGeneratorFactory::create($picture);
            foreach ([$paths->getPath($picture), $paths->getPathForConversions($picture), $paths->getPathForResponsiveImages($picture)] as $folder) {
                $folders[trim($folder, '/')][$index] = pathinfo($picture->file_name, PATHINFO_FILENAME);
            }
        }

        $table = null;
        $skipped = array_map(TableName::resolve(...), self::IMPORT_TABLES);
        foreach (StoredText::rows($table) as [$key, $text]) {
            if (in_array($table, $skipped, true)) {
                continue;
            }

            foreach (self::picturesIn($text, $folders, $identities) as $index) {
                yield [$index, self::rowName((string) $table, $key)];
            }
        }
    }

    /**
     * @param  array<string, array<int, string>>  $folders  file names without their extension, by folder and picture
     * @param  array<string, int>  $identities
     * @return list<int>
     */
    private static function picturesIn(string $text, array $folders, array $identities): array
    {
        $found = [];
        // JSON writes / as \/, and HTML writes & as &amp;.
        $text = html_entity_decode((string) preg_replace('~\\\\+/~', '/', $text), ENT_QUOTES | ENT_HTML5);
        preg_match_all('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', $text, $named);
        foreach ($named[0] as $identity) {
            if (isset($identities[strtolower($identity)])) {
                $found[$identities[strtolower($identity)]] = true;
            }
        }

        // An address inside another address is encoded, sometimes twice.
        foreach (array_unique([$text, rawurldecode($text), rawurldecode(rawurldecode($text))]) as $form) {
            preg_match_all(self::ADDRESS, $form, $addresses);
            foreach (array_unique($addresses[0]) as $address) {
                $segments = explode('/', $address);
                $file = pathinfo((string) array_pop($segments), PATHINFO_FILENAME);
                $folder = '';
                foreach (['', ...array_reverse($segments)] as $segment) {
                    $folder = trim($segment . '/' . $folder, '/');
                    foreach ($folders[$folder] ?? [] as $index => $name) {
                        // A smaller copy adds to the name of the file, and a space in a name ends the address early.
                        if ($file === '' || str_starts_with($file, $name) || str_starts_with($name, $file)) {
                            $found[$index] = true;
                        }
                    }
                }
            }
        }

        return array_keys($found);
    }

    private static function nameOf(Model $model): string
    {
        return $model->getTable() . "\0" . self::keyOf($model);
    }

    private static function keyOf(Model $model): int|string
    {
        $key = $model->getKey();

        return is_int($key) || is_string($key) ? $key : '';
    }

    private static function rowName(string $table, mixed $key): ?string
    {
        return is_int($key) || is_string($key) ? $table . "\0" . $key : null;
    }

    private function weigh(int $index): void
    {
        $model = $this->records[$index]['model'];
        if (! $this->goesToBin($index) || isset($this->stays[$this->wholes[$index]])) {
            return;
        }

        foreach ($this->standing[$index] ?? [] as ['row' => $row, 'binned' => $binned, 'reason' => $reason]) {
            if (! $binned && ! $this->isGoing($row)) {
                $this->stays[$this->wholes[$index]] = $reason;

                return;
            }
        }

        foreach ($this->showing[$index] ?? [] as $row) {
            // A picture that stands alone would not come back with the page in the bin that shows it, so then it stays.
            $standsAlone = $this->limitOf($index) === self::nameOf($model);
            if ($row !== null && ($this->isPartOfSameWhole($index, $row) || ($standsAlone ? $this->isPutBack($row) : $this->isInBin($row) || $this->isGoing($row, orRestored: true)))) {
                continue;
            }

            $this->stays[$this->wholes[$index]] = 'picture_in_use';

            return;
        }

        foreach ($this->pointing[$index] ?? [] as ['table' => $table, 'row' => $row, 'later' => $later]) {
            // What the import wrote itself does not keep what comes back whole from the bin.
            if ($later && ($row === null || (! $this->isPartOfSameWhole($index, $row) && ! $this->isGoing($row)))) {
                $this->stays[$this->wholes[$index]] = 'has_references:' . $table;

                return;
            }
        }
    }

    /** Which whole a limit counts for: a page the import created with all its parts, any other record on its own. */
    private function limitOf(int $index): string
    {
        $whole = $this->wholes[$index];
        $at = $this->at[$whole] ?? null;

        return $at !== null && $this->records[$at]['created'] ? $whole : self::nameOf($this->records[$index]['model']);
    }

    /** Whether a row goes to the bin with this undo, or is put back as it was. */
    private function isGoing(string $row, bool $orRestored = false): bool
    {
        $index = $this->at[$row] ?? null;
        if ($index === null) {
            $whole = $this->parts[$row] ?? null;

            return $whole !== null && isset($this->at[$whole]) && $this->isGoing($whole);
        }

        return ! isset($this->stays[$this->wholes[$index]]) && ($this->records[$index]['created'] ? $this->goesToBin($index) : $orRestored);
    }

    /** Whether somebody already put the page or site that a row is part of in the bin. */
    private function isInBin(string $row): bool
    {
        $index = $this->at[$row] ?? null;
        $whole = $this->at[$index === null ? ($this->parts[$row] ?? $row) : $this->wholes[$index]] ?? null;

        return $whole !== null && ($this->records[$whole]['model']->getAttributes()['deleted_at'] ?? null) !== null;
    }

    /** Whether a row the import wrote over gets its old text back, so that it no longer shows what the import gave it. */
    private function isPutBack(string $row): bool
    {
        $index = $this->at[$row] ?? null;

        return $index !== null && ! $this->records[$index]['created'] && $this->isGoing($row, orRestored: true);
    }

    private function isPartOfSameWhole(int $index, string $row): bool
    {
        $whole = $this->limitOf($index);

        return $whole === $row || $whole === ($this->parts[$row] ?? null) || (isset($this->at[$row]) && $this->limitOf($this->at[$row]) === $whole);
    }

    /** @param  array<string, true>  $seen */
    private function wholeOf(Model $model, array $seen = []): string
    {
        $name = self::nameOf($model);
        $owner = $this->ownerOf($model);
        if ($owner === null || isset($seen[$name])) {
            return $name;
        }

        $index = $this->at[$owner] ?? null;
        if ($index !== null) {
            return $this->wholeOf($this->records[$index]['model'], [...$seen, $name => true]);
        }

        // A site that was here before the import is no whole: what the import put on it stands alone.
        return str_starts_with($owner, (new Site)->getTable() . "\0") ? $name : $owner;
    }

    private function ownerOf(Model $model): ?string
    {
        $attributes = $model->getAttributes();
        if ($model instanceof SiteDomain) {
            return self::rowName((new Site)->getTable(), $attributes['site_id'] ?? null);
        }

        foreach ($attributes as $column => $type) {
            $relation = substr((string) $column, 0, -5);
            if (! is_string($type) || ! str_ends_with((string) $column, '_type') || in_array($relation, self::NOT_OWNERS, true)) {
                continue;
            }

            $class = Relation::getMorphedModel($type) ?? $type;
            $owner = is_a($class, Model::class, true) ? self::rowName((new $class)->getTable(), $attributes[$relation . '_id'] ?? null) : null;
            if ($owner !== null) {
                return $owner;
            }
        }

        return null;
    }

    /** Words, pictures, addresses and everything else that belongs to a page and that the import did not leave like this. */
    private function findAdditions(): void
    {
        $wanted = [];
        foreach ($this->records as $index => ['model' => $model, 'created' => $created]) {
            $whole = $this->wholes[$index];
            $at = $this->at[$whole] ?? null;
            // A page that was here before the import and that it wrote over counts as well: putting it back would mix both.
            if ($at !== null && ($created || $at === $index) && ! isset($this->stays[$whole]) && self::hasBin($model)) {
                $wanted[$model::class][(string) self::keyOf($model)] = $whole;
                $this->findDrafts($model, $whole);
            }
        }

        while ($wanted !== []) {
            $next = [];
            foreach ($wanted as $class => $wholes) {
                foreach ($this->partTables(new $class) as $part) {
                    foreach ($this->findPartsIn($part, $wholes) as $childClass => $children) {
                        $next[$childClass] = ($next[$childClass] ?? []) + $children;
                    }
                }
            }

            $wanted = $next;
        }
    }

    /**
     * @param  array{table: string, id: string, type: string|null, types: list<string>, class: class-string<Model>|null}  $part
     * @param  array<int|string, string>  $wholes  the whole each owner is a part of, by the key of the owner
     * @return array<class-string<Model>, array<string, string>>
     */
    private function findPartsIn(array $part, array $wholes): array
    {
        $table = $part['table'];
        if (! $this->tables->exists($table)) {
            return [];
        }

        if (! $this->tables->mayRead($table)) {
            foreach ($wholes as $whole) {
                $this->stays[$whole] ??= 'cannot_tell';
            }

            return [];
        }

        $columns = $this->tables->columns($table);
        if (! in_array($part['id'], $columns, true)) {
            return [];
        }

        $children = [];
        foreach (array_chunk(array_keys($wholes), 500) as $keys) {
            $query = $this->tables->query($table)->whereIn($part['id'], array_map(strval(...), $keys));
            if ($part['type'] !== null) {
                $query->whereIn($part['type'], $part['types']);
            }

            foreach ($query->get(array_values(array_intersect(['id', $part['id'], 'created_at', 'updated_at', 'deleted_at', 'last_hit_at', 'navigation_id'], $columns))) as $row) {
                $row = (array) $row;
                $owner = $row[$part['id']] ?? null;
                $whole = is_int($owner) || is_string($owner) ? ($wholes[$owner] ?? null) : null;
                if ($whole === null) {
                    continue;
                }

                $name = self::rowName($table, $row['id'] ?? null);
                if ($name !== null) {
                    $this->parts[$name] = $whole;
                    if ($part['class'] !== null) {
                        $children[$part['class']][(string) $row['id']] = $whole;
                    }
                }

                if ($name !== null && (isset($this->at[$name]) || isset($this->settled[$name]))) {
                    continue;
                }

                $this->judgePart($row, $part['class'], $whole);
            }
        }

        return $children;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  class-string<Model>|null  $class
     */
    private function judgePart(array $row, ?string $class, string $whole): void
    {
        // A menu of the import that points at a page of the import comes and goes with the menu.
        $menu = self::rowName(TableName::resolve('navigations'), $row['navigation_id'] ?? null);
        if ($menu !== null && isset($this->at[$menu])) {
            $this->standing[$this->at[$whole]][] = ['row' => $menu, 'binned' => false, 'reason' => 'in_use'];

            return;
        }

        // Words that such a report does not name were added, unless the page was here before the import.
        $isUnknown = $class !== null && $this->namesEveryRecord && $this->records[$this->at[$whole]]['created'] && ($row['deleted_at'] ?? null) === null;
        $isNew = $this->isAfterImport($row['created_at'] ?? null);
        $isLate = $this->isAfterImport($row['updated_at'] ?? null) && ($row['last_hit_at'] ?? null) !== $row['updated_at'];
        // The server saves a picture again when its smaller copies are ready, so a later save alone does not say who did it.
        if ($isNew || $isUnknown || ($isLate && $class !== Media::class)) {
            $this->stays[$whole] ??= 'part_added';
        }
    }

    /** A draft of a page or its words is a copy with the same identity in a workspace. */
    private function findDrafts(Model $model, string $whole): void
    {
        $identity = $model->getAttributes()['uuid'] ?? null;
        $table = $model->getTable();
        if (! is_string($identity) || ! array_key_exists('workspace_id', $model->getAttributes()) || ! $this->tables->mayRead($table)) {
            return;
        }

        $drafts = $this->tables->query($table)->where('uuid', $identity)->where($model->getKeyName(), '!=', self::keyOf($model));
        if (self::hasBin($model)) {
            $drafts->whereNull('deleted_at');
        }

        if ($drafts->exists()) {
            $this->stays[$whole] ??= 'part_added';
        }
    }

    /** @return list<array{table: string, id: string, type: string|null, types: list<string>, class: class-string<Model>|null}> */
    private function partTables(Model $owner): array
    {
        $types = RollbackTables::typesOf($owner);
        $parts = [
            ['table' => (new Translation)->getTable(), 'id' => 'translatable_id', 'type' => 'translatable_type', 'types' => $types, 'class' => Translation::class],
            ['table' => (new Media)->getTable(), 'id' => 'model_id', 'type' => 'model_type', 'types' => $types, 'class' => Media::class],
            ['table' => (new PageUrl)->getTable(), 'id' => 'pageable_id', 'type' => 'pageable_type', 'types' => $types, 'class' => null],
        ];
        if ($owner instanceof Page) {
            $parts[] = ['table' => TableName::resolve('page_term'), 'id' => 'page_id', 'type' => null, 'types' => [], 'class' => null];
        }

        foreach (PageBelongings::LEFT_BEHIND as $relation) {
            if ($relation['type'] !== null || $owner instanceof Page) {
                $parts[] = ['table' => TableName::resolve($relation['table']), 'id' => $relation['id'], 'type' => $relation['type'], 'types' => $types, 'class' => null];
            }
        }

        return $parts;
    }

    /** The pages beneath a page, and what stands on a site. */
    private function findStanding(): void
    {
        $pages = $this->going(Page::class);
        $table = (new Page)->getTable();
        foreach ($pages === [] ? [] : $this->rowsPointingAt($pages, $table, 'parent_id') as [$index, $row]) {
            $this->standing[$index][] = ['row' => (string) self::rowName($table, $row['id'] ?? null), 'binned' => ($row['deleted_at'] ?? null) !== null, 'reason' => 'page_beneath_kept'];
        }

        $sites = $this->going(Site::class);
        if ($sites === []) {
            return;
        }

        $article = config('migration-assistant.rollback_targets.article');
        $content = [$table, is_string($article) && is_a($article, Model::class, true) ? (new $article)->getTable() : ''];
        foreach (RollbackProvenance::targetClasses() as $class) {
            $table = (new $class)->getTable();
            // An address of a page counts with its page.
            if ($class === PageUrl::class || ! $this->tables->exists($table) || ! in_array('site_id', $this->tables->columns($table), true)) {
                continue;
            }

            foreach ($this->rowsPointingAt($sites, $table, 'site_id') as [$index, $row]) {
                $name = self::rowName($table, $row['id'] ?? null);
                $binned = ($row['deleted_at'] ?? null) !== null;
                if ($name === null || (! isset($this->at[$name]) && ! in_array($table, $content, true) && ! $this->isAfterImport($row['created_at'] ?? null) && ! $this->isAfterImport($row['updated_at'] ?? null))) {
                    continue;
                }

                $this->standing[$index][] = ['row' => $name, 'binned' => $binned, 'reason' => 'site_in_use'];
            }
        }
    }

    /**
     * @param  array<int|string, int>  $owners  the place of each owner in the report, by its key
     * @return iterable<array{int, array<array-key, mixed>}>
     */
    private function rowsPointingAt(array $owners, string $table, string $column): iterable
    {
        if (! $this->tables->mayRead($table)) {
            foreach ($owners as $index) {
                $this->stays[$this->wholes[$index]] ??= 'cannot_tell';
            }

            return;
        }

        $columns = array_values(array_intersect(['id', $column, 'created_at', 'updated_at', 'deleted_at'], $this->tables->columns($table)));
        foreach (array_chunk(array_keys($owners), 500) as $keys) {
            foreach ($this->tables->query($table)->whereIn($column, $keys)->get($columns) as $row) {
                $row = (array) $row;
                $owner = $row[$column] ?? null;
                if ((is_int($owner) || is_string($owner)) && isset($owners[$owner])) {
                    yield [$owners[$owner], $row];
                }
            }
        }
    }

    /** Every other row that points at a record that would go to the bin: without the record it would break. */
    private function findPointers(): void
    {
        $classes = [];
        foreach ($this->records as $index => ['model' => $model, 'created' => $created]) {
            if ($created && self::hasBin($model) && ! isset($this->stays[$this->wholes[$index]])) {
                $classes[$model::class][(string) self::keyOf($model)] = $index;
            }
        }

        foreach ($classes as $class => $owners) {
            $model = new $class;
            try {
                foreach ($this->tables->all() as $table) {
                    // The pages beneath a page and what an import can put on a site are weighed on their own.
                    if ($model instanceof Site && in_array($table, [TableName::resolve('navigation_page_references'), (new ContentGraphEdge)->getTable(), ...$this->targetTables()], true)) {
                        continue;
                    }

                    foreach ($this->tables->pointersTo($model, $table) as $pointer) {
                        if ($pointer['column'] === 'parent_id' && $table === $model->getTable()) {
                            continue;
                        }

                        $this->followPointer($model, $table, $pointer['column'], $pointer['type'], $owners);
                    }

                    foreach ($this->isWrittenByServer($table, $model) ? [] : $this->tables->namesOf($model, $table) as $column) {
                        $this->followPointer($model, $table, $column, null, $owners);
                    }
                }
            } catch (Throwable $throwable) {
                report($throwable);
                foreach ($owners as $index) {
                    $this->stays[$this->wholes[$index]] ??= 'cannot_tell';
                }
            }
        }
    }

    /** @param  array<int|string, int>  $owners */
    private function followPointer(Model $model, string $table, string $column, ?string $type, array $owners): void
    {
        if (! $this->tables->mayRead($table)) {
            // A pair of columns can name any kind of record, so only a key or a name says that this table is about these.
            foreach ($type === null && ! $this->isWrittenByServer($table, $model) ? $owners : [] as $index) {
                $this->stays[$this->wholes[$index]] ??= 'cannot_tell';
            }

            return;
        }

        // Core reads the keys that content itself holds, such as `page_id` and `page_ids`, and keeps them as edges.
        $edges = $table === (new ContentGraphEdge)->getTable();
        $columns = array_values(array_unique([$column, ...array_intersect($edges ? ['id', 'source_type', 'source_id'] : ['id', 'created_at', 'updated_at'], $this->tables->columns($table))]));
        foreach (array_chunk(array_keys($owners), 500) as $keys) {
            $query = $this->tables->query($table)->whereIn($column, array_map(strval(...), $keys));
            if ($type !== null) {
                $query->whereIn($type, RollbackTables::typesOf($model));
            }

            foreach ($query->get($columns) as $row) {
                $row = (array) $row;
                $owner = $row[$column] ?? null;
                $index = is_int($owner) || is_string($owner) ? ($owners[$owner] ?? null) : null;
                if ($index === null) {
                    continue;
                }

                $name = self::rowName($table, $row['id'] ?? null);
                if ($edges) {
                    $source = is_string($row['source_type'] ?? null) ? (Relation::getMorphedModel($row['source_type']) ?? $row['source_type']) : null;
                    $of = is_string($source) && is_a($source, Model::class, true) ? new $source : null;
                    $name = $of instanceof Model ? self::rowName($of->getTable(), $row['source_id'] ?? null) : null;
                    if ($column !== 'target_id' || ! $of instanceof Model || $name === self::nameOf($this->records[$index]['model']) || $this->isWrittenByServer($of->getTable(), $model)) {
                        continue;
                    }
                }

                if ($model instanceof Media && ($column === 'media_id' || $column === 'asset_id')) {
                    $this->showing[$index][] = $name;
                } elseif ($edges || ! $this->isWrittenByServer($table, $model)) {
                    $this->pointing[$index][] = ['table' => $table, 'row' => $name, 'later' => $edges || $this->isLaterWork($table, $row)];
                }
            }
        }
    }

    /**
     * Whether somebody made or changed a row since the import. A row that does not say when it was made counts as later, and
     * so does every row of a table that no model or package names.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function isLaterWork(string $table, array $row): bool
    {
        $created = $row['created_at'] ?? null;
        $updated = $row['updated_at'] ?? null;

        return ! $this->isKnown($table) || ($created === null && $updated === null) || $this->isAfterImport($created) || $this->isAfterImport($updated);
    }

    private function isKnown(string $table): bool
    {
        return in_array($table, CapellCore::getProtectedTables(), true) || StoredText::modelFor($table) instanceof Model;
    }

    private function isWrittenByServer(string $table, Model $model): bool
    {
        $name = TableName::base($table);
        // A detail of a category that points at a page is no part of the page.
        if ($table === TableName::resolve('term_property_values')) {
            return $model instanceof Page;
        }

        return $table === config('activitylog.table_name', 'activity_log')
            || in_array($name, [...self::SERVER_TABLES, ...self::IMPORT_TABLES, ...array_keys(PageBelongings::NOT_CONTENT)], true);
    }

    /** @return list<string> */
    private function targetTables(): array
    {
        return array_map(static fn (string $class): string => (new $class)->getTable(), RollbackProvenance::targetClasses());
    }

    /** An importer can keep a picture with the site and write its address into the words of a page. */
    private function findPictures(): void
    {
        $pictures = [];
        foreach ($this->records as $index => ['model' => $model, 'created' => $created]) {
            if ($created && $model instanceof Media && ! isset($this->stays[$this->wholes[$index]])) {
                $pictures[$index] = $model;
            }
        }

        if ($pictures === []) {
            return;
        }

        try {
            $this->plan instanceof DatabaseImportWritePlan
                ? DB::usingConnection($this->plan->readerConnection, fn () => $this->readTexts($pictures))
                : $this->readTexts($pictures);
        } catch (Throwable $throwable) {
            report($throwable);
            foreach (array_keys($pictures) as $index) {
                $this->stays[$this->wholes[$index]] ??= 'cannot_tell';
            }
        }
    }

    /** @param  non-empty-array<int, Media>  $pictures */
    private function readTexts(array $pictures): void
    {
        if ($this->textsAreHidden()) {
            foreach (array_keys($pictures) as $index) {
                $this->stays[$this->wholes[$index]] ??= 'cannot_tell';
            }

            return;
        }

        foreach (self::shownInTexts($pictures) as [$index, $row]) {
            $this->showing[$index][] = $row;
        }
    }

    /** Whether the reading account of an import into the same database may not read a table that holds words. */
    private function textsAreHidden(): bool
    {
        if (! $this->plan instanceof DatabaseImportWritePlan) {
            return false;
        }

        $tables = CapellCore::getProtectedTables();
        foreach ([Page::class, Translation::class, ...array_values(CapellCore::getModels()), ...array_values(Relation::morphMap())] as $class) {
            if (is_string($class) && is_a($class, Model::class, true)) {
                $tables[] = (new $class)->getTable();
            }
        }

        return array_any(array_filter($tables, is_string(...)), fn (string $table): bool => $this->tables->exists($table) && ! $this->tables->mayRead($table));
    }

    /**
     * @param  class-string<Model>  $class
     * @return array<int|string, int>
     */
    private function going(string $class): array
    {
        $going = [];
        foreach ($this->records as $index => ['model' => $model, 'created' => $created]) {
            if ($created && $model instanceof $class && ! isset($this->stays[$this->wholes[$index]])) {
                $going[(string) self::keyOf($model)] = $index;
            }
        }

        return $going;
    }

    private function isAfterImport(mixed $time): bool
    {
        return is_string($time) && ($this->importedUntil === null || substr($time, 0, 19) > $this->importedUntil);
    }
}
