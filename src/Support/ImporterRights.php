<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * What the person importing may do on the site the content goes to. A file brings content and
 * never a right, so each question is the one the admin asks when the same is done there by hand.
 * With nobody signed in, the answer is no.
 */
final readonly class ImporterRights
{
    /** Stands for a site the import still has to create, where nobody holds a role yet. */
    public const int SITE_TO_CREATE = -1;

    /** Whether visitors would see this page as the import leaves it before somebody who may publish has agreed. */
    public function needsReview(Page $page, ?Authenticatable $importer = null): bool
    {
        // An open draft holds everything the import writes until somebody publishes it.
        return ! PageReviewGuard::stagesNewRecords()
            && PageReviewGuard::requiresReview($importer ?? auth()->user(), $page);
    }

    public function mayAddRedirects(int $siteId): bool
    {
        return $this->mayOn($siteId, 'createRedirect', PageUrl::class);
    }

    /** Whether a page may answer at a second address as well. */
    public function mayAddAddresses(int $siteId): bool
    {
        return $this->mayOn($siteId, 'create', PageUrl::class);
    }

    public function mayAddDomains(Site $site): bool
    {
        return $this->mayOn($site->id, 'create', [SiteDomain::class, $site]);
    }

    public function mayCreateSites(): bool
    {
        return Gate::allows('create', Site::class);
    }

    private function mayOn(int $siteId, string $ability, mixed $arguments): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return false;
        }

        $ask = static fn (): bool => Gate::forUser($actor)->allows($ability, $arguments);

        // Roles belong to a site, so the site the pages go to decides, not the one this person has selected.
        if ((! config('permission.teams') && ! InstallMode::isEmbedded())
            || $siteId === (int) PermissionTeamContext::activeTeamId()
            || SiteAccess::forActor($actor)->isGlobal()) {
            return $ask();
        }

        return PermissionTeamContext::run($siteId, $ask, $actor instanceof Model ? $actor : null);
    }
}
