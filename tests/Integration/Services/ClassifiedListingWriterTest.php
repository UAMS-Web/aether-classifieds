<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Events\AssetDeleted;
use Statamic\Events\EntrySaving;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Listeners\UpdateAssetReferences;
use UAMSWeb\Aether\Classifieds\Services\ClassifiedListingWriter;
use UAMSWeb\Aether\Classifieds\Support\ClassifiedExpiry;

/**
 * Drives `ClassifiedListingWriter` directly (UAMS-Web/uams-statamic#309) in the gate, pinning what
 * the posting tests reach only through the controller: the slug and stored file names,
 * how each form field is narrowed, the Bard round trip of the description, the
 * configured container and folder, and the clean-up of stored files when a save fails
 * or a listing is removed.
 *
 * Random strings are fixed with `Str::createRandomStringsUsing()`, so a slug and a
 * stored file name are asserted exactly. The `images` disk is faked, as the posting
 * tests fake it, and the entries this file saves land in the test's own temporary content directory.
 */
beforeEach(function (): void {
    bootClassifiedsSite();

    Carbon::setTestNow(Carbon::parse('2026-06-15 17:00:00', 'UTC'));
    Str::createRandomStringsUsing(fn (int $length): string => str_repeat('Q', $length));
});

afterEach(function (): void {
    Str::createRandomStringsNormally();
    Carbon::setTestNow();
});

/** The writer, resolved as the controller resolves it. */
function gateWriter(): ClassifiedListingWriter
{
    return app(ClassifiedListingWriter::class);
}

/**
 * The fields a valid post carries, with the given overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function gateWriterFields(array $overrides = []): array
{
    return [
        'title' => 'Camera For Sale',
        'contact_name' => 'Ada Poster',
        'contact_email' => 'ada@example.com',
        ...$overrides,
    ];
}

/**
 * A saved listing whose stored data is exactly what the given fields say, for the
 * reading and deleting cases.
 *
 * @param  array<string, mixed>  $data
 */
function gateWriterStoredListing(array $data): StatamicEntry
{
    /** @var StatamicEntry $entry */
    $entry = Entry::make();
    $entry->collection('classifieds');
    $entry->locale('inside_classifieds');
    $entry->slug('stored-listing');
    $entry->data(['title' => 'Stored listing', ...$data]);
    $entry->saveQuietly();

    return $entry;
}

/** Put a file on the faked `images` disk at the given path. */
function gateWriterImageOnDisk(string $path): void
{
    Storage::disk('images')->put($path, 'image bytes');
}

/**
 * The files on the faked `images` disk under a folder, without the `.meta` records Statamic keeps for each asset.
 *
 * @return list<string>
 */
function gateWriterFilesIn(?string $folder): array
{
    return array_values(array_filter(
        Storage::disk('images')->allFiles($folder ?? ''),
        fn (string $path): bool => ! str_contains($path, '/.meta/') && ! str_starts_with($path, '.meta/')
    ));
}

/** Make every entry save throw, as a failing write would. */
function gateWriterFailEverySave(): void
{
    Event::listen(EntrySaving::class, function (): never {
        throw new RuntimeException('the save failed');
    });
}

it('posts a listing under a slug from its title and a fixed six-character suffix', function (): void {
    $entry = gateWriter()->create('user-1', gateWriterFields(), []);

    expect($entry->slug())->toBe('camera-for-sale-qqqqqq')
        ->and($entry->published())->toBeTrue()
        ->and($entry->locale())->toBe('inside_classifieds')
        ->and($entry->get('account'))->toBe('user-1')
        ->and(mustBe(Carbon::class, $entry->date(), 'the listing date')->toIso8601String())->toBe('2026-06-15T17:00:00+00:00')
        ->and($entry->get('expiration_date'))->toBe(app(ClassifiedExpiry::class)->defaultExpirationDate())
        ->and(Entry::find(mustBeString($entry->id(), 'the listing id')))->not->toBeNull();
});

