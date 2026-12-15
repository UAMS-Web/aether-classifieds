<?php

declare(strict_types=1);

use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use UAMSWeb\Aether\Classifieds\Jobs\UnpublishExpiredClassifieds;

/**
 * The scheduled job that unpublishes expired classified listings (UAMS-Web/uams-statamic-archive#2520), run in the gate:
 * which listings it unpublishes, and how it is queued. The notices it sends are in `ExpiryNoticeTest`.
 *
 * Each test boots its own site, `classifieds` collection and temporary content directory
 * (`bootClassifiedsSite()`), so the job reads only the listings the test saved.
 *
 * @command  vendor/bin/pest tests/Integration/Jobs/UnpublishExpiredClassifiedsTest.php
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

// First in the file on purpose: `--mutate --bail` stops a child at its first failure, and
// the mutant this kills makes every test slower, so a later position let the Windows
// child exceed its timeout before reaching it, and the survivor read as a timeout (UAMS-Web/uams-statamic-archive#2550).
it('leaves an entry in another collection published, whatever its expiration date', function (): void {
    makeClassifiedsCollection('posts');

    // A post on the same site carrying an `expiration_date` the shared definition calls
    // expired. Only the job's `collection` filter keeps it out: without that filter the
    // job reads every published entry on the site and unpublishes this one too (UAMS-Web/uams-statamic-archive#2550).
    /** @var StatamicEntry $post */
    $post = Entry::make();
    $post->collection('posts');
    $post->locale(GATE_EXPIRY_SITE);
    $post->slug(GATE_EXPIRY_PREFIX.'post');
    $post->published(true);
    $post->date(Carbon::now()->subMonth());
    $post->data(['title' => 'Not a Listing', 'expiration_date' => '2026-06-14']);
    $post->saveQuietly();

    $expired = makeExpiryFixtureGate('expired', '2026-06-14');

    try {
        app()->call([new UnpublishExpiredClassifieds, 'handle']);

        /** @var StatamicEntry $reloadedPost */
        $reloadedPost = Entry::find($post->id());
        /** @var StatamicEntry $reloadedListing */
        $reloadedListing = Entry::find($expired->id());

        // The expired listing is the positive control: the job did run and unpublish.
        expect($reloadedListing->published())->toBeFalse()
            ->and($reloadedPost->published())->toBeTrue();
    } finally {
        $post->deleteQuietly();
    }
});

it('unpublishes a listing whose expiration date has passed, and leaves one expiring today published', function (): void {
    makeExpiryFixtureGate('expired', '2026-06-14');
    makeExpiryFixtureGate('today', '2026-06-15');
    makeExpiryFixtureGate('future', '2026-06-22');
    makeExpiryFixtureGate('undated', null);

    // The positive control: before the job runs, every fixture is published
    expect(publishedExpiryFixturesGate())->toHaveCount(4);

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    expect(publishedExpiryFixturesGate())->toBe([
        GATE_EXPIRY_PREFIX.'future',
        GATE_EXPIRY_PREFIX.'today',
        GATE_EXPIRY_PREFIX.'undated',
    ]);
});

it('agrees with the board index on which listings are still live', function (string $now): void {
    Carbon::setTestNow(Carbon::parse($now, 'UTC'));

    makeExpiryFixtureGate('long-past', '2026-05-01');
    makeExpiryFixtureGate('yesterday', '2026-06-14');
    makeExpiryFixtureGate('the-day', '2026-06-15');
    makeExpiryFixtureGate('tomorrow', '2026-06-16');
    makeExpiryFixtureGate('undated', null);

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    // The job and the board index read the same fixtures, and must keep the same set
    expect(publishedExpiryFixturesGate())->toBe(liveExpiryFixturesGate());
})->with([
    'noon in Little Rock' => ['2026-06-15 17:00:00'],
    'the evening of the 15th in Little Rock, already the 16th in UTC' => ['2026-06-16 02:00:00'],
    'the morning of the 16th in Little Rock' => ['2026-06-16 12:00:00'],
]);

it('keeps a listing published through the evening of its expiration date in Little Rock', function (): void {
    // 21:00 on the 15th in Little Rock is 02:00 on the 16th in UTC
    Carbon::setTestNow(Carbon::parse('2026-06-16 02:00:00', 'UTC'));

    makeExpiryFixtureGate('evening', '2026-06-15');

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    expect(publishedExpiryFixturesGate())->toBe([GATE_EXPIRY_PREFIX.'evening']);
});

it('leaves an already unpublished listing unpublished and unsaved', function (): void {
    $draft = makeExpiryFixtureGate('draft', '2026-06-14', published: false);
    $expired = makeExpiryFixtureGate('expired', '2026-06-14');

    // Count saves by entry id. A modification time would read the real file clock, so a
    // second save inside the same second would pass unnoticed.
    $saved = [];
    Event::listen(EntrySaved::class, function (EntrySaved $event) use (&$saved): void {
        $entry = $event->entry;

        if ($entry instanceof StatamicEntry) {
            $saved[] = $entry->id();
        }
    });

    app()->call([new UnpublishExpiredClassifieds, 'handle']);

    /** @var StatamicEntry $reloaded */
    $reloaded = Entry::find($draft->id());

    // The published expired listing is the positive control: the listener does see a save
    expect($saved)->toBe([$expired->id()])
        ->and($reloaded->published())->toBeFalse();
});

it('queues one run while another is pending, so two runs cannot both notify a listing', function (): void {
    // A faked queue never runs the job, so nothing releases the lock it takes. The test
    // cache is a file store and the lock lasts an hour, so it outlives this run.
    $lock = new UniqueLock(Cache::driver());
    $lock->release(new UnpublishExpiredClassifieds);

    Queue::fake();

    // The second dispatch finds the first run's unique lock still held, and is dropped
    UnpublishExpiredClassifieds::dispatch();
    UnpublishExpiredClassifieds::dispatch();

    Queue::assertPushed(UnpublishExpiredClassifieds::class, 1);

    $lock->release(new UnpublishExpiredClassifieds);
});

it('stays unique for an hour, so a run that never finished cannot block later dispatches for longer', function (): void {
    expect((new UnpublishExpiredClassifieds)->uniqueFor())->toBe(3600);
});
