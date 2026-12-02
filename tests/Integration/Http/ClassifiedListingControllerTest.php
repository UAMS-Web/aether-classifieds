<?php

declare(strict_types=1);

use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Auth\User as StatamicUser;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Modifiers\Modifier;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;
use UAMSWeb\Aether\Classifieds\ServiceProvider;

covers(ClassifiedListingController::class);

/**
 * The poster's pages, driven over HTTP through the routes the add-on registers: the index of a
 * poster's own listings, the posting and edit forms, and posting, editing and removing a listing.
 *
 * The templates render inside the host's layout, so the test supplies stand-ins for the layout and the
 * partials the views call (`tests/Support/views`) and for the host's `civil_date` modifier. A listing is
 * saved to the test's own temporary content directory.
 *
 * @command  vendor/bin/pest tests/Integration/Http/ClassifiedListingControllerTest.php
 */
beforeEach(function (): void {
    bootClassifiedsSite();

    config(['statamic.system.display_timezone' => 'America/Chicago']);

    // Noon in Little Rock on a fixed day, so the 90-day expiry is exact
    Carbon::setTestNow(Carbon::parse('2026-06-15 17:00:00', 'UTC'));

    View::addLocation(__DIR__.'/../../Support/views');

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
});

afterEach(function (): void {
    Carbon::setTestNow();
});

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

/** A user's id, the value a listing's `account` stores. */
function posterIdOf(StatamicUser $user): string
{
    return mustBeString($user->getAuthIdentifier(), 'the poster id');
}

/** A listing's entry id. */
function listingIdOf(StatamicEntry $entry): string
{
    return mustBeString($entry->id(), 'the listing id');
}

/**
 * Save a listing directly, bound to the given account.
 *
 * @param  array<string, mixed>  $data  Stored fields to add or replace.
 */
function savedListing(string $title, ?string $account, array $data = []): StatamicEntry
{
    /** @var StatamicEntry $entry */
    $entry = Entry::make();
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

/** The listing with the given title, or null. */
function listingTitled(string $title): ?StatamicEntry
{
    foreach (classifiedListings() as $entry) {
        if ($entry->get('title') === $title) {
            return $entry;
        }
    }

    return null;
}

it('sends a visitor who is not signed in to the login page, whichever page they ask for', function (string $method, string $path): void {
    $this->call($method, $path)->assertRedirect('/login');

    expect(classifiedListings())->toBe([]);
})->with([
    'my listings' => ['GET', '/my-listings'],
    'the posting form' => ['GET', '/my-listings/new'],
    'a submission' => ['POST', '/my-listings'],
]);

it("lists the signed-in poster's own listings, newest first, with their links", function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $other = posterNamed('bob@example.com', 'Bob Poster');
    $older = savedListing('Older lamp', posterIdOf($user), ['expiration_date' => '2026-08-01']);
    Carbon::setTestNow(Carbon::parse('2026-06-16 17:00:00', 'UTC'));
    $newer = savedListing('Newer chair', posterIdOf($user));
    savedListing("Someone else's desk", posterIdOf($other));
    savedListing('An imported rug', null);

    $response = $this->actingAs($user)->get('/my-listings')->assertOk();

    $response->assertSeeInOrder(['Newer chair', 'Older lamp'], false)
        ->assertDontSee("Someone else's desk")
        ->assertDontSee('An imported rug')
        ->assertSee('/my-listings/'.listingIdOf($newer).'/edit', false)
        ->assertSee('/my-listings/'.listingIdOf($older), false)
        ->assertSee('Expires 2026-08-01', false)
        ->assertSee('href="http://localhost/my-listings/new"', false);
});

it('tells a poster with no listings so, and shows the removal message once', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');

    $this->actingAs($user)->get('/my-listings')->assertOk()->assertSee('You have no listings on the board.');

    $this->actingAs($user)->withSession(['classifieds_status' => 'Removed "Old sofa".'])
        ->get('/my-listings')->assertOk()->assertSee('Removed &quot;Old sofa&quot;.', false);
});

it('keeps every poster page out of the static cache and the browser cache', function (string $suffix): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Cached lamp', posterIdOf($user));

    $response = $this->actingAs($user)
        ->get('/my-listings'.str_replace('{id}', listingIdOf($listing), $suffix))
        ->assertOk()
        ->assertHeader('X-Statamic-Uncacheable', 'true');

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $response->headers->get('Content-Type'))->toBe('text/html; charset=UTF-8');
})->with([
    'my listings' => [''],
    'the posting form' => ['/new'],
    'the edit form' => ['/{id}/edit'],
]);

