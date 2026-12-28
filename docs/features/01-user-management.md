# User Management

Who can use the panel, what they may do, and how accounts are protected.

## Roles

| | Administrator | User |
|---|---|---|
| Zones and records | all | own only |
| Users, groups, nameservers, system settings | yes | no |
| Activity log | all users | own only |
| Limits | none | set by the user group |
| API keys, webhooks, ISPmanager access | yes | if the group allows it |

The role is chosen when the account is created and cannot be changed later. An administrator can also log in as
a user from the user list, for example to look into a problem; the start and the end are recorded in the
activity log.

## Creating users

**Self-registration is off by default.** An administrator creates users under **Users** in the panel; such an
account is active at once. On the command line:

```bash
docker compose exec php php bin/console app:user:create --email=anna@example.com --name="Anna" --role=user --password=-
```

`--password=-` reads the password from standard input, which keeps it out of the process list. Run
the command in the `deploy` directory, see [INSTALL.md](../../INSTALL.md). A user created this way joins the
default group, an administrator none.

To let visitors register themselves, turn on **Registration enabled** under **System Settings → Accounts**.
**Require email verification** is on by default: a new user gets a link valid for 24 hours and cannot use the
panel before opening it. This needs working email settings.

Before you turn registration on, set the limits of the default group: new users join it. A registration link can
name another group (`/register?group=<slug>`) if that group has **Visitors may join by link** switched on. Every
visitor can use such a link, so do not treat the slug as a secret. A link to any other group leads to the default one.

## Groups, limits and features

Every user can belong to one group, and the group decides what its members may do.

| Limit | Meaning |
|---|---|
| Max zones | how many zones a user may have |
| Max records | how many records, in all zones together |
| API requests per minute | how many requests the user may send to the APIs |

An empty field means unlimited. A user without a group is not limited.

| Feature | Without it |
|---|---|
| DNSSEC | the user cannot turn DNSSEC on; turning it off stays possible |
| Secondary zones | the user cannot create secondary zones |
| API access and webhooks | no REST API, no new API keys or webhooks, no ISPmanager access |
| Custom NS aliases | the user cannot set up own nameserver names |

A lower limit does not delete anything: existing zones and records stay, but new ones are refused. A new
installation has one group, **Default**, without limits.

A group with members cannot be deactivated or deleted. The default group cannot be deleted.

## Account status

| Status | Meaning |
|---|---|
| pending | registered, email not verified yet; no access to the panel pages |
| active | normal use |
| suspended | no login, no API; see below |
| deleted | removed; see below |

**Suspending** a user blocks the panel and the API immediately. The nameservers keep answering for the zones for
7 days by default, so there is time to solve the problem. After that the DNS data is removed, and then the zones in the
panel. Both periods are under **System Settings → Accounts**; the second one is 0 days by default. Resume the
user before the first period ends to keep the zones intact.

**Deleting** a user removes their zones, API keys and 2FA data at once and cannot be undone. The account record
stays, with the name and the original email address, and so do the activity log entries. The address can be used
for a new account. Users can delete their own account under **Account → Security**; administrators cannot.

## Passwords

A password needs at least 10 characters, with a lowercase letter, an uppercase letter, a digit and a special
character. Common passwords are refused. Passwords are stored as Argon2id hashes.

After 5 failed logins within 15 minutes the account is locked for everyone, whatever address they come from, and
the owner gets a notification. Wait 15 minutes without trying: each new attempt extends the lock.

### Breached-password check

When a password is set, the panel checks whether it is known from a data breach. This applies to registration,
password reset, password change and passwords set by an administrator.

- **Where the request goes:** from your server to `https://api.pwnedpasswords.com`, the Have I Been Pwned
  service.
- **What is sent:** the first five characters of the SHA-1 hash of the password. The service returns all known
  hashes with this beginning, and your server compares them itself. The password, its full hash, the email and
  the user name are not sent.
- **How to turn it off:** **System Settings → Accounts → Check passwords against known breaches** (the setting
  `security.breached_password_check`). It is on by default. When it is off, no request is sent.
- **When the service is unreachable:** the password is accepted. The other password rules still apply.

### Forgotten password

**Forgot password?** on the login page sends a link that is valid for 1 hour and works once. The page shows the
same message whether or not the address has an account. Suspended and deleted accounts get no link. An
administrator can also set a new password for a user.

Changing a password logs the user out on all devices. API keys and the ISPmanager secret keep working; revoke
them separately if they may be known to someone else.

## Two-factor authentication

Each user can turn on 2FA under **Account → Security**: scan the QR code with an authenticator app and confirm
one code. The panel then shows eight recovery codes, each valid once, for the case that the phone is lost. Save
them: they are not shown again, but you can create a new set.

At login the panel asks for the password first and then for a code. Turning 2FA off and creating new recovery codes need the current password.
If a user has lost the phone and the recovery codes, an administrator can reset 2FA on the user's page.

2FA protects the login to the panel. API keys and ISPmanager access work without a second factor, so give a key
only the scopes it needs, and turn on ISPmanager access only where it is used.

## Own settings

- **Profile:** name, language and timezone. The email can only be changed by an administrator.
- **Security:** password, 2FA, deleting the account.
- **API keys:** see the [API reference](../api/01-api-reference.md).
- **Webhooks:** see [Webhooks](06-webhooks.md).
- **Integrations:** see [ISPmanager integration](../integration/01-ispmanager-integration.md).
- **Activity:** what was done in the account, when and from which address.

For developers: [Auth and Security](../references/code/02-auth-security.md),
[Users and Account](../references/code/03-users-account.md).
