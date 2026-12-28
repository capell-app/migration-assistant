@if ($notes !== [])
    <section
        class="mt-6 rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-900 dark:bg-amber-950"
        aria-labelledby="migration-import-notes"
    >
        <h2
            id="migration-import-notes"
            class="font-semibold text-amber-800 dark:text-amber-200"
        >
            {{ __('migration-assistant::imports.result_notes_heading') }}
        </h2>
        <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">{{ __('migration-assistant::imports.result_notes_body') }}</p>
        <ul
            class="mt-2 list-disc space-y-1 pl-6 text-sm text-amber-800 dark:text-amber-200"
        >
            @foreach ($notes as $note)
                <li>{{ $note }}</li>
            @endforeach
        </ul>
    </section>
@endif
