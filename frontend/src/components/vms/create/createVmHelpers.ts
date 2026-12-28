import type {
  HostNode,
  ImageItem,
  IpPool,
  SshKeyItem,
  VmPasswordMode,
  VpsPlanCatalogItem,
} from "../../../lib/api/types.ts";
import type {
  CreateVmCustomPayload,
  CreateVmPayload,
  CreateVmPlanPayload,
  ReinstallVmPayload,
} from "../../../lib/api/vms.ts";

/**
 * Returns true if the selected host (or at least one active host in auto-placement) supports IPv6 allocation.
 */
export function hostSelectionSupportsIpv6(
  selectedHostId: number | null,
  hosts: HostNode[]
): boolean {
  if (selectedHostId !== null) {
    const selectedHost = hosts.find((h) => h.id === selectedHostId);
    return Boolean(selectedHost?.ip_families_available?.includes(6));
  }
  return hosts.some(
    (h) => h.is_active !== false && Boolean(h.ip_families_available?.includes(6))
  );
}

/**
 * Returns true when the Network (IPv6 dual-stack) section should be rendered.
 */
export function shouldShowNetworkSection(
  selectedHostId: number | null,
  hosts: HostNode[]
): boolean {
  return hostSelectionSupportsIpv6(selectedHostId, hosts);
}

/**
 * Returns true when the current user is permitted to provide custom cloud-init user-data.
 */
export function canConfigureCloudInit(
  isAdmin: boolean,
  allowTenantCloudInit?: boolean
): boolean {
  return Boolean(isAdmin || allowTenantCloudInit);
}

/**
 * Returns true when the current user is permitted to provision or resize custom resources.
 */
export function canUseCustomResources(
  isAdmin: boolean,
  allowTenantCustomResources?: boolean
): boolean {
  return Boolean(isAdmin || allowTenantCustomResources);
}

/**
 * Returns true when no published plans exist and custom resources are available,
 * so the plan selector and mode toggle should be hidden.
 */
export function shouldHidePlanSelection(
  plansLoading: boolean,
  plansError: string | null,
  visiblePlansCount: number,
  canCustom: boolean
): boolean {
  return !plansLoading && !plansError && visiblePlansCount === 0 && canCustom;
}

/**
 * Returns true when the Advanced (custom cloud-init) section should be rendered.
 */
export function shouldShowAdvancedSection(
  isAdmin: boolean,
  allowTenantCloudInit?: boolean
): boolean {
  return canConfigureCloudInit(isAdmin, allowTenantCloudInit);
}

/**
 * Returns true if the host has no known max_instance limits or can fit minimum instance requirements (1 vCPU, 1024 MiB RAM, 5 GiB Disk).
 */
export function hostFitsMinimum(host: HostNode): boolean {
  if (host.max_instance === undefined) return true;
  return (
    host.max_instance.cpu_cores >= 1 &&
    host.max_instance.ram_mb >= 1024 &&
    host.max_instance.disk_gb >= 5
  );
}

/**
 * Returns true when a catalog plan defines a download or upload bandwidth limit.
 */
export function planHasNetworkLimits(plan: VpsPlanCatalogItem): boolean {
  const version = plan.current_version;
  if (!version) return false;
  return (
    (version.net_download_mbps !== null && version.net_download_mbps !== undefined) ||
    (version.net_upload_mbps !== null && version.net_upload_mbps !== undefined)
  );
}

/**
 * Computes a map of hostId -> true for hosts whose active free IP pools with known network modes are all "manual".
 */
export function computeHostManualOnlyMap(pools: IpPool[]): Record<number, boolean> {
  const tracker: Record<number, { hasManual: boolean; hasNonManual: boolean }> = {};

  for (const pool of pools) {
    if (!pool.host_id || pool.active === false || !pool.network_mode) {
      continue;
    }

    const hasFree =
      typeof pool.free === "boolean"
        ? pool.free
        : (pool.utilization?.free ?? pool.free_ips ?? 0) > 0;

    if (!hasFree) {
      continue;
    }

    if (!tracker[pool.host_id]) {
      tracker[pool.host_id] = { hasManual: false, hasNonManual: false };
    }

    if (pool.network_mode === "manual") {
      tracker[pool.host_id].hasManual = true;
    } else {
      tracker[pool.host_id].hasNonManual = true;
    }
  }

  const result: Record<number, boolean> = {};
  for (const [hostIdKey, state] of Object.entries(tracker)) {
    result[Number(hostIdKey)] = state.hasManual && !state.hasNonManual;
  }

  return result;
}

