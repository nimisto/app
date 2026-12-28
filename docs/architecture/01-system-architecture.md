# System Architecture

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/system-architecture-dark.svg">
  <img src="../images/system-architecture.svg" alt="Browsers, API clients and ISPmanager reach nginx, which passes requests to PHP. PHP uses Redis, MySQL and the API of the primary PowerDNS, which keeps its zones in MySQL and hands them to the nameservers on other machines.">
</picture>

One server runs the panel, its database, Redis and the primary PowerDNS as containers. Secondary nameservers run on other
machines and answer the public. [INSTALL.md](../../INSTALL.md) describes both.

In production no container may gain privileges, and each keeps only the Linux capabilities listed for it in
`deploy/compose.yml` (`cap_add`). A change that starts something new as root, or binds a port below 1024, has to add what it needs there.

## Parts

| Part | Does |
|------|------|
| **nginx** | TLS, static files, three hosts: the panel, `api.` for machines, `get.` for the CLI installer |
| **PHP** | The application, and the scheduled commands started by cron |
| **MySQL** | `nimisto_panel` for the application and `powerdns` for the zones, with separate accounts |
| **Redis** | The application cache |
| **PowerDNS, primary** | Holds every zone, signs with DNSSEC, notifies the secondaries |
| **PowerDNS, secondary** | Fetches zones from the primary and answers queries |

## How a change reaches the DNS

1. A controller accepts the request, a service checks rights, limits and values.
2. `PowerDnsClient` writes the change to the primary over the PowerDNS HTTP API. The panel never writes to the `powerdns` database.
3. PowerDNS raises the serial and notifies the secondaries, which fetch the zone.

A zone belongs to a **nameserver group**. The panel creates the zone on every server of the group through that server's HTTP API,
so a zone exists only where it should. When the primary cannot be reached, the zone is marked and `app:dns:sync` tries again.
A secondary that cannot be reached is only logged: repair it with `app:dns:reconcile-group`.

A **secondary zone** works the other way round: the primary PowerDNS fetches it from the user's own server and passes it on.

## Three entrances

| Entrance | Authentication | Answers |
|----------|----------------|---------|
| The panel | session, optional second factor | HTML |
| [REST API](../api/01-api-reference.md) | API key | JSON |
| [ISPmanager channel](../api/02-ispmanager-compatibility.md) | user name and integration secret, then a token | DNSmanager's XML or JSON |

All three call the same services, so limits, validation and the audit log are the same everywhere.

## Outgoing connections

| To | Why |
|----|-----|
| Nameservers of the installation | HTTP API and DNS checks |
| The mail server you configure | Notifications |
| Addresses users enter for webhooks | Events; private addresses are refused |
| Primary servers users enter for secondary zones | Zone transfers, by PowerDNS; private addresses are refused |
| `api.pwnedpasswords.com` | Checks a new password for known leaks with the first five characters of its hash. Can be switched off, see [User management](../features/01-user-management.md) |

The panel sends no telemetry and does not look for updates.

## Read on

[Development guide](03-development-guide.md) for the code, [code reference](../references/code/01-dns-zones-records.md) for the
subsystems, [database schema](02-database-schema.md) for the tables.
