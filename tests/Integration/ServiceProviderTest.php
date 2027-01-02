<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Addon;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Scope;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint as StatamicBlueprint;
use Statamic\Fields\Field;
use Statamic\Sites\Sites;
use Statamic\Statamic;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;
use UAMSWeb\Aether\Classifieds\Http\Middleware\RedirectGuestToLogin;
use UAMSWeb\Aether\Classifieds\Jobs\UnpublishExpiredClassifieds;
use UAMSWeb\Aether\Classifieds\Scopes\LiveClassifieds;
use UAMSWeb\Aether\Classifieds\ServiceProvider;

/**
 * The add-on boots inside a minimal Statamic.
 *
 * @command  vendor/bin/pest tests/Integration/ServiceProviderTest.php
 */
it('is discovered by Statamic as an add-on', function (): void {
    // Expect the add-on among those Statamic booted
    expect(Addon::all()->map->package()->all())->toContain('uams-web/aether-classifieds');
});

it('publishes its config file under the tag the README names', function (): void {
    // Read the paths published under the config tag
    $paths = ServiceProvider::pathsToPublish(null, 'aether-classifieds-config');

    // Expect the package config to publish to the app's config directory
    expect(array_map(realpath(...), array_keys($paths)))->toBe([realpath(__DIR__.'/../../config/classifieds.php')])
        ->and(array_values($paths))->toBe([config_path('classifieds.php')]);
});

/**
 * The registered route with a name, failing by name when there is none.
 */
function namedClassifiedsRoute(string $name): IlluminateRoute
{
    return mustBe(IlluminateRoute::class, Route::getRoutes()->getByName($name), 'route '.$name);
}

it('merges its defaults under the classifieds key the code reads', function (): void {
    // Expect each default the add-on carries to be readable
    expect(config('classifieds.listing_days'))->toBe(90)
        ->and(config('classifieds.throttle'))->toBe(['posts_per_hour' => 20, 'edits_per_hour' => 60])
        ->and(config('classifieds.expiry.cron'))->toBe('5 0 * * *')
        ->and(config('classifieds.site'))->toBe('inside_classifieds')
        ->and(config('classifieds.middleware'))->toBe(['statamic.web', RedirectGuestToLogin::class]);
});

it('serves the classified blueprint to the collection under its own handle', function (): void {
    // Define the collection the way a host does, without a blueprint file of its own
    Collection::make('classifieds')->save();

    // Read the blueprints the collection lists
    $blueprints = Blueprint::in('collections/classifieds');
    $blueprint = mustBe(StatamicBlueprint::class, $blueprints->first(), 'classified blueprint');

    // Read the handles it declares
    $declared = collect(Arr::dot($blueprint->contents()))
        ->filter(fn (mixed $value, string $key): bool => str_ends_with($key, '.handle'))
        ->values()
        ->all();

    // Expect the add-on's blueprint, under the handle the site stores entries with
    expect($blueprints->map->handle()->values()->all())->toBe(['classified'])
        ->and($declared)->toContain('title', 'classified_categories', 'price', 'expiration_date', 'account');
});

it('takes its shared fields from aether-shared, with no host fieldset loaded', function (): void {
    // Define the collection the way a host does, and read the add-on's blueprint
    Collection::make('classifieds')->save();
    $blueprint = mustBe(StatamicBlueprint::class, Blueprint::in('collections/classifieds')->first(), 'classified blueprint');

    // Collect the field each imported field names, keyed by its handle
    $contents = $blueprint->contents();
    $references = collect(Arr::dot($contents))
        ->filter(fn (mixed $value, string $key): bool => str_ends_with($key, '.field') && is_string($value))
        ->mapWithKeys(function (mixed $value, string $key) use ($contents): array {
            $handle = Arr::get($contents, substr($key, 0, -strlen('.field')).'.handle');

            return [is_string($handle) ? $handle : $key => $value];
        })
        ->all();

    // Expect each shared field to name aether-shared, and to resolve from it alone
    expect($references)->toBe([
        'description' => 'aether-shared::uamsweb_common.article',
        'featured_image' => 'aether-shared::uamsweb_common_images.image',
    ])
        ->and(mustBe(Field::class, $blueprint->field('description'), 'description field')->type())->toBe('bard')
        ->and(mustBe(Field::class, $blueprint->field('featured_image'), 'featured image field')->type())->toBe('assets');
});

