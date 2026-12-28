# Contributing

Bug reports, corrections, translations and code are welcome. Nimisto is maintained in spare time, so an answer can take a while. It
is free and stays free: there is no paid edition and no paid support.

Report vulnerabilities as described in [SECURITY.md](SECURITY.md), not in an issue.

Contributions are accepted under the [Apache License 2.0](LICENSE).

## Before you start

- **A bug:** say what you did, what happened and what you expected, with the version and the relevant lines of the log. Remove
  secrets and domains you do not want to publish.
- **A feature:** open an issue first. A small panel stays maintainable by saying no to some things.
- **A question about running it:** see [INSTALL.md](INSTALL.md) and the [documentation](docs/README.md).

## Setting up

You need PHP 8.4 with the extensions the [Dockerfile](docker/Dockerfile) installs, Composer, Node.js, MySQL 8.4, and for work on
zones PowerDNS 4.9 with its HTTP API. The target `base` of the Dockerfile is the PHP of production without the application.

```bash
composer install
npm ci && npm run build
# put APP_URL, DATABASE_URL, REDIS_URL, PDNS_API_URL and PDNS_API_KEY into .env.local
php bin/console doctrine:migrations:migrate
php bin/console app:user:create --email=admin@example.com --password=- --role=admin
```

Then point a web server with PHP-FPM, or the Symfony CLI, at `public/`.

## Making a change

[AGENTS.md](AGENTS.md) lists the conventions, the [development guide](docs/architecture/03-development-guide.md) explains the
structure, and the [code reference](docs/README.md) shows where a feature lives.

- One subject per pull request, with a short English commit message that says what changes.
- A change of behaviour comes with a test.
- A new text comes in all languages the area has, see the [translation guidelines](docs/guides/05-translation-guidelines.md). If
  you cannot write some of them, say so in the pull request.
- Changing the REST API must not break existing clients.

```bash
composer qa         # before every push: layering guard, PHPStan, unit tests
composer qa-full    # adds documentation, typography, links and the integration tests
```

## Documentation

A change is complete when its documentation is, in the same pull request.

| You changed | Update |
|-------------|--------|
| The contract of a class or public method | Its docblock, and the subsystem in `docs/references/code/` |
| A migration, a route under `Api/V1` or its docblock, an environment variable, the exception map | Run `composer docs:gen` and commit the result |
| What a feature or command does | The document that describes it |
| Added, moved or removed a document | `docs/README.md` and the links to it |

Do not edit between the `BEGIN GENERATED` and `END GENERATED` markers.

**Docblocks:** every class and public method has one. It says what the code is for and what the types cannot say. An array
parameter or return value has a concrete shape, `array{id: int, name: string}`; a complete table row names its table and points to
the [schema](docs/architecture/02-database-schema.md). `@throws` lists what really reaches the caller.

**Automated gates:** `docs:check`, `check:docblocks`, `check:en-dash` and `check:links` fail on drift. They run in `qa-full` and in
CI. They cannot judge whether a sentence is still true: read what you touched.
