By the end of this page a signed-in poster will have posted a listing, seen it on the board, edited it and removed it.

It assumes the add-on is installed (see [Installation (README)](https://github.com/UAMS-Web/aether-classifieds#installation)) in a host application that carries what the board reads from it: the `classifieds` collection, the `classified_categories` taxonomy, the `images` asset container, and a front-end login page. The README lists them under *What the host keeps*.

## 1. Open the poster's pages

Sign in on the front end, then visit `/my-listings` on the classifieds site (`inside_classifieds` unless `site` is changed). The page lists the account's own listings, newest first, each with its edit and remove links, and a link to post a new one. A visitor who is not signed in is sent to the front-end login page and brought back afterward.

## 2. Post a listing

Choose the link to post a listing. The form opens with the account's name and email filled into the contact fields. A listing needs a title (up to 200 characters, without `<` or `>`) and a contact name and email. A description, a price, categories, a phone number, a location and up to 12 images are optional.

Submit the form. The poster is sent to the new listing. Its expiration date is the listing period from today, 90 days by default.

**Note:** the first image becomes the featured image and the rest the gallery, in upload order. The file types and the size limit are the `images` container's own rules, so an upload here is held to what a Control Panel upload is.

## 3. Find it on the board

The board's index, `classifieds/index`, shows live listings: a listing whose expiration date has not passed. Open the board and the new listing appears as a card.

## 4. Edit a listing

From `/my-listings`, choose the listing's edit link. The form opens with the saved values. Change a field and submit; the poster is sent back to the listing. Only the account that posted a listing can open its edit page.

## 5. Remove a listing

From `/my-listings`, choose the listing's remove link. A page names the listing and asks "Remove this listing?". Choose "Remove" and the listing and its images are deleted, and `/my-listings` confirms it by title; choose "Keep it" to go back with the listing unchanged.

## Go further

- [Change how long a listing stays up](Change-how-long-a-listing-stays-up.md): the listing period and the expiry schedule.
- [Configuration](Configuration.md): the posting limits, the image settings and the poster's pages.
- [Troubleshooting](Troubleshooting.md): a form that rejects an upload, or a page that answers 404.
