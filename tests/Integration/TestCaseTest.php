<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Addons\Manifest;
use UAMSWeb\Aether\Classifieds\Tests\TestCase;

/**
 * What the Integration suite's base class does to keep parallel workers apart.
 *
 * @command  vendor/bin/pest tests/Integration/TestCaseTest.php --parallel --processes=4
 */
it('names an add-on manifest per parallel worker', function (): void {
    // A worker token names its own file, and no token leaves Statamic's path alone
    expect(TestCase::addonsCachePath('2'))->toBe('bootstrap/cache/test_2_addons.php')
        ->and(TestCase::addonsCachePath(3))->toBe('bootstrap/cache/test_3_addons.php')
        ->and(TestCase::addonsCachePath(null))->toBeNull();
});

it("boots Statamic on this worker's own add-on manifest", function (): void {
    // Boot again from a clean variable, as the first test in a worker does
    unset($_SERVER['STATAMIC_ADDONS_CACHE']);
    $this->refreshApplication();

    // In a parallel run the worker's own file, and Statamic's usual one in a serial run
    $expected = TestCase::addonsCachePath($_SERVER['TEST_TOKEN'] ?? null) ?? 'bootstrap/cache/addons.php';

    expect(app(Manifest::class)->manifestPath)->toBe(app()->basePath($expected));
});

it('names a search index directory per parallel worker', function (): void {
    // A worker token names its own directory, and no token leaves Statamic's path alone
    expect(TestCase::searchIndexPath('2'))->toBe(storage_path('statamic/search-2'))
        ->and(TestCase::searchIndexPath(3))->toBe(storage_path('statamic/search-3'))
        ->and(TestCase::searchIndexPath(null))->toBeNull();
});

it("writes a saved user's search index under this worker's own directory", function (): void {
    // In a parallel run the worker's own directory, and Statamic's usual one in a serial run
    $expected = TestCase::searchIndexPath($_SERVER['TEST_TOKEN'] ?? null) ?? storage_path('statamic/search');
    File::deleteDirectory($expected);

    posterNamed('ada@example.com', 'Ada Poster');

    expect(config('statamic.search.drivers.local.path'))->toBe($expected)
        ->and($expected)->toBeDirectory();
});
