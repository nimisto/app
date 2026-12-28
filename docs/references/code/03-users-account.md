# Users and Account

How administrators manage accounts and groups, and how users manage their own settings. Login, 2FA and
passwords are in [Auth and Security](02-auth-security.md), the user-facing side in
[User Management](../../features/01-user-management.md), the tables in the
[database schema](../../architecture/02-database-schema.md).

## User lifecycle

`UserManagementService` owns every change an administrator makes to a user. It is called by
`Admin\UserController` (`/admin/users`), by `Api\V1\AdminController` (suspend, resume, delete) and by the
command `app:user:create`, which the installer uses for the first administrator.

| Method | Effects besides the `users` row |
|---|---|
| `createUser()` | the account is `active` at once; an administrator never gets a group |
| `updateUser()` | name, email and, if given, password; there is no way to change the role |
| `suspendUser()` | zones become `suspended`, email to the user |
| `resumeUser()` | zones become `active` again, notification and email to the user |
| `deleteUser()` | see below |
| `updateUserGroup()` | – |

All of them write to the audit log. `suspendUser()` and `deleteUser()` return `true` or a translation key with
the reason. Both refuse the last administrator, and the controllers refuse your own account.

**Suspension and DNS.** Suspending changes only the status of the zones in the panel; the nameservers keep
answering. The daily `app:zone:lifecycle` removes the DNS data after `zone.delete_dns_after_days`, and the panel
data after a further `zone.delete_data_after_days`. A user resumed between the two gets the zones back empty and
without DNSSEC.

**Deletion.** The row stays with the status `deleted`, so that references to it remain valid. The email is
replaced to free the address, and the original is kept in `original_email`. Zones are deleted from the
nameservers and the panel. API keys, the 2FA secret, recovery codes and reset tokens are removed.

A user can delete their own account with the same method (`/settings/delete-account`). Administrators cannot.

## User groups

A group carries the limits and features of its members. `UserGroupService` is the only owner of these rules:
the panel, both APIs and the services ask it, and nothing else reads the columns.

| Limit | Method | Enforced in |
|---|---|---|
| `max_domains` | `getMaxDomains()` | `ZoneService`; zones in every status count |
| `max_records` | `getMaxRecords()` | `RecordService`; all active zones of the user together |
| `api_rate_limit` | `getApiRateLimit()` | `ApiRateLimitSubscriber`; requests per minute, cached for 60 seconds |

| Feature (`hasFeature()`) | Grants |
|---|---|
| `dnssec` | enabling DNSSEC; reading the status and disabling stay open, so a signed zone is never stuck |
| `slave_zones` | creating secondary zones |
| `api_access` | REST API, API keys, webhooks and the ISPmanager channel |
| `ns_aliases` | own nameserver names |

The rules:

- `NULL` means no restriction. A user without a group has no restrictions either.
- Zero is refused as a limit, because it could mean both "none" and "unlimited".
- When all features are selected, `NULL` is stored, so the group also gets features added later.
- The service does not know about roles. The caller decides whether administrators are exempt; they have no
  group anyway.
- Only one group is the default. Setting the flag clears it on the others.
- A group with members cannot be deactivated or deleted, and the default group cannot be deleted.

When registration finds no default group, the new user gets no group and so no limits. Keep one default group
while registration is on.

`Admin\UserGroupController` (`/admin/user-groups`) edits groups. Which nameserver groups a user group may use
belongs to `NsGroupService`, see [DNS zones and records](01-dns-zones-records.md).

**To add a feature:** add it to `UserGroupService::FEATURES`, add the label `admin.user_group.feature.*` to the
translations, and check `hasFeature()` in the service that does the work. A check only in a controller leaves
the other entry points open.

## Own settings

| Route | Controller | Service |
|---|---|---|
| `/settings/profile` | `ProfileController` | `ProfileService::updateProfile()` – name, language, timezone |
| `/settings/security` | `SecurityController` | `ProfileService::changePassword()`; also shows the 2FA setup and new recovery codes |
| `/settings/two-factor*` | `TwoFactorController` | `TwoFactorService` |
| `/settings/integrations` | `IntegrationsController` | `IntegrationService` – ISPmanager access |
| `/settings/activity` | `ActivityController` | `AuditLogRepository` |

API keys and the API log are in [API](04-api.md), webhooks and notifications in
[Webhooks and Notifications](05-webhooks-notifications.md).

- The language must be one of the enabled languages. The timezone list shows one zone per UTC offset, but any
  valid IANA name is accepted.
- The setup secret of 2FA stays in the session until the first code is confirmed. Recovery codes pass through
  the session once and are then gone.
- Users cannot change their email themselves; an administrator does it.

## Activity

`/settings/activity` is both the user's history and the audit log of the administrator. It does not deny
access, it narrows the data: a user always sees only their own entries, and the search and the view of all users
work only for administrators. `/admin/audit-log` redirects there.

## Landing pages

`DashboardController` sends `/` to the login page or, for a logged-in user, to the zone list. `/dashboard` is
the overview for administrators; other users are redirected to their zones.
