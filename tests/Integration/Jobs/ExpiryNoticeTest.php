<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use UAMSWeb\Aether\Classifieds\Jobs\UnpublishExpiredClassifieds;
use UAMSWeb\Aether\Classifieds\Mail\ClassifiedListingExpired;

/**
 * The expiry notices the scheduled job sends, and what it logs about them, run in the gate.
 *
 * Kept apart from `UnpublishExpiredClassifiedsTest` so a parallel run spreads the two over
 * workers. Each test boots its own site, `classifieds` collection and temporary content
 * directory (`bootClassifiedsSite()`), so the job reads only the listings the test saved.
 *
 * @command  vendor/bin/pest tests/Integration/Jobs/ExpiryNoticeTest.php
 */
beforeEach(function (): void {
    // Noon in Little Rock, and the same calendar day in UTC.
    Carbon::setTestNow(Carbon::parse('2026-06-15 17:00:00', 'UTC'));

    bootClassifiedsSite();
    config(['statamic.system.display_timezone' => 'America/Chicago']);

    Site::setCurrent(GATE_EXPIRY_SITE);
    tearDownExpiryFixturesGate();
    tearDownExpiryAccountGate();
});

afterEach(function (): void {
    tearDownExpiryFixturesGate();
    tearDownExpiryAccountGate();
    Carbon::setTestNow();
});

it("tells an expired listing's account holder once, at the account's address", function (): void {
    Mail::fake();

    $account = makeExpiryAccountGate();
    $expired = makeExpiryFixtureGate('owned', '2026-06-14', account: $account);

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    // One notice, to the account's address and not to the free-text contact_email
    Mail::assertSent(ClassifiedListingExpired::class, 1);
    Mail::assertSent(
        ClassifiedListingExpired::class,
        fn (ClassifiedListingExpired $mail): bool => $mail->hasTo(GATE_EXPIRY_ACCOUNT_EMAIL)
            && ! $mail->hasTo('sulu@example.com')
            && $mail->listingTitle === 'Listing owned',
    );

    /** @var StatamicEntry $reloaded */
    $reloaded = Entry::find($expired->id());

    expect($reloaded->published())->toBeFalse()
        ->and($reloaded->get(UnpublishExpiredClassifieds::NOTICE_MARKER))->toBe('2026-06-14');
});

it('sends nothing for an expired listing with no account, as for every imported one', function (): void {
    Mail::fake();

    $expired = makeExpiryFixtureGate('unowned', '2026-06-14');

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    /** @var StatamicEntry $reloaded */
    $reloaded = Entry::find($expired->id());

    // The unpublish is the positive control: the job did reach this listing
    expect($reloaded->published())->toBeFalse()
        ->and($reloaded->get(UnpublishExpiredClassifieds::NOTICE_MARKER))->toBeNull();
    Mail::assertNothingSent();
});

it('sends no notice before a listing expires', function (): void {
    Mail::fake();

    $account = makeExpiryAccountGate();
    makeExpiryFixtureGate('due-today', '2026-06-15', account: $account);
    makeExpiryFixtureGate('due-later', '2026-06-22', account: $account);

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    Mail::assertNothingSent();
});

it('does not notify a listing twice for the same expiration date, and does for a new one', function (): void {
    Mail::fake();

    $account = makeExpiryAccountGate();
    $listing = makeExpiryFixtureGate('republished', '2026-06-14', account: $account);

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    // Republished with the same expiration date: the next run unpublishes it again
    /** @var StatamicEntry $reloaded */
    $reloaded = Entry::find($listing->id());
    $reloaded->published(true);
    $reloaded->save();

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    /** @var StatamicEntry $again */
    $again = Entry::find($listing->id());

    expect($again->published())->toBeFalse();
    Mail::assertSent(ClassifiedListingExpired::class, 1);

    // Republished with a later date that has also passed: that is a new expiry
    $again->set('expiration_date', '2026-06-15');
    $again->published(true);
    $again->save();
    Carbon::setTestNow(Carbon::parse('2026-06-16 17:00:00', 'UTC'));

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    Mail::assertSent(ClassifiedListingExpired::class, 2);
});

it('reads an account stored as a one-item list, as the users fieldtype can save it', function (): void {
    Mail::fake();

    $account = makeExpiryAccountGate();
    $listing = makeExpiryFixtureGate('listed-account', '2026-06-14');
    $listing->set('account', [$account]);
    $listing->save();

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    Mail::assertSent(ClassifiedListingExpired::class, fn (ClassifiedListingExpired $mail): bool => $mail->hasTo(GATE_EXPIRY_ACCOUNT_EMAIL));
});

