<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Data;

/**
 * What a package names besides its pages (layouts, page types, sites, pictures) and what it was
 * matched to here. The review step lists it under the technical details.
 */
final readonly class RelationResolveRow
{
    public const string GROUP_LAYOUTS = 'layouts';

    public const string GROUP_TYPES = 'types';

    public const string GROUP_SITES = 'sites';

    public const string GROUP_MEDIA = 'media';

    /**
     * @param  array{local_id: int|string, strategy: string, confidence: float, reason: string}|null  $topMatch
     * @param  list<array{strategy: string, confidence: float, reason: string, local_id: int|string}>  $alternatives
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $group,
        public string $ref,
        public ?array $topMatch,
        public array $alternatives,
        public array $warnings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'group' => $this->group,
            'ref' => $this->ref,
            'top_match' => $this->topMatch,
            'alternatives' => $this->alternatives,
            'warnings' => $this->warnings,
        ];
    }
}
