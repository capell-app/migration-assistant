<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\Taxonomy;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\BuildImportValidationSummaryAction;
use Capell\MigrationAssistant\Data\ExportOptions;
use Capell\MigrationAssistant\Data\ImportValidationSummary;
use Capell\MigrationAssistant\Data\PageReviewRow;
use Capell\MigrationAssistant\Services\Import\ImportExecutionReport;
use Capell\MigrationAssistant\Services\Import\PackageReadResult;
use Capell\MigrationAssistant\Services\Import\PageImportService;
use Capell\MigrationAssistant\Services\Import\ResolutionMap;
use Capell\MigrationAssistant\Support\ImportNotes;
use Capell\MigrationAssistant\Tests\Support\PageWordsArchive;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Permission;

/** A live page in English and Danish with every field a person types. */
function pageWithWords(Site $site, ?Page $parent = null, string $slug = 'about'): Page
{
    $page = Page::factory()->site($site)->create(['parent_id' => $parent?->id, 'visible_from' => now()->subDay()]);

    foreach ($site->getAllLanguages() as $language) {
        $page->translations()->create([
            'language_id' => $language->id,
            'title' => 'Title ' . $language->code,
            'content' => sprintf('<h2>Heading %1$s</h2><p>Body %1$s &amp; <a href="/contact">more</a></p>', $language->code),
            'meta' => [
                'slug' => $slug,
                'summary' => 'Summary ' . $language->code,
                'title' => 'Search title ' . $language->code,
                'description' => 'Search description ' . $language->code,
                'keywords' => 'one, two',
                'label' => 'Menu label ' . $language->code,
            ],
        ]);
    }

    return $page->refresh();
}

/** @param  array<string, array{action: string}>  $decisions */
function importWords(PackageReadResult $package, Site $target, array $decisions = []): ImportExecutionReport
{
    return resolve(PageImportService::class)->import($package, PageWordsArchive::mapTo($package, $target), pageDecisions: $decisions);
}

/**
 * @param  array<string, array{action: string}>  $decisions
 * @return list<string>
 */
function previewWarnings(PackageReadResult $package, Site $target, array $decisions = []): array
{
    return (new BuildImportValidationSummaryAction)->run($package, PageWordsArchive::mapTo($package, $target), $decisions)->warnings;
}

function wordsIn(Page $page, string $code): ?Translation
{
    $words = $page->translations->first(static fn (Model $words): bool => $words instanceof Translation && $words->language?->code === $code);

    return $words instanceof Translation ? $words : null;
}

/** @param  array<string, mixed>  $words */
function fileWithEnglish(Site $source, array $words, string $structure = 'html'): PackageReadResult
{
    $file = PageWordsArchive::withPage(PageWordsArchive::export([pageWithWords($source)->id]), static fn (array $page): array => [...$page, 'content_structure' => $structure]);

    return PageWordsArchive::withOwned($file, 'translations', static fn (): array => [
        ['language_code' => 'en', 'title' => 'About', 'content' => '', 'meta' => ['slug' => 'about'], ...$words],
    ]);
}

beforeEach(function (): void {
    config()->set('migration-assistant.paths.exports', 'framework/testing/page-words-' . uniqid());
    test()->actingAsAdmin();
});

