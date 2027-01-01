<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\MigrationAssistant\Data\RollbackExecutionResultData;

/** What a rollback leaves behind, in words. The command and the import's own screen say the same. */
final class RollbackWording
{
    /** What has no bin, by number and kind; null when nothing stays for that reason. */
    public static function staying(RollbackExecutionResultData $result): ?string
    {
        $kinds = self::stayingKinds($result);
        if ($kinds === []) {
            return null;
        }

        return (string) __('migration-assistant::commands.rollback_execute.stays', [
            'records' => implode(', ', array_map(static fn (string $kind, int $count): string => trans_choice('migration-assistant::commands.rollback_execute.stays_kind.' . $kind, $count), array_keys($kinds), $kinds)),
        ]);
    }

    /** @return list<string> where a person can remove each kind that stays */
    public static function stayingWhere(RollbackExecutionResultData $result): array
    {
        return array_map(
            static fn (string $kind): string => (string) __('migration-assistant::commands.rollback_execute.stays_where.' . $kind),
            array_keys(self::stayingKinds($result)),
        );
    }

    /** @return list<array{type: string, id: int|string, because: string}> */
    public static function keptPages(RollbackExecutionResultData $result): array
    {
        return self::kept($result, ['page']);
    }

    /** Pictures that stay because something still shows them; they have no name a person would know. */
    public static function keptPictures(RollbackExecutionResultData $result): ?string
    {
        $count = count(array_filter($result->skipped, static fn (array $entry): bool => $entry['type'] === 'media' && $entry['reason'] === 'picture_in_use'));

        return $count === 0 ? null : trans_choice('migration-assistant::rollback.pictures_stay', $count);
    }

    /** The name a person knows a record by, also when it is in the bin. */
    public static function nameOf(string $type, int|string $id): string
    {
        $name = RollbackProvenance::findEntryModel(['type' => $type, 'id' => $id])?->getAttribute('name');

        return is_string($name) && $name !== '' ? $name : (string) $id;
    }

    /**
     * Websites, articles and menus that stay. Texts, addresses and pictures are named with what they belong to.
     *
     * @return list<array{type: string, id: int|string, because: string}>
     */
    public static function keptOthers(RollbackExecutionResultData $result): array
    {
        return self::kept($result, ['site', 'article', 'navigation']);
    }

    /**
     * @param  list<string>  $types
     * @return list<array{type: string, id: int|string, because: string}>
     */
    private static function kept(RollbackExecutionResultData $result, array $types): array
    {
        $kept = [];
        foreach ($result->skipped as ['type' => $type, 'id' => $id, 'reason' => $reason]) {
            if (! in_array($type, $types, true)) {
                continue;
            }

            if ($reason === 'missing') {
                continue;
            }

            [$key, $table] = [...explode(':', $reason, 2), ''];
            $known = in_array($key, ['cannot_tell', 'edited_after_import', 'has_references', 'in_use', 'owner_kept', 'page_beneath_kept', 'part_added', 'part_kept', 'picture_in_use', 'site_in_use'], true);
            $kept[] = [
                'type' => $type,
                'id' => $id,
                'because' => (string) __('migration-assistant::commands.rollback_execute.kept_because.' . ($known ? $key : 'other'), ['table' => $table]),
            ];
        }

        return $kept;
    }

    /** @return array<string, int> */
    private static function stayingKinds(RollbackExecutionResultData $result): array
    {
        $kinds = [];
        foreach ($result->stays as $type => $count) {
            $kind = match ($type) {
                'user', 'role', 'permission', 'setting', 'translation' => $type,
                'wordpress_term' => 'category',
                'wordpress_taxonomy' => 'category_group',
                'wordpress_redirect' => 'redirect',
                default => 'other',
            };
            $kinds[$kind] = ($kinds[$kind] ?? 0) + $count;
        }

        return $kinds;
    }
}
