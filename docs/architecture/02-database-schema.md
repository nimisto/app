# Database Schema

Nimisto uses two MySQL databases:

1. **`nimisto_panel`** – users, groups, zones as the panel knows them, settings, logs
2. **`powerdns`** – the backend of PowerDNS: zones and records

A zone in the panel refers to the PowerDNS zone by its name. The panel changes `powerdns` only through the PowerDNS HTTP
API and reads the database directly for statistics.

## Conventions

- **Primary keys** are an auto-increment `id`. Join tables use the two foreign keys instead.
- **Public identifiers:** numeric ids do not appear in URLs or in the API. Users have a `uuid`, groups a `slug`, everything else
  an id encoded by `PublicIdService`.
- **Timestamps** are `TIMESTAMP` in UTC.
- **Booleans** are `TINYINT(1)`.
- **Limits:** `NULL` means unlimited.
- Tables of the framework, such as `sessions` and `doctrine_migration_versions`, are not listed.

## Application Database: `nimisto_panel`

<!-- BEGIN GENERATED: db-schema - do not edit below; regenerate with tools/docs/gen-db-schema.php -->

_This section is generated from the live `nimisto_panel` schema by `tools/docs/gen-db-schema.php`. Do not edit it by hand. Per-column descriptions, table summaries, section grouping and notes come from the committed sidecar `tools/docs/db-schema-semantics.json`._

### Users & Authentication

#### `users`

Primary user table for all account types.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | User ID |
| uuid | CHAR(36), UNIQUE | Public identifier |
| email | VARCHAR(255), UNIQUE | Login email |
| soa_admin_email | VARCHAR(255), NULL | Custom SOA contact (RNAME) for the user's zones; part of the white-label configuration, so it reverts on the same code path as the NS aliases |
| password | VARCHAR(255) | Argon2id hash (Symfony PasswordHasher) |
| name | VARCHAR(255) | Full name |
| role | ENUM('admin','user'), DEFAULT 'user' | Access level |
| status | ENUM('pending','trial','active','suspended','cancelled','deleted'), DEFAULT 'pending' | Account status |
| language | VARCHAR(5), DEFAULT 'en' | Preferred language |
| timezone | VARCHAR(50), DEFAULT 'UTC' | Preferred timezone |
| country | CHAR(2), NULL | ISO 3166-1 alpha-2 country code (auto-detected by GeoIP at registration, editable in profile) |
| user_group_id | BIGINT UNSIGNED, FK(user_groups.id) ON DELETE SET NULL, NULL | Assigned user group (NULL for admins) |
| two_factor_enabled | TINYINT(1), DEFAULT 0 | 2FA status |
| two_factor_secret | VARCHAR(255), NULL | TOTP secret |
| two_factor_last_used_step | BIGINT UNSIGNED, NULL | Last accepted TOTP time step; a code at or below it is rejected as a replay |
| compat_access_enabled | TINYINT(1), DEFAULT 0 | Whether the ISPmanager-compatible `/dnsmgr` channel is open for this account. Off by default and re-checked on every request; it deliberately bypasses 2FA, which is why it is opt-in |
| compat_allowed_ip | VARCHAR(45), NULL | Optional source-IP pin for the `/dnsmgr` channel; re-checked on every request, so a change takes effect at once even mid-token |
| compat_username | VARCHAR(64), UNIQUE, NULL | Dedicated login for the `/dnsmgr` channel; the account email and password are not accepted there |
| compat_secret_hash | VARCHAR(64), NULL | HMAC-SHA256 hash of the compat secret, keyed by `APP_SECRET` |
| compat_secret_prefix | VARCHAR(16), NULL | Leading characters of the compat secret, kept so the panel can show which secret is in use without storing it |
| email_verified_at | TIMESTAMP, NULL | Email verification timestamp |
| last_login_at | TIMESTAMP, NULL | Last successful login |
| last_login_ip | VARCHAR(45), NULL | Last login IP (IPv4/IPv6) |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP | Last update timestamp |
| deleted_at | TIMESTAMP, NULL | Soft delete timestamp |
| suspension_reason | TEXT, NULL | Reason for account suspension |
| suspended_at | TIMESTAMP, NULL | When user was suspended |
| original_email | VARCHAR(180), NULL | Original email before soft delete (email is scrambled on delete) |
| email_verification_token | VARCHAR(255), NULL | Email verification token |
| email_verification_sent_at | TIMESTAMP, NULL | When verification email was sent |

