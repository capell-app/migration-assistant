<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;

/**
 * The languages an import may write in, found by code. A language's number is only true on the
 * install that gave it, so a number from a file counts only when the site really has it.
 */
final readonly class ImportLanguages
{
    /** @param  array<string, int>  $ids  lower-case code => id */
    private function __construct(private array $ids) {}

    /** What the page editor offers for this site: its own language and those of its domains. */
    public static function ofSite(Site $site): self
    {
        return self::of($site->getAllLanguages());
    }

    public static function installed(): self
    {
        return self::of(Language::query()->get());
    }

    /** @param  list<string>  $codes */
    public static function installedAmong(array $codes): self
    {
        $wanted = array_map(self::key(...), $codes);

        return new self(array_filter(
            self::installed()->ids,
            static fn (string $code): bool => in_array($code, $wanted, true),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    public function id(mixed $code): ?int
    {
        return is_string($code) ? ($this->ids[self::key($code)] ?? null) : null;
    }

    public function has(mixed $id): bool
    {
        return is_numeric($id) && in_array((int) $id, $this->ids, true);
    }

    /** @param  iterable<Language>  $languages */
    private static function of(iterable $languages): self
    {
        $ids = [];

        foreach ($languages as $language) {
            $ids[self::key($language->code)] = $language->id;
        }

        return new self($ids);
    }

    private static function key(string $code): string
    {
        return strtolower(str_replace('_', '-', trim($code)));
    }
}
