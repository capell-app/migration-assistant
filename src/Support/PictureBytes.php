<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Media;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Whether a stored picture is the very one a file carries. A name alone does not say so. */
final class PictureBytes
{
    /** @param  array<string, mixed>  $descriptor  The picture as the file describes it. */
    public static function same(Media $media, array $descriptor): bool
    {
        $checksum = $descriptor['checksum'] ?? null;
        $size = $descriptor['size'] ?? null;

        if (! is_string($checksum) || $checksum === '' || (is_int($size) && $media->size !== $size)) {
            return false;
        }

        if ($media->getCustomProperty('checksum') === $checksum) {
            return true;
        }

        try {
            return 'sha256-' . Storage::disk($media->disk)->checksum($media->getPathRelativeToRoot(), ['checksum_algo' => 'sha256']) === $checksum;
        } catch (Throwable) {
            // A picture whose file cannot be read is not known to be the same.
            return false;
        }
    }
}
