<?php

declare(strict_types=1);

use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Support\InPlaceMariaDbSeries;
use Illuminate\Foundation\Auth\User;

/** @return array<string, mixed> */
function inPlaceSeriesPlan(string $capability, bool $dedicated = true): array
{
    return [
        'version' => 1,
        'capability' => $capability,
        'logical_connection' => 'inplace_inspector',
        'reader_connection' => 'inplace_reader',
        'writer_connection' => 'inplace_writer',
        'source_tables' => ['settings'],
        'targets' => [User::class => 'capell_settings'],
        'storage' => ['import_sessions' => 'capell_import_sessions'],
        'read_tables' => ['capell_settings', 'settings'],
        'configuration_keys' => ['voyager-importer.in_place'],
        'proof_digest' => str_repeat('a', 64),
        ...($dedicated ? ['execution_mode' => 'dedicated-process'] : []),
    ];
}

it('accepts only the proven MariaDB release series', function (mixed $version, ?string $series): void {
    expect(InPlaceMariaDbSeries::fromVersion($version))->toBe($series);
})->with([
    'MariaDB 10.11 without a suffix' => ['10.11.19-MariaDB', '10.11'],
    'MariaDB 10.11 Ubuntu build' => ['10.11.6-MariaDB-1:10.11.6+maria~ubu2204', '10.11'],
    'MariaDB 11.8 Debian build on web2' => ['11.8.10-MariaDB-deb13', '11.8'],
    'MariaDB 10.11 with binary logging' => ['10.11.19-MariaDB-log', '10.11'],
    'the replication handshake prefix' => ['5.5.5-10.11.19-MariaDB', null],
    'MariaDB 11.4 is unproven' => ['11.4.5-MariaDB', null],
    'MariaDB 11.80 is not 11.8' => ['11.80.1-MariaDB', null],
    'MariaDB 110.11 is not 10.11' => ['110.11.1-MariaDB', null],
    'MariaDB 12.0 is unproven' => ['12.0.2-MariaDB', null],
    'a trailing word after the vendor' => ['11.8.10-MariaDBX', null],
    'MySQL' => ['8.0.36', null],
    'no version' => [null, null],
]);

it('takes the one series every restricted profile reported', function (): void {
    expect(InPlaceMariaDbSeries::agreed(['11.8', '11.8', '11.8']))->toBe('11.8')
        ->and(InPlaceMariaDbSeries::agreed(['10.11', '10.11', '10.11']))->toBe('10.11');
});

it('refuses restricted profiles that report different release series', function (string $inspector, string $reader, string $writer): void {
    expect(fn (): string => InPlaceMariaDbSeries::agreed([$inspector, $reader, $writer]))
        ->toThrow(ImportRefusedException::class, 'The restricted profiles report different MariaDB release series.');
})->with([
    'the writer on another series' => ['10.11', '10.11', '11.8'],
    'the inspector on another series' => ['11.8', '10.11', '10.11'],
]);

it('refuses an empty profile list', function (): void {
    expect(fn (): string => InPlaceMariaDbSeries::agreed([]))
        ->toThrow(ImportRefusedException::class, 'The restricted profiles report different MariaDB release series.');
});

it('refuses profiles on an unproven server even when they agree', function (): void {
    expect(fn (): string => InPlaceMariaDbSeries::agreed([null, null, null]))
        ->toThrow(ImportRefusedException::class, 'In-place imports currently require MariaDB 10.11 or 11.8.');
});

it('reads a plan proven on MariaDB 11.8 and writes it back unchanged', function (): void {
    $stored = inPlaceSeriesPlan('mariadb-11.8-dedicated-restricted-writer');

    $plan = DatabaseImportWritePlan::fromArray($stored);

    expect($plan->serverSeries)->toBe('11.8')
        ->and($plan->toArray())->toBe($stored);
});

it('keeps a persisted MariaDB 10.11 plan byte for byte so its digest and rollback signature still hold', function (bool $dedicated, string $capability): void {
    $stored = inPlaceSeriesPlan($capability, $dedicated);

    $plan = DatabaseImportWritePlan::fromArray($stored);

    expect($plan->serverSeries)->toBe('10.11')
        ->and($plan->toArray())->toBe($stored)
        ->and($plan->digest())->toBe(hash('sha256', json_encode($stored, JSON_THROW_ON_ERROR)));
})->with([
    'dedicated process' => [true, 'mariadb-10.11-dedicated-restricted-writer'],
    'explicit profiles' => [false, 'mariadb-10.11-settings-restricted-writer'],
]);

it('gives a plan proven on 11.8 a different digest from the same plan proven on 10.11', function (): void {
    $legacy = DatabaseImportWritePlan::fromArray(inPlaceSeriesPlan('mariadb-10.11-dedicated-restricted-writer'));
    $current = DatabaseImportWritePlan::fromArray(inPlaceSeriesPlan('mariadb-11.8-dedicated-restricted-writer'));

    expect($current->digest())->not->toBe($legacy->digest());
});

it('refuses a capability for an unproven series or another execution mode', function (array $stored): void {
    expect(fn (): DatabaseImportWritePlan => DatabaseImportWritePlan::fromArray($stored))->toThrow(ImportRefusedException::class);
})->with([
    'unproven series' => [inPlaceSeriesPlan('mariadb-11.4-dedicated-restricted-writer')],
    'series without a version' => [inPlaceSeriesPlan('mariadb-dedicated-restricted-writer')],
    'settings capability on a dedicated plan' => [inPlaceSeriesPlan('mariadb-11.8-settings-restricted-writer')],
    'dedicated capability on a settings plan' => [inPlaceSeriesPlan('mariadb-11.8-dedicated-restricted-writer', false)],
]);

it('refuses to build a plan for an unproven series', function (): void {
    expect(fn (): DatabaseImportWritePlan => new DatabaseImportWritePlan('a', 'b', 'c', ['settings'], [], [], [], [], str_repeat('a', 64), 'dedicated-process', '11.4'))
        ->toThrow(ImportRefusedException::class);
});
