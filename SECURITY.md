# Security

## Reporting a vulnerability

Report it privately: **Security → Report a vulnerability** in the GitHub repository. Please do not open a public issue, and do not
test against installations that are not yours.

Useful in a report: the version, the steps, the effect. You will be credited in the release notes unless you prefer otherwise.

Nimisto is a non-commercial project maintained in spare time. Reports are read and serious ones come first, but there is no
guaranteed response time and no bounty.

## Supported versions

Fixes go into the latest release. There are no parallel maintained versions.

## What to know before you let others in

**Domain ownership is not verified.** A user can add any domain that is not on the blacklist and is not on the installation yet,
whether they own it or not. That has no effect on the internet as long as the domain is delegated elsewhere. It matters when it is
delegated to your nameservers: whoever adds it first controls its answers. What limits this:

- registration is off by default, so only an administrator creates users
- a zone above or below a zone of another user is refused
- the domain blacklist keeps chosen names out

Give accounts to people you trust with this, and add your own domains before you invite others.

**The audit log can be changed by whoever controls the server.** It is an ordinary database table. If you need evidence, copy the
database dumps to a machine the panel server cannot write to.

**An administrator can act as any user.** This is deliberate and is recorded in the audit log.

## Running it safely

- Turn on the second factor for every administrator.
- Keep the HTTP API of PowerDNS private. On the panel server it is inside the Docker network; on a secondary only the panel's
  address may reach it. Its key gives full control over the zones. The installer of the secondaries sets up HTTPS: enter
  the certificate fingerprint it prints in the panel. Plain HTTP is accepted for private addresses only, for servers
  that are connected through a private network or a VPN.
- Protect `deploy/.env` and copies of it. `APP_SECRET` decrypts stored credentials.
- Give an API key only the scopes it needs, and an expiry date.
- Update Nimisto, the secondaries and the host. The secondaries are not updated by `update.sh`.
- The panel makes a few connections of its own, listed in the
  [architecture](docs/architecture/01-system-architecture.md#outgoing-connections).
