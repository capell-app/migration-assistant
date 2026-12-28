<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Runs an import as the person it was started for. A command signs nobody in, so every check on the way asked about
 * nobody and refused. Now each one asks about this person, and nobody gains a right that they do not hold.
 */
final class ImportActor
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $import
     * @param  int|null  $siteId  The one site it writes to. Roles can belong to a site, and a command has none selected.
     * @return TResult
     */
    public static function run(?Authenticatable $actor, Closure $import, ?int $siteId = null): mixed
    {
        if (! $actor instanceof Authenticatable) {
            return $import();
        }

        $signedIn = Auth::guard()->user();
        Auth::guard()->setUser($actor);

        try {
            return self::needsSite($actor, $siteId)
                ? PermissionTeamContext::run($siteId, $import, $actor instanceof Model ? $actor : null)
                : $import();
        } finally {
            if ($signedIn instanceof Authenticatable) {
                Auth::guard()->setUser($signedIn);
            } else {
                Auth::guard()->forgetUser();
            }
        }
    }

    /** Somebody who works on every site holds their rights outside any one of them. */
    private static function needsSite(Authenticatable $actor, ?int $siteId): bool
    {
        return $siteId !== null
            && (config('permission.teams') === true || InstallMode::isEmbedded())
            && (string) PermissionTeamContext::activeTeamId() !== (string) $siteId
            && ! SiteAccess::forActor($actor)->isGlobal();
    }
}