**Indexes**: idx_users_user_group_id (user_group_id)

#### `two_factor_recovery_codes`

One-time recovery codes for 2FA backup access.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Code ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE CASCADE | Code owner |
| code_hash | VARCHAR(255) | SHA-256 hash of recovery code |
| used_at | TIMESTAMP, NULL | When code was used (NULL = unused) |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |

**Indexes**: idx_recovery_user (user_id)

#### `api_keys`

API authentication keys for programmatic access.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Key ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE CASCADE | Owner |
| name | VARCHAR(255) | Key label |
| key_hash | VARCHAR(255), UNIQUE | SHA-256 hash of the API key |
| key_prefix | VARCHAR(8) | First 8 chars for identification |
| permissions | JSON | Allowed operations |
| last_used_at | TIMESTAMP, NULL | Last usage |
| expires_at | TIMESTAMP, NULL | Expiration date (NULL = no expiry) |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |

**Indexes**: idx_api_keys_user_id (user_id)

#### `password_resets`

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Reset ID |
| email | VARCHAR(255) | User email |
| token | VARCHAR(255) | Reset token hash |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Token creation time |

**Indexes**: idx_password_resets_email (email)

#### `login_attempts`

Tracks login attempts for security monitoring and lockout notifications.

| Column | Type | Description |
|--------|------|-------------|
| id | INT, PK, AI | Attempt ID |
| email | VARCHAR(255) | Email attempted |
| ip_address | VARCHAR(45) | Client IP |
| user_agent | VARCHAR(512), NULL | Client user agent |
| success | TINYINT(1), DEFAULT 0 | 0 = failed, 1 = success |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Attempt timestamp |

**Indexes**: idx_login_attempts_created (created_at), idx_login_attempts_email (email), idx_login_attempts_ip (ip_address)

**Notes**: Login throttling itself is handled by Symfony's built-in `login_throttling` (cache-based, 5 attempts / 15 min). This table provides DB persistence for admin visibility and security notifications via `LoginSecuritySubscriber`.

### User Groups & Organization

#### `user_groups`

User groups set the limits and features of their members and control which NS groups are available to them.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Group ID |
| slug | VARCHAR(50), UNIQUE | URL-safe identifier (e.g., "partners") |
| name | VARCHAR(100) | Display name |
| description | TEXT, NULL | Description |
| max_domains | INT UNSIGNED, NULL | Zones a member may have (NULL = unlimited) |
| max_records | INT UNSIGNED, NULL | Records a member may have across all zones (NULL = unlimited) |
| api_rate_limit | INT UNSIGNED, NULL | API requests per minute a member may send (NULL = unlimited) |
| features | JSON, NULL | Optional features granted, a list of UserGroupService::FEATURES (NULL = all) |
| is_default | TINYINT(1), DEFAULT 0 | Default group for new users (only one) |
| is_active | TINYINT(1), DEFAULT 1 | Available for selection |
| allows_registration | TINYINT(1), DEFAULT 0 | A registration link (`/register?group=<slug>`) may lead to this group |
| sort_order | INT, DEFAULT 0 | Display order |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP | Last update |

**Indexes**: idx_user_groups_is_active (is_active), idx_user_groups_is_default (is_default), idx_user_groups_slug (slug)

### DNS Management

#### `user_domains`