it('serves the board templates and the expiry notice under their own names', function (): void {
    // Expect each view the board and the job render to resolve
    foreach (['index', 'show', 'my_listings', 'post_form', 'remove_listing', '_card', '_listing'] as $view) {
        expect(View::exists('classifieds.'.$view))->toBeTrue();
    }

    expect(View::exists('emails.classifieds.listing-expired'))->toBeTrue();
});

it('registers the live_classifieds scope under its handle', function (): void {
    // Expect Statamic to resolve the scope the board index names
    expect(Scope::find('live_classifieds'))->toBeInstanceOf(LiveClassifieds::class);
});

it('registers the is_expired computed on the classifieds collection', function (): void {
    // Define the collection and one listing whose date has passed
    Collection::make('classifieds')->save();
    $listing = mustBe(StatamicEntry::class, Entry::make(), 'entry');
    $listing->collection('classifieds');
    $listing->slug('old');
    $listing->data(['expiration_date' => '2000-01-01']);

    // Expect the computed to read the stored date
    expect($listing->value('is_expired'))->toBeTrue();
});

it('limits posting and editing separately, per account or else per address', function (string $limiter, int $perHour): void {
    // Resolve the limiter the routes name
    $resolved = mustBe(Closure::class, RateLimiter::limiter($limiter), 'limiter');

    // Ask it for a visitor with no account
    $request = Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.9']);
    $limit = mustBe(Limit::class, $resolved($request), 'limit');

    // Expect the configured allowance, keyed by the limiter and the address
    expect($limit->maxAttempts)->toBe($perHour)
        ->and($limit->decaySeconds)->toBe(3600)
        ->and($limit->key)->toBe($limiter.':203.0.113.9');
})->with([
    'posting' => ['classifieds-post', 20],
    'editing' => ['classifieds-edit', 60],
]);

it('routes the poster pages under the classifieds site, with their names unchanged', function (): void {
    // Give the application the site the routes name
    app(Sites::class)->setSites(['inside_classifieds' => ['name' => 'Classifieds', 'url' => '/inside/classifieds', 'locale' => 'en_US']]);
    expect(Site::get('inside_classifieds'))->not->toBeNull();

    // Register the routes the way Statamic does once it has the site
    new ReflectionMethod(ServiceProvider::class, 'registerListingRoutes')->invoke(app()->getProvider(ServiceProvider::class));
    Route::getRoutes()->refreshNameLookups();

    // Expect the seven routes, their verbs and their middleware
    $expected = [
        'classifieds.listings.index' => ['GET', 'inside/classifieds/my-listings', 'index'],
        'classifieds.listings.create' => ['GET', 'inside/classifieds/my-listings/new', 'create'],
        'classifieds.listings.store' => ['POST', 'inside/classifieds/my-listings', 'store'],
        'classifieds.listings.edit' => ['GET', 'inside/classifieds/my-listings/{listing}/edit', 'edit'],
        'classifieds.listings.remove' => ['GET', 'inside/classifieds/my-listings/{listing}/remove', 'confirmRemoval'],
        'classifieds.listings.update' => ['PUT', 'inside/classifieds/my-listings/{listing}', 'update'],
        'classifieds.listings.destroy' => ['DELETE', 'inside/classifieds/my-listings/{listing}', 'destroy'],
    ];

    foreach ($expected as $name => [$verb, $uri, $method]) {
        $route = namedClassifiedsRoute($name);
        expect($route->methods())->toContain($verb)
            ->and($route->uri())->toBe($uri)
            ->and($route->getActionName())->toBe(ClassifiedListingController::class.'@'.$method)
            ->and($route->gatherMiddleware())->toContain('statamic.web', RedirectGuestToLogin::class);
    }

    expect(namedClassifiedsRoute('classifieds.listings.store')->gatherMiddleware())->toContain('throttle:classifieds-post')
        ->and(namedClassifiedsRoute('classifieds.listings.update')->gatherMiddleware())->toContain('throttle:classifieds-edit')
        ->and(namedClassifiedsRoute('classifieds.listings.destroy')->gatherMiddleware())->toContain('throttle:classifieds-edit');
});

