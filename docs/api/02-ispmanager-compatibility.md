# ISPmanager compatibility API

`/dnsmgr` speaks the part of the DNSmanager API that ISPmanager needs to use the panel as a secondary DNS server. It is not
a complete DNSmanager. To connect an ISPmanager, follow [ISPmanager integration](../integration/01-ispmanager-integration.md);
this document is the reference of the functions.

```text
https://api.dns.example.com/dnsmgr      dns.example.com is the domain of the panel
```

## Two modes

| | Secondary DNS | Primary zone |
|---|---|---|
| Selected by | any address in `masterip`, or `dtype=slave` | neither of them |
| Records | transferred from ISPmanager by AXFR | managed with `domain.record.*` |
| Needs | the `slave_zones` feature | – |

ISPmanager uses the first mode: it stays the master, and the panel fetches whole zones from it.

## Requests

GET or POST. The function is in `func`, parameters are in the query or in the body; the body wins. Functions that change
something need `sok=ok`, except `domain.delete`, `domain.refresh` and `domain.record.delete`.

### Authentication

Only the **integration login and secret** from **Account > Integrations** are accepted, never the email and password of the
account: this channel has no second factor. Every request is authenticated on its own, in one of these ways:

| Way | Parameters |
|---|---|
| combined | `authinfo=<login>:<secret>` |
| separate | `username=<login>&password=<secret>` |
| token | `auth=<token>`, or the cookie `nimisto_compat` |

When a request has a login and secret, they decide, and a token next to them is ignored.

Checked on every request, with a token as well:

- the account is active and **Enable ISPmanager access** is on
- the request comes from the allowed IP address, if one is set
- the user group grants the `api_access` feature; administrators are exempt

A change of these takes effect at once. A new secret ends the sessions opened with the old one.

A suspended domain can be read but not changed or deleted.

### Request budget

`/dnsmgr` and the REST API share the budget of the account. Without a valid credential, and for every `func=auth`, the
budget of the client address applies. An exhausted budget is a 429 with `Retry-After`.

## Responses

XML by default. `out=json` returns the same data as JSON; put it into the query, because authentication errors look for it
only there.

| | XML | JSON |
|---|---|---|
| Done | `<doc><ok/></doc>` | `{"doc":{"ok":true}}` |
| Data | `<doc><elem>…</elem></doc>` | `{"doc":{"elem":[…]}}` |
| Error | `<doc><error code="2" type="exists" object="domain"><msg>…</msg></error></doc>` | `{"doc":{"error":{"code":2,"type":"exists","object":"domain","message":"…"}}}` |

| Code | `type` | HTTP | Meaning |
|---|---|---|---|
| 1 | `auth` | 401 | not authenticated |
| 1 | `auth` | 403 | the account has no API access |
| 2 | `notfound`, `notexist` | 404 | the account has no such domain |
| 2 | `exists` | 409 | the domain exists, overlaps a zone of another user, or is already on a nameserver |
| 2 | `value` | 409 | limit of domains or records reached |
| 2 | `access` | 403 | secondary DNS is not enabled for the account |
| 2 | `rate_limit` | 429 | budget exhausted |
| 3 | `unknown` | 400 | unknown function |
| 4 | `missed`, `value`, `validation` | 400 | a parameter is missing or wrong |
| 5 | `internal` | 400, 5xx | the operation failed; details are in the log of the panel |

For `validation` the text is an identifier such as `record.error.name_required`. A failure the endpoint does not expect
has the object `request`, the code and type of its HTTP status in the table, and 5 `internal` with a status from 500 on.

## Functions