Maps users to their DNS zones (links to PowerDNS `domains` table).

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Mapping ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE CASCADE | Zone owner |
| domain_name | VARCHAR(255), UNIQUE | Domain name (matches PowerDNS domains.name) |
| pdns_domain_id | BIGINT UNSIGNED, NULL | Reference to PowerDNS domains.id (NULL during async sync) |
| ns_group_id | BIGINT UNSIGNED, FK(ns_groups.id) | Assigned NS server group |
| type | ENUM('master','slave'), DEFAULT 'master' | Zone type |
| master_ip | VARCHAR(45), NULL | Master server IP (for slave zones) |
| dnssec_enabled | TINYINT(1), DEFAULT 0 | DNSSEC status |
| status | ENUM('active','suspended','pending_delete'), DEFAULT 'active' | Zone status |
| sync_status | ENUM('pending','syncing','synced','failed'), DEFAULT 'pending' | Async DNS sync status |
| sync_error | TEXT, NULL | Last sync error message |
| synced_at | TIMESTAMP, NULL | Last successful sync timestamp |
| status_changed_at | TIMESTAMP, NULL | When status last changed |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP | Last update |

**Unique constraint**: (user_id, domain_name)

**Indexes**: fk_user_domains_ns_group (ns_group_id), idx_user_domains_status (status, status_changed_at), idx_user_domains_user_id (user_id)

#### `dns_problems`

Detected DNS configuration problems for user domains.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Problem ID |
| user_domain_id | BIGINT UNSIGNED, FK(user_domains.id) ON DELETE SET NULL, NULL | Related domain |
| domain_name | VARCHAR(255) | Domain name |
| problem_type | VARCHAR(50) | Problem type identifier |
| details | JSON | Problem details |
| severity | ENUM('low','medium','high','critical'), DEFAULT 'medium' | Severity level |
| first_detected_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | When problem was first found |
| last_detected_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | When problem was last confirmed |
| resolved_at | TIMESTAMP, NULL | When problem was resolved |
| notified_at | TIMESTAMP, NULL | When user was notified |

**Indexes**: idx_dns_problems_domain (user_domain_id), idx_dns_problems_severity (severity), idx_dns_problems_type (problem_type)

#### `dnssec_retired_keys`

Tracks DNSSEC cryptokeys superseded by a KSK/ZSK rotation, so they can be deleted after a grace period in which they still sign. PowerDNS keeps no such timestamp, so `DnssecService` records one row per superseded key here (a ZSK with the rotation, a KSK when the user confirms the new DS record) and the `app:dns:cleanup-dnssec-keys` cron deletes the tracked keys once their grace has elapsed (default 7 days).

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Tracking row ID |
| user_domain_id | BIGINT UNSIGNED, FK(user_domains.id) ON DELETE CASCADE | Owning zone (FK user_domains, cascade delete) |
| pdns_zone_name | VARCHAR(255) | PowerDNS canonical zone name (with trailing dot) |
| pdns_key_id | INT UNSIGNED | PowerDNS cryptokey id that was superseded |
| key_type | ENUM('ksk','zsk') | Key type: `ksk` or `zsk` |
| retired_at | DATETIME | Start of the grace period (UTC) |

**Unique constraint**: (pdns_zone_name, pdns_key_id)

**Indexes**: fk_dnssec_retired_domain (user_domain_id), idx_dnssec_retired_at (retired_at)

Cleanup re-checks the live PowerDNS cryptokeys before deleting: it removes a key only if a newer active key of its type exists, so a stale row can never break signing.

#### `zone_ns_group_migrations`

Tracks a zone's pending removal from the NS group it has just left. Moving a zone into another NS group changes the nameservers it publishes, and resolvers keep following the delegation registered at the customer's registrar until it is updated - so the old group's copies are drained only after a grace period (7 days, `ZoneService::NS_GROUP_DRAIN_GRACE_DAYS`). `ZoneService::changeNsGroup()` opens one row per move and the `app:zone:lifecycle` cron drains the due ones. A row is open while `drained_at` is NULL.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Tracking row ID |
| user_domain_id | BIGINT UNSIGNED, FK(user_domains.id) ON DELETE CASCADE | The zone that moved (FK user_domains, cascade delete) |
| old_ns_group_id | BIGINT UNSIGNED | The NS group the zone left, whose servers still hold a copy. No FK; `NsGroupService::deleteGroup()` refuses while a move is open |
| new_ns_group_id | BIGINT UNSIGNED | The NS group the zone moved into; its member servers are excluded from the drain, because two groups may share members |
| drain_after | DATETIME | When the old group's copies may be removed (UTC): the move time plus the grace period |
| drained_at | DATETIME, NULL | When the copies were actually removed (UTC); NULL while the drain is still pending. Set only when the drain cleared every server it asked about - a nameserver that could not be reached leaves it NULL, so the row is due again on the next nightly run |
| created_at | DATETIME | When the move was recorded (UTC) |

