<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Actions;

use Capell\Core\Enums\Install\InstallMode;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Permission;

/**
 * Idempotently install the migration-assistant permission matrix described in
 * §6.9 of the recovery-center plan. Running it repeatedly is safe -
 * existing rows are located via `firstOrCreate`.
 *
 * The permission names are the stable public contract; roles are left
 * to the application seeder so each install can map them onto its own
 * tiering.
 */
class InstallMigrationAssistantPermissionsAction
{
    use AsFake;
    use AsObject;

    public const string PERMISSION_PAGE_EXPORT = 'page.export';

    public const string PERMISSION_PAGE_IMPORT = 'page.import';

    public const string PERMISSION_PAGE_IMPORT_UPDATE_SHARED = 'page.import.update-shared-relations';

    public const string PERMISSION_PAGE_IMPORT_PUBLISH_LIVE = 'page.import.publish-live';

    public const string PERMISSION_IMPORT_SESSION_VIEW = 'import-session.view';

    public const string PERMISSION_IMPORT_SESSION_CANCEL = 'import-session.cancel';

    public const string PERMISSION_IMPORT_SESSION_RETRY = 'import-session.retry';

    public const string PERMISSION_IMPORT_SESSION_ROLLBACK = 'import-session.rollback';

    /**
     * @return list<string>
     */
    public static function permissionNames(): array
    {
        return MigrationAssistantPermission::names();
    }

    public function handle(string $guardName = 'web'): void
    {
        // Inside an application's own panel the role tables are the application's, and Capell never writes to them.
        if (InstallMode::isEmbedded()) {
            return;
        }

        $permissionTable = config('permission.table_names.permissions', 'permissions');

        if (! is_string($permissionTable) || ! Schema::hasTable($permissionTable)) {
            return;
        }

        foreach (MigrationAssistantPermission::cases() as $permission) {
            Permission::query()->firstOrCreate([
                'name' => $permission->value,
                'guard_name' => $guardName,
            ]);
        }
    }
}
