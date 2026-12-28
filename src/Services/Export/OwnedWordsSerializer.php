<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Export;

use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a page, a site or a picture says, in every language, as a file carries it: languages by
 * their code, because their numbers mean something else on another install.
 */
final class OwnedWordsSerializer
{
    /** @var array<int|string, string>|null */
    private ?array $codes = null;

    public function languageCode(mixed $languageId): ?string
    {
        if ($this->codes === null) {
            $this->codes = [];

            foreach (Language::query()->withTrashed()->get(['id', 'code']) as $language) {
                $this->codes[$language->id] = $language->code;
            }
        }

        return is_int($languageId) || is_string($languageId) ? ($this->codes[$languageId] ?? null) : null;
    }

    /**
     * @return list<array{language_code: string|null, title: string|null, content: mixed, meta: array<array-key, mixed>}>
     */
    public function translations(Page|Site|Media $owner): array
    {
        $translations = $owner->loadMissing('translations')->getRelation('translations');
        $words = [];

        foreach ($translations instanceof Collection ? $translations : [] as $translation) {
            if (! $translation instanceof Translation) {
                continue;
            }

            $words[] = [
                'language_code' => $this->languageCode($translation->language_id),
                'title' => $translation->title,
                // Blocks leave as blocks and HTML as HTML; the page's own structure decides which this is.
                'content' => $translation->setRelation('translatable', $owner)->content,
                'meta' => is_array($translation->meta) ? $translation->meta : [],
            ];
        }

        return $words;
    }

    /** @return list<array{taxonomy: string|null, slug: string, name: string}> */
    public function tags(Page $page): array
    {
        $page->loadMissing('terms.taxonomy');

        return array_values($page->terms->map(static fn (Term $term): array => [
            'taxonomy' => $term->taxonomy?->key,
            'slug' => $term->slug,
            'name' => $term->name,
        ])->all());
    }
}