**Indexes**: idx_zng_migration_due (drained_at, drain_after), idx_zng_migration_zone (user_domain_id)

A table rather than a column pair on `user_domains`: an A -> B -> C move inside the window needs two open drains, and losing the A row would leave a copy on A's servers forever.

No unique key on the open rows - MySQL treats NULLs as distinct, so it would not dedupe them. Deduplication is `deleteOpen()` before `open()`, and the drain itself is idempotent (deleting an absent zone is a swallowed 404).

`ZoneService::delete()` and `markZonesForDeletion()` drain every open group before removing the zone, because the FK cascade would otherwise destroy the only record of those copies. `reconcileGroup()` reports the covered servers as `deferred` instead of pruning them as orphans.

#### `user_ns_aliases`

Custom NS hostname aliases allowing users to use their own domain names as nameservers (vanity NS).

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Alias ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE CASCADE | Alias owner |
| ns_server_id | BIGINT UNSIGNED, FK(ns_servers.id) ON DELETE CASCADE | Target NS server |
| alias_hostname | VARCHAR(255) | Custom NS hostname (e.g., "ns1.example.com") |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP | Last update |

**Unique constraint**: (user_id, ns_server_id)

**Indexes**: fk_user_ns_aliases_server (ns_server_id), idx_user_ns_aliases_user (user_id)

#### `ns_groups`

Named sets of nameservers that users select when creating zones. Managed by administrators.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Group ID |
| slug | VARCHAR(50), UNIQUE | URL-safe identifier (e.g., "ru", "eu") |
| name | VARCHAR(255) | Display name (e.g., "Russia", "Europe") |
| description | TEXT, NULL | Description shown to users |
| admin_email | VARCHAR(255), NULL | Default SOA admin email for zones in this group |
| master_server_ip | VARCHAR(45), NULL | Master server IP for slave zone AXFR configuration |
| master_server_ipv6 | VARCHAR(45), NULL | Group-level IPv6 of the panel master. Used for the AXFR source list and the zone's masters when the group has no member master |
| default_ttl | INT UNSIGNED, DEFAULT 3600 | Default TTL in seconds for zones in this group |
| is_active | TINYINT(1), DEFAULT 1 | Available for selection |
| sort_order | INT, DEFAULT 0 | Display order |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP | Last update |

#### `ns_servers`

Individual PowerDNS slave servers. Each server can belong to multiple NS groups.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Server ID |
| name | VARCHAR(255) | Display name (e.g., "Frankfurt 1") |
| hostname | VARCHAR(255), UNIQUE | NS hostname (e.g., "ns1.example.com") |
| ip_address | VARCHAR(45) | Server IP address |
| ipv6_address | VARCHAR(45), NULL | IPv6 address of the server. Published in the AXFR allow-list next to the IPv4, because a transfer leaves from the family the primary was reached on |
| api_url | VARCHAR(512) | PowerDNS API URL (e.g., "https://203.0.113.10:8443") |
| api_tls_pin | VARCHAR(64), NULL | Base64 SHA-256 of the public key the API presents, for a self-signed certificate; NULL trusts certificate authorities |
| api_key | VARCHAR(1024) | PowerDNS API key |
| location | VARCHAR(100), NULL | Geographic location label |
| is_active | TINYINT(1), DEFAULT 1 | Server operational status |
| is_master | TINYINT(1), DEFAULT 0 | Master server flag (receives no slave zones, only listed in NS records) |
| sort_order | INT, DEFAULT 0 | Position in the NS lists of the groups this server belongs to, ascending (hostname breaks ties). The first server of a group is published as the SOA MNAME of every zone in that group |
| health_status | ENUM('unknown','ok','error'), DEFAULT 'unknown' | Result of the last probe: `unknown`, `ok` or `error` |
| health_checked_at | TIMESTAMP, NULL | Timestamp of the last health probe |
| health_error | VARCHAR(500), NULL | Error from the last failed probe, truncated to 500 characters |
| health_consecutive_failures | INT UNSIGNED, DEFAULT 0 | Failed probes in a row, reset to 0 on success. The alert fires on the run that reaches the threshold, and recovery only after the threshold had been crossed |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP | Last update |