it('exports the title, text and every other field in every language, with the language code', function (): void {
    $page = pageWithWords(PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']));

    $file = PageWordsArchive::export([$page->id]);
    $exported = PageWordsArchive::page($file);

    expect($file->manifest['includes_translations'] ?? null)->toBeTrue()
        ->and($exported['content_structure'] ?? null)->toBe('html')
        ->and(data_get($exported, 'owned_relations.translations.*.language_code'))->toBe(['en', 'da'])
        ->and(data_get($exported, 'owned_relations.page_urls.*.language_code'))->toBe(['en', 'da'])
        ->and(data_get($exported, 'owned_relations.translations.1'))->toMatchArray([
            'title' => 'Title da',
            'content' => '<h2>Heading da</h2><p>Body da &amp; <a href="/contact">more</a></p>',
        ])
        ->and(data_get($exported, 'owned_relations.translations.1.meta'))->toMatchArray(['slug' => 'about', 'summary' => 'Summary da', 'title' => 'Search title da', 'description' => 'Search description da', 'keywords' => 'one, two', 'label' => 'Menu label da']);
});

it('leaves the words out when asked to, and says so in the file', function (): void {
    $page = pageWithWords(PageWordsArchive::site(['en' => 'English']));

    $file = PageWordsArchive::export([$page->id], new ExportOptions(includeTranslations: false));

    expect($file->manifest['includes_translations'] ?? null)->toBeFalse()
        ->and(json_encode($file->payload, JSON_THROW_ON_ERROR))->not->toContain('Title en')->not->toContain('Body en');
});

it('says before the import when no site here is the one the pages belong to', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $file = PageWordsArchive::export([pageWithWords($site)->id]);
    $summary = static fn (ResolutionMap $map): ImportValidationSummary => (new BuildImportValidationSummaryAction)->run($file, $map, []);
    $here = $summary(PageWordsArchive::mapTo($file, $site));

    expect($summary(new ResolutionMap(resolved: [], unresolved: []))->blockingErrors)->toContain(__('migration-assistant::imports.site_missing', ['name' => $site->name]))
        ->and([$here->blockingErrors, $here->warnings])->toBe([[], []]);
});

it('brings the words back in each language by its code, whatever numbers the languages have', function (): void {
    $page = pageWithWords(PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']));
    $target = PageWordsArchive::site(['da' => 'Dansk', 'en' => 'English']);
    // The other install numbered its languages in its own way.
    $file = PageWordsArchive::withOwned(PageWordsArchive::export([$page->id]), 'page_urls', static fn (array $rows): array => array_map(
        static fn (array $row): array => [...$row, 'language_id' => 987],
        $rows,
    ));

    $report = importWords($file, $target);
    $imported = PageWordsArchive::imported($report->createdPageIds);

    expect($report->errors)->toBe([])
        ->and($report->notes)->toBe([])
        ->and($imported->site_id)->toBe($target->id)
        ->and($imported->visible_from?->isPast())->toBeTrue()
        ->and($imported->translations)->toHaveCount(2)
        ->and($imported->pageUrls->pluck('url')->all())->toBe(['/about', '/about']);

    foreach (['en', 'da'] as $code) {
        expect(wordsIn($imported, $code)?->only(['title', 'content', 'meta']))->toEqual(wordsIn($page->load('translations.language'), $code)?->only(['title', 'content', 'meta']));
    }
});

it('keeps blocks as blocks', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $blocks = [
        ['type' => 'content', 'data' => ['content' => '<p>First block</p>']],
        ['type' => 'cards', 'data' => ['items' => [['title' => 'A < B', 'content' => '<p>Card</p>', 'alignment' => 'left']]]],
    ];
    $page = pageWithWords($source);
    $page->forceFill(['content_structure_override' => 'blocks'])->save();
    $page->refresh()->translations()->firstOrFail()->update(['content' => $blocks]);

    $report = importWords(PageWordsArchive::export([$page->id]), PageWordsArchive::site(['en' => 'English']));
    $imported = PageWordsArchive::imported($report->createdPageIds);
    $content = wordsIn($imported, 'en')?->content;

    expect($report->errors)->toBe([])
        ->and($imported->content_structure)->toBe(ContentStructure::Blocks)
        ->and($content)->toBeArray()->toHaveCount(2)
        ->and(data_get($content, '0.type'))->toBe('content')
        ->and(data_get($content, '0.data.content'))->toBe('<p>First block</p>')
        ->and(data_get($content, '1.data.items.0'))->toMatchArray(['title' => 'A < B', 'content' => '<p>Card</p>', 'alignment' => 'left']);
});

it('puts a child page under its parent, with the one address it had', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($source, slug: 'services');
    $child = pageWithWords($source, $parent, 'design');
    $child->pageUrls()->create(['site_id' => $source->id, 'language_id' => $source->language_id, 'url' => '/old-design', 'type' => 'redirect', 'status_code' => 301, 'status' => true, 'is_manual' => true, 'pageable_type' => $child->getMorphClass(), 'target_url' => '/services/design']);

    // The child comes first in the file.
    $report = importWords(PageWordsArchive::export([$child->id, $parent->id]), PageWordsArchive::site(['en' => 'English']));
    $imported = Page::query()->with(['pageUrls', 'translations'])->whereKey($report->createdPageIds)->get();
    $importedChild = $imported->firstWhere('name', $child->name);

    expect($report->errors)->toBe([])
        ->and($importedChild?->parent_id)->toBe($imported->firstWhere('name', $parent->name)?->id)
        ->and($importedChild?->pageUrls->whereNull('type')->pluck('url')->all())->toBe(['/services/design'])
        ->and($importedChild?->pageUrls->whereNotNull('type')->pluck('url')->all())->toBe(['/old-design']);
});

