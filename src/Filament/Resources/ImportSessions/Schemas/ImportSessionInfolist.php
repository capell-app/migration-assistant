<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Filament\Resources\ImportSessions\Schemas;

use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportResultAction;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportChangedPages;
use Capell\MigrationAssistant\Support\ImportUndoState;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;

class ImportSessionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('migration-assistant::rollback.summary'))
                ->columns(['default' => 1, 'sm' => 3])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('undone')
                        ->label(fn (ImportSession $record): string => (string) __('migration-assistant::rollback.' . (ImportUndoState::of($record)?->partly === true ? 'status_partly' : 'status_undone')))
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->weight(FontWeight::Medium)
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->state(fn (ImportSession $record): ?string => ImportUndoState::of($record)?->sentence())
                        ->belowContent(Action::make('openBin')
                            ->label(__('migration-assistant::rollback.open_bin'))
                            ->icon('heroicon-o-trash')
                            ->url(fn (): string => ListKit::listUrl(PageResource::class, ['trashed' => ['value' => '0']]))
                            ->visible(fn (ImportSession $record): bool => (ImportUndoState::of($record)?->binned() ?? 0) > 0))
                        ->visible(fn (ImportSession $record): bool => ImportUndoState::of($record) instanceof ImportUndoState),
                    ViewEntry::make('kept_pages')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->view('migration-assistant::pages.import-session-kept')
                        ->visible(fn (ImportSession $record): bool => (ImportUndoState::of($record)?->keptGroups() ?? []) !== []),
                    ViewEntry::make('changed_pages')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->view('migration-assistant::pages.import-session-changed')
                        ->visible(fn (ImportSession $record): bool => ImportChangedPages::count($record) > 0),
                    TextEntry::make('status')
                        ->label(__('capell-admin::exchanger.status'))
                        ->badge()
                        ->formatStateUsing(fn (ImportSessionStatus $state, ImportSession $record): string => self::statusLabel($record))
                        ->color(fn (ImportSessionStatus $state, ImportSession $record): string => self::statusColor($record)),
                    TextEntry::make('kind')
                        ->label(__('capell-admin::exchanger.kind'))
                        ->badge()
                        ->color('gray'),
                    TextEntry::make('imported')
                        ->label(__('migration-assistant::imports.history.columns.result'))
                        ->state(fn (ImportSession $record): ?string => DescribeImportResultAction::run($record->result_summary))
                        ->placeholder('—'),
                    TextEntry::make('failure_reason')
                        ->label(__('capell-admin::exchanger.failure_reason'))
                        ->columnSpanFull()
                        ->visible(fn (ImportSession $record): bool => $record->failure_reason !== null),
                    ViewEntry::make('result_destination')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->view('migration-assistant::pages.import-session-destination')
                        // Once undone, the line above says where the pages are.
                        ->visible(fn (ImportSession $record): bool => is_array($record->result_summary) && $record->result_summary !== [] && ! ImportUndoState::of($record) instanceof ImportUndoState),
                    ViewEntry::make('result_notes')
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->view('migration-assistant::pages.import-session-notes')
                        ->visible(fn (ImportSession $record): bool => is_array($record->result_summary) && $record->result_summary !== []),
                ]),
            Section::make(__('migration-assistant::rollback.history'))
                ->columnSpanFull()
                ->schema([
                    ViewEntry::make('timeline')
                        ->hiddenLabel()
                        ->view('migration-assistant::pages.import-session-timeline'),
                ]),
            Section::make(__('migration-assistant::rollback.details'))
                ->description(__('migration-assistant::rollback.details_about'))
                ->collapsible()
                ->collapsed()
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('uuid')->label(__('capell-admin::exchanger.uuid')),
                    Section::make(__('capell-admin::exchanger.result_summary'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            ViewEntry::make('result_summary')
                                ->view('capell-admin::components.exchanger.import-session-result'),
                        ])
                        ->visible(fn (ImportSession $record): bool => is_array($record->result_summary) && $record->result_summary !== []),
                    Section::make(__('capell-admin::exchanger.validation_report'))
                        ->collapsible()
                        ->collapsed()
                        ->columnSpanFull()
                        ->schema([
                            ViewEntry::make('validation_results')
                                ->view('capell-admin::components.exchanger.import-session-validation'),
                        ])
                        ->visible(fn (ImportSession $record): bool => is_array($record->validation_results) && $record->validation_results !== []),
                    Section::make(__('migration-assistant::rollback.reports'))
                        ->collapsible()
                        ->schema([
                            RepeatableEntry::make('rollbackReports')
                                ->hiddenLabel()
                                ->schema([
                                    TextEntry::make('uuid')->label(__('capell-admin::exchanger.uuid')),
                                    TextEntry::make('manual_instructions')->label(__('migration-assistant::rollback.instructions')),
                                    TextEntry::make('provenance_signature')->label(__('migration-assistant::rollback.signature')),
                                    ViewEntry::make('provenance')
                                        ->view('capell-admin::components.exchanger.import-session-json')
                                        ->state(fn (ImportRollbackReport $record): array => [
                                            'payload' => $record->provenance,
                                        ]),
                                ]),
                        ])
                        ->visible(fn (ImportSession $record): bool => $record->rollbackReports->isNotEmpty()),
                    Section::make(__('capell-admin::exchanger.page_decisions'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            ViewEntry::make('page_decisions')
                                ->view('capell-admin::components.exchanger.import-session-json')
                                ->state(fn (ImportSession $record): array => [
                                    'payload' => $record->page_decisions,
                                ]),
                        ]),
                    Section::make(__('capell-admin::exchanger.manifest'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            ViewEntry::make('manifest')
                                ->view('capell-admin::components.exchanger.import-session-json')
                                ->state(fn (ImportSession $record): array => [
                                    'payload' => $record->manifest,
                                ]),
                        ])
                        ->visible(fn (ImportSession $record): bool => is_array($record->manifest) && $record->manifest !== []),
                ]),
        ]);
    }

    public static function statusLabel(ImportSession $record): string
    {
        $state = ImportUndoState::of($record);

        return $state instanceof ImportUndoState
            ? (string) __('migration-assistant::rollback.' . ($state->partly ? 'status_partly' : 'status_undone'))
            : $record->status->getLabel();
    }

    public static function statusColor(ImportSession $record): string
    {
        $state = ImportUndoState::of($record);
        if ($state instanceof ImportUndoState) {
            return $state->partly ? 'warning' : 'gray';
        }

        return match ($record->status) {
            ImportSessionStatus::Completed => 'success',
            ImportSessionStatus::Failed => 'danger',
            ImportSessionStatus::Running, ImportSessionStatus::Queued => 'warning',
            default => 'gray',
        };
    }
}
