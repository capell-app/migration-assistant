<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Models\ImportSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/** @method static int run(?int $staleAfterMinutes = null, ?int $limit = null) */
final class ReclaimStaleImportSessionsAction
{
    use AsFake;
    use AsObject;

    /** A worker that is stopped or cut off this often without getting any further will not finish by itself. */
    private const int ROUNDS = 3;

    public function handle(?int $staleAfterMinutes = null, ?int $limit = null): int
    {
        $staleAfterMinutes ??= $this->configuredInt('recovery.stale_after_minutes', 30);
        $limit ??= $this->configuredInt('recovery.batch_limit', 100);
        $cutoff = now()->subMinutes(max(20, $staleAfterMinutes));
        $reclaimed = 0;

        $sessionIds = ImportSession::query()
            ->whereIn('status', [ImportSessionStatus::Running->value, ImportSessionStatus::Queued->value])
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('updated_at')
            ->limit(max(1, $limit))
            ->pluck((new ImportSession)->getKeyName());

        foreach ($sessionIds as $sessionId) {
            // One import that cannot be read, as after a new application key, does not keep the others waiting.
            if (rescue(fn (): bool => $this->getsNowhere($sessionId, $cutoff), false)) {
                continue;
            }

            $updated = ImportSession::query()
                ->whereKey($sessionId)
                ->whereIn('status', [ImportSessionStatus::Running->value, ImportSessionStatus::Queued->value])
                ->where('updated_at', '<=', $cutoff)
                ->update([
                    'status' => ImportSessionStatus::Queued->value,
                    'failure_reason' => null,
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                continue;
            }

            if (! is_int($sessionId)) {
                continue;
            }

            dispatch(new ExecuteImportPlanJob($sessionId));
            $reclaimed++;
        }

        return $reclaimed;
    }

    /**
     * Ends an import that was cut off again and again at the same place, and says so. One that waits because no worker
     * runs is not counted, nor one that got further since the last time.
     */
    private function getsNowhere(mixed $sessionId, CarbonInterface $cutoff): bool
    {
        $session = ImportSession::query()->whereKey($sessionId)->where('status', ImportSessionStatus::Running->value)->where('updated_at', '<=', $cutoff)->first();

        if (! $session instanceof ImportSession) {
            return false;
        }

        $key = 'capell-migration-assistant.cut-off.' . $session->id;
        $place = hash('xxh128', (string) json_encode($session->result_summary));
        $before = Cache::get($key);
        $rounds = is_array($before) && ($before['place'] ?? null) === $place && is_int($before['rounds'] ?? null) ? $before['rounds'] : 0;

        if ($rounds < self::ROUNDS - 1) {
            Cache::put($key, ['place' => $place, 'rounds' => $rounds + 1], now()->addDays(7));

            return false;
        }

        Cache::forget($key);
        new ExecuteImportPlanJob($session->id)->failed(new RuntimeException((string) __('migration-assistant::imports.cut_off', ['times' => self::ROUNDS])));

        return true;
    }

    private function configuredInt(string $key, int $default): int
    {
        $value = config("migration-assistant.{$key}", $default);

        return is_numeric($value) ? (int) $value : $default;
    }
}