it('cleans text from a hostile file as text typed in the editor is cleaned', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), [
        'title' => '<img src=x onerror=alert(1)>About',
        'content' => '<p onclick="steal()">Safe</p><script>steal()</script><a href="javascript:steal()">link</a><iframe src="https://evil.example"></iframe>',
        'meta' => ['slug' => 'about', 'summary' => '<b onmouseover="steal()">Sum</b>', 'canonical' => "java\nscript:steal()"],
    ]);

    $report = importWords($file, $target);
    $words = wordsIn(PageWordsArchive::imported($report->createdPageIds), 'en');
    $stored = json_encode($words?->getAttributes(), JSON_THROW_ON_ERROR);

    expect($report->errors)->toBe([])
        ->and($words?->content)->toContain('<p>Safe</p>')
        ->and($words?->title)->toBe('About')
        ->and($stored)->not->toContain('steal')->not->toContain('onerror')->not->toContain('evil.example')
        ->and(implode(' ', $report->notes))->toContain('not allowed in page text')
        ->and(implode(' ', previewWarnings($file, $target)))->toContain('not allowed in page text');
});

it('refuses an address that would lead off the site', function (string $slug): void {
    $report = importWords(
        PageWordsArchive::withOwned(fileWithEnglish(PageWordsArchive::site(['en' => 'English']), ['meta' => ['slug' => $slug]]), 'page_urls', static fn (): array => []),
        PageWordsArchive::site(['en' => 'English']),
    );

    expect(PageWordsArchive::imported($report->createdPageIds)->pageUrls->pluck('url')->all())->toBe(['/about']);
})->with(['another host' => '/evil.example', 'a climb' => '../../admin', 'nothing' => '', 'markup' => '"><script>']);

it('keeps a block this site does not know, and names it before and after', function (): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), ['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>Known</p>']],
        ['type' => 'price-table', 'data' => ['html' => '<p onclick="steal()">Prices</p>', 'link' => 'javascript:steal()']],
        ['type' => '../../../etc/passwd', 'data' => []],
        'not a block',
    ]], 'blocks');

    $report = importWords($file, $target);
    $words = wordsIn(PageWordsArchive::imported($report->createdPageIds), 'en');

    expect($report->errors)->toBe([])
        ->and(data_get($words?->content, '*.type'))->toBe(['content', 'price-table'])
        ->and(data_get($words?->content, '1.data'))->toMatchArray(['html' => '<p>Prices</p>', 'link' => ''])
        ->and(implode(' ', $report->notes))->toContain('price-table')
        ->and(implode(' ', previewWarnings($file, $target)))->toContain('price-table');
});

it('drops block settings the person importing may not change, and names the page', function (bool $may): void {
    $permission = Permission::findOrCreate(CapellPermission::ManageAdvancedPresentationSettings->name());
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), ['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>Known</p>', '__capell' => ['resources' => ['scripts' => ['https://evil.example/x.js']]]]],
    ]], 'blocks');
    // The other site made the file. This person only imports it, and could not make a live page there.
    test()->actingAs($may ? test()->createUserWithPermission($permission->name) : test()->createUser());

    $report = importWords($file, $target);
    $words = wordsIn(PageWordsArchive::imported($report->createdPageIds), 'en');

    expect(data_get($words?->content, '0.data.content'))->toBe('<p>Known</p>')
        ->and(data_get($words?->content, '0.data.__capell.resources') !== null)->toBe($may)
        ->and(str_contains(implode(' ', $report->notes), 'may not change'))->toBe(! $may);
})->with(['an Editor' => false, 'someone who may' => true]);

