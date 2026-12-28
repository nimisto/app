# Webhooks

A webhook sends an HTTP POST request to your address when something changes in your zones. Use it to start a deployment, to
write to a chat, or to feed Zapier, n8n or Make: paste the address their webhook trigger gives you.

## Create a webhook

1. Open **Account > Webhooks** and create a webhook.
2. Enter the address and choose the events.
3. Copy the secret. It is shown once. You need it to [check the signature](#check-the-signature).
4. Open the webhook and send a test event. It arrives within about a minute.

Rules for the address:

- It must be reachable from the internet. Private addresses, `localhost`, names such as `*.local` and `*.internal`, and
  names that do not resolve are refused, when you create the webhook and again before every delivery.
- Use `https://`. With `http://` the data travels unencrypted.
- Give the final address, not one that redirects.

An account can have 10 webhooks. Creating one needs API access, which an administrator grants through the user group.

The page of a webhook shows its latest deliveries with the status and the HTTP code. There you can also switch it off, make
a new secret or delete it. The same is possible through the [API](../api/01-api-reference.md), except for a new secret.

## Events

| Event | When | `data` |
|---|---|---|
| `zone.created` | a zone was created | `zone` |
| `zone.updated` | a zone moved to another nameserver group | `zone`, `changes` |
| `zone.deleted` | a zone was deleted | `zone` |
| `record.created` | a record was added | `zone`, `record` |
| `record.updated` | a record was changed; `record` has the new values | `zone`, `record` |
| `record.deleted` | a record was deleted | `zone`, `record` |
| `dnssec.enabled`, `dnssec.disabled` | DNSSEC was switched on or off | `zone` |
| `zone.health.problem` | a check found new problems | `zone`, `problems_found` |
| `zone.health.resolved` | problems are gone | `zone`, `problems_resolved` |
| `test` | you sent a test event | `message` |

- `zone` has the `name` of the zone and its `id`, the same one as in the [API](../api/01-api-reference.md).
- `zone.updated` lists only what changed: `{"ns_group": {"from": "europe", "to": "global"}}`, with the slugs of the groups.
  More keys may follow, so ignore those you do not know.
- The health events arrive once, when a problem appears or goes away. The number says how many problems changed.
- `record.deleted` always has a `ttl` of `0`.
- **No event is sent** for the records of a cloned zone, only `zone.created`, and when the zones of a suspended account are
  removed. If you keep a copy of the zones, compare it with the API from time to
  time.

## Request

```http
POST /your/path HTTP/1.1
Content-Type: application/json
User-Agent: Nimisto-Webhook/1.0
X-Nimisto-Event: record.created
X-Nimisto-Delivery: 1024
X-Nimisto-Timestamp: 1767225600
X-Nimisto-Signature: sha256=<64 hex digits>
```

```json
{
  "id": "evt_a1b2c3d4e5f6",
  "type": "record.created",
  "created_at": "2026-01-01T00:00:00+00:00",
  "data": {
    "zone": { "id": "Xk3vQ9Lm", "name": "example.com" },
    "record": { "type": "A", "name": "www.example.com.", "content": "192.0.2.10", "ttl": 3600 }
  }
}
```

| Header | Meaning |
|---|---|
| `X-Nimisto-Event` | the event, the same as `type` |
| `X-Nimisto-Delivery` | number of the delivery, the same in every retry |
| `X-Nimisto-Timestamp` | Unix time of this attempt |
| `X-Nimisto-Signature` | signature of the timestamp and the body |

## Check the signature

The signature is an HMAC-SHA256 with the secret as the key, over the value of `X-Nimisto-Timestamp`, a dot and the request
body. Use the raw bytes you received, before parsing the JSON, compare in constant time and refuse an old timestamp:

```python
import hashlib
import hmac
import time


def is_genuine(body: bytes, timestamp: str, signature: str, secret: str) -> bool:
    signed = timestamp.encode() + b"." + body
    expected = "sha256=" + hmac.new(secret.encode(), signed, hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, signature) and abs(time.time() - int(timestamp)) < 300
```

Every attempt has a new timestamp and a new signature, so a retry passes this check too. A request repeated within the five
minutes also passes: remember the `id` of the events you handled.

## Answer and retries

Answer with any 2xx status within 10 seconds and do the real work afterwards. Every other answer, and no answer, counts as a
failure and is tried again:

| Attempt | After the previous one |
|---|---|
| 1 | – |
| 2 | 1 minute |
| 3 | 5 minutes |
| 4 | 30 minutes |
| 5 | 2 hours |
| 6 | 24 hours |

Deliveries go out once a minute, so an attempt can be a little later than the table says. After the sixth attempt the
delivery is `failed`. A name that resolves to a private address, or does not resolve at
that moment, fails at once, without retries.

- **The same event can arrive twice**, for example when your answer was lost. Use `id` to recognise it.
- **The order is not guaranteed**: a retry can arrive after a later event.

After 10 failed deliveries in a row the webhook is switched off and you get a notification in the panel. Repair the
receiver, then activate the webhook on its page. Events that happen while it is off are not sent later.

| Status in the log | Meaning |
|---|---|
| `pending` | waiting for the first or the next attempt |
| `delivered` | your endpoint answered with 2xx |
| `failed` | given up |
| `cancelled` | the webhook was off when the delivery was due |

The log keeps finished deliveries for 30 days.

## For administrators

Deliveries are sent by the cron job `app:webhooks:deliver`, every minute. If webhooks stay `pending`, check that cron runs.
The code is described in [Webhooks and notifications](../references/code/05-webhooks-notifications.md).
