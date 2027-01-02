# Quickstart Guide

Detailed step-by-step walkthrough from a fresh `git clone` to a fully initialized and running **Ognivo** environment.

---

## 1. Prerequisites

Ensure the following tools are installed on your host machine:

- **Docker Engine** `24.0+`
- **Docker Compose v2** (`docker compose`, `2.20+`)
- **GNU Make**
- **OpenSSL** and **Bash** (used to generate cryptographic secrets)
- **Free Host Ports:**
  - **Development:** `80` (Nginx HTTP), `3000` (Next.js HMR), `8080` (Reverb WS), `3306` (`127.0.0.1` MySQL)
  - **Production:** `80` (HTTP redirect & health probe), `443` (Nginx HTTPS)

---

## 2. Clone & Initialize Cryptographic Secrets

Clone the repository and generate your environment files:

```bash
git clone https://github.com/ognivo-io/ognivo.git ognivo
cd ognivo

# Generate .env.development and .env.production from *.example templates
make secrets
```

### What `make secrets` does:
Runs [`scripts/gen-secrets.sh`](../../scripts/gen-secrets.sh), which creates `.env.development` and `.env.production` (if missing), creates a convenience symlink `backend/.env -> ../.env.development` for host CLI/IDE tooling, and populates cryptographically random secrets:
- **Application & Reverb keys:** `APP_KEY` (AES-256-CBC), `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `NEXT_PUBLIC_REVERB_APP_KEY`
- **MySQL credentials:** `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `DB_MIGRATION_PASSWORD`
- **Audit subsystem keys:** `AUDIT_DB_PASSWORD`, `AUDIT_MAINT_DB_PASSWORD`, `AUDIT_HMAC_KEY` (64-hex-char SHA-256 HMAC key), `AUDIT_PSEUDONYM_SALT`

> [!NOTE]
> - **Idempotent by design:** Running `make secrets` multiple times will **never** overwrite existing valid secrets.
> - **Auto-triggered:** Running `make up-dev`, `make up-prod`, `make build-dev`, or `make build-prod` automatically runs `make secrets` if the corresponding `.env.*` file does not exist yet.
> - **Applying `.env` changes / key rotations:** Whenever you manually edit `.env.development` or `.env.production` or rotate keys, run `make up-dev` or `make up-prod` (or `docker compose restart frontend` when restarting the frontend process) so the containers pick up the updated environment variables. Frontend configuration is runtime-driven (Node.js reads container environment variables upon request and feeds `<ConfigProvider>` and `GET /api/v1/config`), so `make build-prod` is not required.

---

## 3. Initial Build & First-Time Startup

> [!IMPORTANT]
> ### Does `make up-dev` / `make up-prod` build Docker images automatically?
> - **Yes, on first run:** If the local Docker images (`ognivo-backend`, `ognivo-frontend`, `ognivo-console-proxy`) do not exist yet, running `make up-dev` or `make up-prod` will **automatically build them** before starting the containers.
> - **When to run `make build-dev` or `make build-prod` explicitly:** Once the images exist locally, Docker Compose reuses them on subsequent `make up-*` runs. Run `make build-dev` or `make build-prod` whenever you pull updates that modify a `Dockerfile`, `composer.json`, `package.json`, or application source code. Changing environment variables in `.env` only requires restarting or recreating the containers (`make up-prod` / `make up-dev` or `docker compose restart frontend`), without `make build-prod`.

Choose either **Option A (Development)** or **Option B (Production)** below. Starting one environment automatically stops the other to prevent host port conflicts.

---

### Option A: Development Environment (First-Time Setup)

Ideal for local evaluation, feature development, and testing with pre-seeded demo data and live hot-reloading.

#### Step 1: Start the Development Stack
```bash
make up-dev
```

