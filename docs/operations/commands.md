# Commands Reference

Reference of all **Makefile**, **Docker Compose**, **Laravel Artisan**, and container inspection commands.

> [!NOTE]
> The Makefile and `scripts/gen-secrets.sh` need **Bash** and **OpenSSL** on the host. On Windows, run everything inside WSL2.

---

## 1. Makefile Targets (Recommended)

The root [`Makefile`](../../Makefile) manages secret initialization, prevents dev/prod port collisions, and wraps common container workflows.

| Command | Description |
| :--- | :--- |
| `make help` | Print summary of all available Makefile targets |
| `make secrets` | Idempotently generate missing secrets and audit keys in `.env.development` and `.env.production`. Existing values are preserved |
| `make build-dev` | Build the development images (`ognivo-backend:dev`, `ognivo-frontend:dev`, `ognivo-console-proxy:dev`) |
| `make build-prod` | Build the self-contained production images (`ognivo-backend:prod`, `ognivo-frontend:prod`, `ognivo-console-proxy:prod`) |
| `make build-all` | Build both development and production images |
| `make up-dev` | Start the development stack in detached mode (auto-stops production if it is running) |
| `make up-prod` | Start the production stack in detached mode over HTTPS (auto-stops development if it is running) |
| `make down-dev` | Stop and remove development containers (volumes are kept) |
| `make down-prod` | Stop and remove production containers (volumes are kept) |
| `make migrate-dev` (alias `make migrate`) | Run `php artisan migrate --force` and `php artisan audit:grants --force` in the development backend |
| `make seed-dev` (alias `make seed`) | Run the idempotent database seeders (`php artisan db:seed --force`) in the development backend |
| `make reset-dev` | Stop all containers, delete the **development** database volume (`ognivo_db_data_dev`), and start a fresh dev stack. Production data volumes are never touched |
| `make logs-dev` | Stream real-time logs from all development containers |
| `make logs-prod` | Stream real-time logs from all production containers |
| `make ps` | List status and health of all `ognivo-*` containers |
| `make openapi` | Analyze API routes and export the OpenAPI 3.1 JSON specification to `backend/api.json` |

> [!CAUTION]
> `make reset-dev` permanently deletes the development database, including any data you created in the demo environment. Check what it will remove first with `docker volume ls -q | grep -E '_db_data_dev$'`.

Notes:

