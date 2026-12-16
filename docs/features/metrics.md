# Instance Metrics

Per-instance historical resource telemetry for KVM virtual machines and LXC containers running on Incus hypervisors, stored in single-node **VictoriaMetrics**.

---

## 1. Overview

Ognivo collects per-instance historical resource metrics by scraping Incus's Prometheus-format `GET /1.0/metrics` endpoint through `HypervisorGateway` over mTLS with SPKI public-key pinning.

Collected metrics per instance:
- **CPU utilization (`%`)**: Derived from cumulative CPU nanoseconds across guest/container cores (`ognivo_vm_cpu_usage_bp`).
- **Memory (`used` / `total` bytes)**: Active memory usage against allocated memory capacity (`ognivo_vm_ram_used_bytes`).
- **Root filesystem (`/` `used` / `total` bytes)**: Space consumed on the instance's root mount (`ognivo_vm_disk_used_bytes`).
- **Disk I/O (`read` / `write` B/s)**: Aggregated throughput across whole block devices (`ognivo_vm_disk_read_bps`, `ognivo_vm_disk_write_bps`).
- **Network traffic (`RX` / `TX` B/s)**: Aggregated throughput across non-loopback network interfaces (`ognivo_vm_net_rx_bps`, `ognivo_vm_net_tx_bps`).

Telemetry is written in bulk batches from the `metrics` queue worker into single-node **VictoriaMetrics** (`victoriametrics/victoria-metrics:v1.116.0`), queried via MetricsQL `rollup()` and `max_over_time()`, served with tenant-isolated Redis response caching (`ETag`), and rendered as responsive SVG charts on the instance detail modal.

![Historical Instance Metrics](../assets/instance-metrics.webp)

---

## 2. Feature Flag (`metrics.enabled` / `METRICS_ENABLED`)

Instance metrics ship **enabled by default** in `1.0.0-alpha.2` (`METRICS_ENABLED=true` in `.env` / `config('metrics.enabled')`).

