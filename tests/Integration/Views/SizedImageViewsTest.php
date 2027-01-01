<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Tags\Tags;

/**
 * The listing card, the featured image and the gallery print each image resized to the width the page
 * shows it at (UAMS-Web/aether-classifieds#154), and an SVG or a GIF as it is stored.
 *
 * @command  vendor/bin/pest tests/Integration/Views/SizedImageViewsTest.php
 */

/**
 * Stands in for the `glide` tag: prints the asset id and the requested width, so a test reads the size.
 */
class ListingImageGlide extends Tags
{
    /**
     * The handle templates use.
     *
     * @var list<string>|string
     */
    protected static $handle = 'glide';

    /**
     * The resized address.
     */
    public function index(): string
    {
        $source = $this->params->get('src');
        $width = $this->params->get('w');

        return '/img/'.(is_scalar($source) ? $source : '').'/w'.(is_scalar($width) ? $width : '');
    }
}

beforeEach(function (): void {
    bootPosterPages();

    // Make `glide` print the width it is asked for
    ListingImageGlide::register();
});

/**
 * A stored image as a template sees it inside an asset loop.
 *
 * @return array<string, string>
 */
function listingImage(string $id, string $extension = 'jpg'): array
{
    return ['id' => $id, 'url' => '/assets/'.$id.'.'.$extension, 'extension' => $extension, 'alt' => 'A lamp'];
}

/**
 * Render one of the add-on's templates with the listing's data, collapsing whitespace so a test reads the tag.
 *
 * @param  array<string, mixed>  $data  The listing's fields.
 */
function renderListingView(string $view, array $data): string
{
    $template = (string) file_get_contents(dirname(__DIR__, 3).'/resources/views/classifieds/'.$view.'.antlers.html');

    return (string) preg_replace('/\s+/', ' ', (string) Antlers::parse($template, ['title' => 'Lamp', 'url' => '/classifieds/lamp'] + $data, true));
}

it('prints the listing card image at two widths, with the width it is shown at', function (): void {
    $html = renderListingView('_card', ['featured_image' => [listingImage('classifieds/lamp.jpg')]]);

    expect($html)->toContain('src="/img/classifieds/lamp.jpg/w455"')
        ->toContain('srcset="/img/classifieds/lamp.jpg/w455 455w, /img/classifieds/lamp.jpg/w910 910w"')
        ->toContain('sizes="(min-width: 456px) 455px, 100vw"')
        ->toContain('alt="A lamp"')->toContain('loading="lazy"')
        ->not->toContain('/assets/classifieds/lamp.jpg');
});

it('prints the featured image and each gallery image in widths up to the content column', function (): void {
    $html = renderListingView('show', [
        'featured_image' => [listingImage('classifieds/front.jpg')],
        'gallery' => [listingImage('classifieds/one.jpg'), listingImage('classifieds/two.png', 'png')],
    ]);

    expect($html)->toContain('src="/img/classifieds/front.jpg/w480" srcset="/img/classifieds/front.jpg/w480 480w, /img/classifieds/front.jpg/w768 768w, /img/classifieds/front.jpg/w1110 1110w, /img/classifieds/front.jpg/w1600 1600w" sizes="(min-width: 1200px) 1110px, 100vw" alt="A lamp">')
        ->toContain('src="/img/classifieds/one.jpg/w480"')->toContain('/img/classifieds/two.png/w1600 1600w')
        ->not->toContain('/assets/')
        ->and(substr_count($html, 'loading="lazy"'))->toBe(2)
        ->and(substr_count($html, 'srcset='))->toBe(3);
});

it('prints an SVG or a GIF as stored, in the card, the featured image and the gallery', function (string $extension): void {
    $image = listingImage('classifieds/art.'.$extension, $extension);

    $card = renderListingView('_card', ['featured_image' => [$image]]);
    $show = renderListingView('show', ['featured_image' => [$image], 'gallery' => [$image]]);

    expect($card)->toContain('src="/assets/classifieds/art.'.$extension.'.'.$extension.'"')->not->toContain('srcset')
        ->and($show)->toContain('src="/assets/classifieds/art.'.$extension.'.'.$extension.'"')->not->toContain('srcset')->not->toContain('/img/');
})->with(['svg', 'gif', 'SVG', 'GIF']);

it('prints the stored address when an image has no id', function (): void {
    $html = renderListingView('_card', ['featured_image' => [['url' => '/assets/lamp.jpg', 'extension' => 'jpg', 'alt' => 'A lamp']]]);

    expect($html)->toContain('src="/assets/lamp.jpg"')->not->toContain('srcset');
});