it("fills the posting form with the poster's name and email", function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');

    $this->actingAs($user)->get('/my-listings/new')->assertOk()
        ->assertSee('Post a listing')
        ->assertSee('action="http://localhost/my-listings"', false)
        ->assertSee('value="Ada Poster"', false)
        ->assertSee('value="ada@example.com"', false)
        ->assertDontSee('name="_method"', false);
});

it('fills the posting form with an empty name for a poster who has none', function (): void {
    /** @var StatamicUser $user */
    $user = User::make();
    $user->email('nameless@example.com');
    $user->password('a-long-test-password');
    $user->save();

    $this->actingAs($user)->get('/my-listings/new')->assertOk()
        ->assertSee('id="classified-contact-name"', false)
        ->assertSee('name="contact_name" value=""', false)
        ->assertSee('value="nameless@example.com"', false);
});

it('posts a listing, bound to the poster, and sends them to it', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');

    $response = $this->actingAs($user)->post('/my-listings', listingSubmission());

    $listing = mustExist(listingTitled('Oak dresser'), 'the posted listing');

    $response->assertRedirect(mustBeString($listing->url(), 'the listing URL'));

    expect($listing->get('account'))->toBe(posterIdOf($user))
        ->and($listing->published())->toBeTrue()
        ->and($listing->get('price'))->toBe(120.0)
        ->and($listing->get('expiration_date'))->toBe('2026-09-13');
});

it('stores the images a poster uploads with a new listing', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');

    $this->actingAs($user)->post('/my-listings', listingSubmission(['images' => [
        UploadedFile::fake()->image('front.png'),
        UploadedFile::fake()->image('side.jpg'),
    ]]))->assertRedirect();

    $listing = mustExist(listingTitled('Oak dresser'), 'the posted listing');

    expect($listing->get('featured_image'))->toEndWith('.png')
        ->and($listing->get('gallery'))->toHaveCount(1)
        ->and(Storage::disk('images')->exists(mustBeString($listing->get('featured_image'), 'the featured image')))->toBeTrue();
});

it('sends a rejected submission back to the form with what was typed and what to fix', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');

    $response = $this->actingAs($user)->from('/my-listings/new')
        ->post('/my-listings', listingSubmission(['title' => '', 'description' => 'Kept <b>text</b>']));

    $response->assertRedirect('/my-listings/new')->assertSessionHasErrors('title');

    $this->actingAs($user)->withSession(['_old_input' => listingSubmission(['title' => '', 'description' => 'Kept <b>text</b>']), 'errors' => session('errors')])
        ->get('/my-listings/new')->assertOk()
        ->assertSee('Kept &lt;b&gt;text&lt;/b&gt;', false)
        ->assertSee('class="alert alert-danger"', false);

    expect(classifiedListings())->toBe([]);
});

it("shows a poster's own listing in the edit form, with the description as plain text", function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Edit me', posterIdOf($user), [
        'description' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Plain words']]]],
        'price' => 40,
        'contact_phone' => '501-555-0199',
        'location' => 'Conway',
    ]);

    $this->actingAs($user)->get('/my-listings/'.listingIdOf($listing).'/edit')->assertOk()
        ->assertSee('Edit listing')
        ->assertSee('action="http://localhost/my-listings/'.listingIdOf($listing).'"', false)
        ->assertSee('name="_method" value="PUT"', false)
        ->assertSee('value="Edit me"', false)
        ->assertSee('>Plain words</textarea>', false)
        ->assertSee('value="40"', false)
        ->assertSee('value="501-555-0199"', false)
        ->assertSee('value="Conway"', false);
});

it("refuses to show or change a listing that is not the poster's, and 404s one that is not a listing", function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $other = posterNamed('bob@example.com', 'Bob Poster');
    $theirs = savedListing('Bobs desk', posterIdOf($other));
    $imported = savedListing('Imported rug', null);

    foreach ([$theirs, $imported] as $listing) {
        $id = listingIdOf($listing);

        $this->actingAs($user)->get("/my-listings/{$id}/edit")->assertForbidden();
        $this->actingAs($user)->put("/my-listings/{$id}", listingSubmission())->assertForbidden();
        $this->actingAs($user)->delete("/my-listings/{$id}")->assertForbidden();
    }

    $this->actingAs($user)->get('/my-listings/no-such-listing/edit')->assertNotFound();

    expect(Entry::find(listingIdOf($theirs)))->not->toBeNull()
        ->and(Entry::find(listingIdOf($imported)))->not->toBeNull()
        ->and(mustBe(StatamicEntry::class, Entry::find(listingIdOf($theirs)), 'the listing')->get('title'))->toBe('Bobs desk');
});

