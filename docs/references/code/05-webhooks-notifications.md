# Webhooks and notifications

How the panel reports that something happened. Four independent channels:

| Channel | Service | For |
|---|---|---|
| webhooks | `WebhookService`, `WebhookDeliveryService` | programs of the user |
| notifications in the panel | `NotificationService` | users and administrators |
| email | `EmailService` | users and the alert address |
| audit log | `AuditLogService` | tracing who did what |

What a receiver of webhooks has to know is in [Webhooks](../../features/06-webhooks.md). Columns are in the
[database schema](../../architecture/02-database-schema.md).

## Webhooks

The work is split in two, so that a slow endpoint never delays a change in DNS:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../images/webhook-delivery-dark.svg">
  <img src="../../images/webhook-delivery.svg" alt="A service reports an event to WebhookService, which writes a row to webhook_deliveries with the status pending. Every minute app:webhooks:deliver lets WebhookDeliveryService sign and send the rows and record the result.">
</picture>

| Entry point | Code |
|---|---|
| `/settings/webhooks` | `Settings\WebhookController` |
| `/api/v1/webhooks` | `Api\V1\WebhookController` |
| `app:webhooks:deliver` | `WebhookDeliverCommand`, 50 deliveries a run (`--batch-size`, up to 500) |
| `app:webhooks:cleanup` | `WebhookCleanupCommand`, daily, deletes finished deliveries older than 30 days (`--days`) |

Both commands hold a lock, so runs do not overlap.

### Events

`WebhookService::AVAILABLE_EVENTS` is the list. `dispatch()` ignores an unknown event and a user without a matching active
webhook. Where the events come from:

| Event | Emitted by |
|---|---|
| `zone.created` | `ZoneService::create()`, `createSlaveZone()` |
| `zone.updated` | `ZoneService::changeNsGroup()` |
| `zone.deleted` | `ZoneService::delete()` |
| `record.created`, `record.updated`, `record.deleted` | `RecordService::createRecord()`, `updateRecord()`, `deleteRecord()`, `deleteRecords()` |
| `dnssec.enabled`, `dnssec.disabled` | `DnssecService::enableDnssec()`, `disableDnssec()` |
| `zone.health.problem`, `zone.health.resolved` | `DnsHealthService::checkZone()` |

- `zone.updated` is generic. Its `changes` map names what changed, so another kind of change needs no new event.
- The health events fire when a problem appears or goes away, not on every check while it lasts.
- `dispatch()` turns the row id of the zone into its public id.
- These paths emit nothing: the records copied by `cloneZone()`, and zones removed by the zone lifecycle.

### Secret and signature

The timestamp and the body are signed with HMAC-SHA256 (`WebhookDeliveryService::generateSignature()`). The secret is stored
encrypted by `CredentialEncryptionService` and not hashed, because the signature needs the original value. It is shown only when it is
created or regenerated.

### Result of a delivery

- The worker takes the accounts in turn. After a delivery of 3 seconds or more the rest of that account waits for the next run.
- An attempt is counted before it is sent, lasts 10 seconds at most and goes to the address that was checked.
- Any 2xx is a success and sets `failure_count` of the webhook to zero. The first 1024 bytes of the answer are read and kept.
- Otherwise the next attempt follows `RETRY_DELAYS`, until `max_attempts` of the delivery is reached. Then it is `failed`
  and `failure_count` grows by one.
- At `AUTO_DISABLE_THRESHOLD` the webhook is switched off and its owner notified.
- Two failures are final at once, without a retry and without counting: the secret cannot be decrypted, or the host
  resolves to a private address.
- Deliveries of a webhook that is switched off become `cancelled`. Deleting a webhook deletes its deliveries.

`WebhookService::toggleWebhook()` resets `failure_count` when it switches a webhook on. `updateWebhook()`, which the API
uses, does the same.

### Protection against internal targets

`WebhookService::isPrivateHost()` refuses private and reserved addresses, names such as `*.local` and `*.internal`, and
hosts that do not resolve. It runs when a webhook is created or changed
(`validateTarget()`). `WebhookDeliveryService` has its own copy and checks again
before every delivery, since the DNS answer may have changed. Change both together.
The HTTP client of the delivery service (`app.http_client.public_only`) refuses private networks once more when it connects,
and redirects are not followed.

Both resolve names through `App\Service\Dns\DnsResolver`, which tests replace to stay offline.

### Access

Creating a webhook in the panel needs the `api_access` feature; administrators are exempt. The list and the other actions
stay open, so an account that lost the feature can still remove its webhooks. The API as a whole needs the feature, see
[API](04-api.md). A user can have 10 webhooks (`MAX_WEBHOOKS_PER_USER`).

## Notifications in the panel

