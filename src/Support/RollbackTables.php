<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What an undo may read: the tables of the site, their columns, and which columns point at a record of another table.
 *
 * An import into the same database gives its accounts rights on single tables only. The tables are then looked up with
 * the account that sees all of them, and read with the reading account, so a table it may not read is known to be missing.
 */
final class RollbackTables
{
    /** @var array<string, string> table as models name it => as the database names it */
    private ?array $tables = null;

    /** @var array<string, list<string>> */
    private array $columns = [];

    /** @var array<string, list<array{column: string, table: string, key: string}>> */
    private array $foreignKeys = [];

    public function __construct(private readonly Connection $connection, private readonly ?DatabaseImportWritePlan $plan) {}

    /** @return list<string> the names under which other records point at a record of this class */
    public static function typesOf(Model $model): array
    {
        try {
            return array_values(array_unique([$model->getMorphClass(), $model::class]));
        } catch (ClassMorphViolationException) {
            // An enforced morph map without this model means nothing can point at it under an alias.
            return [$model::class];
        }
    }

    public function reader(): Connection
    {
        return $this->plan instanceof DatabaseImportWritePlan ? DB::connection($this->plan->readerConnection) : $this->connection;
    }

    public function query(string $table): Builder
    {
        return $this->reader()->table($table);
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_keys($this->tables());
    }

    public function exists(string $table): bool
    {
        return isset($this->tables()[$table]);
    }

    public function mayRead(string $table): bool
    {
        return ! $this->plan instanceof DatabaseImportWritePlan || in_array($this->tables()[$table] ?? null, $this->plan->readTables, true);
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        return $this->columns[$table] ??= array_values($this->catalogue()->getSchemaBuilder()->getColumnListing($table));
    }

    /**
     * The columns of a table that point at records of this model: `column` holds the key and `type`, if any, the kind.
     *
     * @return list<array{column: string, type: string|null}>
     */
    public function pointersTo(Model $model, string $table): array
    {
        $pointers = [];
        foreach ($this->foreignKeysOf($table) as $foreign) {
            if ($foreign['table'] === $model->getTable() && $foreign['key'] === $model->getKeyName()) {
                $pointers[] = ['column' => $foreign['column'], 'type' => null];
            }
        }

        $columns = $this->columns($table);
        foreach ($columns as $column) {
            $key = substr($column, 0, -5) . '_id';
            if (str_ends_with($column, '_type') && in_array($key, $columns, true)) {
                $pointers[] = ['column' => $key, 'type' => $column];
            }
        }

        return $pointers;
    }

    /**
     * Columns that name a record of this model without a real key, such as `site_id` of a booking.
     *
     * @return list<string>
     */
    public function namesOf(Model $model, string $table): array
    {
        $name = Str::snake(class_basename($model)) . '_id';
        // Beside a `pages` table of the application itself, its other tables mean that one.
        $other = Str::plural(Str::snake(class_basename($model)));
        if ($other !== $model->getTable() && $this->exists($other) && TableName::resolve(TableName::base($table)) !== $table) {
            return [];
        }

        $keys = array_column($this->foreignKeysOf($table), 'column');

        return array_values(array_filter($this->columns($table), static fn (string $column): bool => ($column === $name || str_ends_with($column, '_' . $name)) && ! in_array($column, $keys, true)));
    }

    /** @return list<array{column: string, table: string, key: string}> */
    private function foreignKeysOf(string $table): array
    {
        if (isset($this->foreignKeys[$table])) {
            return $this->foreignKeys[$table];
        }

        $keys = [];
        foreach ($this->catalogue()->getSchemaBuilder()->getForeignKeys($table) as $foreign) {
            // Of a key over several columns, such as the site and the page, each column points at its own.
            foreach ($foreign['columns'] as $at => $column) {
                $keys[] = ['column' => $column, 'table' => $this->withoutPrefix($foreign['foreign_table']), 'key' => $foreign['foreign_columns'][$at] ?? ''];
            }
        }

        return $this->foreignKeys[$table] = $keys;
    }

    /** @return array<string, string> */
    private function tables(): array
    {
        if ($this->tables !== null) {
            return $this->tables;
        }

        $schema = $this->catalogue()->getSchemaBuilder();
        $this->tables = [];
        foreach ($schema->getTables($schema->getCurrentSchemaListing()) as $table) {
            $this->tables[$this->withoutPrefix($table['name'])] = $table['name'];
        }

        return $this->tables;
    }

    private function catalogue(): Connection
    {
        return $this->plan instanceof DatabaseImportWritePlan ? DB::connection($this->plan->logicalConnection) : $this->connection;
    }

    private function withoutPrefix(string $table): string
    {
        $prefix = $this->catalogue()->getTablePrefix();

        return $prefix !== '' && str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;
    }
}
