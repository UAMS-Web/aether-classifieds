<?php

declare(strict_types=1);

use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;

covers(ClassifiedListingController::class);

/**
 * The poster's index page: which listings it lists, and what each row shows.
 *
 * The templates render inside the host's layout, so the tests supply stand-ins for the layout and the
 * partials the views call (`tests/Support/views`) and for the host's `civil_date` modifier. A listing is
 * saved to the test's own temporary content directory. The poster's pages are tested in four classes
 * (`ClassifiedListingIndexTest`, `ClassifiedListingPagesTest`, `ClassifiedListingFormTest`,
 * `ClassifiedListingWriteTest`) so a parallel run spreads them over workers.
 *
 * @command  vendor/bin/pest tests/Integration/Http/ClassifiedListingIndexTest.php
 */
beforeEach(function (): void {
    bootPosterPages();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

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
        'remove_url' => "http://localhost/my-listings/{$id}/remove",
    ]])
        ->and($data['create_url'])->toBe('http://localhost/my-listings/new')
        ->and($data['success'])->toBeNull();
});

it('links each listing row to its page, and its "Remove" to the confirming page', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Linked lamp', posterIdOf($user));
    $id = listingIdOf($listing);

    $this->actingAs($user)->get('/my-listings')->assertOk()
        ->assertSee('<a href="'.mustBeString($listing->url(), 'the listing URL').'">Linked lamp</a>', false)
        ->assertSee('<a href="http://localhost/my-listings/'.$id.'/remove" aria-label="Remove: Linked lamp">Remove</a>', false)
        ->assertSee('<a href="http://localhost/my-listings/'.$id.'/edit" aria-label="Edit: Linked lamp">Edit</a>', false)
        ->assertDontSee('value="DELETE"', false);
});

it('asks before removing a listing, naming it, and removes nothing by asking', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $listing = savedListing('Oak desk', posterIdOf($user));
    $id = listingIdOf($listing);

    $this->actingAs($user)->get('/my-listings/'.$id.'/remove')->assertOk()
        ->assertSee('<h1>Remove this listing?</h1>', false)
        ->assertSee('<strong>Oak desk</strong>', false)
        ->assertSee('action="http://localhost/my-listings/'.$id.'"', false)
        ->assertSee('name="_method" value="DELETE"', false)
        ->assertSee('aria-label="Remove: Oak desk">Remove</button>', false)
        ->assertSee('href="http://localhost/my-listings">Keep it</a>', false)
        ->assertHeader('Cache-Control', 'no-store, private');

    expect(listingTitled('Oak desk'))->not->toBeNull();
});

it("refuses the confirming page for a listing that is not the poster's", function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    $other = posterNamed('bob@example.com', 'Bob Poster');
    $listing = savedListing('Their desk', posterIdOf($other));

    $this->actingAs($user)->get('/my-listings/'.listingIdOf($listing).'/remove')
        ->assertForbidden()
        ->assertDontSee('Their desk');
    $this->actingAs($user)->get('/my-listings/no-such-listing/remove')->assertNotFound();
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
