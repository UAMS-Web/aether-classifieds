<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Classifieds;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Query\Scopes\Scope;
use Statamic\Sites\Site as SiteInstance;
use Statamic\Statamic;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;
use UAMSWeb\Aether\Classifieds\Jobs\UnpublishExpiredClassifieds;
use UAMSWeb\Aether\Classifieds\Scopes\LiveClassifieds;
use UAMSWeb\Aether\Classifieds\Services\ClassifiedsComputedsRegistrar;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. It serves the `classifieds` collection's blueprint and the
 * board's views, the poster's `my-listings` routes, the posting and editing rate
 * limiters, the `live_classifieds` scope, the `is_expired` computed field and the
 * expiry job's schedule. The host keeps the `classifieds` collection and the
 * `classified_categories` taxonomy definitions, the `inside_classifieds` site, the
 * images asset container and the layout partials the views render through.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * Assigned in the constructor rather than as a property default: coverage
     * drivers do not report a property default as an executable line, so
     * mutation testing could not reach it there.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    protected $vite;

    /**
     * Create the provider and set the Vite build.
     *
     * @param  Application  $app
     */
    public function __construct($app)
    {
        parent::__construct($app);

        // Point Statamic at the Control Panel entry points and the committed build
        $this->vite = [
            'input' => [
                'resources/js/cp.js',
                'resources/css/cp.css',
            ],
            'publicDirectory' => 'resources/dist',
        ];
    }

    /**
     * The add-on's query scopes, which Statamic registers under their snake-case
     * handles (`live_classifieds`).
     *
     * @var list<class-string<Scope>>
     */
    protected $scopes = [
        // A property default holds no executable line, so coverage reports the item as uncovered
        // although tests/Integration/ServiceProviderTest.php resolves the scope by its handle.
        // @pest-mutate-ignore: RemoveArrayItem
        LiveClassifieds::class,
    ];

    /**
     * Merge the add-on's defaults under the `classifieds` key the code reads.
     */
    #[\Override]
    public function register(): void
    {
        // Neither Illuminate's provider nor Statamic's `AddonServiceProvider` (6.43.1) defines a
        // `register()` body, so the call changes nothing today; it keeps a later parent's registration.
        // @pest-mutate-ignore: RemoveMethodCall
        parent::register();

        $this->mergeConfigFrom(self::configPath(), 'classifieds');
    }

    /**
     * Boot the add-on once Statamic has booted.
     */
    public function bootAddon(): void
    {
        // Let a host copy the defaults into its own `config/` to change them
        $this->publishes([self::configPath() => config_path('classifieds.php')], 'aether-classifieds-config');

        // Serve the blueprint as the collection's own, with its handle unchanged
        Blueprint::addNamespace('collections.classifieds', self::collectionBlueprintPath());

        // Serve the board's templates and the expiry notice under their own names, after the host's views:
        // a host that still carries a copy keeps its copy
        View::addLocation(self::viewsPath());

        // Limit posting and editing per account
        $this->registerRateLimiters();

        // Route the poster's pages ahead of Statamic's catch-all
        Statamic::pushWebRoutes(fn () => $this->registerListingRoutes());

        // Share one definition of expiry between the board index and a listing's page
        $this->app->make(ClassifiedsComputedsRegistrar::class)->register();
    }

    /**
     * The add-on's default configuration file.
     */
    public static function configPath(): string
    {
        return __DIR__.'/../config/classifieds.php';
    }

    /**
     * The directory holding the `classifieds` collection's blueprints in this add-on.
     *
     * They are read from here in place of the host's
     * `resources/blueprints/collections/classifieds/`, which Statamic then no longer
     * reads. Saving one in the Control Panel writes an override to the host's
     * `resources/blueprints/vendor/collections/classifieds/`, which wins.
     *
     * Listing them needs the `statamic/cms` patch UAMS-Web/patches-statamic-cms#6
     * adds: on 6.40.0 unpatched, a collection listing its blueprints from an added
     * namespace fails with "Undefined array key 0".
     */
    public static function collectionBlueprintPath(): string
    {
        return __DIR__.'/../resources/collection-blueprints/classifieds';
    }

    /**
     * The directory holding the board's views and the expiry notice.
     */
    public static function viewsPath(): string
    {
        return __DIR__.'/../resources/views';
    }

    /**
     * Schedule the job that unpublishes expired listings, unless the host turned it off.
     *
     * The cadence is read in the display timezone because a listing expires at the start of the
     * audience's calendar day, not UTC's.
     *
     * @param  Schedule  $schedule  The application's scheduler.
     */
    #[\Override]
    protected function schedule(Schedule $schedule): void
    {
        $cron = config('classifieds.expiry.cron');

        // A host config without a usable cadence schedules nothing, rather than failing every console command
        if (config('classifieds.expiry.enabled') !== true || ! \is_string($cron) || $cron === '') {
            return;
        }

        $schedule->job(new UnpublishExpiredClassifieds)
            ->cron($cron)
            ->timezone(Statamic::displayTimezone());
    }

    /**
     * Register the `classifieds-post` and `classifieds-edit` rate limiters.
     *
     * Each has its own key prefix, so edits never count against the posting allowance, and is keyed by
     * account, falling back to the client IP.
     */
    private function registerRateLimiters(): void
    {
        foreach (['classifieds-post' => 'posts_per_hour', 'classifieds-edit' => 'edits_per_hour'] as $limiter => $setting) {
            RateLimiter::for($limiter, function (Request $request) use ($limiter, $setting): Limit {
                /** @var Authenticatable|null $user */
                $user = $request->user();
                $perHour = config('classifieds.throttle.'.$setting);
                $identity = $user?->getAuthIdentifier();

                return Limit::perHour(\is_int($perHour) ? $perHour : 20)
                    ->by($limiter.':'.(\is_string($identity) ? $identity : ($request->ip() ?? 'unknown')));
            });
        }
    }

    /**
     * Register the signed-in poster's pages under the classifieds site's URL prefix.
     *
     * The prefix and the middleware come from `classifieds.site` and `classifieds.middleware`. The
     * pages sit before Statamic's catch-all, so `statamic.web` resolves the site from the URL and
     * they carry its layout. A site the application does not have leaves them unregistered.
     */
    private function registerListingRoutes(): void
    {
        $handle = config('classifieds.site');
        $site = \is_string($handle) ? Site::get($handle) : null;

        if (! $site instanceof SiteInstance) {
            return;
        }

        $url = $site->url();
        $middleware = config('classifieds.middleware');

        // A site without a URL has no prefix to route under
        if (! \is_string($url)) {
            return;
        }

        Route::prefix(URL::makeRelative($url).'/my-listings')
            ->middleware(\is_array($middleware) ? $middleware : [])
            ->name('classifieds.listings.')
            ->group(function (): void {
                Route::get('/', [ClassifiedListingController::class, 'index'])->name('index');
                Route::get('new', [ClassifiedListingController::class, 'create'])->name('create');
                Route::post('/', [ClassifiedListingController::class, 'store'])->name('store')->middleware('throttle:classifieds-post');
                Route::get('{listing}/edit', [ClassifiedListingController::class, 'edit'])->name('edit');
                Route::get('{listing}/remove', [ClassifiedListingController::class, 'confirmRemoval'])->name('remove');
                Route::put('{listing}', [ClassifiedListingController::class, 'update'])->name('update')->middleware('throttle:classifieds-edit');
                Route::delete('{listing}', [ClassifiedListingController::class, 'destroy'])->name('destroy')->middleware('throttle:classifieds-edit');
            });
    }
}
