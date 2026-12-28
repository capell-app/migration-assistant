<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Services\Import;

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;

/**
 * Summary of a single import run. Stored back on the ImportSession so the
 * wizard can show what happened after the Execute step and so operators
 * have an auditable trail of what an archive touched.
 */
final readonly class ImportExecutionReport
{
    /**
     * @param  array<int, string>  $errors
     * @param  list<array{entry: string, phase: string, message: string}>  $structuredErrors
     * @param  array<int, int|string>  $createdPageIds
     * @param  array<int, int|string>  $createdSiteIds
     * @param  array<int, int|string>  $createdSiteDomainIds
     * @param  array<int, int|string>  $updatedPageIds  Existing pages written to; a rollback must not delete them.
     * @param  list<string>  $notes  What was left out or changed on the way, for the person who imported.
     */
    public function __construct(
        public int $pagesCreated,
        public int $pagesSkipped,
        public array $createdPageIds,
        public array $errors,
        public int $pageUrlsCreated = 0,
        public int $mediaReassigned = 0,
        public array $createdSiteIds = [],
        public array $createdSiteDomainIds = [],
        public array $structuredErrors = [],
        public array $updatedPageIds = [],
        public array $notes = [],
    ) {}

    /** A file that was not imported at all. */
    public static function refused(string $reason): self
    {
        return new self(pagesCreated: 0, pagesSkipped: 0, createdPageIds: [], errors: [$reason]);
    }

    public function isSuccess(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'pages_created' => $this->pagesCreated,
            'pages_updated' => count($this->updatedPageIds),
            'pages_skipped' => $this->pagesSkipped,
            'page_urls_created' => $this->pageUrlsCreated,
            'media_reassigned' => $this->mediaReassigned,
            'created_page_ids' => $this->createdPageIds,
            'updated_page_ids' => $this->updatedPageIds,
            'created_site_ids' => $this->createdSiteIds,
            'created_site_domain_ids' => $this->createdSiteDomainIds,
            'notes' => $this->notes,
            'errors' => $this->errors,
            'structured_errors' => $this->structuredErrors,
        ];
    }

    /**
     * @return list<array{class: class-string, id: int|string}>
     */
    public function createdModels(): array
    {
        $pages = array_map(
            static fn (int|string $id): array => [
                'class' => Page::class,
                'id' => $id,
            ],
            $this->createdPageIds,
        );

        $sites = array_map(
            static fn (int|string $id): array => [
                'class' => Site::class,
                'id' => $id,
            ],
            $this->createdSiteIds,
        );

        $siteDomains = array_map(
            static fn (int|string $id): array => [
                'class' => SiteDomain::class,
                'id' => $id,
            ],
            $this->createdSiteDomainIds,
        );

        return [
            ...$pages,
            ...$sites,
            ...$siteDomains,
        ];
    }
}
