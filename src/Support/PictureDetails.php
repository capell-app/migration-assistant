<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Media;

/**
 * The place in the order, the focal point and the crops a file gives a picture. Only what differs
 * from the picture here is set, so a picture that is the same already is not saved again.
 */
final class PictureDetails
{
    /**
     * Whether the file would give this picture another place, focal point or crop.
     *
     * @param  array<string, mixed>  $relation
     */
    public static function differ(Media $media, array $relation): bool
    {
        return self::order($media, $relation) !== null
            || self::focal($media, $relation) !== null
            || self::crops($media, $relation) !== null;
    }

    /** @param  array<string, mixed>  $relation */
    public static function apply(Media $media, array $relation): void
    {
        $order = self::order($media, $relation);
        $focal = self::focal($media, $relation);
        $crops = self::crops($media, $relation);

        if ($order !== null) {
            $media->order_column = $order;
        }

        if ($focal !== null) {
            $media->setFocalPoint(...$focal);
        }

        // A crop is stored with the focal point of its picture, so it follows a new one.
        if ($crops !== null || $focal !== null) {
            $crops ??= self::cropNames($relation);

            if ($crops !== null) {
                $media->setCropPresets($crops);
            }
        }

        foreach (['width', 'height'] as $side) {
            $size = data_get($relation, 'attributes.custom_properties.' . $side);

            if (is_int($size) && $size > 0 && $media->getCustomProperty($side) !== $size) {
                $media->setCustomProperty($side, $size);
            }
        }
    }

    /** @param  array<string, mixed>  $relation */
    private static function order(Media $media, array $relation): ?int
    {
        $order = data_get($relation, 'attributes.order_column');

        return is_int($order) && $order !== (int) $media->order_column ? $order : null;
    }

    /**
     * @param  array<string, mixed>  $relation
     * @return array{int, int}|null
     */
    private static function focal(Media $media, array $relation): ?array
    {
        $x = data_get($relation, 'attributes.custom_properties.capell.focal.x');
        $y = data_get($relation, 'attributes.custom_properties.capell.focal.y');

        if (! is_numeric($x) || ! is_numeric($y)) {
            return null;
        }

        $changed = (clone $media)->setFocalPoint((int) $x, (int) $y);

        return $changed->getFocalPoint() === $media->getFocalPoint() ? null : [(int) $x, (int) $y];
    }

    /**
     * @param  array<string, mixed>  $relation
     * @return list<string>|null
     */
    private static function crops(Media $media, array $relation): ?array
    {
        $names = self::cropNames($relation);
        $held = array_keys($media->getCropPresets());

        if ($names === null || ($media->hasCropPresetSelection() && array_diff($names, $held) === [] && array_diff($held, $names) === [])) {
            return null;
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $relation
     * @return list<string>|null
     */
    private static function cropNames(array $relation): ?array
    {
        $crops = data_get($relation, 'attributes.custom_properties.capell.crops');

        return is_array($crops)
            ? array_values(array_filter(array_keys($crops), static fn (int|string $name): bool => is_string($name) && preg_match('/\A[\w.-]{1,64}\z/', $name) === 1))
            : null;
    }
}
