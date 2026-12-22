<?php

declare(strict_types=1);

use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

it('registers the import sessions resource from the migration-assistant package', function (): void {
    expect(ImportSessionResource::shouldRegisterWithPanel())->toBeTrue();
});

it('keeps import job records out of the admin-wide search', function (): void {
    test()->actingAsAdmin();

    expect(ImportSessionResource::canAccess())->toBeTrue()
        ->and(ImportSessionResource::canGloballySearch())->toBeFalse();
});
