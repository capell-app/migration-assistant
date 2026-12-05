<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Export;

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
    ) {}

    /**
     * @return array<string, string>
     */
    public function serialize(DependencyGraph $graph): array
    {
        $payload = [];
        $refs = $this->refsByKey($graph);

        foreach ($graph->pages as $page) {
            /** @var Page $page */
            $payload[sprintf('pages/%s.json', $this->stableKey($page))] = $this->encode($this->serializePage($page, $refs));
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
                $payload[$relPath] = $this->encode($this->serializeSharedRelation($class, $ref, $model, is_string($checksum) ? $checksum : null));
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
     * @return array<string, mixed>
     */
    private function serializePage(Page $page, array $refs): array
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
            'owned_relations' => [
                'page_urls' => $page->relationLoaded('pageUrls')
                    ? $page->getRelation('pageUrls')->map(fn (Model $url): array => $url->attributesToArray())->all()
                    : [],
            ],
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