**Indexes**: idx_ns_servers_sort (sort_order, hostname)

#### `ns_group_servers`

Many-to-many relationship between NS groups and servers.

| Column | Type | Description |
|--------|------|-------------|
| ns_group_id | BIGINT UNSIGNED, FK(ns_groups.id) ON DELETE CASCADE | Group |
| ns_server_id | BIGINT UNSIGNED, FK(ns_servers.id) ON DELETE CASCADE | Server |

**Primary key**: (ns_group_id, ns_server_id)

**Indexes**: idx_ns_group_servers_server (ns_server_id)

#### `ns_group_user_groups`

Many-to-many relationship between NS groups and user groups. Controls which NS groups are available to which user groups.

| Column | Type | Description |
|--------|------|-------------|
| ns_group_id | BIGINT UNSIGNED, FK(ns_groups.id) ON DELETE CASCADE | NS group |
| user_group_id | BIGINT UNSIGNED, FK(user_groups.id) ON DELETE CASCADE | User group |

**Primary key**: (ns_group_id, user_group_id)

**Indexes**: idx_ns_group_user_groups_ns_group (ns_group_id), idx_ns_group_user_groups_user_group (user_group_id)

#### `dns_blacklist`

Forbidden domain names that cannot be added by users.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Entry ID |
| domain_pattern | VARCHAR(255), UNIQUE | Domain name or pattern |
| reason | VARCHAR(255), NULL | Reason for blacklisting |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |

### System & Administration

#### `audit_log`

Activity log for all user actions.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Log entry ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE SET NULL, NULL | Acting user (NULL = system) |
| action | VARCHAR(100) | Action type (e.g., domain.create, record.edit) |
| entity_type | VARCHAR(50) | Target entity type |
| entity_id | VARCHAR(255), NULL | Target entity ID |
| details | JSON, NULL | Action details / changes |
| ip_address | VARCHAR(45) | Client IP |
| user_agent | VARCHAR(512), NULL | Client user agent |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Action timestamp |

**Indexes**: idx_audit_log_action_created (action, created_at), idx_audit_log_entity (entity_type, entity_id), idx_audit_log_user_created (user_id, created_at)

#### `settings`

Global system settings (key-value store).

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Setting ID |
| key | VARCHAR(100), UNIQUE | Setting name |
| value | TEXT | Setting value |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP | Last update |

#### `notifications`

User notifications.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Notification ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE CASCADE | Recipient |
| type | VARCHAR(50) | Notification type |
| title | VARCHAR(255) | Notification title |
| message | TEXT | Notification body |
| read_at | TIMESTAMP, NULL | Read timestamp |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |

**Indexes**: idx_notifications_user_id (user_id), idx_notifications_user_read (user_id, read_at)

#### Rate Limiting

Rate limiting uses the **Symfony Rate Limiter** component with cache-based storage (filesystem or Redis). No dedicated database table is needed -- rate limit counters are stored in the Symfony cache pool configured in `config/packages/framework.yaml`.

#### `api_request_logs`

