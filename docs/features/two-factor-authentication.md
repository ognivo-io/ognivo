# Two-Factor Authentication (2FA)

Ognivo supports **optional, per-user Two-Factor Authentication (2FA)** for both `customer` and `admin` accounts. Because each tenant is a single user, every account manages 2FA independently under **Profile → Security (2FA)**. 2FA is off by default and there is no organization-wide enforcement policy.

Each user may have **at most one active method** at a time:

1. **TOTP (Time-based One-Time Password, RFC 6238)** — **Recommended.** Works offline with any standard authenticator app (Bitwarden, 1Password, Google Authenticator, Aegis, etc.). QR codes are rendered strictly server-side as inline SVG data URIs (`data:image/svg+xml;base64,...`) — never via an external QR service.
2. **Email Verification Code** — Single-use 6-digit code delivered synchronously over configured SMTP. **Email 2FA is weaker than TOTP** because it depends on the security and availability of the user's email account, and it is only offered when SMTP is configured and enabled.

> **Out of Scope:** SMS/phone 2FA, mandatory/enforced 2FA policies, WebAuthn/passkeys implementation (the backend driver contract is method-agnostic so passkeys can be added later), trusted devices ("remember this device"), and external `srv_` service tokens under `/api/v1/external/*`.

---

## Flows

### Enabling 2FA
- **TOTP:** Verify current password → server generates a 160-bit Base32 secret (encrypted at rest with `APP_KEY`), `otpauth://` URI, and local SVG QR code (`Cache-Control: no-store`) → confirm with a valid 6-digit code → receive **8 single-use recovery codes** once (`XXXX-XXXX-XXXX`, 60 bits entropy, stored as bcrypt hashes).
- **Email:** Requires configured SMTP (`SmtpAvailabilityChecker` strictly rejects `MAIL_MAILER=log` and `array`). Verify current password → server sends a 6-digit code synchronously via SMTP → confirm with the code → receive **8 single-use recovery codes** once.

### Pending-State Login Challenge
- When a user with active 2FA submits a valid password to `POST /api/v1/login`:
  - No authenticated Sanctum/web session is created (`Auth::guard('web')->check() === false`).
  - `auth.login.success` is **not** recorded yet.
  - A short-lived opaque challenge ID is stored in the session referencing server-side Cache/Redis state (`2fa:login_challenge:{id}`, TTL 10 min), and the session ID is regenerated (anti-fixation).
  - Protected routes (`/api/v1/me`, `/api/v1/broadcasting/auth`, console tickets) return `401` until verification completes.
- If SMTP delivery fails during an email-2FA login, the API returns `503` (`code: "two_factor_email_send_failed"`) and **never skips 2FA**. The pending challenge remains active so the user can retry sending or sign in with a recovery code.

### Method Switching, Recovery Codes & Disable
- **Recovery codes persist across method switches** (Google 2-Step Verification model): switching between TOTP and Email keeps existing unused recovery codes intact.
- Regenerating recovery codes replaces the entire batch immediately and returns 8 new codes once (`Cache-Control: no-store`).
- Disabling 2FA requires `current_password` plus a valid code from the active method or a recovery code, deletes all methods and recovery codes, and invalidates all other active sessions.
- **Session invalidation:** Enabling, disabling, switching, resetting 2FA, or resetting a password atomically increments `users.session_version`. `EnforceSessionLifetimes` rejects mismatched browser sessions with `401` across all session drivers (including Redis).

### Sensitive Account Changes & Safeguards
- **Email and password changes (`PUT /api/v1/me`):** Both require `current_password` plus a valid second factor (active method code or recovery code) when 2FA is active. Changing the account email also invalidates all pending email codes.
- **Password reset (`POST /api/v1/reset-password`):** Never disables or bypasses 2FA.
- **SMTP disable safeguard:** Disabling or clearing SMTP in Admin Settings while users have active Email 2FA returns `409 Conflict` (`code: "smtp_disable_requires_confirmation"`, `affected_users_count`) unless explicitly confirmed via `confirm_disable_smtp_with_email_2fa: true`. The Admin UI prompts with a warning `<ConfirmModal />` displaying the affected user count.
- **Impersonation barrier:** All `/api/v1/me/two-factor*` reads and writes return `403` during impersonation (logged as `auth.two_factor.denied`), and `GET /api/v1/me` omits 2FA status.

---

## Recovery & Administration