| `func` | Does |
|---|---|
| [`auth`](#auth) | issues a token |
| [`domain`](#domain) | lists domains |
| [`domain.edit`](#domainedit) | creates a domain, or shows one |
| [`domain.refresh`](#domainrefresh) | transfers zones again |
| [`domain.delete`](#domaindelete) | deletes a domain |
| [`domain.record`](#domainrecord) | lists records |
| [`domain.record.edit`](#domainrecordedit) | creates or changes a record |
| [`domain.record.delete`](#domainrecorddelete) | deletes a record |
| [`slaveserver`](#slaveserver) | lists nameservers |
| [`dnsparam`](#dnsparam) | shows the default nameservers |

Domain names may be sent in Unicode or in punycode. They are stored and returned in punycode.

### auth

Returns a token of 48 hexadecimal digits, valid for 24 hours, in the body and as the cookie `nimisto_compat`. The step is
optional: a client may send the login and secret with every request instead.

```xml
<doc><auth id="0123456789abcdef0123456789abcdef0123456789abcdef"/></doc>
```

JSON: `{"doc":{"auth":{"$id":"…"}}}`.

### domain

```xml
<doc>
  <elem><name>example.com</name><dtype>slave</dtype><dnssec>off</dnssec><rnum>12</rnum></elem>
</doc>
```

`rnum` is the number of records. `dnssec` is always `off`; the state of DNSSEC is not available here.

### domain.edit

| Parameter | |
|---|---|
| `name` | domain name |
| `sok` | `ok` creates the domain; without it an existing domain is shown |
| `masterip` | address to transfer the zone from; may be a list separated by commas |
| `dtype` | `slave` asks for a secondary zone without naming the master |

**The master address** is the first public address in `masterip` or in one of its aliases `master`, `masterservers`,
`masterserver`, `master_ip` and `ip`. Private and reserved addresses are skipped. When no usable address is left,
the address the request came from is used. When that is not public either, the answer is an error of the type `value` for
`masterip`.

- **A domain the account already has** returns `ok` and is not changed, not even its master address.
- **An empty `name`** with `sok=ok` returns `ok` and does nothing. ISPmanager sends such a call at the end of a
  synchronisation.
- **A `masterip` with only private addresses** still asks for a secondary zone, see the master address above.
- New zones get the first nameserver group available to the account.

### domain.refresh

| Parameter | |
|---|---|
| `elid` | domain name, or a list separated by commas; `name` works too |
| `masterip` | optional, for a domain that does not exist yet; the aliases above work |

Fetches slave zones from their master now, without waiting for the refresh interval of the SOA. A master zone is left
alone.

**A domain the account does not have is created as a slave zone first**, with the rules of `domain.edit`. ISPmanager calls
`domain.refresh` for domains it had before the panel was connected, without naming its own address, so the address the
request came from is taken as the master. If that address is not public, the answer is `notexist`, and the log of the panel
shows the address it saw. Usually a reverse proxy hides the real one: set `SYMFONY_TRUSTED_PROXIES`, see
[environment variables](../references/01-environment-variables.md).

A list is processed in order and stops at the first error.

### domain.delete

`elid` is the domain name. Deletes the zone from the panel and from the nameservers.

### domain.record

`elid` is the domain name.

```xml
<doc>
  <elem>
    <rkey>…</rkey><name>example.com.</name><type>MX</type><ttl>3600</ttl>
    <value>10 mail.example.com.</value><prio>10</prio>
  </elem>
</doc>
```

`value` is the complete content, `prio` is filled for MX and SRV. `rkey` identifies the record. It is computed from name,
type and content, so **it changes when the record changes**: read the list again after an edit.

### domain.record.edit

| Parameter | |
|---|---|
| `elid`, `sok` | domain name, `ok` |
| `rkey` | the record to change; without it a new one is created |
| `name` | name of the record, `@` by default |
| `type` | A, AAAA, CNAME, MX, TXT, NS, SRV, CAA, PTR, ALIAS, DNAME, DS, TLSA |
| `ttl` | seconds, 3600 by default |
| `value` | the value; more parameters by type below |

| Type | Parameters |
|---|---|
| A, AAAA | `ip`, or `value` |
| MX | `value` is the host, `priority` (10) |
| SRV | `value` is the target, `priority`, `weight`, `port` |
| CAA | `flag`, `tag` (`issue`), `caa_value` or `value` |
| DS | `ds_keytag`, `ds_algorithm`, `ds_digesttype`, `ds_digest` or `value` |
| TLSA | `usage`, `selector`, `matching_type`, `value` |

An edit sends the complete record: a parameter left out gets its default, not the old value. NS records of the domain itself
belong to the nameserver group, only an administrator can change them.

### domain.record.delete

`elid` is the domain name, `rkey` the record.

### slaveserver

Returns `name` and `ip` of every active nameserver of the panel, in all groups.

### dnsparam

Returns `ns1`, `ns2` and so on, the names of the servers in the first active nameserver group, and `email`, which is
`admin@` with the domain of the account's email address. Read only. The group is the first one of the whole panel, also when
the account may not use it.

## Not implemented

Users, DNSSEC, the blacklist, problems and plugins of DNSmanager. Use the [REST API](01-api-reference.md) for DNSSEC.

The code is described in [API](../references/code/04-api.md).
