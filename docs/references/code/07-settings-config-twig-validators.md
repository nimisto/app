# Settings, Config, Twig and Validators

The parts that the rest of the panel stands on: runtime settings, languages, public ids, Twig
extensions, validators, the event subscribers and the CLI install endpoint.

## Settings

Values that an administrator changes at runtime live in the `settings` table as text.
`SettingsService` reads and writes them, `SettingsRepository` holds the SQL. Values that belong to the
deployment are environment variables, see [Environment variables](../01-environment-variables.md).

| Method | Result |
|---|---|
| `get()`, `getString()` | the text |
| `getInt()`, `getFloat()` | a cast |
| `getBool()` | true for `1`, `true`, `yes`, `on` in any case |
| `set()` | saves the value and writes `setting.update` to the audit log |
| `getAll()` | everything, for the settings editor |

Each read passes its own default, so a missing row is normal. A fresh installation works with an empty
table.

**Secrets.** `set()` logs `[redacted]` instead of the value when `isSecretKey()` says so: the last part of
the key is `password`, `secret`, `token` or `key_json`, or the key is listed in `SECRET_KEYS`. Name a new
secret that way. The audit log is visible on a screen and travels with every database dump. The setting
itself is stored as plain text.

### Keys

`SystemSettingsController` owns the list: `SECTIONS` maps a tab to its keys, `DEFAULTS` holds the values
shown when a row is missing.