it('404s an entry in another collection, whoever owns it', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    makeClassifiedsCollection('posts');

    /** @var StatamicEntry $post */
    $post = Entry::make();
    $post->collection('posts');
    $post->locale('inside_classifieds');
    $post->slug('a-post');
    $post->date(Carbon::now());
    $post->data(['title' => 'A post', 'account' => posterIdOf($user)]);
    $post->save();

    $this->actingAs($user)->get('/my-listings/'.listingIdOf($post).'/edit')->assertNotFound();
    $this->actingAs($user)->delete('/my-listings/'.listingIdOf($post))->assertNotFound();

    expect(Entry::find(listingIdOf($post)))->not->toBeNull();
});

it("saves a poster's edits to their own listing, keeping its owner and expiry", function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Before', posterIdOf($user));

    $this->actingAs($user)->put('/my-listings/'.listingIdOf($listing), listingSubmission(['title' => 'After', 'price' => '9']))
        ->assertRedirect(mustBeString($listing->url(), 'the listing URL'));

    $edited = mustBe(StatamicEntry::class, Entry::find(listingIdOf($listing)), 'the edited listing');

    expect($edited->get('title'))->toBe('After')
        ->and($edited->get('price'))->toBe(9.0)
        ->and($edited->get('account'))->toBe(posterIdOf($user))
        ->and($edited->get('expiration_date'))->toBe('2026-09-01');
});

it("removes a poster's own listing and says so on their list", function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Old sofa', posterIdOf($user));

    $this->actingAs($user)->delete('/my-listings/'.listingIdOf($listing))
        ->assertRedirect('/my-listings')
        ->assertSessionHas('classifieds_status', 'Removed "Old sofa".');

    expect(Entry::find(listingIdOf($listing)))->toBeNull();
});

it('names a removed listing generically when it has no title', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Untitled', posterIdOf($user), ['title' => null]);

    $this->actingAs($user)->delete('/my-listings/'.listingIdOf($listing))
        ->assertSessionHas('classifieds_status', 'Removed "the listing".');
});

it('limits how many listings an account posts per hour, separately from its edits', function (): void {
    config(['classifieds.throttle.posts_per_hour' => 2, 'classifieds.throttle.edits_per_hour' => 3]);
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Throttled chair', posterIdOf($user));
    $id = listingIdOf($listing);

    // Three edits use up the edit allowance and leave the posting allowance alone
    for ($i = 0; $i < 3; $i++) {
        $this->actingAs($user)->put("/my-listings/{$id}", listingSubmission(['title' => 'Throttled chair']))->assertRedirect();
    }

    $this->actingAs($user)->put("/my-listings/{$id}", listingSubmission(['title' => 'Throttled chair']))->assertTooManyRequests();

    $this->actingAs($user)->post('/my-listings', listingSubmission(['title' => 'First']))->assertRedirect();
    $this->actingAs($user)->post('/my-listings', listingSubmission(['title' => 'Second']))->assertRedirect();
    $this->actingAs($user)->post('/my-listings', listingSubmission(['title' => 'Third']))->assertTooManyRequests();

    expect(listingTitled('Third'))->toBeNull();
});

/**
 * The status an action aborts with when a poster cannot be resolved.
 *
 * @param  Closure(): mixed  $action  Calls a controller action directly, bypassing the route middleware.
 */
function abortStatusOf(Closure $action): ?int
{
    try {
        $action();
    } catch (HttpExceptionInterface $httpException) {
        return $httpException->getStatusCode();
    }

    return null;
}

/**
 * The data a template is rendered with, read as the view is composed.
 *
 * @param  string  $template  The view name.
 * @param  Closure(): mixed  $request  Makes the request that renders it.
 * @return array<array-key, mixed>
 */
function dataRenderedInto(string $template, Closure $request): array
{
    $captured = [];

    View::composer($template, function (ViewContract $view) use (&$captured): void {
        $captured = $view->getData();
    });

    $request();

    return $captured;
}