`NotificationService::notify()` writes one row for a user, `notifyAdmins()` one for every active administrator.

**The text is stored ready to show.** The caller translates the title and the message; the page only prints them. A
notification in the wrong language is therefore fixed where it is written, not where it is read. The keys
`notification.admin.*` exist in English and Russian only.

`Settings\NotificationController` (`/settings/notifications`) lists them and marks them as read, always for the current
user only. The unread counter of the menu comes from `Twig\NotificationExtension`.

## Email

`EmailService` has one method per message, a template in `templates/emails/` and texts in the translation domain `emails`.

| Method | Sent when |
|---|---|
| `sendVerificationEmail()`, `sendWelcomeEmail()` | registration, and after the address is confirmed |
| `sendPasswordResetEmail()` | a password reset is requested |
| `sendAccountSuspended()`, `sendAccountReactivated()` | an administrator suspends or resumes an account |
| `sendZonesRemovedNotice()` | the zone lifecycle takes zones off the nameservers |
| `sendNsServerHealthAlert()` | a nameserver stops answering |
| `sendSystemAlert()` | a general alert, used by the DNS health check |

- **Language:** users get their own language, alerts the primary language of the panel (`system.primary_language`).
- **Address of alerts:** `alerts.email`, then `site.support_email` (`resolveAlertEmail()`). With neither, the two alert
  methods throw a `RuntimeException`.
- **Transport:** with `mailer.host` set in the system settings, the SMTP server configured there (`mailer.*`). Otherwise
  `MAILER_DSN`. The sender is `mailer.from_address`, then `MAIL_FROM`.
- `mailer.verify_peer` set to `0` turns the certificate check off, for a mail server with a self-signed certificate.
- **Development:** mail through the framework transport is also saved to `var/dev_mailbox/`. With `mailer.host` set, mail
  is really sent and not saved.

### Send log

Every message leaves through the private method `send()`. It writes one line per attempt to the log channel `mail`:
`Email sent`, or `Email not sent` with the error, which is then thrown again. The line has the recipient, the subject and
the Message-ID. The same Message-ID is in the headers of the message, so one value finds it in the panel, on the mail
server and at the recipient.

In production the channel is written to `var/log/mail.log`, one file a day, 30 files. The other logs exclude it, because it
contains addresses. A failure to write the log never fails a message that was sent. An error in a template happens before
`send()` and leaves no line.

## Audit log

`AuditLogService::logAction()` records an action and takes the user, the IP and the user agent from the request. `log()`
takes them as arguments. Nothing in the application deletes entries.

## Event subscribers

The order matters: a higher number runs first, and the firewall runs at 8 on `kernel.request`.

| Subscriber | Event and priority | Does |
|---|---|---|
| `MaintenanceSubscriber` | request 512 | 503 page in maintenance mode; `/admin`, `/login`, `/2fa`, `/api/` and `/dnsmgr` stay open |
| `ApiCorsSubscriber` | request 250, response 0 | CORS for `/api/**` |
| `LocaleSubscriber` | request 20 | language of the request |
| `ApiRateLimitSubscriber` | request 10, response -10 | request budget and its headers |
| `TwoFactorSubscriber` | request 7 | sends a session without the second factor to the verification page |
| `EmailVerificationRequiredSubscriber` | request 6 | holds accounts with an unconfirmed address |
| `AccountStatusSubscriber` | request -10 | ends the session of a suspended or deleted account |
| `ApiRequestLoggingSubscriber` | request -100, terminate 0 | writes the API request log |
| `ApiFeatureAccessSubscriber` | controller 0 | `api_access` on `/api/v1` |
| `AjaxExceptionSubscriber` | exception 1 | JSON errors for scripts of the panel |
| `ExceptionSubscriber` | exception 0 | JSON errors for `/api/**` and `/dnsmgr` |
| `HtmlErrorSubscriber` | exception -2 | error pages, not in debug mode |
| `SecurityHeadersSubscriber` | response 0 | security headers and the content security policy |
| `LoginSecuritySubscriber` | check passport 512, login success and failure | lockout by email address, login audit |
| `SwitchUserSubscriber` | switch user | audit of impersonation |

The three exception subscribers divide the paths between them and do not overlap.

## Where to change what

| Change | Place |
|---|---|
| a new webhook event | `WebhookService::AVAILABLE_EVENTS`, a `dispatch()` call in the service that makes the change, the [event list](../../features/06-webhooks.md) |
| retries, timeout, switching off | the constants of `WebhookDeliveryService` |
| a new email | a method of `EmailService`, a template, keys in `emails` |
| a new notification | `NotificationService::notify()` with translated text |

See also [Translations](../../guides/05-translation-guidelines.md), [Commands](08-commands-dev.md) and
[Authentication and security](02-auth-security.md).
