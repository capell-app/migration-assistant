<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Throwable;

final class RollbackProvenance
{
    /**
     * Provenance type of a role assignment row. A pivot row has no model of its own, so it is journalled by its
     * identifying triple and rolled back by deleting that row.
     */
    public const string ROLE_PAIR = 'model_has_roles';

    /**
     * @var array<string, class-string<Model>>
     */
    private const array TARGETS = [
        'page' => Page::class,
        'site' => Site::class,
        'site_domain' => SiteDomain::class,
        'media' => Media::class,
    ];

    /** What a page's place in the tree is written in. Core changes these on every page behind a new, moved or deleted one. */
    private const array PLACE_COLUMNS = ['_lft', '_rgt', 'depth'];

    /**
     * @return array{version: int, report_uuid: string, session_uuid: string, session_user_id: int|null, executed_at: string, entries: list<array{type: string, id: int|string, site_id: int|null, created_at: string, updated_at: string}>}
     */
    public static function create(string $reportUuid, ImportSession $session, ImportExecutionReport $report): array
    {
        $entries = [];

        foreach ($report->createdModels() as $createdModel) {
            $modelClass = $createdModel['class'];

            if (! is_subclass_of($modelClass, Model::class)) {
                throw new LogicException('Rollback provenance target must be an Eloquent model.');
            }

            $model = self::findModel($modelClass, $createdModel['id']);

            if (! $model instanceof Model) {
                throw new LogicException('Rollback provenance can only be created for persisted allowlisted import targets.');
            }

            $entries[] = self::entryFor($model);
        }

        return [
            'version' => 1,
            'report_uuid' => $reportUuid,
            'session_uuid' => $session->uuid,
            'session_user_id' => $session->user_id,
            'executed_at' => self::timestamp($session->executed_at ?? now()),
            'entries' => $entries,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $provenance
     */
    public static function sign(array $provenance): string
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new LogicException('Rollback provenance requires an application key.');
        }

        return hash_hmac('sha256', self::canonicalJson($provenance), $key);
    }