/**
 * Determines whether the currently selected host (or all eligible auto-select hosts) only has manual-mode IP pools.
 */
export function isHostSelectionManualOnly(
  selectedHostId: number | null,
  hosts: HostNode[],
  hostHasFreeMap: Record<number, boolean>,
  hostManualOnlyMap: Record<number, boolean>
): boolean {
  if (selectedHostId !== null) {
    return Boolean(hostManualOnlyMap[selectedHostId]);
  }

  const hasFreeEntries = Object.keys(hostHasFreeMap).length > 0;
  const candidateHosts = hosts.filter(
    (h) => (!hasFreeEntries || hostHasFreeMap[h.id]) && hostManualOnlyMap[h.id] !== undefined
  );

  if (candidateHosts.length === 0) {
    return false;
  }

  return candidateHosts.every((h) => hostManualOnlyMap[h.id] === true);
}

/**
 * Detects whether an API error indicates that network bandwidth limits are unsupported on manual-mode IP pools.
 */
export function isNetworkLimitNotSupportedError(err: unknown): boolean {
  if (!err || typeof err !== "object") return false;
  const maybeErr = err as {
    code?: unknown;
    status?: unknown;
    message?: unknown;
    errors?: Record<string, string[]> | null;
  };
  if (maybeErr.code === "NETWORK_LIMIT_NOT_SUPPORTED_MODE") {
    return true;
  }

  if (maybeErr.status === 422) {
    const ipPoolMessages = maybeErr.errors?.ip_pool ?? [];
    if (ipPoolMessages.some((msg) => msg.toLowerCase().includes("manual"))) {
      return true;
    }
    const lowerMsg =
      typeof maybeErr.message === "string" ? maybeErr.message.toLowerCase() : "";
    return lowerMsg.includes("manual-mode") || lowerMsg.includes("network bandwidth limits");
  }

  return false;
}

/**
 * Detects whether an API error indicates custom cloud-init user-data is disallowed for tenants.
 */
export function isCloudInitNotAllowedError(err: unknown): boolean {
  if (!err || typeof err !== "object") return false;
  return (err as { code?: unknown }).code === "CLOUD_INIT_NOT_ALLOWED";
}

export type AccessMethod = "password" | "ssh";
export type PasswordSubMode = "generate" | "custom";

/**
 * Resolves initial access method and checked SSH keys once account keys have loaded.
 */
export function resolveDefaultAccessSelection(
  sshKeys: readonly Pick<SshKeyItem, "id">[]
): {
  accessMethod: AccessMethod;
  selectedSshKeyIds: number[];
} {
  if (sshKeys.length === 0) {
    return {
      accessMethod: "password",
      selectedSshKeyIds: [],
    };
  }
  const mostRecentKey = sshKeys.reduce((best, current) =>
    current.id > best.id ? current : best
  );
  return {
    accessMethod: "ssh",
    selectedSshKeyIds: [mostRecentKey.id],
  };
}

/**
 * Validates whether the current access configuration represents a complete, valid selection.
 */
export function isAccessConfigValid(input: {
  passwordMode: VmPasswordMode;
  customPassword: string;
  isSshServerAbsent: boolean;
  selectedSshKeyCount: number;
}): boolean {
  if (input.passwordMode === "generate") {
    return true;
  }
  if (input.passwordMode === "custom") {
    return input.customPassword.length >= 12 && input.customPassword.length <= 128;
  }
  return !input.isSshServerAbsent && input.selectedSshKeyCount > 0;
}

/**
 * Builds the provisioning payload, ensuring non-admin requests never include custom resource override fields
 * and omitting cloud_init unless the user is permitted to configure it.
 */
