<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Policies;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Illuminate\Contracts\Auth\Authenticatable;
use Throwable;

class ImportSessionPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return $this->isGlobalAdmin($user)
            && $this->canViewImportSessions($user);
    }

    public function view(Authenticatable $user, ImportSession $importSession): bool
    {
        return $this->isGlobalAdmin($user)
            && $this->canViewImportSessions($user);
    }

    public function create(Authenticatable $user): bool
    {
        return false;
    }

    public function update(Authenticatable $user, ImportSession $importSession): bool
    {
        return false;
    }

    public function delete(Authenticatable $user, ImportSession $importSession): bool
    {
        return false;
    }

    public function deleteAny(Authenticatable $user): bool
    {
        return false;
    }

    private function isGlobalAdmin(Authenticatable $user): bool
    {
        try {
            return resolve(UserAccess::class)->isGlobalAdministrator($user) || SiteScope::isGlobalActor($user);
        } catch (Throwable) {
            return false;
        }
    }

    private function canViewImportSessions(Authenticatable $user): bool
    {
        try {
            return resolve(UserAccess::class)->hasPermission($user, MigrationAssistantPermission::ImportSessionView->value);
        } catch (Throwable) {
            return false;
        }
    }
}