| Key | Default | Effect |
|---|---|---|
| **general** | | |
| `site.name` | `Nimisto` | name in mails, 100 characters at most |
| `site.support_email` | empty | contact in mails, and the fallback for `alerts.email` |
| `alerts.email` | empty | receives operational alerts |
| `site.website_url` | empty | base of the links in mails; empty means `APP_URL` |
| `site.company_name`, `site.company_address` | empty | passed to the mail templates |
| `system.maintenance_mode` | `0` | see [Maintenance mode](#maintenance-mode) |
| **localization** | | |
| `system.enabled_languages` | `en,ru,de,tr,es,cs,pl,fr,it` | languages on offer |
| `system.primary_language` | `en` | the language when nothing else decides, for new users and for alerts |
| **email** | | |
| `mailer.from_address`, `mailer.from_name` | empty | the sender; an empty address means `MAIL_FROM` |
| `mailer.host` | empty | SMTP server; empty means the transport from `MAILER_DSN` |
| `mailer.port` | `587` | |
| `mailer.encryption` | `tls` | `tls` (STARTTLS), `ssl` or `none` |
| `mailer.verify_peer` | `1` | check the server's certificate |
| `mailer.username`, `mailer.password` | empty | an empty password in the form keeps the stored one |
| **accounts** | | |
| `registration.enabled` | `0` | visitors may create accounts |
| `registration.email_verification` | `1` | a new account has to confirm its address |
| `security.breached_password_check` | `1` | check new passwords against known breaches |
| `zone.delete_dns_after_days` | `7` | days from suspension to the removal of DNS, 1 to 365 |
| `zone.delete_data_after_days` | `0` | days from there to the removal of the data, 0 to 365 |
| **appearance** | | |
| `pagination.items_per_page` | `25` | 5 to 100 |
| `appearance.date_format` | `Y-m-d` | a PHP date format |

Some rules behind these keys:

- **Registration is off** unless an administrator turns it on. The rule has one owner,
  `SettingsService::isRegistrationEnabled()`.
- **DNS removal starts at one day.** With zero the next nightly run would remove the zones of an account
  suspended by mistake, and neither the records nor the DNSSEC keys can be restored.
- **The breach check** is in `PasswordPolicyService` and uses Symfony's `NotCompromisedPassword`. When the
  remote service does not answer, the password is accepted. When the setting is off, no request is sent.
- **The domain of the installation** is not a setting. `getSiteDomain()` takes the host from `APP_URL`; the
  API and the CLI installer live on `api.` and `get.` below it. `site.website_url` is only for links in
  mails.

`SystemSettingsController::testSmtp()` opens an SMTP connection with the values in the form, before they
are saved. It sends no message.

### Adding a setting

1. Add the key to a section in `SECTIONS` and to `DEFAULTS`. A checkbox also goes into `CHECKBOX_KEYS`,
   because browsers do not submit an empty checkbox.
2. Add the field to the template of that section in `templates/admin/settings/`. The field name is the key
   with dots replaced by underscores.
3. Add a rule to the matching `validate…()` method if the value has limits.
4. Add the `admin.settings.*` texts in English and Russian.
5. Read it through `SettingsService` with the same default as in `DEFAULTS`.

## Languages

The panel ships nine languages: `en`, `ru`, `de`, `tr`, `es`, `cs`, `pl`, `fr`, `it`.
`SystemSettingsController::ALL_LANGUAGES` is the master list, and the administrator picks from it.
Everything else asks `SettingsService::getEnabledLanguages()` or `enabled_languages()` in Twig. A list
written by hand would offer a disabled language, so `HardcodedLocaleArrayTest` fails on one.

`getPrimaryLanguage()` always returns an enabled language: if the configured one is disabled, the first
enabled one is used.

### Request locale

`LocaleSubscriber` sets the locale before the user is authenticated, so it works from the session:

1. `/admin` is Russian when the session language is Russian and Russian is enabled, or when Russian is the
   only enabled language. Otherwise it is English.
2. The session language. `LocaleSubscriber` copies the user's language there at every login, "remember me"
   included, and the profile form when it changes.
3. The `Accept-Language` header.
4. The primary language.

`/api/v1` and `/dnsmgr` answer in English. Working with texts is described in
[Translation guidelines](../../guides/05-translation-guidelines.md).

## Public ids

`PublicIdService` turns a row id into an opaque string of at least eight characters and back, so URLs and
API answers do not reveal how many rows exist.

- Every type in `ENTITY_PREFIXES` has its own keyspace. The string of a zone does not decode as a webhook.
- `decode()` never throws. It returns `null` for a bad string, and the caller answers 404.
- The strings depend on `PUBLIC_ID_SALT`. Changing it changes every public id, and with them the links and
  ids that API clients have stored.
- Public ids are not access control. Each action has to check who owns the object.

For a new type add an entry to `ENTITY_PREFIXES`. Templates use `public_id('zone', zone.id)`.

## Twig extensions

| Extension | Provides |
|---|---|
| `AppExtension` | functions `setting`, `enabled_languages`, `primary_language`, `site_domain`, `app_version`, `admin_user_url`; filters `user_time`, `user_date`, `dns_type_badge`, `idn` |
| `FormatExtension` | filter `format_date` |
| `PublicIdExtension` | `public_id(type, id)` |
| `CspExtension` | `csp_nonce()` |
| `NotificationExtension` | `unread_notification_count()`, 0 for guests |

- **Dates.** `user_time` and `user_date` read the value as UTC and convert it to the time zone passed to
  them. `format_date` does not convert.
- **`idn`** shows a stored `xn--` name in Unicode. Storage and the API keep the ASCII form.
- **`admin_user_url(uuid)`** returns `null` when the route does not accept the value, where `path()` would
  throw. One damaged `uuid` then costs a link and not the whole page. Use it for every link to a user.
- **`csp_nonce()`** belongs on every inline `<script>`. The value is the one `SecurityHeadersSubscriber`
  puts into the header, and a script without it is blocked.

**Asset URLs.** `asset()` adds `?v=` with the start of the file's content hash
(`App\Asset\FileVersionStrategy`). nginx lets browsers keep assets for a long time, so a URL must change
when its file does. Always use `asset()` and never write a version by hand.

## Validators

`ValidationHelper` is a set of static checks that services and controllers call directly.

| Check | Rule |
|---|---|
| `validatePasswordStrength()` | at least 10 characters with a lower-case letter, an upper-case letter, a digit and a special character, and not a common password; returns `true` or a translation key |
| `isPublicIpAddress()` | an address outside the private and reserved ranges |
| `isValidSlug()` | lower-case letters, digits and inner hyphens |
| `containsHtml()` | used to refuse markup in names |
| `isValidEmail()`, `isValidUrl()`, `isValidFqdn()`, `isValidIpv4()`, `isValidIpv6()`, `isValidPort()`, `isValidTtl()` | formats and ranges |

`isPublicIpAddress()` guards the master address of a secondary zone. The name servers connect to that
address, so a private one would let a user probe the internal network. Every entry point that accepts such
an address must call it.

`src/Validator/` also holds Symfony constraints: `DomainName`, `Hostname`, `ValidTtl`, `ValidCaaTag` and
`DnsRecord\ValidRecord`. The panel has no input objects, so nothing carries them as attributes. The part in
use is `DomainNameValidator::isValid()`, which also accepts international names. The rules for record
contents are in `RecordService::validateRecord()`, see [DNS Zones and Records](01-dns-zones-records.md).

## Event subscribers

All of them are in `src/EventSubscriber/`.

| Subscriber | Event | Task |
|---|---|---|
| `MaintenanceSubscriber` | request | the maintenance page |
| `ApiCorsSubscriber` | request, response | CORS for `/api/`; only the origin of `APP_URL` is allowed |
| `LocaleSubscriber` | request | the request locale |
| `ApiRateLimitSubscriber` | request, response | the request budget of `/api/` and `/dnsmgr`, `X-RateLimit-*` headers |
| `TwoFactorSubscriber` | request | the second factor, `/2fa/verify` |
| `EmailVerificationRequiredSubscriber` | request | keeps a `pending` user on the verification page |
| `AccountStatusSubscriber` | request | ends the session of a suspended or deleted user |
| `ApiFeatureAccessSubscriber` | controller | 403 on `/api/v1` when the user's group lacks `api_access`; administrators are exempt |
| `ApiRequestLoggingSubscriber` | request, terminate | writes `/api/` requests to `api_request_logs` with secrets masked |
| `SecurityHeadersSubscriber` | response | security headers and the content security policy |
| `AjaxExceptionSubscriber` | exception | JSON errors for AJAX requests of the panel |
| `ExceptionSubscriber` | exception | JSON errors for `/api/` and `/dnsmgr` |
| `HtmlErrorSubscriber` | exception | the error page of the panel; inactive in debug mode |
| `LoginSecuritySubscriber` | login events | blocks an e-mail address after 5 failures in 15 minutes, records attempts |
| `SwitchUserSubscriber` | switch user | records impersonation |

**Priorities.** The firewall authenticates on `kernel.request` at priority 8. A listener that asks the
token storage for the user has to run after it, so its priority must be below 8. Above that the storage is
empty and the check passes without a word.

**Exceptions.** The three exception subscribers divide the routes between them: AJAX first, then the API
surfaces, then HTML. See [Error handling](../../guides/02-error-handling.md).

**Headers in two places.** nginx sets the same security headers on files that PHP never sees
(`docker/nginx/snippets/security-headers.conf`). Change both together.

Sign-in and the API surfaces have their own documents: [Auth and Security](02-auth-security.md),
[API](04-api.md).

### Maintenance mode

With `system.maintenance_mode` on, the panel answers 503 to everybody but administrators. `/admin`, `/login`, `/2fa`,
`/api/` and `/dnsmgr` stay open, so integrations keep working. `MaintenanceSubscriber` runs after the firewall, or it could
not recognise an administrator; a visitor without a session therefore sees the login page first.

`deploy/update.sh` uses a different switch: a flag file that nginx checks, which closes the whole site.

## CLI install endpoint

`Public\InstallController` serves the installer of the command line client on `get.<domain>`. Both routes
are public, because they run before anybody has an account.

| Route | Answer |
|---|---|
| `/cli` | the script `templates/public/install/cli.sh` with the domain filled in |
| `/cli/latest` | the newest version this installation holds, or 404 |

nginx serves the archives themselves under `/cli/download/`. `deploy/sync-cli-artifacts.sh` puts them there.

- **The domain is checked before it goes into the script.** The script is piped into a shell, and
  `parse_url()` accepts hosts that contain shell syntax. Anything but a plain hostname, including an IP
  address, gets a 503.
- **The version is read from the disk**, so the endpoint never names an archive that is not there. Only
  `vX.Y.Z` directories count, and only with `checksums.txt`, which is published last.

## Related documents

- [System architecture](../../architecture/01-system-architecture.md)
- [Database schema](../../architecture/02-database-schema.md)
- [Development guide](../../architecture/03-development-guide.md)
- [Admin Panel](06-admin.md)
