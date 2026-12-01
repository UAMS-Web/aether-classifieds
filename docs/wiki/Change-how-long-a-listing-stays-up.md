Written against the unreleased add-on.

A listing stays on the board for a fixed number of days after it is posted, and a scheduled job then unpublishes it. This guide changes the number of days and the time the job runs.

## Steps

1. Publish the config file to the host application: `php artisan vendor:publish --tag=aether-classifieds-config`.
2. Set `listing_days` in `config/classifieds.php`, or set `CLASSIFIEDS_LISTING_DAYS` in the environment. The default is 90. It applies to listings posted from then on; a listing already saved keeps its expiration date.
3. To move the time the job runs, set `expiry.cron` or `CLASSIFIEDS_EXPIRY_CRON`. The expression is read in Statamic's display timezone, and the default, `5 0 * * *`, runs just after local midnight, when the board starts hiding the day's expired listings.
4. To keep the code without the schedule in one environment, set `CLASSIFIEDS_EXPIRY_ENABLED=false`.

A listing expires at the start of the calendar day after its expiration date, in the display timezone. A listing with no usable expiration date counts as live.

## Reference

- [Configuration](Configuration.md): `listing_days` and `expiry`.
