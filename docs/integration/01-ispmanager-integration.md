# ISPmanager integration

Your nameservers can serve the domains of an ISPmanager server. ISPmanager stays the **primary**: you go on editing DNS
there. The panel is the **secondary**: it fetches each zone by zone transfer (AXFR) and its nameservers answer for it.
ISPmanager connects as if the panel were a DNSmanager.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/ispmanager-dark.svg">
  <img src="../images/ispmanager.svg" alt="ISPmanager asks the panel to add a domain or fetch it again. The nameserver of the panel gets the zone from ISPmanager by zone transfer and passes it to the other nameservers of the group.">
</picture>

In the examples `dns.example.com` is the domain of your panel.

## Before you start

On the panel, an administrator checks that

- `api.dns.example.com` resolves to the panel and its certificate is valid, see [installation](../../INSTALL.md). The
  integration does not work while the panel is reached by its IP address only
- a [nameserver group](../references/code/06-admin.md) exists and is available to the user
- the user group of the account grants **API access and webhooks** and **Secondary zones**, and its limit of domains is high enough, see
  [user management](../features/01-user-management.md)

The ISPmanager server needs a public address. The panel does not transfer zones from private ones.

Use a separate panel account for each ISPmanager server. An account has only one integration login, and you can see which
domains came from where.

## 1. Create the integration login

In the panel, open **Account > Integrations**:

1. Press **Generate secret** and copy the secret. It is shown once. The integration login appears with it and stays the same
   when you make a new secret later.
2. Turn on **Enable ISPmanager access**. It is off by default.
3. Optionally enter the address of the ISPmanager server as the **allowed IP address**.
4. Save.

The page also shows the **endpoint URL** and the **AXFR source addresses**. You need both below.

## 2. Allow the zone transfer

The panel fetches the zones from the AXFR source addresses. Your primary has to allow them, otherwise the domains appear in
the panel but **stay empty**. The other nameservers copy the zones inside the panel and need no access to your server.

For BIND, in the `options` block of `named.conf` or in the single zones:

```text
allow-transfer { 192.0.2.10; 2001:db8::10; };
also-notify    { 192.0.2.10; };
```

Put in the addresses from the page, IPv4 **and** IPv6 if both are listed. If you already have an `allow-transfer` list, add
to it. `also-notify` tells the panel about a change at once. Then run `rndc reload`.

Port 53/tcp of the ISPmanager server must be reachable from these addresses.

## 3. Connect ISPmanager

In ISPmanager, as an administrator, add a secondary name server in the section for domain names. The names of the fields
differ a little between versions:

| Field | Value |
|---|---|
| Type of control panel | DNSmanager |
| URL | the endpoint URL, `https://api.dns.example.com/dnsmgr` |
| Username | the integration login, **not** your email |
| Password | the integration secret |
| Synchronize | on |

New domains now appear in the panel by themselves. For domains that existed before, start the transfer to DNSmanager in
ISPmanager; the panel creates the missing zones.

ISPmanager may test the connection by creating a domain with a name like `check….ispmanager`. If one stays in the panel, you
can delete it.

## 4. Change the nameservers of the domains

Check first that a nameserver of the panel answers:

```bash
dig @ns1.example.net example.com SOA
```

Then enter the nameservers of the group at the registrar of each domain. Zones created by ISPmanager use the first group
available to the account. Put the same names into the NS records in ISPmanager: the panel takes a secondary zone as it is
and does not change its records.

## What happens later

| In ISPmanager | In the panel |
|---|---|
| a domain is created | a secondary zone is created and fetched |
| records are changed | the zone is fetched again |
| a domain is deleted | the zone is deleted |

Records of these zones are edited in ISPmanager only, and DNSSEC cannot be switched on for them in the panel.

**If the address of the ISPmanager server changes**, the existing zones keep the old one. Delete them in the panel and
transfer the domains again.

## Problems

### ISPmanager cannot connect

- Is **Enable ISPmanager access** on, and did you save?
- Did you enter the integration login and secret, not the email and password of the account?
- Does the ISPmanager server connect from the allowed IP address? It may use IPv6.
- "API access is not enabled for this account": the user group has to grant it.
- Is the account active?
- After many failed attempts from one address, the panel refuses even the right secret for up to 15 minutes.

To test without ISPmanager:

```bash
curl --data-urlencode 'authinfo=<login>:<secret>' 'https://api.dns.example.com/dnsmgr?func=domain'
```

A list, even an empty one, means that the address and the credentials are right.

### ISPmanager cannot edit or delete the connection

The username contains an `@`, because an email address was entered. ISPmanager builds the id of the server from the login and
the URL with an `@` between them. Add the server again with the integration login.

### A domain does not appear in the panel

- "Secondary (slave) DNS is not enabled for this account": the user group has to grant it.
- The account reached its limit of domains.
- The domain, or one above or below it, belongs to another user of the panel, or it is on the blacklist.
- "Domain not found" on a transfer: the panel does not see the public address of your server. Usually it runs behind a
  reverse proxy and `SYMFONY_TRUSTED_PROXIES` is not set.

### A domain is there but has no records

The page of the zone shows **Zone transfer not received** and the addresses to allow. Your primary refuses the transfer:

1. Repeat [step 2](#2-allow-the-zone-transfer) and check the firewall for 53/tcp.
2. On the page of the zone choose **Actions > Retransfer**.

### Records are out of date

Choose **Retransfer** on the page of the zone. If that helps, the panel does not learn about changes: add `also-notify` on
the primary. Without a message from ISPmanager or a NOTIFY, the zone is fetched only after the refresh interval of its SOA
record.

## Security

- The secret is stored as a hash. If it may have leaked, generate a new one; the old one stops working at once. Tokens
  issued before stay valid for up to 24 hours, so also turn the access off for that time or set the allowed IP address.
- Set the allowed IP address when the ISPmanager server has a fixed one.

All functions and error codes are in the [ISPmanager compatibility API](../api/02-ispmanager-compatibility.md).
