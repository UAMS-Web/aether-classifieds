One entry per symptom, as the reader meets it: the message or behavior, its cause, and the fix.

- [The poster's pages answer 404](#the-posters-pages-answer-404)
- [A visitor lands on the login page](#a-visitor-lands-on-the-login-page)
- [An upload or a title is rejected](#an-upload-or-a-title-is-rejected)
- [A route name is defined twice](#a-route-name-is-defined-twice)
- [A poster is told to wait before posting](#a-poster-is-told-to-wait-before-posting)
- [Undefined array key 0](#undefined-array-key-0)
- [Expired listings stay on the board](#expired-listings-stay-on-the-board)
- [Fixed](#fixed)

## The poster's pages answer 404

`/my-listings` answers 404 on the classifieds site.

**Cause:** the `site` config key names a handle that no site carries, so the add-on leaves the routes unregistered. A host that has not yet created the `inside_classifieds` site is the usual case.

**Fix:** set `site` to the handle of the site the pages belong to, or create the site, then clear the route cache.

## A visitor lands on the login page

Opening `/my-listings` shows the front-end login page instead of the listings.

**Cause:** the poster's pages need a signed-in account. By default the middleware sends a visitor who is not signed in to the login page and brings them back afterward.

**Fix:** sign in. To change what runs before the pages, set `middleware`.

## An upload or a title is rejected

The form comes back with one of these messages:

```text
Each image must be a JPEG, PNG, GIF or WebP image.
A listing can carry at most 12 images.
The title cannot contain the characters < or >.
```

**Cause:** the image is another file type, the form carries more than `images.max_files` images, or the title holds `<` or `>`. An image over the `images` container's size limit is rejected the same way.

**Fix:** upload a supported file, remove images until the count fits, or reword the title.

## A route name is defined twice

`php artisan route:cache` fails because two routes share a name.

**Cause:** the host still registers its own `my-listings` route group, and the add-on registers the same names.

**Fix:** remove the host's copy of what the add-on now registers. The README lists them under *What the host keeps*.

## A poster is told to wait before posting

A poster who posts or saves listings in quick succession is refused with a too-many-requests response.

**Cause:** the `classifieds-post` and `classifieds-edit` limiters allow 20 new listings and 60 saved edits per hour by default, per account and then per address. A removal counts against the edit limit, not the posting limit. A limit that is not a whole number is read as 20.

**Fix:** wait for the hour to pass, or raise `throttle.posts_per_hour` or `throttle.edits_per_hour` to a whole number.

## Undefined array key 0

Loading the `classified` blueprint fails with `Undefined array key 0`.

**Cause:** the host runs `statamic/cms` before 6.45.0 without the `statamic-blueprint-namespace-slash.patch` patch. Serving a collection's blueprint from an add-on needs that patch until Statamic ships the fix (`statamic/cms#15881`).

**Fix:** require `uams-web/patches-statamic-cms` in the host application, which applies the patch, or move to `statamic/cms` 6.45.0 or later. Only a root package's patches apply, so the require belongs in the host's `composer.json`.

## Expired listings stay on the board

A listing whose expiration date has passed is hidden from the board's index but stays published.

**Cause:** the expiry job is a scheduled, queued job. It runs only where the Laravel scheduler (`php artisan schedule:run` every minute) and a queue worker are both running, and not where `expiry.enabled` is `false`.

**Fix:** start the scheduler and a queue worker on the host, and check that `expiry.enabled` (`CLASSIFIEDS_EXPIRY_ENABLED`) is not `false`. The job runs at `expiry.cron`, by default just after local midnight.

## Fixed

Problems fixed in a release stay here, with the release that fixed them, instead of being deleted. None yet.
