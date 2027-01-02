<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Facades\User;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;

covers(ClassifiedListingController::class);

/**
 * What every poster page shares: the login redirect, the cache headers, the layout, and the refusal
 * of a request with no resolvable poster.
 *
 * The templates render inside the host's layout, so the tests supply stand-ins for the layout and the
 * partials the views call (`tests/Support/views`) and for the host's `civil_date` modifier. A listing is
 * saved to the test's own temporary content directory. The poster's pages are tested in four classes
 * (`ClassifiedListingIndexTest`, `ClassifiedListingPagesTest`, `ClassifiedListingFormTest`,
 * `ClassifiedListingWriteTest`) so a parallel run spreads them over workers.
 *
 * @command  vendor/bin/pest tests/Integration/Http/ClassifiedListingPagesTest.php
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
    'the confirming page' => ['/my-listings/{id}/remove', 'Remove this listing?'],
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
