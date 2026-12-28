# Auth and Security

How a request becomes an authenticated user, and how accounts, sessions and secrets are protected.
Account management is in [Users and Account](03-users-account.md), the user-facing side in
[User Management](../../features/01-user-management.md), the tables in the
[database schema](../../architecture/02-database-schema.md).

## The identity

`App\Entity\User` is the object every firewall returns. It is an immutable read model built from a `users` row
by `User::fromArray()`; all writes go through `UserRepository`.

- The login identifier is the email.
- Everyone has `ROLE_USER`. `ROLE_ADMIN` is added when the `role` column is `admin`.
- `User::BLOCKED_AUTH_STATUSES` (`cancelled`, `suspended`, `deleted`) decides who may not log in. Every login
  path uses this list, so change the rule only there.
- `pending` is not blocked. Such a user can log in, and `EmailVerificationRequiredSubscriber` then redirects
  every page to the "verify your email" screen.

## The three firewalls

Configured in `config/packages/security.yaml`. All share `UserProvider` and `UserChecker`.

| Firewall | Path | State | Credential | Authenticator |
|---|---|---|---|---|
| `api` | `^/api/` | stateless | `Authorization: Bearer nim_...` | `ApiKeyAuthenticator` |
| `compat` | `^/dnsmgr` | stateless | integration login and secret, or a token | `CompatAuthenticator` |
| `main` | everything else | session | email and password | Symfony `form_login` |

`UserProvider` loads the user from the database again on every session request. `UserChecker::checkPreAuth()`
rejects a blocked status with its own message.

### Web login (`main`)

`LoginController` only renders the form; Symfony checks the password and the CSRF token. `LoginSuccessHandler`
then sets the interface language and redirects:

- without 2FA: writes the last login and goes to the requested page or the dashboard;
- with 2FA: goes to `/2fa/verify`. The last login is written only after the second factor.

"Remember me" lasts 3 days. An administrator can act as another user from the user list, see
[Admin](06-admin.md). Suspending either of the two ends the session.

### API keys (`api`)

`ApiKeyAuthenticator` looks up the HMAC hash of the key, checks its expiry and the status of its owner, and
stores the scopes in the request attribute `_api_key_permissions`. A key of an administrator carries
`ROLE_ADMIN` only when it has the `admin` scope, so a narrow key never gains administrator rights.

A bad key is a 401. A valid key whose user group lacks `api_access` is a 403 from
`ApiFeatureAccessSubscriber`: the first is authentication, the second authorization. See [API](04-api.md).

### ISPmanager channel (`compat`)

`CompatAuthenticator` accepts, because ISPmanager builds differ:

- `username` and `password`, or `authinfo=username:password`, on any request;
- the token that `func=auth` returned, as the `auth` parameter or the `nimisto_compat` cookie.
  `CompatSessionStore` keeps tokens in the cache for 24 hours.

The rules that matter:

- Only the dedicated integration login works, never the account email and password. The channel has no second
  factor, so it must not accept the account password.
- The login contains no `@`, because ISPmanager builds its server id as `login@url`.
- The channel is off by default for each account and can be limited to one source IP. Both are checked on every
  request, so switching it off also stops tokens already issued.
- A wrong secret never falls back to a token sent with it.
- `func=auth` logins, successful and failed, are written to the audit log.

`IntegrationService` creates the login and the secret (**Account → Integrations**). Setup and protocol:
[ISPmanager integration](../../integration/01-ispmanager-integration.md),
[compatibility API](../../api/02-ispmanager-compatibility.md).

## Authorization

- `access_control` in `security.yaml` requires `ROLE_ADMIN` for `/admin` and `ROLE_USER` for all paths that are
  not public.
- `ZoneVoter` decides on one zone. `ZONE_ACCESS` needs the owner; `ZONE_EDIT` also needs the zone to be
  `active`. A token with `ROLE_ADMIN` passes both; an API key has it only with the `admin` scope.
- Optional features and limits belong to `UserGroupService`, see [Users and Account](03-users-account.md).

A `kernel.request` listener that reads the current user must have a priority below 8. The firewall runs at 8,
and before it there is no user.

## Account flows

`AuthService` owns registration, email verification and password reset. Tokens are random, only their SHA-256
hash is stored, and each works once.

| Flow | Routes | Rules |
|---|---|---|
| Registration | `/register`, `/register/success` | only when `registration.enabled` is on; status `pending`, or `active` when `registration.email_verification` is off |
| Verification | `/verify-email/{token}`, `/resend-verification`, `/email-verification-required` | the link lives 24 hours |
| Password reset | `/password/forgot`, `/password/reset/{token}` | the link lives 1 hour; a new request replaces the old link; no email for a blocked account |

The public forms do not reveal whether an address has an account. Reset and resend report success for any
valid address, and with email verification on, registering a known address looks like a new registration.
Keep this when you change them.

A new account joins the group whose slug is in the `group` parameter of the form, if that group is active and
`allows_registration` is set on it, otherwise the default group. Any visitor can set this parameter.

## Two-factor authentication

`TwoFactorService` owns TOTP secrets, codes and recovery codes. `Settings\TwoFactorController` enables and
disables 2FA, `Auth\TwoFactorController` checks the code at login.