it('does not keep text that is far too long, says so, and keeps that page away from visitors', function (array $words): void {
    config()->set('migration-assistant.limits.max_page_text_characters', 2000);
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), $words);

    $report = importWords($file, $target);
    $page = PageWordsArchive::imported($report->createdPageIds);

    expect($report->errors)->toBe([])
        ->and($page->translations)->toHaveCount(0)
        ->and(PublishSentinel::isDraftValue($page->visible_from))->toBeTrue()
        ->and(implode(' ', $report->notes))->toContain('too long')
        ->and(implode(' ', previewWarnings($file, $target)))->toContain('too long');
})->with([
    'text' => [['content' => str_repeat('a', 2001)]],
    'title' => [['content' => '<p>x</p>', 'title' => str_repeat('b', 256)]],
    'another field' => [['content' => '<p>x</p>', 'meta' => ['slug' => 'about', 'summary' => str_repeat('c', 2001)]]],
]);

it('leaves out a formatted heading that is too long, says so, and keeps the other words', function (string $key): void {
    $target = PageWordsArchive::site(['en' => 'English']);
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), [
        'content' => '<p>Kept</p>', 'meta' => ['slug' => 'about', 'summary' => 'Kept', $key => '<em>' . str_repeat('d', 1001) . '</em>'],
    ]);

    $report = importWords($file, $target);
    $words = wordsIn(PageWordsArchive::imported($report->createdPageIds), 'en');

    expect($report->errors)->toBe([])
        ->and($words?->title)->toBe('About')
        ->and($words?->content)->toContain('Kept')
        ->and($words?->meta)->toHaveKey('summary', 'Kept')->not->toHaveKey($key)
        ->and(implode(' ', $report->notes))->toContain('formatted heading')
        ->and(implode(' ', previewWarnings($file, $target)))->toContain('formatted heading');
})->with(['title_html', 'hero_title_html']);

it('writes words only to the page it creates, whatever page the file names', function (): void {
    $victim = pageWithWords(PageWordsArchive::site(['en' => 'English']));
    $words = $victim->translations()->firstOrFail();
    $before = $words->getAttributes();
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), [
        'id' => $words->id, 'translatable_id' => $victim->id, 'translatable_type' => $victim->getMorphClass(), 'language_id' => $words->language_id,
        'site_id' => $victim->site_id, 'workspace_id' => 7, 'created_by' => 4711, 'updated_by' => 4711, 'title' => 'Taken over', 'content' => '<p>Taken over</p>',
    ]);

    $report = importWords($file, PageWordsArchive::site(['en' => 'English']));
    $imported = wordsIn(PageWordsArchive::imported($report->createdPageIds), 'en');

    expect($words->fresh()?->getAttributes())->toEqual($before)
        ->and($imported?->title)->toBe('Taken over')
        ->and($imported?->getAttribute('created_by'))->toBe(auth()->id())
        ->and($imported?->translatable_id)->toBe($report->createdPageIds[0]);
});

