<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Console\Commands;

use Capell\MigrationAssistant\Actions\Imports\ActorCanStartPageImportAction;
use Capell\MigrationAssistant\Actions\Imports\AdvancePageImportToValidationAction;
use Capell\MigrationAssistant\Actions\Imports\BindMigrationArchiveUploadAction;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Actions\Imports\DispatchPageImportAction;
use Capell\MigrationAssistant\Actions\Imports\StartPageImportAction;
use Capell\MigrationAssistant\Actions\Imports\StartSiteImportAction;
use Capell\MigrationAssistant\Data\Imports\PageImportDecisionData;
use Capell\MigrationAssistant\Data\Imports\PageImportWizardStateData;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Data\RelationResolveRow;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Jobs\ExecuteImportPlanJob;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Import\MediaIngestService;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\SiteImportService;
use Capell\MigrationAssistant\Support\ImportActor;
use Capell\MigrationAssistant\Support\ImportNotes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Override;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class ImportMigrationAssistantPackageCommand extends Command
{
    protected $signature = 'migration-assistant:import
        {archive : Absolute or relative path to a migration package ZIP}
        {--kind=page-import : Import kind: page-import or site-import}
        {--workspace-name= : Target workspace/site label for the import session}
        {--execute : Queue the import after validation passes}
        {--sync : Run the import job synchronously after validation passes}
        {--actor= : User ID the import runs as; required with --execute or --sync}
        {--update-existing : Overwrite pages that already hold an exported URL; without it they are skipped}
        {--json : Output import data as JSON}';

    protected $description = 'Create, validate, and optionally execute a Migration Assistant import session.';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('migration-assistant::commands.import.description');
    }

    public function handle(): int
    {
        $archivePath = $this->archivePath();

        if ($archivePath === null) {
            $this->components->error((string) __('migration-assistant::commands.import.archive_not_found'));

            return SymfonyCommand::FAILURE;
        }

        if ((int) filesize($archivePath) > BindMigrationArchiveUploadAction::maximumUploadKilobytes() * 1024) {
            $this->components->error((string) __('migration-assistant::commands.import.archive_too_large', ['size' => BindMigrationArchiveUploadAction::maximumUploadMegabytes()]));

            return SymfonyCommand::FAILURE;
        }

        $kind = $this->importKind();

        if (! $kind instanceof ImportSessionKind) {
            $this->components->error((string) __('migration-assistant::commands.import.invalid_kind'));

            return SymfonyCommand::FAILURE;
        }

        // The execution job re-authorises the session's recorded user, so a run that writes needs a named actor
        // who may start imports. A validation-only run may stay unattributed.
        $writes = (bool) $this->option('execute') || (bool) $this->option('sync');
        $actor = $this->actor();
        if ($this->option('actor') !== null && ! $actor instanceof Authenticatable) {
            $this->components->error((string) __('migration-assistant::commands.import.actor_not_found'));

            return SymfonyCommand::FAILURE;
        }

        if ($writes && ! $actor instanceof Authenticatable) {
            $this->components->error((string) __('migration-assistant::commands.import.actor_required'));

            return SymfonyCommand::FAILURE;
        }

        if ($actor instanceof Authenticatable && ! ActorCanStartPageImportAction::run($actor)) {
            $this->components->error((string) __('migration-assistant::commands.import.actor_denied'));

            return SymfonyCommand::FAILURE;
        }

        try {
            return ImportActor::run($actor, fn (): int => $this->import($archivePath, $kind));
        } catch (AuthorizationException $authorizationException) {
            // A refusal is an answer, not a fault: it needs its reason and no stack trace.
            $this->components->error(OutputFormatter::escape($authorizationException->getMessage()));

            return SymfonyCommand::FAILURE;
        }
    }

    private function import(string $archivePath, ImportSessionKind $kind): int
    {
        $storedArchivePath = $this->storeArchive($archivePath);
        $state = BindMigrationArchiveUploadAction::run([
            'archive' => $storedArchivePath,
            'archive_filename' => basename($archivePath),
            'workspace_name' => $this->stringOption('workspace-name') ?? __('capell-admin::exchanger.import_workspace_default_name'),
        ]);

        $startedState = $kind === ImportSessionKind::SiteImport
            ? StartSiteImportAction::run($state)
            : StartPageImportAction::run($state);

        $pageDecisions = $this->defaultPageDecisions($startedState);

        $validatedState = AdvancePageImportToValidationAction::run(
            new PageImportDecisionData(
                sessionId: $startedState->sessionId,
                reviewRows: $startedState->reviewRows,
                pageDecisions: $pageDecisions,
                resolveRows: $startedState->resolveRows,
                relationDecisions: $this->defaultRelationDecisions($startedState),
                canUpdateSharedRelations: false,
            ),
            forceValidation: true,
        );

        $session = $this->session($validatedState->sessionId);
        if (! $session instanceof ImportSession) {
            $this->components->error((string) __('migration-assistant::commands.import.session_not_found'));

            return SymfonyCommand::FAILURE;
        }

        if ($this->hasBlockingValidationErrors($session)) {
            $this->writeSessionResult($session);

            return SymfonyCommand::FAILURE;
        }

        if ((bool) $this->option('sync')) {
            $session->forceFill(['status' => ImportSessionStatus::Queued])->save();
            new ExecuteImportPlanJob($this->sessionId($session))->handle(
                resolve(PackageReader::class),
                resolve(PageImportService::class),
                resolve(MediaIngestService::class),
                resolve(SiteImportService::class),
            );
            $session->refresh();
        } elseif ((bool) $this->option('execute')) {
            $validationResults = $this->validationResults($session);
            $confirmationExpected = $this->confirmationExpected($validationResults);

            DispatchPageImportAction::run(
                $this->sessionId($session),
                $validationResults,
                $confirmationExpected,
                $confirmationExpected,
            );
            $session->refresh();
        }

        $this->writeSessionResult($session);
        $this->writeSkippedExistingPages($startedState);

        return $session->status === ImportSessionStatus::Failed ? SymfonyCommand::FAILURE : SymfonyCommand::SUCCESS;
    }

    private function actor(): ?Authenticatable
    {
        $actorId = $this->option('actor');

        if (! is_string($actorId) || preg_match('/\A[1-9]\d*\z/D', $actorId) !== 1) {
            return null;
        }

        $actor = Auth::guard()->getProvider()->retrieveById((int) $actorId);

        return $actor instanceof Authenticatable ? $actor : null;
    }

    private function hasBlockingValidationErrors(ImportSession $session): bool
    {
        $validationResults = is_array($session->validation_results) ? $session->validation_results : [];
        $blockingErrors = $validationResults['blocking_errors'] ?? [];

        return is_array($blockingErrors) && $blockingErrors !== [];
    }

    private function writeSessionResult(ImportSession $session): void
    {
        // Only a finished import has put its pages somewhere.
        $destination = $session->status === ImportSessionStatus::Completed ? DescribeImportDestinationAction::run($session) : null;
        $result = [
            'id' => $session->getKey(),
            'uuid' => $session->uuid,
            'kind' => $session->kind->value,
            'status' => $session->status->value,
            'source' => $session->source_filename,
            'validation' => $session->validation_results,
            'result' => $session->result_summary,
            'destination' => $destination?->toArray(),
            'failure_reason' => $session->failure_reason,
        ];

        if ((bool) $this->option('json')) {
            $this->output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return;
        }

        $this->components->info((string) __('migration-assistant::commands.import.completed', [
            'session' => $session->uuid,
            'status' => $session->status->value,
        ]));

        if ($destination !== null) {
            $this->components->info(OutputFormatter::escape($destination->message));

            if ($destination->url !== null) {
                $this->line('  ' . OutputFormatter::escape(sprintf('%s: %s', $destination->urlLabel ?? '', $destination->url)));
            }
        } elseif ($session->status !== ImportSessionStatus::Completed && $session->status !== ImportSessionStatus::Failed) {
            $this->components->info((string) ($session->targetContextId() === null
                ? __('migration-assistant::imports.destination.before_live')
                : __('migration-assistant::imports.destination.before_apart')));
        }

        // A finished import says what happened; before that, the preview says what will.
        $notes = $session->result_summary === null
            ? ($this->validationResults($session)['warnings'] ?? [])
            : ImportNotes::from($session->result_summary);
        $problems = $this->validationResults($session)['blocking_errors'] ?? [];

        foreach (is_array($problems) ? array_filter($problems, is_string(...)) : [] as $problem) {
            $this->components->error(OutputFormatter::escape($problem));
        }

        foreach (is_array($notes) ? array_filter($notes, is_string(...)) : [] as $note) {
            $this->components->warn(OutputFormatter::escape($note));
        }

        if ($session->failure_reason !== null) {
            $this->components->error(OutputFormatter::escape($session->failure_reason));
        }
    }

    private function writeSkippedExistingPages(PageImportWizardStateData $state): void
    {
        if ((bool) $this->option('json')) {
            return;
        }

        $inDrafts = [];

        foreach ($state->reviewRows as $row) {
            if (($row['collision_state'] ?? null) === PageReviewRow::COLLISION_URL_WORKSPACE) {
                $name = $row['title'] ?? $row['primary_url'] ?? $row['uuid'] ?? null;
                $inDrafts[] = is_string($name) ? Str::limit(strip_tags($name), 80) : '';
            }
        }

        if ($inDrafts !== []) {
            $this->components->warn((string) __('migration-assistant::commands.import.draft_skipped', ['pages' => implode(', ', $inDrafts)]));
        }

        if ((bool) $this->option('update-existing')) {
            return;
        }

        $existing = count(array_filter(
            $state->reviewRows,
            static fn (array $row): bool => ($row['collision_state'] ?? null) === PageReviewRow::COLLISION_URL_LIVE,
        ));

        if ($existing > 0) {
            $this->components->warn((string) __('migration-assistant::commands.import.existing_skipped', ['count' => $existing]));
        }
    }

    /**
     * @return array<string, array{action: string, notes?: string}>
     */
    private function defaultPageDecisions(PageImportWizardStateData $state): array
    {
        $decisions = $state->pageDecisions;

        // Nobody reviews a console import, so an existing page is only overwritten when asked for.
        $updateExisting = (bool) $this->option('update-existing');

        foreach ($state->reviewRows as $row) {
            $collision = $row['collision_state'] ?? null;

            if ($collision !== PageReviewRow::COLLISION_URL_WORKSPACE && $collision !== PageReviewRow::COLLISION_URL_LIVE) {
                continue;
            }

            $uuid = $row['uuid'] ?? null;

            if (! is_string($uuid) || $uuid === '') {
                continue;
            }

            $decisions[$uuid] = ['action' => $collision === PageReviewRow::COLLISION_URL_LIVE && $updateExisting
                ? PageReviewRow::ACTION_UPDATE
                : PageReviewRow::ACTION_SKIP];
        }

        return $decisions;
    }

    /**
     * @return array<string, array{action: string, target_id?: int|string|null, notes?: string}>
     */
    private function defaultRelationDecisions(PageImportWizardStateData $state): array
    {
        $decisions = $state->relationDecisions;

        foreach ($state->resolveRows as $row) {
            $ref = $row['ref'] ?? null;

            if (! is_string($ref) || $ref === '' || isset($decisions[$ref])) {
                continue;
            }

            $decisions[$ref] = ['action' => RelationResolveRow::ACTION_CLONE_IMPORTED];
        }

        return $decisions;
    }

    private function archivePath(): ?string
    {
        $argument = $this->argument('archive');
        if (! is_string($argument) || $argument === '') {
            return null;
        }

        $path = realpath($argument);

        return is_string($path) && is_file($path) ? $path : null;
    }

    private function importKind(): ?ImportSessionKind
    {
        $kind = $this->stringOption('kind') ?? ImportSessionKind::PageImport->value;

        return ImportSessionKind::tryFrom($kind);
    }

    private function storeArchive(string $archivePath): string
    {
        $storedPath = BindMigrationArchiveUploadAction::STAGING_DIRECTORY . '/' . Str::uuid() . '-' . basename($archivePath);
        $disk = config('migration-assistant.disk', 'local');
        // capell-security-scan: local-stream reads the import archive the command was given as a local file argument
        Storage::disk(is_string($disk) ? $disk : 'local')->put($storedPath, file_get_contents($archivePath) ?: '');

        return $storedPath;
    }

    private function session(?int $sessionId): ?ImportSession
    {
        if ($sessionId === null) {
            return null;
        }

        return ImportSession::query()->find($sessionId);
    }

    private function sessionId(ImportSession $session): int
    {
        $key = $session->getKey();

        if (is_int($key)) {
            return $key;
        }

        return is_string($key) && ctype_digit($key) ? (int) $key : 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function validationResults(ImportSession $session): array
    {
        $validationResults = $session->validation_results;

        if (! is_array($validationResults)) {
            return [];
        }

        $normalizedResults = [];

        foreach ($validationResults as $key => $value) {
            if (is_string($key)) {
                $normalizedResults[$key] = $value;
            }
        }

        return $normalizedResults;
    }

    /**
     * @param  array<string, mixed>  $validationResults
     */
    private function confirmationExpected(array $validationResults): string
    {
        $confirmationExpected = $validationResults['confirmation_expected'] ?? '';

        return is_string($confirmationExpected) ? $confirmationExpected : '';
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
