# Admin Panel

The screens an administrator uses to run an installation: users, user groups, name servers and their
groups, the domain blacklist, DNS problems, system settings, the dashboard and the audit log.

The controllers in `src/Controller/Admin/` are thin. They read the request, check the CSRF token, call
a service and render a template or redirect with a flash message. The rules live in the services.

## Access

Two checks protect every `/admin/*` route:

1. `config/packages/security.yaml` requires `ROLE_ADMIN` for `^/admin` on the `main` firewall.
2. Every controller carries `#[IsGranted('ROLE_ADMIN')]`, so a mistake in the firewall rules does not
   open a screen.

The `admin.*` and `notification.admin.*` texts exist only in English and Russian, so `LocaleSubscriber`
shows `/admin` in one of these two. See
[Settings, Config, Twig and Validators](07-settings-config-twig-validators.md#request-locale).

**Impersonation.** An administrator can act as another user from the user list. This is Symfony's
`switch_user` on the `main` firewall, back with `?_switch_user=_exit`. `SwitchUserSubscriber` lets it start
only from the form of the user list (POST with a CSRF token) and never as another administrator, and writes
`admin.switch_user.start` and `admin.switch_user.exit` to the audit log. Whatever is done in between is logged
under the user, with the administrator's uuid in `details.impersonated_by`.

## Screens

| Controller | Routes | Works through |
|---|---|---|
| `AnalyticsController` | `/admin`, `/admin/`, `/admin/analytics` | redirects to `app_dashboard` |
| `AuditLogController` | `/admin/audit-log` | redirects to `settings_activity` with `user_filter=all` |
| `UserController` | `/admin/users` | `UserManagementService`, `TwoFactorService`, `AuthService`, `EmailService` |
| `UserGroupController` | `/admin/user-groups` | `UserGroupService` |
| `NsServerController` | `/admin/ns-servers` | `NsServerService`, `PdnsConfigService` |
| `NsGroupController` | `/admin/ns-groups` | `NsGroupService`, `ZoneService::reconcileGroup()` |
| `BlacklistController` | `/admin/blacklist` | `DnsBlacklistService` |
| `ProblemDomainController` | `/admin/problems` | `DnsProblemRepository` |
| `SystemSettingsController` | `/admin/settings/{section}` | `SettingsService` |

The settings editor is described in
[Settings, Config, Twig and Validators](07-settings-config-twig-validators.md#settings).

## Conventions

- **Identifiers in URLs.** Users are addressed by `uuid`, user groups and NS groups by `slug`, NS
  servers, blacklist patterns and problems by a public id from `PublicIdService`.
- **Unknown identifiers.** A bad public id or slug is a 404. An unknown user `uuid` is not: the action
  shows a message and returns to the list.
- **Validation.** A service returns a map of field errors instead of throwing. The controller renders the
  form again with the submitted values. After a successful save the form stays open, or the list opens
  when `action` is `save_and_close`.
- **AJAX actions.** `NsServerController::test()` and `SystemSettingsController::testSmtp()` answer with
  JSON `{success, error}` and do not throw.
- **Page size** of the user, blacklist and activity lists is the setting `pagination.items_per_page`.

## Rules worth knowing

### Users

- An administrator belongs to no user group. `UserManagementService::createUser()` drops the group for
  the role `admin`, and `UserController::update()` clears it.
- The create form preselects the default group, because a user without a group is not restricted in any
  way. Leaving the group empty has to be a choice.
- You cannot suspend or delete your own account, and the service refuses to suspend or delete the last
  administrator.
- Suspending a user also suspends the user's zones. From then on `app:zone:lifecycle` counts the days
  until their DNS and data are removed, see [Commands and Dev Tooling](08-commands-dev.md).
- Deleting is a soft delete. The row stays with an anonymised e-mail address, so the address can be used
  again. Zones, API keys, recovery codes and reset tokens are really deleted.
- The verification mail can be sent again only while the user has the status `pending`.

More about accounts: [Users and Account](03-users-account.md).

### User groups

A group holds the limits (`max_domains`, `max_records`, `api_rate_limit`) and the features of its
members. An empty limit means unlimited. Zero is refused, because it could be read as "none" or as
"unlimited".

`UserGroupService::FEATURES` is the only list of features (`dnssec`, `slave_zones`, `api_access`,
`ns_aliases`). The form renders its checkboxes from it and the service refuses any other name. When all
features are selected the group stores `NULL`, so it also gets features added by a later version.

There is one default group: marking a group as default clears the mark on the others. A group with
members can be neither deactivated nor deleted, and the default group cannot be deleted.

### Name servers and NS groups

- **Order matters.** The server with the lowest `sort_order` is first in the NS list of its groups and
  becomes the primary server in the SOA record of their zones.
- Changing a server's address, master role or order marks the zones of its groups as pending, and
  `app:dns:sync` publishes the change. The same happens when a group gets other servers, another master
  address or another default TTL.
- The hostname of a server cannot be changed while its groups hold zones. Domains are delegated to that
  name at their registrars, so a rename would break them. Add a new server and remove the old one.
- The API URL of any other server must be `https://`, unless its host is a private address or a name without a dot: the API key would
  cross the network in clear. The certificate pin (`api_tls_pin`) stands in for a certificate authority.
- A master server saved with an empty API URL uses the panel's own `PDNS_API_URL` and `PDNS_API_KEY`.
- Every change of a server also rewrites the list of addresses allowed to transfer zones
  (`PdnsConfigService::syncAxfrIps()`). The server list shows its state.
- An NS group with no user groups selected is available to everybody. A group that holds zones cannot be
  deleted.
- **Reconcile** on the group form does the work of `app:dns:reconcile-group` for one group, without the
  dry run.

More about zones: [DNS Zones and Records](01-dns-zones-records.md).

### DNS problems

The list shows the open rows that `app:dns:health-check` has found. Marking one as resolved only stamps
the row. If the cause is still there, the next check opens a new problem.

## Dashboard

`DashboardController::index()` (`/dashboard`) is the start page of an administrator. Other users are
sent to their zone list. `/` leads to the login page, or to the zone list of a signed-in user.

| Block | Source |
|---|---|
| Users and zones: totals and what this month added; user growth over 12 months, recent sign-ups, suspended users | `AnalyticsRepository` |
| Health | `NsServerRepository::countActiveByHealth()`, `DnsProblemRepository::countUnresolved()` |
| System and infrastructure | `buildSystemOverview()`: the `VERSION` file, environment, domain, number of languages, network binding |

The health block shows the result of the last scheduled checks. It probes nothing itself.

The network block comes from `NetworkBindingService`, which reads `NET_DNS_BIND` and `NET_PANEL_BIND`.
It is read-only: the panel cannot rebind containers. `deploy/configure-network.sh` does that on the
host. An empty value means all interfaces.

## Audit log

`AuditLogService` writes to `audit_log`:

- `logAction()` takes the user, address and user agent from the current request. Services use it.
- `log()` takes them as arguments. `LoginSecuritySubscriber` uses it, because the user is not signed in
  yet during a login attempt.

`Settings\ActivityController` (`/settings/activity`) shows the log. Users see only their own entries.
An administrator can switch to all users and search by name or e-mail.

- Action names are dotted, for example `zone.create`, `ns_server.update`, `setting.update`. The filter on
  the screen lists the names that occur in the table, so a new action needs no registration.
- Never put a secret into `details`. `SettingsService::set()` already replaces secret values.
- The log has no retention job. It grows until you clean it yourself.

## Where to change what

| Task | Place |
|---|---|
| Add an admin screen | a controller in `src/Controller/Admin/` with `#[IsGranted('ROLE_ADMIN')]`, the logic in a service, the link in `templates/components/sidebar.html.twig` |
| Add a feature or a limit | `UserGroupService`, plus the label `admin.user_group.feature.*` for a feature |
| Change a dashboard number | `AnalyticsRepository` |
| Add a system setting | `SystemSettingsController`, see [Settings](07-settings-config-twig-validators.md#adding-a-setting) |
| Record a new action | `AuditLogService::logAction()` in the service that performs it |

## Related documents

- [Database schema](../../architecture/02-database-schema.md)
- [User management](../../features/01-user-management.md)
- [Webhooks and Notifications](05-webhooks-notifications.md)
- [Environment variables](../01-environment-variables.md)