it('names a language the target does not have, before and after, and brings the others', function (): void {
    $page = pageWithWords(PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']));
    $file = PageWordsArchive::export([$page->id]);
    $target = PageWordsArchive::site(['en' => 'English']);

    $warnings = implode(' ', previewWarnings($file, $target));
    $report = importWords($file, $target);
    $imported = PageWordsArchive::imported($report->createdPageIds);

    expect($warnings)->toContain('(da)')->toContain($page->name)
        ->and(implode(' ', $report->notes))->toContain('(da)')
        ->and($report->errors)->toBe([])
        ->and($imported->translations)->toHaveCount(1)
        ->and($imported->pageUrls)->toHaveCount(1)
        ->and($imported->visible_from?->isPast())->toBeTrue();
});

it('says a file has no words before and after the import, and does not put its pages live', function (string $kind): void {
    $page = pageWithWords(PageWordsArchive::site(['en' => 'English']));
    $file = $kind === 'old'
        ? PageWordsArchive::asOldFile(PageWordsArchive::export([$page->id]))
        : PageWordsArchive::export([$page->id], new ExportOptions(includeTranslations: false));
    $target = PageWordsArchive::site(['en' => 'English']);

    $warnings = implode(' ', previewWarnings($file, $target));
    $report = importWords($file, $target);
    $imported = PageWordsArchive::imported($report->createdPageIds);

    expect($warnings)->toContain('no words')->toContain($page->name)
        ->and(implode(' ', $report->notes))->toContain('no words')->toContain($page->name)
        ->and(PublishSentinel::isDraftValue($imported->visible_from))->toBeTrue()
        ->and(Page::query()->whereKey($imported->id)->published()->exists())->toBeFalse();
})->with(['old', 'exported without words']);

it('changes words on an existing page only when that page is to be updated, and keeps a version to go back to', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $file = PageWordsArchive::export([pageWithWords($source)->id]);
    $target = PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']);
    $existing = pageWithWords($target);
    $existing->translations()->update(['title' => 'Mine', 'content' => '<p>Mine</p>']);
    $uuid = PageWordsArchive::uuid($file);

    importWords($file, $target, [$uuid => ['action' => PageReviewRow::ACTION_SKIP]]);
    expect($existing->refresh()->translations->pluck('title')->all())->toBe(['Mine', 'Mine']);
    $versions = PageRevision::query()->where('page_uuid', $existing->uuid)->count();

    $report = importWords($file, $target, [$uuid => ['action' => PageReviewRow::ACTION_UPDATE]]);
    $existing = PageWordsArchive::imported($report->updatedPageIds);
    $recorded = PageRevision::query()->where('page_uuid', $existing->uuid)->orderBy('version')->skip($versions)->take(10)->get()->map(static fn (PageRevision $revision): int => $revision->version)->all();
    $titleAt = static fn (int $version): mixed => data_get(
        collect((array) data_get(resolve(RollbackService::class)->targetStateAt((string) $existing->uuid, $version), 'translations'))->firstWhere('language_id', $target->language_id),
        'title',
    );

    expect($report->errors)->toBe([])
        ->and(wordsIn($existing, 'en')?->title)->toBe('Title en')
        ->and(wordsIn($existing, 'da')?->title)->toBe('Mine')
        ->and($existing->visible_from?->isPast())->toBeTrue()
        ->and($recorded)->toHaveCount(2)
        ->and($titleAt($recorded[0]))->toBe('Mine')
        ->and($titleAt($recorded[1]))->toBe('Title en');
});

it('leaves the words of an existing page alone when the file has none', function (): void {
    $file = PageWordsArchive::asOldFile(PageWordsArchive::export([pageWithWords(PageWordsArchive::site(['en' => 'English']))->id]));
    $target = PageWordsArchive::site(['en' => 'English']);
    $existing = pageWithWords($target);
    $uuid = PageWordsArchive::uuid($file);

    $report = importWords($file, $target, [$uuid => ['action' => PageReviewRow::ACTION_UPDATE]]);

    expect($report->errors)->toBe([])
        ->and($existing->refresh()->translations->pluck('title')->all())->toBe(['Title en'])
        ->and($existing->visible_from?->isPast())->toBeTrue()
        ->and(implode(' ', $report->notes))->toContain('no words');
});

it('adds the tags the target has and names the ones it lacks', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $target = PageWordsArchive::site(['en' => 'English']);
    $page = pageWithWords($source);

    foreach ([$source, $target] as $site) {
        $taxonomy = Taxonomy::query()->create(['site_id' => $site->id, 'key' => 'topics', 'name' => 'Topics']);
        $known = Term::query()->create(['taxonomy_id' => $taxonomy->id, 'slug' => 'news', 'name' => 'News']);

        if ($site->is($source)) {
            $page->terms()->attach([$known->id => ['position' => 0], Term::query()->create(['taxonomy_id' => $taxonomy->id, 'slug' => 'rare', 'name' => 'Rare'])->id => ['position' => 1]]);
        }
    }

    $file = PageWordsArchive::export([$page->id]);
    $report = importWords($file, $target);

    expect(PageWordsArchive::imported($report->createdPageIds)->terms->pluck('slug')->all())->toBe(['news'])
        ->and(implode(' ', $report->notes))->toContain('Rare')
        ->and(implode(' ', previewWarnings($file, $target)))->toContain('Rare');
});

it('names a parent that is not in the file and pictures inside the text', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $child = pageWithWords($source, pageWithWords($source, slug: 'services'), 'design');
    $child->translations()->firstOrFail()->update(['content' => '<p>Look</p><img src="/storage/team.jpg" alt="The team">']);

    $file = PageWordsArchive::export([$child->id]);
    $target = PageWordsArchive::site(['en' => 'English']);
    $warnings = implode(' ', previewWarnings($file, $target));
    $report = importWords($file, $target);

    expect($warnings)->toContain('page above')->toContain('Pictures inside the text')
        ->and(implode(' ', $report->notes))->toContain('page above')->toContain('Pictures inside the text');
});

