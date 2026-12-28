<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Data;

use Capell\MigrationAssistant\Actions\InspectDatabaseImportWritePlanAction;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Capell\MigrationAssistant\Support\InPlaceMariaDbSeries;
use Capell\MigrationAssistant\Support\PageTreeTurn;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** A versioned physical-table contract. Account and grant metadata exist only inside the proof digest. */
final readonly class DatabaseImportWritePlan
{
    /**
     * @param  list<string>  $sourceTables
     * @param  array<class-string<Model>, string>  $targets
     * @param  array<string, string>  $storage
     * @param  list<string>  $readTables
     * @param  list<string>  $configurationKeys
     */
    public function __construct(
        public string $logicalConnection,
        public string $readerConnection,
        public string $writerConnection,
        public array $sourceTables,
        public array $targets,
        public array $storage,
        public array $readTables,
        public array $configurationKeys,
        public string $proofDigest,
        public string $executionMode = 'explicit-profiles',
        public string $serverSeries = '10.11',
        /** The proof without the columns and foreign keys of the tables, which an update may add to. Null in an earlier plan. */
        public ?string $settledDigest = null,
    ) {
        if (! in_array($serverSeries, InPlaceMariaDbSeries::SUPPORTED, true)) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan.');
        }
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $executionMode = $data['execution_mode'] ?? 'explicit-profiles';
        if (! in_array($executionMode, ['explicit-profiles', 'dedicated-process'], true)) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place execution mode.');
        }

        $settledDigest = $data['settled_digest'] ?? null;
        if (array_key_exists('settled_digest', $data) && (! is_string($settledDigest) || preg_match('/\A[a-f0-9]{64}\z/D', $settledDigest) !== 1)) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan.');
        }

        unset($data['execution_mode'], $data['settled_digest']);
        $keys = array_keys($data);
        sort($keys);
        if ($keys !== ['capability', 'configuration_keys', 'logical_connection', 'proof_digest', 'read_tables', 'reader_connection', 'source_tables', 'storage', 'targets', 'version', 'writer_connection'] || $data['version'] !== 1 || ! is_string($data['capability'])) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan.');
        }

        $serverSeries = null;
        foreach (InPlaceMariaDbSeries::SUPPORTED as $series) {
            if ($data['capability'] === self::capability($series, $executionMode)) {
                $serverSeries = $series;
            }
        }

        if ($serverSeries === null) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan.');
        }

        foreach (['logical_connection', 'reader_connection', 'writer_connection', 'proof_digest'] as $key) {
            if (! is_string($data[$key]) || $data[$key] === '') {
                throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan.');
            }
        }

        if (preg_match('/\A[a-f0-9]{64}\z/D', $data['proof_digest']) !== 1) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan.');
        }

        $sourceTables = self::stringList($data['source_tables']);
        $readTables = self::stringList($data['read_tables']);
        $configurationKeys = self::stringList($data['configuration_keys']);
        $targets = [];
        foreach (self::stringMap($data['targets']) as $class => $table) {
            if (! is_subclass_of($class, Model::class)) {
                throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place model target.');
            }

            $targets[$class] = $table;
        }

        $storage = self::stringMap($data['storage']);

        return new self($data['logical_connection'], $data['reader_connection'], $data['writer_connection'], $sourceTables, $targets, $storage, $readTables, $configurationKeys, $data['proof_digest'], $executionMode, $serverSeries, is_string($settledDigest) ? $settledDigest : null);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['version' => 1, 'capability' => self::capability($this->serverSeries, $this->executionMode), 'logical_connection' => $this->logicalConnection, 'reader_connection' => $this->readerConnection, 'writer_connection' => $this->writerConnection, 'source_tables' => $this->sourceTables, 'targets' => $this->targets, 'storage' => $this->storage, 'read_tables' => $this->readTables, 'configuration_keys' => $this->configurationKeys, 'proof_digest' => $this->proofDigest, ...($this->executionMode === 'dedicated-process' ? ['execution_mode' => $this->executionMode] : []), ...($this->settledDigest === null ? [] : ['settled_digest' => $this->settledDigest])];
    }

    public function digest(): string
    {
        return hash('sha256', json_encode($this->toArray(), JSON_THROW_ON_ERROR));
    }

    public function assertUnchanged(): void
    {
        if (! hash_equals($this->digest(), $this->inspectAgain()->digest())) {
            throw InPlaceDatabaseRefusalReason::PlanChanged->exception((string) __('migration-assistant::commands.in_place.changed_since_plan'));
        }
    }

    /**
     * The plan to undo this import with. A plan from before Core took turns for page changes does not name the table of
     * those turns, so it can never match an account that may write there now. Today's plan then takes its place: it
     * proves today's rights in the same way, and has to write to the very tables the import wrote to.
     *
     * The same goes for a plan whose tables only got other columns or foreign keys in an update. Each row is still compared
     * with what was imported. Any other difference leaves the recorded plan, which then refuses.
     */
    public function forUndo(): self
    {
        $turns = PageTreeTurn::table(array_keys($this->targets));
        $named = $turns === null || isset($this->storage[$turns]);
        if ($named && $this->settledDigest === null) {
            return $this;
        }

        $today = $this->inspectAgain();
        if ($named) {
            return [$today->targets, $today->storage, $today->sourceTables, $today->serverSeries, $today->settledDigest] === [$this->targets, $this->storage, $this->sourceTables, $this->serverSeries, $this->settledDigest] ? $today : $this;
        }

        if ([$today->targets, array_diff_key($today->storage, [$turns => true]), $today->sourceTables, $today->serverSeries] !== [$this->targets, $this->storage, $this->sourceTables, $this->serverSeries]) {
            throw InPlaceDatabaseRefusalReason::PlanChanged->exception((string) __('migration-assistant::commands.in_place.changed_since_import'));
        }

        return $today;
    }

    /** @param class-string<Model> $class */
    public function assertTargetClass(string $class): void
    {
        if (! array_key_exists($class, $this->targets)) {
            throw InPlaceDatabaseRefusalReason::Target->exception('The model is outside the in-place write plan.');
        }

        $model = new $class;
        $configured = $model->getConnectionName();
        if ($configured !== null && $configured !== $this->writerConnection) {
            throw InPlaceDatabaseRefusalReason::Target->exception('The model does not use the restricted writer.');
        }

        if (DB::connection($this->writerConnection)->getTablePrefix() . $model->getTable() !== $this->targets[$class]) {
            throw InPlaceDatabaseRefusalReason::Target->exception('The model table changed since preview.');
        }
    }

    public function assertTarget(Model $model): void
    {
        $this->assertTargetClass($model::class);
        if ($model->getConnectionName() !== $this->writerConnection || $model->getConnection()->getTablePrefix() . $model->getTable() !== $this->targets[$model::class]) {
            throw InPlaceDatabaseRefusalReason::Target->exception('The actual model is outside the restricted writer plan.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(Closure $callback): mixed
    {
        return resolve(DatabaseImportWriteGuard::class)->handle($this, $callback);
    }

    /**
     * The capability names the proven MariaDB series, so a 10.11 plan keeps its exact persisted bytes, digest and rollback
     * signature, and a plan proven on another series never matches it.
     */
    private static function capability(string $serverSeries, string $executionMode): string
    {
        return 'mariadb-' . $serverSeries . '-' . ($executionMode === 'dedicated-process' ? 'dedicated' : 'settings') . '-restricted-writer';
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan list.');
        }

        $strings = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan list.');
            }

            $strings[] = $item;
        }

        return $strings;
    }

    /** @return array<string, string> */
    private static function stringMap(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan map.');
        }

        $strings = [];
        foreach ($value as $key => $item) {
            if (! is_string($key) || ! is_string($item)) {
                throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid in-place write plan map.');
            }

            $strings[$key] = $item;
        }

        return $strings;
    }

    private function inspectAgain(): self
    {
        return resolve(InspectDatabaseImportWritePlanAction::class)->handle($this->logicalConnection, $this->readerConnection, $this->writerConnection, array_keys($this->targets), $this->configurationKeys, $this->executionMode, $this->sourceTables);
    }
}
