# DNS Zones and Records

How the DNS core is wired: how a zone is created, pushed to the nameservers, edited, moved and
deleted, and which class owns each behaviour. Related documents:

- tables and columns: [database schema](../../architecture/02-database-schema.md)
- REST endpoints: [API reference](../../api/01-api-reference.md)
- overall design: [system architecture](../../architecture/01-system-architecture.md)

## The model

The panel is the **control plane**, PowerDNS is the **data plane**.

- The panel database holds who owns a zone, its nameserver (NS) group, its lifecycle status and its
  sync state (`user_domains`, `ns_groups`, `ns_servers` and related tables).
- DNS records live only in PowerDNS. The panel writes them through the PowerDNS HTTP API, never with
  SQL. That way PowerDNS itself bumps the SOA serial, sends NOTIFY and signs the zone, and a change of
  its database schema does not touch the panel.
- One place reads the PowerDNS database directly, through a read-only connection: the record quota in
  `RecordService`, which counts the records of all zones of a user.

All NS groups share **one panel master**, the PowerDNS at `PDNS_API_URL`
([environment variables](../01-environment-variables.md)). The other servers of a group hold slave
copies and pull them from the master by AXFR.

A zone row has two independent states:

| Column | Values | Meaning |
|---|---|---|
| `status` | `active`, `suspended`, `pending_delete` | lifecycle; only an active zone can be edited by its owner |
| `sync_status` | `pending`, `syncing`, `synced`, `failed` | whether PowerDNS matches the panel |

## Entry points

### Panel

| Routes | Class | Purpose |
|---|---|---|
| `/zones`, `/zones/create`, `/zones/{publicId}` and its `clone`, `delete`, `retransfer`, `ns-group` actions, `/zones/bulk-delete` | `Controller\Dns\ZoneController` | zones |
| `/zones/{zonePublicId}/records...` | `Controller\Dns\RecordController` | records; answers full pages and XHR (JSON) |
| `/zones/{publicId}/dnssec` and `enable`, `disable`, `rotate/{keyType}`, `ksk-complete` | `Controller\Dns\DnssecController` | signing, DS records |
| `/zones/reverse/create` | `Controller\Dns\ReverseDnsController` | reverse (PTR) zones |
| `/zones/import` | `Controller\Dns\ZoneImportController` | BIND file import |
| `/zones/{publicId}/export` | `Controller\Dns\ZoneExportController` | BIND file export |
| `/zones/{publicId}/propagation` | `Controller\Dns\PropagationController` | per-server check, JSON |
| `/settings/ns-aliases`, `/settings/ns-aliases/reapply` | `Controller\Settings\NsAliasController` | a user's own nameserver names and SOA contact |

Administrators manage NS servers, NS groups, the blacklist and the list of DNS problems under
`/admin`; see [Admin](06-admin.md). The REST and ISPmanager surfaces call the same services; see
[API](04-api.md).

Access to a zone is decided by `Security\Voter\ZoneVoter`. `ZONE_ACCESS` needs the owner, `ZONE_EDIT`
needs the owner and an active zone. An administrator passes both.

### Commands

| Command | Schedule | Purpose |
|---|---|---|
| `app:dns:sync` | every 2 minutes | push zones that are `pending` or `failed`, or left in `syncing` for ten minutes; `--limit`, `--zone <id>` |
| `app:dns:health-check` | every 30 minutes | check zones, record problems; `--zone <name>`, `--notify` |
| `app:ns-server:health-check` | every 15 minutes | probe the API of every active NS server; `--notify` |
| `app:zone:lifecycle` | daily, 03:00 UTC | remove zones of suspended accounts, finish NS-group moves; `--dry-run` |
| `app:dns:cleanup-dnssec-keys` | daily, 05:30 UTC | delete keys retired by a rotation; `--days`, `--dry-run` |
| `app:dns:reconcile-group` | by hand | bring a group's master zones to its current server set; slug or `--all`, `--dry-run` |
| `app:dns:recreate-slave-zones` | by hand | delete and recreate the slave copies of a group's master zones |
| `app:pdns:sync-axfr` | container start | write the list of addresses allowed to transfer zones |
| `app:dns:normalize-idn` | by hand | convert stored non-ASCII zone names to punycode; `--dry-run`, `--limit` |

