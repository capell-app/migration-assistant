<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Admin\Actions\RestoreDeletedTranslationForLanguageAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Data\ImportedPageContents;
use Capell\MigrationAssistant\Data\ImportedWords;
use Capell\MigrationAssistant\Support\PictureDetails;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Throwable;

/** Stores what {@see ImportedPageReader} read, and keeps the versions an update replaces. */
final readonly class ImportedPageWriter
{
    public function __construct(
        private PageRevisionBatch $versions,
        private EventSourcedRegistry $registry,
    ) {}

    /** One page has either blocks or formatted text, so the page follows the words it gets. */
    public function words(Page $page, ImportedPageContents $contents): void
    {
        if ($contents->words === []) {
            return;
        }

        if (($page->content_structure ?? ContentStructure::Html) !== $contents->structure) {
            $default = $page->blueprint->content_structure ?? ContentStructure::Html;
            $page->forceFill([
                'content_structure_override' => $contents->structure === $default ? null : $contents->structure->value,
            ])->save();
        }

        $this->translations($page, $contents->words);
    }

    /** @param  list<ImportedWords>  $words */
    public function translations(Page|Media|Site $owner, array $words): void
    {
        foreach ($words as $language) {
            // A deleted translation still holds its language, so it comes back with the new words.
            RestoreDeletedTranslationForLanguageAction::run($owner->translations()->getQuery(), $language->languageId);

            $translation = $owner->translations()->where('language_id', $language->languageId)->first()
                ?? $owner->translations()->make(['language_id' => $language->languageId]);
            $translation->setRelation('translatable', $owner);
            $translation->fill([
                'title' => $language->title,
                'content' => $language->content,
                'meta' => $language->meta,
            ])->save();
        }
    }

    /** @param  list<int>  $tagIds */
    public function tags(Page $page, array $tagIds): void
    {
        $held = $page->terms()->allRelatedIds()->all();

        foreach (array_values(array_diff($tagIds, $held)) as $index => $tagId) {
            $page->terms()->attach($tagId, ['position' => count($held) + $index]);
        }
    }

    /**
     * Saving a new page's words gives it an address made from its place and title. Where the
     * file has one for that language, the page answers there, and only there.
     */
    public function makeRoomForAddress(Page $page, mixed $languageId, mixed $url): void
    {
        PageUrl::query()
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->id)
            ->where('language_id', $languageId)
            ->whereNull('type')
            ->where('url', '!=', $url)
            ->get()
            ->each(static fn (PageUrl $address): ?bool => $address->forceDelete());
    }

    /**
     * The order, focal point and cropping of a picture, and its text in each language.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<ImportedWords>  $words
     * @param  bool  $withDetails  False for a picture on the live page while a draft is open: the draft can hold its text only.
     */
    public function media(Media $media, array $relation, array $words, bool $withDetails = true): void
    {
        if ($withDetails) {
            PictureDetails::apply($media, $relation);

            if ($media->isDirty()) {
                $media->save();
            }
        }

        $this->translations($media, $words);
    }

    /** Makes the smaller versions a page shows, once the picture is really there. */
    public function sizes(int|string $mediaId): void
    {
        DB::afterCommit(static function () use ($mediaId): void {
            try {
                resolve(FileManipulator::class)->createDerivedFiles(Media::query()->whereKey($mediaId)->firstOrFail());
            } catch (Throwable $exception) {
                // The pages are written by now, and the original still shows.
                report($exception);
            }
        });
    }

    /** Keeps the page as it is now, to go back to. */
    public function versionBefore(Page $page): void
    {
        if ($this->hasVersions($page)) {
            RecordPageVersionAction::run($page, PageVersionSource::Import, (string) __('migration-assistant::imports.version_before'));
        }
    }

    /** Records the page as the import leaves it, once, when the whole import has been written. */
    public function versionAfter(Page $page): void
    {
        if (! $this->hasVersions($page)) {
            return;
        }

        $this->versions->defer($page::class . ':' . $page->id, static function () use ($page): void {
            $page = Page::query()->withoutGlobalScopes()->find($page->getKey());

            if ($page instanceof Page) {
                RecordPageVersionAction::run($page, PageVersionSource::Import, (string) __('migration-assistant::imports.version_after'));
            }
        });
    }

    /** Takes a page that did not arrive whole out of visitors' sight. */
    public function hide(int|string $pageId): void
    {
        Page::query()->whereKey($pageId)->update(['visible_from' => PublishSentinel::draftValue()]);
    }

    /** A copy staged for review keeps its history in the workspace it is staged in. */
    private function hasVersions(Page $page): bool
    {
        return $this->registry->isRegistered($page) && ! PageReviewGuard::isStagedCopy($page);
    }
}