it('gives a title with no letters or digits a slug of the suffix alone', function (): void {
    $entry = gateWriter()->create('user-1', gateWriterFields(['title' => '!!!']), []);

    expect($entry->slug())->toBe('qqqqqq');
});

it('stores each field trimmed and narrowed to its type', function (): void {
    $entry = gateWriter()->create('user-1', gateWriterFields([
        'title' => '  Camera For Sale  ',
        'contact_name' => '  Ada Poster  ',
        'contact_email' => ' ada@example.com ',
        'contact_phone' => ' 501-555-0100 ',
        'location' => ' Little Rock ',
        'price' => '12.50',
        'classified_categories' => ['electronics', 7, null, 'cameras'],
    ]), []);

    expect($entry->get('title'))->toBe('Camera For Sale')
        ->and($entry->get('contact_name'))->toBe('Ada Poster')
        ->and($entry->get('contact_email'))->toBe('ada@example.com')
        ->and($entry->get('contact_phone'))->toBe('501-555-0100')
        ->and($entry->get('location'))->toBe('Little Rock')
        ->and($entry->get('price'))->toBe(12.5)
        ->and($entry->get('classified_categories'))->toBe(['electronics', 'cameras']);
});

it('stores an absent, blank or non-string field as empty, and an optional one as null', function (): void {
    $entry = gateWriter()->create('user-1', [
        'title' => 'Camera',
        'contact_name' => 42,
        'contact_phone' => '   ',
        'price' => 'free',
        'classified_categories' => 'cameras',
    ], []);

    expect($entry->get('contact_name'))->toBe('')
        ->and($entry->get('contact_email'))->toBe('')
        ->and($entry->get('contact_phone'))->toBeNull()
        ->and($entry->get('location'))->toBeNull()
        ->and($entry->get('price'))->toBeNull()
        ->and($entry->get('classified_categories'))->toBe([])
        ->and($entry->get('description'))->toBeNull();
});

it('builds the description as Bard paragraphs and hard breaks, whatever the line endings', function (): void {
    $entry = gateWriter()->create('user-1', gateWriterFields([
        'description' => "  First line\r\nsecond line\r\rNext paragraph\rwith a break  ",
    ]), []);

    expect($entry->get('description'))->toBe([
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'First line'],
            ['type' => 'hardBreak'],
            ['type' => 'text', 'text' => 'second line'],
        ]],
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Next paragraph'],
            ['type' => 'hardBreak'],
            ['type' => 'text', 'text' => 'with a break'],
        ]],
    ]);
});

it('stores a description of only whitespace as no description', function (): void {
    $entry = gateWriter()->create('user-1', gateWriterFields(['description' => " \r\n \n "]), []);

    expect($entry->get('description'))->toBeNull();
});

it('reads a description back as the text it was built from', function (): void {
    $text = "First line\nsecond line\n\nNext paragraph";
    $entry = gateWriter()->create('user-1', gateWriterFields(['description' => $text]), []);

    expect(gateWriter()->descriptionAsText($entry))->toBe($text);
});

it('reads a missing or malformed description as empty text', function (mixed $stored): void {
    expect(gateWriter()->descriptionAsText(gateWriterStoredListing(['description' => $stored])))->toBe('');
})->with([
    'no description' => [null],
    'a string' => ['plain text'],
]);

it('reads each block of an edited description onto its own line, skipping what is not a node', function (): void {
    $entry = gateWriterStoredListing(['description' => [
        ['type' => 'paragraph', 'content' => [
            'not a node',
            ['type' => 'text', 'text' => 'Intro'],
            ['type' => 'hardBreak'],
            ['type' => 'text', 'text' => 'continued'],
            ['type' => 'text', 'text' => ['not', 'a', 'string']],
        ]],
        'not a block',
        ['type' => 'bulletList', 'content' => [
            ['type' => 'listItem', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'One']]],
            ]],
            ['type' => 'listItem', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Two']]],
            ]],
        ]],
    ]]);

    expect(gateWriter()->descriptionAsText($entry))->toBe("Intro\ncontinued\n\nOne\nTwo");
});