it('keeps a page with sections of its own as a draft, since the file does not carry them', function (): void {
    $file = PageWordsArchive::withPage(
        PageWordsArchive::export([pageWithWords(PageWordsArchive::site(['en' => 'English']))->id]),
        static fn (array $page): array => [...$page, 'left_behind' => ['sections' => 2, 'section_pictures' => 1, 'polls' => 1, 'invented' => 4]],
    );
    $target = PageWordsArchive::site(['en' => 'English']);

    $warnings = implode(' ', previewWarnings($file, $target));
    $report = importWords($file, $target);
    $imported = PageWordsArchive::imported($report->createdPageIds);

    expect(PublishSentinel::isDraftValue($imported->visible_from))->toBeTrue()
        ->and(wordsIn($imported, 'en')?->title)->toBe('Title en')
        ->and($warnings)->toContain('Left behind: 2 sections with 1 picture.')->toContain('polls')->not->toContain('invented')
        ->and(implode(' ', $report->notes))->toContain('Left behind: 2 sections with 1 picture.')->toContain('polls');
});

it('puts a new page under the page that is here already, when that one is skipped', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($source, slug: 'services');
    $child = pageWithWords($source, $parent, 'design');
    $file = PageWordsArchive::export([$parent->id, $child->id]);
    $target = PageWordsArchive::site(['en' => 'English']);
    $here = pageWithWords($target, slug: 'services');

    $report = importWords($file, $target, [(string) $parent->uuid => ['action' => PageReviewRow::ACTION_SKIP]]);
    $imported = PageWordsArchive::imported($report->createdPageIds);

    expect($report->errors)->toBe([])
        ->and($imported->parent_id)->toBe($here->id)
        ->and($imported->pageUrls->pluck('url')->all())->toBe(['/services/design']);
});

it('leaves the words of a page alone when they are built differently and the file lacks one of its languages', function (): void {
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), ['content' => [['type' => 'content', 'data' => ['content' => '<p>Block</p>']]]], 'blocks');
    $target = PageWordsArchive::site(['en' => 'English', 'da' => 'Dansk']);
    $existing = pageWithWords($target);
    $before = $existing->translations->pluck('content', 'id')->all();

    $report = importWords($file, $target, [PageWordsArchive::uuid($file) => ['action' => PageReviewRow::ACTION_UPDATE]]);

    expect($existing->refresh()->translations->pluck('content', 'id')->all())->toBe($before)
        ->and(implode(' ', $report->notes))->toContain('built differently');
});

it('checks blocks that a file hides in a piece of text', function (): void {
    $file = fileWithEnglish(PageWordsArchive::site(['en' => 'English']), [
        'content' => '[{"type":"content","data":{"content":"\u003cp onclick=\u0022steal()\u0022\u003eHi\u003c/p\u003e","link":"javascript:steal()"}}]',
    ], 'blocks');

    $report = importWords($file, PageWordsArchive::site(['en' => 'English']));

    expect(json_encode(wordsIn(PageWordsArchive::imported($report->createdPageIds), 'en')?->content, JSON_THROW_ON_ERROR))->toContain('Hi')->not->toContain('steal');
});

it('adds up the sections of every page, and says nothing of pictures when there are none', function (): void {
    $notes = new ImportNotes;
    $notes->add('sections', 'Contact', amounts: ['sections' => 2, 'pictures' => 0]);
    $notes->add('sections', 'About', amounts: ['sections' => 3, 'pictures' => 0]);

    expect($notes->messages())->toHaveCount(1)
        ->and($notes->messages()[0])->toStartWith('Left behind: 5 sections.')->toEndWith('Contact, About.');
});

it('puts a page back under the page that is on this site already', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($site, slug: 'services');
    $child = pageWithWords($site, $parent, 'design');
    $file = PageWordsArchive::export([$child->id]);
    $child->forceDelete();

    $warnings = implode(' ', previewWarnings($file, $site));
    $report = importWords($file, $site);

    expect(PageWordsArchive::imported($report->createdPageIds)->parent_id)->toBe($parent->id)
        ->and($warnings . implode(' ', $report->notes))->not->toContain('page above');
});

