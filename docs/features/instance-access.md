# Instance Access & SSH Keys

Ognivo provisions guest login credentials—passwords, SSH public keys, and optional OpenSSH server setup—using an **exec-first** architecture backed by per-type image capability profiles (`image_type_profiles`).

This guide covers how initial provisioning, one-time password reveal, the tenant SSH key vault, post-creation credential updates, reinstall re-provisioning, access statuses, and secret boundaries work for both tenants and operators.

---

## 1. Access Delivery Methods (`exec` vs. `cloud-init` Fallback)

Every catalog image declares separate capability profiles for `container` and `virtual-machine` in `image_type_profiles` (see [OS Images — Per-Type Capability Profiles](images.md#22-per-type-capability-profiles-image_type_profiles)). Based on that profile, `ImageTypeProfile::initialAccessMethod()` selects one of three delivery methods:

| Workload & Capability Profile | `access_method` | How credentials are applied | Post-creation reset & key sync |
| :--- | :--- | :--- | :--- |
| **LXC Container** (`instance_type = container`) | `exec` | Asynchronous `AccessProvisionJob` via Incus `/exec` and `/files` APIs after boot | Supported (`can_reset_password`, `can_manage_keys`) |
| **Agent-Enabled KVM VM** (`virtual-machine` with `has_agent = true`) | `exec` | Asynchronous `AccessProvisionJob` via `incus-agent` (vsock `/exec` and `/files`) after boot | Supported (`can_reset_password`, `can_manage_keys`) |
| **Agentless KVM VM** (`virtual-machine` with `has_agent = false`, `has_cloud_init = true`) | `cloud_init` | Embedded at creation/reinstall time via `CloudConfigComposer` into `cloud-init.user-data` (or `cloud-init.vendor-data`) | Unavailable (`unavailable_reason: "no_agent"`) |
| **Neither exec nor cloud-init** | `none` | No managed credentials applied (valid only for containers; VMs require `has_agent` or `has_cloud_init`) | Unavailable |

### How `exec` Provisioning Works
1. During `POST /api/v1/vms` (or `reinstall`), Ognivo hashes any password to a SHA-512 crypt (`$6$rounds=100000$` by default, configurable via `PASSWORD_HASH_ROUNDS`) digest and stores it encrypted (`APP_KEY`) in the ephemeral `access_provisions` table with a bounded TTL (`ACCESS_MATERIAL_TTL_MINUTES`, default `30` minutes).
2. Plaintext passwords and `$6$` hashes are **never** written into Incus instance config, queue job payloads (`ProvisionVmJob`, `ReinstallVmJob`, `AccessProvisionJob` carry scalar IDs only), or logs.
3. Once the instance starts, `AccessProvisionJob` (on the `high` queue) waits up to `180` seconds for `isAgentReady()` (`state.status === 'Running' && state.processes > 0` + `exec ['/bin/true']`, tolerating early first-boot reboots).
4. If the profile sets `has_cloud_init = true`, `GuestAccessService::waitCloudInit()` waits for `cloud-init status --wait` (treating exit `0`, or exit `2` when `status: done` and `getent passwd <default_user>` succeeds, as completion).
5. `GuestAccessService` then executes only the remaining resumable steps recorded in `virtual_machines.access_progress`:
   - **Non-root user (`ensureUserExists`):** When `default_user` is non-root, creates the user if missing (using the OS adapter's `userCreateCommand`) and ensures membership in the distribution's sudo group (`sudo` or `wheel`).
   - **Password (`setPassword`):** Uploads `<user>:<$6$hash>` to a mode-`0600` temporary file under `/run/ognivo-pw-*` via the Incus `/files` API, runs `chpasswd -e < /run/... && rm -f /run/...` (Decision `U4`), and immediately scrubs the `hashed_password` in `access_provisions`.
   - **SSH Keys (`syncAuthorizedKeys`):** Ensures `~/.ssh` (`0700`) and updates only the Ognivo-managed block inside `~/.ssh/authorized_keys` (`0600`), unlocking `!` / `!!` shadow entries when keys are present (Decision `SC-7`).
   - **OpenSSH (`ensureSshServer`):** When `ssh_server = install`, checks whether `sshd` is active and installs/enables OpenSSH idempotently within `provisioning.ssh_install_budget_seconds` (default `240` seconds).
   - **Access Policy (`configureSshPasswordAuth` & `configureSudoPolicy`):** Unless `ssh_server = absent`, writes `/etc/ssh/sshd_config.d/00-ognivo-access.conf` (`PasswordAuthentication yes` when `ssh_password_auth` is `true`, `PasswordAuthentication no` when `false`) so it sorts first in lexical order under OpenSSH first-match-wins evaluation, removes any legacy `99-ognivo-access.conf` best-effort, ensures `/etc/ssh/sshd_config` prepends `Include /etc/ssh/sshd_config.d/*.conf`, validates via `sshd -t`, and reloads `sshd`. For non-root `default_user`, ensures `sudo` is installed and writes `/etc/sudoers.d/99-ognivo-access` (`ALL=(ALL:ALL) ALL` when a password is set; `ALL=(ALL) NOPASSWD:ALL` when no password is set), validated via `visudo -cf` (with `#includedir /etc/sudoers.d` validated and rolled back on failure).
   - **Effective Policy Verification (`verifySshEffectivePolicy`):** Unless `ssh_server = absent`, runs `sshd -T -C user=<user>,host=localhost,addr=127.0.0.1` (falling back to `sshd -T`), verifies `passwordauthentication` matches the requested policy and `pubkeyauthentication` is `yes` (recording `permitrootlogin` for `root` without failing), and performs a best-effort listening port check via `ss -ltnH` / `netstat -ltn`. Fails with `ssh_policy_not_effective` if verification does not pass; `access_status = applied` is only set after this step succeeds.

### How `cloud_init` Fallback Works
When a KVM virtual machine has `has_agent = false` and `has_cloud_init = true`, Ognivo cannot execute commands inside the guest over vsock:
- `CloudConfigComposer` merges the `$6$` password hash, SSH public keys, and (when `ssh_server = install`) `packages` + `runcmd` into `cloud-init.user-data`.
- If the tenant supplied non-YAML `user-data` (e.g., a `#!` shell script, `#include`, MIME multipart, or cloud-init template), `CloudConfigComposer` preserves the tenant `user-data` verbatim and places Ognivo's managed directives into `cloud-init.vendor-data` instead.
- If the profile sets `default_user = null` (permitted only when `!canExec() && has_cloud_init`, Decision `SC-2`), `CloudConfigComposer` emits top-level `cloud-config` keys (`password`, `chpasswd`, `ssh_authorized_keys`, `ssh_pwauth`). When `default_user` is set, it emits `users: [default, { name: <default_user>, ... }]`, setting `sudo: ALL=(ALL:ALL) ALL` + `ssh_pwauth: true` when a password is provided or `sudo: ALL=(ALL) NOPASSWD:ALL` + `ssh_pwauth: false` when SSH-key-only.
- **Cloud-init material TTL & fail-early:** Before `ProvisionVmJob` or `ReinstallVmJob` builds the instance spec for a `cloud_init` VM with a password (`guest_password_set = true`), `AccessMaterialProvider::extendTtl()` refreshes `expires_at` if the hash is still present so delayed image pulls or queue backlogs do not drop the password. If the hash has already been purged or is missing, the job fails early with `ACCESS_MATERIAL_EXPIRED` without creating the hypervisor instance.
- Because Ognivo cannot verify completion inside an agentless guest, `AccessProvisionJob` transitions the VM to `access_status = applied_unverified`.
- **Incus config retention:** For the `cloud_init` access method, the SHA-512 crypt (`$6$rounds=...`) password hash remains in the instance's Incus configuration (`cloud-init.user-data` or `cloud-init.vendor-data`), so it is visible to Incus administrators and included in instance exports. The `exec` access method does not write password hashes to Incus instance config.

### Explicit Image Alias Resolution (`cloud_init_alias_override`)
Ognivo **never** blindly appends `/cloud` to image names. Whenever cloud-init is required (agentless `cloud_init` fallback, tenant `cloud_init.user-data`, any instance on a `manual` IP pool, or a `virtual-machine` on a `routed` IP pool):
- If the profile has `has_cloud_init = false`, the request is rejected with HTTP `422` and error code `IMAGE_CLOUD_INIT_REQUIRED`.
- If `has_cloud_init = true` and `cloud_init_alias_override` is configured (for example `ubuntu/24.04/cloud` on an image named `ubuntu/24.04`), that override alias is passed to Incus; otherwise the base image `name` is used as-is.

---

## 2. Password Modes & One-Time Reveal

Provisioning (`POST /api/v1/vms`) and reinstall (`POST /api/v1/vms/{vm}/action` with `action: "reinstall"`) accept:

| Field | Values | Default | Rules |
| :--- | :--- | :--- | :--- |
| `password_mode` | `generate`, `custom`, `none` | `generate` | `none` requires at least one `ssh_key_ids` entry and `ssh_server != absent` |
| `password` | string (`12`–`128` chars) | `null` | Required when `password_mode = custom`; immediately hashed to `$6$rounds=5000$` |
| `ssh_key_ids` | array of integer IDs (max `50`) | `[]` | Must belong to the instance owner; rejected if profile has `ssh_server = absent` |
| `cloud_init.user-data` | string (max `64 KB`) | `null` | Optional custom cloud-init payload; allowed for admins, or for non-admins only when `allow_tenant_cloud_init` is `true` (otherwise `422 CLOUD_INIT_NOT_ALLOWED`; see [Section 9](#9-custom-tenant-cloud-init-allow_tenant_cloud_init--sectioned-create-instance-form)) |

### One-Time Reveal & Idempotency Replay Behavior
- **`generate` mode:** `GuestPasswordHasher::generatePlaintext()` generates a **20-character** cryptographically random password from an unambiguous URL-safe alphabet (`ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_`).
- **Single HTTP reveal:** The plaintext `generated_password` is returned **once** in the immediate JSON response of `POST /api/v1/vms`, `POST /api/v1/vms/{vm}/action` (`reinstall`), or `POST /api/v1/vms/{vm}/access/password`, accompanied by the `Cache-Control: no-store` response header.
- **No persistence & redacted idempotency replay:** Every endpoint returning `generated_password` attaches `idempotency:redact=generated_password`. Before `IdempotencyMiddleware` stores the response in `idempotency_keys`, it strips `generated_password` (`secrets_redacted = true`). If the same `Idempotency-Key` is replayed later, the response omits `generated_password` and sets `"password_already_revealed": true`.
- **`custom` mode:** Accepts `12`–`128` characters. Ognivo never returns custom passwords in API responses.
- **Ephemeral `access_provisions` TTL & cleanup:** The `$6$` hash stored in `access_provisions` is encrypted with `APP_KEY` and expires after `ACCESS_MATERIAL_TTL_MINUTES` (default `30` minutes). It is nullified as soon as `AccessProvisionJob` consumes it (or when the instance is provisioned/reinstalled), and expired rows are scrubbed every 5 minutes by `php artisan access:purge-expired`.

> [!NOTE]
> The legacy screenshot [`docs/assets/provision-instance-modal.png`](../assets/provision-instance-modal.png) is outdated: it predates the guest access controls (two-card Password / SSH key login-method selector, inline SSH key creation, and one-time reveal modal), the sectioned `CreateVmModal` layout, the conditional dual-stack IPv6 **Network** section, and the gated **Advanced** custom cloud-init section.

---

## 3. Tenant SSH Key Vault (`/ssh-keys`)

Tenants manage reusable SSH public keys at **`/ssh-keys`** (API: `/api/v1/ssh-keys`), and can also add keys inline directly inside the **Deploy Instance** (`CreateVmModal`) and **Reinstall Instance** (`ReinstallVmModal`) forms via `InlineAddSshKeyForm` without leaving the modal—inline-created keys are saved to the vault and automatically checked for the current instance.

### Endpoints
| Method & Path | Purpose |
| :--- | :--- |
| `GET /api/v1/ssh-keys` | List the authenticated user's SSH keys (`id`, `name`, `public_key`, `fingerprint`, timestamps) |
| `POST /api/v1/ssh-keys` | Validate, normalize, and store an OpenSSH public key (`201 Created`) |
| `DELETE /api/v1/ssh-keys/{sshKey}` | Delete the key from the vault and detach `ssh_key_vm` pivot rows (`200 OK`) |

### Accepted Key Algorithms & Validation (`SshPublicKeyParser`)
`SshPublicKeyParser` parses and validates the OpenSSH wire payload in pure PHP:
- **Accepted key types:**
  - `ssh-ed25519` (32-byte Ed25519 public key)
  - `ecdsa-sha2-nistp256`, `ecdsa-sha2-nistp384`, `ecdsa-sha2-nistp521`
  - `ssh-rsa` with modulus **>= 3072 bits** (smaller RSA keys are rejected)
- **Rejected inputs:** Private key headers (`-----BEGIN`, `PRIVATE KEY`), embedded newlines (`\n`/`\r`), ASCII control characters, invalid base64 or malformed wire payloads, and duplicate fingerprints per user (`uk_ssh_keys_user_fingerprint`).
- Stored fingerprints use standard OpenSSH `SHA256:<base64>` formatting.

### Managed `authorized_keys` Block & Manual Key Preservation
When Ognivo synchronizes SSH keys onto an `exec`-capable instance (`GuestAccessService::syncAuthorizedKeys()`):
1. It resolves the target user's UID, GID, and home directory via `getent passwd <default_user>`.
2. It ensures `<home>/.ssh` exists with mode `0700` and `<home>/.ssh/authorized_keys` is written with mode `0600`, owned by the target user's UID/GID.
3. Only the delimited block is replaced:
   ```text
   # BEGIN OGNIVO MANAGED KEYS
   ssh-ed25519 AAAAC3... user@workstation
   # END OGNIVO MANAGED KEYS
   ```
   Any keys added manually by the tenant outside those markers are preserved verbatim. If the synced key list is empty, the managed block is removed while manual keys remain intact. Every write is read back and verified.
4. **Shadow account unlock (`SC-7`):** If `<default_user>` has a locked password field starting with `!` (such as `!` or `!!` on Alpine `/cloud` or Rocky `/cloud`) and at least one SSH key is being applied, `GuestAccessService` runs `chpasswd -e` with `<user>:*`. This keeps password authentication disabled while allowing SSH public-key authentication to succeed even on systems without PAM (`UsePAM no`).

### Behavior When Deleting a Vault Key
Deleting a key via `DELETE /api/v1/ssh-keys/{sshKey}` removes the key from the user's vault and cascades the `ssh_key_vm` pivot rows in Ognivo's database. It does **not** automatically push updates to already-running guests:
- To immediately revoke a deleted key from a running `exec`-capable instance, open the instance's SSH key management dialog (or call `PUT /api/v1/vms/{vm}/access/ssh-keys` with the desired remaining `ssh_key_ids`) to re-write `# BEGIN OGNIVO MANAGED KEYS`.
- Agentless `cloud_init` VMs cannot be updated post-creation; remove the key manually inside the guest (via the web console or SSH) or reinstall the instance.

---

## 4. Optional OpenSSH Server Installation (`ssh_server`)

Each `(image, instance_type)` profile specifies `ssh_server`:

| Mode | Meaning |
| :--- | :--- |
| `present` | OpenSSH is already baked into the image (recommended for custom golden images). Ognivo skips package installation. |
| `install` | Ognivo installs, enables, and starts OpenSSH during provisioning (`SshInstallSpec`). |
| `absent` | No SSH server provisioning; SSH keys (`ssh_key_ids`) are rejected and `capabilities.can_manage_keys` is `false`. |

### Catalog Images from `images.linuxcontainers.org`
Across tested `images.linuxcontainers.org` variants (`debian/12`, `ubuntu/24.04`, `alpine/3.21`, `rockylinux/9`, and their `/cloud` variants), none shipped `sshd` pre-installed. Consequently, upstream LinuxContainers catalog images normally require `ssh_server = install` if tenants expect SSH access.

### Supported `ssh_server = install` OS Families
`ImageProfileValidator` permits `ssh_server = install` only for distributions whose `GuestOsAdapterInterface::sshInstallSpec()` is defined:

| OS Family | Adapter | Package & Service Commands |
| :--- | :--- | :--- |
| **Debian / Ubuntu** | `DebianOsAdapter` / `UbuntuOsAdapter` | `DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 update && ... install -y openssh-server`, `systemctl enable --now ssh` (verifies `ssh` or `ssh.socket`) |
| **Alpine** | `AlpineOsAdapter` | `apk add --no-cache openssh` (with bounded retry backoff for `dhcpcd` IPv4 readiness on `/cloud`), `rc-update add sshd default`, `rc-service sshd start` |
| **RHEL / AlmaLinux / Rocky / CentOS / Fedora / Oracle / Amazon / openEuler** | `RhelOsAdapter` | `dnf install -y openssh-server`, `systemctl enable --now sshd` |
| **openSUSE / SUSE** | `SuseOsAdapter` | `zypper --non-interactive install -y openssh-server`, `systemctl enable --now sshd` |
| **Arch Linux** | `ArchOsAdapter` | `pacman -Sy --noconfirm openssh`, `systemctl enable --now sshd` |
| **Gentoo** | `GentooOsAdapter` | `emerge --quiet net-misc/openssh`, `rc-update add sshd default`, `rc-service sshd start` |

> [!IMPORTANT]
> - `ssh_server = install` requires outbound guest network connectivity to the OS package mirrors and working DNS on the IP pool. If Docker and Incus run on the same host, ensure `DOCKER-USER` permits `incusbr0` forwarding (see [Compute Node Setup — Docker `DOCKER-USER` Forwarding](../getting-started/compute-node-setup.md#docker-and-incus-on-the-same-host-docker-user-for-incusbr0)).
> - **Explicit `PasswordAuthentication` drop-in management:** Ognivo manages SSH password authentication exclusively via `/etc/ssh/sshd_config.d/00-ognivo-access.conf` (`PasswordAuthentication yes` or `no`), removes any legacy `99-ognivo-access.conf` best-effort, ensures `/etc/ssh/sshd_config` prepends `Include /etc/ssh/sshd_config.d/*.conf` so OpenSSH first-match-wins lexical evaluation takes precedence over cloud-image drop-ins (such as `50-cloud-init.conf` or `60-cloudimg-settings.conf`), validates with `sshd -t`, reloads `sshd`, and verifies the effective configuration via `sshd -T`. All other distribution and operator directives in `/etc/ssh/sshd_config` remain untouched.

---

## 5. Unified Non-Root `default_user` & `sudo` Policy, Warnings & Console Fallback

Ognivo applies a consistent non-root `default_user` and `sudo` policy across both LXC containers and KVM virtual machines:

### Non-Root User Discovery (`RemoteImageValidatorService`)
When an administrator clicks **Fill from remote** (or calls `POST /api/v1/admin/images/validate`), `RemoteImageValidatorService` inspects Simplestreams or Incus image metadata and delegates to `GuestOsResolver::suggestDefaultUser()`:
- Whenever a `/cloud` variant exists on the remote catalog (or the image itself uses a cloud variant or `cloud-images.ubuntu.com`), `RemoteImageValidatorService` recommends the distribution's non-root cloud user (`ubuntu`, `debian`, `alpine`, `rocky` / `cloud-user` for Rocky on `images.linuxcontainers.org`, `almalinux`, `centos`, `fedora`, `opensuse`, etc.) for **both** `container` and `virtual-machine` profiles—even when the base alias (e.g., `debian/12` or `alpine/3.21`) is queried. For openSUSE / SUSE (`SuseOsAdapter`), `opensuse` is also suggested when the variant is omitted (`null`).
- `root` is suggested only for non-cloud `/default` variants when no `/cloud` sibling exists.
- `DatabaseSeeder` seeds `ubuntu/24.04` (`ubuntu`), `debian/12` (`debian`), and `alpine/3.21` (`alpine`) as non-root `default_user` entries across both `container` and `virtual-machine` profiles.

### Unified `sudo` & Derived `ssh_password_auth` Policy
SSH password login is **derived** from the initial creation/reinstall choices rather than user-selectable (`ssh_password_auth` is exposed read-only on `VirtualMachineResource`):

```text
ssh_password_auth = (password is set AND no SSH keys were selected) AND (image profile ssh_server != absent)
```

For any non-root `default_user`, Ognivo creates the user if absent (`GuestAccessService::ensureUserExists()`), adds it to the OS sudo group (`sudo` or `wheel`), ensures `sudo` is installed, and writes `/etc/sudoers.d/99-ognivo-access` (`0440`, validated with `visudo -cf` after ensuring `/etc/sudoers` contains `#includedir /etc/sudoers.d` and validating `/etc/sudoers` with `visudo -cf /etc/sudoers`):

| Provisioning Mode | `ssh_password_auth` | `/etc/sudoers.d/99-ognivo-access` (`sudo` policy) | `/etc/ssh/sshd_config.d/00-ognivo-access.conf` | `cloud_init` fallback equivalent |
| :--- | :--- | :--- | :--- | :--- |
| **Password set, no SSH keys** (`ssh_server != absent`) | `true` | `<user> ALL=(ALL:ALL) ALL` (requires password for `sudo`) | `PasswordAuthentication yes` | `sudo: ALL=(ALL:ALL) ALL`, `ssh_pwauth: true` |
| **Password set + SSH keys** | `false` | `<user> ALL=(ALL:ALL) ALL` (requires password for `sudo`) | `PasswordAuthentication no` | `sudo: ALL=(ALL:ALL) ALL`, `ssh_pwauth: false` |
| **SSH-key-only** (`password_mode = none` with `ssh_key_ids`) | `false` | `<user> ALL=(ALL) NOPASSWD:ALL` (passwordless `sudo`) | `PasswordAuthentication no` | `sudo: ALL=(ALL) NOPASSWD:ALL`, `ssh_pwauth: false` |
| **Password set, `ssh_server = absent`** | `false` | `<user> ALL=(ALL:ALL) ALL` (requires password for `sudo`) | Not written (no `sshd`) | `sudo: ALL=(ALL:ALL) ALL`, `ssh_pwauth: false` |

- **Precedence:** Because OpenSSH evaluates directives first-match-wins in lexical order, `00-ognivo-access.conf` sorts first in `/etc/ssh/sshd_config.d/` (with `Include /etc/ssh/sshd_config.d/*.conf` prepended at the top of `/etc/ssh/sshd_config`), overriding cloud-image drop-ins such as `50-cloud-init.conf`. Conversely, `sudo` evaluates last-match-wins, so `99-ognivo-access` sorts last in `/etc/sudoers.d/` to override `90-cloud-init-users`.
- **Password reset (`resetPassword()`):** When a tenant sets or resets a password via `POST /api/v1/vms/{vm}/access/password` (`VmAccessService::resetPassword()`), Ognivo acquires the per-VM `GuestAccessLock`, applies the new password inside the guest, marks `guest_password_set = true`, and atomically increments `credential_revision`. A password reset only changes the account password: it does **not** modify `/etc/sudoers.d/99-ognivo-access`, `/etc/ssh/sshd_config.d/00-ognivo-access.conf`, or `ssh_password_auth`.

### Root Password Caveats & `access_warnings`
`VirtualMachineResource` exposes `access_warnings` (and `VirtualMachineStatusUpdated` broadcasts updates in real time) so tenants are alerted when custom/explicit `root` or `#cloud-config` profiles may behave unexpectedly:

| Warning Code | Trigger | What it means & how to connect |
| :--- | :--- | :--- |
| `root_ssh_password_may_be_refused` | A password was provisioned and the effective `default_user` is `root` (and `ssh_server != absent`) | Default OpenSSH ships `PermitRootLogin prohibit-password` (`without-password`). SSH password login as `root` is refused even though the password is valid for `su` and the serial console. Use **SSH keys** or the **Web Console** (or explicitly update `/etc/ssh/sshd_config` inside the guest). |
| `default_user_missing` | Tenant `#cloud-config` specifies an explicit `users:` list that omits both `default` and the profile's `default_user` | Ognivo did not inject credentials for an unlisted user (`SC-2`); verify the users defined in your custom `#cloud-config`. |
| `root_ssh_disabled` | Tenant `#cloud-config` sets `disable_root: true` while targeting `root` | Root login may be disabled by your custom cloud-init configuration. |

### Using the Web Console When SSH Password Login Is Refused
- **Containers & agent VMs (`exec` driver):** Open **Console** in Ognivo to launch an interactive root shell directly over Incus `/exec`—no guest password or `sshd` is needed.
- **Agentless VMs (`console` driver):** Open **Console** to attach to the `ttyS0` serial console and log in with `default_user` and your provisioned password. See [Interactive Web Terminal](console.md) for driver details.

---

## 6. Access Status Lifecycle

`virtual_machines.access_status` tracks the state of initial (or reinstalled) credential provisioning:

| Status | Meaning | Permitted actions |
| :--- | :--- | :--- |
| `pending` | Provisioning or `AccessProvisionJob` is in progress | Wait for completion; post-create password/key mutations return `422 ACCESS_PENDING` |
| `applied` | `exec` provisioning succeeded and was verified | Post-create password reset and SSH key sync available (if `Running` and `canExec`) |
| `applied_unverified` | Agentless `cloud_init` fallback payload was passed to Incus; cannot be verified from host | Serial console / SSH once cloud-init finishes; post-create `exec` actions unavailable (`no_agent`) |
| `failed` | `AccessProvisionJob` failed (see `access_error`) | Open **Web Console** for recovery or trigger **Retry** (`POST /api/v1/vms/{vm}/access/retry`) while `Running` |

### Stale Pending Sweep
During scheduled reconciliation (`php artisan vm:reconcile`), `VmReconciliationService::sweepStalePendingAccess()` scans `Running` instances stuck in `access_status = pending` for longer than `ACCESS_PROVISION_SWEEP_SECONDS` (default `120` seconds) and re-dispatches `AccessProvisionJob` using scalar IDs.

---

## 7. Post-Creation Actions & Reinstall

Every `VirtualMachineResource` includes a `capabilities` object so clients know which actions are currently allowed:

```json
{
  "can_reset_password": true,
  "can_manage_keys": true,
  "can_retry": false,
  "unavailable_reason": null,
  "ssh_server": "install"
}
```

Possible values for `unavailable_reason` are `"not_running"`, `"no_agent"`, `"access_pending"`, or `null`.

### Post-Creation Endpoints (`VmAccessController`)
All endpoints require an authenticated session cookie, `X-XSRF-TOKEN`, active user status, and `executeAction` authorization on the instance:

| Endpoint | Rate Limit | Request Body & Behavior |
| :--- | :--- | :--- |
| `POST /api/v1/vms/{vm}/access/password` | `5` / hour / instance (`vm-access-password-reset`) | `{ "password_mode": "generate" \| "custom", "password"?: "..." }`. Runs under `GuestAccessLock`, applies password via `GuestAccessService::setPassword()`, updates non-root `sudo` policy to `ALL=(ALL:ALL) ALL` (`configureSudoPolicy`), enables `PasswordAuthentication yes` (`configureSshPasswordAuth`), and verifies effective sshd policy (`verifySshEffectivePolicy`, returning `422 SSH_POLICY_NOT_EFFECTIVE` on mismatch) when `ssh_server != absent` before atomically incrementing `credential_revision` and recording `instance.access.password_reset`. Returns `200 OK` (`Cache-Control: no-store` and one-time `generated_password` when `generate`, redacted by `idempotency:redact=generated_password`). |
| `PUT /api/v1/vms/{vm}/access/ssh-keys` | `throttle:vm-actions` (`10` / min / user) | `{ "ssh_key_ids": [1, 2] }` (array up to `50` IDs owned by the VM owner; empty array clears managed keys). Rejected with `422 SSH_KEYS_NOT_SUPPORTED` if `ssh_server = absent`. Syncs guest `authorized_keys` before updating `ssh_key_vm` and auditing `instance.access.ssh_keys_changed` (fingerprints only). |
| `POST /api/v1/vms/{vm}/access/retry` | `throttle:vm-actions` | Re-dispatches `AccessProvisionJob` (`202 Accepted`) when `status = running` and `access_status = failed`. Returns `422 ACCESS_MATERIAL_EXPIRED` if the initial password material in `access_provisions` is missing or past `expires_at` (use password reset or reinstall instead). Uses `idempotency:redact=generated_password`. |

### Reinstall Re-Provisioning (`POST /api/v1/vms/{vm}/action`)
When calling `POST /api/v1/vms/{vm}/action` with `action: "reinstall"`:
- Accepts `os_image` (optional), `ssh_key_ids`, `password_mode` (`generate` | `custom` | `none`, defaulting to `generate`), `password`, and `cloud_init.user-data` (non-admins are rejected with `422 CLOUD_INIT_NOT_ALLOWED` on `cloud_init.user-data` when `allow_tenant_cloud_init` is `false`; in the UI, `ReinstallVmModal` reuses `AccessCredentialsControl` with `testIdPrefix="reinstall-vm"`, pre-selecting `vm.ssh_keys` if already attached or `resolveDefaultAccessSelection(sshKeys)` otherwise, and shows the cloud-init input only for administrators or when `allow_tenant_cloud_init` is enabled).
- Validates target image capability profiles (`IMAGE_CLOUD_INIT_REQUIRED` if cloud-init is required by pool mode or `user-data` but unsupported) and `#cloud-config` conflicts (`422 ACCESS_CONFLICT`, e.g. `ssh_pwauth: false` combined with a password).
- Inside the transaction, increments `credential_revision`, resets `access_status = pending`, `access_progress = null`, `access_error = null`, `access_applied_at = null`, updates `default_user`, `access_warnings`, `ssh_key_vm`, and creates a fresh `AccessProvision` row (if a password was supplied/generated).
- `ReinstallVmJob` accepts scalar IDs only (`$vmId`, `$osImage`, `$sshUser`) and dispatches `AccessProvisionJob` upon `completeReinstall()`.
- Returns one-time `generated_password` with `Cache-Control: no-store` and `idempotency:redact=generated_password`.

---

## 8. Security & Secret Boundaries

Ognivo isolates guest credentials from persistent storage, logs, queues, and replay caches:
- **Plaintext & `$6$` hash boundaries:** Detailed in [Security Architecture — Guest Instance Credential Secret-Handling Boundaries](../architecture/security-and-audit.md#13-guest-instance-credential-secret-handling-boundaries) and [SECURITY.md](../../SECURITY.md#guest-instance-credential-handling).
- **Redaction & log scrubbing:** `AuditRedactor::REDACTED_KEYS` and `SensitiveContextTap` scrub `hashed_passwd`, `passwd`, `generated_password`, `ssh_authorized_keys`, `chpasswd`, `password`, `cloud_init`, and `user-data` from audit rows and all Monolog log channels.
- **Agentless `cloud-init` fallback caveat (`U1`):** On agentless VMs (`access_method = cloud_init`), Incus requires credentials at boot through cloud-init metadata (`cloud-init.user-data` or `cloud-init.vendor-data`). Ognivo embeds the derived **`$6$rounds=5000$` SHA-512 crypt hash** (never the plaintext password) and SSH public keys into the Incus instance config / `agent:config` ISO. That `$6$` hash remains readable in Incus instance configuration on the hypervisor until overwritten or the instance is deleted or reinstalled. For strict post-boot secret scrubbing on hypervisor configs, prefer `exec`-capable images (`container` or `has_agent = true` VMs).

---

## 9. Custom Tenant Cloud-Init (`allow_tenant_cloud_init`) & Sectioned Create-Instance Form

### Platform Gating (`allow_tenant_cloud_init`)
Ognivo separates **system-managed cloud-init** (used internally by `CloudConfigComposer` for agentless credential fallback and by `InstanceSpecBuilder` for guest networking) from **custom tenant-supplied `cloud_init.user-data`**:
- **Default (`false`):** `allow_tenant_cloud_init` is a boolean platform setting stored in `system_settings` (`SystemSetting::isTenantCloudInitAllowed()`, default `false`).
- **Non-admin enforcement:** When `allow_tenant_cloud_init` is `false`, non-admin users cannot supply non-empty `cloud_init.user-data` on instance creation (`POST /api/v1/vms`) or reinstall (`POST /api/v1/vms/{vm}/action` with `action: "reinstall"`). Requests containing `cloud_init.user-data` are rejected with **HTTP `422`**, error code **`CLOUD_INIT_NOT_ALLOWED`**, and validation error key **`cloud_init.user-data`**.
- **Administrators & system cloud-init:** Administrators are never blocked by `allow_tenant_cloud_init`. System-managed cloud-init generated by `CloudConfigComposer` for password/SSH key fallback and guest network configuration is unaffected regardless of the toggle value.
- **Discovery & management:** Clients read the active flag via `GET /api/v1/settings/public` (`allow_tenant_cloud_init`). Administrators update it via `PUT /api/v1/admin/settings` or in the admin UI under **Settings → General → Tenant Cloud-Init User Data** (`data-testid="settings-toggle-tenant-cloud-init"`). Every change is recorded in the audit log as `settings.updated`.

### Risk Note & Backend Validation Scope
> [!WARNING]
> Invalid or hostile `cloud_init.user-data` executes inside the tenant's own guest instance—not on the hypervisor host—but can still leave the instance unreachable (for example due to broken network configuration, a missing user or password, failed boot scripts, or stopping `sshd`), which may require recovery via the [Interactive Web Terminal](console.md) or a **Reinstall**.

Backend validation (`CloudConfigComposer::validateTenantUserData()`) verifies only:
1. Payload size (`<= 64 KB` / `65,536` bytes).
2. Safe YAML syntax when the payload begins with `#cloud-config` (plus access conflict checks such as `ssh_pwauth: false` paired with a password, returning `422 ACCESS_CONFLICT`).

Non-YAML payloads (such as `#!/bin/sh` scripts, `#include`, MIME multipart, or templates) are passed verbatim into `cloud-init.user-data`, with Ognivo's managed directives placed in `cloud-init.vendor-data`.

### Sectioned Create-Instance Form (`CreateVmModal`)
The **Deploy Instance** modal (`frontend/src/components/vms/CreateVmModal.tsx` and `frontend/src/components/vms/create/`) organizes provisioning fields into six sections:
1. **Basics** *(always visible)*: Instance name and target compute node selector.
2. **Image** *(always visible)*: Compatible Linux OS image selector (with inline search filtering when more than four Linux images are available).
3. **Size** *(always visible)*: VPS plan catalog selector (with admin-only custom resource override toggle).
4. **Access & Credentials** *(collapsible, `create-vm-access-section`)*: Powered by the shared `AccessCredentialsControl` (`frontend/src/components/vms/create/AccessCredentialsControl.tsx`, also used by `ReinstallVmModal`), replacing the legacy 3-way selector with **two mutually exclusive login-method cards**:
   - **Password** (`create-vm-access-method-password`): Uses a generated random password (`password_mode: "generate"`) by default, with a **Set my own password** toggle (`password_mode: "custom"`, `12`–`128` characters) and no SSH key list. Never sends `ssh_key_ids`.
   - **SSH key** (`create-vm-access-method-ssh`): Shows the saved SSH key multi-select list and an always-available inline **Add SSH key** form (`InlineAddSshKeyForm`, auto-expanded when the vault is empty or toggled via `create-vm-add-ssh-key-toggle`). Keys added inline are saved to the `/ssh-keys` vault and auto-selected, and different keys can be chosen per instance. Sends `password_mode: "none"` with `ssh_key_ids` and never a `password`; password login is disabled and `sudo` is configured passwordless (`NOPASSWD:ALL`).
   - **Defaults (`resolveDefaultAccessSelection`):** If the user has no saved SSH keys, defaults to **Password** (`generate`); if saved keys exist, defaults to **SSH key** with the most recent key (highest `id`) pre-checked. Applied once per modal open (skipped if the user already interacted during that session).
   - **`ssh_server = absent`:** Disables the **SSH key** card, displays `create-vm-ssh-absent-notice`, and forces **Password** mode.
   - **Combining key + password:** Still supported after creation via **Reset Password** / **Manage SSH Keys** (`POST /api/v1/vms/{vm}/access/password`, `PUT /api/v1/vms/{vm}/access/ssh-keys`) or directly via the provisioning/reinstall API.
   - **Live summary (`buildAccessSummary`):** Displays `Generated password`, `Custom password`, or `SSH key (<count>) · password disabled`, alongside `user: <default_user>`.
5. **Network** *(collapsible, conditional, `create-vm-ipv6-option`)*: Dual-stack IPv6 opt-in checkbox and quota check. Rendered **only** when the selected compute node (or at least one active node when using auto-placement) reports IPv6 support (`ip_families_available` includes `6`).
6. **Advanced** *(collapsible, conditional, `create-vm-advanced-section`)*: Custom `cloud_init.user-data` editor with an unreachable-instance warning banner. Rendered **only** to administrators or when `allow_tenant_cloud_init` is enabled. When custom cloud-init is not permitted for the signed-in user, the frontend never includes `cloud_init` in create or reinstall payloads.
