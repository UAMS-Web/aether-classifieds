The defaults merge under the `classifieds` config key. Publish the file to change them: `php artisan vendor:publish --tag=aether-classifieds-config`. The keys below are the ones in `config/classifieds.php`.

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `listing_days` | integer | `90` (`CLASSIFIEDS_LISTING_DAYS`) | Days a listing posted from the front end stays on the board. |
| `throttle.posts_per_hour` | integer | `20` (`CLASSIFIEDS_POSTS_PER_HOUR`) | Listings one account may post per hour. A value that is not a whole number is read as 20. |
| `throttle.edits_per_hour` | integer | `60` (`CLASSIFIEDS_EDITS_PER_HOUR`) | Edits and removals one account may make per hour. Separate from the posting limit. A value that is not a whole number is read as 20. |
| `images.container` | asset container handle | `images` | Where a poster's uploaded images land. |
| `images.folder` | folder name | `classifieds` | The folder inside that container. |
| `images.max_files` | integer | `12` | Images one listing may carry. |
| `expiry.enabled` | boolean | `true` (`CLASSIFIEDS_EXPIRY_ENABLED`) | Whether the add-on schedules the expiry job. |
| `expiry.cron` | cron expression | `5 0 * * *` (`CLASSIFIEDS_EXPIRY_CRON`) | When the expiry job runs, read in Statamic's display timezone. |
| `site` | site handle | `inside_classifieds` | The site the poster's pages are served under. A handle no site carries leaves the routes unregistered. A new listing is always saved to `inside_classifieds`, whatever this names, so keep the default. |
| `middleware` | list | `statamic.web`, then a redirect of a visitor who is not signed in | What runs before the poster's pages, in order. |

## Image rules

The file types and the per-file size come from the `images` container's own validation rules. Each image must be a JPEG, PNG, GIF or WebP file. The container is required: where it cannot be found, the form still validates against a 10 MB limit, but a listing with images cannot be saved.

## Example

```php
// config/classifieds.php
return [
    'listing_days' => 60,
    'throttle' => [
        'posts_per_hour' => 10,
    ],
];
```

## Guides that use these keys

- [Change how long a listing stays up](Change-how-long-a-listing-stays-up.md)
