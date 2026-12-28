<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import\Resolvers;

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\MigrationAssistant\Support\PictureBytes;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Match media by content checksum first, then by file name. Checksum
 * lookup lets a package reuse an existing upload even if its filename
 * has drifted; the filename fallback covers older exports that did not
 * carry a checksum column.
 */
final class MediaMatchResolver implements MatchResolver
{
    #[Override]
    public function resolve(array $descriptor, ?int $siteId = null): ?MatchResolution
    {
        if ($siteId === null) {
            return null;
        }

        $query = Media::query()->whereHasMorph(
            'model',
            [Page::class],
            static fn (Builder $query): Builder => $query->withoutGlobalScopes()->where('site_id', $siteId),
        );

        $checksum = $descriptor['checksum'] ?? null;
        if (is_string($checksum) && $checksum !== '') {
            $model = (clone $query)
                ->where('custom_properties->checksum', $checksum)
                ->first();
            if ($model instanceof Media) {
                return new MatchResolution(localId: $model->getKey(), strategy: 'checksum');
            }
        }

        $fileName = $descriptor['file_name'] ?? null;
        if (is_string($fileName) && $fileName !== '') {
            // Another picture may well have the same name, so known bytes have to be the same too.
            $model = is_string($checksum) && $checksum !== ''
                ? (clone $query)->where('file_name', $fileName)->limit(50)->get()->first(static fn (Media $media): bool => PictureBytes::same($media, $descriptor))
                : (clone $query)->where('file_name', $fileName)->first();
            if ($model instanceof Media) {
                return new MatchResolution(
                    localId: $model->getKey(),
                    strategy: 'file_name',
                    confidence: 0.6,
                );
            }
        }

        return null;
    }
}
