<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\LaravelSettings\Models\SettingsProperty;

/** @method static ImportRollbackReport run(ImportSession $session, list<DatabaseRollbackChange> $changes, list<array{role_id: int|string, model_type: string, model_id: int|string, team_id?: int|string|null, mapping?: array<string, mixed>|null}> $rolePairs = [], list<string|array{instruction: string, table: string, row: array<string, scalar|null>}> $manualInstructions = []) */
final class CreateDatabaseRollbackReportAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<DatabaseRollbackChange>  $changes
     * @param  list<array{role_id: int|string, model_type: string, model_id: int|string, team_id?: int|string|null, mapping?: array<string, mixed>|null}>  $rolePairs  role assignments the import created, each with the source key it created
     * @param  list<string|array{instruction: string, table: string, row: array<string, scalar|null>}>  $manualInstructions  changes the import made that no rollback can undo; the report lists and counts them, and recounts at rollback each step that names the row it left, so one removed by cascade stops counting
     */
    public function handle(ImportSession $session, array $changes, array $rolePairs = [], array $manualInstructions = []): ImportRollbackReport
    {
        $manifest = $session->manifest;
        $plan = is_array($manifest) && array_key_exists('write_plan', $manifest) ? DatabaseSourceManifest::fromArray($manifest)->writePlan : null;
        $connection = DB::connection($plan?->writerConnection);
        $rolePairTable = $connection->getTablePrefix() . RollbackProvenance::rolePairColumns()['table'];
        if ($plan instanceof DatabaseImportWritePlan && $rolePairs !== [] && ($plan->executionMode !== 'dedicated-process' || ! in_array($rolePairTable, $plan->targets, true))) {
            throw new LogicException('In-place role assignments can only be journalled when their table is a planned target of a dedicated process.');
        }

        [$manualText, $manualSteps] = $this->manualSteps($manualInstructions);
        $uuid = (string) Str::uuid();
        $entries = [];
        $images = [];
        $seen = [];
        $counts = [];
        // Kept grants that give admin access, listed before every other manual step so the operator reviews them first.
        $privilegedText = [];
        // Looked up once per role, so an import granting a role to many users costs a few queries, not a few per user.
        $roleAccess = [];
        foreach ($changes as $change) {
            $model = $change->model;
            $plan?->assertTarget($model);
            if (! $model->exists) {
                throw new LogicException('Rollback target must exist.');
            }

            $key = $model->getKey();
            if (! is_int($key) && ! is_string($key)) {
                throw new LogicException('Rollback target requires a scalar key.');
            }

            $model = $model->newQueryWithoutScopes()->whereKey($key)->firstOrFail();
            $identity = $model::class . ':' . $key;
            if (isset($seen[$identity])) {
                throw new LogicException('Duplicate rollback target.');
            }

            $seen[$identity] = true;
            if ($change->source === null && $connection->table(TableName::resolve('import_source_keys'))->where('target_class', $model::class)->where('target_id', (string) $key)->exists()) {
                throw new LogicException('Rollback source mapping is required.');
            }

            if ($change->beforeImage === null && $change->source === null) {
                throw new LogicException('Rollback created target requires source evidence.');
            }

            $entry = RollbackProvenance::entryFor($model, $plan instanceof DatabaseImportWritePlan && ($plan->executionMode !== 'dedicated-process' || $model instanceof SettingsProperty) ? 'setting' : null);
            if ($change->source !== null && ((string) $change->source->targetId !== (string) $key || $change->source->outcome !== ($change->beforeImage === null ? 'created' : 'updated') || $change->source->mapping === null || $change->source->beforeImage !== $change->beforeImage)) {
                throw new LogicException('Rollback source mapping does not match the target.');
            }

            if ($change->source !== null) {
                $this->assertSessionMapping($session, $connection, $change->source->mapping, $model::class, (string) $key);
            }

            $entry['mapping'] = $change->source?->mapping;
            $entry['after_hash'] = hash('sha256', json_encode($model->getAttributes(), JSON_THROW_ON_ERROR));
            $entry['operation'] = $change->beforeImage === null ? 'created' : 'updated';
            $type = $entry['type'];
            $counts[$type] ??= ['created' => 0, 'updated' => 0];
            $counts[$type][$entry['operation']]++;
            $images[] = $change->beforeImage;
            $entry['before_hash'] = hash('sha256', json_encode($change->beforeImage, JSON_THROW_ON_ERROR));
            $entries[] = $entry;
        }

        // Role assignments come last, after the users and roles they connect. A rollback keeps each grant unless it
        // removes that user or role.
        foreach ($rolePairs as $pair) {
            $mapping = $pair['mapping'] ?? null;
            if ($mapping !== null) {
                $targetClass = $mapping['target_class'] ?? null;
                $targetId = $mapping['target_id'] ?? null;
                if (! is_string($targetClass) || ! is_string($targetId) || ($mapping['previous_source_checksum'] ?? null) !== null || ($mapping['previous_target_checksum'] ?? null) !== null || ($plan instanceof DatabaseImportWritePlan && ($plan->targets[$targetClass] ?? null) !== $rolePairTable)) {
                    throw new LogicException('Rollback role assignment mapping does not match the assignment.');
                }

                $this->assertSessionMapping($session, $connection, $mapping, $targetClass, $targetId);
                if (! $this->mappingNamesPair($targetId, $pair)) {
                    throw new LogicException('Rollback role assignment mapping does not match the assignment.');
                }
            } elseif ($plan instanceof DatabaseImportWritePlan) {
                // An in-place rollback finds each planned row through its mapping, so an assignment without one could not be undone.
                throw new LogicException('In-place role assignments require their source mapping.');
            }

            $entry = RollbackProvenance::rolePairEntry($pair['role_id'], $pair['model_type'], $pair['model_id'], $pair['team_id'] ?? null, $mapping);
            if (isset($seen[$entry['id']])) {
                throw new LogicException('Duplicate rollback target.');
            }

            $seen[$entry['id']] = true;
            // The rollback keeps a grant whose user and role remain, so each one is left for the operator; it counts while
            // the row is there.
            [$privileged, $roleName] = $roleAccess[(string) $pair['role_id']] ??= $this->roleGivesAdminAccess($connection, $pair['role_id']);
            $replace = [
                'role' => (string) $pair['role_id'],
                'name' => $roleName === null ? '' : (string) __('migration-assistant::rollback.role_grant_name', ['name' => $roleName]),
                'type' => $pair['model_type'],
                'model' => (string) $pair['model_id'],
                'team' => ($pair['team_id'] ?? null) === null ? '' : (string) __('migration-assistant::rollback.role_grant_team', ['team' => (string) $pair['team_id']]),
                'table' => RollbackProvenance::rolePairColumns()['table'],
            ];
            // Each key is named in its own call, so the translation key audit sees both.
            $text = $privileged
                ? (string) __('migration-assistant::rollback.role_grant_privileged', $replace)
                : (string) __('migration-assistant::rollback.role_grant_kept', $replace);
            if ($privileged) {
                $privilegedText[] = $text;
            } else {
                $manualText[] = $text;
            }

            $counts[RollbackProvenance::ROLE_PAIR]['created'] = ($counts[RollbackProvenance::ROLE_PAIR]['created'] ?? 0) + 1;
            $counts[RollbackProvenance::ROLE_PAIR]['updated'] ??= 0;
            $images[] = null;
            $entries[] = $entry;
        }

        $manualText = [...$privilegedText, ...$manualText];
        $provenance = [
            'version' => 2,
            'report_uuid' => $uuid,
            'session_uuid' => $session->uuid,
            'session_user_id' => $session->user_id,
            'executed_at' => ($session->executed_at ?? now())->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
            'entries' => $entries,
            // Kept grants are recounted from the entries, so a report with any signs its manual list, even an empty one,
            // and the rollback never falls back to the count frozen here.
            ...($manualSteps === [] && $rolePairs === [] ? [] : ['manual' => $manualSteps]),
            ...($plan instanceof DatabaseImportWritePlan ? ['write_plan' => $plan->toArray()] : []),
        ];
        $report = new ImportRollbackReport([
            'uuid' => $uuid,
            'import_session_id' => $session->getKey(),
            'user_id' => $session->user_id,
            'created_models' => [],
            // The count lets an operator, or the rollback command, see that undoing the import needs more than the rollback.
            'summary' => ['entities' => $counts, 'manual_instructions' => count($manualText)],
            'manual_instructions' => __('migration-assistant::rollback.manual') . ($manualText === [] ? '' : "\n" . __('migration-assistant::rollback.manual_heading') . "\n" . implode("\n", $manualText)),
            'executed_at' => $session->executed_at ?? now(),
        ]);
        if ($plan instanceof DatabaseImportWritePlan) {
            $report->setConnection($plan->writerConnection);
        }

        $report->forceFill([
            'before_images' => $images,
            'provenance' => $provenance,
            'provenance_signature' => RollbackProvenance::sign($provenance),
        ])->save();

        return $report;
    }

    /**
     * Whether a role gives admin access: Capell's super administrator, the panel user role, or any role holding a
     * permission, since every admin permission is granted through one. A role the report cannot read counts as giving
     * access, so it is still reviewed first.
     *
     * @return array{bool, string|null} whether it does, and the role's name when it can be read
     */
    private function roleGivesAdminAccess(Connection $connection, int|string $roleId): array
    {
        $roleClass = config('permission.models.role');
        $rolePermissions = config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $pivotKey = config('permission.column_names.role_pivot_key') ?? 'role_id';
        if (! is_string($roleClass) || ! is_a($roleClass, Model::class, true) || ! is_string($rolePermissions) || ! is_string($pivotKey)) {
            return [true, null];
        }

        $role = new $roleClass;
        $roles = $role->getTable();
        $schema = $connection->getSchemaBuilder();
        // Checked before any query: the report is written inside the import's transaction, and on PostgreSQL a failed
        // query, even one caught here, aborts it.
        if (! $schema->hasTable($roles) || ! $schema->hasColumns($roles, [$role->getKeyName(), 'name']) || ! $schema->hasTable($rolePermissions) || ! $schema->hasColumn($rolePermissions, $pivotKey)) {
            return [true, null];
        }

        try {
            $name = $connection->table($roles)->where($role->getKeyName(), $roleId)->value('name');
            if (! is_string($name)) {
                return [true, null];
            }

            $adminRoles = array_filter([config('capell.roles.super_admin') ?? 'super_admin', config('filament-shield.super_admin.name'), config('filament-shield.panel_user.name')], is_string(...));

            return [in_array($name, $adminRoles, true) || $connection->table($rolePermissions)->where($pivotKey, $roleId)->exists(), $name];
        } catch (QueryException) {
            return [true, null];
        }
    }

    /**
     * Splits each manual step into its instruction and, when it names one, the row it leaves behind. A step without a row
     * is signed as null and always counts as outstanding.
     *
     * @param  list<mixed>  $manualInstructions
     * @return array{list<string>, list<array{table: string, row: array<string, scalar|null>}|null>}
     */
    private function manualSteps(array $manualInstructions): array
    {
        $text = [];
        $steps = [];
        foreach ($manualInstructions as $step) {
            if (is_string($step)) {
                $text[] = $step;
                $steps[] = null;

                continue;
            }

            $instruction = is_array($step) ? ($step['instruction'] ?? null) : null;
            $table = is_array($step) ? ($step['table'] ?? null) : null;
            $row = is_array($step) ? ($step['row'] ?? null) : null;
            if (! is_string($instruction) || ! is_string($table) || $table === '' || ! is_array($row) || $row === [] || array_filter(array_keys($row), is_string(...)) !== array_keys($row) || array_filter($row, static fn (mixed $value): bool => $value !== null && ! is_scalar($value)) !== []) {
                throw new LogicException('A manual rollback step must name its instruction, table and row.');
            }

            /** @var array<string, scalar|null> $row */
            $text[] = $instruction;
            $steps[] = ['table' => $table, 'row' => $row];
        }

        return [$text, $steps];
    }

    /**
     * The mapping's target is the assignment row it was imported as, so it must name the same role, model and team as the
     * pair: a mismatched mapping would let a rollback delete one assignment while removing another's source key.
     *
     * @param  array{role_id: int|string, model_type: string, model_id: int|string, team_id?: int|string|null, mapping?: array<string, mixed>|null}  $pair
     */
    private function mappingNamesPair(string $targetId, array $pair): bool
    {
        $row = json_decode($targetId, true);
        if (! is_array($row)) {
            return false;
        }

        $columns = RollbackProvenance::rolePairColumns();
        $expected = [$columns['role'] => $pair['role_id'], 'model_type' => $pair['model_type'], $columns['model'] => $pair['model_id']];
        if ($columns['team'] !== null || ($pair['team_id'] ?? null) !== null) {
            $expected[$columns['team'] ?? 'team_id'] = $pair['team_id'] ?? null;
        }

        foreach ($expected as $column => $value) {
            $actual = $row[$column] ?? null;
            if ($value === null ? $actual !== null : (! is_int($actual) && ! is_string($actual)) || (string) $actual !== (string) $value) {
                return false;
            }
        }

        // A row without a team column is an assignment with no team; any other column names a different row.
        return array_diff(array_keys($row), array_keys($expected)) === [];
    }

    /** The mapping must be the session's own import source key for this target, unchanged since the import wrote it. */
    private function assertSessionMapping(ImportSession $session, ConnectionInterface $connection, mixed $mapping, string $targetClass, string $targetId): void
    {
        $siteScope = $session->target_type === 'site' ? 'site:' . $session->target_id : 'global';
        if (! is_array($mapping) || ! is_int($mapping['id'] ?? null) || ($mapping['target_class'] ?? null) !== $targetClass || ($mapping['target_id'] ?? null) !== $targetId || ! is_string($mapping['source_checksum'] ?? null) || ! is_string($mapping['target_checksum'] ?? null) || ! $connection->table(TableName::resolve('import_source_keys'))->where('id', $mapping['id'])->where('site_scope', $siteScope)
            ->where('source_environment', $session->source_environment)->where('target_class', $targetClass)->where('target_id', $targetId)
            ->where('source_checksum', $mapping['source_checksum'])->where('target_checksum', $mapping['target_checksum'])->exists()) {
            throw new LogicException('Rollback source mapping does not match the session.');
        }
    }
}
