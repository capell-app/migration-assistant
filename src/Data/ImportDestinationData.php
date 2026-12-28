<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Data;

use Spatie\LaravelData\Data;

/** Where the pages of an import are, in words for the person who imported them, and the screen to go to next. */
final class ImportDestinationData extends Data
{
    public function __construct(
        public readonly string $message,
        public readonly ?string $url = null,
        public readonly ?string $urlLabel = null,
    ) {}
}