export function buildCreateVmPayload(input: {
  isAdmin: boolean;
  allowTenantCloudInit?: boolean;
  allowTenantCustomResources?: boolean;
  useCustomResources: boolean;
  name: string;
  osImage: string;
  selectedPlanId: number | null;
  selectedHostId: number | null;
  selectedStoragePoolId?: number | null;
  instanceType: "virtual-machine" | "container";
  cpuCores: number;
  ramGb: number;
  diskGb: number;
  assignIpv6?: boolean;
  sshKeyIds?: number[];
  passwordMode?: VmPasswordMode;
  password?: string;
  cloudInitUserData?: string;
}): CreateVmPayload {
  const accessFields: {
    ssh_key_ids?: number[];
    password_mode?: VmPasswordMode;
    password?: string;
    cloud_init?: { "user-data"?: string };
  } = {};

  if (
    (input.passwordMode === undefined || input.passwordMode === "none") &&
    input.sshKeyIds !== undefined &&
    input.sshKeyIds.length > 0
  ) {
    accessFields.ssh_key_ids = input.sshKeyIds;
  }
  if (input.passwordMode !== undefined) {
    accessFields.password_mode = input.passwordMode;
    if (input.passwordMode === "custom" && input.password) {
      accessFields.password = input.password;
    }
  }
  if (
    canConfigureCloudInit(input.isAdmin, input.allowTenantCloudInit) &&
    input.cloudInitUserData !== undefined &&
    input.cloudInitUserData.trim() !== ""
  ) {
    accessFields.cloud_init = { "user-data": input.cloudInitUserData };
  }

  if (
    canUseCustomResources(input.isAdmin, input.allowTenantCustomResources) &&
    input.useCustomResources
  ) {
    const payload: CreateVmCustomPayload = {
      name: input.name,
      instance_type: input.instanceType,
      os_image: input.osImage,
      cpu_cores: Number(input.cpuCores),
      ram_mb: Number(input.ramGb) * 1024,
      disk_gb: Number(input.diskGb),
      ...accessFields,
    };
    if (input.selectedHostId !== null) {
      payload.host_id = input.selectedHostId;
      if (
        input.isAdmin &&
        input.selectedStoragePoolId !== null &&
        input.selectedStoragePoolId !== undefined
      ) {
        payload.host_storage_pool_id = input.selectedStoragePoolId;
      }
    }
    if (input.assignIpv6) {
      payload.ip_families = [4, 6];
    }
    return payload;
  }

  if (input.selectedPlanId === null) {
    throw new Error("A VPS plan must be selected.");
  }

  const payload: CreateVmPlanPayload = {
    name: input.name,
    os_image: input.osImage,
    vps_plan_id: input.selectedPlanId,
    ...accessFields,
  };
  if (input.selectedHostId !== null) {
    payload.host_id = input.selectedHostId;
  }
  if (input.assignIpv6) {
    payload.ip_families = [4, 6];
  }
  return payload;
}

/**
 * Builds the reinstall payload, omitting cloud_init unless the user is permitted to configure it.
 */
export function buildReinstallVmPayload(input: {
  isAdmin: boolean;
  allowTenantCloudInit?: boolean;
  osImage?: string;
  sshKeyIds: number[];
  passwordMode: VmPasswordMode;
  customPassword?: string;
  cloudInitUserData?: string;
}): ReinstallVmPayload {
  const canUseCloudInit = canConfigureCloudInit(
    input.isAdmin,
    input.allowTenantCloudInit
  );
  const effectiveSshKeyIds =
    input.passwordMode === "none" ? input.sshKeyIds : [];
  return {
    ...(input.osImage ? { os_image: input.osImage } : {}),
    ssh_key_ids: effectiveSshKeyIds,
    password_mode: input.passwordMode,
    ...(input.passwordMode === "custom" ? { password: input.customPassword ?? "" } : {}),
    ...(canUseCloudInit &&
    input.cloudInitUserData !== undefined &&
    input.cloudInitUserData.trim() !== ""
      ? { cloud_init: { "user-data": input.cloudInitUserData } }
      : {}),
  };
}

export interface AccessSummaryLabels {
  passwordGenerate: string;
  passwordCustom: string;
  passwordDisabled: string;
  formatSshKeyCount: (count: number) => string;
  formatDefaultUser: (user: string) => string;
}

