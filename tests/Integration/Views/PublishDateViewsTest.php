<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Statamic\Facades\Antlers;
use Statamic\Modifiers\Modifier;

/**
 * A listing's publish date is stored without a time, so the card and the listing's page print the
 * stored day, whatever the display time zone (UAMS-Web/aether-classifieds#149).
 *
 * @command  vendor/bin/pest tests/Integration/Views/PublishDateViewsTest.php
 */

/**
 * Stands in for the host's `civil_date` modifier: the day in the application's time zone, never
 * moved to the display time zone.
 */
class ListingCivilDate extends Modifier
{
    /** @var string */
    protected static $handle = 'civil_date';

    /** @param  array<int, mixed>  $params */
    public function index(mixed $value, array $params, mixed $context): mixed
    {
        $format = $params[0] ?? 'Y-m-d';

        return $value instanceof DateTimeInterface
            ? $value->format(is_string($format) ? $format : 'Y-m-d')
            : $value;
    }
}

/** Stands in for the host's `ap_style_date` modifier, for a date whose month AP style abbreviates. */
class ListingApStyleDate extends Modifier
{
    /** @var string */
    protected static $handle = 'ap_style_date';

    /** @param  array<int, mixed>  $params */
    public function index(mixed $value, array $params, mixed $context): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format('M. j, Y') : $value;
    }
}

beforeEach(function (): void {
    bootPosterPages();

    // The UAMS site localizes dates in modifiers, which is what moves midnight UTC to the day before
    config(['statamic.system.localize_dates_in_modifiers' => true]);

    ListingCivilDate::register();
    ListingApStyleDate::register();
});

/** Render a view of the board for a listing published on December 20, 2026. */
function renderDatedListing(string $view): string
{
    $template = (string) file_get_contents(dirname(__DIR__, 3).'/resources/views/classifieds/'.$view.'.antlers.html');

    return (string) preg_replace('/\s+/', ' ', (string) Antlers::parse($template, [
        'title' => 'Lamp',
        'url' => '/classifieds/lamp',
        'date' => Carbon::parse('2026-12-20', 'UTC'),
        'expiration_date' => '2027-03-20',
        'is_expired' => false,
    ], true));
}

it("prints the stored publish day on a listing's page, west of UTC", function (): void {
    expect(renderDatedListing('show'))
        ->toContain('<time datetime="2026-12-20">December 20, 2026</time>')
        ->toContain('<time datetime="2027-03-20">');
});

it("gives a card's publish date the same day in its text and its attribute", function (): void {
    expect(renderDatedListing('_card'))->toContain('<time datetime="2026-12-20">Dec. 20, 2026</time>');
});
