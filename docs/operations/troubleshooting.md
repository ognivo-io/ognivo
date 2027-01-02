# Troubleshooting

Solutions to common issues encountered when starting or operating **Ognivo**.

---

## 1. Production Configuration Check Failed

**Error:**
```text
Production configuration check failed! Refusing to start with unsafe defaults.
```

**Cause:** `.env.production` contains a placeholder (`CHANGE_ME`), a default password (`secret_password`), `APP_DEBUG=true`, `RUN_SEEDERS=true`, a loopback or `example.com` `APP_URL`, or wildcard `*` in `REVERB_ALLOWED_ORIGINS`. See the full check list in [configuration.md](configuration.md#5-production-safety-enforcement-appcheck-production-config).

**Fix:** Update the offending settings in `.env.production` directly (for example `APP_DEBUG=false`, `RUN_SEEDERS=false`, `REVERB_ALLOWED_ORIGINS`, `APP_URL`, or any default passwords), run `bash scripts/gen-secrets.sh --env production` to idempotently populate missing or `CHANGE_ME` secrets, and restart the production stack:
```bash
bash scripts/gen-secrets.sh --env production
make up-prod
```

For `install.sh` preflight failures (running `ognivo-*-dev` containers, ports `80`/`443` busy, orphaned `ognivo_db_data` volume, or dirty checkout in `/opt/ognivo`), resolve every listed item and rerun `install.sh`. Completed installs exit `0` cleanly on rerun without making changes.

> [!CAUTION]
> Do not delete `.env.production` on an existing install, as this regenerates `APP_KEY` and renders existing encrypted data unrecoverable.

---

## 2. Port Conflict (`bind: address already in use`)

**Cause:** A host process (e.g., local Apache/Nginx or host MySQL daemon) is already bound to port `80`, `443`, `3000`, `8080`, or `3306`.

**Fix:** Identify and stop the conflicting host service:
```bash
sudo lsof -i :80
sudo lsof -i :443
sudo lsof -i :3306
```
*(Note: Switching between `make up-dev` and `make up-prod` automatically stops the opposite Ognivo environment.)*

---

## 3. MySQL `Access denied for user 'ognivo_user'`

**Cause:** New passwords were generated in `.env.development` or `.env.production`, but the persistent MySQL volume (`db_data`) was already initialized with older credentials.

**Fix (Development — wipes local dev database):**
```bash
make reset-dev
```

**Fix (Production — only if initializing a fresh deployment with no data to keep):**
```bash
make down-prod
docker volume rm ognivo_db_data
make up-prod
```

---

## 4. Nginx `502 Bad Gateway` After Container Recreation

**Cause:** Upstream container IP addresses changed on the Docker bridge network and Nginx cached the previous IP.

**Fix:** Restart the Nginx container:
```bash
docker restart ognivo-nginx-dev   # Development
docker restart ognivo-nginx       # Production
```

---

## 5. Inspecting Service Logs

To diagnose failures in specific background daemons:
```bash
docker logs -f ognivo-backend-dev
docker logs -f ognivo-queue-dev
docker logs -f ognivo-queue-dev-heavy
docker logs -f ognivo-incus-events-dev
docker logs -f ognivo-console-proxy-dev
docker logs -f ognivo-frontend-dev
```
*(Omit the `-dev` suffix when inspecting production containers. See [commands.md](commands.md#5-container-names-reference) for all container names.)*

---

## 6. Encryption & Key Rotation Issues

| Symptom | Cause | Fix |
| :--- | :--- | :--- |
| `Illuminate\Contracts\Encryption\DecryptException: The MAC is invalid` | `APP_PREVIOUS_KEYS` is missing or does not include the key that encrypted the database record. | Follow the rollback and recovery procedure in [configuration.md#6-app_key-rotation-procedure](configuration.md#6-app_key-rotation-procedure). |
| `app:reencrypt-secrets --status` reports non-zero records or exits 1 | Incomplete rotation, wrong previous key, or database restore without the matching `APP_KEY`. | Check container environment variables, ensure `APP_PREVIOUS_KEYS` has all previous keys, and consult [configuration.md#6-app_key-rotation-procedure](configuration.md#6-app_key-rotation-procedure). |

---

## 7. Instance Access & Guest Provisioning Issues

### 7.1 `access_error` & API Validation Error Codes

| Code / Error | Context | Likely Cause | Fix |
| :--- | :--- | :--- | :--- |
| `agent_unavailable` | `access_status = failed` or `422` on post-create action | `incus-agent` did not become ready within 180 s (`AccessProvisionJob`), guest crashed/stopped, `agent:config` CD-ROM is missing (`agent_requires_cdrom` / missing `genisoimage` on host), or the image actually has no agent (`has_agent = false`). | Confirm `genisoimage` is installed on the compute node ([Compute Node Setup](../getting-started/compute-node-setup.md#4-mandatory-host-packages--utilities)). Check the guest via the [Web Console](../features/console.md); if `incus-agent` is now running, trigger **Retry Access** (`POST /api/v1/vms/{id}/access/retry`). If the image lacks `incus-agent`, update its profile to `has_agent = false, has_cloud_init = true` and reinstall. |
| `chpasswd_unavailable` | `access_status = failed` or `422` on password reset | `chpasswd -e` binary is missing, `/run` write failed, or `default_user` does not exist in `/etc/passwd` inside the guest. | Open the [Web Console](../features/console.md) (`exec` shell) to verify `which chpasswd` and `getent passwd <default_user>`. Verify `default_user` in the [image capability profile](../features/images.md#22-per-type-capability-profiles-image_type_profiles) matches the image (e.g. `cloud-user` for `images.linuxcontainers.org` `rockylinux/*/cloud`, `root` for `default` variants). |
| `ssh_install_failed` | `access_status = failed` | `GuestAccessService::ensureSshServer()` failed after 3 attempts to install/start OpenSSH (`ssh_server = install`). | Usually caused by blocked guest outbound traffic (see Docker `DOCKER-USER` below), broken pool DNS, or unreachable `apt`/`apk`/`dnf` mirrors. Fix guest connectivity and click **Retry Access**, or switch the profile to `ssh_server = present` with a golden image. |
| `ACCESS_MATERIAL_EXPIRED` | `access_status = failed` or `422` on `POST /vms/{id}/access/retry` | Ephemeral encrypted password material in `access_provisions` passed `ACCESS_MATERIAL_TTL_MINUTES` (default `30` min) before the password step succeeded (or was already purged by `access:purge-expired`). | Retry cannot recover an expired password hash. Use **Reset Password** (`POST /api/v1/vms/{id}/access/password`) if the instance is `exec`-capable and running, or **Reinstall** (`POST /api/v1/vms/{id}/action`). |
| `ACCESS_CONFLICT` | `422` on VM create or reinstall | Tenant `#cloud-config` `user-data` conflicts with managed guest access settings (for example, setting `ssh_pwauth: false` while `password_mode` is `generate` or `custom`). | Either remove `ssh_pwauth: false` from `cloud_init.user-data`, or switch `password_mode` to `none` and supply at least one SSH key (`ssh_key_ids`). |
| `CLOUD_INIT_NOT_ALLOWED` | `422` on VM create or reinstall (`cloud_init.user-data`) | A non-admin user supplied non-empty custom `cloud_init.user-data` while `allow_tenant_cloud_init` is `false` (default). | Omit `cloud_init.user-data` from the request, or ask an administrator to enable **Tenant Cloud-Init User Data** in **Settings → General** (`PUT /api/v1/admin/settings` with `allow_tenant_cloud_init: true`). |
| `IMAGE_CLOUD_INIT_REQUIRED` | `422` on VM create or reinstall | Provisioning requires cloud-init (`manual` IP pool, `virtual-machine` on `routed` pool, agentless VM fallback, or tenant `cloud_init.user-data`), but the image's capability profile has `has_cloud_init = false`. | In **Admin → OS Images**, enable `has_cloud_init` on the matching `(image, instance_type)` profile and set `cloud_init_alias_override` (e.g. `ubuntu/24.04/cloud`) if a separate `/cloud` alias is needed on the remote image server. |

### 7.2 `apt` / `apk` Mirror, Lock Contention & `incusbr0` Egress Blocks

- **Docker `forward` `drop` policy blocking `incusbr0` egress:** When Docker and Incus coexist on the same host, Docker sets the `forward` chain policy to `drop`, silently dropping outbound `apt`/`apk`/`dnf` connections from `incusbr0` guests (`ssh_install_failed` or `cloud-init` `package_update_upgrade_install` timeouts). Verify and allow `incusbr0` via `nftables` (`/etc/nftables.d/ognivo.nft` at `priority filter - 1`):
  ```bash
  sudo nft list chain inet ognivo forward
  ```
  Add inside `chain forward` of `/etc/nftables.d/ognivo.nft`:
  ```nft
  iifname "incusbr0" accept
  oifname "incusbr0" ct state established,related accept
  ```
  Then reload:
  ```bash
  sudo nft -c -f /etc/nftables.conf && sudo nft -f /etc/nftables.conf
  ```
  See [Compute Node Setup — Docker and Incus on the Same Host](../getting-started/compute-node-setup.md#docker-and-incus-on-the-same-host-incusbr0-egress).
- **`apt` / `dpkg` lock or mirror errors:** Ognivo passes `-o DPkg::Lock::Timeout=120` to `apt-get` to tolerate transient `apt-daily` / `unattended-upgrades` locks. Persistent failures indicate unreachable mirrors, missing IPv4/IPv6 default route, or broken DNS servers configured on the IP pool.
- **Alpine `/cloud` `dhcpcd` IPv4 startup delay:** On `alpine/*/cloud`, `cloud-init status --wait` can return ~4 seconds before `dhcpcd` finishes leasing IPv4 (`apk add` fails immediately with network/permission errors). `GuestAccessService` retries with exponential backoff; if an `apk` mirror remains unreachable, inspect `/etc/resolv.conf` and `ip route` inside the guest via the Web Console.

### 7.3 SSH Password Refused (`root_ssh_password_may_be_refused`)

**Symptom:** Instance shows warning `root_ssh_password_may_be_refused` in `access_warnings`, and `ssh root@<ip>` rejects the provisioned password with `Permission denied` even though the password works in `su` or the serial console.

**Cause:**
1. Upstream Linux OpenSSH defaults (`PermitRootLogin prohibit-password` / `without-password`) forbid **root** password login over SSH even when `PasswordAuthentication yes` is set in `/etc/ssh/sshd_config.d/00-ognivo-access.conf`.
2. For non-root users, Ognivo manages `PasswordAuthentication` via `/etc/ssh/sshd_config.d/00-ognivo-access.conf` (and prepends `Include /etc/ssh/sshd_config.d/*.conf` to `/etc/ssh/sshd_config`) so it takes precedence over cloud-image drop-ins such as `50-cloud-init.conf`. Note that `POST /api/v1/vms/{vm}/access/password` only resets the password and does not change `PasswordAuthentication` if the instance was initially created with SSH keys.

**Fix:**
- Connect with **SSH public keys** (`ssh_key_ids`) instead of a password, or open the [Interactive Web Terminal](../features/console.md) (`exec` shell for containers/agent VMs, serial `console` for agentless VMs).
- If `root` password SSH is explicitly required inside a guest, set `PermitRootLogin yes` in `/etc/ssh/sshd_config` inside that guest via the Web Console and reload `sshd`.

### 7.4 Unreachable Instance After Custom Cloud-Init

**Symptom:** An instance transitions to `Running` after creation or reinstall with custom `cloud_init.user-data`, but SSH connections fail, networking is down, or expected users/credentials are missing.

**Cause:** Custom `cloud_init.user-data` executes inside the tenant's guest (backend validation checks only the 64 KB size limit and `#cloud-config` YAML syntax). Invalid network blocks, missing user/password definitions, failed startup scripts, or stopping `sshd` can leave the guest unreachable over the network.

**Fix:**
1. Open the [Interactive Web Terminal](../features/console.md) (**Console**):
   - On containers and agent-enabled VMs (`exec` driver), Console launches a root shell directly over Incus `/exec` without guest networking or `sshd`; inspect `/var/log/cloud-init*.log`, network interfaces, users, and `sshd` status to fix the guest in place.
   - On agentless VMs (`console` serial driver), attach to `ttyS0` and sign in with valid guest credentials if available.
2. If the guest cannot be repaired from the console, trigger **Reinstall** (`POST /api/v1/vms/{id}/action` with `action: "reinstall"`) without the broken `cloud_init.user-data` (or with corrected `user-data`).

---

## 8. Two-Factor Authentication & Lockout Recovery

### TOTP Codes Rejected (Clock Skew)
- Ognivo accepts RFC 6238 codes within ±`TWO_FACTOR_TOTP_WINDOW` steps (default `1`, i.e., ±30 s). Ensure NTP clock synchronization is active on both the server host and the user's mobile device.
- Replaying the same 6-digit code within the same 30-second window is rejected intentionally; wait for the next code.

### Email 2FA Delivery Failure During Login (`503 two_factor_email_send_failed`)
- When SMTP is disabled, unreachable, or times out, login returns `503` and **never skips 2FA**.
- Use one of the account's single-use **recovery codes** to sign in, then inspect SMTP settings in Admin **Settings → SMTP**.

### Resetting a Locked-Out User or Administrator
- **For another user:** Use the **Reset 2FA** row action in the Admin **Users** table (`POST /api/v1/admin/users/{user}/two-factor/reset`).
- **For a locked-out administrator:** Run the CLI recovery command on the backend container:
  ```bash
  docker exec -it ognivo-backend php artisan auth:reset-2fa admin@example.com --force
  # development container: ognivo-backend-dev
  ```
  This clears all 2FA methods and recovery codes, invalidates all active browser sessions, and records `auth.two_factor.artisan_reset` in the audit log.

---

## 9. Unconfirmed VM Deletion (`resources_held = true`)

**Symptom:** A VM remains in `status = failed` with `resources_held = true`, its IP allocations stay `allocated`, CPU/RAM/disk remain counted toward host capacity and tenant quotas, and an open `orphan_instance` or `cleanup_failed` `DriftReport` appears in **Admin → Drift** (`/admin/drift`).

Use the **Admin → Drift** workspace (`/admin/drift`) to run **Re-check**, **Retry Delete**, or **Confirm Absence & Release Resources** directly in the UI. For the full severity table, API contract, and remediation workflow, see the [Drift Reconciliation Runbook](drift-reconciliation.md).

**Cause:** Instance deletion could not be confirmed by Incus (timeout, connection error, host unavailability, TLS fingerprint mismatch, HTTP 5xx, HTML 404 from a misrouted proxy, or `deleteInstance()` returning `false`). Even with `force: true`, Ognivo never releases IPs or compute capacity until deletion is confirmed to prevent duplicate IP assignment and host overcommit.

**Resolution:**
1. Verify whether the compute node is reachable and inspect the instance directly on the node:
   ```bash
   incus list --project <incus_project>
   ```
2. **If the instance still exists or the node is now reachable:** retry deleting the VM (`POST /api/v1/vms/{id}/action` with `{"action": "delete"}`). Once Incus confirms deletion (sync/async success or verified JSON `404`), Ognivo transitions the VM to `deleted`, clears `resources_held`, releases IPs into `cooling`, and auto-resolves open `orphan_instance` / `cleanup_failed` drift reports.
3. **If you have manually verified on the hypervisor that the instance is gone** (for example, after replacing or wiping a host), explicitly confirm deletion using the admin-only endpoint (forbidden during impersonation and never exposed to external `ServiceToken`s):
   ```http
   POST /api/v1/admin/vms/{virtualMachine}/confirm-deletion
   Content-Type: application/json

   {
     "confirm_instance_absent": true,
     "reason": "Verified instance is absent via incus list on node."
   }
   ```
   This transitions the VM to `deleted`, clears `resources_held`, releases IP allocations into `cooling`, clears access material, resolves open `orphan_instance` / `cleanup_failed` drift reports with your admin ID and reason, emits `InstanceTerminated`, and records `vm.deletion.admin_confirmed` in the audit log.
