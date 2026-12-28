# Commands and Dev Tooling

Console commands do all background work: they publish zones, deliver webhooks, check health and clean up.
They parse options, call a service and report the result. The rules live in the services.

Run a command in the PHP container of an installation:

```bash
docker compose exec php php bin/console app:dns:sync
```

## Schedule

`docker/php/crontab.prod` is the schedule. `supercronic` runs it inside the PHP container, under
`supervisord`, as `www-data`. Times are UTC. There is no Symfony Scheduler and no message queue worker.
The output goes to `/var/log/nimisto-cron.log` in the container.

| When | Command | Task |
|---|---|---|
| every minute | `app:webhooks:deliver` | send queued webhooks |
| every 2 minutes | `app:dns:sync` | publish pending zones to PowerDNS |
| every 15 minutes | `app:ns-server:health-check --notify` | probe the name servers |
| every 30 minutes | `app:dns:health-check --notify` | check the zones |
| 03:00 | `app:zone:lifecycle` | remove zones of suspended accounts, finish NS group moves |
| 04:00 | `app:session:cleanup` | delete expired sessions |
| 04:15 | `app:retention:cleanup` | prune login attempts, reset tokens and the API log |
| 05:00 | `app:webhooks:cleanup` | delete old webhook deliveries |
| 05:30 | `app:dns:cleanup-dnssec-keys` | delete keys retired by a rotation |

The development stack uses `docker/crontab` instead. A new job goes into both files.

Commands marked "locked" below use Symfony's `LockableTrait`: when the previous run is still busy, the next
one ends at once with success.

## Scheduled commands

**`app:dns:sync`** (locked) publishes zones marked as pending. The panel marks a zone when a direct write to
PowerDNS failed or when a change affects many zones, for example a new server in an NS group. `--limit`
sets the batch (default 50), `--zone` takes one zone id.

**`app:webhooks:deliver`** (locked) is the only place that sends webhooks. The panel and the API only queue
them, so without this job nothing is delivered. `--batch-size` is 1 to 500, default 50. See
[Webhooks](../../features/06-webhooks.md).

**`app:ns-server:health-check`** (locked) asks the PowerDNS API of every active server and stores the
result. With `--notify` it alerts the administrators at the second failure in a row and once more on
recovery, so one lost request raises no alarm.

**`app:dns:health-check`** checks that PowerDNS answers, then the SOA, NS and DNSSEC state of each active
zone, or the transfer of a secondary zone. Findings go to `dns_problems`. With `--notify` it alerts only
about problems not reported before. `--zone` takes a domain name. The command fails while problems exist,
which is useful for monitoring.

**`app:zone:lifecycle`** (locked) has three steps:

1. Zones suspended for `zone.delete_dns_after_days` are removed from the name servers. Their owners and the
   administrators are told.
2. Zones that have waited another `zone.delete_data_after_days` are deleted from the database.
3. Zones that moved to another NS group are removed from the servers of the old group after
   `ZoneService::NS_GROUP_DRAIN_GRACE_DAYS`. Until then the old servers keep answering, so the owner has
   time to change the delegation. If a server cannot be reached, the move stays open and the next run
   tries again.

