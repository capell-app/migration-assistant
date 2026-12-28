<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Export;

use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Json\JsonCodec;
use Capell\MigrationAssistant\Contracts\MigrationAssistantRowContributor;
use Capell\MigrationAssistant\Contracts\NullMigrationAssistantRowContributor;
use Capell\MigrationAssistant\Data\DependencyGraph;
use Capell\MigrationAssistant\Support\PageBelongings;
use Capell\MigrationAssistant\Support\UploadedPicture;
use Illuminate\Database\Eloquent\Model;
use JsonException;

/**
 * Turns a DependencyGraph into a deterministic in-memory package payload
 * keyed by archive path: ['pages/{uuid}.json' => '...', 'relations/...' => '...'].
 *
 * Shape is stable so the importer can read it back and so archive checksums
 * compare byte-for-byte across identical exports.
 */
final readonly class PayloadSerializer
{
    public function __construct(
        private MigrationAssistantRowContributor $rowContributor = new NullMigrationAssistantRowContributor,
        private PageBelongings $belongings = new PageBelongings,
    ) {}

    /**
     * @return array<string, string>
     */
    public function serialize(DependencyGraph $graph, bool $includeTranslations = true): array
    {
        $payload = [];
        $refs = $this->refsByKey($graph);
        $words = new OwnedWordsSerializer;
        $pages = array_values(array_filter($graph->pages, static fn (Model $page): bool => $page instanceof Page));
        $leftBehind = $this->belongings->leftBehind(array_map(static fn (Page $page): int => $page->id, $pages));

        foreach ($pages as $page) {
            $envelope = $this->serializePage($page, $refs, $words, $leftBehind[$page->id] ?? []);
            $upload = $graph->uploads[(string) UploadedPicture::pathIn(data_get($envelope, 'attributes.meta'))] ?? null;

            if ($upload !== null) {
                $envelope['uploaded_picture'] = array_diff_key($upload, ['path' => true]);
            }

            if ($includeTranslations) {
                $envelope['owned_relations'] = [
                    ...(is_array($envelope['owned_relations'] ?? null) ? $envelope['owned_relations'] : []),
                    'translations' => $words->translations($page),
                ];
            }

            $payload[sprintf('pages/%s.json', $this->stableKey($page))] = $this->encode($envelope);
        }

        foreach ($graph->sharedRelations as $class => $models) {
            if (! class_exists($class)) {
                continue;
            }

            /** @var class-string $class */
            $folder = $this->folderFor($class);

            foreach ($models as $ref => $model) {
                $relPath = sprintf('relations/%s/%s.json', $folder, $this->stableKeyFromRef($ref));
                $checksum = $graph->media[$ref]['checksum'] ?? null;
                $relation = $this->serializeSharedRelation($class, $ref, $model, is_string($checksum) ? $checksum : null);

                if ($model instanceof Site || $model instanceof SiteDomain) {
                    $relation['language_code'] = $words->languageCode($model->getAttribute('language_id'));
                }

                if ($model instanceof Site) {
                    $relation['theme_key'] = $model->theme?->key;
                    $relation['type_key'] = $model->blueprint?->key;
                }

                if ($includeTranslations && ($model instanceof Site || $model instanceof Media)) {
                    $relation['owned_relations'] = ['translations' => $words->translations($model)];
                }

                $payload[$relPath] = $this->encode($relation);
            }
        }

        return $payload;
    }

    /**
     * The graph names each shared relation by its stable key (uuid, key or slug), and the
     * importer resolves relations under exactly those names, so the page must refer to them the
     * same way. A relation the graph did not collect keeps its plain ID reference.
     *
     * @return array<string, array<string, string>> class => [local key => ref]
     */
    private function refsByKey(DependencyGraph $graph): array
    {
        $refs = [];

        foreach ($graph->sharedRelations as $class => $models) {
            foreach ($models as $ref => $model) {
                $refs[$class][$this->localKey($model->getKey())] = (string) $ref;
            }
        }

        foreach ($graph->media as $ref => $descriptor) {
            $refs[Media::class][$this->localKey($descriptor['model']->getKey())] = (string) $ref;
        }

        return $refs;
    }

    /**
     * @param  array<string, array<string, string>>  $refs
     */
    private function relationRef(array $refs, string $class, string $prefix, mixed $key): string
    {
        $key = $this->localKey($key);

        return $refs[$class][$key] ?? $prefix . ':' . $key;
    }

    private function localKey(mixed $key): string
    {
        return is_scalar($key) ? (string) $key : '';
    }

    /**
     * @param  array<string, array<string, string>>  $refs
     * @param  array<string, int>  $leftBehind
     * @return array<string, mixed>
     */
    private function serializePage(Page $page, array $refs, OwnedWordsSerializer $words, array $leftBehind): array
    {
        return [
            'type' => 'page',
            'uuid' => $this->stableKey($page),
            'id' => $page->getKey(),
            'source' => [
                'site_id' => $page->getAttribute('site_id'),
                ...$this->rowContributor->extraAttributes($page),
            ],
            'attributes' => $page->attributesToArray(),
            'content_structure' => ($page->content_structure ?? ContentStructure::Html)->value,
            'owned_relations' => [
                'page_urls' => $this->pageUrls($page, $words),
                'tags' => $words->tags($page),
            ],
            // The page above it may be on the other site already, though this file does not hold it.
            'parent' => $page->parent instanceof Page ? [
                'uuid' => $this->stableKey($page->parent),
                'owned_relations' => ['page_urls' => $this->parentAddresses($page->parent, $words)],
            ] : null,
            'left_behind' => $leftBehind,
            'shared_relations' => array_filter([
                'layout' => $page->getAttribute('layout_id') === null
                    ? null
                    : ['ref' => $this->relationRef($refs, Layout::class, 'layout', $page->getAttribute('layout_id'))],
                'type' => $page->getAttribute('blueprint_id') === null
                    ? null
                    : ['ref' => $this->relationRef($refs, Blueprint::class, 'type', $page->getAttribute('blueprint_id'))],
                'site' => $page->getAttribute('site_id') === null
                    ? null
                    : ['ref' => $this->relationRef($refs, Site::class, 'site', $page->getAttribute('site_id'))],
            ]),
            'media_bindings' => $page->relationLoaded('media')
                ? $page->getRelation('media')->map(fn (Model $media): array => [
                    'collection' => $media->getAttribute('collection_name'),
                    'ref' => $this->relationRef($refs, Media::class, 'media', $media->getKey()),
                ])->all()
                : [],
        ];
    }

    /**
     * The file holds only the parent's own addresses, to find it again.
     *
     * @return list<array<string, mixed>>
     */
    private function parentAddresses(Page $parent, OwnedWordsSerializer $words): array
    {
        $addresses = array_filter($this->pageUrls($parent, $words), static fn (array $row): bool => ($row['type'] ?? null) === null);

        return array_values(array_map(static fn (array $row): array => array_intersect_key($row, ['url' => true, 'language_code' => true]), $addresses));
    }

    /** @return array<array-key, array<string, mixed>> */
    private function pageUrls(Page $page, OwnedWordsSerializer $words): array
    {
        if (! $page->relationLoaded('pageUrls')) {
            return [];
        }

        return $page->getRelation('pageUrls')->map(fn (Model $url): array => [
            ...$url->attributesToArray(),
            'language_code' => $words->languageCode($url->getAttribute('language_id')),
        ])->all();
    }

    /**
     * @param  class-string  $class
     * @return array<string, mixed>
     */
    private function serializeSharedRelation(string $class, string $ref, Model $model, ?string $checksum = null): array
    {
        $base = [
            'type' => $this->typeLabelFor($class),
            'ref' => $ref,
            'id' => $model->getKey(),
            'attributes' => $model->attributesToArray(),
        ];

        if ($model instanceof Media) {
            // The importing site makes its own smaller versions.
            unset($base['attributes']['generated_conversions'], $base['attributes']['responsive_images']);
            $base['file_name'] = $model->getAttribute('file_name');
            $base['mime_type'] = $model->getAttribute('mime_type');
            $base['size'] = $model->getAttribute('size');
            $collection = $model->getAttribute('collection_name');
            $base['collection_name'] = is_string($collection) ? $collection : 'default';
            if ($checksum !== null) {
                $base['checksum'] = $checksum;
            }
        }

        return $base;
    }

    /**
     * @param  class-string  $class
     */
    private function folderFor(string $class): string
    {
        return match ($class) {
            Site::class => 'sites',
            SiteDomain::class => 'site-domains',
            Layout::class => 'layouts',
            Blueprint::class => 'blueprints',
            Media::class => 'media',
            default => strtolower(class_basename($class)) . 's',
        };
    }

    /**
     * @param  class-string  $class
     */
    private function typeLabelFor(string $class): string
    {
        return match ($class) {
            Site::class => 'site',
            SiteDomain::class => 'site-domain',
            Layout::class => 'layout',
            Blueprint::class => 'type',
            Media::class => 'media',
            default => strtolower(class_basename($class)),
        };
    }

    private function stableKey(Model $model): string
    {
        $attributes = $model->getAttributes();

        return (string) ($attributes['uuid'] ?? $model->getKey());
    }

    private function stableKeyFromRef(string $ref): string
    {
        $colon = strpos($ref, ':');

        return $colon === false ? $ref : substr($ref, $colon + 1);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws JsonException
     */
    private function encode(array $data): string
    {
        return JsonCodec::encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
