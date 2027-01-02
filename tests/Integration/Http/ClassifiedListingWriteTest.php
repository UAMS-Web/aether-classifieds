<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Statamic\Entries\Collection as StatamicCollection;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;

covers(ClassifiedListingController::class);

/**
 * Posting, editing and removing a listing, and who may.
 *
 * The templates render inside the host's layout, so the tests supply stand-ins for the layout and the
 * partials the views call (`tests/Support/views`) and for the host's `civil_date` modifier. A listing is
 * saved to the test's own temporary content directory. The poster's pages are tested in four classes
 * (`ClassifiedListingIndexTest`, `ClassifiedListingPagesTest`, `ClassifiedListingFormTest`,
 * `ClassifiedListingWriteTest`) so a parallel
 * run spreads them over workers.
 *
 * @command  vendor/bin/pest tests/Integration/Http/ClassifiedListingWriteTest.php
 */
beforeEach(function (): void {
    bootPosterPages();
});

afterEach(function (): void {
    Carbon::setTestNow();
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

it('sends the poster to a page of the site the `classifieds.site` setting names, which loads', function (): void {
    $user = posterNamed('ada@example.com', 'Ada Poster');
    // Without multi-site, a collection keeps the default site only, and multi-site needs Pro
    config()->set('statamic.system.multisite', true);
    config()->set('statamic.editions.pro', true);
    Site::setSites([
        'inside_classifieds' => ['name' => 'Inside Classifieds', 'url' => '/', 'locale' => 'en_US'],
        'board' => ['name' => 'Board', 'url' => '/board/', 'locale' => 'en_US'],
    ]);
    config()->set('classifieds.site', 'board');
    $collection = mustBe(StatamicCollection::class, Collection::findByHandle('classifieds'), 'the collection');
    // The host names the listing page's template on its collection
    $collection->sites(['board']);
    $collection->routes('/{slug}');
    $collection->template('classifieds/show');
    $collection->save();

    $response = $this->actingAs($user)->post('/my-listings', listingSubmission());

    $listing = mustBe(StatamicEntry::class, listingTitled('Oak dresser'), 'the listing');
    $url = mustBeString($listing->url(), 'the listing URL');
    expect($listing->locale())->toBe('board')
        ->and($url)->toStartWith('/board/');
    $response->assertRedirect($url);
    $this->get($url)->assertOk()->assertSee('Oak dresser');
});
