<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Filament\Resources\ImportSessions;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\MigrationAssistant\Contracts\ImportSessionSubNavigationExtender;
use Capell\MigrationAssistant\Filament\Pages\ImportPagesPage;
use Capell\MigrationAssistant\Filament\Pages\ImportSitesPage;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages\ListImportSessions;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Pages\ViewImportSession;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\Tables\ImportSessionsTable;
use Capell\MigrationAssistant\Models\ImportSession;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Override;

class ImportSessionResource extends Resource
{
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static ?string $slug = 'migration-assistant/import-sessions';

    protected static ?string $model = ImportSession::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ArrowPath;

    protected static ?string $recordTitleAttribute = 'uuid';

    /** Import job records stay out of the admin-wide search so they cannot bury content. */
    protected static bool $isGloballySearchable = false;

    /** Import history and the two import wizards show as tabs above the content, keeping the table full width. */
    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    protected static string $tableConfigurator = ImportSessionsTable::class;

    public static function shouldRegisterWithPanel(): bool
    {
        return class_exists(ImportSession::class);
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    #[Override]
    public static function getRecordTitle(?Model $record): ?string
    {
        return $record instanceof ImportSession ? self::titleOf($record) : null;
    }

    /** "Import of pages.zip": what a person can recognise, never the reference number. */
    public static function titleOf(ImportSession $record): string
    {
        foreach ([$record->source_filename, $record->source_environment, $record->target_label] as $name) {
            if (is_string($name) && trim($name) !== '') {
                return (string) __('migration-assistant::rollback.title', ['name' => $name]);
            }
        }

        return (string) __('capell-admin::exchanger.import_session');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('migration-assistant::imports.history.title');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    /** @return array{section: string, about: string} how Capell's Settings screen lists this screen */
    public static function settingsScreen(): array
    {
        return ['section' => 'running_the_site', 'about' => (string) __('migration-assistant::imports.settings_screen_about')];
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('migration-assistant::imports.history.title');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::exchanger.import_session');
    }

    #[Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[Override]
    public static function canAccess(): bool
    {
        return static::shouldRegisterWithPanel() && parent::canAccess();
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function getSubNavigation(): array
    {
        $items = [
            NavigationItem::make()
                ->label(__('migration-assistant::imports.history.tab'))
                ->icon(Heroicon::OutlinedClock)
                ->url(static::getUrl())
                ->isActiveWhen(fn (): bool => request()->routeIs(static::getRouteBaseName() . '.*')),
        ];

        foreach (app()->tagged(ImportSessionSubNavigationExtender::TAG) as $extender) {
            /** @var ImportSessionSubNavigationExtender $extender */
            $items = array_merge($items, $extender->getItems());
        }

        if (Route::has(ImportPagesPage::getRouteName())) {
            $items[] = NavigationItem::make()
                ->label(__('capell-admin::exchanger.import_pages'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->url(ImportPagesPage::getUrl())
                ->isActiveWhen(fn (): bool => request()->is('*/recovery-center/import-pages*'));
        }

        if (Route::has(ImportSitesPage::getRouteName())) {
            $items[] = NavigationItem::make()
                ->label(__('capell-admin::exchanger.import_sites'))
                ->icon(Heroicon::OutlinedGlobeAlt)
                ->url(ImportSitesPage::getUrl())
                ->isActiveWhen(fn (): bool => request()->is('*/recovery-center/import-sites*'));
        }

        return $items;
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListImportSessions::route('/'),
            'view' => ViewImportSession::route('/{record}'),
        ];
    }
}
