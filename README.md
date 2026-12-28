<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/assets/images/logo-white.svg">
    <img src="public/assets/images/logo.svg" alt="Nimisto" width="271" height="68">
  </picture>
</p>

<h3 align="center">Your DNS, on your servers</h3>

<p align="center">
  An open-source control panel for PowerDNS: zones, DNSSEC, accounts with limits and a REST API.
</p>

<p align="center">
  <a href="https://nimisto.org/">Website</a> ·
  <a href="INSTALL.md">Installation</a> ·
  <a href="docs/README.md">Documentation</a> ·
  <a href="docs/api/01-api-reference.md">REST API</a>
</p>

![The records of a zone in the Nimisto panel](docs/images/panel.png)

Nimisto runs authoritative DNS on machines you control. Your team or your customers get accounts and edit their own zones in the
browser or over the API; the panel checks every change and writes it to PowerDNS. Public nameservers on other machines copy the
zones, so they go on answering while the panel is down for an update.

## Features

- **Zones and records:** primary, secondary and reverse zones, a form for each record type, import and export of zone files,
  international domain names
- **DNSSEC:** one button signs a zone and shows the DS record for the registrar; keys can be rotated
- **Accounts:** users see only their own zones; groups set limits for zones, records and API requests and switch features on or off
- **Nameservers:** a script sets up each secondary, and the panel creates the zones there and checks that the servers answer
- **Automation:** REST API with scoped keys, signed webhooks, and an API that ISPmanager can use as its DNS server
- **Security:** two-factor login, Argon2id passwords, lockout after failed logins, audit log
- **Nine languages:** Czech, English, French, German, Italian, Polish, Russian, Spanish and Turkish; the administration is in
  English and Russian

Nimisto is not a resolver, and there is no hosted version: you need a server for the panel and at least two small ones as public
nameservers.

## Installation

On a server with Ubuntu 22.04 or later, or Debian 12 or later, as root:

```bash
apt-get update && apt-get install -y git
git clone https://github.com/nimisto/app.git /opt/nimisto
cd /opt/nimisto && git checkout v1.0.0
./deploy/install.sh --image-prefix=ghcr.io/nimisto/
```

The script asks for the domain and the administrator's account, installs Docker, obtains a certificate and starts the panel
from the images of the release; without `--image-prefix` it builds them from the clone, which takes a few minutes.
[INSTALL.md](INSTALL.md) has the requirements, updates and backups, [secondary nameservers](deploy/secondary-ns/README.md) the next step.

## Clients

| Repository | What it does |
|---|---|
| [cli](https://github.com/nimisto/cli) | command line, and zones as YAML files |
| [terraform-provider-nimisto](https://github.com/nimisto/terraform-provider-nimisto) | zones and records in Terraform |
| [certbot-dns-nimisto](https://github.com/nimisto/certbot-dns-nimisto) | wildcard certificates with Certbot |
| [octodns-nimisto](https://github.com/nimisto/octodns-nimisto) | provider for octoDNS |

An [acme.sh hook](https://github.com/nimisto/cli/tree/main/dnsapi) is in the repository of the command line client.

## Contributing

Bug reports, translations and code are welcome: [CONTRIBUTING.md](CONTRIBUTING.md) explains how. Please report a vulnerability in
private, as [SECURITY.md](SECURITY.md) describes. The panel is written in PHP with Symfony, Twig, Tailwind CSS and Alpine.js; start
with the [system architecture](docs/architecture/01-system-architecture.md).

## License

Copyright 2026 [Alexey Morozov](https://github.com/morozov-alexey), who created and maintains Nimisto ([NOTICE](NOTICE)).

[Apache License 2.0](LICENSE), third-party files under [their own licences](THIRD-PARTY-NOTICES.md). Nimisto is a non-commercial
project: no paid edition, no hosted service, no paid support. It comes without warranty.
