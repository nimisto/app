# Development Guide

Rules for contributions are in [CONTRIBUTING.md](../../CONTRIBUTING.md). This document explains how the code is built.

## Layers

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/code-layers-dark.svg">
  <img src="../images/code-layers.svg" alt="A controller calls a service. The service calls repositories, which use MySQL, and PowerDnsClient, which uses the HTTP API of PowerDNS.">
</picture>

- A **controller** reads the request, asks a voter, calls a service and returns the response. It passes primitives; there are
  no input DTOs. It does not call a repository to change data.
- A **service** holds the rules: limits, validation across records, audit log, notifications, webhooks.
- A **repository** holds SQL for one table and returns associative arrays. The only entity is `User`, because Symfony Security
  needs an object.
- **`PowerDnsClient`** talks to one PowerDNS server.

Listeners in `src/EventSubscriber/` do what concerns every request: language, rate limits, account state, the second factor,
security headers and errors.

`src/Dev/` contains tools for development, such as seeding and smoke tests. It is not registered in production.

## Database

Doctrine DBAL without the ORM: the queries stay visible, and one of the two databases is read-only anyway.

- `default` is `nimisto_panel`; `powerdns` is read-only and used for statistics.
- Always bind values, never build SQL from input.
- Wrap changes that belong together in `$connection->transactional()`. A call to PowerDNS is not part of the transaction: decide
  what happens when only one of the two succeeds.
- Create a migration with `php bin/console doctrine:migrations:generate`, write the SQL in `up()`, and regenerate the
  [schema document](02-database-schema.md).

## Interface

Twig renders the pages, Alpine.js adds the interaction, Tailwind CSS the style.

- Pages extend `layouts/app.html.twig`, or `layouts/auth.html.twig` for login and similar pages. Shared parts are in
  `templates/components/`; look there before you write markup.
- Use the utility classes of Tailwind. The rare exception goes to `public/assets/css/custom.css`.
- Logic belongs in `public/assets/js/`, not in templates.
- Run `npm run build` after a change to a template, script or style: Tailwind only includes the classes it finds.
- Every visible text is a translation key, see the [translation guidelines](../guides/05-translation-guidelines.md).

### Asset URLs and caching

nginx serves static files for 30 days as `immutable`, so a browser never asks again. `App\Asset\FileVersionStrategy` therefore
appends a hash of the content to every `asset()` URL: `/assets/css/compiled.css?v=e58c3b2e`. A changed file gets a new URL by
itself.

Always use `asset()` and never append a version by hand. A few files are referenced without it: the font preload in the layout,
the favicons and the icons in `site.webmanifest`. Changing one of these needs a new file name.

## Time

The database and the code use UTC. Code that needs the current time takes `ClockInterface`, so tests can set it. Pages convert to
the time zone of the user with the `user_time` filter.

## Tests

| Suite | Contents | Needs |
|-------|----------|-------|
| `unit` (`tests/Unit/`) | Logic without kernel, database or network | PHP |
| `integration` (`tests/Functional/`) | Kernel, database, HTTP client | MySQL; PowerDNS for the group `powerdns`; internet for the group `network` |
| `tests/e2e/` | Playwright in a browser | A running installation for development |
| `tests/shell/` | `update.sh` and the helpers of the installer | Linux |

`composer test-layers` fails when a unit test starts the kernel or reaches the network. The integration suite uses a database of
its own, named after the one in `DATABASE_URL` with `_test` appended.

```bash
composer qa                 # layering guard, PHPStan, unit tests
composer test-integration   # creates and migrates the test database, then runs the suite
composer qa-full            # all of the above, documentation, typography, links
php bin/phpunit --testsuite integration --exclude-group network --exclude-group powerdns
```

## Diagrams

The diagrams of the documentation are described in `tools/diagrams/diagrams.mjs`: cards, areas and lines with their places
on a sheet as wide as the text. `npm run diagrams` draws them for light and dark backgrounds into `docs/images/`. It stops
at a slanted line, a line that ends in the air and a text too long for its card. Commit the description together with the
pictures, and never edit a picture by hand; `npm run diagrams -- --check` finds one that is out of date.
