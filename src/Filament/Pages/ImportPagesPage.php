<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Filament\Pages;

use BackedEnum;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\MigrationAssistant\Actions\Imports\ActorCanStartPageImportAction;
use Capell\MigrationAssistant\Actions\Imports\AdvancePageImportToValidationAction;
use Capell\MigrationAssistant\Actions\Imports\BindMigrationArchiveUploadAction;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Actions\Imports\DispatchPageImportAction;
use Capell\MigrationAssistant\Actions\Imports\RefreshPageImportStatusAction;
use Capell\MigrationAssistant\Actions\Imports\ResolvePageImportSessionAction;
use Capell\MigrationAssistant\Actions\Imports\StartPageImportAction;
use Capell\MigrationAssistant\Data\ImportDestinationData;
use Capell\MigrationAssistant\Data\Imports\PageImportDecisionData;
use Capell\MigrationAssistant\Data\Imports\PageImportStatusData;
use Capell\MigrationAssistant\Data\Imports\PageImportWizardStateData;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Models\ImportSession;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;
use Override;
use RuntimeException;
use Throwable;

class ImportPagesPage extends Page implements HasForms
{
    use HasCapellPageShield {
        canAccess as rolesAllowThisPage;
    }
    use InteractsWithForms;

    public const string STEP_UPLOAD = 'upload';

    public const string STEP_REVIEW = 'review';

    public const string STEP_RESOLVE = 'resolve';

    public const string STEP_VALIDATE = 'validate';

    public const string STEP_EXECUTING = 'executing';

    public const string STEP_COMPLETED = 'completed';

    public const string STEP_FAILED = 'failed';

    /**
     * @deprecated Use STEP_EXECUTING. Retained for backwards compatibility.
     */
    public const string STEP_DISPATCHED = self::STEP_EXECUTING;

    /** @var array<string, mixed> */
    public array $data = [];

    public string $step = self::STEP_UPLOAD;

    public ?string $sessionStatus = null;

    /** @var array<string, mixed> */
    public array $resultSummary = [];

    public ?string $failureReason = null;

    public ?int $targetId = null;

    public ?string $targetUrl = null;

    /** @var list<array<string, mixed>> */
    public array $reviewRows = [];

    /** @var array<string, array{action: string, notes?: string}> */
    public array $pageDecisions = [];

    /** @var list<array<string, mixed>> */
    public array $resolveRows = [];

    /** @var array<string, array{action: string, target_id?: int|string|null, notes?: string}> */
    public array $relationDecisions = [];

    #[Locked]
    public ?int $sessionId = null;

    /** @var array<string, mixed> */
    public array $validationSummary = [];

    public string $confirmation = '';

    public string $confirmationExpected = '';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ArrowDownTray;

    protected static ?string $slug = 'migration-assistant/recovery-center/import-pages';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    protected string $view = 'migration-assistant::pages.import-pages';