More on commands: [Commands and dev tools](08-commands-dev.md).

## Services

All classes are in `src/Service/`.

| Service | Owns |
|---|---|
| `ZoneService` | the zone lifecycle, SOA and NS rrsets, provisioning of slave copies, NS-group moves, reconcile |
| `RecordService` | records inside a zone: validation, content format, ids, record quota |
| `DnssecService` | keys, DS and DNSKEY material, propagation of signing changes |
| `ReverseDnsService` | IP address to reverse zone name, allowed prefix lengths |
| `ZoneImportService` | parsing a BIND file and creating the zone and its records |
| `NsGroupService` | NS groups, which groups a user may use, AXFR source addresses |
| `NsServerService` | NS servers, one PowerDNS client per server, removal of copies, server probes |
| `NsAliasService` | effective NS hostnames and SOA contact of a user |
| `DnsBlacklistService` | domain patterns and public suffixes that may not be created |
| `DnsPropagationService` | compares one record across the servers of a group |
| `DnsHealthService` | zone checks behind `app:dns:health-check` |
| `PdnsConfigService` | the AXFR allow-list file shared with the PowerDNS container |
| `PowerDnsClient` | HTTP client for one PowerDNS server; recognises a self-signed certificate by its pin |
| `Dns\IdnNormalizer` | punycode and Unicode forms of a name |
| `Dns\DnsResolver` | system resolver wrapper; used by the webhook address guard, not by zone code |

The autowired `PowerDnsClient` always talks to the panel master. Clients for other servers come only
from `NsServerService::createClientForServer()`. Every failure becomes a `PowerDnsException` with the
HTTP status; a transport failure has status 0.

## Creating a zone

Every surface ends in `ZoneService::create()` (master) or `createSlaveZone()` (slave):

1. Normalise the name: lower case, no trailing dot, punycode. Only a plain host name passes: PowerDNS reads
   `v\105ctim.com` as `victim.com`, but to the checks below it is another name.
2. Check the blacklist. Patterns are shell wildcards (`fnmatch`), compared in punycode form. A public suffix such as `co.uk` is
   refused the same way (`PublicSuffixList`, `config/public-suffixes.txt`), except for an administrator.
3. Refuse a name that already exists, and a name that is a parent or child of **another user's** zone.
   Without this rule a user could serve a subdomain of someone else's zone from the shared
   nameservers. Overlaps between zones of the same user are allowed. The error never names the other
   zone; the log does.
