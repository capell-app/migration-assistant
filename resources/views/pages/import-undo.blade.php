<div class="space-y-3 text-left text-sm">
    @foreach ($groups as $group)
        <div>
            <p @class(['font-medium' => $group['lines'] !== []])>{{ $group['heading'] }}</p>
            @if ($group['lines'] !== [])
                <ul class="mt-1 list-disc space-y-1 pl-6 break-words">
                    @foreach ($group['lines'] as $line)
                        <li>
                            @if (! is_array($line))
                                {{ $line }}
                            @elseif ($line['url'] === null)
                                {{ $line['text'] }}
                            @else
                                <a
                                    href="{{ $line['url'] }}"
                                    class="font-medium underline"
                                    >{{ $line['text'] }}</a
                                >
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endforeach
</div>
