# Repository Guidelines

## Structure

- `src/` – controllers, services, repositories, security, console commands
- `templates/` – Twig views; shared parts in `templates/layouts/` and `templates/components/`
- `public/assets/` – CSS and JavaScript
- `migrations/` – Doctrine DBAL migrations
- `translations/` – `messages.*.yaml`, `validators.*.yaml`, `emails.*.yaml`
- `tests/Unit/` – no kernel, database or network; `tests/Functional/` – kernel, database, HTTP client

## Commands

```bash
npm run build                                # Tailwind production build
composer qa                                  # layering guard, PHPStan, unit tests
composer test-integration                    # functional tests on a migrated test database
php bin/console doctrine:migrations:migrate  # apply migrations
```

## Conventions

- PHP 8.4+, `declare(strict_types=1)`, PSR-12 and Symfony conventions.
- Controller → Service → Repository; controllers never call repositories directly.
- Doctrine DBAL with parameterized queries; no ORM entities.
- PowerDNS is accessed through its HTTP API only.
- Tailwind utility classes only; custom CSS goes to `public/assets/css/custom.css`.
- Every user-facing string goes through Symfony Translation.
- Every class and public method carries a docblock; array parameters and returns carry array shapes.
- En dash only, never an em dash.

## Commits

Short English summaries. A change includes its tests and documentation.
