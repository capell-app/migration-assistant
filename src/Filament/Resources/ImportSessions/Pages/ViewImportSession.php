<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages;

use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Page;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\MigrationAssistant\Actions\CancelImportSessionAction;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\RetryImportSessionAction;
use Capell\MigrationAssistant\Actions\SetImportLegalHoldAction;
use Capell\MigrationAssistant\Data\RollbackExecutionResultData;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Schemas\ImportSessionInfolist;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportChangedPages;
use Capell\MigrationAssistant\Support\ImportUndoState;
use Capell\MigrationAssistant\Support\RollbackWording;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Locked;
use Override;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * @property-read ImportSession $record
 */
class ViewImportSession extends ViewRecord
{
    /** About 25 queries a page; beyond this the web request may not finish, and one transaction keeps nothing. */
    public const int RECORDS_UNDONE_HERE = 5000;

    /** A long import can keep hundreds of pages; the window names the first ones and counts the rest. */
    private const int NAMED_PAGES = 10;

    /** @var list<array{heading: string, lines: list<string|array{text: string, url: ?string}>}> what undoing this import would do, worked out once when the window opens */
    #[Locked]
    public array $undoPlan = [];

    /** @return class-string<ImportSessionResource> */
    #[Override]
    public static function getResource(): string
    {
        return ImportSessionResource::class;
    }

    #[Override]
    public function infolist(Schema $schema): Schema
    {
        return ImportSessionInfolist::configure($schema);
    }

    #[Override]
    public function getTitle(): string
    {
        return ImportSessionResource::titleOf($this->record);
    }

    /** @return array<string|int, string> the list, then this import by name; "View" says nothing more. */
    #[Override]
    public function getBreadcrumbs(): array
    {
        return [
            ImportSessionResource::getUrl() => ImportSessionResource::getPluralModelLabel(),
            $this->getTitle(),
        ];
    }

    #[Override]
    public function getSubheading(): string
    {
        $date = DisplayDate::dateTime($this->record->executed_at ?? $this->record->created_at);
        $name = $this->record->user?->getAttribute('name');

        return is_string($name) && $name !== '' ? (string) __('migration-assistant::rollback.title_by', ['date' => $date, 'name' => $name]) : $date;
    }

