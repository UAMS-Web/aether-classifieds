# Classifieds for Statamic

A Statamic add-on that will hold classified listings: the classifieds content model and the Control Panel and front-end tooling around it. The code is being moved out of the UAMS site's host application (`UAMS-Web/uams-statamic#1606` and `UAMS-Web/uams-statamic#1608` record the decision), so this repository currently holds the add-on's skeleton and nothing else.

## Status

Not released. The package registers its service provider and has no features yet. Nothing here is installable from Packagist. The floors it will need are under [Requirements](#requirements).

## Requirements

- PHP 8.4 or later
- Statamic 6.35 or later (`statamic/cms`)

## Installation

Once the add-on is published, require it in the host application:

```sh
composer require uams-web/aether-classifieds
```

Statamic discovers the add-on from the package, and it appears under Addons in the Control Panel.

## License

MIT. See [`LICENSE`](LICENSE).

## Development

Developing against a host application is covered in [the development guide](docs/DEVELOPMENT.md), and the Packagist and Marketplace steps in [the submission checklist](docs/SUBMISSION.md). The decisions behind the add-on are in [`docs/DECISIONS.md`](docs/DECISIONS.md).
