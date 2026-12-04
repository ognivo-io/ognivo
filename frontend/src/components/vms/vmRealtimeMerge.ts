import type {
  VirtualMachine,
  VmNetwork,
  VmNetworkAddress,
  VmNetworkPrimary,
  VmNetworkStatus,
} from "../../lib/api/types.ts";

export type VmRealtimeUpdate = Partial<VirtualMachine> & {
  id: number;
  is_delta?: boolean;
  ipv4?: string | null;
  ipv6?: string | null;
};

const SUMMARY_STATUS_PRECEDENCE: readonly VmNetworkStatus[] = [
  "mismatch",
  "waiting",
  "assigned",
  "unverified",
  "observed",
];

/**
 * Computes `network.summary_status` across present address families using the backend precedence:
 * mismatch > waiting > assigned > unverified > observed (unassigned only when no address is present).
 */
export function computeVmSummaryStatus(
  addresses: ReadonlyArray<Pick<VmNetworkAddress, "address" | "status">>
): VmNetworkStatus {
  const activeEntries = addresses.filter(
    (entry) => typeof entry.address === "string" && entry.address.trim().length > 0
  );

  if (activeEntries.length === 0) {
    return "unassigned";
  }

  const presentStatuses = activeEntries.map((entry) => entry.status?.toLowerCase() ?? null);

  for (const candidate of SUMMARY_STATUS_PRECEDENCE) {
    if (presentStatuses.includes(candidate)) {
      return candidate;
    }
  }

  return "assigned";
}

function upsertFamilyAddress(
  prevAddresses: ReadonlyArray<VmNetworkAddress>,
  family: 4 | 6,
  address: string | null | undefined,
  status: string | null | undefined,
  network: VmNetwork
): VmNetworkAddress | null {
  if (typeof address !== "string" || address.trim().length === 0) {
    return null;
  }

  const existing = prevAddresses.find((entry) => entry.family === family);
  const familySettings = network.settings_by_family?.[String(family)];

  return {
    family,
    address,
    status: status !== undefined ? status : (existing?.status ?? null),
    prefix:
      existing?.prefix ??
      familySettings?.prefix ??
      (family === 4 ? (network.settings?.prefix ?? null) : null),
    gateway:
      existing?.gateway ??
      familySettings?.gateway ??
      (family === 4 ? (network.settings?.gateway ?? null) : null),
  };
}

/**
 * Merges a real-time WebSocket VM payload (either full resource or compact delta) into an existing VM record.
 * Updates legacy IPv4 fields, IPv6 fields, `network.primary`, `network.addresses`, and `network.summary_status`.
 */