    /**
     * @param  array<array-key, mixed>  $provenance
     */
    public static function hasValidSignature(array $provenance, ?string $signature): bool
    {
        if (! is_string($signature) || $signature === '') {
            return false;
        }

        try {
            return hash_equals(self::sign($provenance), $signature);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    public static function findEntryModel(array $entry, bool $lockForUpdate = false, ?string $connection = null, ?string $targetClass = null): ?Model
    {
        $type = $entry['type'] ?? null;
        $id = $entry['id'] ?? null;

        if (! is_string($type) || ! self::hasTargetType($type) || (! is_int($id) && ! is_string($id))) {
            return null;
        }

        $class = $targetClass ?? (self::targets()[$type] ?? null);
        if (! is_string($class) || ! class_exists($class)) {
            return null;
        }

        $query = ($connection === null ? $class::query() : $class::on($connection))->withoutGlobalScopes()->whereKey($id);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public static function isAllowedType(string $type): bool
    {
        return $type === self::ROLE_PAIR || self::hasTargetType($type);
    }

    /**
     * Whether a rollback report can journal rows of this class: a registered rollback target, or a settings property,
     * which in-place reports journal under the registered setting type. An import must refuse any other class before it
     * writes, because its rows could not be signed into the report and no rollback could undo them.
     */
    public static function canJournalPlannedClass(string $class): bool
    {
        if (in_array($class, self::targets(), true)) {
            return true;
        }

        return self::hasTargetType('setting') && is_a($class, SettingsProperty::class, true);
    }

    /**
     * @param  array<array-key, mixed>|null  $mapping  the import source key the assignment created, removed with it on rollback
     * @return array{type: string, id: string, site_id: null, operation: string, role_id: int|string, model_type: string, model_id: int|string, team_id: int|string|null, mapping: array<array-key, mixed>|null, before_hash: string, after_hash: string}
     */
    public static function rolePairEntry(int|string $roleId, string $modelType, int|string $modelId, int|string|null $teamId = null, ?array $mapping = null): array
    {
        $pair = ['role_id' => $roleId, 'model_type' => $modelType, 'model_id' => $modelId, 'team_id' => $teamId];

        return [
            'type' => self::ROLE_PAIR,
            'id' => $roleId . ':' . $modelType . ':' . $modelId . ($teamId === null ? '' : ':team' . $teamId),
            'site_id' => null,
            'operation' => 'created',
            ...$pair,
            'mapping' => $mapping,
            'before_hash' => hash('sha256', json_encode(null, JSON_THROW_ON_ERROR)),
            'after_hash' => hash('sha256', json_encode($pair, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * The configured pivot table, role key and model key of role assignments.
     *
     * @return array{table: string, role: string, model: string, team: string|null} team is the team foreign key column when permission teams are enabled
     */
    public static function rolePairColumns(): array
    {
        $table = config('permission.table_names.model_has_roles');
        $role = config('permission.column_names.role_pivot_key');
        $model = config('permission.column_names.model_morph_key');
        $team = config('permission.column_names.team_foreign_key');

        return [
            'table' => is_string($table) && $table !== '' ? $table : 'model_has_roles',
            'role' => is_string($role) && $role !== '' ? $role : 'role_id',
            'model' => is_string($model) && $model !== '' ? $model : 'model_id',
            'team' => config('permission.teams') && is_string($team) && $team !== '' ? $team : null,
        ];
    }

    /**
     * @return array{type: string, id: int|string, site_id: int|null, created_at: string, updated_at: string}
     */
    public static function entryFor(Model $model, ?string $typeOverride = null): array
    {
        $type = $typeOverride ?? array_search($model::class, self::targets(), true);
        $siteId = $model instanceof Site ? $model->getKey() : (array_key_exists('site_id', $model->getAttributes()) ? $model->getAttribute('site_id') : null);
        $createdAt = self::modelTimestamp($model, $model->getCreatedAtColumn());
        $updatedAt = self::modelTimestamp($model, $model->getUpdatedAtColumn());

        if (! is_string($type) || ($siteId !== null && ! is_int($siteId)) || $createdAt === null || $updatedAt === null) {
            throw new LogicException('Rollback provenance requires an allowlisted model with immutable timestamps.');
        }

        $key = $model->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new LogicException('Rollback provenance requires a scalar model key.');
        }

        return [
            'type' => $type,
            'id' => $key,
            'site_id' => $siteId,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    public static function matchesEntry(Model $model, array $entry, ?string $typeOverride = null): ?string
    {
        try {
            $current = self::entryFor($model, $typeOverride);
        } catch (LogicException) {
            return 'invalid_target';
        }

        if ($current['type'] !== ($entry['type'] ?? null) || $current['id'] !== ($entry['id'] ?? null)) {
            return 'invalid_target';
        }

        if ($current['site_id'] !== ($entry['site_id'] ?? null)) {
            return 'cross_site';
        }

        if ($current['created_at'] !== ($entry['created_at'] ?? null)) {
            return 'provenance_mismatch';
        }

        // Without this column in the report the server saves such a record on its own, so only its values count.
        $columns = $entry['columns'] ?? null;
        if ($current['updated_at'] !== ($entry['updated_at'] ?? null) && (! is_array($columns) || in_array($model->getUpdatedAtColumn(), $columns, true))) {
            return 'edited_after_import';
        }

        if (array_key_exists('attributes_hash', $entry)) {
            $hash = $entry['attributes_hash'];
            $now = self::attributesHash($model, $entry['columns'] ?? null);
            if (! is_string($hash) || $now === null || ! hash_equals($hash, $now)) {
                return 'edited_after_import';
            }
        }

        return null;
    }

    /**
     * The columns a report compares. Left out are a page's place, because other pages change it, the smaller copies of a
     * picture and the visits to an address, because the server writes them, and a column that an update adds later,
     * because the report does not name it.
     *
     * @return non-empty-list<string>
     */
    public static function comparedColumns(Model $model): array
    {
        $columns = array_keys($model->getAttributes());
        $columns = array_values(array_diff($columns, match (true) {
            $model instanceof Page => self::PLACE_COLUMNS,
            $model instanceof Media => ['generated_conversions', 'responsive_images', 'updated_at'],
            in_array('last_hit_at', $columns, true) => ['hit_count', 'last_hit_at', 'updated_at'],
            default => [],
        }));
        throw_if($columns === [], LogicException::class, 'Rollback provenance requires a stored model.');

        return $columns;
    }

    /** The record as the import left it, over these columns. A report from before it named them covers every column. */
    public static function afterHash(Model $model, mixed $columns): ?string
    {
        $attributes = self::recorded($model->getAttributes(), $columns);

        return $attributes === null ? null : hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
    }

    /**
     * A page's place in the tree as it is now.
     *
     * @return array<string, mixed>
     */
    public static function place(Page $page): array
    {
        return array_intersect_key($page->getAttributes(), array_flip(self::PLACE_COLUMNS));
    }

    /**
     * The stored values of a record without a page's place in the tree, which other pages change.
     *
     * @return array<string, mixed>
     */
    public static function withoutPlace(Model $model): array
    {
        return $model instanceof Page ? array_diff_key($model->getAttributes(), array_flip(self::PLACE_COLUMNS)) : $model->getAttributes();
    }

    /** A keyed fingerprint avoids disclosing the target's attributes in readable provenance. */
    public static function attributesHash(Model $model, mixed $columns): ?string
    {
        $attributes = $model->getRawOriginal();
        throw_unless(is_array($attributes), LogicException::class, 'Rollback attributes must be an array.');
        $attributes = self::recorded($attributes, $columns);

        return $attributes === null ? null : self::sign(['attributes' => $attributes]);
    }

    /** @return list<class-string<Model>> the kinds of record an undo can remove or put back, as far as they are installed */
    public static function targetClasses(): array
    {
        return array_values(array_unique(self::targets()));
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @return class-string<Model>|null
     */
    public static function classOfEntry(array $entry): ?string
    {
        $mapping = $entry['mapping'] ?? null;
        $class = is_array($mapping) ? ($mapping['target_class'] ?? null) : (self::targets()[is_string($entry['type'] ?? null) ? $entry['type'] : ''] ?? null);

        return is_string($class) && is_subclass_of($class, Model::class) ? $class : null;
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @return array<array-key, mixed>|null null when a recorded column is gone, so the record is no longer the one imported
     */
    private static function recorded(array $attributes, mixed $columns): ?array
    {
        if ($columns === null) {
            return $attributes;
        }

        $recorded = [];
        foreach (is_array($columns) ? $columns : [null] as $column) {
            if (! is_string($column) || ! array_key_exists($column, $attributes)) {
                return null;
            }

            $recorded[$column] = $attributes[$column];
        }

        return $recorded;
    }

    /**
     * @param  class-string<Model>  $class
     */
    private static function findModel(string $class, int|string $id): ?Model
    {
        if (! in_array($class, self::targets(), true)) {
            return null;
        }

        return $class::query()->withoutGlobalScopes()->whereKey($id)->first();
    }

    private static function hasTargetType(string $type): bool
    {
        return array_key_exists($type, self::targets());
    }

    /** @return array<string, class-string<Model>> */
    private static function targets(): array
    {
        $targets = self::TARGETS;
        $userClass = config('auth.providers.users.model');
        if (is_string($userClass) && is_subclass_of($userClass, Model::class)) {
            $targets['user'] = $userClass;
        }

        $configured = config('migration-assistant.rollback_targets', []);
        if (is_array($configured)) {
            foreach ($configured as $type => $class) {
                if (is_string($type) && is_string($class) && is_subclass_of($class, Model::class)) {
                    $targets[$type] = $class;
                }
            }
        }

        return $targets;
    }

    private static function modelTimestamp(Model $model, ?string $column): ?string
    {
        if (! is_string($column) || $column === '') {
            return null;
        }

        $value = $model->getAttribute($column);

        return $value instanceof CarbonInterface ? self::timestamp($value) : null;
    }

    private static function timestamp(CarbonInterface $value): string
    {
        return $value->utc()->format('Y-m-d\\TH:i:s.u\\Z');
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function canonicalJson(array $value): string
    {
        $normalize = static function (mixed $item) use (&$normalize): mixed {
            if (! is_array($item)) {
                return $item;
            }

            if (! array_is_list($item)) {
                ksort($item);
            }

            foreach ($item as $key => $child) {
                $item[$key] = $normalize($child);
            }

            return $item;
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