it('stores uploads under random names in the configured container and folder, featured first', function (): void {
    $entry = gateWriter()->create('user-1', gateWriterFields(), [
        UploadedFile::fake()->image('front.jpeg'),
        UploadedFile::fake()->image('side.png'),
    ]);

    $stem = str_repeat('Q', 24);

    expect($entry->get('featured_image'))->toBe("classifieds/{$stem}.jpg")
        ->and($entry->get('gallery'))->toBe(["classifieds/{$stem}.png"])
        ->and(Storage::disk('images')->exists("classifieds/{$stem}.jpg"))->toBeTrue()
        ->and(AssetContainer::findOrFail('images')->asset("classifieds/{$stem}.png")->get('alt'))->toBe('Camera For Sale');
});

it('reads the container and folder from config, falling back when either is not a string', function (): void {
    Storage::fake('files', ['root' => storage_path('framework/testing/disks/files-'.uniqid())]);
    makeClassifiedsContainer('files');

    config(['classifieds.images.container' => 'files', 'classifieds.images.folder' => '/zz-listings/']);

    $entry = gateWriter()->create('user-1', gateWriterFields(), [UploadedFile::fake()->image('front.png')]);
    $path = 'zz-listings/'.str_repeat('Q', 24).'.png';

    expect($entry->get('featured_image'))->toBe($path)
        ->and(Storage::disk('files')->exists($path))->toBeTrue()
        ->and(gateWriterFilesIn(null))->toBe([]);

    config(['classifieds.images.container' => 5, 'classifieds.images.folder' => ['x']]);
    $fallback = gateWriter()->create('user-1', gateWriterFields(), [UploadedFile::fake()->image('front.png')]);

    expect($fallback->get('featured_image'))->toBe('classifieds/'.str_repeat('Q', 24).'.png')
        ->and(Storage::disk('images')->exists('classifieds/'.str_repeat('Q', 24).'.png'))->toBeTrue();
});

it('deletes the files it stored when the new listing cannot be saved', function (): void {
    gateWriterFailEverySave();

    expect(fn (): StatamicEntry => gateWriter()->create('user-1', gateWriterFields(), [UploadedFile::fake()->image('front.png')]))
        ->toThrow(RuntimeException::class, 'the save failed')
        ->and(gateWriterFilesIn('classifieds'))->toBe([]);
});

it('deletes the new files and keeps the old ones when an edit cannot be saved', function (): void {
    gateWriterImageOnDisk('classifieds/old.jpg');
    $entry = gateWriterStoredListing(['featured_image' => 'classifieds/old.jpg', 'gallery' => []]);

    gateWriterFailEverySave();

    expect(fn (): StatamicEntry => gateWriter()->update($entry, gateWriterFields(), [UploadedFile::fake()->image('new.png')]))
        ->toThrow(RuntimeException::class, 'the save failed')
        ->and(gateWriterFilesIn('classifieds'))->toBe(['classifieds/old.jpg']);
});

it("deletes a removed listing's featured image and gallery, and only files in its own folder", function (): void {
    foreach (['classifieds/front.jpg', 'classifieds/side.jpg', 'classifieds/back.jpg', 'classifieds-shared/logo.jpg'] as $path) {
        gateWriterImageOnDisk($path);
    }

    $entry = gateWriterStoredListing([
        'featured_image' => 'classifieds/front.jpg',
        'gallery' => ['classifieds/side.jpg', 'classifieds-shared/logo.jpg', 'classifieds/missing.jpg', 7, 'classifieds/back.jpg'],
    ]);

    gateWriter()->delete($entry);

    expect(gateWriterFilesIn(null))->toBe(['classifieds-shared/logo.jpg'])
        ->and(Entry::find(mustBeString($entry->id(), 'the listing id')))->toBeNull();
});