it('puts a page under the page with the same address on another site, and never under a page of a third site', function (bool $isHere): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($source, slug: 'services');
    $file = PageWordsArchive::export([pageWithWords($source, $parent, 'design')->id]);
    $target = PageWordsArchive::site(['en' => 'English']);
    $here = $isHere ? pageWithWords($target, slug: 'services') : null;

    $report = importWords($file, $target);

    expect(PageWordsArchive::imported($report->createdPageIds)->parent_id)->toBe($here?->id)
        ->and(str_contains(implode(' ', $report->notes), 'page above'))->toBe(! $isHere);
})->with(['the page is here' => true, 'the page is not here' => false]);

it('knows the page above by its identity after it moved and another page took its address', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($site, slug: 'services');
    $child = pageWithWords($site, $parent, 'design');
    $file = PageWordsArchive::export([$child->id]);
    $child->forceDelete();
    $parent->pageUrls()->toBase()->update(['url' => '/what-we-do']);
    pageWithWords($site, slug: 'services');

    $report = importWords($file, $site);

    expect(PageWordsArchive::imported($report->createdPageIds)->parent_id)->toBe($parent->id)
        ->and(implode(' ', $report->notes))->not->toContain('page above');
});

it('says that it cannot tell which page is the parent, in the preview and in the result', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($source, slug: 'services');
    $file = PageWordsArchive::export([pageWithWords($source, $parent, 'design')->id]);
    $file = PageWordsArchive::withPage($file, static fn (array $page): array => [...$page, 'parent' => ['uuid' => 'not-here', 'owned_relations' => ['page_urls' => [
        ['url' => '/first', 'language_code' => 'en'],
        ['url' => '/second', 'language_code' => 'en'],
    ]]]]);
    $target = PageWordsArchive::site(['en' => 'English']);
    pageWithWords($target, slug: 'first');
    pageWithWords($target, slug: 'second');

    $warnings = implode(' ', previewWarnings($file, $target));
    $report = importWords($file, $target);

    expect(PageWordsArchive::imported($report->createdPageIds)->parent_id)->toBeNull()
        ->and($warnings)->toContain('More than one page on this site')
        ->and(implode(' ', $report->notes))->toContain('More than one page on this site')->not->toContain('is not on this site');
});

it('says that a file of the last version does not name the page above, though that page is here', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $child = pageWithWords($site, pageWithWords($site, slug: 'services'), 'design');
    $file = PageWordsArchive::asOldFile(PageWordsArchive::export([$child->id]));
    $child->forceDelete();

    $report = importWords($file, $site);

    expect($report->errors)->toBe([])
        ->and(PageWordsArchive::imported($report->createdPageIds)->parent_id)->toBeNull()
        ->and(implode(' ', $report->notes))->toContain('does not name the page above')->not->toContain('is not on this site');
});

it('says that a page is at the top level when the page above it was skipped and is not here', function (): void {
    $source = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($source, slug: 'services');
    $file = PageWordsArchive::export([$parent->id, pageWithWords($source, $parent, 'design')->id]);

    $report = importWords($file, PageWordsArchive::site(['en' => 'English']), [(string) $parent->uuid => ['action' => PageReviewRow::ACTION_SKIP]]);

    expect(PageWordsArchive::imported($report->createdPageIds)->parent_id)->toBeNull()
        ->and(implode(' ', $report->notes))->toContain('The page above these pages is not on this site');
});

it('holds only the own addresses of the page above', function (): void {
    $site = PageWordsArchive::site(['en' => 'English']);
    $parent = pageWithWords($site, slug: 'services');
    $parent->pageUrls()->create(['site_id' => $site->id, 'language_id' => $site->language_id, 'url' => '/old-services', 'type' => 'redirect', 'status_code' => 301, 'status' => true, 'is_manual' => true, 'pageable_type' => $parent->getMorphClass(), 'target_url' => '/services', 'notes' => 'Moved in May']);

    $file = PageWordsArchive::export([pageWithWords($site, $parent, 'design')->id]);

    expect(data_get(PageWordsArchive::page($file), 'parent.owned_relations.page_urls'))->toBe([['url' => '/services', 'language_code' => 'en']])
        ->and(json_encode($file->payload, JSON_THROW_ON_ERROR))->not->toContain('Moved in May')->not->toContain('old-services');
});
