<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * What visitors can see now, where the import may not change it: on a site where changes wait for approval, or when the
 * person it runs for may not publish there. An importer that writes to the site itself, and not to a draft, leaves
 * these records alone, and what it adds comes in unpublished.
 */
final class PublicRecords
{
    /** Whether an import has to leave this page or post alone, with its words and its addresses. */
    public static function mustStayAsTheyAre(Model $record): bool
    {
        return self::isPublic($record) && self::needsSomebodyElse($record);
    }

    /**
     * The same question about a record that an import is about to write, asked about the page it belongs to.
     *
     * @param  array<string, mixed>  $row  What the import wants to store.
     */
    public static function mustRefuse(?Model $target, string $targetClass, array $row): bool
    {
        $owner = match (true) {
            is_a($targetClass, Translation::class, true) => 'translatable',
            is_a($targetClass, PageUrl::class, true) => 'pageable',
            default => null,
        };

        if ($owner === null) {
            return $target instanceof Model && self::mustStayAsTheyAre($target);
        }

        // The owner it has now, and the one it would get.
        return self::ownerMustStay($target?->getAttribute($owner . '_type'), $target?->getAttribute($owner . '_id'), $target)
            || self::ownerMustStay($row[$owner . '_type'] ?? null, $row[$owner . '_id'] ?? null, $target);
    }

    /** Takes back that the import would have published it. Called before the import stores anything for good. */
    public static function keepUnpublished(Model $saved): void
    {
        if (self::mustStayAsTheyAre($saved)) {
            $saved->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();
        }
    }

    /**
     * Whether the person this import runs for may not publish this record, so that it waits for somebody who may. It
     * needs its site and its blueprint, because a blueprint can be kept for some roles.
     */
    public static function importerMayNotPublish(Model $record): bool
    {
        $importer = auth()->user();

        return $importer instanceof Authenticatable && ! PageReviewGuard::mayPublish($importer, $record);
    }

    private static function needsSomebodyElse(Model $record): bool
    {
        if (DescribeImportDestinationAction::keepsImportsApart()) {
            return true;
        }

        $importer = auth()->user();

        // A command started without naming a person runs with the rights of whoever has the server.
        return $importer instanceof Authenticatable && $record instanceof Publishable && PageReviewGuard::requiresReview($importer, $record);
    }

    private static function ownerMustStay(mixed $type, mixed $id, ?Model $target): bool
    {
        if (! is_string($type) || (! is_int($id) && ! is_string($id))) {
            return false;
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($class, Model::class, true)) {
            return false;
        }

        $owner = ($target?->getConnectionName() !== null ? $class::on($target->getConnectionName()) : $class::query())
            ->withoutGlobalScopes()
            ->find($id);

        return $owner instanceof Model && self::mustStayAsTheyAre($owner);
    }

    /** A date still to come counts too: nobody would approve before it arrives. */
    private static function isPublic(Model $record): bool
    {
        $attributes = $record->getAttributes();

        // Rows of a draft carry its number, and those on the site itself carry none.
        if (! array_key_exists('visible_from', $attributes) || ! in_array($attributes['workspace_id'] ?? 0, [0, '0'], true) || ($attributes['deleted_at'] ?? null) !== null) {
            return false;
        }

        $visibleFrom = $record->getAttribute('visible_from');

        return ! PublishSentinel::isDraftValue($visibleFrom instanceof DateTimeInterface ? $visibleFrom : null);
    }
}
