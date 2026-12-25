export type VolumeContentType = "block" | "filesystem";

export interface VolumeHostSummary {
  id: number;
  name: string;
  driver: string;
  is_active: boolean;
  status?: string;
  volumes_supported?: boolean;
  max_volume_gb?: {
    block: number;
    filesystem: number;
  };
}

export function isValidVolumeLabel(label: string): boolean {
  return /^[a-z0-9][a-z0-9-]*[a-z0-9]$/.test(label.trim().toLowerCase()) && label.trim().length >= 3 && label.trim().length <= 63;
}

export function isValidMountPath(path: string): boolean {
  const trimmed = path.trim();
  if (trimmed === "" || !trimmed.startsWith("/") || trimmed.includes("..")) {
    return false;
  }
  const normalized = trimmed === "/" ? "/" : trimmed.replace(/\/+$/, "");
  const denied = [
    "/", "/bin", "/boot", "/dev", "/etc", "/lib", "/lib64",
    "/proc", "/root", "/run", "/sbin", "/sys", "/usr", "/var/run",
  ];
  return !denied.some((d) => (d === "/" ? normalized === "/" : normalized === d || normalized.startsWith(`${d}/`)));
}

export function isVolumeEligibleHost(host: VolumeHostSummary): boolean {
  return host.is_active && host.status === "ok" && Boolean(host.volumes_supported);
}

export function maxVolumeSizeForHost(host: VolumeHostSummary | undefined, contentType: VolumeContentType): number {
  if (!host?.max_volume_gb) {
    return 0;
  }
  return Math.max(0, host.max_volume_gb[contentType] ?? 0);
}

export function isExperimentalLxdHost(driver: string | undefined | null): boolean {
  return (driver ?? "").toLowerCase() === "lxd";
}

export function requiresStopToResize(contentType: VolumeContentType, attachedVmStatus: string | undefined | null): boolean {
  if (contentType !== "block" || !attachedVmStatus) {
    return false;
  }
  return attachedVmStatus.toLowerCase() !== "stopped";
}

export interface SnapshotDiscardMetadata {
  will_discard_newer_snapshots?: boolean;
  newer_snapshots_to_discard?: string[];
}

export function getNewerSnapshotsToDiscard(snapshot: SnapshotDiscardMetadata | null | undefined): string[] {
  if (!snapshot?.will_discard_newer_snapshots || !Array.isArray(snapshot.newer_snapshots_to_discard)) {
    return [];
  }
  return snapshot.newer_snapshots_to_discard.filter((name) => typeof name === "string" && name.trim() !== "");
}

export function buildRestoreConfirmMessage(
  baseMessage: string,
  ...notices: Array<string | null | undefined>
): string {
  const validNotices = notices.filter(
    (notice): notice is string => typeof notice === "string" && notice.trim() !== ""
  );
  return [baseMessage, ...validNotices].join(" ");
}