    #[Override]
    public function getSubNavigation(): array
    {
        return ImportSessionResource::getSubNavigation();
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            $this->retryAction(),
            $this->cancelAction(),
            $this->undoAction('undoImport', again: false),
            ActionGroup::make([
                $this->undoAction('undoRest', again: true),
                $this->downloadArchiveAction(),
                $this->legalHoldAction(),
            ])
                ->label(__('migration-assistant::rollback.more'))
                ->icon('heroicon-m-ellipsis-horizontal')
                ->color('gray')
                ->button(),
        ];
    }

    private function legalHoldAction(): Action
    {
        return Action::make('legalHold')
            ->label(fn (): string => $this->record->legal_hold
                ? (string) __('migration-assistant::retention.release')
                : (string) __('migration-assistant::retention.hold'))
            ->icon('heroicon-o-archive-box')
            ->requiresConfirmation()
            ->modalDescription(fn (): string => $this->record->legal_hold
                ? (string) __('migration-assistant::retention.release_about')
                : (string) __('migration-assistant::retention.hold_about'))
            ->visible(fn (): bool => CapellAbility::allows(MigrationAssistantPermission::ImportSessionLegalHold->value))
            ->action(function (): void {
                SetImportLegalHoldAction::run($this->record, ! $this->record->legal_hold);
                $this->record->refresh();
            });
    }

    private function downloadArchiveAction(): Action
    {
        return Action::make('downloadArchive')
            ->label(__('capell-admin::exchanger.download_archive'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (): bool => $this->archiveExists($this->record))
            ->action(function (): StreamedResponse {
                $session = $this->record;
                $disk = $this->archiveDiskName();
                $filename = $session->source_filename ?? basename((string) $session->source_package_path);

                /** @var StreamedResponse $response */
                $response = Storage::disk($disk)->download((string) $session->source_package_path, $filename);

                return $response;
            });
    }

    private function cancelAction(): Action
    {
        return Action::make('cancelSession')
            ->label(__('capell-admin::exchanger.cancel_session'))
            ->icon('heroicon-o-x-circle')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::exchanger.cancel_session_confirm_title'))
            ->modalDescription(__('capell-admin::exchanger.cancel_session_confirm_body'))
            ->visible(fn (): bool => (CapellAbility::allows(MigrationAssistantPermission::ImportSessionCancel->value))
                && CancelImportSessionAction::isCancellable($this->record))
            ->action(function (): void {
                try {
                    CancelImportSessionAction::run($this->record);
                } catch (RuntimeException $runtimeException) {
                    Notification::make()
                        ->danger()
                        ->title(__('capell-admin::exchanger.cancel_failed'))
                        ->body(FailureReason::of($runtimeException)->toHtml())
                        ->send();

                    return;
                }

                $this->refreshFormData(['status']);
                $this->record->refresh();

                Notification::make()
                    ->success()
                    ->title(__('capell-admin::exchanger.cancel_success'))
                    ->send();
            });
    }

    private function retryAction(): Action
    {
        return Action::make('retrySession')
            ->label(__('capell-admin::exchanger.retry_session'))
            ->icon('heroicon-o-arrow-path')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::exchanger.retry_session_confirm_title'))
            ->modalDescription(__('capell-admin::exchanger.retry_session_confirm_body'))
            ->visible(fn (): bool => (CapellAbility::allows(MigrationAssistantPermission::ImportSessionRetry->value))
                && RetryImportSessionAction::canRetry($this->record))
            ->action(function (): void {
                try {
                    RetryImportSessionAction::run($this->record);
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->danger()
                        ->title(__('capell-admin::exchanger.retry_failed'))
                        ->body(FailureReason::of($throwable)->toHtml())
                        ->send();

                    return;
                }

                $this->record->refresh();

                Notification::make()
                    ->success()
                    ->title(__('capell-admin::exchanger.retry_success'))
                    ->send();
            });
    }

    /** Undoing is offered on the page until it has been done; after that only what is left, under More. */
    private function undoAction(string $name, bool $again): Action
    {
        return Action::make($name)
            ->label(__('migration-assistant::rollback.' . ($again ? 'undo_rest' : 'undo')))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->requiresConfirmation()
            ->modalIconColor('danger')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->modalHeading(__('migration-assistant::rollback.undo_heading'))
            ->modalDescription(__('migration-assistant::rollback.undo_description'))
            ->modalContent(fn (): View => view('migration-assistant::pages.import-undo', ['groups' => $this->undoPlan]))
            ->modalSubmitActionLabel(__('migration-assistant::rollback.undo'))
            // The screen says why in words; a phone has no hover.
            ->disabled(fn (): bool => ! $again && $this->onlyChangedPages())
            // Once the window is open it stays usable, so a second yes gets an answer.
            ->visible(function () use ($again): bool {
                if ($this->undoPlan !== []) {
                    return true;
                }

                $state = ImportUndoState::of($this->record);
                if (! $again && ! $state instanceof ImportUndoState && $this->onlyChangedPages()) {
                    return true;
                }

                return ($again ? $state?->canTryAgain() === true : ! $state instanceof ImportUndoState)
                    && $this->undoableReport() instanceof ImportRollbackReport;
            })
            ->mountUsing(function (Action $action): void {
                $entries = $this->undoableReport()?->provenance['entries'] ?? [];
                if (is_array($entries) && count($entries) > self::RECORDS_UNDONE_HERE) {
                    $actor = auth()->id();
                    $this->sayUndo('warning', 'undo_nothing', [['heading' => (string) __('migration-assistant::rollback.undo_too_large', ['uuid' => $this->record->uuid, 'actor' => is_scalar($actor) ? (string) $actor : '']), 'lines' => []]]);
                    $action->cancel();

                    return;
                }

                $plan = $this->runUndo(dryRun: true);
                if (! $plan instanceof RollbackExecutionResultData) {
                    $action->cancel();

                    return;
                }

                if ($plan->binned === 0 && $plan->restored === 0) {
                    $this->sayUndo('warning', 'undo_nothing', [
                        ['heading' => (string) __('migration-assistant::rollback.undo_nothing_body'), 'lines' => []],
                        ...$this->whatStays($plan),
                    ]);
                    $action->cancel();

                    return;
                }

                $this->undoPlan = [...$this->whatGoes($plan), ...$this->whatStays($plan)];
            })
            ->action(function (): void {
                $result = $this->runUndo(dryRun: false);
                $this->undoPlan = [];
                $this->record->refresh();
                if (! $result instanceof RollbackExecutionResultData) {
                    return;
                }

                $stays = $this->whatStays($result);
                $this->sayUndo(
                    $stays === [] ? 'success' : 'warning',
                    $stays === [] ? 'undo_done' : 'undo_partly',
                    [
                        ['heading' => $result->pagesBinned === 0 && $result->binned > 0
                            ? trans_choice('migration-assistant::rollback.undo_done_only', $result->binned)
                            : trans_choice('migration-assistant::rollback.undo_done_pages', $result->pagesBinned), 'lines' => []],
                        ...$stays,
                    ],
                );
            });
    }

    /** A finished import that made nothing, for somebody who may undo: the button stands there, greyed. */
    private function onlyChangedPages(): bool
    {
        return $this->mayUndo() && ImportChangedPages::isAllOfIt($this->record);
    }

    private function mayUndo(): bool
    {
        return in_array($this->record->status, [ImportSessionStatus::Completed, ImportSessionStatus::Failed], true)
            && resolve(UserAccess::class)->hasPermission(auth()->user(), MigrationAssistantPermission::ImportSessionRollback->value);
    }

    /**
     * The newest report of a finished import, while something in it can still be undone; each newer report holds
     * everything in the ones before. An import that ran with restricted database accounts is undone with the command,
     * which can use those accounts. The right is asked for as the rollback asks for it.
     */
    private function undoableReport(): ?ImportRollbackReport
    {
        if (! $this->mayUndo()) {
            return null;
        }

        // The screen lists these reports anyway.
        $report = $this->record->loadMissing('rollbackReports')->rollbackReports->sortByDesc('id')->first();

        return $report instanceof ImportRollbackReport
            && ! array_key_exists('write_plan', $report->provenance ?? [])
            && ! RetryImportSessionAction::rollbackReportIsResolved($report) ? $report : null;
    }

    /** Null when nothing was changed; the person has been told why. */
    private function runUndo(bool $dryRun): ?RollbackExecutionResultData
    {
        $report = $this->undoableReport();
        if (! $report instanceof ImportRollbackReport) {
            $this->sayUndo('warning', 'undo_nothing', [['heading' => (string) __('migration-assistant::rollback.undo_too_late'), 'lines' => []]]);

            return null;
        }

        try {
            $result = ExecuteImportRollbackAction::run($report, actor: auth()->user(), dryRun: $dryRun);
        } catch (Throwable $throwable) {
            Notification::make()
                ->danger()
                ->persistent()
                ->title(__('migration-assistant::rollback.undo_refused'))
                ->body(FailureReason::of($throwable)->toHtml())
                ->send();

            return null;
        }

        if ($result->rejected) {
            $because = ($result->skipped[0]['reason'] ?? null) === 'unauthorized' ? 'undo_not_allowed' : 'undo_record_damaged';
            $this->sayUndo('danger', 'undo_refused', [['heading' => (string) __('migration-assistant::rollback.' . $because), 'lines' => []]]);

            return null;
        }

        return $result;
    }

    /** @return list<array{heading: string, lines: list<string>}> */
    private function whatGoes(RollbackExecutionResultData $plan): array
    {
        $names = $this->pageNames(array_slice($plan->binnedPageIds, 0, self::NAMED_PAGES));
        $groups = [];
        if ($plan->pagesBinned > 0) {
            $groups[] = [
                'heading' => trans_choice('migration-assistant::rollback.undo_goes', $plan->pagesBinned),
                'lines' => $this->withRest(array_values($names), $plan->pagesBinned),
            ];
        }

        $others = $plan->binned - $plan->pagesBinned;
        if ($others > 0) {
            $groups[] = ['heading' => trans_choice('migration-assistant::rollback.' . ($plan->pagesBinned > 0 ? 'undo_goes_other' : 'undo_goes_only'), $others), 'lines' => []];
        }

        if ($plan->restored > 0) {
            $groups[] = ['heading' => trans_choice('migration-assistant::rollback.undo_restores', $plan->restored), 'lines' => []];
        }

        return $groups;
    }

    /** @return list<array{heading: string, lines: list<string|array{text: string, url: ?string}>}> */
    private function whatStays(RollbackExecutionResultData $result): array
    {
        $groups = [];
        $kept = RollbackWording::keptPages($result);
        if ($kept !== []) {
            $named = array_slice($kept, 0, self::NAMED_PAGES);
            $names = $this->pageNames(array_column($named, 'id'));
            $groups[] = [
                'heading' => trans_choice('migration-assistant::rollback.undo_stays', count($kept)),
                'lines' => $this->withRest(array_map(static fn (array $page): string => (string) __('migration-assistant::rollback.undo_kept_page', ['name' => $names[$page['id']] ?? $page['id'], 'reason' => $page['because']]), $named), count($kept)),
            ];
        }

        $others = RollbackWording::keptOthers($result);
        if ($others !== []) {
            $groups[] = [
                'heading' => trans_choice('migration-assistant::rollback.undo_stays_other', count($others)),
                'lines' => $this->withRest(array_map(fn (array $other): string => (string) __('migration-assistant::rollback.undo_kept_page', ['name' => RollbackWording::nameOf($other['type'], $other['id']), 'reason' => $other['because']]), array_slice($others, 0, self::NAMED_PAGES)), count($others)),
            ];
        }

        $pictures = RollbackWording::keptPictures($result);
        if ($pictures !== null) {
            $groups[] = ['heading' => $pictures, 'lines' => []];
        }

        $changed = ImportChangedPages::group($this->record);
        if ($changed !== null) {
            $groups[] = $changed;
        }

        $staying = RollbackWording::staying($result);
        if ($staying !== null) {
            $groups[] = ['heading' => $staying, 'lines' => RollbackWording::stayingWhere($result)];
        }

        if ($result->manualInstructions > 0) {
            $groups[] = ['heading' => (string) __('migration-assistant::rollback.undo_by_hand'), 'lines' => []];
        }

        if ($result->hasFailures()) {
            $groups[] = ['heading' => (string) __('migration-assistant::commands.rollback_execute.delete_failed'), 'lines' => []];
        }

        return $groups;
    }

    /**
     * @param  list<int|string>  $ids
     * @return array<int|string, string>
     */
    private function pageNames(array $ids): array
    {
        $names = Page::query()->withoutGlobalScopes()->whereKey($ids)->pluck('name', 'id');

        return array_combine($ids, array_map(static function (int|string $id) use ($names): string {
            $name = $names->get($id);

            return is_string($name) && $name !== '' ? $name : (string) $id;
        }, $ids));
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function withRest(array $lines, int $total): array
    {
        $rest = $total - count($lines);

        return $rest > 0 ? [...$lines, trans_choice('migration-assistant::rollback.undo_more', $rest)] : $lines;
    }

    /** @param  list<array{heading: string, lines: list<string|array{text: string, url: ?string}>}>  $groups */
    private function sayUndo(string $status, string $title, array $groups): void
    {
        Notification::make()
            ->status($status)
            ->persistent()
            ->title(__('migration-assistant::rollback.' . $title))
            ->body(view('migration-assistant::pages.import-undo', ['groups' => $groups])->render())
            ->send();
    }

    private function archiveExists(ImportSession $session): bool
    {
        $path = (string) $session->source_package_path;
        if ($path === '') {
            return false;
        }

        return Storage::disk($this->archiveDiskName())->exists($path);
    }

    private function archiveDiskName(): string
    {
        $diskName = config('migration-assistant.disk', 'local');

        return is_string($diskName) ? $diskName : 'local';
    }
}
