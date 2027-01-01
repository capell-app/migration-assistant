<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use Capell\Core\Exceptions\RefusedWithReasonException;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportSession;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Transitions an import session to the `Abandoned` terminal state. Used
 * by the Recovery Center ImportSessionResource cancel header action (§6.8).
 *
 * Cancelling a `Running` session is intentionally out of scope — that
 * requires cooperative cancellation on the worker side.
 */
final class CancelImportSessionAction
{
    use AsFake;
    use AsObject;

    public static function isCancellable(ImportSession $session): bool
    {
        return in_array($session->status, self::cancellableStatuses(), true);
    }

    public function handle(ImportSession $session): ImportSession
    {
        if (! self::isCancellable($session)) {
            throw new RefusedWithReasonException((string) __('migration-assistant::imports.refused.cannot_cancel'));
        }

        ClaimImportSessionForExecutionAction::run($session, ImportSessionStatus::Abandoned, self::cancellableStatuses());

        return $session->refresh();
    }

    /** @return list<ImportSessionStatus> */
    private static function cancellableStatuses(): array
    {
        return [
            ImportSessionStatus::Draft,
            ImportSessionStatus::Parsed,
            ImportSessionStatus::Mapped,
            ImportSessionStatus::Validated,
            ImportSessionStatus::Queued,
        ];
    }
}