`--dry-run` lists what would happen. The first two periods are
[settings](07-settings-config-twig-validators.md#keys).

**`app:retention:cleanup`** (locked) deletes login attempts after 30 days (`--login-days`), API log rows
after 90 days (`--api-days`) and expired password reset tokens. The audit log is not touched.

**`app:webhooks:cleanup`** (locked) deletes delivery records after 30 days (`--days`).

**`app:session:cleanup`** deletes sessions past their lifetime.

**`app:dns:cleanup-dnssec-keys`** (locked) deletes keys that a rotation superseded more than 7 days ago
(`--days`, `--dry-run`); a KSK counts from the confirmation of the new DS record.
`DnssecService::cleanupRetiredKeys()` looks at the live keys first and deletes a key only if a newer active
one of its type exists. Do not lower the period: resolvers may still hold
signatures made with the old key.

## Commands run by hand

| Command | Task |
|---|---|
| `app:user:create` | create a user or an administrator; `deploy/install.sh` uses it for the first account |
| `app:pdns:sync-axfr` | write the addresses allowed to transfer zones; runs at every container start |
| `app:dns:reconcile-group` | bring the zones of an NS group in line with its servers |
| `app:dns:recreate-slave-zones` | recreate the secondary copies of a group with the right master address |
| `app:dns:normalize-idn` | convert zone names stored in Unicode to their ASCII form and queue them for sync |
| `app:smoke-test` | check the installation after a deployment |
| `app:translations:check` | compare the keys of the translation files |

- **`app:user:create`** takes `--email`, `--password`, `--role` (`user` or `admin`) and `--name`. Use
  `--password=-` to pass the password on standard input: an argument is visible in the process list. The
  password rules are those of the panel.
- **`app:pdns:sync-axfr`** writes a file on a volume shared with the PowerDNS container, which restarts
  PowerDNS within about ten seconds when the file changes. The panel does the same when a name server is
  saved. Without the volume, use `PDNS_AXFR_IPS`.
- **`app:dns:reconcile-group`** takes a group slug or `--all`. It rebuilds the SOA and NS records, creates
  missing copies and deletes copies on servers that have left the group. Start with `--dry-run`. A copy
  shown as `deferred` belongs to a zone that is moving, and `app:zone:lifecycle` removes it later.
- **`app:dns:recreate-slave-zones`** is narrower: it only deletes and recreates copies, and needs the
  group's master IPv4 address.
- **`app:smoke-test`** checks MySQL, Redis, the PowerDNS API, the cache directory, the required environment
  variables and `MAILER_DSN`. It fails when a secret still has the placeholder value from the repository.
  A null `MAILER_DSN` is only a warning, since SMTP is set up in the panel.
- **`app:translations:check`** takes `--domain`, `--reference`, `--exclude` and `--strict`. The `messages`
  domain never passes for all languages, because the admin texts exist only in English and Russian.

## Which job is responsible

| Symptom | Look at |
|---|---|
| A zone stays pending | `app:dns:sync`, then `ZoneService::syncZoneToPowerDns()` |
| Webhooks do not arrive | `app:webhooks:deliver` and the delivery list of the webhook |
| A moved zone still answers on its old servers | expected during the grace period; afterwards the output of `app:zone:lifecycle` names the unreachable servers |
| Zones of a suspended account are still there | `app:zone:lifecycle` and the two `zone.delete_*` settings |
| No alert about an outage | the `--notify` option, `alerts.email` and the mail settings |
| Zone transfers are refused | `app:pdns:sync-axfr` |

## Dev tools

`src/Dev/` is excluded from the production container. `config/services.yaml` registers it under `when@dev`,
so these commands do not exist in production.

| Command | Task |
|---|---|
| `app:dev:seed-ns` | create a master server and an NS group for the local PowerDNS; zones cannot be created without a group |
| `app:dev:seed-demo` | fill an existing user (`--email`) with example zones and records |
| `app:dev:clock` | show, `set`, `advance` or `reset` the simulated clock |
| `app:dev:smoke-dns` | create a zone, a record of every type and a secondary zone on the real PowerDNS, compare and clean up |
| `app:dev:smoke-webhooks` | trigger every webhook event through its service, deliver, check the signature and the retry |

The two smoke commands use the first active administrator and a throwaway zone. `--keep` leaves the results
for inspection. `smoke-dns --dry-run` writes nothing, `--verify-propagation` also queries every server of
the group. `smoke-webhooks` sends to a public echo service by default, use `--target` and `--fail-target`
for your own. Both fail when a new record type or event has no test case.

**Simulated clock.** In dev, `SimulatedClock` replaces Symfony's clock. The frozen time is kept in
`var/simulated_clock`. It works only for code that takes the time from the injected `ClockInterface`, as
`ZoneLifecycleCommand` does. Write date logic that way, and it can be tried out without waiting:

```bash
php bin/console app:dev:clock advance "+8 days"
php bin/console app:zone:lifecycle --dry-run
php bin/console app:dev:clock reset
```

**Mail in dev.** `DevMailboxSubscriber` saves each message sent through the framework mailer to
`var/dev_mailbox/*.eml`. When an SMTP server is set in the panel settings, dev sends real mail through it
and nothing is saved. The mail of `app:dns:health-check` is muted in dev unless `DEV_DNS_ALERT_EMAIL=1`.

## Repository tools

The scripts in `tools/` run through Composer.

| Composer script | Task |
|---|---|
| `qa` | the layer guard, PHPStan and the unit tests; run it before each commit |
| `qa-full` | `qa`, the documentation checks and the integration tests |
| `test-layers` | fails when a unit test boots the kernel or reaches the network |
| `check:docblocks` | every class and public method in `src/` has a docblock |
| `check:links` | relative links and anchors in Markdown files resolve |
| `check:en-dash` | no em dash in any tracked file |
| `check:client-drift` | the published clients call only existing API paths; needs their sources next to the panel |
| `check:translations` | finds values that are missing or still equal to the English text |
| `check:translations:fresh` | finds translations whose English source has changed since |
| `translations:update-state` | records that translations are up to date again |
| `docs:gen` | regenerates the generated parts of the documentation |

**Generated documentation.** `docs:gen` replaces only the text between the `BEGIN GENERATED` and
`END GENERATED` markers. Never edit there.

| Generator | Source | Document |
|---|---|---|
| `gen-db-schema.php` | the live database | [Database schema](../../architecture/02-database-schema.md) |
| `gen-api-reference.php` | routes and docblocks of the API controllers | [API reference](../../api/01-api-reference.md) |
| `gen-env-vars.php` | `.env`, `deploy/.env.example`, `config/` | [Environment variables](../01-environment-variables.md) |
| `gen-exception-table.php` | `ExceptionSubscriber::mapException()` | [Error handling](../../guides/02-error-handling.md) |

Descriptions that the code does not contain are in the `*.json` files in `tools/docs/`.

**Translation state.** `translations/.translation-state.yaml` stores a hash of the English text for each
translated key. That is how a stale translation is found. After updating one, record it:

```bash
composer translations:update-state -- --locale=de --domain=messages --keys=zone.add
```

The whole workflow is in [Translation guidelines](../../guides/05-translation-guidelines.md).

## Adding a command

1. Put the class into `src/Command/` with `#[AsCommand]`, or into `src/Dev/Command/` for a dev tool. Keep the
   logic in a service.
2. For a scheduled command use `LockableTrait`, make a second run harmless, and return a failure code only
   for a real failure.
3. Take the current time from `ClockInterface` when a decision depends on it.
4. Add the line to `docker/php/crontab.prod` and `docker/crontab`, and the command to this document.

## Related documents

- [Installation](../../../INSTALL.md)
- [Contributing](../../../CONTRIBUTING.md)
- [Development guide](../../architecture/03-development-guide.md)
- [DNS Zones and Records](01-dns-zones-records.md)
