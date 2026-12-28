<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('migration-assistant.paths.exports', 'framework/testing/pictures-export-' . uniqid());
});

/** The bytes of a picture $width wide, in base64. */
function pictureOf(int $width): string
{
    return base64_encode((string) UploadedFile::fake()->image('picture.png', $width, 20)->getContent());
}

function pageWithPicture(Site $site, string $name, string $file, string $alt = 'Alt', string $fileName = 'team.png'): Page
{
    $page = Page::factory()->site($site)->create(['name' => $name, 'visible_from' => now()->subDay()]);

    foreach ($site->getAllLanguages() as $language) {
        $page->translations()->create(['language_id' => $language->id, 'title' => $name . ' ' . $language->code, 'content' => '<p>Text</p>', 'meta' => ['slug' => Str::slug($name)]]);
    }

    $picture = $page->addMediaFromString((string) base64_decode($file, true))->usingFileName($fileName)->toMediaCollection('image');
    assert($picture instanceof Media);
    $picture->setFocalPoint(10, 90)->save();

    foreach ($site->getAllLanguages() as $language) {
        $picture->translations()->create(['language_id' => $language->id, 'title' => 'Picture', 'meta' => ['alt' => $alt . ' ' . $language->code]]);
    }

    return $page;
}

function importingUser(): User
{
    $user = test()->createUserWithRole('super_admin');

    return $user instanceof User ? $user : throw new RuntimeException('No user to import with.');
}

/** @return array<array-key, mixed> */
function importPictures(string $archive, string ...$options): array
{
    $exit = Artisan::call('migration-assistant:import', [
        'archive' => $archive, '--sync' => true, '--json' => true, '--actor' => (string) importingUser()->id,
        ...array_fill_keys($options, true),
    ]);
    $output = Artisan::output();
    File::delete($archive);
    expect($exit)->toBe(0, $output);

    return (array) json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> */
function altTexts(Page $page): array
{
    $picture = $page->media()->where('collection_name', 'image')->sole();
    assert($picture instanceof Media && Storage::disk($picture->disk)->exists($picture->getPathRelativeToRoot()));

    $texts = [];

    foreach ($picture->translations()->orderBy('language_id')->get() as $words) {
        $alt = data_get($words->meta, 'alt');
        $texts[] = is_string($alt) ? $alt : '';
    }

    return $texts;
}

it('gives two pages that show the same picture one each, with its text in every language', function (): void {
    $site = PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']);
    $file = pictureOf(30);
    $pages = [pageWithPicture($site, 'First', $file, 'One'), pageWithPicture($site, 'Second', $file, 'Two')];
    $archive = resolve(PageExportService::class)->exportPages([$pages[0]->id, $pages[1]->id], new ExportOptions);
    array_map(static fn (Page $page): ?bool => $page->forceDelete(), $pages);

    $result = importPictures($archive);
    [$first, $second] = [Page::query()->where('name', 'First')->sole(), Page::query()->where('name', 'Second')->sole()];

    expect(data_get($result, 'result.notes'))->toBe([])
        ->and(altTexts($first))->toBe(['One en', 'One da'])
        ->and(altTexts($second))->toBe(['Two en', 'Two da'])
        ->and($first->getFirstMedia('image')?->getCustomProperty('capell.focal'))->toMatchArray(['x' => 10, 'y' => 90])
        ->and(Media::query()->count())->toBe(2);
});

it('leaves a picture with the page that has it, and never mistakes another one for it by its name', function (bool $sameBytes): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $file = pictureOf(30);
    $page = pageWithPicture($site, 'Exported', $file, 'File');
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->forceDelete();
    $other = pageWithPicture($site, 'Here', $sameBytes ? $file : pictureOf(60), 'Here');
    $kept = $other->getFirstMedia('image')?->only(['id', 'uuid', 'model_id', 'size']);

    importPictures($archive);
    $imported = Page::query()->where('name', 'Exported')->sole();

    expect(altTexts($other))->toBe(['Here en'])
        ->and($other->refresh()->getFirstMedia('image')?->only(['id', 'uuid', 'model_id', 'size']))->toBe($kept)
        ->and(altTexts($imported))->toBe(['File en'])
        ->and($imported->getFirstMedia('image')?->size)->toBe(strlen((string) base64_decode($file, true)));
})->with(['the very same picture' => [true], 'only the same name' => [false]]);