#### What happens automatically under the hood on first boot:
1. **Image Build:** Docker Compose builds `ognivo-backend:dev`, `ognivo-frontend:dev`, and `ognivo-console-proxy:dev` (if not already built).
2. **Database & Cache Init:** `ognivo-db-dev` (MySQL 8.4) initializes the `ognivo` database and runs [`docker/mysql-init/01-create-users.sh`](../../docker/mysql-init/01-create-users.sh) to provision the application, migration, and audit DB users.
3. **Backend Dependencies & Migrations:** Once MySQL and Redis report `healthy`, `ognivo-backend-dev` runs [`backend/docker-entrypoint.sh`](../../backend/docker-entrypoint.sh):
   - Installs PHP Composer dependencies into `backend/vendor/` automatically if missing on the host bind mount.
   - Runs `php artisan migrate --force` and applies audit table privileges via `php artisan audit:grants --force`.
   - Runs `php artisan db:seed --force` to populate demo accounts, quota tiers, fake hypervisor nodes, and a default IPv4 subnet pool.
4. **Daemons & Web Server:** `queue-worker`, `queue-worker-heavy`, `scheduler`, `incus-events`, `reverb`, `console-proxy`, `frontend` (Next.js Turbopack), and `webserver` (Nginx) start up.

#### Step 2: Sign In to the Web Panel
Wait ~20–30 seconds on the very first run for MySQL initialization and migrations to finish (check with `make ps`), then open:

- **Web Panel URL:** `http://localhost` *(via Nginx; required for same-origin session cookies and CSRF)*
- **Interactive API Docs (OpenAPI):** `http://localhost/docs/api` (and `http://localhost/docs/external-api` for external integrations)
- **Health Check:** `http://localhost/up`

| Role | Email | Password | Quota Tier |
| :--- | :--- | :--- | :--- |
| **Administrator** | `admin@ognivo.local` | `password` | **Performance Unlimited** (`∞` resources) |
| **Customer** | `customer@ognivo.local` | `password` | **Standard Tier** (`3` VMs, `6` vCPU, `8 GB` RAM) |

![Ognivo Web Panel](../assets/dashboard-overview.webp)

> [!CAUTION]
> **Local Machine Only:** The development stack (`make up-dev`) seeds well-known demo credentials and enables debug tooling. Never run `make up-dev` on a public internet-facing server — always use `make up-prod` for remote or production deployments.

👉 *For full details on seeded hypervisors, IP pools, and local ports, see [Development Environment](development.md).*

---

### Option B: Production Environment (First-Time Setup)

Production installations use the one-command [`install.sh`](installation.md#5-production-install) bootstrapper or the manual `.env.production` workflow, followed by the guided [First-Run Setup Wizard](setup-wizard.md) (`/admin/setup`).

- **One-command installer, unattended env vars & manual steps:** [Installation Guide](installation.md#5-production-install)
- **Guided first-run configuration (Platform, SMTP, Images, Compute Node, Quotas):** [First-Run Setup Wizard](setup-wizard.md)
- **Real TLS certificates & day-2 operations:** [Production Deployment](../operations/production.md)

---

## 4. Day-to-Day Lifecycle Commands

| Action | Development | Production |
| :--- | :--- | :--- |
| **Start Stack** *(auto-builds if missing)* | `make up-dev` | `make up-prod` |
| **Rebuild Images** *(after dependency/code changes)* | `make build-dev` | `make build-prod` |
| **Check Container Status & Health** | `make ps` | `make ps` |
| **Follow Live Container Logs** | `make logs-dev` | `make logs-prod` |
| **Stop Stack** | `make down-dev` | `make down-prod` |
| **Wipe DB Volume & Re-seed Fresh Dev** | `make reset-dev` | *N/A (protected)* |

---

## 5. Where to Go Next

- **Development Topology & Seed Data:** [development.md](development.md)
- **Production Deployment & TLS Setup:** [../operations/production.md](../operations/production.md)
- **All CLI & Makefile Commands:** [../operations/commands.md](../operations/commands.md)
- **Environment Variables & Key Rotation:** [../operations/configuration.md](../operations/configuration.md)
- **Onboarding Incus/LXD Nodes:** [../features/host-onboarding.md](../features/host-onboarding.md)
- **Troubleshooting Common Issues:** [../operations/troubleshooting.md](../operations/troubleshooting.md)
