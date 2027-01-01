<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Notifications;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\MigrationAssistant\Filament\Resources\ImportSessions\ImportSessionResource;
use Capell\MigrationAssistant\Models\ImportSession;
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
 * Delivered when an {@see ImportSession} terminates in the Failed
 * state, carrying the recorded failure reason and a link to the
 * session detail page.
 */
class ImportFailedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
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
        $session = $this->session();
        $name = $session->target_label ?? $session->source_filename ?? $this->importSessionId;
        $reason = $session?->failure_reason;

        $message = (new MailMessage)
            ->subject(__('migration-assistant::imports.mail_failed_subject', ['name' => $name]))
            ->error()
            ->line(__('migration-assistant::imports.mail_failed_intro', ['name' => $name]));

        if (is_string($reason) && $reason !== '') {
            $message->line(__('migration-assistant::imports.mail_failed_reason', ['reason' => $reason]));
        }

        return $message
            ->action(__('migration-assistant::imports.open_import'), $this->resolveSessionUrl());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'import_session_id' => $this->importSessionId,
            'outcome' => 'failed',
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
                ->title((string) __('migration-assistant::imports.bell_failed'))
                ->danger()
                ->actions([
                    Action::make('openImport')
                        ->label((string) __('migration-assistant::imports.open_import'))
                        ->url($this->resolveSessionUrl()),
                ])
                ->getDatabaseMessage(),
        ];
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