it("sends nothing, and does not fail, when the listing's account no longer exists", function (): void {
    Mail::fake();

    $expired = makeExpiryFixtureGate('deleted-account', '2026-06-14', account: (string) Str::uuid());

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    /** @var StatamicEntry $reloaded */
    $reloaded = Entry::find($expired->id());

    expect($reloaded->published())->toBeFalse();
    Mail::assertNothingSent();
});

it('names a listing with no title as empty rather than inventing one', function (): void {
    Mail::fake();

    $account = makeExpiryAccountGate();
    $listing = makeExpiryFixtureGate('untitled', '2026-06-14', account: $account);
    $listing->remove('title');
    $listing->save();

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    Mail::assertSent(ClassifiedListingExpired::class, fn (ClassifiedListingExpired $mail): bool => $mail->listingTitle === '');
});

it('logs how many listings it unpublished and how many it notified', function (): void {
    Mail::fake();

    $account = makeExpiryAccountGate();
    makeExpiryFixtureGate('logged-owned', '2026-06-14', account: $account);
    makeExpiryFixtureGate('logged-unowned', '2026-06-14');
    makeExpiryFixtureGate('logged-live', '2026-06-22', account: $account);

    /** @var list<array{message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    $summaries = collect($logged)->where('message', 'Unpublished expired classified listings.');
    $summary = $summaries->first();

    // The collection may hold other expired listings, so this file's own two are a floor
    expect($summaries)->toHaveCount(1)
        ->and($summary['context'] ?? null)->toMatchArray(['notified' => 1, 'today' => '2026-06-15'])
        ->and(data_get($summary, 'context.unpublished'))->toBeGreaterThanOrEqual(2)
        ->and(data_get($summary, 'context.checked'))->toBeGreaterThanOrEqual(3);
});

it('logs a failed send, keeps the listing marked, and carries on with the next listing', function (): void {
    Mail::shouldReceive('to')->twice()->andThrow(new TransportException('mail server unavailable'));

    $account = makeExpiryAccountGate();
    $first = makeExpiryFixtureGate('failed-first', '2026-06-14', account: $account);
    $second = makeExpiryFixtureGate('failed-second', '2026-06-14', account: $account);

    /** @var list<array{message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    foreach ([$first, $second] as $listing) {
        /** @var StatamicEntry $reloaded */
        $reloaded = Entry::find($listing->id());

        expect($reloaded->published())->toBeFalse()
            ->and($reloaded->get(UnpublishExpiredClassifieds::NOTICE_MARKER))->toBe('2026-06-14');
    }

    // One error per listing, so the first failure did not stop the second attempt
    $errors = collect($logged)->where('message', 'Could not send a classified listing expiry notice.')->pluck('context');

    expect($errors->pluck('listing')->sort()->values()->all())->toBe(collect([$first->id(), $second->id()])->sort()->values()->all())
        ->and($errors->pluck('error')->unique()->all())->toBe(['mail server unavailable'])
        ->and(data_get(collect($logged)->firstWhere('message', 'Unpublished expired classified listings.'), 'context.notified'))->toBe(0);
});

it('logs a malformed account address and still notifies the next listing', function (): void {
    // The array transport builds every message, so Symfony checks each address as a real
    // send would; Mail::fake() never builds one, and could not see this failure
    Config::set('mail.default', 'array');

    $malformed = makeExpiryFixtureGate('malformed-address', '2026-06-14', account: makeExpiryAccountGate(GATE_EXPIRY_MALFORMED_EMAIL));
    makeExpiryFixtureGate('good-address', '2026-06-14', account: makeExpiryAccountGate());

    /** @var list<array{message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    $transport = app('mailer')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);

    /** @var ArrayTransport $transport */
    $recipients = [];

    foreach ($transport->messages() as $message) {
        if ($message instanceof SentMessage) {
            foreach ($message->getEnvelope()->getRecipients() as $address) {
                $recipients[] = $address->getAddress();
            }
        }
    }

    expect($recipients)->toBe([GATE_EXPIRY_ACCOUNT_EMAIL])
        ->and(data_get(collect($logged)->firstWhere('message', 'Could not send a classified listing expiry notice.'), 'context.listing'))->toBe($malformed->id())
        ->and(data_get(collect($logged)->firstWhere('message', 'Unpublished expired classified listings.'), 'context.notified'))->toBe(1);
});
