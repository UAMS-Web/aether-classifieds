<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Statamic\Auth\User as StatamicUser;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Taxonomies\Term as TaxonomyTerm;
use UAMSWeb\Aether\Classifieds\Http\Controllers\ClassifiedListingController;

covers(ClassifiedListingController::class);

/**
 * The posting form and the edit form, as the poster sees them.
 *
 * The templates render inside the host's layout, so the tests supply stand-ins for the layout and the
 * partials the views call (`tests/Support/views`) and for the host's `civil_date` modifier. A listing is
 * saved to the test's own temporary content directory. The poster's pages are tested in four classes
 * (`ClassifiedListingIndexTest`, `ClassifiedListingPagesTest`, `ClassifiedListingFormTest`,
 * `ClassifiedListingWriteTest`) so a parallel
 * run spreads them over workers.
 *
 * @command  vendor/bin/pest tests/Integration/Http/ClassifiedListingFormTest.php
 */
beforeEach(function (): void {
    bootPosterPages();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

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