Audit trail for API interactions. Tracks all API requests for monitoring and debugging.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Log entry ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE SET NULL, NULL | Requesting user |
| api_key_id | BIGINT UNSIGNED, FK(api_keys.id) ON DELETE SET NULL, NULL | API key used |
| method | VARCHAR(10) | HTTP method (GET, POST, etc.) |
| path | VARCHAR(2048) | Request path |
| query_string | VARCHAR(2048), NULL | Query string |
| request_body | JSON, NULL | Request body |
| status_code | SMALLINT UNSIGNED | HTTP response status code |
| response_size | INT UNSIGNED, NULL | Response body size in bytes |
| ip_address | VARCHAR(45) | Client IP address (IPv4/IPv6) |
| user_agent | VARCHAR(512), NULL | Client user agent |
| duration_ms | INT UNSIGNED, NULL | Request duration in milliseconds |
| firewall | VARCHAR(20), NULL | Symfony firewall that handled the request |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Request timestamp |

**Indexes**: idx_api_logs_created (created_at), idx_api_logs_key_created (api_key_id, created_at), idx_api_logs_path_created (path(191), created_at), idx_api_logs_status_created (status_code, created_at), idx_api_logs_user_created (user_id, created_at)

#### `webhooks`

User-configured outgoing webhook subscriptions. Receives HTTP POST notifications when events occur (zone/record changes, DNSSEC, health alerts).

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Webhook ID |
| user_id | BIGINT UNSIGNED, FK(users.id) ON DELETE CASCADE | Owner |
| url | VARCHAR(2048) | Delivery endpoint URL |
| secret_encrypted | VARCHAR(512) | AES-encrypted HMAC secret (via CredentialEncryptionService) |
| secret_prefix | VARCHAR(8) | First 8 chars for UI display |
| events | JSON | Array of subscribed event types |
| description | VARCHAR(255), NULL | Optional label |
| is_active | TINYINT(1), DEFAULT 1 | Active toggle |
| last_triggered_at | TIMESTAMP, NULL | When last event was dispatched |
| failure_count | INT UNSIGNED, DEFAULT 0 | Consecutive delivery failures (auto-disable at 10) |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| updated_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Last update timestamp |

**Indexes**: idx_webhooks_active (is_active), idx_webhooks_user (user_id)

**Event types**: `zone.created`, `zone.updated`, `zone.deleted`, `record.created`, `record.updated`, `record.deleted`, `dnssec.enabled`, `dnssec.disabled`, `zone.health.problem`, `zone.health.resolved`

#### `webhook_deliveries`

Delivery queue and attempt log for outgoing webhooks. Processed by `app:webhooks:deliver` cron command.

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT UNSIGNED, PK, AI | Delivery ID |
| webhook_id | BIGINT UNSIGNED, FK(webhooks.id) ON DELETE CASCADE | Parent webhook |
| event_id | VARCHAR(36) | Unique event identifier (`evt_` prefix) |
| event_type | VARCHAR(50) | Event type string |
| payload | JSON | Full JSON payload delivered to the endpoint |
| status | ENUM('pending','delivered','failed','cancelled'), DEFAULT 'pending' | Delivery status |
| attempts | TINYINT UNSIGNED, DEFAULT 0 | Number of delivery attempts |
| max_attempts | TINYINT UNSIGNED, DEFAULT 6 | Maximum attempts (1 initial + 5 retries) |
| next_attempt_at | TIMESTAMP, NULL | When to attempt next delivery |
| last_attempt_at | TIMESTAMP, NULL | When last attempt was made |
| last_status_code | SMALLINT UNSIGNED, NULL | HTTP status from last attempt |
| last_response_body | TEXT, NULL | Truncated response body (max 1024 chars) |
| last_error | VARCHAR(1024), NULL | Error message from last attempt |
| created_at | TIMESTAMP, DEFAULT CURRENT_TIMESTAMP | Creation timestamp |
| delivered_at | TIMESTAMP, NULL | Successful delivery timestamp |

**Indexes**: idx_deliveries_pending (status, next_attempt_at), idx_deliveries_webhook_created (webhook_id, created_at)

**Retry backoff**: 1min → 5min → 30min → 2h → 24h. After 5 retries (6 total attempts), delivery is marked `failed`.

<!-- END GENERATED -->