4. Resolve the NS group (see [NS groups](#ns-groups)).
5. Ask the panel's PowerDNS and the group's slave servers whether they already hold the zone. A zone without
   an owner in the panel is never taken over. An unreachable server is logged and skipped.
6. In one transaction, count the user's zones with a row lock, compare with the limit and insert the
   row as `pending`. The lock stops parallel requests from passing the limit together.
7. Write the audit entry and sync at once, and send the `zone.created` webhook.

The zone limit is `UserGroupService::getMaxDomains()`; `NULL` means unlimited. Administrators are not
exempt from it: it applies if their user group sets one.

`createSlaveZone()` checks two more things first:

- the `slave_zones` feature of the user group (administrators are exempt);
- that the master IP is public (`ValidationHelper::isPublicIpAddress()`), for administrators too. The
  address becomes a transfer target of our nameservers, so a private one would let a user probe the
  internal network.

Controllers repeat both checks to give a better message. The service checks are the ones that count.

### Errors on the panel forms

`ExceptionSubscriber` maps exceptions only for `/api/` and `/dnsmgr`. On a panel page an uncaught one
is an HTTP 500. The create, import and reverse forms therefore catch the full set thrown by
`ZoneService`. Two rules for a new form:

- catch `NsGroupUnavailableException` **before** `\RuntimeException`, because it is a subclass; all
  DNS exceptions are;
- show name errors on the field that holds the name, which is `ip_address` on the reverse form.

See [Error handling](../../guides/02-error-handling.md).

## Synchronisation

`ZoneService::syncZoneToPowerDns()` is the only path that provisions a zone. It runs inline after a
create or an NS-group move, and from `app:dns:sync`. On failure the zone becomes `failed` and the next
run tries again. The owner and the administrators are notified once, not after every failed run.

**Master zone.** The panel builds the SOA and the apex NS rrset, writes them to the panel master,
creates or updates the copy on each slave server and sends NOTIFY.

**Slave zone.** The panel master becomes a slave of the user's primary, and the group's servers become
slaves of the panel master. The user's primary therefore has to allow transfers to the panel master
only. `retransferZone()` follows the same two hops.

Rules to keep:

- **Both paths are idempotent.** An existing copy is updated in place. A plain create would return a
  conflict, mark the zone `failed` and repeat forever.
- **The current SOA serial is sent back unchanged.** Zones run with `SOA-EDIT-API=DEFAULT`, so PowerDNS
  increments the serial it receives. A constant would move it backwards. A new zone starts at 1.
- **NOTIFY is sent explicitly at the end.** The automatic one can arrive before a slave copy exists,
  and that server would then wait for the SOA refresh interval.
- **A failing slave server is not fatal.** It is logged and the zone still counts as `synced`. Repair
  it with `app:dns:reconcile-group`.

### SOA and NS order

The servers of a group are ordered by `ns_servers.sort_order`, then by hostname. The first one is the
SOA MNAME, and the NS rrset uses the same list, so the MNAME is always a published nameserver. The SOA
contact is the user's own one if it applies, then the group's `admin_email`, then `admin.<zone>`. The
TTL of both rrsets is the group's `default_ttl`.

### What marks existing zones for a new sync

| Change | Zones marked `pending` |
|---|---|
| NS server: IPv4, IPv6, master role, sort order, deletion | active master zones of its groups |
| NS group: member servers, master IPs, default TTL | active master zones of the group |
| User: SOA contact changed, or "apply to existing zones" used | the user's active master zones |

A change of the group's `admin_email` marks nothing; it reaches a zone at its next sync. Saving NS
aliases alone marks nothing either: the user applies them with a separate button.

The hostname of a server that serves zones cannot be changed (`hostname_locked`). Registrars delegate
to it, so a rename would break every zone of its groups. Add a new server and remove the old one.

## NS groups

A group without rows in `ns_group_user_groups` is available to everyone. A group with rows is available
only to the listed user groups. Administrators and users without a user group may use every active
group.

- `ZoneService::resolveNsGroupForUser()` **decides**. An unavailable or inactive group is refused, never
  replaced by another one: that would publish the zone on servers nobody chose. No group given means
  the first available one.
- `NsGroupService::getAvailableForUser()` **lists**. Use it wherever groups are offered, so the list
  and the decision agree.

The three create forms and the move dialog share `templates/components/ns_group_select.html.twig`. It
preselects the first offered group when the submitted one is not available, and renders no control for
an empty list. Do not put it inside `<template x-if>`: Alpine removes the node and the field is not
submitted.

### Transfer addresses

`NsGroupService::getAxfrSourceIps()` returns the addresses a user must allow on their primary for a
slave zone: IPv4 and IPv6 of the group's master server, or the group's own `master_server_ip` and
`master_server_ipv6` if no member is a master. Both families matter, because the transfer uses the
family of the primary's address. The create form, the zone page, the integrations page and the health
check all take the addresses from here.

In the other direction, `PdnsConfigService` writes the addresses of all active slave servers to a file
shared with the PowerDNS container. The container polls it every 10 seconds and restarts PowerDNS
after a change. `NsServerService` calls it after every change of a server.

### Moving a zone to another group

`ZoneService::changeNsGroup()` is the only entry point, used by the panel and by
`PATCH /api/v1/zones/{id}`. Both limit it to 3 moves per zone and day.

1. Check the zone is active and the new group has servers. Availability is resolved for the zone's
   **owner**, not for the administrator who acts.
2. Lock the row, store the new group and commit.
3. Sync the zone to the new group.
4. Remove the copies from the old group, now or later.

Step 4 depends on the published NS hostnames, aliases included:

- **They stay the same:** the old copies are removed at once.
- **They change:** resolvers follow the old delegation until the user updates it at the registrar. The
  copies stay for `NS_GROUP_DRAIN_GRACE_DAYS` (7 days). A row in `zone_ns_group_migrations` records
  this, and `app:zone:lifecycle` removes the copies when it is due.

Rules to keep:

- **Provision first, remove second, never roll back.** Two groups that answer with the same data are
  harmless, an unserved zone is not. If the sync fails, the zone keeps the new group and is retried.
- **A row is closed only when every server was cleared** (`failed === 0` from
  `NsServerService::removeZoneFromGroupServers()`). A "not found" answer counts as cleared. A server
  that is down keeps the row open for the next night, without a limit of attempts.
- **Servers that also belong to the current group are skipped.**
- **Do not use `drainGroupFromServers()` here.** It removes every zone of a group from a server, secondary zones included.
- Moving back to a group cancels its open removal.
- `delete()` and `markZonesForDeletion()` clear the old groups first, because the foreign key deletes
  the tracking rows together with the zone. `reconcileGroup()` reports such copies as `deferred` and
  leaves them.

The panel shows the delegation notice but does not check the registrar. For a slave zone it also asks
for a confirmation if the transfer addresses differ between the groups. A move does not affect DNSSEC:
the keys are on the shared master and the DS records stay valid.

### Reconcile

`reconcileGroup()` syncs all active master zones of a group and deletes copies found on active servers
outside it. It does not process slave zones. Run it with `--dry-run` first: it lists `missing`,
`orphan` and `deferred` copies.

## Records

PowerDNS stores rrsets; `RecordService` presents one entry per value. Each change takes a MySQL advisory
lock per zone, reads the zone and writes the whole rrset back.

- **Ids are derived from content:** the first 16 hex characters of `sha256(name|type|content)`. An
  edited record has a new id. PowerDNS may normalise content when it stores it, so take the id of a
  record you just wrote from `findStoredRecord()`, not from `computeRecordId()`.
- **The TTL belongs to the rrset.** A TTL given with a second value changes the first one too.
  `createRecord()` accepts `null` to keep the existing TTL, or `DEFAULT_TTL` (3600) for a new rrset.
  The REST API sends `null` if the client gave no TTL; the panel form always sends one.
- **Apex NS records are managed by the NS group.** Only an administrator may change them by hand, and
  the next sync rewrites them. NS records for subdomains are open to everyone. SOA is never editable.
- **CNAME** is refused at the apex and next to other types.
- **A and AAAA** accept public addresses only.
- **A duplicate value** raises `RecordDuplicateException`, which the REST API returns as a conflict.
- **The record limit** is `UserGroupService::getMaxRecords()`. It covers all active zones of the acting
  user and is checked only when a record is added.

`validateRecord()` checks the fields, `buildContent()` turns them into record content and
`parseContent()` does the reverse. Fields hold the plain value, for example `ca.example.net` for CAA and
not `0 issue "ca.example.net"`. If PowerDNS still refuses a record with a 4xx status, the REST API
answers with a validation error and the reason, not with a server error.

To add a record type, extend `SUPPORTED_TYPES`, `buildContent()`, `parseContent()` and
`validateRecord()` in `RecordService`, the field mapping in `Api\V1\RecordController`, the type lists in
`ZoneImportService`, and the record forms.

## DNSSEC

Only master zones can be signed. `enableDnssec()` creates a KSK and a ZSK with ECDSA P-256.

After each key change the service rectifies the zone, writes the SOA back to raise the serial and sends
NOTIFY, so the slaves fetch the newly signed zone. This part is best effort: a failure is logged and
the key change stays.

After a rotation the old and the new key sign together, because resolvers still hold the old keys and the
parent zone the old DS record. What happens to the old key depends on its type:

| Key | The 7 days start | Why |
|---|---|---|
| ZSK | with the rotation | the registrar is not involved |
| KSK | when the user confirms that the registrar has the new DS record, `completeKskRollover()` | deleted earlier, it would take the domain offline for validating resolvers |

The date is kept in `dnssec_retired_keys`, because PowerDNS has none, and `app:dns:cleanup-dnssec-keys`
deletes the key. The cleanup reads the live keys first and deletes a key only if a newer active one of its
type exists. A second rotation of the same type is refused until the first is finished. Signing and rotating
hold the zone lock of `RecordService::withZoneLock()`, so no ALIAS can slip in meanwhile.

`getRolloverState()` tells the page which of these states a zone is in. `buildRegistrarExport()` splits the
DS and DNSKEY values of the newest KSK into fields, the SHA-256 record first and SHA-1 last. `ds_records` in the API lists both keys until the
confirmation, so publishing all of them is safe.

### ALIAS and DNAME

PowerDNS answers a query for an ALIAS with the addresses of its target, which every server looks up itself:
the panel server with `PDNS_RESOLVER` or the resolver of the container, a secondary with the first
`nameserver` of its `/etc/resolv.conf`. DNAME needs only `dname-processing=yes`.

**ALIAS and DNSSEC exclude each other.** The looked-up addresses carry no signature, so validating
resolvers would reject them. `enableDnssec()` refuses a zone with ALIAS records and `RecordService` an
ALIAS in a signed zone. A target needs at least one dot, because the server would look a single word up in
its own network.

## Features of a user group

`UserGroupService::hasFeature()` answers for `slave_zones`, `dnssec` and `ns_aliases`. One rule applies
to all three: **creating is gated, an existing resource keeps working.** A user who loses a feature must
not lose a live zone.

| Feature | Gated | Not gated |
|---|---|---|
| `slave_zones` | creating a slave zone | sync, transfer, NS-group move, reactivation |
| `dnssec` | enabling | status, DS records, rotation, disabling |
| `ns_aliases` | saving and applying aliases and the SOA contact | aliases already configured |

`ns_aliases` needs care because it is read at every sync. If the feature alone decided, a zone would
switch back to the group's hostnames at some later, unrelated sync, while the registrar still delegates
to the user's own names. `NsAliasService::shouldApplyAliases()` therefore also returns true for an
existing configuration, and `ZoneService` writes a `zone.ns_aliases_grandfathered` audit entry. The
alias page is for users only; administrators are refused.

## Reverse zones

A reverse zone is an ordinary master zone; only its name is computed. `createReverseZone()` accepts
these prefix lengths:

| Family | Allowed | Default | Reason |
|---|---|---|---|
| IPv4 | `/8`, `/16`, `/24` | `/24` | delegation follows octets; classless delegation (RFC 2317) is not supported |
| IPv6 | `/32` to `/64` in steps of 4 | `/48` | `ip6.arpa` follows hex digits |

Other values are refused, because `ipToReverseZone()` would silently round them. The sets do not
overlap, so a value also identifies its family. The form uses this to hide sizes that do not fit the
typed address (`reverseZoneForm` in `public/assets/js/app.js`); the service still decides.

## Import and export

`ZoneImportService::importZone()` takes the domain from the form or from the owner name of the SOA
record. The SOA and the NS records of the zone itself are skipped, because the NS group provides them; NS
records below the zone name are delegations and are imported. `$TTL` and `$ORIGIN` work as in BIND, for
names and for host names in values, with one difference: a name that ends with the zone is absolute even
without the final dot. `$INCLUDE` and `$GENERATE` are not supported. Whatever else is not imported, a line
of an unknown type or a name outside the zone, is reported.

Each record is added through `RecordService::createRecord()`, so the record limit applies, and
passes `validateRecord()` first, like a record entered by hand: private addresses are refused. A record
that fails is counted and reported, and the import continues. The message names the first five.

The panel accepts files up to 2 MB or pasted text and allows 10 imports per user and hour.

Export returns the zone file made by PowerDNS. `exportZone()` asks for `text/plain`, because newer
PowerDNS versions otherwise wrap the file in JSON.

## Internationalized names

**Names are stored in punycode and shown in Unicode.** `IdnNormalizer` is the only converter.

- `ZoneService` converts zone names before all checks. `RecordService` converts record names and
  hostname targets, but never TXT, CAA, DS, TLSA or addresses.
- Search terms are converted as well. Punycode encodes a whole label, so a part of a Unicode label
  finds nothing.
- The panel uses the `idn` Twig filter. MX and SRV content stays in punycode, because the numbers in
  front of the name prevent a clean conversion.
- The REST API returns `name` in punycode and `unicode_name` for display.

## Suspension and deletion

| Event | Method | Effect |
|---|---|---|
| account suspended | `suspendZonesForUser()` | zones become `suspended` and still answer |
| after `zone.delete_dns_after_days` (default 7) | `markZonesForDeletion()` | removed from all nameservers, `pending_delete` |
| after `zone.delete_data_after_days` (default 0) | `purgeZones()` | the row is deleted |
| account resumed | `reactivateZonesForUser()` | see below |
| account deleted | `deleteAllForUser()` | zones are deleted at once |

A resumed `suspended` zone is unchanged. A `pending_delete` zone comes back **without its records and
DNSSEC keys**, because PowerDNS no longer has them; the DS record at the registrar has to be removed.

`delete()` ignores slave servers that cannot be reached, but stops if the panel master fails with
anything other than "not found". The zone then stays in the panel and can be deleted again.

## Health and propagation

`DnsHealthService` checks active zones on the panel master and stores the results in `dns_problems`:

- all zones: the zone exists;
- master zones: SOA present and sane, at least two apex NS records, nameserver names resolve, and keys
  exist if the zone is signed;
- slave zones: an SOA exists. If not, the transfer never worked, and the problem lists the addresses the
  user must allow.

A webhook or an alert is sent when a problem is **new**, not at every run
([Webhooks and notifications](05-webhooks-notifications.md)). `app:ns-server:health-check` is separate:
it tests the servers, not the zones, and alerts after two failures in a row.

`DnsPropagationService` asks the PowerDNS API of each server in the group for one record and reports
`synced`, `missing` or `error`. It checks our own servers, not public resolvers and not the delegation.

## Where to look

| Question | Start at |
|---|---|
| A new zone does not answer | `sync_status` and `sync_error`, then `ZoneService::syncZoneToPowerDns()` |
| One nameserver lacks a zone or has an old master | `app:dns:reconcile-group --dry-run` |
| A slave zone is empty | `NsGroupService::getAxfrSourceIps()` and the access list of the primary |
| Why this server is the primary in the SOA | `ns_servers.sort_order` |
| A copy remains on a server outside the group | open rows in `zone_ns_group_migrations` |
| Who may use an NS group | `ZoneService::resolveNsGroupForUser()` |
| Zone or record limit | `ZoneService::checkDomainQuotaLocked()`, `RecordService::createRecord()`, `RecordService::withinRecordQuota()` for a clone |
