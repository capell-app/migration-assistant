<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Notifications;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Data\ImportDestinationData;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportNotes;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Delivered when an {@see ImportSession} finishes with a successful
 * report. Mail and database channels are driven from the
 * `migration-assistant.notifications.channels` config key so operators
 * opt in once.
 */
class ImportCompletedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private readonly int $importSessionId;

    public function __construct(ImportSession $session)
    {
        $sessionKey = $session->getKey();

        if (! is_int($sessionKey)) {
            throw new UnexpectedValueException('Expected an integer import session key.');
        }

        $this->importSessionId = $sessionKey;
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        $channels = config(
            'migration-assistant.notifications.channels',
            ['mail', 'database'],
        );

        return is_array($channels) ? array_values(array_filter($channels, is_string(...))) : ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $counts = $this->resultCounts();
        $session = $this->session();
        $notes = ImportNotes::from($session?->result_summary);
        $destination = $session instanceof ImportSession ? rescue(static fn (): ?ImportDestinationData => DescribeImportDestinationAction::run($session)) : null;

        $message = (new MailMessage)
            ->subject(__('migration-assistant::imports.mail_completed_subject', ['name' => $session->target_label ?? $session->source_filename ?? $this->importSessionId]))
            ->line(__('migration-assistant::imports.mail_completed_intro', ['pages' => $counts['pages']]));

        if ($destination instanceof ImportDestinationData) {
            $message->line($destination->message);
        }

        if ($notes !== []) {
            $message->line(trans_choice('migration-assistant::imports.mail_notes', count($notes), ['count' => count($notes)]));
        }

        return $message
            ->action(__('migration-assistant::imports.open_import'), $this->resolveSessionUrl());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'import_session_id' => $this->importSessionId,
            'outcome' => 'completed',
        ];
    }

    /**
     * The admin's bell shows only what is written the way Filament reads it.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            ...$this->toArray($notifiable),
            ...FilamentNotification::make()
                ->title((string) __('migration-assistant::imports.bell_completed'))
                ->success()
                ->actions([
                    Action::make('openImport')
                        ->label((string) __('migration-assistant::imports.open_import'))
                        ->url($this->resolveSessionUrl()),
                ])
                ->getDatabaseMessage(),
        ];
    }

    /** @return array{pages: int} */
    private function resultCounts(): array
    {
        $summary = $this->session()?->result_summary;
        $summary = is_array($summary) ? $summary : [];

        $pages = $summary['pages_created'] ?? $summary['pages'] ?? 0;

        $updated = $summary['pages_updated'] ?? 0;

        return ['pages' => (is_numeric($pages) ? (int) $pages : 0) + (is_numeric($updated) ? (int) $updated : 0)];
    }

    private function resolveSessionUrl(): string
    {
        try {
            $session = $this->session();

            if (! $session instanceof ImportSession) {
                throw new RuntimeException('Import session is no longer available.');
            }

            return ImportSessionResource::getUrl('view', [
                'record' => $session->getKey(),
            ], panel: AdminPanelEntrypoint::panel());
        } catch (Throwable) {
            $fallback = config('app.url', '/');

            return is_string($fallback) ? $fallback : '/';
        }
    }

    private function session(): ?ImportSession
    {
        return ImportSession::query()->find($this->importSessionId);
    }
}
