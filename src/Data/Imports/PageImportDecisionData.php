<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Data\Imports;

use Spatie\LaravelData\Data;

final class PageImportDecisionData extends Data
{
    /**
     * @param  list<array<string, mixed>>  $reviewRows
     * @param  array<string, array{action: string, notes?: string}>  $pageDecisions
     * @param  list<array<string, mixed>>  $resolveRows
     */
    public function __construct(
        public readonly ?int $sessionId,
        public readonly array $reviewRows,
        public readonly array $pageDecisions,
        public readonly array $resolveRows,
    ) {}
}
