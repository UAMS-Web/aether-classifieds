<?php

/**
 * Pest configuration for the add-on.
 *
 * Integration tests boot a minimal Statamic through Orchestra Testbench via
 * `Tests\TestCase`; Unit tests stay on PHPUnit's own base class and boot
 * nothing. Shared helpers and custom expectations go here when the suite
 * grows them.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Statamic\Entries\Entry;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Fields\FieldsetRepository;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\Classifieds\Tests\TestCase;

pest()->extend(TestCase::class)->in('Integration');

if (! function_exists('mustBe')) {
    /**
     * Narrow a value to an instance of a class, failing by name when it is not one.
     *
     * @template T of object
     *
     * @param  class-string<T>  $expected  The class the value must be an instance of.
     * @param  mixed  $value  The value to narrow.
     * @param  string  $subject  What the value is, named for the failure message.
     * @return T The value, typed as the class.
     */
    function mustBe(string $expected, mixed $value, string $subject): object
    {
        if (! $value instanceof $expected) {
            throw new RuntimeException(sprintf('Expected %s to be a %s, got %s.', $subject, $expected, get_debug_type($value)));
        }

        return $value;
    }
}

if (! function_exists('bootClassifiedsSite')) {
    /**
     * Give the booted application what the add-on reads from its host: the `inside_classifieds`
     * site, the `classifieds` collection, and an `images` asset container on a faked disk.
     *
     * Content lands in the test's own temporary directory (`Tests\TestCase`), so nothing outlives it.
     */
    function bootClassifiedsSite(): void
    {
        Site::setSites([
            'inside_classifieds' => ['name' => 'Inside Classifieds', 'url' => '/', 'locale' => 'en_US'],
        ]);

        Storage::fake('images', ['root' => storage_path('framework/testing/disks/images-'.uniqid())]);

        // Stand in for the host's shared fieldsets the blueprint references
        app(FieldsetRepository::class)->setDirectory(__DIR__.'/Support/fieldsets');

        makeClassifiedsCollection('classifieds', '/{slug}');
        makeClassifiedsContainer('images');

        $taxonomy = mustBe(Statamic\Taxonomies\Taxonomy::class, Taxonomy::make('classified_categories'), 'the categories taxonomy');
        $taxonomy->save();
    }
}

if (! function_exists('makeClassifiedsCollection')) {
    /**
     * Save a dated collection on the `inside_classifieds` site.
     *
     * @param  string  $handle  The collection handle.
     * @param  string|null  $routes  The collection's route, if it has one.
     */
    function makeClassifiedsCollection(string $handle, ?string $routes = null): void
    {
        $collection = mustBe(Statamic\Entries\Collection::class, Collection::make($handle), 'the collection');
        $collection->dated(true);
        $collection->sites(['inside_classifieds']);

        if ($routes !== null) {
            $collection->routes($routes);
        }

        $collection->save();
    }
}

if (! function_exists('makeClassifiedsContainer')) {
    /**
     * Save an asset container on the faked disk of the same name.
     *
     * @param  string  $handle  The container and disk handle.
     */
    function makeClassifiedsContainer(string $handle): void
    {
        $container = mustBe(Statamic\Assets\AssetContainer::class, AssetContainer::make($handle), 'the asset container');
        $container->disk($handle);
        $container->save();
    }
}

if (! function_exists('classifiedListings')) {
    /**
     * Every entry in the `classifieds` collection.
     *
     * @return list<Entry>
     */
    function classifiedListings(): array
    {
        $query = mustBe(EntryQueryBuilder::class, Statamic\Facades\Entry::query(), 'the entry query');
        $query->where('collection', 'classifieds');

        $listings = [];

        foreach (mustBe(Illuminate\Support\Collection::class, $query->get(), 'the listings')->all() as $entry) {
            $listings[] = mustBe(Entry::class, $entry, 'a listing');
        }

        return $listings;
    }
}

if (! function_exists('mustBeString')) {
    /**
     * Narrow a value to a string, failing by name when it is not one.
     *
     * @param  mixed  $value  The value to narrow.
     * @param  string  $subject  What the value is, named for the failure message.
     */
    function mustBeString(mixed $value, string $subject): string
    {
        if (! is_string($value)) {
            throw new RuntimeException(sprintf('Expected %s to be a string, got %s.', $subject, get_debug_type($value)));
        }

        return $value;
    }
}

if (! function_exists('mustExist')) {
    /**
     * Narrow a value to non-null, failing by name when it is null.
     *
     * @template T
     *
     * @param  T|null  $value  The value to narrow.
     * @param  string  $subject  What the value is, named for the failure message.
     * @return T The value.
     */
    function mustExist(mixed $value, string $subject): mixed
    {
        if ($value === null) {
            throw new RuntimeException(sprintf('Expected %s to exist.', $subject));
        }

        return $value;
    }
}
