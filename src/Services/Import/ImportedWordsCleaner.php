<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Admin\Actions\Widgets\EnforceAdvancedContentWidgetSettingsAction;
use Capell\Admin\Actions\Widgets\NormalizeContentWidgetStateAction;
use Capell\Admin\Support\Widgets\UnavailableContentWidgetState;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Support\CapellSiteSpecConstraints;
use Capell\Core\Support\SiteSpec\SiteSpecPageContent;
use Capell\MigrationAssistant\Support\ImportNotes;

/**
 * Makes words from a file as safe as words typed in the page editor: the same HTML cleaning, the
 * same block checks and the rights of the person who imports. Nothing in the file is believed.
 */
final readonly class ImportedWordsCleaner
{
    private const string MARKUP = '/<[a-z!\/?]/i';

    public function __construct(
        private SanitizesPublicHtml $html,
        private WidgetDiscovery $widgets,
    ) {}

    /** A field that never holds markup, such as a title. */
    public function plain(string $value, string $page, ImportNotes $notes): string
    {
        $value = $this->text($value, $page, $notes);

        return trim(preg_match(self::MARKUP, $value) === 1 ? strip_tags($value) : $value);
    }

    public function text(string $value, string $page, ImportNotes $notes): string
    {
        if (SiteSpecPageContent::isScriptUrl($value)) {
            $notes->add('unsafe', $page);

            return '';
        }

        // Text without tags, such as "a < b", is kept as it was written.
        if (preg_match(self::MARKUP, $value) !== 1) {
            return $value;
        }

        $clean = $this->html->sanitize($value, HtmlSanitizerProfile::RichText);

        if ($this->lostCode($value, $clean)) {
            $notes->add('unsafe', $page);
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public function values(array $values, string $page, ImportNotes $notes): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->values($value, $page, $notes);
            } elseif (is_string($value)) {
                $values[$key] = $this->text($value, $page, $notes);
            }
        }

        return $values;
    }

    /**
     * Blocks as the page editor would store them for the person importing.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  array<array-key, mixed>  $stored  The blocks the page has now, whose protected settings stay.
     * @return list<mixed>
     */
    public function blocks(array $blocks, array $stored, string $page, ImportNotes $notes): array
    {
        $registered = array_keys($this->widgets->registeredWidgets());
        $blocks = UnavailableContentWidgetState::restore($blocks, $registered);
        $blocks = $this->values($this->readableBlocks(array_values($blocks), true, $registered, $page, $notes), $page, $notes);
        $blocks = NormalizeContentWidgetStateAction::run($blocks);
        $allowed = EnforceAdvancedContentWidgetSettingsAction::run($stored, $blocks);

        if ($this->withoutEmpty($allowed) !== $this->withoutEmpty($blocks)) {
            $notes->add('advanced', $page);
        }

        return array_values($allowed);
    }

    /**
     * Drops what is not a block, at any depth, and names blocks this site cannot show.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $registered
     * @return array<array-key, mixed>
     */
    private function readableBlocks(array $values, bool $onlyBlocks, array $registered, string $page, ImportNotes $notes): array
    {
        $list = array_is_list($values);

        foreach ($values as $key => $value) {
            $type = is_array($value) ? ($value['type'] ?? null) : null;
            $isBlock = is_string($type) && is_array($value) && is_array($value['data'] ?? null);

            if (($onlyBlocks && ! $isBlock) || ($isBlock && preg_match('/' . CapellSiteSpecConstraints::BLOCK_TYPE_PATTERN . '/D', $type) !== 1)) {
                $notes->add('block_refused', $page);
                unset($values[$key]);

                continue;
            }

            if ($isBlock && ! in_array($type, $registered, true)) {
                $notes->add('block_unknown', $page, $type);
            }

            if (is_array($value)) {
                $values[$key] = $this->readableBlocks($value, false, $registered, $page, $notes);
            }
        }

        return $list ? array_values($values) : $values;
    }

    /**
     * Whether cleaning took out something that could run or load, not only the inline styles and
     * editor markers that a public page never shows anyway.
     */
    private function lostCode(string $before, string $after): bool
    {
        if (preg_match('/<[^>]*[\s"\'\/]on[a-z]+\s*=/i', $before) === 1 || preg_match('/(?:java|vb)script\s*:/i', $before) === 1) {
            return true;
        }

        return array_diff($this->tags($before), $this->tags($after)) !== [];
    }

    /** @return list<string> */
    private function tags(string $html): array
    {
        preg_match_all('/<([a-z][a-z0-9-]*)/i', $html, $matches);

        return array_values(array_unique(array_map(strtolower(...), $matches[1])));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function withoutEmpty(array $values): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = is_array($value) ? $this->withoutEmpty($value) : $value;

            if ($values[$key] === null || $values[$key] === []) {
                unset($values[$key]);
            }
        }

        ksort($values);

        return $values;
    }
}
