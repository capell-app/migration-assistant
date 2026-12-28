<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Tests\Support;

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Services\Import\PackageReader;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Services\Import\Resolvers\MatchResolution;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Real exported files, opened up so a test can change what is in them, and aimed at another
 * site of the same database as if they had come from a different install.
 */
final class PageWordsArchive
{
    /** @param  array<string, string>  $languages  code => name; the first is the site's own */
    public static function site(array $languages): Site
    {
        $site = null;

        foreach ($languages as $code => $name) {
            $language = Language::query()->firstWhere('code', $code)
                ?? Language::factory()->forCountry($name, $code, $code, $code)->create();
            $site ??= Site::factory()->language($language)->create();
            SiteDomain::factory()->site($site)->language($language)->create(['path' => '/' . $code]);
        }

        return $site?->refresh() ?? throw new RuntimeException('A site needs a language.');
    }

    /** @param  list<int>  $pageIds */
    public static function export(array $pageIds, ExportOptions $options = new ExportOptions): PackageReadResult
    {
        $path = (new PageExportService)->exportPages($pageIds, $options);

        try {
            return (new PackageReader)->read($path);
        } finally {
            File::delete($path);
        }
    }

    /**
     * The file's only page, for a test to read or change.
     *
     * @return array<string, mixed>
     */
    public static function page(PackageReadResult $package): array
    {
        foreach ($package->payload as $path => $contents) {
            if (str_starts_with($path, 'pages/')) {
                return self::decode($contents);
            }
        }

        throw new RuntimeException('The file holds no page.');
    }

    /** The uuid the file gives its only page. */
    public static function uuid(PackageReadResult $package): string
    {
        $uuid = self::page($package)['uuid'] ?? null;

        return is_string($uuid) ? $uuid : throw new RuntimeException('The page has no uuid.');
    }

    /**
     * The same file with other rows for one thing its page owns, such as its words.
     *
     * @param  callable(list<array<array-key, mixed>>): list<array<array-key, mixed>>  $change
     */
    public static function withOwned(PackageReadResult $package, string $relation, callable $change): PackageReadResult
    {
        return self::withPage($package, static function (array $page) use ($relation, $change): array {
            $owned = is_array($page['owned_relations'] ?? null) ? $page['owned_relations'] : [];
            $rows = is_array($owned[$relation] ?? null) ? array_values(array_filter($owned[$relation], is_array(...))) : [];

            return [...$page, 'owned_relations' => [...$owned, $relation => $change($rows)]];
        });
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $change */
    public static function withPage(PackageReadResult $package, callable $change): PackageReadResult
    {
        $payload = $package->payload;

        foreach ($payload as $path => $contents) {
            if (str_starts_with($path, 'pages/')) {
                $payload[$path] = json_encode($change(self::decode($contents)), JSON_THROW_ON_ERROR);
            }
        }

        return new PackageReadResult($package->archivePath, $package->manifest, $package->integrity, $payload);
    }

    /** What Migration Assistant wrote up to 1.0.61: addresses by language number, and no words. */
    public static function asOldFile(PackageReadResult $package): PackageReadResult
    {
        $old = self::withPage($package, static function (array $page): array {
            $urls = is_array($page['owned_relations'] ?? null) ? ($page['owned_relations']['page_urls'] ?? []) : [];
            $page['owned_relations'] = ['page_urls' => array_map(
                static fn (mixed $url): array => array_diff_key((array) $url, ['language_code' => true]),
                is_array($urls) ? $urls : [],
            )];

            return array_intersect_key($page, array_flip(['type', 'uuid', 'id', 'source', 'attributes', 'owned_relations', 'shared_relations', 'media_bindings']));
        });

        return new PackageReadResult($old->archivePath, array_diff_key($old->manifest, ['includes_translations' => true]), $old->integrity, $old->payload);
    }

    /** Every relation as this install has it, with the exported site read as $target. */
    public static function mapTo(PackageReadResult $package, Site $target): ResolutionMap
    {
        $resolved = [];

        foreach ($package->payload as $path => $contents) {
            if (! str_starts_with($path, 'relations/')) {
                continue;
            }

            $relation = self::decode($contents);
            $id = str_starts_with($path, 'relations/sites/') ? $target->id : ($relation['id'] ?? null);

            if (is_string($relation['ref'] ?? null) && (is_int($id) || is_string($id))) {
                $resolved[$relation['ref']] = new MatchResolution(localId: $id, strategy: 'test');
            }
        }

        return new ResolutionMap(resolved: $resolved, unresolved: []);
    }

    /** @param  array<int, int|string>  $ids */
    public static function imported(array $ids): Page
    {
        return Page::query()->with(['translations.language', 'pageUrls', 'blueprint'])->findOrFail($ids[0] ?? null);
    }

    /** @return array<string, mixed> */
    private static function decode(string $contents): array
    {
        $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
