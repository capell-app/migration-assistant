@if ($destination !== null)
    <section
        class="mt-6 rounded-lg border border-gray-200 p-4 dark:border-gray-700"
        aria-labelledby="migration-import-destination"
    >
        <h2
            id="migration-import-destination"
            class="font-semibold"
        >
            {{ __('migration-assistant::imports.destination.heading') }}
        </h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $destination->message }}</p>
        @if ($destination->url !== null && $destination->urlLabel !== null)
            <div class="mt-3">
                <x-filament::button
                    tag="a"
                    :color="($quiet ?? false) ? 'gray' : 'primary'"
                    :href="$destination->url"
                >
                    {{ $destination->urlLabel }}
                </x-filament::button>
            </div>
        @endif
    </section>
@endif
