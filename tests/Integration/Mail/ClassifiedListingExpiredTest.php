<?php

declare(strict_types=1);

use UAMSWeb\Aether\Classifieds\Mail\ClassifiedListingExpired;

covers(ClassifiedListingExpired::class);

/**
 * The notice an account holder receives when a listing expires: its subject, its plain-text-only
 * body, and what the body leaves out.
 *
 * @command  vendor/bin/pest tests/Integration/Mail/ClassifiedListingExpiredTest.php
 */
it('carries the title it was given and a fixed subject', function (): void {
    $mail = new ClassifiedListingExpired('Oak dresser');

    expect($mail->listingTitle)->toBe('Oak dresser')
        ->and($mail->envelope()->subject)->toBe('Your classified listing has expired');
});

it('renders a plain-text body only, from the add-on view', function (): void {
    $content = new ClassifiedListingExpired('Oak dresser')->content();

    expect($content->text)->toBe('emails.classifieds.listing-expired')
        ->and($content->view)->toBeNull()
        ->and($content->html)->toBeNull()
        ->and($content->markdown)->toBeNull();
});

it('says the listing has expired and is no longer shown, with no link or renewal path', function (): void {
    $text = new ClassifiedListingExpired('Couch & Loveseat')->render();

    // The title is printed as written: a plain-text body has no use for HTML entities
    expect($text)->toContain('"Couch & Loveseat" has expired and is no longer shown on the site.')
        ->and($text)->not->toContain('&amp;')
        ->and($text)->not->toContain('http')
        ->and(strtolower($text))->not->toContain('renew');
});
