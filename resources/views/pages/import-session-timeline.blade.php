@php
    use Capell\Core\Support\Dates\DisplayDate;
    use Capell\MigrationAssistant\Support\ImportUndoState;

    $record = $getRecord();
    $undone = ImportUndoState::of($record);
    $steps = array_values(array_filter([
        ['label' => __('migration-assistant::rollback.step_started'), 'at' => $record->created_at],
        $record->validated_at === null ? null : ['label' => __('migration-assistant::rollback.step_checked'), 'at' => $record->validated_at],
        $record->executed_at === null ? null : ['label' => __('migration-assistant::rollback.step_imported'), 'at' => $record->executed_at],
        $undone === null ? null : ['label' => __('migration-assistant::rollback.' . ($undone->partly ? 'status_partly' : 'status_undone')), 'at' => $undone->at],
        $record->executed_at !== null || $record->status->isTerminal() ? null : ['label' => __('migration-assistant::rollback.step_to_import'), 'at' => null],
    ]));
@endphp

<ol class="space-y-3 text-sm">
    @foreach ($steps as $step)
        <li class="flex flex-wrap items-baseline justify-between gap-x-4">
            <span
                class="font-medium text-gray-950 dark:text-white"
                >{{ $step['label'] }}</span
            >
            <span class="text-gray-500 dark:text-gray-400">
                {{ $step['at'] === null ? __('migration-assistant::rollback.step_to_come') : DisplayDate::dateTime($step['at']) }}
            </span>
        </li>
    @endforeach
</ol>
