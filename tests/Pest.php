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

use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Statamic\Auth\User as StatamicUser;
use Statamic\Entries\Entry;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\User;
use Statamic\Fields\FieldsetRepository;
use Statamic\Modifiers\Modifier;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\Classifieds\ServiceProvider;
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
        $query = mustBe(EntryQueryBuilder::class, EntryFacade::query(), 'the entry query');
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

if (! function_exists('bootPosterPages')) {
    /**
     * Boot the application the poster pages' tests drive: the classifieds site, the add-on's routes ahead of
     * Statamic's catch-all, the host's layout stand-ins and its `civil_date` modifier, at a fixed time.
     */
    function bootPosterPages(): void
    {
        bootClassifiedsSite();

        config(['statamic.system.display_timezone' => 'America/Chicago']);

        // Noon in Little Rock on a fixed day, so the 90-day expiry is exact
        Carbon::setTestNow(Carbon::parse('2026-06-15 17:00:00', 'UTC'));

        View::addLocation(__DIR__.'/Support/views');

        // Register the routes the way Statamic does once the application has the classifieds site
        new ReflectionMethod(ServiceProvider::class, 'registerListingRoutes')->invoke(app()->getProvider(ServiceProvider::class));

        // Put them ahead of Statamic's catch-all, where `pushWebRoutes` puts them in a booted application
        $routes = Route::getRoutes()->getRoutes();
        $ours = array_filter($routes, fn (IlluminateRoute $route): bool => str_starts_with((string) $route->getName(), 'classifieds.listings.'));
        $collection = new RouteCollection;

        foreach ([...$ours, ...array_diff_key($routes, $ours)] as $route) {
            $collection->add($route);
        }

        $collection->refreshNameLookups();
        $collection->refreshActionLookups();

        app('router')->setRoutes($collection);

        // The host's modifier the index template formats a date with, which prints the date as it is
        (new class extends Modifier
        {
            /** @var string */
            protected static $handle = 'civil_date';

            /** @param  array<int, mixed>  $params */
            public function index(mixed $value, array $params, mixed $context): mixed
            {
                return $value;
            }
        })::register();
    }
}

if (! function_exists('posterNamed')) {
    /** Save a signed-in-able poster. */
    function posterNamed(string $email, string $name): StatamicUser
    {
        /** @var StatamicUser $user */
        $user = User::make();
        $user->email($email);
        $user->set('name', $name);
        $user->password('a-long-test-password');
        $user->save();

        return $user;
    }
}

if (! function_exists('posterIdOf')) {
    /** A user's id, the value a listing's `account` stores. */
    function posterIdOf(StatamicUser $user): string
    {
        return mustBeString($user->getAuthIdentifier(), 'the poster id');
    }
}

if (! function_exists('listingIdOf')) {
    /** A listing's entry id. */
    function listingIdOf(Entry $entry): string
    {
        return mustBeString($entry->id(), 'the listing id');
    }
}

if (! function_exists('savedListing')) {
    /**
     * Save a listing directly, bound to the given account.
     *
     * @param  array<string, mixed>  $data  Stored fields to add or replace.
     */
    function savedListing(string $title, ?string $account, array $data = []): Entry
    {
        /** @var Entry $entry */
        $entry = EntryFacade::make();
        $entry->collection('classifieds');
        $entry->locale('inside_classifieds');
        $entry->slug('listing-'.Str::slug($title));
        $entry->published(true);
        $entry->date(Carbon::now()->subDay());
        $entry->data(array_merge([
            'title' => $title,
            'contact_name' => 'Owner',
            'contact_email' => 'owner@example.com',
            'expiration_date' => '2026-09-01',
            'account' => $account,
        ], $data));
        $entry->save();

        return $entry;
    }
}

if (! function_exists('listingSubmission')) {
    /**
     * A complete, valid form submission, with overrides.
     *
     * @param  array<array-key, mixed>  $overrides  Fields to replace.
     * @return array<array-key, mixed>
     */
    function listingSubmission(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Oak dresser',
            'description' => "Solid oak, six drawers.\nMinor scratches.\n\nPick up only.",
            'price' => '120',
            'contact_name' => 'Ada Poster',
            'contact_email' => 'ada@example.com',
            'contact_phone' => '501-555-0100',
            'location' => 'Little Rock',
        ], $overrides);
    }
}

if (! function_exists('listingTitled')) {
    /** The listing with the given title, or null. */
    function listingTitled(string $title): ?Entry
    {
        foreach (classifiedListings() as $entry) {
            if ($entry->get('title') === $title) {
                return $entry;
            }
        }

        return null;
    }
}