it('describes each listing row with its id, link, state and the links to edit and remove it', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Row lamp', posterIdOf($user), ['expiration_date' => '2026-08-01']);
    $id = listingIdOf($listing);

    $data = dataRenderedInto('classifieds/my_listings', fn () => $this->actingAs($user)->get('/my-listings')->assertOk());

    expect($data['listings'])->toBe([[
        'id' => $id,
        'title' => 'Row lamp',
        'url' => mustBeString($listing->url(), 'the listing URL'),
        'published' => true,
        'expiration_date' => '2026-08-01',
        'edit_url' => "http://localhost/my-listings/{$id}/edit",
        'delete_url' => "http://localhost/my-listings/{$id}",
    ]])
        ->and($data['create_url'])->toBe('http://localhost/my-listings/new')
        ->and($data['success'])->toBeNull();
});

it('links each listing row to its page, and its remove form to the listing', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Linked lamp', posterIdOf($user));
    $id = listingIdOf($listing);

    $this->actingAs($user)->get('/my-listings')->assertOk()
        ->assertSee('<a href="'.mustBeString($listing->url(), 'the listing URL').'">Linked lamp</a>', false)
        ->assertSee('action="http://localhost/my-listings/'.$id.'"', false);
});

it('lists only the classifieds collection, even for entries bound to the same account', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    savedListing('Genuine listing', posterIdOf($user));
    makeClassifiedsCollection('posts');

    /** @var StatamicEntry $post */
    $post = Entry::make();
    $post->collection('posts');
    $post->locale('inside_classifieds');
    $post->slug('a-post');
    $post->date(Carbon::now()->subDay());
    $post->data(['title' => 'Not a listing', 'account' => posterIdOf($user)]);
    $post->save();

    $this->actingAs($user)->get('/my-listings')->assertOk()
        ->assertSee('Genuine listing')
        ->assertDontSee('Not a listing');
});

it('renders every poster page in the site layout with its title', function (string $path, string $title): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Layout lamp', posterIdOf($user));

    $this->actingAs($user)->get(str_replace('{id}', listingIdOf($listing), $path))->assertOk()
        ->assertSee('<main class="stub-layout"><title>'.$title.'</title>', false)
        ->assertSee('<h1>'.$title.'</h1>', false);
})->with([
    'my listings' => ['/my-listings', 'My listings'],
    'the posting form' => ['/my-listings/new', 'Post a listing'],
    'the edit form' => ['/my-listings/{id}/edit', 'Edit listing'],
]);

/** Save a term in the categories taxonomy. */
function savedCategory(string $slug, string $title): void
{
    $term = mustBe(TaxonomyTerm::class, Term::make($slug), 'the term');
    $term->taxonomy('classified_categories');
    $term->set('title', $title);
    $term->save();
}

it("fills the edit form with the listing's categories, contact details and the way back", function (): void {
    foreach (['furniture' => 'Furniture', 'housing' => 'Housing'] as $slug => $title) {
        savedCategory($slug, $title);
    }

    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Edit categories', posterIdOf($user), [
        'classified_categories' => ['housing'],
        'contact_name' => 'Pat Contact',
        'contact_email' => 'pat@example.com',
    ]);

    $this->actingAs($user)->get('/my-listings/'.listingIdOf($listing).'/edit')->assertOk()
        ->assertSee('id="classified-category-furniture" type="checkbox" name="classified_categories[]" value="furniture">', false)
        ->assertSee('id="classified-category-housing" type="checkbox" name="classified_categories[]" value="housing" checked>', false)
        ->assertSee('for="classified-category-furniture">Furniture</label>', false)
        ->assertSee('value="Pat Contact"', false)
        ->assertSee('value="pat@example.com"', false)
        ->assertSee('Up to 12 images.', false)
        ->assertSee('<a href="http://localhost/my-listings">Back to my listings</a>', false);
});

it('lists the categories unchecked on the posting form', function (): void {
    savedCategory('furniture', 'Furniture');

    $this->actingAs(posterNamed('ada@example.com', 'Ada Poster'))->get('/my-listings/new')->assertOk()
        ->assertSee('value="furniture">', false)
        ->assertDontSee('checked', false);
});

it('refuses a request with no resolvable poster with a 403, whichever action asks', function (string $action): void {
    $controller = app(ClassifiedListingController::class);

    $status = abortStatusOf(fn () => match ($action) {
        'index' => $controller->index(),
        default => $controller->create(),
    });

    expect($status)->toBe(403);
})->with(['index', 'create']);

it('refuses a signed-in account whose id is empty or not a string with a 403', function (mixed $id): void {
    $user = mustBe(FileStatamicUser::class, User::make(), 'the account');
    $user->email('odd@example.com');
    $user->id($id);

    $this->actingAs($user);

    expect(abortStatusOf(fn () => app(ClassifiedListingController::class)->index()))->toBe(403);
})->with([
    'empty' => [''],
    'an integer' => [5],
]);
