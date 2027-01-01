<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Console\Commands;

use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\RunDedicatedImportProcessAction;
use Capell\MigrationAssistant\Data\RollbackExecutionResultData;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportChangedPages;
use Capell\MigrationAssistant\Support\RollbackWording;
use Capell\MigrationAssistant\Support\SafeFailureCause;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Override;
use Symfony\Component\Process\Process;

final class ExecuteMigrationAssistantRollbackCommand extends Command
{
    /**
     * The rollback ran without failures, but changes it cannot undo remain, so the import is not fully reversed until an
     * operator removes what has no bin and follows the report's manual instructions. A script checking only for success must not read this as done.
     */
    public const int MANUAL_STEPS_REMAIN = 3;

    protected $signature = 'migration-assistant:rollback-execute
        {session : Import session ID or UUID}
        {--actor= : Authenticated user ID to authorize and audit the rollback}
        {--dry-run : Report what would be deleted without deleting records}
        {--force : Roll back without asking first}
        {--dedicated : Roll back a dedicated-process import in a child process limited to its recorded profiles}
        {--json : Output rollback execution summary as JSON}';

    protected $description = 'Execute a signed Migration Assistant rollback report as an authorized actor.';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('migration-assistant::commands.rollback_execute.description');
    }

    public function handle(): int
    {
        $sessionIdentifier = $this->stringArgument('session');
        $report = $this->findRollbackReport($sessionIdentifier);

        if (! $report instanceof ImportRollbackReport) {
            $session = $this->findSession($sessionIdentifier);
            if ($session instanceof ImportSession && ! (bool) $this->option('json') && ImportChangedPages::isAllOfIt($session)) {
                $this->components->warn((string) __('migration-assistant::rollback.only_changed'));
                $this->showChanged($session);

                return self::FAILURE;
            }

            $this->components->error((string) __('migration-assistant::commands.rollback_execute.not_found', [
                'session' => $sessionIdentifier,
            ]));

            return self::FAILURE;
        }

        $actor = $this->actor();

        if (! $actor instanceof Authenticatable) {
            $this->components->error((string) __('migration-assistant::commands.rollback_execute.actor_required'));

            return self::FAILURE;
        }

        // A real run takes pages off the site, so without --force it needs somebody who reads what it would do. Output for a
        // script has no place for a question.
        if ($this->mustAsk() && (! $this->input->isInteractive() || (bool) $this->option('json'))) {
            return $this->needsForce();
        }

        if ((bool) $this->option('dedicated')) {
            return $this->runDedicated($report, $sessionIdentifier);
        }

        try {
            if ($this->mustAsk()) {
                $plan = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);
                if ($plan->rejected) {
                    $this->components->error((string) __('migration-assistant::commands.rollback_execute.rejected'));

                    return self::FAILURE;
                }

                $this->showPlan($plan);
                $this->showChanged($report->importSession);
                if (! $this->isConfirmed()) {
                    return self::FAILURE;
                }

                $report->refresh();
            }

            $result = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: (bool) $this->option('dry-run'));
        } catch (ImportRefusedException|PageTreeBusyException $refusal) {
            return $this->refused($refusal);
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode($result->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return $this->exitCode($result);
        }

        if ($result->rejected) {
            $this->components->error((string) __('migration-assistant::commands.rollback_execute.rejected'));

            return self::FAILURE;
        }

        $this->components->info((string) __('migration-assistant::commands.rollback_execute.summary', [
            'deleted' => $result->deleted,
            'restored' => $result->restored,
            'matched' => $result->matched,
            'skipped' => count($result->skipped),
        ]));

        if ($result->dryRun) {
            $this->showPlan($result);
            $this->showChanged($report->importSession);
            $this->components->warn((string) __('migration-assistant::commands.rollback_execute.dry_run'));
        } else {
            $this->showKeptOthers($result);
            $this->showStaying($result);
            $this->showChanged($report->importSession);
        }

        if ($result->manualInstructions > 0) {
            $this->components->warn((string) __('migration-assistant::commands.rollback_execute.manual_remaining', [
                'count' => $result->manualInstructions,
                'session' => $sessionIdentifier,
            ]));
        }

        if ($result->hasFailures()) {
            $this->components->error((string) __('migration-assistant::commands.rollback_execute.delete_failed'));

            return self::FAILURE;
        }

        return $this->exitCode($result);
    }

    private function mustAsk(): bool
    {
        return ! (bool) $this->option('dry-run') && ! (bool) $this->option('force');
    }

    private function needsForce(): int
    {
        $text = (string) __('migration-assistant::commands.rollback_execute.needs_force');
        if ((bool) $this->option('json')) {
            $this->line(json_encode(['refused' => true, 'reason' => 'confirmation_required', 'cause' => $text], JSON_THROW_ON_ERROR));
        } else {
            $this->components->error($text);
        }

        return self::FAILURE;
    }

    private function showPlan(RollbackExecutionResultData $plan): void
    {
        $this->components->warn((string) __('migration-assistant::commands.rollback_execute.plan_pages', [
            'binned' => $plan->pagesBinned,
            'kept' => $plan->pagesKept,
        ]));
        $this->components->warn((string) __('migration-assistant::commands.rollback_execute.plan_records', [
            'binned' => $plan->binned,
            'kept' => count($plan->skipped),
            'restored' => $plan->restored,
        ]));
        $this->showKeptPages($plan);
        $this->showKeptOthers($plan);
        $this->showStaying($plan);
    }

    /** What has no bin, by number and kind, with where a person can remove it. */
    private function showStaying(RollbackExecutionResultData $result): void
    {
        if ($result->stays === []) {
            return;
        }

        $this->components->warn((string) RollbackWording::staying($result));
        foreach (RollbackWording::stayingWhere($result) as $where) {
            $this->line('  ' . $where);
        }
    }

    private function showKeptPages(RollbackExecutionResultData $result): void
    {
        foreach (RollbackWording::keptPages($result) as ['id' => $id, 'because' => $because]) {
            $this->line('  ' . __('migration-assistant::commands.rollback_execute.kept_page', ['id' => $id, 'reason' => $because]));
        }
    }

    /** Websites, articles and menus that stay, by name. */
    private function showKeptOthers(RollbackExecutionResultData $result): void
    {
        $pictures = RollbackWording::keptPictures($result);
        if ($pictures !== null) {
            $this->line('  ' . $pictures);
        }

        foreach (RollbackWording::keptOthers($result) as ['type' => $type, 'id' => $id, 'because' => $because]) {
            $this->line('  ' . __('migration-assistant::commands.rollback_execute.kept_other', ['name' => RollbackWording::nameOf($type, $id), 'reason' => $because]));
        }
    }

    /** Pages that were there before and keep the imported text, each with the address of its History. */
    private function showChanged(?ImportSession $session): void
    {
        $group = $session instanceof ImportSession ? ImportChangedPages::group($session) : null;
        if ($group === null) {
            return;
        }

        $this->components->warn($group['heading']);
        foreach ($group['lines'] as ['text' => $text, 'url' => $url]) {
            $this->line('  ' . $text . ($url === null ? '' : ' ' . $url));
        }
    }

    private function isConfirmed(): bool
    {
        if ($this->confirm((string) __('migration-assistant::commands.rollback_execute.confirm'))) {
            return true;
        }

        $this->components->info((string) __('migration-assistant::commands.rollback_execute.cancelled'));

        return false;
    }

    /** A refusal comes before the first change, or undoes the changes it interrupts. */
    private function refused(ImportRefusedException|PageTreeBusyException $exception): int
    {
        if ((bool) $this->option('json')) {
            $this->line(json_encode(['refused' => true, 'reason' => InPlaceDatabaseRefusalReason::tryFrom($exception->getCode())?->key() ?? 'refused', 'cause' => $exception instanceof ImportRefusedException ? SafeFailureCause::describe($exception) : $exception->getMessage()], JSON_THROW_ON_ERROR));
        } else {
            // Both exceptions carry fixed text for people, so it is shown without the name of the class.
            $this->components->error((string) __('migration-assistant::commands.rollback_execute.refused', ['cause' => $exception->getMessage()]));
        }

        return self::FAILURE;
    }

    private function exitCode(RollbackExecutionResultData $result): int
    {
        if ($result->rejected || $result->hasFailures()) {
            return self::FAILURE;
        }

        // A dry run changes nothing, so it succeeds; the count still tells the operator what the real run would leave.
        return ! $result->dryRun && ($result->manualInstructions > 0 || $result->stays !== []) ? self::MANUAL_STEPS_REMAIN : self::SUCCESS;
    }

    /** The child re-authorises the actor and re-checks the report; this process only chooses its recorded profiles. */
    private function runDedicated(ImportRollbackReport $report, string $sessionIdentifier): int
    {
        $plan = data_get($report->provenance, 'write_plan');
        $names = [data_get($plan, 'logical_connection'), data_get($plan, 'reader_connection'), data_get($plan, 'writer_connection')];
        if (data_get($plan, 'execution_mode') !== 'dedicated-process' || array_filter($names, is_string(...)) !== $names) {
            $this->components->error((string) __('migration-assistant::commands.rollback_execute.not_dedicated'));

            return self::FAILURE;
        }

        // The resolved UUID, never the operator's text, so the child cannot read the identifier as an option.
        $session = $report->importSession;
        if (! $session instanceof ImportSession) {
            $this->components->error((string) __('migration-assistant::commands.rollback_execute.not_found', ['session' => $sessionIdentifier]));

            return self::FAILURE;
        }

        $arguments = ['migration-assistant:rollback-execute', (string) $session->uuid, '--no-interaction'];
        $actor = $this->option('actor');
        if (is_string($actor) && $actor !== '') {
            $arguments[] = '--actor=' . $actor;
        }

        foreach (['dry-run', 'force', 'json'] as $flag) {
            if ((bool) $this->option($flag)) {
                $arguments[] = '--' . $flag;
            }
        }

        [$inspector, $reader, $writer] = $names;
        $run = fn (string ...$more): int => resolve(RunDedicatedImportProcessAction::class)->handle($inspector, $reader, $writer, [...$arguments, ...array_values($more)], function (string $type, string $buffer): void {
            $type === Process::ERR ? $this->getOutput()->getErrorStyle()->write($buffer) : $this->getOutput()->write($buffer);
        });
        try {
            if (! $this->mustAsk()) {
                return $run();
            }

            // The child cannot ask, so it shows what it would do and this process asks.
            $exit = $run('--dry-run');
            if ($exit !== self::SUCCESS) {
                return $exit;
            }

            return $this->isConfirmed() ? $run('--force') : self::FAILURE;
        } catch (ImportRefusedException $importRefusedException) {
            $this->components->error((string) __('migration-assistant::commands.rollback_execute.dedicated_refused', ['cause' => SafeFailureCause::describe($importRefusedException)]));

            return self::FAILURE;
        }
    }

    private function findRollbackReport(string $sessionIdentifier): ?ImportRollbackReport
    {
        return ImportRollbackReport::query()
            ->whereHas('importSession', static function (Builder $query) use ($sessionIdentifier): void {
                $query
                    ->where('uuid', $sessionIdentifier)
                    ->orWhere((new ImportSession)->getKeyName(), is_numeric($sessionIdentifier) ? (int) $sessionIdentifier : 0);
            })
            ->latest('id')
            ->first();
    }

    private function findSession(string $sessionIdentifier): ?ImportSession
    {
        return ImportSession::query()
            ->where('uuid', $sessionIdentifier)
            ->orWhere((new ImportSession)->getKeyName(), is_numeric($sessionIdentifier) ? (int) $sessionIdentifier : 0)
            ->first();
    }

    private function stringArgument(string $name): string
    {
        $value = $this->argument($name);

        return is_string($value) || is_int($value) || is_float($value)
            ? (string) $value
            : '';
    }

    private function actor(): ?Authenticatable
    {
        $actorId = $this->option('actor');

        if (! is_numeric($actorId)) {
            return null;
        }

        $actor = Auth::guard()->getProvider()->retrieveById((int) $actorId);

        return $actor instanceof Authenticatable ? $actor : null;
    }
}
