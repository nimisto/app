# PowerDNS Secondary Server Installer

Automated installer for deploying PowerDNS authoritative servers that work as secondary DNS servers managed by the Nimisto panel.

## Requirements

- **Clean Linux server** (dedicated or VPS)
- **Supported OS:** Ubuntu 22.04+ LTS, Debian 11+, CentOS/RHEL 8+, AlmaLinux 8+, Rocky Linux 8+ – the platforms [repo.powerdns.com](https://repo.powerdns.com/) builds the installed release line for
- **Root access** (sudo)
- **Open ports:** 53 (TCP/UDP), API port from panel IP only (default: 8443)
- **Minimum:** 1 CPU, 512 MB RAM, 10 GB disk

## Quick Start

### 1. Copy the script to the server

```bash
scp install.sh root@your-server-ip:/root/
```

### 2. Run the installer

```bash
chmod +x install.sh
sudo ./install.sh
```

### 3. Follow the interactive prompts

The installer will ask for:

| Prompt | Description | Example |
|--------|-------------|---------|
| **Server IPv4 address** | Public IPv4 of this DNS server (auto-detected; pick from the listed addresses) | `203.0.113.10` |
| **Server IPv6 address** | Public IPv6 of this DNS server – optional, for a dual-stack nameserver (AAAA glue). Auto-detected from the server's addresses | `2001:db8::5` |
| **Panel server IPv4(s)** | IPv4(s) of Nimisto panel servers, comma-separated | `203.0.113.1` or `10.0.1.1, 10.0.2.1` |
| **Panel server IPv6(s)** | IPv6(s) of the panel servers – optional, for IPv6 AXFR/NOTIFY + API | `2001:db8::1` |
| **API port** | Port of the PowerDNS API, served over HTTPS | `8443` (default) |
| **API key** | Auto-generated or manual (min 16 chars) | `a3f7b2c9...` |
| **Firewall** | Auto-configure ufw or firewalld | Yes/No |

Before the prompts, the installer lists the global IPv4 and IPv6 addresses it
finds on the server (link-local and ULA addresses excluded) so you can pick the
public ones; the detected egress address is offered as the default.

The IPv6 prompts are optional – leave them empty for IPv4-only servers. When a
server IPv6 is given, PowerDNS listens on both stacks (`local-address=0.0.0.0,
::`); otherwise it stays IPv4-only (`local-address=0.0.0.0`) so the service still
starts on hosts with IPv6 disabled. Any panel IPv6 you enter is added to
`allow-axfr-ips` / `allow-notify-from`, the allow list of the API and the firewall.

PowerDNS has no TLS for its API, and the API key opens every zone on the server. So PowerDNS listens on `127.0.0.1:8081` only, and
an nginx of its own (`nimisto-api-tls.service`) serves the API over HTTPS on the API port, for the panel IP(s) alone. The certificate is
self-signed; the panel recognises it by the **certificate pin**, the SHA-256 of its public key, which the installer prints.

### 4. Enter connection details in the panel

After installation, the script displays connection details. Enter them at:

**`/admin/ns-servers/create`** in the Nimisto panel:

| Panel field | Value from installer |
|-------------|---------------------|
| **Name** | Any display name (e.g., "Frankfurt 1") |
| **Hostname** | NS hostname (e.g., `ns1.example.com`) |
| **IPv4 Address** | Server IPv4 shown by installer |
| **IPv6 Address** | Server IPv6 shown by installer – optional, leave empty for IPv4-only |
| **API URL** | `https://<server-ip>:8443` |
| **Certificate pin** | Certificate pin shown by installer |
| **API Key** | API key shown by installer |
| **Location** | Geographic location (e.g., "Frankfurt") |

### 5. Test the connection

Use the "Test Connection" button on the NS server page in the panel, or run from the panel server:

```bash
curl -sk --pinnedpubkey 'sha256//CERTIFICATE_PIN' -H 'X-API-Key: YOUR_API_KEY' https://SERVER_IP:8443/api/v1/servers/localhost
```

A successful response returns JSON with server info.

## What the Installer Does

1. **Detects OS** and installs appropriate packages
2. **Disables systemd-resolved** if it occupies port 53
3. **Installs MariaDB** and creates the `powerdns` database with full schema
4. **Installs PowerDNS** with the MySQL backend from the PowerDNS repository (`PDNS_SERIES` in the script, currently the 5.1 line), not the distribution's package – Ubuntu 24.04 ships 4.8.3, end of life
5. **Configures PowerDNS** as a secondary server:
   - Enables secondary mode (`secondary=yes`)
   - Allows AXFR and NOTIFY from the panel server
   - Enables the HTTP API with authentication
   - Enables DNSSEC support
6. **Puts nginx in front of the API** with a self-signed certificate; a second run keeps the key and the pin
7. **Configures firewall** (ufw or firewalld) if requested
8. **Starts and verifies** the services
9. **Saves credentials** to `/root/.nimisto-powerdns-credentials`

## Architecture

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../docs/images/secondary-nameservers-dark.svg">
  <img src="../../docs/images/secondary-nameservers.svg" alt="The panel server runs the panel and the primary PowerDNS. The panel creates zones on ns1, ns2 and ns3 over the HTTPS API; the primary sends them NOTIFY, and they fetch the zone by transfer.">
</picture>

- The **panel server** runs the primary PowerDNS instance
- **Secondary servers** (installed by this script) receive zones via AXFR
- The panel creates secondary zones on each server via the PowerDNS HTTP API
- DNS updates flow: panel -> primary PDNS -> NOTIFY -> secondaries AXFR

## Multi-Panel Setup

If you run multiple Nimisto panel instances (for example in two regions), secondary DNS servers can be shared between them. Each panel manages its own users and zones, but they can all create secondary zones on the same DNS servers.

### Installation

When running the installer, provide all panel IPs as a comma-separated list:

```
Panel server IP(s), comma-separated: 203.0.113.1, 198.51.100.5
```

This configures PowerDNS to accept API connections and AXFR from both panel servers.

### Registration

After installation, register this DNS server in **each** panel instance at `/admin/ns-servers/create` using the same connection details (API URL, certificate pin, API key, IP address).

### Zone conflict protection

The Nimisto panel automatically checks whether a zone already exists on the secondary DNS servers before creating it. If a zone was already created by another panel instance, the user will see an error message identifying the conflicting server. This prevents two panels from creating the same zone on shared DNS infrastructure.

## Post-Installation

### Credentials

Credentials are saved to `/root/.nimisto-powerdns-credentials` (readable only by root). You can view them anytime:

```bash
cat /root/.nimisto-powerdns-credentials
```

### Configuration files

On CentOS, RHEL, AlmaLinux and Rocky Linux the PowerDNS directory is `/etc/pdns` instead of `/etc/powerdns`, here and below.

| File | Purpose |
|------|---------|
| `/etc/powerdns/pdns.conf` | Main PowerDNS config |
| `/etc/powerdns/pdns.d/gmysql.conf` | MySQL backend config |
| `/etc/nginx/nimisto-api.conf` | HTTPS in front of the API, next to its `.key` and `.crt` |

### Service management

```bash
systemctl status pdns        # Check status
systemctl restart pdns       # Restart
systemctl stop pdns          # Stop
journalctl -u pdns -f        # Follow logs
```

### Updates

PowerDNS comes from its own repository, so the updates of the system include it. Update one secondary at a time.

Running a newer version of the installer again is safe as well: it keeps the zones and the certificate, writes the configuration
anew and prints a new API key, which has to be entered in the panel.

### Adding more panel servers

To allow additional panel server IPs to access the API and send AXFR, edit `/etc/powerdns/pdns.conf`:

```ini
allow-axfr-ips=PANEL_IP_1/32,PANEL_IP_2/32
allow-notify-from=PANEL_IP_1/32,PANEL_IP_2/32
```

Add an `allow PANEL_IP_2;` line to `/etc/nginx/nimisto-api.conf` and open the API port for that address in the firewall. Then restart:
`systemctl restart pdns nimisto-api-tls`

## Troubleshooting

### Port 53 is occupied

Most common cause is `systemd-resolved`. The installer can disable it automatically, or do it manually:

```bash
systemctl disable --now systemd-resolved
rm /etc/resolv.conf
echo "nameserver 8.8.8.8" > /etc/resolv.conf
systemctl restart pdns
```

### API returns 401

Verify the API key matches what is configured in the panel:

```bash
grep api-key /etc/powerdns/pdns.conf
```

### API is unreachable from the panel

1. Test locally first: `curl -H 'X-API-Key: KEY' http://127.0.0.1:8081/api/v1/servers/localhost` – if this works, PowerDNS is fine and the problem is networking between panel and server.
2. **Connection timed out** (vs *connection refused*) means a firewall is silently dropping packets, not that PowerDNS is down:
   - Check the local firewall allows the panel IP to reach the API port (`ufw status` / `firewall-cmd --list-all`).
   - **Check for an EXTERNAL firewall in your VPS/cloud provider's control panel** – the installer cannot configure it. Open TCP 8443 from the panel IP there too. This is the most common cause.
3. *Connection refused* (instant) means nothing is listening – check `systemctl status nimisto-api-tls`.
4. A `403` means that `/etc/nginx/nimisto-api.conf` has no `allow` line for the panel IP.
5. A message about the *public key* means that the pin in the panel is not the one of this server:
   `grep API_TLS_PIN /root/.nimisto-powerdns-credentials`.

### AXFR transfers fail

1. Verify `allow-axfr-ips` includes the primary server IP
2. Verify `allow-notify-from` includes the primary server IP
3. Check primary can reach this server on port 53

### PowerDNS won't start

```bash
# Check syntax
pdns_server --daemon=no --config-dir=/etc/powerdns

# Check logs
journalctl -u pdns --no-pager -n 50
```

## Security Notes

- The API port (8443) should **never** be exposed to the public internet. Only the panel server IP needs access.
- DNS port 53 must be open to the public for DNS resolution.
- The credentials file at `/root/.nimisto-powerdns-credentials` has `600` permissions (root-only). Delete it after saving credentials elsewhere if desired.
- PowerDNS version string and server ID are hidden from public queries (`version-string=anonymous`, `server-id=disabled`).
