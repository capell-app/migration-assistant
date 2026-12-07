<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages;

use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Override;

class ListImportSessions extends ListRecords
{
    /** @return class-string<ImportSessionResource> */
    #[Override]
    public static function getResource(): string
    {
        return ImportSessionResource::class;
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('migration-assistant::imports.history.title');
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('migration-assistant::imports.history.description');
    }

    #[Override]
    public function getSubNavigation(): array
    {
        return ImportSessionResource::getSubNavigation();
    }

    /**
     * Failed imports are the only ones that need someone to act. Queued and running imports are finished by the
     * queue, so they have a tab but no count.
     *
     * @return array<string, Tab>
     */
    #[Override]
    public function getTabs(): array
    {
        $failed = static::getResource()::getEloquentQuery()
            ->reorder()
            ->where('status', ImportSessionStatus::Failed)
            ->count();

        return [
            'all' => Tab::make(__('migration-assistant::imports.history.tabs.all')),
            'in_progress' => Tab::make(__('migration-assistant::imports.history.tabs.in_progress'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [ImportSessionStatus::Queued, ImportSessionStatus::Running])),
            'failed' => Tab::make(__('migration-assistant::imports.enums.import_session_status.failed'))
                ->badge($failed ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', ImportSessionStatus::Failed)),
        ];
    }

    #[Override]
    protected function getActions(): array
    {
        return [];
    }
}