    /**
     * The page permission alone would let an actor upload and parse packages they can never import.
     */
    #[Override]
    public static function canAccess(): bool
    {
        return static::rolesAllowThisPage() && ActorCanStartPageImportAction::run(auth()->user());
    }

    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::exchanger.import_pages');
    }

    /** @return array<NavigationItem> */
    #[Override]
    public function getSubNavigation(): array
    {
        return ImportSessionResource::getSubNavigation();
    }

    public function mount(): void
    {
        $this->getSchema('form')?->fill();
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::exchanger.import_pages');
    }

    public function form(Schema $configurator): Schema
    {
        return $configurator
            ->statePath('data')
            ->components([
                Section::make(__('capell-admin::exchanger.upload_package'))
                    ->description(fn (): string => DescribeImportDestinationAction::keepsImportsApart()
                        ? (string) __('capell-admin::exchanger.upload_package_description')
                        : (string) __('migration-assistant::imports.destination.upload_description'))
                    ->schema([
                        FileUpload::make('archive')
                            ->label(__('capell-admin::exchanger.package_archive'))
                            ->disk(BindMigrationArchiveUploadAction::diskName())
                            ->directory(BindMigrationArchiveUploadAction::STAGING_DIRECTORY)
                            ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed'])
                            ->maxSize(BindMigrationArchiveUploadAction::maximumUploadKilobytes())
                            ->required()
                            ->storeFileNamesIn('archive_filename'),
                        TextInput::make('workspace_name')
                            ->label(fn (): string => DescribeImportDestinationAction::keepsImportsApart()
                                ? (string) __('capell-admin::exchanger.workspace_name')
                                : (string) __('migration-assistant::imports.destination.import_name'))
                            ->helperText(fn (): string => DescribeImportDestinationAction::keepsImportsApart()
                                ? (string) __('capell-admin::exchanger.workspace_name_help')
                                : (string) __('migration-assistant::imports.destination.import_name_help'))
                            ->maxLength(120)
                            ->required(),
                        TextInput::make('note')
                            ->label(__('capell-admin::exchanger.note'))
                            ->maxLength(255),
                    ]),
            ]);
    }

    /**
     * Legacy single-shot handler, retained for backwards compatibility. New
     * wizard uses {@see parseAndAdvance()} + {@see dispatchImport()}.
     */
    public function import(): void
    {
        $this->parseAndAdvance();

        if ($this->step !== self::STEP_REVIEW) {
            return;
        }

        $this->advanceToResolve();
    }

    public function parseAndAdvance(): void
    {
        // Reading the form state runs the upload field's rules (size, type) and moves a browser upload
        // from Livewire's temporary storage into the staging directory the binder accepts.
        $form = $this->getSchema('form');
        throw_unless($form instanceof Schema, RuntimeException::class, 'The import form is not available.');
        $state = $form->getState();

        try {
            $this->applyWizardState($this->startImport(BindMigrationArchiveUploadAction::run($state)));
        } catch (Throwable $throwable) {
            if ($throwable->getMessage() === $this->uploadRequiredError()) {
                Notification::make()->danger()->title(__('capell-admin::exchanger.upload_required'))->send();

                return;
            }

            if ($throwable->getMessage() === BindMigrationArchiveUploadAction::ERROR_UPLOAD_TOO_LARGE) {
                Notification::make()
                    ->danger()
                    ->title(__('capell-admin::exchanger.import_failed'))
                    ->body(__('migration-assistant::imports.upload_too_large', ['size' => BindMigrationArchiveUploadAction::maximumUploadMegabytes()]))
                    ->send();

                return;
            }

            Notification::make()
                ->danger()
                ->title(__('capell-admin::exchanger.import_failed'))
                ->body($throwable->getMessage())
                ->send();
        }
    }

    /**
     * Move from review → resolve. Skips straight past resolve when the
     * resolution map is trivial (no rows surfaced at all).
     */
    public function advanceToResolve(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        try {
            $this->applyWizardState(
                AdvancePageImportToValidationAction::run($this->decisionData(), false),
            );
        } catch (Throwable $throwable) {
            Notification::make()
                ->danger()
                ->title(__('capell-admin::exchanger.import_failed'))
                ->body($throwable->getMessage())
                ->send();
        }
    }

    public function backToReview(): void
    {
        $this->step = self::STEP_REVIEW;
    }

    public function backToResolve(): void
    {
        if ($this->decisionData()->shouldSkipResolveStep()) {
            $this->step = self::STEP_REVIEW;

            return;
        }

        $this->step = self::STEP_RESOLVE;
    }

    /**
     * Re-run the resolver outputs against decisions, persist the dry-run
     * summary + sanitized decisions, and land on the Validate step.
     */
    public function advanceToValidate(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        try {
            $this->applyWizardState(
                AdvancePageImportToValidationAction::run($this->decisionData(), true),
            );
        } catch (Throwable $throwable) {
            Notification::make()
                ->danger()
                ->title(__('capell-admin::exchanger.import_failed'))
                ->body($throwable->getMessage())
                ->send();
        }
    }

    public function dispatchImport(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        if ($this->step !== self::STEP_VALIDATE) {
            $this->advanceToValidate();

            if ($this->step !== self::STEP_VALIDATE) {
                return;
            }
        }

        $this->applyStatus(
            DispatchPageImportAction::run(
                sessionId: $this->sessionId,
                validationSummary: $this->validationSummary,
                confirmation: $this->confirmation,
                confirmationExpected: $this->confirmationExpected,
            ),
        );
    }

    /**
     * Poll callback for the executing step. Re-reads the session and flips
     * the wizard to the terminal step once the job finishes.
     */
    public function refreshStatus(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        if ($this->step !== self::STEP_EXECUTING) {
            return;
        }

        $this->applyStatus(
            RefreshPageImportStatusAction::run($this->sessionId, $this->targetId),
        );
    }

    public function getProgressPercent(): int
    {
        return match ($this->sessionStatus) {
            ImportSessionStatus::Queued->value => 5,
            ImportSessionStatus::Running->value => 50,
            ImportSessionStatus::Completed->value, ImportSessionStatus::Failed->value => 100,
            default => 0,
        };
    }

    public function getTargetWorkspaceUrl(): ?string
    {
        return $this->targetUrl;
    }

    /** Whether this import waits apart from the site. One that does not reaches visitors as soon as it has run. */
    public function goesApart(): bool
    {
        $session = $this->importSession();

        return $session instanceof ImportSession
            ? $session->targetContextId() !== null
            : DescribeImportDestinationAction::keepsImportsApart();
    }

    public function importDestination(): ?ImportDestinationData
    {
        $session = $this->importSession();

        return $session instanceof ImportSession ? DescribeImportDestinationAction::run($session) : null;
    }

    public function confirmationMatches(): bool
    {
        if ($this->confirmationExpected === '') {
            return true;
        }

        return mb_strtolower(trim($this->confirmation)) === mb_strtolower(trim($this->confirmationExpected));
    }

    public function hasUpdateExistingRelationDecision(): bool
    {
        return array_any($this->relationDecisions, fn (array $decision): bool => $decision['action'] === 'update_existing');
    }

    public function backToUpload(): void
    {
        $this->step = self::STEP_UPLOAD;
        $this->reviewRows = [];
        $this->pageDecisions = [];
        $this->resolveRows = [];
        $this->relationDecisions = [];
        $this->validationSummary = [];
        $this->confirmation = '';
        $this->confirmationExpected = '';
        $this->sessionId = null;
        $this->sessionStatus = null;
        $this->resultSummary = [];
        $this->failureReason = null;
        $this->targetId = null;
        $this->targetUrl = null;
    }

    public function canUpdateSharedRelations(): bool
    {
        return CapellAbility::allows(MigrationAssistantPermission::PageImportUpdateSharedRelations->value);
    }

    /**
     * Gate hook for the downstream workspace "publish live" step that
     * happens after the import lands in the draft workspace. The check
     * lives here (rather than on ExecuteImportPlanJob) because the job
     * only stages rows into a workspace — promoting that workspace to
     * live is a separate editorial action, and this helper is what the
     * "auto-publish" flow (when it arrives in a later phase) must call
     * before it hands off to the workspace Publisher.
     */
    public function canPublishLive(): bool
    {
        return CapellAbility::allows(MigrationAssistantPermission::PageImportPublishLive->value);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function startImport(array $data): PageImportWizardStateData
    {
        return StartPageImportAction::run($data);
    }

    protected function uploadRequiredError(): string
    {
        return StartPageImportAction::ERROR_UPLOAD_REQUIRED;
    }

    private function importSession(): ?ImportSession
    {
        return $this->sessionId === null ? null : ResolvePageImportSessionAction::run($this->sessionId);
    }

    private function decisionData(): PageImportDecisionData
    {
        return new PageImportDecisionData(
            sessionId: $this->sessionId,
            reviewRows: $this->reviewRows,
            pageDecisions: $this->pageDecisions,
            resolveRows: $this->resolveRows,
            relationDecisions: $this->relationDecisions,
            canUpdateSharedRelations: $this->canUpdateSharedRelations(),
        );
    }

    private function applyWizardState(PageImportWizardStateData $state): void
    {
        $this->step = $state->step;
        $this->sessionId = $state->sessionId;
        $this->reviewRows = $state->reviewRows;
        $this->pageDecisions = $state->pageDecisions;
        $this->resolveRows = $state->resolveRows;
        $this->relationDecisions = $state->relationDecisions;
        $this->validationSummary = $state->validationSummary;

        if ($state->confirmationExpected !== '') {
            $this->confirmationExpected = $state->confirmationExpected;
            $this->confirmation = '';
        }

        $this->sendWizardNotice($state);
    }

    private function applyStatus(PageImportStatusData $status): void
    {
        $this->step = $status->step;
        $this->sessionStatus = $status->sessionStatus;
        $this->resultSummary = $status->resultSummary;
        $this->failureReason = $status->failureReason;
        $this->targetId = $status->targetId;
        $this->targetUrl = $status->targetUrl;

        $this->sendStatusNotice($status);
    }

    private function sendWizardNotice(PageImportWizardStateData $state): void
    {
        if ($state->notice === PageImportWizardStateData::NOTICE_UNRESOLVED_REFERENCES) {
            Notification::make()
                ->warning()
                ->title(__('capell-admin::exchanger.unresolved_references'))
                ->body(trans_choice('capell-admin::exchanger.unresolved_references_body', $state->noticeCount ?? 0, ['count' => $state->noticeCount ?? 0]))
                ->send();
        }

        if ($state->notice === PageImportWizardStateData::NOTICE_BLOCKED_BY_WORKSPACE_CONFLICT) {
            Notification::make()
                ->danger()
                ->title(__('capell-admin::exchanger.blocked_by_workspace_conflict'))
                ->body(__('capell-admin::exchanger.blocked_by_workspace_conflict_body'))
                ->send();
        }

        if ($state->notice === PageImportWizardStateData::NOTICE_BLOCKED_PENDING_DECISIONS) {
            Notification::make()
                ->danger()
                ->title(__('capell-admin::exchanger.blocked_pending_decisions'))
                ->send();
        }
    }

    private function sendStatusNotice(PageImportStatusData $status): void
    {
        if ($status->notice === PageImportStatusData::NOTICE_SUMMARY_BLOCKING_ERRORS) {
            Notification::make()
                ->danger()
                ->title(__('capell-admin::exchanger.summary_blocking_errors'))
                ->body($status->noticeBody ?? '')
                ->send();
        }

        if ($status->notice === PageImportStatusData::NOTICE_CONFIRMATION_MISMATCH) {
            Notification::make()
                ->danger()
                ->title(__('capell-admin::exchanger.confirmation_mismatch'))
                ->send();
        }

        if ($status->notice === PageImportStatusData::NOTICE_IMPORT_QUEUED) {
            Notification::make()
                ->success()
                ->title(__('capell-admin::exchanger.import_queued'))
                ->body(__('capell-admin::exchanger.import_queued_body'))
                ->send();
        }
    }
}
