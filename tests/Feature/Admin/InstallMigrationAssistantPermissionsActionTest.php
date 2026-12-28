<?php

declare(strict_types=1);

use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Manifest\MigrationAssistantPermissionsContribution;
use Spatie\Permission\Models\Permission;

it('installs the full migration-assistant permission matrix', function (): void {
    InstallMigrationAssistantPermissionsAction::run();

    $installed = Permission::query()
        ->whereIn('name', InstallMigrationAssistantPermissionsAction::permissionNames())
        ->pluck('name')
        ->all();

    expect($installed)
        ->toEqualCanonicalizing(InstallMigrationAssistantPermissionsAction::permissionNames());
});

it('registers every permission listed in plan section 6.9', function (): void {
    $expected = [
        'page.export',
        'page.import',
        'page.import.update-shared-relations',
        'page.import.publish-live',
        'import-session.view',
        'import-session.cancel',
        'import-session.retry',
        'import-session.rollback',
        'import-session.legal-hold',
        'View:ImportPagesPage',
    ];

    expect(InstallMigrationAssistantPermissionsAction::permissionNames())
        ->toEqualCanonicalizing($expected);
});

it('uses the migration-assistant permission enum as the source of truth', function (): void {
    expect(InstallMigrationAssistantPermissionsAction::permissionNames())
        ->toEqualCanonicalizing(MigrationAssistantPermission::names());
});

it('keeps manifest permissions traceable to the enum', function (): void {
    $manifestJson = file_get_contents(dirname(__DIR__, 3) . '/capell.json');

    $manifest = json_decode(
        $manifestJson !== false ? $manifestJson : '{}',
        true,
    );

    expect($manifest['permissions'] ?? [])->toEqualCanonicalizing(MigrationAssistantPermission::names());
});

it('is idempotent when invoked repeatedly', function (): void {
    InstallMigrationAssistantPermissionsAction::run();
    InstallMigrationAssistantPermissionsAction::run();

    $expected = count(InstallMigrationAssistantPermissionsAction::permissionNames());
    $actual = Permission::query()
        ->whereIn('name', InstallMigrationAssistantPermissionsAction::permissionNames())
        ->count();

    expect($actual)->toBe($expected);
});

/*
 * Core gives a permission, at install and at an upgrade, only to the default roles its declaration names. Importing is a
 * tool of the whole install, so the Import pages screen and the right to import stay with the owner: no Administrator,
 * Editor or Author gains them until an owner gives them.
 */
it('names no default role for any permission, the Import pages screen included', function (): void {
    $roles = [];

    foreach ((new MigrationAssistantPermissionsContribution)->permissions()->permissions as $permission) {
        $roles[$permission->key] = $permission->defaultRoles;
    }

    expect(array_keys(array_filter($roles)))->toBe([])
        ->and($roles)->toHaveKeys(['View:ImportPagesPage', 'page.import']);
});