it('keeps the picture an updated page has, and says before and after that the one in the file is not used', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $page = pageWithPicture($site, 'Team', pictureOf(30), 'Old');
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->clearMediaCollection('image');
    $picture = $page->addMedia(UploadedFile::fake()->image('new.png', 50, 20))->toMediaCollection('image');
    $said = __('migration-assistant::imports.notes.picture_kept', ['pages' => 'Team']);

    $result = importPictures($archive, '--update-existing');

    expect(data_get($result, 'result.pages_updated'))->toBe(1)
        ->and(data_get($result, 'validation.warnings'))->toContain($said)
        ->and(data_get($result, 'result.notes'))->toBe([$said])
        ->and($page->refresh()->media()->pluck('id')->all())->toBe([$picture->getKey()])
        // Nobody is left holding the picture that was not used.
        ->and(Media::query()->where('model_type', (new ImportSession)->getMorphClass())->exists())->toBeFalse();
});

it('brings a page whose file cannot be stored, and names it before and after', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $page = Page::factory()->site($site)->create(['name' => 'Drawing', 'visible_from' => now()->subDay()]);
    $page->translations()->create(['language_id' => $site->language_id, 'title' => 'Drawing', 'content' => '<p>Text</p>', 'meta' => ['slug' => 'drawing']]);
    $page->addMedia(UploadedFile::fake()->createWithContent('plan.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="9" height="9"><path d="M0 0h9v9z"/></svg>'))->toMediaCollection('plans');
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->forceDelete();
    $said = __('migration-assistant::imports.notes.picture_kind', ['pages' => 'Drawing']);

    $result = importPictures($archive);
    $imported = Page::query()->where('name', 'Drawing')->sole();

    expect(data_get($result, 'validation.warnings'))->toContain($said);
    expect((array) data_get($result, 'result.notes'))->toBe([$said]);
    expect(Translation::query()->whereMorphedTo('translatable', $imported)->sole()->title)->toBe('Drawing');
    expect($imported->media()->exists())->toBeFalse();
});

it('says in the command itself what did not arrive', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $page = pageWithPicture($site, 'Quiet', pictureOf(30));
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions(includeTranslations: false, includeMedia: false));
    $page->forceDelete();

    $exit = Artisan::call('migration-assistant:import', ['archive' => $archive, '--sync' => true, '--actor' => (string) importingUser()->id]);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());
    File::delete($archive);

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain(__('migration-assistant::imports.notes.no_words', ['pages' => 'Quiet']))
        ->and($output)->toContain(__('migration-assistant::imports.notes.media', ['pages' => 'Quiet']))
        ->and(PublishSentinel::isDraftValue(Page::query()->where('name', 'Quiet')->sole()->visible_from))->toBeTrue();
});

it('saves the picture of an updated page only when the file gives it other details', function (bool $changed): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $page = pageWithPicture($site, 'Team', pictureOf(30));
    $picture = $page->media()->sole();
    assert($picture instanceof Media);
    $picture->setCropPresets(['wide', 'square'])->save();
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);

    if ($changed) {
        $picture->setFocalPoint(50, 60)->setCropPresets(['wide'])->forceFill(['order_column' => 9])->save();
    }

    $before = $picture->refresh()->getRawOriginal();
    Date::setTestNow(now()->addMinutes(5));

    importPictures($archive, '--update-existing');
    $picture->refresh();

    expect($picture->getRawOriginal() === $before)->toBe(! $changed)
        ->and($picture->getFocalPoint())->toBe(['x' => 10, 'y' => 90])
        ->and(array_keys($picture->getCropPresets()))->toEqualCanonicalizing(['wide', 'square'])
        ->and($picture->order_column)->toBe(1);
})->with(['nothing changed' => false, 'focal point, crop and order changed here' => true]);
