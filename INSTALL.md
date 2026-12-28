# Installing Nimisto

The panel, its database, Redis and an authoritative PowerDNS run as Docker containers on one server. Two or
more [secondary nameservers](deploy/secondary-ns/README.md) on other servers serve the zones to the public.

## Requirements

- Ubuntu 22.04 or later, or Debian 12 or later; root access
- 2 CPU cores, 2 GB of memory (4 GB recommended), 20 GB of disk
- A public address with 53/tcp, 53/udp, 80/tcp and 443/tcp open, **also in the firewall of your
  provider**: the installer can only open them on the host. 53/tcp is not optional, zone transfers to the
  secondaries use it
- A domain name for the panel, for example `dns.example.com`, with A records for it and for `api.` and
  `get.` below it. They may follow later, see [Installing before DNS is ready](#installing-before-dns-is-ready)

## Install

```bash
apt-get update && apt-get install -y git
git clone https://github.com/nimisto/app.git /opt/nimisto
cd /opt/nimisto && git checkout v1.0.0
./deploy/install.sh
```

The script asks for the domain, the administrator's email and password and, if you want, SMTP. It then

1. prepares the host, unless `--skip-prep` is given: installs Docker, certbot, ufw and jq, frees port 53 from
   `systemd-resolved`, lets Docker publish IPv6 ports and offers firewall rules
2. generates every secret and writes `deploy/.env`, readable by root only
3. obtains a Let's Encrypt certificate and schedules its renewal
4. builds the images from the clone, or pulls them when `--image-prefix` names a registry.
   Every release also has ready images: `--image-prefix=ghcr.io/nimisto/`, with the slash
5. starts the containers, waits until the database is migrated, and creates the administrator

It refuses to run when `deploy/.env` exists. Removing that file loses the passwords of the existing database.

Unattended:

```bash
read -rs NIMISTO_ADMIN_PASSWORD && export NIMISTO_ADMIN_PASSWORD
./deploy/install.sh --yes --domain=dns.example.com --email=admin@example.com
```

Without the variable a generated password is printed at the end. `NIMISTO_SMTP_PASS` is the same for SMTP. The options
`--password` and `--smtp-pass` exist too, but a command line is visible to every account of the server. `./deploy/install.sh --help` lists every option.

Everything an installation changes lives in `deploy/`, ignored by git: `.env`, `compose.override.yml`,
`certs/`, `artifacts/`, `logs/`, `backups/`. Do not edit tracked files: `update.sh` refuses a changed clone.
The commands below are run in `/opt/nimisto/deploy`.

### Installing before DNS is ready

When the domain does not point at the server yet, the installer uses a self-signed certificate and the
server's address: the panel answers on `https://<address>/`, with a browser warning. Once the records for
the domain, `api.` and `get.` resolve to the server, run

```bash
./enable-ssl.sh
```

It checks the records, obtains the certificate, sets `APP_URL` to the domain and schedules the renewal.
`--force` skips the check of the records.

### Your own certificate or a reverse proxy

`install.sh --no-ssl` leaves certificates to you: put `fullchain.pem` and `privkey.pem` into `certs/` and run
`docker compose restart nginx`. Behind a reverse proxy also set `SYMFONY_TRUSTED_PROXIES` in `.env`, then run
`docker compose up -d`.

## First steps in the panel

1. Log in as the administrator and set up a second factor.
2. Set up at least two [secondary nameservers](deploy/secondary-ns/README.md). Add each one under **NS Servers**.
3. Create a group under **NS Groups**, with the public address of this server as the primary server. Save it, open it again and
   select the nameservers. Every zone belongs to a group and is served by its nameservers.
4. Give the names of the nameservers, for example `ns1.example.com`, an A record (and AAAA) where that domain is managed. When a
   nameserver is named inside a domain it serves itself, the registrar needs its address too, as a glue record.
5. Create users, or switch self-registration on; it is off by default.

## Update

Read the release notes, then, inside `tmux` or `screen`:

```bash
./update.sh v1.2.0
```

The script checks out the tag and gets the images while the site still runs, then shows the maintenance
page, dumps the database into `backups/`, recreates the containers and judges the start. A slow migration is not a failure; a container that
restarts is, and so is an application that its workers cannot read. When the new version does not start, the previous one is started again by itself.

| Exit status | Meaning |
|---|---|
| `0` | the new version runs |
| `3` | php is still starting after 30 minutes. It is left running with maintenance mode on; the message says how to go on |
| `4` | the update and the automatic rollback both failed; maintenance mode stays on |
| other | the update failed and the previous version runs |

Everything printed also goes to `backups/update-<time>.log`. `--no-backup` skips the dump.

**Going back by hand:** `./update.sh --rollback` returns to the version before the last update and asks
whether to restore the panel database from the dump made before it. A restore loses everything written to the
panel since. An automatic rollback never restores the database, it says how.

## Backups

`update.sh` only makes a dump before an update. For daily dumps add to root's crontab:

```cron
0 2 * * * umask 077; cd /opt/nimisto/deploy && MYSQL_PWD=$(grep -m1 '^MYSQL_ROOT_PASSWORD=' .env | cut -d= -f2-) docker exec -e MYSQL_PWD nimisto_mysql mysqldump -uroot --all-databases --single-transaction | gzip > backups/nimisto-db-$(date +\%Y\%m\%d).sql.gz
0 3 * * * find /opt/nimisto/deploy/backups -name 'nimisto-db-*.sql.gz' -mtime +30 -delete
```

Copy the dumps **and `.env`** to another machine: `APP_SECRET` in it decrypts stored credentials.

## Separate addresses for DNS and the panel

By default both answer on every address of the host. To pin them, on a server with several addresses:

```bash
./configure-network.sh                                       # asks
./configure-network.sh --dns-ipv4 203.0.113.10 --panel-ipv4 203.0.113.9 --yes
./configure-network.sh --reset                               # back to all addresses
```

`--dns-ipv6` and `--panel-ipv6` do the same for IPv6, and `install.sh` takes the same options. The script
writes `compose.override.yml` and recreates the containers; updates keep it. Afterwards open 53/tcp and 53/udp
on the new address and change the panel's address on the secondaries.

## CLI downloads

`https://get.<domain>/cli` installs the command line client from your own server. It has nothing to hand out
until you mirror a release:

```bash
CLI_REPO=<owner>/<name> ./sync-cli-artifacts.sh v1.0.0
```

## Operations

```bash
docker compose ps
docker compose logs -f php
docker compose exec php php bin/console app:dns:health-check
docker compose exec php php bin/console app:user:create --email=... --password=- --role=admin   # reads it from the terminal
ls logs/                                   # application log and mail log, one file a day
```

### Certificate renewal

`certbot renew` runs from cron. Hooks in `/etc/letsencrypt/renewal-hooks/` stop nginx for the challenge, copy the
new certificate into `certs/` and start nginx again. Rehearse it once after the installation; the panel is down
for the duration, up to a few minutes:

```bash
certbot renew --dry-run --run-deploy-hooks
```

### Troubleshooting

- **Port 53 is in use:** `ss -tulnp | grep :53` names the program; stop it, or pin DNS to another address
- **Let's Encrypt fails:** the records do not resolve to this server yet, port 80 is closed at the provider,
  or a rate limit is reached. Run `./enable-ssl.sh` again after the cause is gone
- **php restarts:** `docker compose logs php` shows the failing step of its start
