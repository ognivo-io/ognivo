# Manual QA & API Verification Guide

End-to-end (E2E) manual verification workflows and ready-to-run `curl` API recipes for **Ognivo**. For seeded accounts, quota groups, and nodes, see [Development Environment](../getting-started/development.md#3-seeded-demo-data).

---

## 1. End-to-End (E2E) Browser Scenarios

Open the development panel at **`http://localhost`**.

### Scenario A: Theme Switching (Light, Dark & OS Default)
1. On first visit without saved preferences, the UI inspects `prefers-color-scheme` and matches your OS theme.
2. Click the **Theme Toggle** in the top navigation bar and switch between **Light** (`#f8fafc`) and **Dark** (`#090d16`).
3. Verify the preference persists in `localStorage` (`theme_mode`).

### Scenario B: Bilingual Internationalization (`en` & `bg`)
1. On first visit, the UI inspects `navigator.languages` and loads Bulgarian (`bg`) if matched, falling back to English (`en`).
2. Click the **Language Toggle** (Globe icon) in the top navbar and switch to **Български (BG)**.
3. Verify that all headings, quota cards, tables, and modals translate immediately and API requests include `Accept-Language: bg` and `X-Locale: bg`.

### Scenario C: Dynamic Dashboard Scope (Cluster vs. Tenant Quotas)
1. Log in as Administrator (`admin@ognivo.local` / `password`).
2. With **All Tenants** selected, the top 4 cards show **Cluster Overview** (total instances, vCPU, RAM, and storage across all tenants).
3. Select a specific tenant from the **Filter Tenant** dropdown (e.g., `Demo Customer`): the top cards immediately switch to that tenant's quota limits and live consumption (displaying `∞ Unlimited` for `-1` limits).

### Scenario D: Instance Lifecycle & Pause / Freeze (Runtime)
1. On any `Running` instance, click **Pause / Freeze Instance** (Pause icon) and confirm in the dialog.
2. Verify the instance transitions to `Paused / Frozen` (amber badge) via real-time WebSocket event.
3. Click **Start** (Play icon) to resume the instance back to `Running`.

### Scenario D2: Administrative Suspension Lock, Tenant Read-Only, Session Invalidation & Console Teardown
1. Log in as Administrator and click **Suspend (Lock)** on a running customer instance. Select a reason (e.g., `abuse`), enter an internal note, and confirm:
   - Verify the instance displays the **Suspended (Locked)** badge alongside runtime status, stops asynchronously via `EnforceVmSuspensionJob` (`high` queue), and emits `vm.admin_suspended`.
   - Verify any active customer console session for that instance is terminated (`terminal.session.closed` with `reason: vm_suspended`).
2. Log in as the owning customer:
   - Confirm the locked banner shows the reason but **never** displays the internal admin note, actor ID, or source.
   - Confirm all mutating actions (lifecycle, console, boot log, password reset, SSH keys, snapshots, plan change, volume attach/detach/resize) are disabled in the UI and return `403 Forbidden` via API.
3. As Administrator, suspend a customer account with a reason and internal note via **Users & Quotas**:
   - Confirm an existing customer browser session is immediately invalidated (`401` via bumped `session_version`).
   - Confirm all unlocked instances receive `account_suspended` locks while individually locked instances preserve their original reason/note.
4. Reactivate the customer account:
   - Confirm only `account_suspended` instances are unlocked (and remain `stopped`), while individually locked instances stay locked.

### Scenario E: Quota Groups & Multi-Tenant Synchronization
1. Log in as Administrator and navigate to **Users & Quotas** (`/users`).
2. Click **Quota Groups & Plans** to inspect `Standard Tier` (`★ Default`), `Developer Tier`, and `Performance Tier`.
3. Edit any Quota Group and save: all tenants assigned to that group immediately receive the updated resource boundaries.
4. In the Create/Edit User modal, verify that individual quota inputs are locked while a preset Quota Group is selected, and unlock only when **No Group (Custom)** is chosen.

### Scenario F: Multi-Region Host Nodes & Ranged IPAM Pools
1. Open **Compute Nodes** (`/nodes`) from the Admin sidebar to inspect or onboard nodes (`eu-west-1`, `us-east-1`, `bg-sofia-1`):
   - Verify the **mTLS Panel Client Certificate** card (**Download .crt**, **Rotate**, and **Revoke Old Certificate** during rotation).
   - Filter the **Compute Nodes** table by keyword search (name, region, endpoint URL, fingerprint), connection/trust status, active state, and driver.
2. Navigate to **Networking & IPAM** (`/networking`) and click **Create Subnet Pool**:
   - Assign the pool to a specific host node (`host_id` is required).
   - Choose `routed`, `bridged`, `macvlan`, or `manual` mode (provide `parent_interface` for non-manual modes), run **Preflight Check** to verify hypervisor reachability and parent NIC existence/type, and open **View Pool & IPs** (`PoolDetailModal`) to inspect pool addresses and free IPs.

### Scenario G: Virtual Machine Snapshots
1. Log in as Customer (`customer@ognivo.local` / `password`), open any instance details modal, and select the **Snapshots** tab.
2. Observe the quota counter (`0 / 3 Snapshots Used`).
3. Click **+ Create Snapshot**, enter `pre-release-baseline`, and submit:
   - Status starts as `creating` with a spinner and transitions to green `ready` via WebSocket push.
4. Test **Restore** (reverts state and returns to `ready`) and **Delete** (removes snapshot and frees quota headroom).

### Scenario H: Interactive Web Console & Tenant Privacy Boundary
1. **As Workload Owner (`customer@ognivo.local`):**
   - Click **Console** on a running instance.
   - Verify the `xterm.js` terminal connects (`Connected` badge), echoes shell commands, supports **Fullscreen**, **Boot Log** viewing, and **Reconnect**.
2. **As Administrator (`admin@ognivo.local`):**
   - Attempt to open a tenant's console or call `POST /api/v1/vms/{id}/console`.
   - Confirm access is rejected with `403 Forbidden` (*"Console access is restricted to the workload owner only. Administrators are denied guest access."*) and logged in the Audit Log as `vm.action.denied` (`console.ticket`).

### Scenario I: Table Row Actions (Kebab Menu)
Verify all 12 checks in both **Light** and **Dark** themes and in both **English (`en`)** and **Bulgarian (`bg`)**:
1. **Viewport flip & portal unclipping:** Open `⋮` on the last row of a table and on a 1–2 row table; confirm the menu portals above card boundaries without clipping and flips upward when space below is insufficient.
2. **Stacked Escape inside modals:** Open **VM Details** (`VmDetailsModal`) → **Snapshots** tab → `⋮`; confirm the menu renders above the modal (`z-[90]`), pressing **Escape** once closes only the menu, and pressing **Escape** a second time closes `VmDetailsModal`.
3. **Scroll dismissal vs. internal menu scroll:** Confirm scrolling the page, scrolling a table horizontally, or scrolling a modal body closes an open `⋮` menu, whereas scrolling *inside* a height-clamped `⋮` menu (small viewport) does **not** close it.
4. **Outside click & trigger toggle:** Confirm clicking outside closes the menu, and clicking the same `⋮` trigger while open closes it cleanly without reopening.
5. **Close-before-confirm ordering:** Select **Delete**, **Stop**, or **Restore** from `⋮`; confirm the dropdown closes first so `ConfirmModal` (`z-[100]`) opens over a clean page.
6. **Keyboard & ARIA navigation:** `Tab` to `⋮` and press `Enter` (or `ArrowDown`) to open with focus on the first item; verify `ArrowDown`/`ArrowUp` wrap, `Home`/`End` jump, `Tab` and `Escape` close and return focus to `⋮`, and `aria-disabled="true"` items remain focusable and expose their disabled reason.
7. **Host-unavailable disabled tooltips:** On an instance whose compute node is unreachable/unavailable, verify disabled inline actions (**Console**, **Details**, **Snapshots**) and disabled `⋮` menu actions display the host-unavailable tooltip.
8. **Hidden loading indicator on `⋮`:** On **Compute Nodes** (`/nodes`), trigger **Sync from hypervisor** from `⋮`; confirm the `⋮` trigger displays a spinning loader until sync finishes (note: VM **Start** opens `ConfirmModal` and displays its loading spinner inside the confirmation dialog).
9. **Severity ordering & visual marking:** Confirm destructive `critical` actions (**Delete**, **Restore**, **Force release**) appear last, separated by a divider when preceded by other items, with red icon + red text at rest; `disruptive` actions (**Stop**, **Restart**, **Suspend**) display amber icons with neutral text.
10. **Sticky Actions column & dark-mode hover:** Narrow the browser window to scroll tables horizontally; confirm the **Actions** column stays pinned with its left border/shadow and that hovering a row in Dark mode shows no background seam between the row and the sticky cell.
11. **Real-time WebSocket updates while open:** Trigger a real-time VM status change while its `⋮` menu is open; confirm the menu updates in place (or closes cleanly if empty) without console errors.
12. **Role & status matrix:** Verify expected inline buttons vs. `⋮` menu items across all VM states (`running`, `stopped`, `suspended`, `provisioning`, `failed`, `deleting`, `deleted`, host unreachable), user states (`active`, `suspended`, `inactive`, `pending`, `deleting`, `deletion_failed`, admin/self), compute nodes, admin IP allocations (lone `⋮`), and global/per-VM snapshots (lone `⋮`).

### Scenario J: Instance Access, SSH Keys & Capability Profiles
1. **Admin capability profiles:** Open **OS Images** (`/images`), click **Add Image**, enter `ubuntu/24.04` (`https://images.linuxcontainers.org`, `simplestreams`), and click **Fill from remote** (`POST /api/v1/admin/images/validate`). Confirm separate **Container** and **Virtual Machine** capability sections populate (`has_cloud_init`, `cloud_init_alias_override`, `has_agent`, `ssh_server`, `default_user`) and badges render in the catalog table.
2. **Customer SSH Key Vault (`/ssh-keys`):** Log in as Customer (`customer@ognivo.local` / `password`), navigate to **SSH Keys** (`/ssh-keys`), add a valid `ssh-ed25519` key (verify `SHA256:...` fingerprint), and confirm invalid/private keys are rejected.
3. **Provisioning & one-time reveal:** Create an instance using the **Password** login-method card (`password_mode = generate`). Confirm the one-time `generated_password` reveal dialog displays the password once with a copy action, and is never shown again after closing or on `Idempotency-Key` replay (`password_already_revealed: true`).
4. **Post-creation access actions (including combining key + password):** On a running `exec`-capable instance in **VM Details**, test **Manage SSH Keys** (`PUT /api/v1/vms/{id}/access/ssh-keys`) and **Reset Password** (`POST /api/v1/vms/{id}/access/password`) to attach keys alongside a password, and test **Reinstall** (`password_mode`, `ssh_key_ids`, `credential_revision` increment).
5. **Failed-access recovery:** When an instance enters `access_status = failed`, confirm the banner displays `access_error`, links to **Web Console**, and offers **Retry Access** (`POST /api/v1/vms/{id}/access/retry`).

### Scenario K: Tenant Cloud-Init Gating & Sectioned Create-Instance Form
1. **Default disabled state (`allow_tenant_cloud_init = false`) & tenant UI/API block:**
   - Verify `GET /api/v1/settings/public` returns `"allow_tenant_cloud_init": false`.
   - Log in as Customer (`customer@ognivo.local` / `password`) and open **Deploy Instance** (`CreateVmModal`): verify **Basics**, **Image**, and **Size** are always visible, **Access & Credentials** (`create-vm-access-section`) is collapsible with a live summary, and **Advanced** (`create-vm-advanced-section`) is hidden (and `reinstall-vm-cloud-init-section` is also hidden in **Reinstall Instance**).
   - Call `POST /api/v1/vms` (or `POST /api/v1/vms/{id}/action` with `action: "reinstall"`) directly with non-empty `cloud_init.user-data`: confirm HTTP `422` with `code: "CLOUD_INIT_NOT_ALLOWED"` and `errors["cloud_init.user-data"]`.
2. **IPv6 Network section visibility:**
   - In **Deploy Instance**, select an IPv4-only compute node (`ip_families_available` excludes `6`) and confirm the **Network** (`create-vm-ipv6-option`) section is hidden.
   - Select an IPv6-capable node (`ip_families_available` includes `6`) and confirm the **Network** section appears with the dual-stack IPv6 checkbox.
3. **Admin always allowed while disabled:**
   - Log in as Administrator (`admin@ognivo.local` / `password`) while `allow_tenant_cloud_init` is still `false`.
   - Open **Deploy Instance** (and **Reinstall Instance**): confirm **Advanced** (`create-vm-advanced-section`) is visible with the unreachable-instance warning, and creating/reinstalling an instance with valid `#cloud-config` `user-data` succeeds (`202`).
4. **Admin enables `allow_tenant_cloud_init` & tenant allowed:**
   - In **Settings → General**, enable **Tenant Cloud-Init User Data** (`data-testid="settings-toggle-tenant-cloud-init"`) and save (`PUT /api/v1/admin/settings`).
   - Verify `GET /api/v1/settings/public` returns `"allow_tenant_cloud_init": true`, and **Audit Log** (`/audit`) records `settings.updated` with `allow_tenant_cloud_init` changing `false -> true`.
   - Log back in as Customer (`customer@ognivo.local`), confirm **Advanced** now renders in **Deploy Instance** (and **Reinstall Instance**) with the warning banner, and verify creating/reinstalling an instance with valid `#cloud-config` `user-data` succeeds (`202`). Restore the toggle to `false` when finished.

### Scenario L: Two-Card Access Selector, Inline SSH Key Creation & Reinstall Parity
1. **Default selection without saved keys:**
   - Ensure the signed-in user has no saved SSH keys in `/ssh-keys`. Open **Deploy Instance** (`CreateVmModal`) and expand **Access & Credentials**.
   - Confirm **Password** (`create-vm-access-method-password`) is pre-selected (`Generated password`), no SSH key list is visible, and toggling **Set my own password** reveals the `12`–`128`-character custom password input.
2. **Inline SSH key creation & SSH-only provisioning:**
   - Click the **SSH key** card (`create-vm-access-method-ssh`). Confirm the inline **Add SSH key** form (`create-vm-add-ssh-key-form`) opens automatically when the vault is empty (and can be opened/closed anytime via `create-vm-add-ssh-key-toggle`).
   - Add a valid `ssh-ed25519` key inline: confirm it is saved to `/ssh-keys` and automatically checked, and submit.
   - Verify the request sends `password_mode: "none"` and `ssh_key_ids` (no `password`), and that inside the guest password login is disabled and `sudo` does not prompt for a password (`NOPASSWD:ALL`).
3. **Default selection with existing keys & per-instance key selection:**
   - Add a second SSH key, then open **Deploy Instance** again without interacting during key load.
   - Confirm **SSH key** is pre-selected by default with the most recent key (highest `id`) checked, and the Access summary shows `SSH key (1) · password disabled`.
   - Select a different key (or multiple keys) for this instance and confirm only the checked key(s) are sent; switching back to **Password** omits `ssh_key_ids`.
4. **`ssh_server = absent` disables SSH key card:**
   - Select an OS image whose capability profile sets `ssh_server = absent`.
   - Confirm the **SSH key** card is disabled (`create-vm-ssh-absent-notice` visible) and **Password** mode is enforced.
5. **Reinstall parity (`ReinstallVmModal`):**
   - Open **Reinstall Instance** on an existing instance and confirm the same two-card selector (`reinstall-vm-access-method-password`, `reinstall-vm-access-method-ssh`) and inline **Add SSH key** form (`reinstall-vm-add-ssh-key-form`) are rendered, pre-selecting the instance's attached keys (or `resolveDefaultAccessSelection` when none are attached).

### Scenario M: VPS Plans, Online Plan Changes, Metrics, Dual-Stack IPv6 & Integrations
1. **VPS Plans & Online Plan Changes (`/admin/plans`, `/plans`):** Create and publish a VPS plan in **Admin → VPS Plans** (`/admin/plans`), provision an instance from `/plans`, and submit an online plan change from **VM Details** (`ChangePlanModal` preview + `202` async execution).
2. **Instance Historical Metrics:** Open **VM Details → Metrics** on a running instance and verify `1h`–`30d` SVG charts render without errors (`METRICS_ENABLED=true`).
3. **Dual-Stack IPv6 IPAM:** Create an IPv6 pool paired with a compatible IPv4 pool on the same host/mode, verify the **Network** section appears in **Deploy Instance**, and inspect non-free / exact IPv6 lookups in **PoolDetailModal**.
4. **External Integrations (`/integrations`):** Create a scoped `srv_` Service Token (verify one-time reveal and `403` on missing ability), test `GET /api/v1/external/plans` with `Authorization: Bearer srv_<secret>`, and verify `/docs/external-api` loads.

---

## 2. API Verification via `curl`

Ognivo's first-party web API uses cookie-based Sanctum stateful sessions rather than user API tokens (`Authorization: Bearer ...` headers are rejected with `401` on first-party routes; external billing integrations use scoped `srv_` `ServiceToken`s strictly under `/api/v1/external/*`).

- **Session cookies & security:** `POST /api/v1/login` sets an `httpOnly`, `SameSite=Strict` session cookie (`ognivo_session` in development, `__Host-ognivo_session` in production) and returns `{ "user": ... }` with no token. A cookie jar holds a live authenticated session—never share it, and delete `"$JAR"` (`rm -f "$JAR"`) when finished.
- **`Origin` header:** Stateful requests require an `Origin` (or `Referer`) header whose host matches `SANCTUM_STATEFUL_DOMAINS` (which includes `localhost` in development) so Sanctum treats the request as stateful.
- **`X-XSRF-TOKEN` header:** State-changing requests (`POST`, `PUT`, `PATCH`, `DELETE`) require `X-XSRF-TOKEN` set to the URL-decoded `XSRF-TOKEN` cookie obtained from `GET /sanctum/csrf-cookie`; missing or mismatched tokens return `419`.
- **Dev vs. Prod base URL:** Use `BASE=http://localhost` locally and `BASE=https://panel.example.com` in production (add `-k` to `curl` only if testing against self-signed TLS certificates).

### 2.1 Session Setup & Authentication (Cookie Jar + CSRF)
```bash
BASE=http://localhost            # production: https://panel.example.com (add -k for self-signed certs)
JAR=$(mktemp)                    # cookie jar; delete it when done (rm -f "$JAR")

xsrf() {                         # current CSRF token, URL-decoded
  awk '$6=="XSRF-TOKEN"{print $7}' "$JAR" | tail -n1 | python3 -c 'import sys,urllib.parse;print(urllib.parse.unquote(sys.stdin.read().strip()))'
}

api() {                          # usage: api METHOD /path [json-body]
  curl -s -b "$JAR" -c "$JAR" -X "$1" "$BASE/api/v1$2" \
    -H "Origin: $BASE" -H "Accept: application/json" -H "Content-Type: application/json" \
    -H "X-XSRF-TOKEN: $(xsrf)" ${3:+-d "$3"}
}

# Log in (sets the httpOnly session cookie; the response contains the user and no token)
curl -s -o /dev/null -c "$JAR" -H "Origin: $BASE" "$BASE/sanctum/csrf-cookie"
api POST /login '{"email":"admin@ognivo.local","password":"password"}'

# Following calls reuse the cookie jar
api GET /me
```

To switch accounts (for example, to test tenant-scoped actions as `customer@ognivo.local`), log out and log back in or use a separate cookie jar:
```bash
api POST /logout
```

### 2.2 Quota Groups Management
```bash
# List Quota Groups
api GET /admin/quota-groups

# Update a Quota Group (automatically syncs all assigned tenants)
api PUT /admin/quota-groups/1 '{
  "name": "Standard Tier (Upgraded)",
  "description": "Upgraded base plan",
  "max_vms": 5,
  "max_cpu_cores": 8,
  "max_ram_mb": 16384,
  "max_storage_gb": 200,
  "max_ips": 3,
  "max_snapshots": 5
}'
```

### 2.3 Host Nodes & IP Pools
```bash
# List active compute nodes
api GET /hosts

# Filter compute nodes as admin (search, status, is_active, driver)
api GET "/admin/hosts?search=Frankfurt&status=ok&is_active=true&driver=fake"

# Filter virtual machines by host node
api GET "/vms?host_id=1"
```

### 2.4 Virtual Machine Snapshots
```bash
# List snapshots for VM #1 (with quota metadata)
api GET /vms/1/snapshots

# Create a manual snapshot asynchronously (202 Accepted)
api POST /vms/1/snapshots '{"name": "daily-backup-01"}'

# Restore a ready snapshot (202 Accepted)
api POST /vms/1/snapshots/1/restore

# Delete a snapshot (202 Accepted)
api DELETE /vms/1/snapshots/1
```

#### Troubleshooting
- **`419` (CSRF token mismatch):** Refresh the CSRF cookie (`curl -s -o /dev/null -b "$JAR" -c "$JAR" -H "Origin: $BASE" "$BASE/sanctum/csrf-cookie"`) and retry.
- **`401` right after login:** Confirm `-H "Origin: $BASE"` is included and its host is listed in `SANCTUM_STATEFUL_DOMAINS`.
- **`401` / `403` later in a session:** Sessions expire after the 24-hour absolute cap or 120 minutes of inactivity; sign in again with `POST /api/v1/login`.

### 2.5 Interactive OpenAPI Documentation
- **First-Party Web API (Scramble UI):** `http://localhost/docs/api` (`http://localhost/docs/api.json`)
- **External Integration API (Scramble UI):** `http://localhost/docs/external-api` (`http://localhost/docs/external-api.json`)

**Access Control & Interactive Try-It:** Access is governed by the `viewApiDocs` authorization gate and Scramble environment flags. In `production`, `SCRAMBLE_ALLOW_PUBLIC=false` is the default, restricting `/docs/api` and `/docs/api.json` to authenticated users with the `admin` role (only `local` and `testing` environments allow public access when enabled). The interactive "Try it out" panel is also disabled by default (`SCRAMBLE_TRY_IT_ENABLED=false`).

**Automatic Updates:** The OpenAPI specification updates automatically. Dedoc Scramble statically analyzes PHP 8 controller route attributes (`Spatie\RouteAttributes\Attributes\*`), `FormRequest` validation rules, and `JsonResource` return types dynamically on request.

**Refreshing Caches:** If route or Scramble caching has been enabled, clear both caches so changes appear immediately:
```bash
docker exec ognivo-backend-dev php artisan route:clear && docker exec ognivo-backend-dev php artisan scramble:clear
```

**CLI Analysis & Export:** You can analyze routes for documentation issues and export `backend/api.json` locally using `make openapi`, or by running the Artisan commands directly:
```bash
docker exec ognivo-backend-dev php artisan scramble:analyze
docker exec ognivo-backend-dev php artisan scramble:export --path=api.json
```
CI automatically runs these checks and uploads the `openapi-spec` artifact on every push.

### 2.6 Instance Access & SSH Keys
```bash
# List and register a tenant SSH key
api GET /ssh-keys
api POST /ssh-keys '{"name":"workstation","public_key":"ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI... user@host"}'

# Provision with generated password + SSH key (returns one-time generated_password with Cache-Control: no-store)
api POST /vms '{"name":"web-01","vps_plan_id":1,"os_image":"debian/12","password_mode":"generate","ssh_key_ids":[1]}'

# Post-creation password reset (rate-limited to 5/hour/instance) and SSH key sync
api POST /vms/1/access/password '{"password_mode":"generate"}'
api PUT /vms/1/access/ssh-keys '{"ssh_key_ids":[1]}'

# Retry failed initial access provisioning (202 Accepted, or 422 ACCESS_MATERIAL_EXPIRED)
api POST /vms/1/access/retry
```

### 2.7 Two-Factor Authentication (2FA)
```bash
# Check current user's 2FA status and available methods
api GET /me/two-factor

# Start TOTP setup (returns local qr_svg_data_uri, otpauth_uri, manual_key with Cache-Control: no-store)
api POST /me/two-factor/totp/setup '{"current_password":"password"}'

# Confirm TOTP setup and receive 8 single-use recovery codes once
api POST /me/two-factor/totp/confirm '{"code":"123456"}'

# Complete a pending login challenge (after POST /api/v1/login returned two_factor_required: true)
api POST /login/two-factor '{"code":"123456"}'
api POST /login/two-factor '{"recovery_code":"XXXX-XXXX-XXXX"}'
api POST /login/two-factor/resend
api POST /login/two-factor/cancel

# Admin reset for another user's 2FA (self-reset returns 422)
api POST /admin/users/2/two-factor/reset
```

### Scenario N: Two-Factor Authentication (End-to-End Browser Checklist)
1. Open **Profile → Security (2FA)** and confirm **TOTP** is marked **Recommended** and **Email** is disabled if SMTP is not configured.
2. Enable **TOTP** using the local QR code or manual key, save the 8 one-time recovery codes, log out, and sign back in verifying protected routes are unreachable until the 2FA code succeeds.
3. Configure SMTP in **Settings → SMTP**, switch from TOTP to Email, and verify existing unused recovery codes remain valid.
4. Change account email or password in **Profile** and confirm 2FA verification is required.
5. Attempt to disable SMTP while an Email 2FA user exists and verify the warning confirmation modal displays the affected user count.
6. Impersonate the tenant as an admin and confirm the **Security (2FA)** tab is hidden and `/api/v1/me/two-factor` returns `403`.
7. Reset the tenant's 2FA from **Users** (or run `php artisan auth:reset-2fa`), and confirm all `auth.two_factor.*` labels appear in both English and Bulgarian in **Activity** (`/activity`) and **Audit Log** (`/audit`).

---

## 3. Live Incus Instance Access Integration Matrix

Before cutting a release or changing guest provisioning behavior, verify all four rows of the Spec 5.7 / `P8.4` integration matrix against a real **Incus 6.0+ LTS** compute node (with `genisoimage` and `DOCKER-USER` forwarding enabled per [Compute Node Setup](../getting-started/compute-node-setup.md)):

| Matrix Row | Target Profile & Workload | Expected Provisioning Path & Checks |
| :--- | :--- | :--- |
| **1. Container (`exec`)** | `container` (`debian/12` or `ubuntu/24.04`, `ssh_server = install`, non-root `default_user` such as `debian`/`ubuntu`) | `access_method = exec`, `access_status = applied`; one-time `generated_password` returned once (`Cache-Control: no-store`, `password_already_revealed: true` on `Idempotency-Key` replay); `$6$` hash applied via `/run` + `chpasswd -e`; SSH key placed inside `# BEGIN OGNIVO MANAGED KEYS` while preserving manual keys; `sshd` installed and `/etc/ssh/sshd_config.d/00-ognivo-access.conf` verified via `sshd -T` (leaving `/etc/ssh/sshd_config` directives intact aside from prepending `Include`); post-create password reset, SSH key sync, and `exec` Web Console all succeed. |
| **2. Agent VM (`exec`)** | `virtual-machine` (`has_agent = true`, e.g. `alpine/3.21` or `ubuntu/24.04`, `ssh_server = install`) | `access_method = exec`, `access_status = applied`; `agent:config` attached (`agent_requires_cdrom` when required); `isAgentReady()` waits for `processes > 0` across any early first-boot reboot; password (`$6$`), SSH key block (plus `!` -> `*` shadow unlock per `SC-7`), and OpenSSH install succeed; `capabilities.can_reset_password = true` and `can_manage_keys = true`. |
| **3. Agentless VM (`cloud_init` fallback)** | `virtual-machine` (`has_agent = false`, `has_cloud_init = true`, e.g. `ubuntu/24.04/cloud`) | `access_method = cloud_init`, `access_status = applied_unverified`; `cloud-init.user-data` carries `$6$` hash, SSH keys, and `packages`/`runcmd` (or `cloud-init.vendor-data` when tenant `user-data` is non-YAML); serial `console` login succeeds with provisioned password; `capabilities.unavailable_reason = "no_agent"` disables post-create password/key actions. |
| **4. Reinstall + Failure/Retry** | Reinstall with changed `password_mode` / `ssh_key_ids`; simulated `AccessProvisionJob` failure | `reinstall` increments `credential_revision`, resets `access_status = pending`, clears old progress, and dispatches `AccessProvisionJob` after `ReinstallVmJob::completeReinstall()`. Failed `exec` provisioning surfaces `access_status = failed` + `access_error`, recovers via `POST /api/v1/vms/{vm}/access/retry` (`202`), and returns `422 ACCESS_MATERIAL_EXPIRED` once `ACCESS_MATERIAL_TTL_MINUTES` elapses. |

### Running the Live Incus PHPUnit / Pest Suites
Live Incus tests are grouped under `live-incus` and skip automatically unless `OGNIVO_LIVE_INCUS_TEST=true` is set with an active `incus` or `lxd` `Host` in the database reachable over mTLS:

- **`backend/tests/Live/IncusGuestAccessLiveTest.php`:** Exercises `GuestAccessService` (`setPassword`, `syncAuthorizedKeys`, `ensureSshServer`, `sshd -T` untouched) directly against `debian/12` container and `alpine/3.21` agent VM on the target host.
- **`backend/tests/Live/IncusInstanceAccessMatrixLiveTest.php`:** Exercises the end-to-end 4-row instance access matrix (`exec` container, `exec` agent VM, `cloud_init` agentless VM, and reinstall + failure/retry) against the target host.
- **`backend/tests/Live/IncusGuestOsLiveTest.php`:** Smoke-tests `IncusDriver` VM creation and startup (`alpine/3.21/cloud`) against the target host.

Optional environment variables (documented in `.env.development.example` and [configuration.md](../operations/configuration.md#live-incus-qa-tests-development-only)) override host and subnet defaults:

- `OGNIVO_LIVE_INCUS_HOST`: Target `Host.name` in the database (defaults to the first active `incus`/`lxd` `Host`).
- `OGNIVO_LIVE_INCUS_CIDR`, `OGNIVO_LIVE_INCUS_GATEWAY`, `OGNIVO_LIVE_INCUS_FIRST_IP`, `OGNIVO_LIVE_INCUS_LAST_IP`: IPv4 pool parameters for `IncusInstanceAccessMatrixLiveTest` (defaults to the target host's active IPv4 `IpPool` in MySQL, or RFC 5737 `198.51.100.0/24` with gateway `198.51.100.1` and range `198.51.100.200`–`198.51.100.240`; row IPs derive dynamically as `first_usable + 1` through `+ 5`).
- `OGNIVO_LIVE_INCUS_TEST_IP`: Guest IPv4 address for `IncusGuestOsLiveTest` (defaults to `198.51.100.245`).

```bash
# Run all live Incus guest access tests (from backend/ or inside ognivo-backend-dev)
OGNIVO_LIVE_INCUS_TEST=true vendor/bin/pest --group=live-incus

# Run an individual live test file (optionally overriding host/subnet)
OGNIVO_LIVE_INCUS_TEST=true OGNIVO_LIVE_INCUS_HOST=my-incus-node vendor/bin/pest tests/Live/IncusGuestAccessLiveTest.php
OGNIVO_LIVE_INCUS_TEST=true vendor/bin/pest tests/Live/IncusInstanceAccessMatrixLiveTest.php
OGNIVO_LIVE_INCUS_TEST=true php artisan test tests/Live/IncusGuestOsLiveTest.php
```

---

### Scenario M: Admin Drift Management, Live Re-check & Safe Resource Release

1. **Sidebar Badge & Filtering (EN/BG, Light/Dark):**
   - Sign in as an admin with at least one unresolved `critical` drift (e.g. `orphan_instance`) and one `info` drift (`state_mismatch`).
   - Verify the **Drift** sidebar link shows a red badge matching the unresolved count, switching to amber when only `warning`/`info` drifts remain.
   - Filter by **Host**, **Kind**, **Severity**, and **Status** (`unresolved`, `resolved`, `all`), confirming critical-first ordering.
   - Toggle language between EN and BG and theme between Light and Dark; confirm plain-language descriptions, checklists, and modals render cleanly.
2. **Host & VM Indicators:**
   - Open **Compute Nodes** (`/nodes`) and confirm hosts with open drifts display a clickable `N drift` badge navigating to `/admin/drift?host_id=<id>`.
   - Open **Instances** (`/instances`) as admin and confirm VMs with `resources_held = true` or open drifts show a clickable badge navigating to `/admin/drift?vm_id=<id>`. Confirm non-admin tenants never see drift badges or `unresolved_drifts_count`.
3. **409 Guard & Confirm Absence Modal:**
   - On an open `orphan_instance` drift with `resources_held = true`, confirm **Dismiss Manually** is disabled with an explanatory tooltip, and calling `POST /api/v1/admin/drift/{id}/resolve` directly returns `409 Conflict`.
   - Click **Confirm Absence & Release Resources**, verify the submit button stays disabled until the checkbox is checked and `reason` is at least 5 characters, submit, and confirm the VM transitions to `deleted` with resources released.
4. **Live Re-check, State Sync & Impersonation Block:**
   - Click **Re-check** on an open drift and verify toast feedback and updated `last_rechecked_at`.
   - Click **Sync State from Incus** on a `state_mismatch` drift and verify VM status updates and `drift.state_synced` appears in the audit log.
   - Start impersonating a customer and confirm `POST /api/v1/admin/drift/{id}/{recheck,sync-state,resolve}` all return `403 Forbidden` and are audited as denied.
