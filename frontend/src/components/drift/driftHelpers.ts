export type DriftSeverityLevel = "critical" | "warning" | "info";

export type DriftPrimaryAction =
  | "retry_delete"
  | "confirm_absence"
  | "confirm_volume_absence"
  | "delete_vm"
  | "sync_state"
  | "open_plan_reconciliation"
  | null;

export interface DriftActionInput {
  kind: string;
  resolved_at: string | null;
  host?: { status: string } | null;
  virtual_machine?: { id: number; resources_held: boolean } | null;
  storage_volume?: { id: number; resources_held: boolean } | null;
  active_plan_change_id?: number | null;
}

export function getDriftSeverity(kind: string): DriftSeverityLevel {
  switch (kind) {
    case "orphan_instance":
    case "cleanup_failed":
    case "missing_in_db":
    case "orphan_volume":
    case "volume_missing_on_host":
      return "critical";
    case "resource_mismatch":
    case "missing_on_host":
    case "pool_mismatch":
    case "volume_missing_in_db":
    case "volume_attachment_mismatch":
      return "warning";
    case "state_mismatch":
      return "info";
    default:
      return "warning";
  }
}

export function formatMissingInDbCliCommand(project: string, instanceName: string): string {
  const safeProject = project.trim() !== "" ? project.trim() : "default";
  return `incus delete --project ${safeProject} ${instanceName} --force`;
}

export function resolvePrimaryDriftAction(drift: DriftActionInput): DriftPrimaryAction {
  if (drift.resolved_at !== null) {
    return null;
  }

  if (drift.kind === "orphan_instance" || drift.kind === "cleanup_failed") {
    if (!drift.virtual_machine) {
      return null;
    }
    const hostOk = drift.host?.status?.toLowerCase() === "ok";
    if (hostOk) {
      return "retry_delete";
    }
    if (drift.virtual_machine.resources_held) {
      return "confirm_absence";
    }
    return null;
  }

  if (drift.kind === "missing_on_host") {
    return drift.virtual_machine ? "delete_vm" : null;
  }

  if (drift.kind === "state_mismatch") {
    return drift.virtual_machine ? "sync_state" : null;
  }

  if (drift.kind === "resource_mismatch") {
    return drift.active_plan_change_id ? "open_plan_reconciliation" : null;
  }

  if (drift.kind === "orphan_volume" || drift.kind === "volume_missing_on_host") {
    return drift.storage_volume?.resources_held ? "confirm_volume_absence" : null;
  }

  return null;
}

export function formatHeldVolumeSummary(volume: {
  label: string;
  content_type: string;
  size_gb: number;
}): string {
  return `${volume.label} · ${volume.size_gb} GiB ${volume.content_type}`;
}

export function formatHeldResourcesSummary(vm: {
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  ipv4_address: string | null;
  ipv6_address: string | null;
}): string {
  const ramGb = vm.ram_mb >= 1024 ? `${(vm.ram_mb / 1024).toFixed(vm.ram_mb % 1024 === 0 ? 0 : 1)} GiB` : `${vm.ram_mb} MiB`;
  const parts = [`${vm.cpu_cores} vCPU`, `${ramGb} RAM`, `${vm.disk_gb} GiB Disk`];
  if (vm.ipv4_address) parts.push(vm.ipv4_address);
  if (vm.ipv6_address) parts.push(vm.ipv6_address);
  return parts.join(" · ");
}

export function isValidDriftReason(reason: string): boolean {
  const trimmed = reason.trim();
  return trimmed.length >= 5 && trimmed.length <= 500;
}
