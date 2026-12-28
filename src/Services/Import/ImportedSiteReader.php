<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\MigrationAssistant\Support\ImporterRights;
use Capell\MigrationAssistant\Support\ImportNotes;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Finds what a site in a file points at on this install. Its language, theme and type are
 * numbers of the other install there, so they are looked up by code and key.
 */
final readonly class ImportedSiteReader
{
    public function __construct(
        private ImportNotes $notes,
        private ImporterRights $rights = new ImporterRights,
    ) {}

    /**
     * A new site answers at web addresses of its own, so only somebody who may add one brings it.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function mustBeAllowed(array $descriptor): void
    {
        throw_unless($this->rights->mayCreateSites(), RuntimeException::class, (string) __('migration-assistant::imports.site_create_forbidden', ['name' => $this->name($descriptor)]));
    }

    /**
     * Whether a site that is here already may answer at this address as well.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function mayAddDomain(array $descriptor, Site $site): bool
    {
        if ($this->rights->mayAddDomains($site)) {
            return true;
        }

        $this->notes->add('domain_right', $this->address($descriptor));

        return false;
    }

    /**
     * Columns of the new site that must come from this install.
     *
     * @param  array<string, mixed>  $descriptor
     * @return array<string, int>
     */
    public function references(array $descriptor): array
    {
        $references = ['language_id' => $this->languageId($descriptor) ?? throw new RuntimeException(
            (string) __('migration-assistant::imports.site_language_missing', ['language' => $this->language($descriptor)]),
        )];

        // Older files name neither the theme nor the type, and their numbers are those of the other install.
        $themeKey = is_string($descriptor['theme_key'] ?? null) ? $descriptor['theme_key'] : null;
        $theme = $themeKey === null ? null : Theme::query()->where('key', $themeKey)->value('id');

        if ($theme === null) {
            $themeKey === null
                ? $this->notes->add('theme_number', $this->name($descriptor))
                : $this->notes->add('theme', $this->name($descriptor), Str::limit($themeKey, 100));
            $theme = Theme::query()->orderByDesc('default')->orderBy('id')->value('id');
        }

        $types = Blueprint::query()->where('type', BlueprintSubjectEnum::Site->value);
        $references['theme_id'] = $theme;
        $references['blueprint_id'] = (clone $types)->where('key', is_string($descriptor['type_key'] ?? null) ? $descriptor['type_key'] : '')->value('id')
            ?? (clone $types)->orderByDesc('default')->orderBy('id')->value('id');

        $this->notes->add('site', $this->name($descriptor));

        return array_filter($references, is_int(...));
    }

    /**
     * What the new site takes from the file itself: its name and settings, cleaned as those of a page
     * are. Its admin settings stay behind, and the site that is the default here stays it.
     *
     * @param  array<string, mixed>  $descriptor
     * @return array<string, mixed>
     */
    public function attributes(array $descriptor, ImportedPageReader $reader): array
    {
        $attributes = is_array($descriptor['attributes'] ?? null) ? $descriptor['attributes'] : [];
        $attributes = $reader->cleanAttributes(array_intersect_key($attributes, array_flip(['default', 'meta', 'name', 'order', 'status'])), $descriptor);

        if (is_array($attributes['meta'] ?? null)) {
            $attributes['meta'] = $this->withoutRecordNumbers($attributes['meta']);
        }

        if (Site::query()->default()->exists()) {
            $attributes['default'] = false;
        }

        return $attributes;
    }

    /**
     * The language of a site's web address, or null when this install does not have it.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function domainLanguage(array $descriptor): ?int
    {
        $id = $this->languageId($descriptor);

        if ($id === null) {
            $this->notes->add('domain_language', $this->address($descriptor), $this->language($descriptor));
        }

        return $id;
    }

    /** @param  array<string, mixed>  $descriptor */
    public function name(array $descriptor): string
    {
        $name = data_get($descriptor, 'attributes.name');

        return is_string($name) && $name !== '' ? Str::limit(strip_tags($name), 100) : '?';
    }

    /**
     * A setting such as `address_id` names a record of the other install, which is another site's here.
     *
     * @param  array<array-key, mixed>  $settings
     * @return array<array-key, mixed>
     */
    private function withoutRecordNumbers(array $settings): array
    {
        $settings = array_filter($settings, static fn (int|string $key): bool => preg_match('/_ids?\z/', (string) $key) !== 1, ARRAY_FILTER_USE_KEY);

        return array_map(fn (mixed $value): mixed => is_array($value) ? $this->withoutRecordNumbers($value) : $value, $settings);
    }

    /** @param  array<string, mixed>  $descriptor */
    private function address(array $descriptor): string
    {
        $address = implode('', array_filter([data_get($descriptor, 'attributes.domain'), data_get($descriptor, 'attributes.path')], is_string(...)));

        return Str::limit(strip_tags($address), 100);
    }

    /** @param  array<string, mixed>  $descriptor */
    private function languageId(array $descriptor): ?int
    {
        if (array_key_exists('language_code', $descriptor)) {
            return ImportLanguages::installed()->id($descriptor['language_code']);
        }

        $id = data_get($descriptor, 'attributes.language_id');

        return is_int($id) && Language::query()->whereKey($id)->exists() ? $id : null;
    }

    /** @param  array<string, mixed>  $descriptor */
    private function language(array $descriptor): string
    {
        $language = $descriptor['language_code'] ?? data_get($descriptor, 'attributes.language_id');

        return is_scalar($language) ? Str::limit(strip_tags((string) $language), 20) : '?';
    }
}
