<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Admin\Exceptions\ContentWidgetStateTraversalLimitExceeded;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\PageHeading;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Url\RedirectTargetPolicy;
use Capell\MigrationAssistant\Actions\StoreImportedMediaAction;
use Capell\MigrationAssistant\Data\ImportedPageContents;
use Capell\MigrationAssistant\Data\ImportedWords;
use Capell\MigrationAssistant\Support\ImporterRights;
use Capell\MigrationAssistant\Support\ImportNotes;
use Capell\MigrationAssistant\Support\PageBelongings;
use Capell\MigrationAssistant\Support\PictureBytes;
use Capell\MigrationAssistant\Support\PictureDetails;
use Capell\MigrationAssistant\Support\UploadedPicture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Reads what a page in a file brings along, checks it against the site it goes to, and notes
 * everything that does not arrive. It writes nothing: the preview reads with it as well.
 */
final class ImportedPageReader
{
    private const string PATH = '~\A/(?!/)[^\x00-\x20"\'<>\\\\]*\z~u';

    private const string SLUG = '~\A[\p{L}\p{N}_\-][\p{L}\p{N}_\-.]*(?:/[\p{L}\p{N}_\-][\p{L}\p{N}_\-.]*)*\z~u';

    private const int MAX_ADDRESS = 191;

    private const int MAX_TITLE = 255;

    private const int MAX_TARGET = 2048;

    /** @var array<string, ImportLanguages> */
    private array $languages = [];

    private ?ImportLanguages $installed = null;

    /** @var array<string, int|null> */
    private array $tags = [];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $relations = null;

    /** @var array<string, string>|null */
    private ?array $mediaUuids = null;

    /** @var array<int|string, true>|null */
    private ?array $pageIds = null;

    /** @var array<string, true>|null Where every page in the file answers, by site, language and path. */
    private ?array $ownPlaces = null;

    /** @var array<string, true> Aliases and redirects read so far, in the same way. */
    private array $extraPlaces = [];

    /** @var array<string, list<string>> The hosts each site answers at. */
    private array $hosts = [];

    /** @var array<string, Media> Pictures an updated page has already, by their name in the file. */
    private array $ownPictures = [];

    /** @var array<string, true> Pictures in the file that would take the place of another one. */
    private array $unusedPictures = [];

    /** @var array<string, Page|string> The page here that a parent in the file stands for, or the note that says why there is none. */
    private array $parents = [];

    public function __construct(
        private readonly PackageReadResult $package,
        private readonly ResolutionMap $map,
        private readonly ImportNotes $notes,
        private readonly ImportedWordsCleaner $cleaner,
        private readonly ImporterRights $rights,
        private readonly RedirectTargetPolicy $targets,
    ) {}

