# Nimisto Documentation

## Install and operate

- [Installation, updates, backups](../INSTALL.md)
- [Secondary nameservers](../deploy/secondary-ns/README.md)
- [Environment variables](references/01-environment-variables.md)
- [Security](../SECURITY.md)

## Use

- [Users, groups and limits](features/01-user-management.md)
- [Webhooks](features/06-webhooks.md)
- [REST API reference](api/01-api-reference.md)
- [Connecting ISPmanager](integration/01-ispmanager-integration.md)
- [ISPmanager compatibility reference](api/02-ispmanager-compatibility.md)

## Develop

- [Contributing](../CONTRIBUTING.md)
- [System architecture](architecture/01-system-architecture.md)
- [Development guide](architecture/03-development-guide.md)
- [Database schema](architecture/02-database-schema.md)
- [Error handling](guides/02-error-handling.md)
- [Translation guidelines](guides/05-translation-guidelines.md)

**Code reference** – how each subsystem works and where to change it:

1. [Zones and records](references/code/01-dns-zones-records.md)
2. [Authentication and security](references/code/02-auth-security.md)
3. [Users and accounts](references/code/03-users-account.md)
4. [API](references/code/04-api.md)
5. [Webhooks and notifications](references/code/05-webhooks-notifications.md)
6. [Administration](references/code/06-admin.md)
7. [Settings, configuration, Twig and validators](references/code/07-settings-config-twig-validators.md)
8. [Commands and development tools](references/code/08-commands-dev.md)

The purpose and contract of a class or method are in its docblock.