- The secret is stored encrypted. Eight recovery codes are shown once and stored as SHA-256 hashes.
- A code is valid one time step (30 seconds) before and after its own. At login, the accepted step is saved and
  the same or an older step is refused, so a code cannot be replayed.
- Attempts are limited per user, not per IP, so changing the address gives no new attempts.
- Disabling 2FA and creating new recovery codes need the current password, with the same limit on attempts. An administrator can reset it for a user.
- After the second factor the session records the id of the account that passed it and gets a new id. The record
  counts for that account only: `TwoFactorService::markVerified()` and `isVerified()`. Switching 2FA on counts as
  passing it, a new login with the password forgets it.
- `TwoFactorSubscriber` owns the rule for sessions without this record: every page except the login routes leads to
  `/2fa/verify`. `TwoFactorService::accountToVerify()` says whose factor counts: an administrator acting as a user is
  asked for their own, not for the user's.

## Passwords

- `ValidationHelper::validatePasswordStrength()`: at least 10 characters, with a lowercase letter, an uppercase
  letter, a digit and a special character, and not on the built-in list of common passwords.
- `PasswordPolicyService::isCompromised()`: the lookup in Have I Been Pwned. The setting
  `security.breached_password_check` switches it off. When the service cannot be reached, the password is
  accepted, so an outage does not block anyone. The `test` environment never sends the request.
- Hashing is Argon2id. `UserProvider::upgradePassword()` stores a new hash when the parameters change.

Every place that sets a password must call both checks: registration, reset, profile and
`UserManagementService`, which also serves the `app:user:create` command.

## Limits on attempts

| What | Limit | Counted per | Where |
|---|---|---|---|
| Web login | 5 in 15 minutes | email and IP | `login_throttling` |
| Web login | 25 in 15 minutes | IP | `login_throttling` |
| Account lockout | 5 failures in 15 minutes | email, any IP | `LoginSecuritySubscriber` |
| 2FA code, current password in the security settings | 5 in 5 minutes each | user | `limiter.two_factor` |
| Registration | 5 per hour | IP | `limiter.registration` |
| Password reset request | 5 per hour | IP | `limiter.password_reset` |
| Verification email | 1 per minute | email | `limiter.resend_verification` |

The limiters are in `config/packages/rate_limiter.yaml` and are looser in `dev`. Request limits of `/api` and
`/dnsmgr` are described in [API](04-api.md).

The account lockout exists because the Symfony throttle includes the IP, and an attacker can change it. It
counts rows in `login_attempts`, by the address trimmed like the login form does it. An attempt during the lockout is also a failure and extends it. A successful
login does not reset the count. The owner gets a security notification.

E-mail columns compare without case but with accents (`utf8mb4_0900_as_ci`), or `víctim@` would find the account of
`victim@`. Mail about an account goes to the stored address, never to the typed one. A verification link works only while the
account is `pending`, so it cannot bring back a suspended one.

`app:retention:cleanup` deletes login attempts older than 30 days and expired reset tokens every day.

## Sessions

Sessions are stored in the `sessions` table through `PdoSessionHandler`. No column links a session to a user,
so there is no list of active sessions. They end like this:

- **Password change or reset:** Symfony compares the password hash on every request, so all sessions of the
  user end, the current one included. "Remember me" cookies stop working too.
- **Email change or account deletion:** the user is no longer found by the old address.
- **Suspension:** `AccountStatusSubscriber` logs the user out on the next request.

A password change does not affect API keys or the ISPmanager secret. Revoke those separately.

## Encryption and hashing of secrets

| Secret | Stored as |
|---|---|
| TOTP secret, webhook signing secret, PowerDNS API key of a nameserver | encrypted by `CredentialEncryptionService` (sodium secretbox) |
| API key, ISPmanager secret | HMAC-SHA256 keyed with `APP_SECRET` |
| Reset and verification tokens, recovery codes | SHA-256 |

The encryption key is derived from `APP_SECRET`. Changing `APP_SECRET` makes all values in the first two rows
useless: users must set up 2FA again, administrators must enter the nameserver keys again, and API keys, ISPmanager secrets and webhook secrets must be created
again. See [environment variables](../01-environment-variables.md).

## Response headers and CSP

`SecurityHeadersSubscriber` sets the security headers on every response of the application. nginx sets the same
values, without the CSP, on files it serves itself (`docker/nginx/snippets/security-headers.conf`). Change both
together.

The CSP allows resources from the panel's own origin only. An inline `<script>` needs
`nonce="{{ csp_nonce() }}"`; the nonce comes from `CspNonceService` and is new for every request.
`'unsafe-eval'` is there because the standard build of Alpine.js needs it.

## Where to change what

| Task | Place |
|---|---|
| Which statuses may log in | `User::BLOCKED_AUTH_STATUSES` |
| Redirect after login | `LoginSuccessHandler` |
| Password rules | `ValidationHelper`, `PasswordPolicyService` |
| Lifetime of links | `AuthService` |
| Lockout threshold | `LoginSecuritySubscriber::LOCKOUT_THRESHOLD` |
| Public paths | `access_control` in `security.yaml` |
| Access to a zone | `ZoneVoter` |
