<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

/**
 * What an import leaves out or changes, collected page by page and said once per kind. The
 * preview and the result fill it from the same reading of the file, so they say the same.
 */
final class ImportNotes
{
    private const int NAMED_PAGES = 10;

    /** @var array<string, array<string, array<string, true>>> kind => detail => page names */
    private array $pages = [];

    /** @var array<string, array<string, int>> kind => what => how many, over all pages */
    private array $amounts = [];

    /**
     * The notes a finished import left in its stored result.
     *
     * @return list<string>
     */
    public static function from(mixed $resultSummary): array
    {
        $notes = is_array($resultSummary) ? ($resultSummary['notes'] ?? null) : null;

        return is_array($notes) ? array_values(array_filter($notes, is_string(...))) : [];
    }

    /** @param  array<string, int>  $amounts */
    public function add(string $kind, string $page = '', string $detail = '', array $amounts = []): void
    {
        foreach ($amounts as $what => $amount) {
            $this->amounts[$kind][$what] = ($this->amounts[$kind][$what] ?? 0) + $amount;
        }

        $this->pages[$kind][$detail][$page] = true;
    }

    /** @return list<string> */
    public function messages(): array
    {
        $messages = [];

        foreach ($this->pages as $kind => $details) {
            foreach ($details as $detail => $pages) {
                $messages[] = $this->message($kind, (string) $detail, $this->names(array_map(strval(...), array_keys($pages))));
            }
        }

        return $messages;
    }

    /** @param  list<string>  $pages */
    private function names(array $pages): string
    {
        $named = implode(', ', array_slice($pages, 0, self::NAMED_PAGES));
        $more = count($pages) - self::NAMED_PAGES;

        return $more > 0
            ? (string) __('migration-assistant::imports.notes.and_more', ['pages' => $named, 'count' => $more])
            : $named;
    }

    private function message(string $kind, string $detail, string $pages): string
    {
        $replace = ['detail' => $detail, 'pages' => $pages];

        // Literal keys keep every note visible to the translation drift check.
        return (string) match ($kind) {
            'address' => __('migration-assistant::imports.notes.address', $replace),
            'address_in_use' => __('migration-assistant::imports.notes.address_in_use', $replace),
            'advanced' => __('migration-assistant::imports.notes.advanced', $replace),
            'ai_search' => __('migration-assistant::imports.notes.ai_search', $replace),
            'alias_right' => __('migration-assistant::imports.notes.alias_right', $replace),
            'attachments' => __('migration-assistant::imports.notes.attachments', $replace),
            'block_refused' => __('migration-assistant::imports.notes.block_refused', $replace),
            'block_unknown' => __('migration-assistant::imports.notes.block_unknown', $replace),
            'campaigns' => __('migration-assistant::imports.notes.campaigns', $replace),
            'canonical_leaves' => __('migration-assistant::imports.notes.canonical_leaves', $replace),
            'canonical_page' => __('migration-assistant::imports.notes.canonical_page', $replace),
            'comments' => __('migration-assistant::imports.notes.comments', $replace),
            'documents' => __('migration-assistant::imports.notes.documents', $replace),
            'draft' => __('migration-assistant::imports.notes.draft', $replace),
            'domain_language' => __('migration-assistant::imports.notes.domain_language', $replace),
            'domain_right' => __('migration-assistant::imports.notes.domain_right', $replace),
            'heading_too_long' => __('migration-assistant::imports.notes.heading_too_long', $replace),
            'language' => __('migration-assistant::imports.notes.language', $replace),
            'language_number' => __('migration-assistant::imports.notes.language_number', $replace),
            'media' => __('migration-assistant::imports.notes.media', $replace),
            'menus' => __('migration-assistant::imports.notes.menus', $replace),
            'no_words' => __('migration-assistant::imports.notes.no_words', $replace),
            'notes' => __('migration-assistant::imports.notes.notes', $replace),
            'old_file' => __('migration-assistant::imports.notes.old_file', $replace),
            'parent' => __('migration-assistant::imports.notes.parent', $replace),
            'parent_unnamed' => __('migration-assistant::imports.notes.parent_unnamed', $replace),
            'parent_unsure' => __('migration-assistant::imports.notes.parent_unsure', $replace),
            'picture_details' => __('migration-assistant::imports.notes.picture_details', $replace),
            'picture_kept' => __('migration-assistant::imports.notes.picture_kept', $replace),
            'picture_kind' => __('migration-assistant::imports.notes.picture_kind', $replace),
            'polls' => __('migration-assistant::imports.notes.polls', $replace),
            'products' => __('migration-assistant::imports.notes.products', $replace),
            'redirect_leaves' => __('migration-assistant::imports.notes.redirect_leaves', $replace),
            'redirect_refused' => __('migration-assistant::imports.notes.redirect_refused', $replace),
            'redirect_right' => __('migration-assistant::imports.notes.redirect_right', $replace),
            'properties' => __('migration-assistant::imports.notes.properties', $replace),
            'review_draft' => __('migration-assistant::imports.notes.review_draft', $replace),
            'review_kept' => __('migration-assistant::imports.notes.review_kept', $replace),
            'waiting_changes' => __('migration-assistant::imports.notes.waiting_changes', $replace),
            'sections' => __('migration-assistant::imports.notes.sections', ['left' => $this->sectionsLeft(), ...$replace]),
            'site' => __('migration-assistant::imports.notes.site', $replace),
            'structure' => __('migration-assistant::imports.notes.structure', $replace),
            'tag' => __('migration-assistant::imports.notes.tag', $replace),
            'text_pictures' => __('migration-assistant::imports.notes.text_pictures', $replace),
            'theme' => __('migration-assistant::imports.notes.theme', $replace),
            'theme_number' => __('migration-assistant::imports.notes.theme_number', $replace),
            'too_long' => __('migration-assistant::imports.notes.too_long', $replace),
            'unsafe' => __('migration-assistant::imports.notes.unsafe', $replace),
            default => $pages,
        };
    }

    /** "3 sections" or "3 sections with 2 pictures". */
    private function sectionsLeft(): string
    {
        ['sections' => $sections, 'pictures' => $pictures] = ($this->amounts['sections'] ?? []) + ['sections' => 0, 'pictures' => 0];
        $left = trans_choice('migration-assistant::imports.notes.sections_left', $sections);

        return $pictures === 0 ? $left : (string) __('migration-assistant::imports.notes.sections_with_pictures', [
            'sections' => $left,
            'pictures' => trans_choice('migration-assistant::imports.notes.pictures_left', $pictures),
        ]);
    }
}
