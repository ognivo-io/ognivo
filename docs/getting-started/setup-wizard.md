# First-Run Setup Wizard (`/admin/setup`)

After bootstrapping a fresh production instance with [`install.sh`](installation.md#5-production-install) (or manually), the first time an administrator signs in they are automatically redirected to `/admin/setup`.

---

## 1. Security & Public Registration Gate

- **Admin-only access:** All wizard endpoints under `/api/v1/admin/setup` require `auth:sanctum`, `active`, and the `admin` role. Unauthenticated requests return `401`; customer accounts receive `403` and are redirected to `/instances` in the UI.
- **Public registration gate:** While neither `setup.completed_at` nor `setup.dismissed_at` is set:
  - `GET /api/v1/settings/public` reports `registration_enabled: false`.
  - `POST /api/v1/register` returns `403 Forbidden` even if the stored `registration_enabled` preference is `true`.
  - Once you click **Complete Setup** or **Dismiss setup**, your configured `registration_enabled` and `registration_verification_enabled` settings take effect immediately.
- **Impersonation safety:** `GET /api/v1/me` omits `setup_required` for non-admin users and during active admin impersonation sessions.
- **Upgrades:** Upgrading an existing installation that already contains users automatically marks `setup.completed_at` during migration so existing panels are not interrupted.

---

## 2. The 6 Setup Steps

All steps are **resumable** (derived dynamically from real database state) and **Steps 2–5 are skippable**:

1. **Platform Settings:** Configure virtualization modes (`allow_virtual_machines`, `allow_containers`), tenant registration (`registration_enabled`), email verification (`registration_verification_enabled`), instance metrics (`metrics_enabled`, `metrics_interval_seconds`, plus read-only `metrics_retention_days`), and `frontend_url` (prefilled from `APP_URL`). Saves without touching SMTP settings.
2. **Email (SMTP):** Configure outgoing SMTP for verification emails, password resets, and email 2FA.
   - **Send Test Email** automatically saves unsaved SMTP fields before dispatching the test message.
   - **Skip** sends no API request and never modifies existing SMTP configuration.
   - If `registration_verification_enabled` is `true` and SMTP is unconfigured, the wizard displays a warning explaining that newly registered users will remain pending until SMTP is configured or verification is disabled.
3. **Image Catalog:** Add one or more OS images (for example `ubuntu/24.04` from `https://images.linuxcontainers.org`). Use **Fill from remote** to discover container/VM capability profiles.
4. **Compute Node:** Embeds the 3-step compute node onboarding flow (node connection via trust token or certificate, IP pools, and storage pools).
5. **Default Quota Group:** Review or create the default `QuotaGroup` (`is_default = true`) assigned to newly registered tenants.
6. **Summary & Backup Reminder:** Shows live configuration status for Steps 1–5 with jump-to-step links, summarizes whether public registration will open upon completion, and lists critical off-host backups:
   - `.env.production` (`APP_KEY`, `AUDIT_HMAC_KEY`, database passwords)
   - `docker/certs/` (TLS certificate and private key)
   - `ognivo_db_data` Docker volume (MySQL database and audit log)

---

## 3. Dismissing & Reopening

Clicking **Dismiss setup** in the header records `setup.dismissed_at` (`setup.dismissed` audit event), stops the automatic redirect, and lets normal navigation resume. Admins can reopen `/admin/setup` at any time via **Setup Wizard** in the **Platform** section of the sidebar. Completing the wizard records `setup.completed`.
