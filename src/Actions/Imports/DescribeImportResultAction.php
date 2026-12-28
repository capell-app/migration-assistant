<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions\Imports;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Turns an import's stored result counts into a sentence a site owner can read,
 * such as "3 pages, 12 media files". A finished import that wrote nothing says
 * so; an import that has not run yet has no result.
 *
 * @method static string|null run(mixed $summary)
 */
final class DescribeImportResultAction
{
    use AsFake;
    use AsObject;

    /**
     * The result under the names the finished screen reads. It showed 0 for every import.
     *
     * @param  array<array-key, mixed>  $summary
     * @param  array<array-key, mixed>  $validation
     * @return array<array-key, mixed>
     */
    public static function forScreen(array $summary, array $validation = []): array
    {
        $counts = self::counts($summary);
        $matched = data_get($validation, 'relations.match');

        return [
            ...$summary,
            'pages_imported' => $counts['pages'] + $counts['updated'],
            'media_ingested' => $counts['media'],
            'relations_resolved' => $counts['links'] > 0 || ! is_int($matched) ? $counts['links'] : $matched,
        ];
    }

    /** True when the import ran to the end and wrote nothing. */
    public static function importedNothing(mixed $summary): bool
    {
        return is_array($summary) && $summary !== [] && array_sum(self::counts($summary)) === 0;
    }

    public function handle(mixed $summary): ?string
    {
        if (! is_array($summary) || $summary === []) {
            return null;
        }

        $counts = self::counts($summary);
        // Literal keys keep every count label visible to the translation drift check.
        $parts = array_filter([
            $counts['pages'] > 0 ? trans_choice('migration-assistant::imports.history.result.pages', $counts['pages'], ['count' => $counts['pages']]) : null,
            $counts['updated'] > 0 ? trans_choice('migration-assistant::imports.history.result.updated', $counts['updated'], ['count' => $counts['updated']]) : null,
            $counts['media'] > 0 ? trans_choice('migration-assistant::imports.history.result.media', $counts['media'], ['count' => $counts['media']]) : null,
            $counts['sites'] > 0 ? trans_choice('migration-assistant::imports.history.result.sites', $counts['sites'], ['count' => $counts['sites']]) : null,
            $counts['domains'] > 0 ? trans_choice('migration-assistant::imports.history.result.domains', $counts['domains'], ['count' => $counts['domains']]) : null,
            $counts['links'] > 0 ? trans_choice('migration-assistant::imports.history.result.links', $counts['links'], ['count' => $counts['links']]) : null,
        ]);

        return $parts === []
            ? (string) __('migration-assistant::imports.history.result.nothing')
            : implode(', ', $parts);
    }

    /**
     * @param  array<array-key, mixed>  $summary
     * @return array{pages: int, updated: int, media: int, sites: int, domains: int, links: int}
     */
    private static function counts(array $summary): array
    {
        return [
            'pages' => self::count($summary, 'pages_imported', 'pages_created'),
            'updated' => self::count($summary, 'pages_updated'),
            'media' => self::count($summary, 'media_ingested', 'media_reassigned'),
            'sites' => self::listCount($summary, 'created_site_ids'),
            'domains' => self::listCount($summary, 'created_site_domain_ids'),
            'links' => self::count($summary, 'relations_resolved'),
        ];
    }

    /** @param  array<array-key, mixed>  $summary */
    private static function count(array $summary, string ...$keys): int
    {
        foreach ($keys as $key) {
            if (is_numeric($summary[$key] ?? null)) {
                return max(0, (int) $summary[$key]);
            }
        }

        return 0;
    }

    /** @param  array<array-key, mixed>  $summary */
    private static function listCount(array $summary, string $key): int
    {
        return is_array($summary[$key] ?? null) ? count($summary[$key]) : 0;
    }
}