const DEFAULT_ACCESS_SUMMARY_LABELS: AccessSummaryLabels = {
  passwordGenerate: "Generated password",
  passwordCustom: "Custom password",
  passwordDisabled: "password disabled",
  formatSshKeyCount: (count) => `SSH key (${count})`,
  formatDefaultUser: (user) => `user: ${user}`,
};

/**
 * Builds the live collapsed header summary for the Access section.
 */
export function buildAccessSummary(input: {
  passwordMode: VmPasswordMode;
  sshKeyCount: number;
  defaultUser: string | null;
  labels?: AccessSummaryLabels;
}): string {
  const labels = input.labels ?? DEFAULT_ACCESS_SUMMARY_LABELS;
  const parts: string[] = [];

  if (input.passwordMode === "custom") {
    parts.push(labels.passwordCustom);
  } else if (input.passwordMode === "none") {
    parts.push(labels.formatSshKeyCount(input.sshKeyCount));
    parts.push(labels.passwordDisabled);
  } else {
    parts.push(labels.passwordGenerate);
  }

  if (input.defaultUser) {
    parts.push(labels.formatDefaultUser(input.defaultUser));
  }

  return parts.join(" · ");
}

/**
 * Builds the live collapsed header summary for the Network section.
 */
export function buildNetworkSummary(
  assignIpv6: boolean,
  labels: { ipv4Only: string; dualStack: string } = {
    ipv4Only: "IPv4 only",
    dualStack: "Dual-stack",
  }
): string {
  return assignIpv6 ? labels.dualStack : labels.ipv4Only;
}

/**
 * Builds the live collapsed header summary for the Advanced section.
 */
export function buildAdvancedSummary(
  cloudInitUserData: string,
  labels: { none: string; custom: string } = {
    none: "None",
    custom: "Custom user-data",
  }
): string {
  return cloudInitUserData.trim() !== "" ? labels.custom : labels.none;
}

function formatRamSummary(ramMb: number): string {
  if (ramMb < 1024) {
    return `${ramMb} MiB`;
  }
  const gib = ramMb / 1024;
  const gibText = Number.isInteger(gib)
    ? String(gib)
    : gib.toFixed(2).replace(/\.?0+$/, "");
  return `${gibText} GiB`;
}

export interface FooterSummaryLabels {
  formatVcpu: (count: number) => string;
  passwordGenerate: string;
  passwordCustom: string;
  passwordNone: string;
}

const DEFAULT_FOOTER_SUMMARY_LABELS: FooterSummaryLabels = {
  formatVcpu: (count) => `${count} vCPU`,
  passwordGenerate: "generated password",
  passwordCustom: "custom password",
  passwordNone: "SSH key only",
};

/**
 * Builds the concise footer summary line shown beside the Launch button.
 */
export function buildFooterSummary(input: {
  osImage: string;
  vcpu: number | null;
  ramMb: number | null;
  passwordMode: VmPasswordMode;
  labels?: FooterSummaryLabels;
}): string {
  const labels = input.labels ?? DEFAULT_FOOTER_SUMMARY_LABELS;
  const parts: string[] = [];

  if (input.osImage.trim() !== "") {
    parts.push(input.osImage.trim());
  }
  if (input.vcpu !== null && input.vcpu > 0) {
    parts.push(labels.formatVcpu(input.vcpu));
  }
  if (input.ramMb !== null && input.ramMb > 0) {
    parts.push(formatRamSummary(input.ramMb));
  }

  if (input.passwordMode === "custom") {
    parts.push(labels.passwordCustom);
  } else if (input.passwordMode === "none") {
    parts.push(labels.passwordNone);
  } else {
    parts.push(labels.passwordGenerate);
  }

  return parts.join(" · ");
}

/**
 * Filters compatible Linux OS images by search query across alias, name, and source.
 */
export function filterOsImages(images: ImageItem[], query: string): ImageItem[] {
  const linuxImages = images.filter((img) => img.os_type === "linux");
  const normalized = query.trim().toLowerCase();
  if (!normalized) {
    return linuxImages;
  }
  return linuxImages.filter((img) => {
    const alias = (img.alias ?? "").toLowerCase();
    const name = img.name.toLowerCase();
    const source = (img.source ?? "").toLowerCase();
    return (
      alias.includes(normalized) ||
      name.includes(normalized) ||
      source.includes(normalized)
    );
  });
}
