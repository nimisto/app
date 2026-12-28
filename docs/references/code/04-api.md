# API

How programs talk to the panel. There are two surfaces. They share the accounts, the domain services and the
request budget, and nothing else.

| | REST v1 | ISPmanager compatibility |
|---|---|---|
| Route | `/api/v1/…` | `/dnsmgr`, one endpoint, the operation is in `func` |
| Public address | `https://api.<panel domain>/v1/…` | `https://api.<panel domain>/dnsmgr` |
| Credential | `Authorization: Bearer nim_…` | integration login and secret, or a token issued for them |
| Format | JSON | XML, or JSON with `out=json` |
| Zones are addressed by | opaque public id | domain name |
| Code | `src/Controller/Api/V1/` | `src/Controller/Api/Compat/CompatController.php` |

The production nginx (`docker/nginx/panel.conf.template`) serves both on the `api.` host only and passes `/v1/…` to the
application as `/api/v1/…`. The panel host answers 404 for `/api/` and `/dnsmgr`.

This document is the map of the code. Endpoints and fields are in the [API reference](../../api/01-api-reference.md),
the functions of `/dnsmgr` in [ISPmanager compatibility](../../api/02-ispmanager-compatibility.md).

## Path of a request

| Step | Class | What it does |
|---|---|---|
| CORS | `ApiCorsSubscriber` | answers `OPTIONS` on `/api/**`; only the origin of `APP_URL` is allowed |
| budget | `ApiRateLimitSubscriber` | takes one request from the budget of the account, or answers 429 |
| authentication | `ApiKeyAuthenticator`, `CompatAuthenticator` | firewalls `api` and `compat`, both stateless; failure is a 401 |
| feature gate | `ApiFeatureAccessSubscriber`; in `/dnsmgr` the controller | the account needs the `api_access` feature, else 403 |
| action | the controller | scope check, zone access check, call of a domain service |
| uncaught exception | `ExceptionSubscriber` | JSON error with a mapped status, for both surfaces |
| request log | `ApiRequestLoggingSubscriber` | writes `api_request_logs` after the response; `/api/**` only |

## REST v1

### Base controller

Every v1 controller extends `AbstractApiController`. It owns the shared contract: change the envelope or the error
codes there, and never build a response by hand.

- **Envelope:** `success()`, `successList()`, `created()`, `noContent()`, `error()` and the shortcuts
  `validationError()` (400), `notFound()` (404), `forbidden()` (403), `conflict()` (409).
- **Scopes:** `requirePermission()` returns a ready 403 or `null`. An action starts with
  `if ($denied = $this->requirePermission($request, 'zones.read')) { return $denied; }`.
- **Public ids:** `resolveEntityId()` and `encodePublicId()`. Database ids are neither accepted nor returned; an id that
  does not decode is a 404.
- **Paging:** `paginationParams()` clamps values out of range and does not reject them.

`ExceptionSubscriber` handles what a controller does not catch. Its body is the error envelope without `details`. Quota and blacklist refusals (422) and the refusal of an admin endpoint
(403 `access_denied`) take this way. See [error handling](../../guides/02-error-handling.md).

### Controllers

| Controller | Routes | Access | Delegates to |
|---|---|---|---|
| `ZoneController` | `/zones` | `zones.read`, `zones.write` | `ZoneService`, `RecordService`, `NsGroupService`, `PowerDnsClient` |
| `RecordController` | `/zones/{zoneId}/records` | `records.read`, `records.write` | `RecordService` |
| `DnssecController` | `/zones/{id}/dnssec` | `zones.read`, `zones.write` | `DnssecService` |
| `WebhookController` | `/webhooks` | `webhooks.read`, `webhooks.write` | `WebhookService` |
| `NsGroupController` | `/ns-groups` | any key | `NsGroupService` |
| `AccountController` | `/account`, `/account/api-keys` | any key | `ApiKeyService` |
| `AdminController` | `/admin` | `ROLE_ADMIN` | user, NS group and NS server services |

A scope says what a key may do, `ZoneVoter` says on which zones. A zone the caller may not access is a 404, not a 403, so
the API does not confirm that it exists.

### Rules that are not obvious

- **NS groups** are named by slug. Creating a zone without one uses the first group available to the account.
  `PATCH /zones/{id}` changes only the group. It is throttled per zone by the limiter the panel uses, and availability is
  judged for the **owner** of the zone, also when an administrator calls.
- **Slave zones** need the `slave_zones` feature and a public `master_ip`, because the address becomes a transfer target of
  the nameservers. `ZoneService::createSlaveZone()` enforces both for every caller; the controllers check first only to
  word the refusal.
- **The id of a record is computed from its name, type and content.** An update returns the record under a new id. The
  response reads it back with `RecordService::findStoredRecord()`, because PowerDNS normalises some values on write and an
  id computed from the request could name a record that does not exist.
