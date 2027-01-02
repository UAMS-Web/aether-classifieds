<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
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

it('describes the price and images fields by their help texts and says what the contact fields are for', function (): void {
    $this->actingAs(posterNamed('ada@example.com', 'Ada Poster'))->get('/my-listings/new')->assertOk()
        ->assertSee('aria-describedby="classified-price-help"', false)
        ->assertSee('<div class="form-text" id="classified-price-help">Leave blank', false)
        ->assertSee('aria-describedby="classified-images-help"', false)
        ->assertSee('<div class="form-text" id="classified-images-help">Up to 12 images.', false)
        ->assertSee('autocomplete="name"', false)
        ->assertSee('autocomplete="email"', false)
        ->assertSee('autocomplete="tel"', false)
        ->assertDontSee('aria-invalid', false)
        ->assertDontSee('invalid-feedback', false);
});

it('marks each wrong field after a failed save and ties it to its own message', function (): void {
    savedCategory('furniture', 'Furniture');
    $long = str_repeat('x', 10001);

    $response = $this->actingAs(posterNamed('ada@example.com', 'Ada Poster'))
        ->from('/my-listings/new')
        ->followingRedirects()
        ->post('/my-listings', [
            'title' => '<b>',
            'description' => $long,
            'price' => '-1',
            'classified_categories' => ['no-such-category'],
            'contact_name' => '',
            'contact_email' => 'nobody',
            'contact_phone' => str_repeat('5', 51),
            'location' => str_repeat('x', 201),
            'images' => [UploadedFile::fake()->create('notes.txt', 1), UploadedFile::fake()->create('more.txt', 1)],
        ])
        ->assertOk()
        ->assertSee('<div class="alert alert-danger" role="alert">', false)
        ->assertSee('<li>The title cannot contain the characters &lt; or &gt;.</li>', false)
        ->assertSee('aria-describedby="classified-price-help classified-price-error"', false)
        ->assertSee('aria-describedby="classified-images-help classified-images-error"', false)
        ->assertSee('id="classified-title-error">The title cannot contain the characters &lt; or &gt;.</div>', false)
        ->assertSee('id="classified-categories-error">Choose categories from the list.</div>', false);

    $html = (string) $response->getContent();

    foreach (['title', 'description', 'price', 'categories', 'images', 'contact-name', 'contact-email', 'contact-phone', 'location'] as $field) {
        expect($html)->toContain('id="classified-'.$field.'-error">');
    }

    // Nine controls and one category checkbox
    expect(substr_count($html, 'aria-invalid="true"'))->toBe(9);
});

it('leaves the fields of a failed save that were right unmarked', function (): void {
    $response = $this->actingAs(posterNamed('ada@example.com', 'Ada Poster'))
        ->from('/my-listings/new')
        ->followingRedirects()
        ->post('/my-listings', listingSubmission(['title' => '']))
        ->assertOk();

    $html = (string) $response->getContent();

    expect(substr_count($html, 'aria-invalid="true"'))->toBe(1)
        ->and($html)->toContain('id="classified-title-error"');
});
