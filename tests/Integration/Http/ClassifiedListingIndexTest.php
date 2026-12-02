<?php

declare(strict_types=1);

use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;

covers(ClassifiedListingController::class);

/**
 * The poster's index page and what every poster page shares: the login redirect, the cache headers,
 * the layout, and the refusal of a request with no resolvable poster.
 *
 * The templates render inside the host's layout, so the tests supply stand-ins for the layout and the
 * partials the views call (`tests/Support/views`) and for the host's `civil_date` modifier. A listing is
 * saved to the test's own temporary content directory. The poster's pages are tested in three classes
 * (`ClassifiedListingIndexTest`, `ClassifiedListingFormTest`, `ClassifiedListingWriteTest`) so a parallel
 * run spreads them over workers.
 *
 * @command  vendor/bin/pest tests/Integration/Http/ClassifiedListingIndexTest.php
 */
beforeEach(function (): void {
    bootPosterPages();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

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