it('registers no poster routes when the application has no classifieds site', function (): void {
    // Name a site no application site carries
    config(['classifieds.site' => 'no_such_site']);

    // Register the routes the way Statamic does once it has the site
    new ReflectionMethod(ServiceProvider::class, 'registerListingRoutes')->invoke(app()->getProvider(ServiceProvider::class));
    Route::getRoutes()->refreshNameLookups();

    // Expect nothing registered
    expect(Route::getRoutes()->getByName('classifieds.listings.index'))->toBeNull();
});

it('schedules the expiry job on the configured cadence, in the display timezone', function (): void {
    // Run the scheduling hook against a scheduler of its own
    config(['statamic.system.display_timezone' => 'America/Chicago']);
    $schedule = new Schedule;
    new ReflectionMethod(ServiceProvider::class, 'schedule')->invoke(app()->getProvider(ServiceProvider::class), $schedule);

    // Expect the one job event, on the default cadence
    $events = $schedule->events();
    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(CallbackEvent::class)
        ->and($events[0]->expression)->toBe('5 0 * * *')
        ->and($events[0]->timezone)->toBe('America/Chicago')
        ->and($events[0]->description)->toBe(UnpublishExpiredClassifieds::class);
});

it('schedules nothing when the expiry is turned off', function (mixed $enabled): void {
    // Turn the expiry off and run the scheduling hook
    config(['classifieds.expiry.enabled' => $enabled]);
    $schedule = new Schedule;
    new ReflectionMethod(ServiceProvider::class, 'schedule')->invoke(app()->getProvider(ServiceProvider::class), $schedule);

    // Expect no event
    expect($schedule->events())->toHaveCount(0);
})->with([
    'disabled' => [false],
    'not a boolean' => ['yes'],
]);

it('registers the poster routes with Statamic, to be added once it has the site', function (): void {
    // Give the application the site the routes name
    app(Sites::class)->setSites(['inside_classifieds' => ['name' => 'Classifieds', 'url' => '/', 'locale' => 'en_US']]);

    // Run the route callbacks Statamic runs for the front end
    Statamic::additionalWebRoutes();
    Route::getRoutes()->refreshNameLookups();

    // Expect the add-on's callback among them
    expect(Route::getRoutes()->getByName('classifieds.listings.index'))->not->toBeNull();
});

it('limits to 20 an hour when the configured allowance is not a whole number', function (mixed $configured): void {
    config(['classifieds.throttle.posts_per_hour' => $configured]);

    $resolved = mustBe(Closure::class, RateLimiter::limiter('classifieds-post'), 'limiter');
    $limit = mustBe(Limit::class, $resolved(Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.9'])), 'limit');

    expect($limit->maxAttempts)->toBe(20);
})->with([
    'a numeric string' => ['5'],
    'null' => [null],
]);

it('limits to the configured whole-number allowance', function (): void {
    config(['classifieds.throttle.posts_per_hour' => 7]);

    $resolved = mustBe(Closure::class, RateLimiter::limiter('classifieds-post'), 'limiter');
    $limit = mustBe(Limit::class, $resolved(Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.9'])), 'limit');

    expect($limit->maxAttempts)->toBe(7);
});

it('schedules nothing when the configured cadence is empty', function (): void {
    config(['classifieds.expiry.cron' => '']);
    $schedule = new Schedule;
    new ReflectionMethod(ServiceProvider::class, 'schedule')->invoke(app()->getProvider(ServiceProvider::class), $schedule);

    expect($schedule->events())->toHaveCount(0);
});
