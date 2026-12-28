<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Services\Export\PageExportService;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('migration-assistant.paths.exports', 'framework/testing/uploads-export-' . uniqid());
});

const UPLOADED_PICTURE = 'capell/image-sources/holiday.png';

function uploadedPictureBytes(int $width = 30): string
{
    return (string) UploadedFile::fake()->image('picture.png', $width, 20)->getContent();
}

/** A page whose picture was added with "Upload a file": only its settings know the file. */
function pageWithUpload(Site $site, string $bytes, string $path = UPLOADED_PICTURE): Page
{
    Storage::disk('public')->put($path, $bytes);
    $page = Page::factory()->site($site)->create(['name' => 'Holiday', 'visible_from' => now()->subDay(), 'meta' => ['image_source' => ['type' => 'upload', 'path' => $path]]]);
    $page->translations()->create(['language_id' => $site->language_id, 'title' => 'Holiday', 'content' => '<p>Text</p>', 'meta' => ['slug' => 'holiday']]);

    return $page;
}

/** @return array<array-key, mixed> */
function importUploads(string $archive, string ...$options): array
{
    $user = test()->createUserWithRole('super_admin');
    assert($user instanceof User);
    $exit = Artisan::call('migration-assistant:import', ['archive' => $archive, '--sync' => true, '--json' => true, '--actor' => (string) $user->id, ...array_fill_keys($options, true)]);
    $output = Artisan::output();
    File::delete($archive);
    expect($exit)->toBe(0, $output);

    return (array) json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function uploadedPicturePath(): ?string
{
    $path = data_get(Page::query()->where('name', 'Holiday')->sole()->attributesToArray(), 'meta.image_source.path');

    return is_string($path) ? $path : null;
}

it('brings a picture added with "Upload a file" to a website that does not have the file', function (): void {
    // Bug caught: the export held only the path of the file, and nothing said that the picture was missing.
    $bytes = uploadedPictureBytes();
    $page = pageWithUpload(PageWordsArchive::site(['en' => 'English']), $bytes);
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->forceDelete();
    Storage::disk('public')->delete(UPLOADED_PICTURE);

    $result = importUploads($archive);
    $path = uploadedPicturePath();

    expect($path)->toBe('capell/image-sources/' . hash('sha256', $bytes) . '.png');
    expect(Storage::disk('public')->get((string) $path))->toBe($bytes)
        ->and(data_get($result, 'result.notes'))->toBe([])
        ->and(data_get($result, 'result.media_reassigned'))->toBe(1);
});

it('leaves the uploaded picture where it is when the page comes back to its own website', function (): void {
    $bytes = uploadedPictureBytes();
    $page = pageWithUpload(PageWordsArchive::site(['en' => 'English']), $bytes);
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->forceDelete();

    importUploads($archive);

    expect(uploadedPicturePath())->toBe(UPLOADED_PICTURE)
        ->and(Storage::disk('public')->allFiles('capell/image-sources'))->toBe([UPLOADED_PICTURE]);
});

it('never takes another picture of the same name for the one in the file, and leaves that one alone', function (): void {
    $bytes = uploadedPictureBytes();
    $other = uploadedPictureBytes(60);
    $page = pageWithUpload(PageWordsArchive::site(['en' => 'English']), $bytes);
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $page->forceDelete();
    Storage::disk('public')->put(UPLOADED_PICTURE, $other);

    importUploads($archive);

    expect(Storage::disk('public')->get((string) uploadedPicturePath()))->toBe($bytes)
        ->and(Storage::disk('public')->get(UPLOADED_PICTURE))->toBe($other);
});

it('names a page whose uploaded picture does not arrive, before and after, and keeps no path to nowhere', function (string $why, string $note): void {
    $bytes = $why === 'a drawing' ? '<svg xmlns="http://www.w3.org/2000/svg" width="9" height="9"><path d="M0 0h9v9z"/></svg>' : uploadedPictureBytes();
    $path = $why === 'a drawing' ? 'capell/image-sources/plan.svg' : UPLOADED_PICTURE;
    $page = pageWithUpload(PageWordsArchive::site(['en' => 'English']), $bytes, $path);
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions(includeMedia: $why !== 'exported without pictures'));
    $page->forceDelete();
    Storage::disk('public')->delete($path);
    $said = __('migration-assistant::imports.notes.' . $note, ['pages' => 'Holiday']);

    $result = importUploads($archive);

    expect(data_get($result, 'validation.warnings'))->toContain($said)
        ->and(data_get($result, 'result.notes'))->toContain($said)
        ->and(uploadedPicturePath())->toBeNull();
})->with([
    'a drawing' => ['a drawing', 'picture_kind'],
    'exported without pictures' => ['exported without pictures', 'media'],
]);

it('keeps the picture of an updated page when the file brings none', function (): void {
    $page = pageWithUpload(PageWordsArchive::site(['en' => 'English']), uploadedPictureBytes());
    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions(includeMedia: false));
    Storage::disk('public')->delete(UPLOADED_PICTURE);
    Storage::disk('public')->put('capell/image-sources/new.png', uploadedPictureBytes(60));
    $page->update(['meta' => ['image_source' => ['type' => 'upload', 'path' => 'capell/image-sources/new.png']]]);

    importUploads($archive, '--update-existing');

    expect(uploadedPicturePath())->toBe('capell/image-sources/new.png');
});

it('reads no other file than one the picture field stored', function (string $path): void {
    $page = pageWithUpload(PageWordsArchive::site(['en' => 'English']), uploadedPictureBytes());
    Storage::disk('public')->put('reports/private.png', 'private words');
    $page->update(['meta' => ['image_source' => ['type' => 'upload', 'path' => $path]]]);

    $archive = resolve(PageExportService::class)->exportPages([$page->id], new ExportOptions);
    $zip = new ZipArchive;
    $zip->open($archive);
    $names = array_map(static fn (int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    $zip->close();
    File::delete($archive);

    expect(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'media/')))->toBe([]);
})->with(['reports/private.png', 'capell/image-sources/../../reports/private.png', '/etc/hosts']);
