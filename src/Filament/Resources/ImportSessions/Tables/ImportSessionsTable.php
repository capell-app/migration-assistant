<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Filament\Resources\ImportSessions\Tables;

use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\MigrationAssistant\Actions\BuildImportRecoveryStatusAction;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportResultAction;
use Capell\MigrationAssistant\Actions\ReclaimStaleImportSessionsAction;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Pages\ImportPagesPage;
use Capell\MigrationAssistant\Filament\Pages\ImportSitesPage;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Schemas\ImportSessionInfolist;
use Capell\MigrationAssistant\Models\ImportSession;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User;

class ImportSessionsTable implements TableConfigurator
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            // The status says whether an import was undone, which its report knows.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('rollbackReports'))
            ->columns(static::getTableColumns())
            ->headerActions([
                Action::make('recover_stale_imports')
                    ->label(function (): string {
                        $status = BuildImportRecoveryStatusAction::run();

                        return (string) __('migration-assistant::recovery.imports_action', [
                            'count' => $status->staleCount,
                            'age' => $status->oldestAgeMinutes ?? 0,
                        ]);
                    })
                    ->visible(fn (): bool => BuildImportRecoveryStatusAction::run()->staleCount > 0)
                    ->authorize(fn (): bool => auth()->user()?->can('viewAny', ImportSession::class) === true)
                    ->requiresConfirmation()
                    ->action(function (): void {
                        $count = ReclaimStaleImportSessionsAction::run();
                        Notification::make()->title(__('migration-assistant::recovery.imports_recovered', ['count' => $count]))->success()->send();
                    }),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->label(__('capell-admin::exchanger.kind'))
                    ->options(ImportSessionKind::class),
                SelectFilter::make('status')
                    ->label(__('capell-admin::exchanger.status'))
                    ->options(ImportSessionStatus::class),
                SelectFilter::make('user_id')
                    ->label(__('capell-admin::exchanger.user'))
                    ->options(fn (): array => User::query()
                        ->whereIn('id', ImportSession::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))
                        ->pluck('name', 'id')
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading(__('migration-assistant::imports.history.empty_heading'))
            ->emptyStateDescription(__('migration-assistant::imports.empty_state_description'))
            ->emptyStateIcon('heroicon-o-arrow-down-tray')
            ->emptyStateActions([
                Action::make('start_page_import')
                    ->label(__('migration-assistant::imports.empty_state_page_import'))
                    ->url(ImportPagesPage::getUrl()),
                Action::make('start_site_import')
                    ->label(__('migration-assistant::imports.empty_state_site_import'))
                    ->color('gray')
                    ->url(ImportSitesPage::getUrl()),
            ]);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function getTableColumns(): array
    {
        return [
            DateColumn::make('created_at')
                ->label(__('migration-assistant::imports.history.columns.started'))
                ->toggleable(isToggledHiddenByDefault: false),
            TextColumn::make('kind')
                ->label(__('migration-assistant::imports.history.columns.type'))
                ->sortable(),
            TextColumn::make('source')
                ->label(__('migration-assistant::imports.history.columns.source'))
                ->state(fn (ImportSession $record): ?string => static::sourceFor($record))
                ->placeholder(__('migration-assistant::imports.history.source_not_recorded'))
                ->wrap(),
            TextColumn::make('status')
                ->label(__('capell-admin::exchanger.status'))
                ->badge()
                ->sortable()
                ->formatStateUsing(fn (ImportSessionStatus $state, ImportSession $record): string => ImportSessionInfolist::statusLabel($record))
                ->color(fn (ImportSessionStatus $state, ImportSession $record): string => ImportSessionInfolist::statusColor($record)),
            TextColumn::make('result_summary')
                ->label(__('migration-assistant::imports.history.columns.result'))
                ->state(fn (ImportSession $record): ?string => DescribeImportResultAction::run($record->result_summary))
                ->placeholder(fn (ImportSession $record): string => $record->status === ImportSessionStatus::Failed
                    ? (string) __('migration-assistant::imports.history.failed_before_import')
                    : (string) __('migration-assistant::imports.history.not_run'))
                ->color(fn (ImportSession $record): ?string => static::importedNothing($record) ? 'gray' : null)
                ->tooltip(fn (ImportSession $record): ?string => static::importedNothing($record)
                    ? (string) __('migration-assistant::imports.history.nothing_hint')
                    : null)
                ->wrap(),
            TextColumn::make('user.name')
                ->label(__('migration-assistant::imports.history.columns.started_by'))
                ->placeholder('—')
                ->toggleable(),
            DateColumn::make('executed_at')
                ->label(__('migration-assistant::imports.history.columns.finished'))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('uuid')
                ->label(__('migration-assistant::imports.history.columns.reference'))
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    /** The uploaded file's name, else the environment or site it came from. */
    protected static function sourceFor(ImportSession $record): ?string
    {
        foreach ([$record->source_filename, $record->source_environment, $record->target_label] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return null;
    }

    protected static function importedNothing(ImportSession $record): bool
    {
        return DescribeImportResultAction::importedNothing($record->result_summary);
    }
}
