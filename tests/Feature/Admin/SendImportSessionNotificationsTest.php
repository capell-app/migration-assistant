<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Events\ImportCompleted;
use Capell\MigrationAssistant\Events\ImportFailed;
use Capell\MigrationAssistant\Listeners\SendImportSessionNotifications;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Notifications\ImportCompletedNotification;
use Capell\MigrationAssistant\Notifications\ImportFailedNotification;
use Capell\MigrationAssistant\Providers\MigrationAssistantServiceProvider;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function (): void {
    if (! class_exists(ImportSession::class)) {
        test()->markTestSkipped('capell-app/migration-assistant is not installed in this checkout.');
    }
});

function makeImportSessionForNotification(?int $userId = null): ImportSession
{
    return ImportSession::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $userId,
        'kind' => ImportSessionKind::PageImport,
        'status' => ImportSessionStatus::Completed,
        'source_filename' => 'package.zip',
        'source_package_path' => 'migration-assistant/imports/package.zip',
        'result_summary' => ['pages_created' => 5, 'relations_resolved' => 2],
    ]);
}

it('sends no import notifications while Migration Assistant is disabled, and resumes once re-enabled', function (): void {
    Notification::fake();
    $initiator = User::factory()->create();
    $session = makeImportSessionForNotification($initiator->getKey());

    CapellCore::markPackageDisabled(MigrationAssistantServiceProvider::$packageName);
    (new SendImportSessionNotifications)->handleCompleted(new ImportCompleted($session));
    (new SendImportSessionNotifications)->handleFailed(new ImportFailed($session, 'Import failed.'));

    Notification::assertNothingSent();

    CapellCore::markPackageInstalled(MigrationAssistantServiceProvider::$packageName);
    (new SendImportSessionNotifications)->handleCompleted(new ImportCompleted($session));
    (new SendImportSessionNotifications)->handleFailed(new ImportFailed($session, 'Import failed.'));

    Notification::assertSentTo($initiator, ImportCompletedNotification::class);
    Notification::assertSentTo($initiator, ImportFailedNotification::class);
});

it('notifies the initiating user on a completed import via mail and database channels', function (): void {
    Notification::fake();

    $initiator = User::factory()->create();
    $session = makeImportSessionForNotification($initiator->getKey());

    (new SendImportSessionNotifications)->handleCompleted(new ImportCompleted($session));

    Notification::assertSentTo(
        $initiator,
        ImportCompletedNotification::class,
        function (ImportCompletedNotification $notification, array $channels): true {
            expect($channels)->toEqualCanonicalizing(['mail', 'database']);

            return true;
        },
    );
});

it('notifies the initiating user on a failed import', function (): void {
    Notification::fake();

    $initiator = User::factory()->create();
    $session = makeImportSessionForNotification($initiator->getKey());
    $session->forceFill(['failure_reason' => 'checksum mismatch token=notification-secret'])->save();

    (new SendImportSessionNotifications)->handleFailed(new ImportFailed($session, 'checksum mismatch token=notification-secret'));

    Notification::assertSentTo(
        $initiator,
        ImportFailedNotification::class,
        function (ImportFailedNotification $notification, array $channels): bool {
            $payload = $notification->toArray(new User);
            expect($notification)->toBeInstanceOf(ShouldBeEncrypted::class)
                ->and($payload)->toBe([
                    'import_session_id' => $payload['import_session_id'],
                    'outcome' => 'failed',
                ])
                ->and(serialize($notification))->not->toContain('notification-secret');

            return true;
        },
    );
});

it('names the import and the reason in the mail about an import that failed', function (): void {
    // Bug caught: the mail said "The content import into workspace ":workspace" did not complete."
    $session = makeImportSessionForNotification();
    $session->forceFill(['status' => ImportSessionStatus::Failed, 'failure_reason' => 'The layout is missing.'])->save();

    $mail = (new ImportFailedNotification($session))->toMail(new User);
    $words = $mail->subject . ' ' . implode(' ', array_map(strval(...), $mail->introLines));

    expect($words)->toContain('package.zip', 'The layout is missing.')
        ->and($words)->not->toMatch('/:[a-z_]+/');
});

it('writes a finished and a failed import so that the bell of the admin shows it', function (string $outcome): void {
    // Bug caught: the bell reads only rows in Filament's format, so nobody saw these.
    $session = makeImportSessionForNotification();
    $notification = $outcome === 'failed' ? new ImportFailedNotification($session) : new ImportCompletedNotification($session);

    $row = $notification->toDatabase(new User);

    expect($row['format'] ?? null)->toBe('filament')
        ->and($row['title'] ?? null)->toBeString()->not->toBeEmpty()->not->toContain('::')
        ->and($row['import_session_id'] ?? null)->toBe($session->getKey())
        ->and(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('package.zip');
})->with(['completed', 'failed']);

it('queues completed notifications with only an opaque session reference', function (): void {
    $session = makeImportSessionForNotification();
    $session->forceFill([
        'result_summary' => ['private_url' => 'https://example.test/import?token=summary-secret'],
    ])->save();
    $notification = new ImportCompletedNotification($session);

    expect($notification)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($notification->toArray(new User))->toBe([
            'import_session_id' => $session->getKey(),
            'outcome' => 'completed',
        ])
        ->and(serialize($notification))->not->toContain('summary-secret');
});

it('honours channel preferences and sends only the database channel when mail is disabled', function (): void {
    Notification::fake();

    config()->set('migration-assistant.notifications.channels', ['database']);

    $initiator = User::factory()->create();
    $session = makeImportSessionForNotification($initiator->getKey());

    (new SendImportSessionNotifications)->handleCompleted(new ImportCompleted($session));

    Notification::assertSentTo(
        $initiator,
        ImportCompletedNotification::class,
        function (ImportCompletedNotification $notification, array $channels): bool {
            expect($channels)->toBe(['database']);

            return true;
        },
    );
});

it('sends nothing when migration-assistant notifications are disabled globally', function (): void {
    Notification::fake();

    config()->set('migration-assistant.notifications.enabled', false);

    $initiator = User::factory()->create();
    $session = makeImportSessionForNotification($initiator->getKey());

    (new SendImportSessionNotifications)->handleCompleted(new ImportCompleted($session));
    (new SendImportSessionNotifications)->handleFailed(new ImportFailed($session, 'x'));

    Notification::assertNothingSent();
});

it('skips delivery when the session has no initiating user and no recipient roles', function (): void {
    Notification::fake();

    $session = makeImportSessionForNotification();

    (new SendImportSessionNotifications)->handleCompleted(new ImportCompleted($session));

    Notification::assertNothingSent();
});

it('tells only people who may open the import inside an application\'s own panel', function (): void {
    config(['capell.install.mode' => 'embedded', 'migration-assistant.notifications.recipients.completed' => ['administrator', 'editor']]);
    Notification::fake();
    $site = Site::factory()->createOne();
    $access = resolve(UserAccess::class);
    [$initiator, $owner, $administrator, $editor] = User::factory()->count(4)->create();
    $access->assignOnSite($initiator, $site, 'editor');
    $access->assignOnSite($administrator, $site, 'administrator');
    $access->assignGlobally($editor, 'editor');
    $access->assignGlobally($owner, 'administrator');
    $owner->forceFill([DeveloperTools::COLUMN => true])->save();

    (new SendImportSessionNotifications)->handleCompleted(new ImportCompleted(makeImportSessionForNotification($initiator->getKey())));

    Notification::assertSentTo([$initiator, $owner], ImportCompletedNotification::class);
    Notification::assertNotSentTo([$administrator, $editor], ImportCompletedNotification::class);
});
