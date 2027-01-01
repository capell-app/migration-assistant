<div class="space-y-3">
    @if (\Capell\MigrationAssistant\Support\ImportChangedPages::isAllOfIt($getRecord()))
        <p class="text-sm font-medium">{{ __('migration-assistant::rollback.only_changed') }}</p>
    @endif

    @include('migration-assistant::pages.import-undo', ['groups' => array_values(array_filter([\Capell\MigrationAssistant\Support\ImportChangedPages::group($getRecord())]))])
</div>