export function mergeVmUpdateRecord(
  prevVm: VirtualMachine,
  updatedVm: VmRealtimeUpdate
): VirtualMachine {
  const ipv4Val =
    updatedVm.ipv4_address !== undefined
      ? updatedVm.ipv4_address
      : updatedVm.ipv4 !== undefined
        ? updatedVm.ipv4
        : prevVm.ipv4_address;

  const ipv6Val =
    updatedVm.ipv6_address !== undefined
      ? updatedVm.ipv6_address
      : updatedVm.ipv6 !== undefined
        ? updatedVm.ipv6
        : prevVm.ipv6_address;

  const networkStatusVal =
    updatedVm.network_status !== undefined
      ? updatedVm.network_status
      : prevVm.network_status;

  const ipv6NetworkStatusVal =
    updatedVm.ipv6_network_status !== undefined
      ? updatedVm.ipv6_network_status
      : prevVm.ipv6_network_status;

  let updatedNetwork: VmNetwork | undefined = prevVm.network;

  if (!updatedVm.is_delta && updatedVm.network) {
    const incomingAddresses = updatedVm.network.addresses;
    const summaryStatus =
      updatedVm.network.summary_status ??
      (incomingAddresses ? computeVmSummaryStatus(incomingAddresses) : undefined);

    updatedNetwork = {
      ...updatedVm.network,
      ...(summaryStatus !== undefined ? { summary_status: summaryStatus } : {}),
    };
  } else if (prevVm.network) {
    const prevAddresses = prevVm.network.addresses ?? [];
    const nextAddresses: VmNetworkAddress[] = [];

    const v4Entry = upsertFamilyAddress(
      prevAddresses,
      4,
      ipv4Val,
      networkStatusVal,
      prevVm.network
    );
    if (v4Entry) {
      nextAddresses.push(v4Entry);
    }

    const v6Entry = upsertFamilyAddress(
      prevAddresses,
      6,
      ipv6Val,
      ipv6NetworkStatusVal,
      prevVm.network
    );
    if (v6Entry) {
      nextAddresses.push(v6Entry);
    }

    const nextSummaryStatus = computeVmSummaryStatus(nextAddresses);

    updatedNetwork = {
      ...prevVm.network,
      primary: {
        ...prevVm.network.primary,
        address: ipv4Val ?? null,
        status: (networkStatusVal as VmNetworkPrimary["status"]) ?? null,
      },
      addresses: nextAddresses,
      summary_status: nextSummaryStatus,
    };
  }

  const accessStatusVal =
    updatedVm.access_status !== undefined ? updatedVm.access_status : prevVm.access_status;
  const accessErrorVal =
    updatedVm.access_error !== undefined ? updatedVm.access_error : prevVm.access_error;
  const accessWarningsVal =
    updatedVm.access_warnings !== undefined ? updatedVm.access_warnings : prevVm.access_warnings;
  const accessMethodVal =
    updatedVm.access_method !== undefined ? updatedVm.access_method : prevVm.access_method;
  const statusVal = updatedVm.status !== undefined ? updatedVm.status : prevVm.status;

  let updatedCapabilities = prevVm.capabilities;
  if (updatedVm.capabilities !== undefined) {
    updatedCapabilities = updatedVm.capabilities;
  } else if (prevVm.capabilities) {
    const isRunning = statusVal?.toLowerCase() === "running";
    const isPending = accessStatusVal === "pending";
    const isFailed = accessStatusVal === "failed";
    const supportsPostCreate =
      prevVm.capabilities.unavailable_reason !== "no_agent" &&
      (prevVm.capabilities.can_reset_password ||
        prevVm.capabilities.unavailable_reason === "not_running" ||
        prevVm.capabilities.unavailable_reason === "access_pending" ||
        accessMethodVal === "exec");
    const sshServerAbsent = prevVm.capabilities.ssh_server === "absent";
    const unavailableReason = !isRunning
      ? "not_running"
      : !supportsPostCreate
        ? "no_agent"
        : isPending
          ? "access_pending"
          : null;

    updatedCapabilities = {
      ...prevVm.capabilities,
      can_reset_password: isRunning && supportsPostCreate && !isPending,
      can_manage_keys: isRunning && supportsPostCreate && !isPending && !sshServerAbsent,
      can_retry: isRunning && isFailed,
      unavailable_reason: unavailableReason,
    };
  }

  return {
    ...prevVm,
    ...updatedVm,
    ipv4_address: ipv4Val ?? null,
    ipv6_address: ipv6Val ?? null,
    network_status: networkStatusVal,
    ipv6_network_status: ipv6NetworkStatusVal,
    network: updatedNetwork,
    ...(accessStatusVal !== undefined ? { access_status: accessStatusVal } : {}),
    ...(accessErrorVal !== undefined ? { access_error: accessErrorVal } : {}),
    ...(accessWarningsVal !== undefined ? { access_warnings: accessWarningsVal } : {}),
    ...(updatedCapabilities !== undefined ? { capabilities: updatedCapabilities } : {}),
  };
}

/**
 * Merges a real-time WebSocket VM payload into a paginated VM list.
 */
export function mergeVmListUpdate(
  prev: VirtualMachine[],
  updatedVm: VmRealtimeUpdate,
  options: { page: number; perPage: number }
): VirtualMachine[] {
  const index = prev.findIndex((v) => v.id === updatedVm.id);
  if (index !== -1) {
    if (updatedVm.status?.toLowerCase() === "deleted") {
      return prev.filter((v) => v.id !== updatedVm.id);
    }
    const next = [...prev];
    next[index] = mergeVmUpdateRecord(next[index], updatedVm);
    return next;
  }

  if (
    !updatedVm.is_delta &&
    options.page === 1 &&
    updatedVm.status?.toLowerCase() !== "deleted"
  ) {
    return [updatedVm as VirtualMachine, ...prev.slice(0, options.perPage - 1)];
  }

  return prev;
}
