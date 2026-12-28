<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Notifications\ImportCompletedNotification;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Capell\Tests\Fixtures\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('migration-assistant.paths.exports', 'framework/testing/destination-export-' . uniqid());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('says in the command and in the mail where the pages are and what comes next', function (bool $live): void {
    // Bug caught: the command ended with "is completed", and nobody could tell where the pages had gone.
    $site = PageWordsArchive::site(['en' => 'English']);
    $page = Page::factory()->site($site)->create(['name' => 'Team', 'visible_from' => $live ? now()->subDay() : PublishSentinel::draftValue()]);
    $page->translations()->create(['language_id' => $site->language_id, 'title' => 'Team', 'content' => '<p>Text</p>', 'meta' => ['slug' => 'team']]);
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->forceDelete();
    $user = test()->createUserWithRole('super_admin');
    assert($user instanceof User);

    $exit = Artisan::call('migration-assistant:import', ['archive' => $archive, '--sync' => true, '--actor' => (string) $user->id]);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());
    File::delete($archive);
    $said = $live
        ? __('migration-assistant::imports.destination.live', ['live' => 1])
        : __('migration-assistant::imports.destination.waiting', ['live' => 0, 'waiting' => 1]);

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain($said)
        ->and($output)->toContain(PageResource::getUrl('index'));

    $session = ImportSession::query()->latest('id')->sole();
    $mail = (new ImportCompletedNotification($session))->toMail($user);
    $words = implode(' ', array_map(strval(...), $mail->introLines));

    expect($words)->toContain($said)
        ->and($mail->subject . $words)->not->toMatch('/:[a-z_]+/');

    Page::query()->where('name', 'Team')->sole()->forceDelete();

    expect(data_get(DescribeImportDestinationAction::run($session), 'message'))->toBe(__('migration-assistant::imports.destination.gone'));
})->with(['a live page' => true, 'a page that is not live' => false]);

it('says before anything is written that the pages go straight to Pages', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $page = Page::factory()->site($site)->create(['name' => 'Team']);
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->forceDelete();
    $user = test()->createUserWithRole('super_admin');
    assert($user instanceof User);

    Artisan::call('migration-assistant:import', ['archive' => $archive, '--actor' => (string) $user->id]);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());
    File::delete($archive);

    expect($output)->toContain(__('migration-assistant::imports.destination.before_live'))
        ->and(Page::query()->where('name', 'Team')->exists())->toBeFalse();
});
