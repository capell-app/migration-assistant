<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Listeners;

use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\MigrationAssistant\Events\ImportCompleted;
use Capell\MigrationAssistant\Events\ImportFailed;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Notifications\ImportCompletedNotification;
use Capell\MigrationAssistant\Notifications\ImportFailedNotification;
use Capell\MigrationAssistant\Policies\ImportSessionPolicy;
use Capell\MigrationAssistant\Providers\MigrationAssistantServiceProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification as NotificationBase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

/**
 * Routes exchanger import lifecycle events to the initiating user
 * plus any "exchanger watcher" roles configured in
 * `migration-assistant.notifications.recipients`.
 */
class SendImportSessionNotifications
{
    public function handleCompleted(ImportCompleted $event): void
    {
        RunUnderPackageAdmissionAction::run(MigrationAssistantServiceProvider::$packageName, function () use ($event): void {
            $this->dispatch(
                $event->session,
                new ImportCompletedNotification($event->session),
                'completed',
            );
        });
    }

    public function handleFailed(ImportFailed $event): void
    {
        RunUnderPackageAdmissionAction::run(MigrationAssistantServiceProvider::$packageName, function () use ($event): void {
            $this->dispatch(
                $event->session,
                new ImportFailedNotification($event->session),
                'failed',
            );
        });
    }

    private function dispatch(ImportSession $session, NotificationBase $notification, string $outcome): void
    {
        if (config('migration-assistant.notifications.enabled', true) !== true) {
            return;
        }

        $recipients = $this->resolveRecipients($session, $outcome);

        if ($recipients === []) {
            return;
        }

        Notification::send($recipients, $notification);
    }

    /**
     * @return array<int, Authenticatable>
     */
    private function resolveRecipients(ImportSession $session, string $outcome): array
    {
        $users = [];

        $initiator = $this->resolveInitiator($session);
        if ($initiator instanceof Authenticatable) {
            $users[(string) $initiator->getAuthIdentifier()] = $initiator;
        }

        if (InstallMode::isEmbedded()) {
            // An import can reach any site, so only somebody who may open the list of imports is told about one.
            $holders = CapellPeople::holding(array_values($this->rolesFor($outcome)))
                ->filter(static fn (Model $person): bool => $person instanceof Authenticatable && PermissionTeamContext::run(
                    null,
                    static fn (): bool => resolve(ImportSessionPolicy::class)->view($person, $session),
                    $person,
                ));
        } else {
            $holders = collect($this->rolesFor($outcome))
                ->map(static fn (string $name): ?Role => Role::query()->where('name', $name)->first())
                ->filter()
                ->flatMap(static fn (Role $role): mixed => $role->users);
        }

        foreach ($holders as $user) {
            if ($user instanceof Authenticatable) {
                $users[(string) $user->getAuthIdentifier()] = $user;
            }
        }

        return array_values($users);
    }

    private function resolveInitiator(ImportSession $session): ?Authenticatable
    {
        if ($session->user_id === null) {
            return null;
        }

        $modelClass = config('auth.providers.users.model');
        if (! is_string($modelClass) || ! class_exists($modelClass)) {
            return null;
        }

        $user = $modelClass::query()->find($session->user_id);

        return $user instanceof Authenticatable ? $user : null;
    }

    /** @return array<int, string> */
    private function rolesFor(string $outcome): array
    {
        $roles = config(
            'migration-assistant.notifications.recipients.' . $outcome,
            [],
        );

        return is_array($roles) ? array_values(array_filter($roles, is_string(...))) : [];
    }
}
