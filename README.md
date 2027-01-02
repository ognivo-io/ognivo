# Ognivo

**Open-source, multi-tenant control plane for KVM virtual machines and LXC system containers on Incus.**

[![CI](https://img.shields.io/github/actions/workflow/status/ognivo-io/ognivo/ci.yml?label=CI)](https://github.com/ognivo-io/ognivo/actions)
[![Tag](https://img.shields.io/github/v/tag/ognivo-io/ognivo?include_prereleases&sort=semver)](CHANGELOG.md)
[![License: MIT](https://img.shields.io/badge/License-MIT-emerald.svg)](LICENSE)
[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)](https://laravel.com/)
[![Next.js 16](https://img.shields.io/badge/Next.js-16-000000?logo=next.js&logoColor=white)](https://nextjs.org/)

> [!WARNING]
> **Status: alpha (`1.0.0-alpha.2`).** Ognivo is not production-ready yet. APIs, configuration keys and the database schema may change without migration paths until 1.0. Keep external backups of anything you care about. See [Upgrading and backups](#upgrading-and-backups).

Ognivo lets you offer VPS-style hosting on your own **Incus** hypervisors. Customers get a self-service dashboard. Administrators get node, image, network and quota management. Everything is built around tenant isolation and a tamper-evident audit trail.

*Ognivo* (Огниво) is the Bulgarian word for a flint-and-steel fire starter.

| Dashboard Overview                                                                                                                 | Instance Provisioning & Access                                                                                                                                  | Compute Nodes & mTLS                                                                                                                                   | Dual-Stack IPAM Inspector                                                                                                                   |
|:----------------------------------------------------------------------------------------------------------------------------------:|:---------------------------------------------------------------------------------------------------------------------------------------------------------------:|:------------------------------------------------------------------------------------------------------------------------------------------------------:|:-------------------------------------------------------------------------------------------------------------------------------------------:|
| [<img src="docs/assets/dashboard-overview.webp" width="210" alt="Ognivo Dashboard Overview" />](docs/assets/dashboard-overview.webp) | [<img src="docs/assets/provision-instance-modal.webp" width="210" alt="Ognivo Instance Provisioning and Guest Access" />](docs/assets/provision-instance-modal.webp) | [<img src="docs/assets/compute-nodes-mtls.webp" width="210" alt="Ognivo Compute Nodes and Capacity Overcommit" />](docs/assets/compute-nodes-mtls.webp) | [<img src="docs/assets/ipam-pool-inspector.webp" width="210" alt="Ognivo Dual-Stack IPAM Pool Inspector" />](docs/assets/ipam-pool-inspector.webp) |
| **Historical Instance Metrics**                                                                                                    | **VPS Plans & Online Upgrades**                                                                                                                                 | **Live Web Terminal**                                                                                                                                  | **Snapshots**                                                                                                                 |
| [<img src="docs/assets/instance-metrics.webp" width="210" alt="Ognivo VictoriaMetrics Instance Telemetry" />](docs/assets/instance-metrics.webp) | [<img src="docs/assets/vps-plans-catalog.webp" width="210" alt="Ognivo Versioned VPS Plans Catalog" />](docs/assets/vps-plans-catalog.webp)                       | [<img src="docs/assets/web-terminal-console.webp" width="210" alt="Ognivo Live xterm.js Web Terminal" />](docs/assets/web-terminal-console.webp)         | [<img src="docs/assets/snapshots.webp" width="210" alt="Ognivo Snapshots" />](docs/assets/snapshots.webp) |

## Contents

- [Why Ognivo?](#why-ognivo)
- [Features](#features)
- [Quick Start](#quick-start)
- [Supported versions](#supported-versions)
- [Documentation](#documentation)
- [Known limitations](#known-limitations)
- [Roadmap](#roadmap)
- [Upgrading and backups](#upgrading-and-backups)
- [Security](#security)
- [Contributing](#contributing)
- [Technology stack](#technology-stack)
- [License](#license)

## Why Ognivo?

Ognivo is aimed at small hosting providers, labs and self-hosters who run Incus and want a multi-tenant panel with quotas, IP management and a web terminal, without adopting a full virtualization platform.
It is an open-source alternative to hosting panels such as SolusVM and Virtualizor, focused on Incus. It is not a replacement for general-purpose platforms like Proxmox VE and does not aim to be one.

## Features

- **Self-service instances:** KVM VMs and LXC containers with [SSH keys & one-time passwords](docs/features/instance-access.md), [web terminal](docs/features/console.md), [snapshots](docs/features/snapshots.md) (with per-pool storage safeguards), [storage volumes](docs/features/storage.md), and [metrics](docs/features/metrics.md)
- **Compute nodes & images:** [mTLS host onboarding](docs/features/host-onboarding.md) with certificate pinning, drift detection and reconciliation UI, and a curated [image catalog](docs/features/images.md)
- **Networking:** [IPv4 and dual-stack IPAM](docs/features/networking.md) across routed, bridged, macvlan, and manual modes
- **Plans & quotas:** [versioned VPS plans](docs/features/plans.md) with optional plan-based automatic snapshots, online upgrades/downgrades, and race-free quota tiers
- **Security & audit:** optional per-user [two-factor authentication (2FA)](docs/features/two-factor-authentication.md) (TOTP & email code), [tamper-evident audit log](docs/architecture/security-and-audit.md), and panel-enforced tenant terminal privacy
- **Integrations:** [domain events & webhooks](docs/extensions/index.md) plus a scoped [external billing API](docs/integrations/external-api.md) (FOSSBilling, WHMCS) with custom storage volume scopes (`volumes:read`, `volumes:write`)

Scope limits are listed under [Known limitations](#known-limitations).

## Quick Start

Ognivo runs entirely inside Docker Compose containers — you do **not** need PHP, Node.js, MySQL, Redis, or VictoriaMetrics installed on your host machine.

**Host requirements:** Root access (`sudo`), Docker 24+, Docker Compose v2 (`2.20+`), GNU Make, Bash, OpenSSL, `curl`, Git, and free TCP ports `80` and `443`.

```bash
curl -fsSL https://raw.githubusercontent.com/ognivo-io/ognivo/1.0.0-alpha.3/install.sh | sudo bash
```

The installer validates prerequisites, collects your public hostname/IP and administrator email via `/dev/tty`, generates isolated production secrets in `/opt/ognivo/.env.production` (mode `0600`), creates a SAN-matching self-signed TLS certificate, starts the hardened production stack, verifies health and audit integrity, and prints the initial administrator password once. Sign in to launch the guided **First-Run Setup Wizard** (`/admin/setup`).

> [!NOTE]
> **Replace the self-signed TLS certificate** before exposing the panel to users. Copy your trusted certificate chain and private key (e.g., Let's Encrypt or a custom CA) into `/opt/ognivo/docker/certs/` and reload Nginx without downtime:
> ```bash
> sudo cp /path/to/fullchain.pem /opt/ognivo/docker/certs/server.crt
> sudo cp /path/to/privkey.pem   /opt/ognivo/docker/certs/server.key
> sudo chmod 644 /opt/ognivo/docker/certs/server.crt
> sudo chmod 600 /opt/ognivo/docker/certs/server.key
> sudo docker exec ognivo-nginx nginx -s reload
> ```
> See [Installing Real TLS Certificates](docs/operations/production.md#4-installing-real-tls-certificates-lets-encrypt--custom-ca) for Certbot hooks and bind-mount options.

*Contributing or testing locally?* See the [Development Environment](docs/getting-started/development.md) guide.

### Next steps & full guides

- **Unattended mode, inspect-before-run & manual production install:** [Installation Guide](docs/getting-started/installation.md)
- **Guided first-run configuration:** [First-Run Setup Wizard](docs/getting-started/setup-wizard.md)
- **Production deployment (TLS replacement & day-2 operations):** [Production Deployment Guide](docs/operations/production.md)
- **Connecting an Incus hypervisor:** [Compute Node Setup](docs/getting-started/compute-node-setup.md)
- **Day-to-day commands & troubleshooting:** [Commands Reference](docs/operations/commands.md) and [Troubleshooting](docs/operations/troubleshooting.md)

## Supported versions

- **Incus 6.0+ LTS** is the officially supported platform. Container and VM orchestration, snapshots and terminal streaming are tested against it. Automatic live guest-agent detection in the web terminal (`instance-agent-started`) requires Incus 6.23+; on earlier versions such as 6.0 LTS, the terminal falls back to the serial console during boot and users click **Reconnect** once the guest agent is ready.
- **LXD** is experimental and best-effort. Core operations share API compatibility, but production deployments should use Incus.

## Documentation

| Section                   | Guides                                                                                                                                                                                                                                                                                                                                                                                                                   |
|:------------------------- |:------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Getting started           | [Installation](docs/getting-started/installation.md), [Setup wizard](docs/getting-started/setup-wizard.md), [Quickstart](docs/getting-started/quickstart.md), [Development environment](docs/getting-started/development.md), [Compute node setup](docs/getting-started/compute-node-setup.md) |
| Architecture and security | [System architecture](docs/architecture/overview.md), [Security and audit log](docs/architecture/security-and-audit.md)                                                                                                                                                                                                                                                                                                  |
| Operations                | [Production deployment](docs/operations/production.md), [Configuration reference](docs/operations/configuration.md), [Commands](docs/operations/commands.md), [Scheduled tasks](docs/operations/commands.md#34-scheduled-tasks), [IPv6 host setup](docs/operations/ipv6-host-setup.md), [Plan reconciliation runbook](docs/operations/vps-plan-reconciliation.md), [Drift reconciliation runbook](docs/operations/drift-reconciliation.md), [Troubleshooting](docs/operations/troubleshooting.md) |
| Reference                 | [Interactive OpenAPI & Manual QA](docs/testing/manual-qa.md#25-interactive-openapi-documentation) (`/docs/api` and `/docs/external-api` on a running panel)                                                                                                                                                                                                                                                             |
| Testing                   | [Automated testing](docs/testing/automated-testing.md), [Manual QA & API scenarios](docs/testing/manual-qa.md), [Manual Incus network tests](docs/testing/manual-incus-network-tests.md)                                                                                                                                                                                                                                 |
| Extensions & Integrations | [Extension architecture & manifest](docs/extensions/index.md), [Domain events](docs/extensions/events-catalog.md), [Service contracts](docs/extensions/service-contracts.md), [Frontend slots & theming](docs/extensions/frontend-slots.md), [Webhooks & service tokens](docs/extensions/webhooks-and-tokens.md), [External integration API](docs/integrations/external-api.md), [Idempotency](docs/extensions/idempotency.md), [Stability policy](docs/extensions/stability-policy.md) |

## Known limitations

- **Dual-stack IPv6 only (IPv4 mandatory).** IPAM supports IPv4 and dual-stack (`IPv4 + IPv6`) pools and guest provisioning across `routed`, `bridged`, `macvlan`, and `manual` modes. IPv4 remains mandatory; IPv6-only instances, SLAAC/DHCPv6/Prefix Delegation, and per-VM `/64` routed subnets are out of scope and remain future work.
- **Standalone nodes.** Each Incus endpoint is one compute node. Cross-cluster migration, cluster-wide storage pools, SSO/OIDC and object storage buckets are out of scope.
- **Scoped external tokens vs. personal user tokens.** Browser sessions use `httpOnly`, `Secure` (in production), `SameSite=Strict` cookies (`__Host-ognivo_session` in production) with CSRF and same-origin verification. External billing systems (such as FOSSBilling and WHMCS) authenticate with admin-created `srv_` `ServiceToken`s strictly under `/api/v1/external/*`; personal per-user Bearer tokens for first-party routes are not enabled (rejected with `401`).
- **Optional per-user 2FA.** Two-factor authentication (TOTP recommended, Email code weaker and requiring configured SMTP) is optional and off by default. SMS/phone 2FA, mandatory org-wide 2FA policies, WebAuthn/passkeys, and trusted devices are out of scope.

## Roadmap

Ognivo is under active development, with a focus on expanding infrastructure capabilities, improving automation, and supporting more flexible hosting environments.
For current development priorities, planned features, and future improvements, see [ROADMAP.md](ROADMAP.md). For a history of implemented features, fixes, and releases, see [CHANGELOG.md](CHANGELOG.md).

## Upgrading and backups

- **Alpha releases:** versions before the first beta may need a fresh install. Each release's notes in [`CHANGELOG.md`](CHANGELOG.md) say whether an in-place upgrade is supported. See [Installation — Update](docs/getting-started/installation.md#update).

- **Typical upgrade of an existing install** (when supported):

  ```bash
  git fetch --tags && git checkout <new-tag>
  make build-prod
  make up-prod                       # runs migrations on start
  docker exec ognivo-backend php artisan audit:grants --force   # only if the release notes ask for it
  ```

- **MySQL grants:** the users `ognivo_user`, `audit_writer` and `audit_maintenance` are created at first install and not modified on upgrade. When a release changes privileges, re-apply them with `php artisan audit:grants --force`.

- **What to back up:** the MySQL volume (`db_data`), `.env.production`, `docker/certs/`, and optionally the VictoriaMetrics telemetry volume (`vm_data` via volume snapshot or `vmbackup`). MySQL `mysqldump` backups contain strictly core control-plane and audit data (no time-series telemetry tables). Details in [Installation — Back up what cannot be regenerated](docs/getting-started/installation.md#back-up-what-cannot-be-regenerated).

## Security

Please report vulnerabilities privately, not through public issues. See [`SECURITY.md`](SECURITY.md) for the contact address and disclosure process. The security model and threat model are described in [Security and audit log](docs/architecture/security-and-audit.md).

## Contributing

Contributions are welcome, including translations (the UI is available in English and Bulgarian). Read [`CONTRIBUTING.md`](CONTRIBUTING.md) and [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md) first. Tests and static analysis (Pest, Pint, PHPStan level 10 and Psalm level 1 with baselines, ESLint, Node test runner) are described in [Automated testing](docs/testing/automated-testing.md).

## Technology stack

| Layer     | Technologies                                                                                                |
|:--------- |:----------------------------------------------------------------------------------------------------------- |
| Backend   | PHP 8.5 (FPM Alpine), Laravel 13, Sanctum 4, Spatie Permission and Model States, Dedoc Scramble (OpenAPI 3) |
| Frontend  | Next.js 16 (App Router, Turbopack), React 19, strict TypeScript, Tailwind CSS 4, Lucide, `xterm.js`         |
| Real-time | Laravel Reverb 1.12, Laravel Echo, Node.js 26 `console-proxy`                                               |
| Data      | MySQL 8.4 LTS, VictoriaMetrics (single-node TSDB), Redis 7 (`predis`), Nginx                                |
| Quality   | Pest 5 / PHPUnit 13, Pint, Larastan (level 10), Psalm (level 1), ESLint 9, Node test runner                 |

## License

Distributed under the [MIT License](LICENSE). Release history: [`CHANGELOG.md`](CHANGELOG.md).