    public static function for(PackageReadResult $package, ResolutionMap $map, ImportNotes $notes): self
    {
        return resolve(self::class, ['package' => $package, 'map' => $map, 'notes' => $notes]);
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @param  bool  $creates  False when an existing page is updated.
     * @param  Page|null  $existing  That existing page, once it is known.
     */
    public function read(array $descriptor, bool $creates = true, ?Page $existing = null): ImportedPageContents
    {
        $page = $this->name($descriptor);
        $languages = $this->languagesFor($descriptor);
        $this->pictures($descriptor, $page, $existing);
        $addresses = $this->addresses($descriptor, $languages, $page);
        $extra = array_values(array_filter($addresses, static fn (array $row): bool => ($row['type'] ?? null) !== null));
        $addresses = array_values(array_filter($addresses, static fn (array $row): bool => ($row['type'] ?? null) === null));
        $structure = $this->structure($descriptor);
        $words = $this->words($descriptor, $languages, $structure, $addresses, $page, $existing);
        $leftBehind = $this->noteLeftBehind($descriptor, $page, $creates);

        return new ImportedPageContents(
            structure: $structure,
            words: $words,
            addresses: $addresses,
            extraAddresses: $this->extraAddresses($descriptor, $extra, $page, $existing),
            tagIds: $this->tagIds($descriptor, $page),
            complete: $words !== [] && ! in_array('sections', $leftBehind, true),
        );
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $descriptor
     * @param  Page|null  $existing  The page that is updated, which keeps its picture when the file brings none.
     * @return array<string, mixed>
     */
    public function cleanAttributes(array $values, array $descriptor, ?Page $existing = null): array
    {
        $page = $this->name($descriptor);

        if (is_string($values['name'] ?? null)) {
            $values['name'] = $this->cleaner->plain($values['name'], $page, $this->notes);
        }

        if (is_array($values['meta'] ?? null)) {
            $values['meta'] = $this->withoutForeignCanonical($this->cleaner->values($values['meta'], $page, $this->notes), $descriptor, $page);
            $values['meta'] = $this->withUploadedPicture($values['meta'], $descriptor, $page, $existing);
        } elseif (isset($values['meta'])) {
            // Settings that are not a list of settings cannot be checked.
            unset($values['meta']);
            $this->notes->add('unsafe', $page);
        }

        return $values;
    }

    /**
     * The addresses to look for when finding the page that is here already. A page may still
     * hold one in a language its site no longer offers, so every installed language counts.
     *
     * @param  array<string, mixed>  $descriptor
     * @return list<array<array-key, mixed>>
     */
    public function addressesToFind(array $descriptor): array
    {
        $this->installed ??= ImportLanguages::installed();
        $addresses = [];

        foreach ($this->rows($descriptor, 'owned_relations.page_urls') as $row) {
            if (array_key_exists('language_code', $row)) {
                $row['language_id'] = $this->installed->id($row['language_code']);

                if ($row['language_id'] === null) {
                    continue;
                }
            }

            $addresses[] = $row;
        }

        return $addresses;
    }

    /**
     * The page above this one, when the file does not hold it but this site has it already.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function parentHere(array $descriptor): ?Page
    {
        $found = $this->parentOrNote($descriptor);

        return $found instanceof Page ? $found : null;
    }

    /**
     * Says why a page goes to the top level, unless this site has the page above it.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function noteWithoutParent(array $descriptor): void
    {
        $found = $this->parentOrNote($descriptor);

        if (is_string($found)) {
            $this->notes->add($found, $this->name($descriptor));
        }
    }

    /**
     * Why this file cannot be imported: two of its pages have the same number, so nobody can tell which
     * of them a subpage belongs to. An export never makes such a file.
     */
    public function repeatedPageNumber(): ?string
    {
        $names = [];

        foreach ($this->package->payload as $path => $contents) {
            $page = str_starts_with($path, 'pages/') ? json_decode($contents, true) : null;
            $number = is_array($page) ? ($page['id'] ?? null) : null;

            if (is_array($page) && is_scalar($number)) {
                $names[(string) $number][] = $this->name(array_filter($page, is_string(...), ARRAY_FILTER_USE_KEY));
            }
        }

        $repeated = array_filter($names, static fn (array $pages): bool => count($pages) > 1);

        return $repeated === [] ? null : (string) __('migration-assistant::imports.page_number_twice', [
            'pages' => implode(', ', array_slice(array_values(array_unique(array_merge(...array_values($repeated)))), 0, 10)),
        ]);
    }

    /** @param  array<string, mixed>  $descriptor */
    public function languagesFor(array $descriptor): ImportLanguages
    {
        $ref = $this->siteRef($descriptor);

        return $this->languages[$ref] ??= $this->siteLanguages($ref);
    }

    /**
     * The words of a site or a picture, cleaned as a page's are.
     *
     * @param  array<string, mixed>  $descriptor
     * @return list<ImportedWords>
     */
    public function plainWords(array $descriptor, ImportLanguages $languages, string $name): array
    {
        return $this->words($descriptor, $languages, ContentStructure::Html, [], $name, null, false);
    }

    /** The picture an updated page has already, when the file carries the very same one. */
    public function ownPicture(string $ref): ?Media
    {
        return $this->ownPictures[$ref] ?? null;
    }

    /** Whether the page keeps the picture it has in that place, instead of this one. */
    public function leavesPictureOut(string $ref): bool
    {
        return isset($this->unusedPictures[$ref]);
    }

    /** @param  array<string, mixed>  $descriptor */
    public function notePictureNotStored(array $descriptor, string $ref): void
    {
        $this->notes->add($this->relation($ref) === null ? 'media' : 'picture_kind', $this->name($descriptor));
    }

    /**
     * The person importing may not publish this page, so it stays as visitors see it now.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function noteLeftForReview(array $descriptor): void
    {
        $this->notes->add('review_kept', $this->name($descriptor));
    }

    /**
     * The person importing may not publish, so this new page waits as a draft.
     *
     * @param  array<string, mixed>  $descriptor
     */
    public function noteDraftForReview(array $descriptor): void
    {
        $this->notes->add('review_draft', $this->name($descriptor));
    }

    /**
     * The settings of a page whose picture did not arrive: an updated page keeps the one it has.
     *
     * @param  array<array-key, mixed>  $meta
     * @return array<array-key, mixed>
     */
    public function withoutUploadedPicture(array $meta, string $page, ?Page $existing, string $note = 'picture_kind'): array
    {
        $this->notes->add($note, $page);
        unset($meta['image_source']);
        $kept = data_get($existing?->attributesToArray(), 'meta.image_source');

        return $kept === null ? $meta : [...$meta, 'image_source' => $kept];
    }

    /** @param  array<array-key, mixed>  $address */
    public function noteAddressInUse(array $address, string $page): void
    {
        $this->notes->add('address_in_use', $this->label($page), $this->label($address['url'] ?? null));
    }

    /**
     * What answers at an address on the site already. The database decides whether another letter
     * case is the same address, as it does when a visitor asks for it.
     *
     * @param  array<array-key, mixed>  $address
     */
    public function addressInUse(int|string|null $siteId, array $address): ?PageUrl
    {
        return PageUrl::query()
            ->where('site_id', $siteId)
            ->where('language_id', $address['language_id'] ?? null)
            ->where('url', $address['url'] ?? null)
            ->orderByRaw('type is null desc')
            ->first();
    }

    /** @return array<string, mixed>|null */
    public function relation(string $ref): ?array
    {
        return $this->relations()[$ref] ?? null;
    }

    /** @param  array<string, mixed>  $descriptor */
    public function name(array $descriptor): string
    {
        foreach (['attributes.name', 'owned_relations.translations.0.title', 'uuid'] as $path) {
            $name = data_get($descriptor, $path);

            if (is_string($name) && trim($name) !== '') {
                return $this->label($name);
            }
        }

        return '?';
    }

    /**
     * Page addresses with the language ids of this install. Rows in a language the site lacks
     * are left out and noted.
     *
     * @param  array<string, mixed>  $descriptor
     * @return list<array<array-key, mixed>>
     */
    private function addresses(array $descriptor, ImportLanguages $languages, string $page): array
    {
        $addresses = [];

        foreach ($this->rows($descriptor, 'owned_relations.page_urls') as $row) {
            $code = $row['language_code'] ?? null;
            $number = $row['language_id'] ?? null;

            if ($code !== null || $number !== null) {
                $row['language_id'] = array_key_exists('language_code', $row)
                    ? $languages->id($code)
                    : ($languages->has($number) && is_numeric($number) ? (int) $number : null);

                if ($row['language_id'] === null) {
                    array_key_exists('language_code', $row)
                        ? $this->notes->add('language', $page, $this->label($code))
                        : $this->notes->add('language_number', $page, $this->label($number));

                    continue;
                }
            }

            unset($row['language_code']);
            $address = $this->address($row);

            if ($address === null) {
                $this->notes->add(($row['type'] ?? null) === null ? 'address' : 'redirect_refused', $page);

                continue;
            }

            $addresses[] = $address;
        }

        return $addresses;
    }

    /**
     * The aliases and redirects that may come along: those the importer may add on this site by
     * hand, at an address nothing else answers at. One that leaves the site is always named.
     *
     * @param  array<string, mixed>  $descriptor
     * @param  list<array<array-key, mixed>>  $rows
     * @return list<array<array-key, mixed>>
     */
    private function extraAddresses(array $descriptor, array $rows, string $page, ?Page $existing): array
    {
        $ref = $this->siteRef($descriptor);
        $localId = $this->map->localIdFor($ref);
        $siteId = $localId === null ? ImporterRights::SITE_TO_CREATE : (int) $localId;
        $arriving = [];

        foreach ($rows as $row) {
            $redirects = $row['type'] === UrlTypeEnum::Redirect->value;

            if (! is_int($row['language_id'] ?? null)) {
                $this->notes->add('redirect_refused', $page);

                continue;
            }

            if (! ($redirects ? $this->rights->mayAddRedirects($siteId) : $this->rights->mayAddAddresses($siteId))) {
                $this->notes->add($redirects ? 'redirect_right' : 'alias_right', $page);

                continue;
            }

            $place = $this->place($ref, $row['language_id'], $row['url'] ?? null);
            $holder = $localId === null ? null : $this->addressInUse($siteId, $row);

            if ($holder instanceof PageUrl && $existing instanceof Page && $this->isSameAddress($holder, $row, $existing)) {
                continue;
            }

            if ($holder instanceof PageUrl || isset($this->ownPlaces()[$place]) || isset($this->extraPlaces[$place])) {
                $this->noteAddressInUse($row, $page);

                continue;
            }

            $this->extraPlaces[$place] = true;
            $target = $row['target_url'] ?? null;

            if (is_string($target) && ! $this->staysOnSite($target, $ref)) {
                $this->notes->add('redirect_leaves', $page, sprintf('%s → %s', $this->label($row['url'] ?? null), Str::limit($target, 300)));
            }

            $arriving[] = $row;
        }

        return $arriving;
    }

    /** @param  array<array-key, mixed>  $row */
    private function isSameAddress(PageUrl $held, array $row, Page $page): bool
    {
        return $held->pageable_type === $page->getMorphClass()
            && (string) $held->pageable_id === (string) $page->id
            && $held->type === (is_string($row['type'] ?? null) ? UrlTypeEnum::tryFrom($row['type']) : null)
            && (string) $held->target_url === (is_string($row['target_url'] ?? null) ? $row['target_url'] : '');
    }

    /**
     * Every page in the file keeps the address it has there, whichever page a redirect belongs to.
     *
     * @return array<string, true>
     */
    private function ownPlaces(): array
    {
        if ($this->ownPlaces !== null) {
            return $this->ownPlaces;
        }

        $this->ownPlaces = [];

        foreach ($this->package->payload as $path => $contents) {
            $descriptor = str_starts_with($path, 'pages/') ? json_decode($contents, true) : null;

            if (! is_array($descriptor)) {
                continue;
            }

            $descriptor = array_filter($descriptor, is_string(...), ARRAY_FILTER_USE_KEY);
            $languages = $this->languagesFor($descriptor);

            foreach ($this->rows($descriptor, 'owned_relations.page_urls') as $row) {
                if (($row['type'] ?? null) === null) {
                    $languageId = array_key_exists('language_code', $row) ? $languages->id($row['language_code']) : ($row['language_id'] ?? null);
                    $this->ownPlaces[$this->place($this->siteRef($descriptor), $languageId, $row['url'] ?? null)] = true;
                }
            }
        }

        return $this->ownPlaces;
    }

    /** One place on a site. Letter case and accents do not tell two apart, as in MySQL. */
    private function place(string $siteRef, mixed $languageId, mixed $url): string
    {
        return implode('|', [$siteRef, is_scalar($languageId) ? (string) $languageId : '', is_string($url) ? Str::lower(Str::ascii($url)) : '']);
    }

    private function staysOnSite(string $target, string $siteRef): bool
    {
        if (preg_match('~\A/(?![/\\\\])~', $target) === 1) {
            return true;
        }

        $host = parse_url($target, PHP_URL_HOST);
        $port = parse_url($target, PHP_URL_PORT);

        return is_string($host) && in_array($this->host($host, $port), $this->hostsOf($siteRef), true);
    }

    /** @return list<string> */
    private function hostsOf(string $siteRef): array
    {
        if (isset($this->hosts[$siteRef])) {
            return $this->hosts[$siteRef];
        }

        $siteId = $this->map->localIdFor($siteRef);
        $hosts = [];

        if ($siteId !== null) {
            foreach (SiteDomain::query()->where('site_id', $siteId)->get(['id', 'domain', 'port']) as $domain) {
                $hosts[] = $this->host($domain->domain, $domain->port);
            }
        } else {
            foreach ($this->domainsInFile($siteRef) as $domain) {
                $hosts[] = $this->host(data_get($domain, 'attributes.domain'), data_get($domain, 'attributes.port'));
            }
        }

        return $this->hosts[$siteRef] = array_values(array_filter($hosts));
    }

    private function host(mixed $host, mixed $port): string
    {
        return is_string($host) ? strtolower($host) . (in_array($port, [null, 80, 443], true) || ! is_int($port) ? '' : ':' . $port) : '';
    }

    /**
     * The page that search engines are told is the main one. Another page is named by its number
     * on the other install, which is a different page here. An address elsewhere is named.
     *
     * @param  array<array-key, mixed>  $meta
     * @param  array<string, mixed>  $descriptor
     * @return array<array-key, mixed>
     */
    private function withoutForeignCanonical(array $meta, array $descriptor, string $page): array
    {
        // SEO Checks keeps the choice of the editor under a number of its own, and names the page again from it.
        if (($meta['canonical_pageable_id'] ?? $meta['canonical_page_id'] ?? null) !== null) {
            $this->notes->add('canonical_page', $page);
        }

        unset($meta['canonical_pageable_id'], $meta['canonical_pageable_type'], $meta['canonical_page_id']);
        $address = is_string($meta['canonical_url'] ?? null) ? trim($meta['canonical_url']) : '';

        if ($address !== '' && ! $this->staysOnSite($address, $this->siteRef($descriptor))) {
            $this->notes->add('canonical_leaves', $page, Str::limit(strip_tags($address), 300));
        }

        return $meta;
    }

    /**
     * A picture added with "Upload a file" is a path in the page's settings. The path of the other website
     * leads nowhere here, so it becomes the one the picture gets on this website.
     *
     * @param  array<array-key, mixed>  $meta
     * @param  array<string, mixed>  $descriptor
     * @return array<array-key, mixed>
     */
    private function withUploadedPicture(array $meta, array $descriptor, string $page, ?Page $existing): array
    {
        $path = UploadedPicture::pathIn($meta);

        if ($path === null) {
            return $meta;
        }

        $carried = $descriptor['uploaded_picture'] ?? null;

        if (UploadedPicture::isHere($path, $carried)) {
            return $meta;
        }

        $local = UploadedPicture::pathFor($carried);

        if ($local === null) {
            return $this->withoutUploadedPicture($meta, $page, $existing, $carried === null ? 'media' : 'picture_kind');
        }

        return [...$meta, 'image_source' => [...(array) ($meta['image_source'] ?? []), 'path' => $local]];
    }

    /** @param  array<string, mixed>  $descriptor */
    private function siteRef(array $descriptor): string
    {
        $ref = data_get($descriptor, 'shared_relations.site.ref');

        return is_string($ref) ? $ref : '';
    }

    /** @return list<array<string, mixed>> The web addresses the file gives a site. */
    private function domainsInFile(string $siteRef): array
    {
        $siteId = $this->relation($siteRef)['id'] ?? null;

        return array_values(array_filter(
            $this->relations(),
            static fn (array $relation): bool => ($relation['type'] ?? null) === 'site-domain' && data_get($relation, 'attributes.site_id') === $siteId,
        ));
    }

    private function siteLanguages(string $ref): ImportLanguages
    {
        $siteId = $this->map->localIdFor($ref);
        $site = $siteId === null ? null : Site::query()->find($siteId);

        if ($site instanceof Site) {
            return ImportLanguages::ofSite($site);
        }

        // A site the import still has to create gets the languages the file gives it.
        $codes = [$this->relationLanguage($this->relation($ref) ?? []), ...array_map($this->relationLanguage(...), $this->domainsInFile($ref))];

        return ImportLanguages::installedAmong(array_values(array_filter($codes, is_string(...))));
    }

    /** @param  array<string, mixed>  $relation */
    private function relationLanguage(array $relation): ?string
    {
        if (array_key_exists('language_code', $relation)) {
            return is_string($relation['language_code']) ? $relation['language_code'] : null;
        }

        $id = data_get($relation, 'attributes.language_id');

        return is_int($id) ? Language::query()->find($id)?->code : null;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @param  list<array<array-key, mixed>>  $addresses
     * @return list<ImportedWords>
     */
    private function words(array $descriptor, ImportLanguages $languages, ContentStructure $structure, array $addresses, string $page, ?Page $existing, bool $isPage = true): array
    {
        $rows = $this->rows($descriptor, 'owned_relations.translations');

        if ($rows === []) {
            if ($isPage) {
                $this->notes->add('no_words', $page);

                if (! array_key_exists('includes_translations', $this->package->manifest)) {
                    $this->notes->add('old_file');
                }
            }

            return [];
        }

        $words = [];

        foreach ($rows as $row) {
            $languageId = $languages->id($row['language_code'] ?? null);

            if ($languageId === null) {
                $this->notes->add('language', $page, $this->label($row['language_code'] ?? null));

                continue;
            }

            if ($this->tooLong($row)) {
                $this->notes->add('too_long', $page, $this->label($row['language_code'] ?? null));

                continue;
            }

            $current = $existing?->translations->firstWhere('language_id', $languageId);
            $current = $current instanceof Translation ? $current : null;

            try {
                $content = $this->content($row['content'] ?? null, $structure, $current, $page);
            } catch (ContentWidgetStateTraversalLimitExceeded) {
                $this->notes->add('too_long', $page, $this->label($row['language_code'] ?? null));

                continue;
            }

            $title = is_string($row['title'] ?? null) ? $this->cleaner->plain($row['title'], $page, $this->notes) : '';
            $title = $title === '' && $isPage ? Str::limit($page, self::MAX_TITLE, '') : $title;
            $meta = is_array($row['meta'] ?? null) ? array_filter($row['meta'], is_string(...), ARRAY_FILTER_USE_KEY) : [];
            $meta = $this->withoutTooLongHeading($meta, $page, $row['language_code'] ?? null);
            $meta = $this->withLocalMedia($this->cleaner->values($meta, $page, $this->notes));

            if ($isPage) {
                // An existing page keeps the address people already use for it.
                $meta['slug'] = $current instanceof Translation && is_string($current->slug)
                    ? $current->slug
                    : $this->slug($meta['slug'] ?? null, $addresses, $languageId, $title, $page);
            }

            $words[$languageId] = new ImportedWords($languageId, $title, $content, $meta);
        }

        if ($isPage && $words === []) {
            $this->notes->add('draft', $page);
        }

        return $existing instanceof Page && ! $this->fits($existing, $structure, array_keys($words), $page) ? [] : array_values($words);
    }

    /**
     * Whether a page that keeps some of its languages can take these words: one page holds
     * either blocks or formatted text, in all its languages.
     *
     * @param  list<int>  $languageIds
     */
    private function fits(Page $existing, ContentStructure $structure, array $languageIds, string $page): bool
    {
        if (($existing->content_structure ?? ContentStructure::Html) === $structure || $existing->translations->whereNotIn('language_id', $languageIds)->isEmpty()) {
            return true;
        }

        $this->notes->add('structure', $page);

        return false;
    }

    /** @return string|array<array-key, mixed>|null */
    private function content(mixed $content, ContentStructure $structure, ?Translation $current, string $page): string|array|null
    {
        if (in_array($content, [null, '', []], true)) {
            return null;
        }

        if ($structure === ContentStructure::Blocks && is_string($content)) {
            // Text that reads as blocks once stored gets the checks for blocks.
            $decoded = json_decode($content, true);
            $content = is_array($decoded) ? $decoded : $content;
        }

        if (is_string($content)) {
            $this->notePictures($content, $page);

            return $this->cleaner->text($content, $page, $this->notes);
        }

        if ($structure === ContentStructure::Blocks && is_array($content)) {
            $this->notePictures($content, $page);
            $stored = $current?->content;

            return $this->withLocalMedia($this->cleaner->blocks($content, is_array($stored) ? $stored : [], $page, $this->notes));
        }

        $this->notes->add('block_refused', $page);

        return null;
    }

    /** @param  string|array<array-key, mixed>  $content */
    private function notePictures(string|array $content, string $page): void
    {
        $found = false;
        $values = is_array($content) ? $content : [$content];

        array_walk_recursive($values, static function (mixed $value) use (&$found): void {
            $found = $found || (is_string($value) && preg_match('/<img\b|\A[^\s<>]+\.(?:avif|gif|jpe?g|png|svg|webp)\z/i', $value) === 1);
        });

        if ($found) {
            $this->notes->add('text_pictures', $page);
        }
    }

    /**
     * Blocks point at their pictures by uuid, and a stored picture gets a new one here.
     *
     * @template TValues of array<array-key, mixed>
     *
     * @param  TValues  $values
     * @return TValues
     */
    private function withLocalMedia(array $values): array
    {
        $uuids = [...$this->mediaUuids(), ...$this->ownPictureUuids()];

        if ($uuids !== []) {
            array_walk_recursive($values, static function (mixed &$value) use ($uuids): void {
                if (is_string($value)) {
                    $value = $uuids[$value] ?? $value;
                }
            });
        }

        return $values;
    }

    /** @return array<string, string> */
    private function mediaUuids(): array
    {
        if ($this->mediaUuids !== null) {
            return $this->mediaUuids;
        }

        $localIds = [];

        foreach ($this->relations() as $ref => $relation) {
            $uuid = data_get($relation, 'attributes.uuid');
            $localId = $this->map->localIdFor($ref);

            if (($relation['type'] ?? null) === 'media' && is_string($uuid) && $uuid !== '' && $localId !== null) {
                $localIds[$uuid] = $localId;
            }
        }

        $local = [];

        foreach (array_chunk(array_values($localIds), 1000) as $ids) {
            $local += Media::query()->whereKey($ids)->pluck('uuid', 'id')->all();
        }

        return $this->mediaUuids = array_filter(array_map(
            static fn (int|string $id): ?string => is_string($local[$id] ?? null) ? $local[$id] : null,
            $localIds,
        ));
    }

    /** @return array<string, string> */
    private function ownPictureUuids(): array
    {
        $uuids = [];

        foreach ($this->ownPictures as $ref => $media) {
            $uuid = data_get($this->relation($ref), 'attributes.uuid');

            if (is_string($uuid) && $uuid !== '' && is_string($media->uuid)) {
                $uuids[$uuid] = $media->uuid;
            }
        }

        return $uuids;
    }

    /** @param  list<array<array-key, mixed>>  $addresses */
    private function slug(mixed $slug, array $addresses, int $languageId, string $title, string $page): string
    {
        if (is_string($slug) && $this->isSlug($slug)) {
            return $slug;
        }

        if (is_string($slug) && $slug !== '') {
            $this->notes->add('address', $page);
        }

        foreach ($addresses as $address) {
            if (($address['type'] ?? null) === null && ($address['language_id'] ?? null) === $languageId && is_string($address['url'] ?? null)) {
                $last = $address['url'] === '/' ? '/' : basename($address['url']);

                if ($this->isSlug($last)) {
                    return $last;
                }
            }
        }

        // A page with no usable address must not land on "/", which is the home page.
        return Str::slug($title) ?: 'page-' . Str::lower(Str::random(8));
    }

    private function isSlug(string $slug): bool
    {
        return $slug === '/' || (mb_strlen($slug) <= self::MAX_ADDRESS && preg_match(self::SLUG, $slug) === 1);
    }

    /**
     * An address as a page may have it, or null. A page answers at a path of its own site, and
     * only a redirect leads anywhere.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>|null
     */
    private function address(array $row): ?array
    {
        $url = $row['url'] ?? null;
        $type = $row['type'] ?? null;

        if (! is_string($url) || mb_strlen($url) > self::MAX_ADDRESS || preg_match(self::PATH, $url) !== 1 || in_array('..', explode('/', $url), true)) {
            return null;
        }

        if ($type === null || $type === UrlTypeEnum::Alias->value) {
            return array_diff_key($row, ['target_url' => true, 'status_code' => true]);
        }

        $target = ($row['target_url'] ?? null) === '' ? null : ($row['target_url'] ?? null);
        $status = $row['status_code'] ?? RedirectStatusCodeEnum::Permanent->value;
        $mayLeadThere = $target === null || (is_string($target)
            && mb_strlen($target) <= self::MAX_TARGET
            && preg_match('~\A[^\x00-\x20"\'<>\\\\]+\z~u', $target) === 1
            && $this->targets->validate($target)->allowed());

        return $type === UrlTypeEnum::Redirect->value && is_int($status) && RedirectStatusCodeEnum::tryFrom($status) !== null && $mayLeadThere
            ? [...$row, 'target_url' => $target, 'status_code' => $status]
            : null;
    }

    /** @param  array<array-key, mixed>  $row */
    private function tooLong(array $row): bool
    {
        $limit = config('migration-assistant.limits.max_page_text_characters', 1_000_000);
        $limit = is_numeric($limit) ? (int) $limit : 1_000_000;

        $length = static fn (mixed $value): int => mb_strlen(is_string($value) ? $value : (string) json_encode($value));

        return $length($row['title'] ?? '') > self::MAX_TITLE
            || $length($row['content'] ?? '') > $limit
            || $length($row['meta'] ?? '') > $limit;
    }

    /**
     * A formatted heading has the same limit as in the page form. Without it the page shows its plain title, so the
     * other words are kept.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function withoutTooLongHeading(array $meta, string $page, mixed $language): array
    {
        foreach ([PageHeading::TITLE_KEY, PageHeading::HERO_TITLE_KEY] as $key) {
            if (PageHeading::isTooLong($meta[$key] ?? null)) {
                unset($meta[$key]);
                $this->notes->add('heading_too_long', $page, $this->label($language));
            }
        }

        return $meta;
    }

    /** @param  array<string, mixed>  $descriptor */
    private function structure(array $descriptor): ContentStructure
    {
        $structure = $descriptor['content_structure'] ?? null;

        return (is_string($structure) ? ContentStructure::tryFrom($structure) : null) ?? ContentStructure::Html;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @return list<int>
     */
    private function tagIds(array $descriptor, string $page): array
    {
        $ref = data_get($descriptor, 'shared_relations.site.ref');
        $siteId = is_string($ref) ? $this->map->localIdFor($ref) : null;
        $ids = [];

        foreach ($this->rows($descriptor, 'owned_relations.tags') as $row) {
            $taxonomy = is_string($row['taxonomy'] ?? null) ? $row['taxonomy'] : '';
            $slug = is_string($row['slug'] ?? null) ? $row['slug'] : '';
            $key = implode('|', [$siteId, $taxonomy, $slug]);

            if (! array_key_exists($key, $this->tags)) {
                $this->tags[$key] = $siteId === null ? null : Term::query()
                    ->where('slug', $slug)
                    ->whereHas('taxonomy', static fn (Builder $query): Builder => $query->where('site_id', $siteId)->where('key', $taxonomy))
                    ->first()?->id;
            }

            if ($this->tags[$key] === null) {
                $this->notes->add('tag', $page, $this->label($row['name'] ?? $slug));

                continue;
            }

            $ids[] = $this->tags[$key];
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @return list<string> The kinds of content that stay behind.
     */
    private function noteLeftBehind(array $descriptor, string $page, bool $creates): array
    {
        $counts = is_array($descriptor['left_behind'] ?? null) ? $descriptor['left_behind'] : [];
        $kinds = array_values(array_filter(
            array_keys(PageBelongings::LEFT_BEHIND),
            static fn (string $kind): bool => is_int($counts[$kind] ?? null) && $counts[$kind] > 0,
        ));

        $sections = $counts['sections'] ?? null;
        $pictures = $counts['section_pictures'] ?? null;

        foreach ($kinds as $kind) {
            $this->notes->add($kind, $page, amounts: $kind === 'sections' ? [
                'sections' => is_int($sections) ? $sections : 0,
                'pictures' => is_int($pictures) ? max(0, $pictures) : 0,
            ] : []);
        }

        $parentId = data_get($descriptor, 'attributes.parent_id');

        // An existing page keeps its place, so only a new one can lose the page above it.
        if ($creates && (is_int($parentId) || is_string($parentId)) && ! isset($this->pageIds()[$parentId])) {
            $this->noteWithoutParent($descriptor);
        }

        return $kinds;
    }

    /** @param  array<string, mixed>  $descriptor */
    private function parentOrNote(array $descriptor): Page|string
    {
        if (! array_key_exists('parent', $descriptor)) {
            $parentId = data_get($descriptor, 'attributes.parent_id');

            // Migration Assistant up to 1.0.61 did not name the page above.
            return (is_int($parentId) || is_string($parentId)) && isset($this->pageIds()[$parentId]) ? 'parent' : 'parent_unnamed';
        }

        $siteId = $this->map->localIdFor($this->siteRef($descriptor));

        if (! is_array($descriptor['parent']) || $siteId === null) {
            return 'parent';
        }

        $parent = array_filter($descriptor['parent'], is_string(...), ARRAY_FILTER_USE_KEY);

        // Thousands of pages can have the same parent. The first answer also keeps the note and the place the same.
        return $this->parents[$siteId . '|' . serialize($parent)] ??= $this->findParent($parent, $siteId);
    }

    /**
     * The page with the same uuid is the parent itself, wherever it answers by now and whichever page has
     * its old address. The addresses decide only when no page has that uuid.
     *
     * @param  array<string, mixed>  $parent
     */
    private function findParent(array $parent, int|string $siteId): Page|string
    {
        $importer = resolve(PageImportService::class);
        $pages = $importer->matchingPages(array_diff_key($parent, ['owned_relations' => true]), $siteId, $this);

        if ($pages->isEmpty()) {
            $pages = $importer->matchingPages($parent, $siteId, $this);
        }

        return $pages->count() > 1 ? 'parent_unsure' : ($pages->first() ?? 'parent');
    }

    /**
     * Finds the pictures that do not arrive, and those an updated page has already.
     *
     * @param  array<string, mixed>  $descriptor
     */
    private function pictures(array $descriptor, string $page, ?Page $existing): void
    {
        $bindings = is_array($descriptor['media_bindings'] ?? null) ? $descriptor['media_bindings'] : [];

        foreach ($bindings as $binding) {
            $ref = is_array($binding) ? ($binding['ref'] ?? null) : null;

            if (! is_string($ref)) {
                continue;
            }

            $relation = $this->relation($ref);

            if ($this->map->localIdFor($ref) === null && ($relation === null || ! in_array($relation['mime_type'] ?? null, array_keys(StoreImportedMediaAction::EXTENSIONS), true))) {
                $this->notePictureNotStored($descriptor, $ref);

                continue;
            }

            if (! $existing instanceof Page || $relation === null) {
                continue;
            }

            $collection = is_string($relation['collection_name'] ?? null) ? $relation['collection_name'] : 'default';
            $stored = Media::query()->whereMorphedTo('model', $existing)->where('collection_name', $collection)->get();
            $same = $stored->first(static fn (Media $media): bool => PictureBytes::same($media, $relation));

            if ($same instanceof Media) {
                $this->ownPictures[$ref] = $same;

                // The picture stays on the live page while a draft is open, and visitors see it there.
                if (PageReviewGuard::stagesNewRecords() && ! PageReviewGuard::isStagedCopy($existing) && PictureDetails::differ($same, $relation)) {
                    $this->notes->add('picture_details', $page);
                }
            } elseif ($stored->isNotEmpty() && $existing->getMediaCollection($collection)?->singleFile === true) {
                // An import never takes a picture away: nothing keeps the old one to go back to.
                $this->unusedPictures[$ref] = true;
                $this->notes->add('picture_kept', $page);
            }
        }
    }

    /** @return array<int|string, true> The pages in the file, by the number they had there. */
    private function pageIds(): array
    {
        if ($this->pageIds !== null) {
            return $this->pageIds;
        }

        $this->pageIds = [];

        foreach ($this->package->payload as $path => $contents) {
            $id = str_starts_with($path, 'pages/') ? data_get(json_decode($contents, true), 'id') : null;

            if (is_int($id) || is_string($id)) {
                $this->pageIds[$id] = true;
            }
        }

        return $this->pageIds;
    }

    /** @return array<string, array<string, mixed>> */
    private function relations(): array
    {
        if ($this->relations !== null) {
            return $this->relations;
        }

        $this->relations = [];

        foreach ($this->package->payload as $path => $contents) {
            $relation = str_starts_with($path, 'relations/') ? json_decode($contents, true) : null;

            if (is_array($relation) && is_string($relation['ref'] ?? null)) {
                $this->relations[$relation['ref']] = array_filter($relation, is_string(...), ARRAY_FILTER_USE_KEY);
            }
        }

        return $this->relations;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @param  string  $place  where the page's file holds the rows, as a dotted path
     * @return list<array<array-key, mixed>>
     */
    private function rows(array $descriptor, string $place): array
    {
        $rows = data_get($descriptor, $place);

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    private function label(mixed $value): string
    {
        return is_scalar($value) && (string) $value !== '' ? Str::limit(strip_tags((string) $value), 100) : '?';
    }
}
