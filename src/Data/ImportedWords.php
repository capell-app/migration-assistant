<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Data;

/** One language of an imported page, cleaned and ready to store. */
final readonly class ImportedWords
{
    /**
     * @param  string|array<array-key, mixed>|null  $content
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public int $languageId,
        public string $title,
        public string|array|null $content,
        public array $meta,
    ) {}
}
