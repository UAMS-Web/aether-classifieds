<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Classifieds\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use ReflectionClass;
use Statamic\Facades\Fieldset;
use Statamic\Testing\AddonTestCase;
use UAMSWeb\Aether\Classifieds\ServiceProvider;
use UAMSWeb\Aether\Shared\ServiceProvider as SharedServiceProvider;

/**
 * Base class for the Integration suite: boots a minimal Statamic through
 * Orchestra Testbench with this add-on's provider registered.
 */
abstract class TestCase extends AddonTestCase
{
    /**
     * The add-on provider Statamic's test case registers before each test.
     *
     * @var string Class name of this add-on's service provider.
     */
    protected string $addonServiceProvider = ServiceProvider::class;

    /**
     * Where each Stache store keeps its files, below the test's content root.
     *
     * @var array<string, string>
     */
    private const array CONTENT_DIRECTORIES = [
        'taxonomies' => 'taxonomies',
        'terms' => 'taxonomies',
        'collections' => 'collections',
        'entries' => 'collections',
        'navigation' => 'navigation',
        'globals' => 'globals',
        'global-variables' => 'globals',
        'asset-containers' => 'assets',
        'nav-trees' => 'structures/navigation',
        'collection-trees' => 'structures/collections',
        'form-submissions' => 'submissions',
        'users' => 'users',
    ];

    /**
     * The temporary directory holding this test's content, set while the environment is configured.
     */
    private ?string $contentRoot = null;

    /**
     * Give each parallel worker its own license-check cache, after Statamic's
     * test case sets the shared one.
     *
     * Every authenticated Control Panel page asks Statamic's license check, which
     * takes a file lock in the `outpost` cache store. Statamic's `AddonTestCase`
     * points that store at one directory for every worker, so on Windows a worker
     * opening the lock file while another holds it fails with "Permission denied",
     * failing whichever test was rendering a page (#126). A directory per worker
     * keeps the lock and the cached response apart, and still keeps the response
     * between tests, so the check does not reach the network on every test.
     *
     * Statamic sets the store here rather than in `defineEnvironment()`, which runs
     * first, so the override must follow the parent call.
     *
     * @param  Application  $app  The application being configured.
     */
    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        // Let Statamic's test case configure the environment first
        parent::getEnvironmentSetUp($app);

        // Point the license-check cache at this worker's directory, if any
        $path = self::outpostCachePath($_SERVER['TEST_TOKEN'] ?? null);
        if ($path !== null) {
            $app['config']->set('cache.stores.outpost.path', $path);
        }

        // Keep every Stache store in this test's own temporary directory
        $this->contentRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aether-classifieds-'.getmypid().'-'.uniqid();
        $root = str_replace(DIRECTORY_SEPARATOR, '/', $this->contentRoot);

        foreach (self::CONTENT_DIRECTORIES as $store => $directory) {
            $app['config']->set("statamic.stache.stores.{$store}.directory", $root.'/'.$directory);
        }
    }

    /**
     * Serve `aether-shared`'s fieldsets under its namespace, as a host that installs it does.
     *
     * The blueprint names its shared fields as `aether-shared::<fieldset>.<field>`. In a host
     * that namespace comes from `aether-shared`'s own provider; this test case registers only
     * this add-on's provider, so the namespace is pointed at the installed package here. No
     * host fieldset is loaded, so a field resolves only from what this add-on requires.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Fieldset::addNamespace('aether-shared', self::sharedFieldsetsPath());
    }

    /**
     * The `resources/fieldsets` directory of the installed `uams-web/aether-shared` package.
     *
     * @return string The absolute path to the directory.
     */
    public static function sharedFieldsetsPath(): string
    {
        // The provider lives in the package's `src/`, one level below its root
        $provider = (string) new ReflectionClass(SharedServiceProvider::class)->getFileName();

        return dirname($provider, 2).'/resources/fieldsets';
    }

    /**
     * Remove this test's temporary content directory.
     */
    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->contentRoot !== null && is_dir($this->contentRoot)) {
            (new Filesystem)->deleteDirectory($this->contentRoot);
        }
    }

    /**
     * The license-check cache directory for a parallel worker token, or null
     * outside a parallel run.
     *
     * @param  mixed  $token  The parallel worker token, or null outside a parallel run.
     * @return ?string The worker's cache directory, or null without a usable token.
     */
    public static function outpostCachePath(mixed $token): ?string
    {
        return is_string($token) || is_int($token) ? storage_path("framework/cache/outpost-data-{$token}") : null;
    }

    /**
     * Give the application an encryption key, which a Control Panel request
     * needs for its session, and register the REST and GraphQL routes.
     *
     * @param  Application  $app  The application being configured.
     */
    protected function defineEnvironment($app): void
    {
        // Set an encryption key for the session
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        // Statamic registers the REST and GraphQL routes while booting, and only when
        // enabled, so they are enabled here; which resources they expose, and the Pro
        // edition they require, are read per request and left to each test.
        $app['config']->set('statamic.api.enabled', true);
        $app['config']->set('statamic.graphql.enabled', true);
    }
}