- `make up-dev`, `make up-prod`, `make build-*`, `make migrate-dev`, `make seed-dev` and `make reset-dev` create the missing `.env.*` file(s) they need automatically.
- Starting one environment stops the other, so they never fight over ports. `make up-dev` and `make up-prod` also restart the Nginx container so it picks up fresh upstream addresses.
- **Override files.** If `docker-compose.dev.override.yml` or `docker-compose.prod.override.yml` exists in the repository root, the Makefile adds it automatically (`-f` flag) to every dev or prod command. Use it for local changes such as custom certificate mounts (see [Production Deployment](production.md#method-b-mount-lets-encrypt-directories-via-docker-composeprodoverrideyml)) or restricting dev ports to `127.0.0.1`. Override files are not committed.
- After editing `.env.development` or `.env.production`, run `make up-dev` or `make up-prod` so containers are recreated with the new values. See [Configuration](configuration.md#3-environment-variables-reference).

---

## 2. Native Docker Compose Commands

If running `docker compose` directly without `make`:

### Development
```bash
docker compose -f docker-compose.dev.yml --env-file .env.development build
docker compose -f docker-compose.dev.yml --env-file .env.development up -d
docker compose -f docker-compose.dev.yml --env-file .env.development down
```

### Production
```bash
docker compose -f docker-compose.prod.yml --env-file .env.production build
docker compose -f docker-compose.prod.yml --env-file .env.production up -d
docker compose -f docker-compose.prod.yml --env-file .env.production down
```

> [!NOTE]
> These commands do not include override files or the "stop the other environment" step that the Makefile performs. If you use an override file, add `-f docker-compose.<env>.override.yml` after the base `-f`. Never run the dev and prod stacks at the same time, because both publish ports `80`.

---

## 3. Laravel Artisan & Maintenance Commands

Run inside the backend container: `ognivo-backend` (production) or `ognivo-backend-dev` (development). The examples below use the production name; replace it with `ognivo-backend-dev` in development.

```bash
# Open an interactive shell inside the backend container
docker exec -it ognivo-backend-dev bash

# General form
docker exec -it ognivo-backend php artisan <command> [arguments] [options]
```

### 3.1 Setup & Safety

| Command | Description |
| :--- | :--- |
| `admin:create {email} [--name=] [--password=] [--if-none-exists]` | Create an administrator with the `admin` role and unlimited quotas. A 16-character password is generated and printed when `--password` is omitted. With `--if-none-exists`, exits `0` without changes if any administrator already exists |
| `app:check-production-config` | Validate that no unsafe defaults, placeholder secrets, loopback URLs, or `example.com` placeholder `APP_URL` hosts are in use. Runs automatically on production container start and exits with code `1` on failure |
| `app:reencrypt-secrets [--dry-run] [--include-users] [--status]` | Re-encrypt all encrypted database attributes (including `WebhookEndpoint` signing secrets), user secrets, and the SMTP password with the current `APP_KEY`. Accepts `--dry-run` to simulate, `--include-users` to force immediate migration of user secrets, and `--status` to inspect key migration status. Used during [key rotation](configuration.md#6-app_key-rotation-procedure). Exits 0 on success, 1 on failure. |
| `auth:purge-legacy-tokens [--dry-run] [--force]` | One-time upgrade command to delete legacy database-backed Sanctum personal access tokens after migrating to browser cookie authentication. `--dry-run` counts tokens without deleting; `--force` skips the confirmation prompt |
| `auth:reset-2fa {email} [--force]` | Reset two-factor authentication and invalidate all active sessions for a user or locked-out administrator. Records `auth.two_factor.artisan_reset` as `actor_type = 'system'` |
| `auth:prune-two-factor-codes [--chunk=500]` | Delete expired, consumed, or invalidated `two_factor_email_codes` older than 24 hours in bounded chunks |
| `idempotency:prune` | Delete expired `idempotency_keys` records (`expires_at <= now()`) in bounded chunks of 1,000 rows |
| `migrate --force` | Run database migrations (done automatically when `RUN_MIGRATIONS=true`) |
| `optimize:clear`, `optimize` | Clear and rebuild Laravel caches (production) |
| `scramble:analyze` | Analyze API routes and surface any OpenAPI documentation generation issues |
| `scramble:export [--path=api.json]` | Export the OpenAPI 3.1 specification to a JSON file |
| `scramble:cache`, `scramble:clear` | Warm or invalidate the cached OpenAPI specification |

```bash
docker exec -it ognivo-backend php artisan admin:create admin@yourdomain.com --name="Super Admin"
docker exec -it ognivo-backend php artisan admin:create admin@yourdomain.com --name="Super Admin" --if-none-exists
docker exec -it ognivo-backend php artisan admin:create admin@yourdomain.com --name="Super Admin" --password="YourStrongPasswordHere"
docker exec -it ognivo-backend php artisan app:check-production-config
docker exec -it ognivo-backend php artisan app:reencrypt-secrets --dry-run
docker exec -it ognivo-backend php artisan app:reencrypt-secrets --include-users
docker exec -it ognivo-backend php artisan app:reencrypt-secrets --status
docker exec -it ognivo-backend php artisan auth:purge-legacy-tokens --dry-run
docker exec -it ognivo-backend php artisan auth:purge-legacy-tokens --force
docker exec -it ognivo-backend php artisan idempotency:prune
docker exec -it ognivo-backend php artisan optimize:clear && docker exec -it ognivo-backend php artisan optimize
docker exec -it ognivo-backend php artisan scramble:analyze
docker exec -it ognivo-backend php artisan scramble:export --path=api.json
docker exec -it ognivo-backend php artisan scramble:cache && docker exec -it ognivo-backend php artisan scramble:clear
```

### 3.2 Hypervisors (Incus / LXD)

| Command | Description |
| :--- | :--- |
| `incus:generate-cert [--days=365] [--force]` | Generate or rotate the panel's self-signed mTLS client certificate. `--force` rotates even when an active certificate exists |
| `incus:listen [host] [--once]` | Listen to Incus lifecycle events over WebSocket and sync VM states. Runs continuously in the `incus-events` container. `host` is a host ID or name. `--once` runs a single pass over active hosts and exits |
| `vm:reconcile [host]` | Compare VMs in the database with the Incus nodes and record drift (including `pool_mismatch`). `host` (ID or name) limits it to one node |
| `vps:reconcile-plan-changes` | Sweep stale `pending` / `applying` VPS plan changes and expire `awaiting_authorization` requests past timeout. See [VPS Plan Reconciliation](vps-plan-reconciliation.md) |
| `snapshots:sync [host]` | Synchronize virtual machine snapshots from hypervisor backup targets to detect out-of-band snapshot changes. host (ID or name) limits it to one node |
| `snapshots:run-scheduled` | Dispatch due automatic (`scheduled`) snapshots for eligible plan-backed VMs in `running` or `stopped` state |
| `volumes:sync [host]` | Reconcile custom storage volumes and VM disk device attachments against hypervisor hosts (`orphan_volume`, `volume_missing_on_host`, `volume_missing_in_db`, `volume_attachment_mismatch`). `host` (ID or name) limits it to one node |
| `vm:sweep-stale-provisioning [--max-age-seconds=]` | Fail and compensate VMs stuck in `provisioning` past the job deadline. `--max-age-seconds` overrides the cutoff |
| `access:purge-expired` | Scrub expired ephemeral encrypted guest password material from `access_provisions` in bounded chunks |
| `hosts:sync-resources [host]` | Sync CPU, RAM, `server_version`, and all storage pools (`host_storage_pools`) from hypervisors for hosts with `discovered` or `unknown` capacity (never overwrites manual CPU/RAM or per-pool `manual_total_gb`) |
| `hosts:backfill-pins [--force]` | Compute and store `server_public_key_pin` (SPKI hash) for existing hosts from their stored server certificate. `--force` overwrites existing pins |
| `hypervisor:cleanup-cert-keys` | Remove leftover `panel_cert_*.key` files from storage and temporary directories |
| `images:verify-catalog [--skip-disabled] [--id=]` | Verify allowlist catalog images against their remote servers (simplestreams, Incus, LXD) and report reachability or missing aliases |
| `ipam:check-family-consistency` | Verify IPAM Invariant I3: confirm every `ip_allocations.ip_version` matches its `ip_pools.ip_version`. Exits non-zero on any mismatch |
| `metrics:collect` | Dispatch per-node metric collection jobs across active hypervisors when `metrics.enabled` (`METRICS_ENABLED`) is enabled |

```bash
docker exec -it ognivo-backend php artisan incus:generate-cert --force
docker exec -it ognivo-backend php artisan vm:reconcile eu-west-1
docker exec -it ognivo-backend php artisan access:purge-expired
docker exec -it ognivo-backend php artisan vps:reconcile-plan-changes
docker exec -it ognivo-backend php artisan snapshots:sync eu-west-1
docker exec -it ognivo-backend php artisan snapshots:run-scheduled
docker exec -it ognivo-backend php artisan volumes:sync eu-west-1
docker exec -it ognivo-backend php artisan hosts:sync-resources eu-west-1
docker exec -it ognivo-backend php artisan hosts:backfill-pins
docker exec -it ognivo-backend php artisan images:verify-catalog
docker exec -it ognivo-backend php artisan images:verify-catalog --skip-disabled
docker exec -it ognivo-backend php artisan images:verify-catalog --id=1
docker exec -it ognivo-backend php artisan ipam:check-family-consistency
docker exec -it ognivo-backend php artisan metrics:collect
```

### 3.3 Audit Log

| Command | Description |
| :--- | :--- |
| `audit:grants [--force]` | Idempotently configure table-level MySQL grants for the audit users and enforce strict permissions. `--force` skips the confirmation prompt |
| `audit:seal` | Seal eligible audit rows into chained HMAC blocks |
| `audit:verify [--last=N]` | Verify seals, row hashes and HMAC signatures. `--last=N` checks only the N most recent seals |
| `audit:prune` | Archive and delete audit logs older than `AUDIT_RETENTION_DAYS` and scrub attempted-login emails after `AUDIT_ATTEMPTED_EMAIL_DAYS` |
| `audit:pseudonymise {userId}` | Scrub personal data and pseudonymise audit records of a deleted user, without breaking seal verification |

```bash
docker exec -it ognivo-backend php artisan audit:grants --force
docker exec -it ognivo-backend php artisan audit:seal
docker exec -it ognivo-backend php artisan audit:verify
docker exec -it ognivo-backend php artisan audit:verify --last=10
docker exec -it ognivo-backend php artisan audit:prune
docker exec -it ognivo-backend php artisan audit:pseudonymise 42
```

See [Security & Audit](../architecture/security-and-audit.md) for what each step does.

### 3.4 Scheduled Tasks

The `scheduler` container runs `php artisan schedule:work` and triggers these tasks automatically. You normally never need to run them by hand.

| Task | Frequency | Notes |
| :--- | :--- | :--- |
| `vm:reconcile` | Every 5 minutes | Drift detection (runs in background, without overlapping) |
| `vps:reconcile-plan-changes` | Every 5 minutes | Re-dispatches stale `pending`, reconciles stale `applying`, and cancels expired `awaiting_authorization` plan changes (`withoutOverlapping(10)`) |
| `vm:sweep-stale-provisioning` | Every 5 minutes | No overlapping runs |
| `access:purge-expired` | Every 5 minutes | Scrubs expired ephemeral access material from `access_provisions` (`withoutOverlapping()`) |
| IP cooldown cleanup (`ipam:prune-cooling`) | Every minute | Returns expired `cooling` IPs to the pool; the only mechanism that deletes expired cooling IPs (read endpoints do not) |
| `metrics:collect` | Every minute | Dispatches per-node collection jobs when `metrics.enabled` is on |
| `idempotency:prune` | Hourly | Deletes expired `idempotency_keys` records in bounded chunks (`withoutOverlapping()`) |
| `auth:prune-two-factor-codes` | Hourly | Deletes expired, consumed, or invalidated 2FA email codes older than 24 hours (`withoutOverlapping()`) |
| `audit:seal` | Every minute | No overlapping runs |
| `audit:verify` | Hourly | Emails active admins when verification fails |
| `hosts:sync-resources` | Hourly | No overlapping runs |
| `snapshots:sync` | Hourly | Synchronize external snapshot changes from hypervisors (runs in background, without overlapping) |
| `snapshots:run-scheduled` | Hourly | Dispatch due automatic snapshots for eligible plan-backed VMs (`withoutOverlapping(15)->runInBackground()`) |
| `volumes:sync` | Hourly | Reconcile custom storage volumes and attachments between DB and hypervisors (runs in background, without overlapping 15 min) |
| `audit:prune` | Daily | |
| Panel certificate expiry warning (`WarnExpiringPanelCertificateJob`) | Daily | Warns before the panel mTLS certificate expires |
| Image catalog health (`images:verify-catalog`) | Daily | Warns if remote images are retired, unreachable, or missing |

### 3.5 Background Daemons

These run as separate containers, started by Compose. They are listed for reference and are not started by hand.

| Container (prod / dev) | Command |
| :--- | :--- |
| `ognivo-queue` / `ognivo-queue-dev` | `php artisan queue:work --queue=high,metrics,default --verbose --tries=3 --timeout=120 --max-time=3600` |
| `ognivo-queue-heavy` / `ognivo-queue-dev-heavy` | `php artisan queue:work --queue=heavy,default --verbose --tries=3 --timeout=600 --max-time=3600` |
| `ognivo-scheduler` / `ognivo-scheduler-dev` | `php artisan schedule:work` |
| `ognivo-incus-events` / `ognivo-incus-events-dev` | `php artisan incus:listen` |
| `ognivo-reverb` / `ognivo-reverb-dev` | `php artisan reverb:start --host=0.0.0.0 --port=8080` |

---

## 4. Database & Redis CLI Inspection

```bash
# Connect to MySQL CLI (Dev / Prod)
docker exec -it ognivo-db-dev mysql -u ognivo_user -p ognivo
docker exec -it ognivo-db mysql -u ognivo_user -p ognivo

# Check Redis connectivity (Dev / Prod)
docker exec -it ognivo-redis-dev redis-cli ping
docker exec -it ognivo-redis sh -c 'redis-cli -a "$REDIS_PASSWORD" ping'
```

> [!NOTE]
> In production Redis requires a password, so a bare `redis-cli ping` returns `NOAUTH`. The command above runs inside the container through `sh -c`, so `$REDIS_PASSWORD` is read from the container's environment, not from your host shell. The development Redis has no password.

---

## 5. Container Names Reference

| Service | Production Container | Development Container |
| :--- | :--- | :--- |
| **Nginx Reverse Proxy** | `ognivo-nginx` | `ognivo-nginx-dev` |
| **Backend API (PHP-FPM)** | `ognivo-backend` | `ognivo-backend-dev` |
| **Frontend (Next.js)** | `ognivo-frontend` | `ognivo-frontend-dev` |
| **Database (MySQL 8.4)** | `ognivo-db` | `ognivo-db-dev` |
| **Cache & Broker (Redis 7)** | `ognivo-redis` | `ognivo-redis-dev` |
| **WebSockets (Reverb)** | `ognivo-reverb` | `ognivo-reverb-dev` |
| **Queue Worker (Fast)** | `ognivo-queue` | `ognivo-queue-dev` |
| **Queue Worker (Heavy)** | `ognivo-queue-heavy` | `ognivo-queue-dev-heavy` |
| **Task Scheduler** | `ognivo-scheduler` | `ognivo-scheduler-dev` |
| **Incus Events Listener** | `ognivo-incus-events` | `ognivo-incus-events-dev` |
| **Console Proxy** | `ognivo-console-proxy` | `ognivo-console-proxy-dev` |
| **Time-Series Metrics (VictoriaMetrics)** | `ognivo-victoriametrics` | `ognivo-victoriametrics-dev` |
| **TLS bootstrap (one-shot)** | `ognivo-cert-init` | *(not used)* |