- **Admin reset:** Administrators can reset another user's 2FA via the **Users** table (`POST /api/v1/admin/users/{user}/two-factor/reset`). Self-reset via the admin endpoint is forbidden (`422`).
- **Artisan CLI recovery (locked-out admin):**
  ```bash
  php artisan auth:reset-2fa user@example.com --force
  ```
  Clears all 2FA state, invalidates all active sessions, and records `auth.two_factor.artisan_reset` as `actor_type = 'system'`.
- **Scheduled cleanup:** `php artisan auth:prune-two-factor-codes` runs hourly to remove expired, consumed, or invalidated email codes older than 24 hours.

---

## Security & Secret Handling

- **Encryption at rest:** `UserTwoFactorMethod::secret` uses Laravel's `'encrypted'` cast, stays in `$hidden`, and is automatically discovered and re-encrypted by `php artisan app:reencrypt-secrets` during `APP_KEY` rotation.
- **Replay & concurrency protection:** TOTP enforces `verifyKeyNewer` + `last_totp_timestamp` under `DB::transaction()` + `lockForUpdate()`. Recovery codes and email codes are hashed, single-use, and consumed atomically under row-level locks.
- **Rate limits:**
  - Verification (`two-factor-verify`): `5` attempts / `10 min` per account and `20` attempts / `10 min` per IP.
  - Email sends (`two-factor-email-send`): `5` sends / `15 min` per account and `15` sends / `15 min` per IP, plus `60 s` per-account resend cooldown.
  - Requesting a new email code **carries forward** the failed attempt counter and never resets attempt limits.
- **Zero secret leakage:** TOTP secrets, QR URIs, 6-digit codes, and recovery codes are scrubbed from `AuditRedactor::REDACTED_KEYS` and all Monolog channels (`SensitiveContextTap`), parameters use `#[\SensitiveParameter]`, no 2FA route uses `IdempotencyMiddleware`, and email codes are delivered synchronously (never queued in Redis or `failed_jobs`).
- **Audit logging:** 13 dedicated `auth.two_factor.*` events cover enable, disable, switch, challenge outcomes, throttles, email delivery, recovery code usage/regeneration, admin/Artisan resets, and impersonation denials.

---

## API Endpoints

| Method & Path | Auth | Description |
| :--- | :--- | :--- |
| `POST /api/v1/login/two-factor` | Pending challenge | Verify code or recovery code to complete login |
| `POST /api/v1/login/two-factor/resend` | Pending challenge | Resend login email code (60s cooldown) |
| `POST /api/v1/login/two-factor/cancel` | Public | Cancel pending login challenge |
| `GET /api/v1/me/two-factor` | `auth:sanctum`, `active` | Get 2FA status and available methods |
| `POST /api/v1/me/two-factor/totp/setup` | `auth:sanctum`, `active` | Start TOTP setup (`Cache-Control: no-store`) |
| `POST /api/v1/me/two-factor/totp/confirm` | `auth:sanctum`, `active` | Confirm TOTP setup and return recovery codes once |
| `POST /api/v1/me/two-factor/email/setup` | `auth:sanctum`, `active` | Start Email 2FA setup (requires SMTP) |
| `POST /api/v1/me/two-factor/email/resend` | `auth:sanctum`, `active` | Resend Email setup code |
| `POST /api/v1/me/two-factor/email/confirm` | `auth:sanctum`, `active` | Confirm Email setup and return recovery codes once |
| `POST /api/v1/me/two-factor/challenge/email` | `auth:sanctum`, `active` | Send sensitive-action email code |
| `POST /api/v1/me/two-factor/disable` | `auth:sanctum`, `active` | Disable 2FA (password + 2FA/recovery code) |
| `POST /api/v1/me/two-factor/switch/start` | `auth:sanctum`, `active` | Step 1 of switching TOTP ↔ Email |
| `POST /api/v1/me/two-factor/switch/confirm` | `auth:sanctum`, `active` | Step 2 of switching (preserves recovery codes) |
| `DELETE /api/v1/me/two-factor/pending` | `auth:sanctum`, `active` | Cancel pending setup or switch |
| `POST /api/v1/me/two-factor/recovery-codes/regenerate` | `auth:sanctum`, `active` | Regenerate 8 recovery codes once |
| `POST /api/v1/admin/users/{user}/two-factor/reset` | `auth:sanctum`, `active`, `admin` | Reset another user's 2FA and sessions |

---

## Extensibility (WebAuthn / Passkeys)

Verification is decoupled behind `App\Services\TwoFactor\Contracts\TwoFactorMethodDriverInterface`, `TwoFactorMethodRegistry`, and `VerifySecondFactorAction`. Adding WebAuthn/passkeys later only requires adding a new `TwoFactorMethod` enum case, driver implementation, and assertion field on `TwoFactorAssertionDTO`.
