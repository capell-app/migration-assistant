<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Enums\ImageSourceType;
use Capell\MigrationAssistant\Actions\StoreImportedMediaAction;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A page picture added with "Upload a file". The page's settings hold the path of the file and nothing else
 * knows it, so an export has to look for it there.
 */
final class UploadedPicture
{
    /** Where Core's picture field keeps such files. */
    public const string DISK = 'public';

    public const string DIRECTORY = 'capell/image-sources';

    /** The path a page's settings name, or null when its picture is not an uploaded file. */
    public static function pathIn(mixed $meta): ?string
    {
        $path = data_get($meta, 'image_source.path');

        // Filament hands a single file over as a list of one.
        if (is_array($path)) {
            $path = array_values($path)[0] ?? null;
        }

        return data_get($meta, 'image_source.type') === ImageSourceType::Upload->value && is_string($path) && $path !== '' ? $path : null;
    }

    /** A page may name any path, so only one the picture field itself can have made is read or kept. */
    public static function isStoredPath(string $path): bool
    {
        return preg_match('~\A' . preg_quote(self::DIRECTORY, '~') . '/[A-Za-z0-9_-][A-Za-z0-9._-]*\z~D', $path) === 1;
    }

    /**
     * Whether this website has the picture already, as when a page comes back to where it was exported. Without
     * the picture's checksum only the path tells, and Core gives every upload a name of its own.
     */
    public static function isHere(string $path, mixed $descriptor): bool
    {
        if (! self::isStoredPath($path) || ! Storage::disk(self::DISK)->exists($path)) {
            return false;
        }

        $checksum = is_array($descriptor) ? ($descriptor['checksum'] ?? null) : null;

        try {
            return $descriptor === null || 'sha256-' . Storage::disk(self::DISK)->checksum($path, ['checksum_algo' => 'sha256']) === $checksum;
        } catch (Throwable) {
            // A picture that cannot be read is not known to be the same.
            return false;
        }
    }

    /**
     * Where a picture from a file is kept here. Its name is its content, so the same picture is kept once
     * and an import that runs again finds it. Null when an import does not store such a file.
     */
    public static function pathFor(mixed $descriptor): ?string
    {
        $checksum = is_array($descriptor) ? ($descriptor['checksum'] ?? null) : null;
        $type = is_array($descriptor) ? ($descriptor['mime_type'] ?? null) : null;

        if (! is_string($checksum) || preg_match('/\Asha256-([0-9a-f]{64})\z/D', $checksum, $hash) !== 1 || ! is_string($type) || ! str_starts_with($type, 'image/')) {
            return null;
        }

        $extension = StoreImportedMediaAction::EXTENSIONS[$type] ?? null;

        return $extension === null ? null : sprintf('%s/%s.%s', self::DIRECTORY, $hash[1], $extension);
    }
}