- **The apex** may be written as `@` or as an empty string; DNS tools differ in this.
- **A record without `ttl`** keeps the TTL its record set already has.
- **NS records at the apex** can be changed only with a key of an administrator's account.
- **A 4xx from PowerDNS** on a record becomes a 400 with the reason, since repeating the request cannot help. Everything
  else is a 500.
- **Messages are English** in every locale (`API_LOCALE` in `RecordController` and `WebhookController`). Clients should
  branch on `error.code`.
- **DNSSEC:** only enabling needs the `dnssec` feature. Status and disabling stay open, so a signed zone is never stuck.
  The PowerDNS key id is removed from the response, because no endpoint accepts it.

## API keys

`ApiKeyService` owns generation, scopes, validation and hashing; `ApiKeyRepository` the `api_keys` table.

- A key is `nim_` and 40 letters or digits. Only the first 8 characters and an HMAC-SHA256 hash with `APP_SECRET` are
  stored, so the key is shown once, and changing `APP_SECRET` invalidates every key.
- Creating and revoking are written to the audit log and notify the owner.
- **A key can create only keys with scopes it holds itself** (`AccountController::createKey()`).
- **Nor can a key outlive or outrank itself.** A key with an end date passes it on as the default and the latest allowed
  one, and a key cannot revoke a key with scopes it does not hold.
- **An administrator's key acts as one only with the `admin` scope.** Without it `ApiKeyAuthenticator::createToken()` removes
  `ROLE_ADMIN` from the token. Code on this surface must ask `isGranted('ROLE_ADMIN')`, never `User::isAdmin()`: the
  account is still an administrator's.

In the panel, `Settings\ApiKeyController` (`/settings/api-keys`) lists, creates and revokes keys. Only creating needs
`api_access`. An account that lost the feature still sees its keys and can revoke them, because they work again as soon as
the feature returns.

## Feature gate

`api_access` is a feature of the user group (`UserGroupService::hasFeature()`). It is read on every request, so a change
takes effect at once and no key has to be revoked. Administrators are exempt. Both surfaces refuse with "API access is not
enabled for this account.".

The gate is separate from authentication on purpose: a valid key of an account without the feature gets a 403, not a 401.
It listens on `kernel.controller`, because the firewall has not run yet when the earlier subscribers do.

## Request budget

`ApiRateLimitSubscriber` meters both surfaces, `ApiRateLimitResolver` finds the account and its limit.

- **One budget per account and minute**, however many keys it has and whichever surface it uses. The size is the
  `api_rate_limit` of the user group, cached for 60 seconds.
- **No limit in the group means no metering**, and no `X-RateLimit-*` headers.
- **Requests without a valid credential** are metered by client IP with `api_rate_limit_default` from
  `config/services.yaml`. Every `func=auth` login counts there too, so guessing never uses the budget of an account.
- The window is fixed, not sliding: only then is `Retry-After` exact. The price is that a client can send two budgets
  around the boundary of a window.
- The 429 has the format of the surface it answers.

## Compatibility channel

`CompatController::dispatch()` selects the function by `func`. `CompatAuthenticator` accepts the integration login and
secret, or a token that `CompatSessionStore` keeps in the cache for 24 hours. The opt-in of the account and the allowed IP
are checked on every request, with a token as well. The account password is never accepted: the channel has no second
factor.

The credential is created by `IntegrationService` on `/settings/integrations`. The login has no `@`, because ISPmanager
builds its server id as `login@url`.

## Request log

`ApiRequestLoggingSubscriber` stores method, path, query string, body, status, duration, account, key and IP.

- Fields such as `password`, `token` and `secret` are replaced by `***`. A body above 8 KB, or one that is not JSON, is not
  stored.
- A failed write is logged and does not affect the response.
- `app:retention:cleanup` deletes rows older than 90 days (`--api-days`).

`Settings\ApiLogController` (`/settings/api-logs`) shows the log. A user sees only their own requests, an administrator
may see all.

## Where to change what

| Change | Place |
|---|---|
| a new endpoint | a controller in `src/Controller/Api/V1/` that extends `AbstractApiController` |
| a new scope | `ApiKeyService::AVAILABLE_PERMISSIONS`, then `requirePermission()` in the action |
| envelope, error codes | `AbstractApiController` |
| the status of an uncaught exception | `ExceptionSubscriber::mapException()` |
| a new `/dnsmgr` function | `CompatController::dispatch()` |
| the default budget | `api_rate_limit_default` in `config/services.yaml` |

## See also

- [Authentication and security](02-auth-security.md), [zones and records](01-dns-zones-records.md),
  [webhooks](05-webhooks-notifications.md), [administration](06-admin.md)
- [Database schema](../../architecture/02-database-schema.md)