it('switches the asset reference sweep off while deleting images, and back on after', function (): void {
    gateWriterImageOnDisk('classifieds/front.jpg');
    $entry = gateWriterStoredListing(['featured_image' => 'classifieds/front.jpg']);
    $sweep = [UpdateAssetReferences::class, 'handleDeleted'];
    $sweepRegistered = function () use ($sweep): bool {
        $listeners = Event::getRawListeners()[AssetDeleted::class] ?? [];

        return is_array($listeners) && in_array($sweep, $listeners, true);
    };
    $duringDelete = [];

    expect($sweepRegistered())->toBeTrue();

    Event::listen(AssetDeleted::class, function () use (&$duringDelete, $sweepRegistered): void {
        $duringDelete[] = $sweepRegistered();
    });

    gateWriter()->delete($entry);

    expect($duringDelete)->toBe([false])
        ->and($sweepRegistered())->toBeTrue();
});

it('keeps the stored description when an edit leaves its text unchanged, and replaces it otherwise', function (): void {
    $formatted = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold']]]]]];
    $entry = gateWriterStoredListing(['description' => $formatted, 'account' => 'user-1', 'expiration_date' => '2026-07-01']);

    gateWriter()->update($entry, gateWriterFields(['title' => 'Edited', 'description' => 'Bold']), []);
    $kept = mustBe(StatamicEntry::class, Entry::find(mustBeString($entry->id(), 'the listing id')), 'the edited listing');

    expect($kept->get('description'))->toBe($formatted)
        ->and($kept->get('title'))->toBe('Edited')
        ->and($kept->get('account'))->toBe('user-1')
        ->and($kept->get('expiration_date'))->toBe('2026-07-01');

    gateWriter()->update($kept, gateWriterFields(['description' => 'Plain now']), []);
    $replaced = mustBe(StatamicEntry::class, Entry::find(mustBeString($entry->id(), 'the listing id')), 'the edited listing');

    expect($replaced->get('description'))->toBe([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Plain now']]]]);
});

it("keeps a listing's images when an edit uploads none, and replaces them when it uploads some", function (): void {
    gateWriterImageOnDisk('classifieds/old-front.jpg');
    gateWriterImageOnDisk('classifieds/old-side.jpg');
    $entry = gateWriterStoredListing(['featured_image' => 'classifieds/old-front.jpg', 'gallery' => ['classifieds/old-side.jpg']]);

    gateWriter()->update($entry, gateWriterFields(), []);

    expect($entry->get('featured_image'))->toBe('classifieds/old-front.jpg')
        ->and($entry->get('gallery'))->toBe(['classifieds/old-side.jpg'])
        ->and(gateWriterFilesIn('classifieds'))->toBe(['classifieds/old-front.jpg', 'classifieds/old-side.jpg']);

    gateWriter()->update($entry, gateWriterFields(), [UploadedFile::fake()->image('new.png')]);
    $new = 'classifieds/'.str_repeat('Q', 24).'.png';

    expect($entry->get('featured_image'))->toBe($new)
        ->and($entry->get('gallery'))->toBe([])
        ->and(gateWriterFilesIn('classifieds'))->toBe([$new]);
});

it('files a new listing under the classifieds site, whichever site the application lists first', function (): void {
    // Put another site first, so the entry's default locale is not the classifieds site
    Site::setSites([
        'main' => ['name' => 'Main', 'url' => '/', 'locale' => 'en_US'],
        'inside_classifieds' => ['name' => 'Inside Classifieds', 'url' => '/classifieds/', 'locale' => 'en_US'],
    ]);

    $entry = gateWriter()->create('user-1', gateWriterFields(), []);

    expect($entry->locale())->toBe('inside_classifieds');
});

it('saves a new listing to the site the `classifieds.site` setting names', function (): void {
    Site::setSites([
        'inside_classifieds' => ['name' => 'Inside Classifieds', 'url' => '/classifieds/', 'locale' => 'en_US'],
        'board' => ['name' => 'Board', 'url' => '/board/', 'locale' => 'en_US'],
    ]);
    config()->set('classifieds.site', 'board');

    $entry = gateWriter()->create('user-1', gateWriterFields(), []);

    expect($entry->locale())->toBe('board');
});