## PowerDNS Database: `powerdns`

The standard schema of the PowerDNS MySQL backend. PowerDNS owns it; the panel only reads it, for statistics.

### `domains`

| Column | Type | Description |
|--------|------|-------------|
| id | INT, PK, AI | Zone ID |
| name | VARCHAR(255), UNIQUE | Zone name |
| master | VARCHAR(128), NULL | Master IP (for slave zones) |
| last_check | INT, NULL | Last SOA check time |
| type | VARCHAR(8) | Zone type (MASTER, SLAVE, NATIVE) |
| notified_serial | INT UNSIGNED, NULL | Last notified SOA serial |
| account | VARCHAR(40), NULL | Account name |
| options | TEXT, NULL | Zone options |
| catalog | VARCHAR(255), NULL | Catalog zone |

### `records`

| Column | Type | Description |
|--------|------|-------------|
| id | BIGINT, PK, AI | Record ID |
| domain_id | INT, FK(domains.id) | Parent zone |
| name | VARCHAR(255) | Record name (FQDN) |
| type | VARCHAR(10) | Record type (A, AAAA, MX, etc.) |
| content | TEXT, NULL | Record value |
| ttl | INT | Time to live |
| prio | INT | Priority (for MX, SRV) |
| disabled | BOOLEAN, DEFAULT FALSE | Record disabled flag |
| ordername | VARCHAR(255), NULL | DNSSEC ordering |
| auth | BOOLEAN, DEFAULT TRUE | Authoritative flag |

**Indexes**: domain_id (domain_id), nametype_index (name, type), rec_name_index (name), orderindex (ordername)

**Foreign key**: domain_id → domains(id) ON DELETE CASCADE

### `supermasters`

| Column | Type | Description |
|--------|------|-------------|
| ip | VARCHAR(64), PK | Supermaster IP |
| nameserver | VARCHAR(255), PK | Nameserver name |
| account | VARCHAR(40) | Account name |

**Primary key**: (ip, nameserver)

### `comments`

| Column | Type | Description |
|--------|------|-------------|
| id | INT, PK, AI | Comment ID |
| domain_id | INT, FK(domains.id) ON DELETE CASCADE | Related zone |
| name | VARCHAR(255) | Record name |
| type | VARCHAR(10) | Record type |
| modified_at | INT | Modification time |
| account | VARCHAR(40), NULL | Account |
| comment | TEXT | Comment text |

**Indexes**: comments_domain_id_idx (domain_id), comments_name_type_idx (name, type), comments_order_idx (domain_id, modified_at)

**Foreign key**: domain_id → domains(id) ON DELETE CASCADE

### `domainmetadata`

| Column | Type | Description |
|--------|------|-------------|
| id | INT, PK, AI | Metadata ID |
| domain_id | INT, FK(domains.id) ON DELETE CASCADE | Related zone |
| kind | VARCHAR(32), NULL | Metadata key |
| content | TEXT, NULL | Metadata value |

**Indexes**: domainmetadata_idx (domain_id, kind)

**Foreign key**: domain_id → domains(id) ON DELETE CASCADE

### `cryptokeys`

| Column | Type | Description |
|--------|------|-------------|
| id | INT, PK, AI | Key ID |
| domain_id | INT, FK(domains.id) ON DELETE CASCADE | Related zone |
| flags | INT, DEFAULT 0 | Key flags |
| active | BOOLEAN, NULL | Active status |
| published | BOOLEAN, DEFAULT TRUE | Published status |
| content | TEXT, NULL | Key data |

**Indexes**: domainidindex (domain_id)

**Foreign key**: domain_id → domains(id) ON DELETE CASCADE

### `tsigkeys`

| Column | Type | Description |
|--------|------|-------------|
| id | INT, PK, AI | TSIG key ID |
| name | VARCHAR(255), NULL | Key name |
| algorithm | VARCHAR(50), NULL | TSIG algorithm |
| secret | VARCHAR(255), NULL | Key secret |

**Unique index**: namealgoindex (name, algorithm)