To disable metrics, set `METRICS_ENABLED=false` in `.env.development` or `.env.production` and recreate the containers (`make up-dev` or `make up-prod`). See [Configuration Reference](../operations/configuration.md#311-instance-metrics--telemetry).

When `METRICS_ENABLED=false`:
- No `GET /1.0/metrics` requests are sent to hypervisor nodes (`metrics:collect` performs no scrapes).
- The metrics query API returns HTTP `503 Service Unavailable` with error code `metrics_disabled`.
- The **Metrics** tab in the instance detail modal is hidden in the frontend UI.

---

## 3. KVM Guest Agent Requirement (`incus-agent`)

Metric availability depends on the virtualization type and guest configuration:

- **LXC Containers:** Do not require an agent. The host Linux kernel and cgroups expose CPU, memory, root filesystem, block I/O, and network statistics directly to Incus.
- **KVM Virtual Machines:**
  - **Always available from host kernel / QEMU:** CPU utilization, Disk Read/Write B/s, and Network RX/TX B/s.
  - **Requires `incus-agent` inside the guest:** VM memory usage (`incus_memory_*`) and root `/` filesystem usage (`incus_filesystem_*`).

When `incus-agent` is not installed or not running inside a KVM guest, Ognivo emits `ognivo_vm_avail{group="memory"|"disk_space"}=0` alongside the host-level metrics, and the UI explicitly displays **`Metric not available`** (`reason: "unavailable"`) rather than misleading zeros.

---

## 4. Counter Semantics, Gap Handling & Failure Isolation

Incus exposes CPU, disk I/O, and network metrics as cumulative monotonic counters rather than instantaneous rates.

- **Rate Conversion:** Each collection cycle compares the latest counter reading against the prior counter state stored in Redis (`metrics:counters:{vm_id}`).
- **Explicit Gaps (`reason: "gap"`):** Ognivo omits the affected rate series while still recording `ognivo_vm_avail=1` whenever:
  - A counter decreases (for example, following an instance reboot or hypervisor restart).
  - Redis has no prior counter state (first collection cycle or cache eviction/seeding).
  - The elapsed interval between consecutive samples exceeds **$2.5\times$ the configured collection interval** (`METRICS_INTERVAL_SECONDS`).
- **Write Outage Isolation:** If VictoriaMetrics is temporarily unreachable during ingestion, `CollectHostMetricsJob` drops the sample batch cleanly (incrementing `metrics:store:dropped_batches` in Redis with rate-limited warning logs) without applying exponential backoff to healthy Incus hypervisors.
- **Read Outage Degradation:** If VictoriaMetrics is unreachable during a chart query, the API returns HTTP `503` with `code: "metrics_store_unavailable"` (`Cache-Control: no-store`, never cached in Redis), and the UI displays a retryable banner without hiding cached charts.

---

## 5. Retention, Query Bucketing & Tenant Isolation

VictoriaMetrics manages retention natively via `-retentionPeriod=${METRICS_RETENTION_DAYS:-35}d` (default **35 days**) with automatic background compaction — no rollup or prune jobs are required in Laravel.

### UI Query Ranges & Auto-Refresh

| Range | Base Resolution | Query Bucketing (`max_points <= 500`) | Auto-Refresh |
| :--- | :--- | :--- | :--- |
| `1h` | Native (`60s` default) | `60s` | `60s` (visibility-gated) |
| `6h` | Native (`60s` default) | `60s` | `60s` (visibility-gated) |
| `24h` | `5m` (`300s`) | `300s` (`min` / `avg` / `max` via `rollup()`) | `300s` |
| `7d` | `5m` (`300s`) | Widened to `1500s` (`25m` `min` / `avg` / `max`) | `3600s` |
| `30d` | `1h` (`3600s`) | Widened to `7200s` (`2h` `min` / `avg` / `max`) | `3600s` |

### Tenant Isolation & Network Security

- **Application-Enforced Tenant Selectors:** Clients never submit PromQL/MetricsQL. After `Gate` authorization (or `ServiceToken` `metrics:read` validation on `/api/v1/external/vms/{id}/metrics`), `VictoriaMetricsStore` constructs queries exclusively from integer IDs `{vm_id="<int>",tenant_id="<int>"}`.
- **Internal Network & Basic Auth:** The `victoriametrics` container attaches only to `metrics-network` (`internal: true`), publishes zero host ports, and enforces HTTP Basic Auth (`VICTORIAMETRICS_HTTP_USER` / `VICTORIAMETRICS_HTTP_PASSWORD`) via `VM_httpAuth_*` envflags.

---

## 6. Capacity Sizing Reference (`60s` Interval, `35d` Retention, 12 Series/Instance)

| Fleet Size | Active Series | Ingest Rate (`60s` / `30s`) | `victoriametrics` RAM | Disk (`35d` Compressed) | Queue Worker Guidance |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **100 instances** | `~1,200` | `20` / `40` samples/s | `~100–130 MB` | `~60–90 MB` | Default single `ognivo-queue` |
| **1,000 instances** | `~12,000` | `200` / `400` samples/s | `~180–260 MB` | `~0.6–0.9 GB` | Default single `ognivo-queue` |
| **5,000 instances** | `~60,000` | `1,000` / `2,000` samples/s | `~350–550 MB` | `~3.0–4.5 GB` | Add 2nd `metrics` worker replica if `> 40` hypervisor nodes |

---

## 7. Backups & Series Deletion

- **Pure Control-Plane MySQL Backups:** MySQL holds no time-series telemetry tables, so standard `mysqldump` backups remain fast and compact without `--ignore-table` flags.
- **Telemetry Volume Backup (Optional):** Historical metrics live in the separate `vm_data` Docker volume (`/storage`), which can be backed up independently via volume snapshots or VictoriaMetrics `vmbackup`.
- **Instance Deletion (`METRICS_PURGE_ON_DELETE`):** By default (`true`), deleting an instance dispatches `PurgeVmMetricsJob` to call `/api/v1/admin/tsdb/delete_series` for `{vm_id="<id>"}`. Set `METRICS_PURGE_ON_DELETE=false` on high-churn fleets to let `-retentionPeriod` expire blocks naturally without index tombstones.

---

## 8. Related Documentation

- **Environment Variables:** [Configuration Reference — Section 3.11](../operations/configuration.md#311-instance-metrics--telemetry)
- **Artisan Commands & Scheduled Tasks:** [Commands Reference](../operations/commands.md#32-hypervisors-incus--lxd)
- **Cross-Tenant Auditing & Threat Model:** [Security & Tamper-Evident Audit Log](../architecture/security-and-audit.md)
