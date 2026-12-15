<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Statamic\Auth\File\User as FileStatamicUser;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\Classifieds\Scopes\LiveClassifieds;

/**
 * The fixtures the expiry job's test files share (`UnpublishExpiredClassifiedsTest` and
 * `ExpiryNoticeTest`), loaded from `tests/Pest.php` so a parallel worker running either has them.
 */
const GATE_EXPIRY_PREFIX = 'zz-classifieds-expiry-test-';

const GATE_EXPIRY_SITE = 'inside_classifieds';

/** The address of the account a notified fixture listing belongs to. */
const GATE_EXPIRY_ACCOUNT_EMAIL = 'zz-classifieds-expiry-test@example.com';

/** An account address the users repository stores but Symfony refuses to send to. */
const GATE_EXPIRY_MALFORMED_EMAIL = 'zz-classifieds-expiry-test malformed';

/** Remove every fixture listing this file saved. */
function tearDownExpiryFixturesGate(): void
{
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'classifieds');

    /** @var Collection<int, StatamicEntry> $entries */
    $entries = $query->get();

    $entries
        ->filter(fn (StatamicEntry $entry): bool => str_starts_with(expiryFixtureSlugGate($entry), GATE_EXPIRY_PREFIX))
        ->each(fn (StatamicEntry $entry) => $entry->delete());
}

/**
 * An entry's slug as a string, empty when it has none.
 *
 * @param  StatamicEntry  $entry  The listing.
 */
function expiryFixtureSlugGate(StatamicEntry $entry): string
{
    $slug = $entry->slug();

    return is_string($slug) ? $slug : '';
}

/** Remove the fixture accounts, found by their addresses. */
function tearDownExpiryAccountGate(): void
{
    foreach ([GATE_EXPIRY_ACCOUNT_EMAIL, GATE_EXPIRY_MALFORMED_EMAIL] as $email) {
        $user = User::findByEmail($email);

        if ($user instanceof FileStatamicUser) {
            $user->delete();
        }
    }
}

/**
 * Save a fixture account and return its id.
 *
 * @param  string  $email  The account's address.
 */
function makeExpiryAccountGate(string $email = GATE_EXPIRY_ACCOUNT_EMAIL): string
{
    $id = (string) Str::uuid();

    $user = User::make();

    // Narrow the repository user to the file-backed implementation
    expect($user)->toBeInstanceOf(FileStatamicUser::class);

    /** @var FileStatamicUser $user */
    $user->id($id);
    $user->email($email);
    $user->save();

    return $id;
}

/**
 * Save a fixture listing on the classifieds site.
 *
 * @param  string  $slugSuffix  Appended to the file's slug prefix.
 * @param  string|null  $expirationDate  The stored `expiration_date`, as `Y-m-d`.
 * @param  bool  $published  Whether the listing is published.
 * @param  string|null  $account  The id of the account that owns the listing, if any.
 */
function makeExpiryFixtureGate(
    string $slugSuffix,
    ?string $expirationDate,
    bool $published = true,
    ?string $account = null,
): StatamicEntry {
    /** @var StatamicEntry $entry */
    $entry = Entry::make();
    $entry->collection('classifieds');
    $entry->locale(GATE_EXPIRY_SITE);
    $entry->slug(GATE_EXPIRY_PREFIX.$slugSuffix);
    $entry->published($published);
    $entry->date(Carbon::now()->subMonth());
    $entry->data([
        'title' => 'Listing '.$slugSuffix,
        'price' => 25,
        'contact_name' => 'Hikaru Sulu',
        'contact_email' => 'sulu@example.com',
        'contact_phone' => '501-555-0100',
        'expiration_date' => $expirationDate,
    ]);

    if ($account !== null) {
        $entry->set('account', $account);
    }

    $entry->save();

    return $entry;
}

/**
 * This file's fixture slugs, filtered by a predicate and sorted.
 *
 * @param  callable(StatamicEntry): bool  $keep  Which fixtures to return.
 * @return list<string>
 */
function expiryFixtureSlugsGate(callable $keep): array
{
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'classifieds');

    /** @var Collection<int, StatamicEntry> $entries */
    $entries = $query->get();

    /** @var list<string> $slugs */
    $slugs = $entries
        ->filter(fn (StatamicEntry $entry): bool => str_starts_with(expiryFixtureSlugGate($entry), GATE_EXPIRY_PREFIX))
        ->filter($keep)
        ->map(fn (StatamicEntry $entry): string => expiryFixtureSlugGate($entry))
        ->sort()
        ->values()
        ->all();

    return $slugs;
}

/**
 * This file's fixtures that are still published, read back from the Stache.
 *
 * @return list<string>
 */
function publishedExpiryFixturesGate(): array
{
    return expiryFixtureSlugsGate(fn (StatamicEntry $entry): bool => $entry->published() === true);
}

/**
 * This file's fixtures that the board index keeps, through the real live scope.
 *
 * @return list<string>
 */
function liveExpiryFixturesGate(): array
{
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('collection', 'classifieds');

    app(LiveClassifieds::class)->apply($query, []);

    /** @var Collection<int, StatamicEntry> $entries */
    $entries = $query->get();

    /** @var list<string> $slugs */
    $slugs = $entries
        ->map(fn (StatamicEntry $entry): string => expiryFixtureSlugGate($entry))
        ->filter(fn (string $slug): bool => str_starts_with($slug, GATE_EXPIRY_PREFIX))
        ->sort()
        ->values()
        ->all();

    return $slugs;
}
