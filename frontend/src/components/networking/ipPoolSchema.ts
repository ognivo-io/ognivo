import {
  calculateIpv6UsableRange,
  IPV4_LINK_LOCAL_ERROR,
  isForbiddenIpv6,
  isForbiddenIpv6Cidr,
  isValidIpAddress,
  parseCidrPrefix,
  parseCidrRange,
  parseIpv4ToNum,
  parseIpv6CidrRange,
  parseIpv6ToBigInt,
  validateGatewayField,
  type IpFamily,
  type PoolNetworkMode,
} from "./cidrUtils.ts";

type TranslationKey = string;

/** Minimum allowed cooldown (quarantine) in seconds. */
export const MIN_COOLDOWN_SECONDS = 60;

/** Maximum allowed excluded IP entries per pool. */
export const MAX_EXCLUDED_IPS = 1024;

export type IpPoolFormMode = "create" | "edit";

export interface IpPoolFormValues {
  /**
   * Form context:
   * - "create" (default): requires hostId and validates/submits cidr & ipVersion; preserves Create payload semantics.
   * - "edit": treats host_id, cidr, and ip_version as immutable; skips gateway validation when locked and preserves Edit payload semantics.
   */
  mode?: IpPoolFormMode;
  ipVersion?: IpFamily;
  name: string;
  hostId?: number | null;
  cidr: string;
  firstUsable?: string;
  lastUsable?: string;
  parentInterface: string;
  networkMode: PoolNetworkMode | string;
  gateway: string;
  dnsServers: string;
  excludedIps: string;
  cooldownSeconds: number;
  description?: string;
  isPublic?: boolean;
  /** Edit-only flag: true when pool has active or cooling allocations. */
  hasAllocations?: boolean;
  /** Edit-only flag: true when gateway cannot be changed (hasAllocations && L2 mode). */
  isGatewayLocked?: boolean;
}

export interface CreateIpPoolCommonPayload {
  name: string;
  ip_version?: IpFamily;
  first_usable?: string;
  last_usable?: string;
  parent_interface?: string;
  network_mode: string;
  gateway?: string;
  dns_servers?: string[];
  excluded_ips?: string[];
  cooldown_seconds: number;
  is_public: boolean;
  description?: string;
}

export interface EditIpPoolCommonPayload {
  name: string;
  first_usable?: string;
  last_usable?: string;
  parent_interface: string;
  network_mode?: string;
  gateway?: string | null;
  dns_servers: string[];
  excluded_ips: string[];
  cooldown_seconds: number;
  is_public: boolean;
  description: string | null;
}

export type IpPoolCommonPayload = CreateIpPoolCommonPayload | EditIpPoolCommonPayload;

function parseCommaSeparatedList(input: string): string[] {
  return input
    .split(",")
    .map((s) => s.trim())
    .filter((s) => s.length > 0);
}

/**
 * Parse a comma-separated DNS server list into trimmed, non-empty strings.
 */
export function parseDnsServers(str: string): string[] {
  return parseCommaSeparatedList(str);
}

/**
 * Parse a comma-separated excluded IP list into trimmed, non-empty strings.
 */
export function parseExcludedIps(str: string): string[] {
  return parseCommaSeparatedList(str);
}

/**
 * Validate IP pool form fields for IPv4 or IPv6 and return a field-error map compatible with modal `fieldErrors`.
 */
export function validateIpPoolForm(
  values: IpPoolFormValues,
  t: (key: TranslationKey) => string
): Record<string, string[]> {
  const errors: Record<string, string[]> = {};
  const formMode: IpPoolFormMode = values.mode ?? "create";
  const ipVersion: IpFamily = values.ipVersion === 6 ? 6 : 4;

  if (!values.name.trim()) {
    errors.name = [t("poolNameRequired")];
  }

  // Difference: host_id is required only in Create; Edit treats host node as immutable.
  if (formMode !== "edit" && (values.mode === "create" || values.hostId === null) && !values.hostId) {
    errors.host_id = [t("selectTargetHostNode")];
  }

  const trimmedParentInterface = values.parentInterface.trim();
  if (values.networkMode !== "manual" && !trimmedParentInterface) {
    errors.parent_interface = [t("parentInterfaceRequired")];
  }

  const trimmedCidr = values.cidr.trim();
  const isL2Mode = values.networkMode === "bridged" || values.networkMode === "macvlan";

  const ipv4Range = ipVersion === 4 ? parseCidrRange(trimmedCidr) : null;
  const cidrPrefix = ipVersion === 4 ? parseCidrPrefix(trimmedCidr, 4) : null;
  const ipv6Range = ipVersion === 6 ? parseIpv6CidrRange(trimmedCidr) : null;
  const ipv6Prefix = ipVersion === 6 ? parseCidrPrefix(trimmedCidr, 6) : null;

  if (ipVersion === 4) {
    if (!trimmedCidr) {
      if (formMode === "create") {
        errors.cidr = [t("validIpv4PrefixHint")];
      }
    } else if (cidrPrefix === null || ipv4Range === null) {
      errors.cidr = [t("validIpv4PrefixHint")];
    } else if ((ipv4Range.network >>> 16) === 0xa9fe || (ipv4Range.broadcast >>> 16) === 0xa9fe) {
      errors.cidr = [IPV4_LINK_LOCAL_ERROR];
    } else if (isL2Mode && (cidrPrefix === 31 || cidrPrefix === 32)) {
      errors.cidr = [t("l2ModePrefixUnsupported")];
    }
  } else {
    if (!trimmedCidr) {
      if (formMode === "create") {
        errors.cidr = [t("validIpv6PrefixHint")];
      }
    } else if (ipv6Prefix === null || ipv6Range === null) {
      errors.cidr = [t("validIpv6PrefixHint")];
    } else if (isForbiddenIpv6Cidr(ipv6Range.network, ipv6Range.last)) {
      errors.cidr = [t("forbiddenIpv6Range")];
    } else if (isL2Mode && ipv6Prefix > 126) {
      errors.cidr = [t("l2ModeIpv6PrefixUnsupported")];
    }
  }

  // Validate optional first_usable / last_usable bounds
  const trimmedFirst = values.firstUsable?.trim() ?? "";
  const trimmedLast = values.lastUsable?.trim() ?? "";

  if (ipVersion === 4) {
    let firstNum: number | null = null;
    let lastNum: number | null = null;
    if (trimmedFirst !== "") {
      firstNum = parseIpv4ToNum(trimmedFirst);
      if (firstNum === null) {
        errors.first_usable = [t("firstUsableInvalidIpv4")];
      } else if ((firstNum >>> 16) === 0xa9fe) {
        errors.first_usable = [IPV4_LINK_LOCAL_ERROR];
      }
    }
    if (trimmedLast !== "") {
      lastNum = parseIpv4ToNum(trimmedLast);
      if (lastNum === null) {
        errors.last_usable = [t("lastUsableInvalidIpv4")];
      } else if ((lastNum >>> 16) === 0xa9fe) {
        errors.last_usable = [IPV4_LINK_LOCAL_ERROR];
      }
    }
    if (
      firstNum !== null &&
      lastNum !== null &&
      !errors.first_usable &&
      !errors.last_usable &&
      firstNum > lastNum
    ) {
      errors.first_usable = [t("firstUsableGreaterThanLast")];
    }
  } else {
    const defaultRange =
      trimmedCidr !== "" && ipv6Range !== null
        ? calculateIpv6UsableRange(trimmedCidr, values.networkMode as PoolNetworkMode)
        : null;
    const minAllowed = defaultRange ? parseIpv6ToBigInt(defaultRange.first) : null;
    const maxAllowed = defaultRange ? parseIpv6ToBigInt(defaultRange.last) : null;

    let firstBig: bigint | null = null;
    let lastBig: bigint | null = null;

    if (trimmedFirst !== "") {
      firstBig = parseIpv6ToBigInt(trimmedFirst);
      if (firstBig === null) {
        errors.first_usable = [t("firstUsableInvalidIpv6")];
      } else if (isForbiddenIpv6(firstBig)) {
        errors.first_usable = [t("forbiddenIpv6Range")];
      } else if (minAllowed !== null && maxAllowed !== null && (firstBig < minAllowed || firstBig > maxAllowed)) {
        errors.first_usable = [t("firstUsableOutsideCidr")];
      }
    }

    if (trimmedLast !== "") {
      lastBig = parseIpv6ToBigInt(trimmedLast);
      if (lastBig === null) {
        errors.last_usable = [t("lastUsableInvalidIpv6")];
      } else if (isForbiddenIpv6(lastBig)) {
        errors.last_usable = [t("forbiddenIpv6Range")];
      } else if (minAllowed !== null && maxAllowed !== null && (lastBig < minAllowed || lastBig > maxAllowed)) {
        errors.last_usable = [t("lastUsableOutsideCidr")];
      }
    }

    if (
      firstBig !== null &&
      lastBig !== null &&
      !errors.first_usable &&
      !errors.last_usable &&
      firstBig > lastBig
    ) {
      errors.first_usable = [t("firstUsableGreaterThanLast")];
    }
  }

  // Difference: Edit skips gateway validation when isGatewayLocked (hasAllocations && isL2Mode).
  const isGatewayLocked =
    values.isGatewayLocked ??
    (formMode === "edit" && Boolean(values.hasAllocations) && isL2Mode);

  if (!isGatewayLocked) {
    const gatewayErr = validateGatewayField(
      values.gateway,
      values.cidr,
      values.networkMode,
      t,
      ipVersion
    );
    if (gatewayErr) {
      errors.gateway = [gatewayErr];
    }
  }

  // Validate excluded IPs (max 1024, family-consistent, non-forbidden, inside CIDR for IPv6)
  const parsedExcluded = parseExcludedIps(values.excludedIps);
  if (parsedExcluded.length > MAX_EXCLUDED_IPS) {
    errors.excluded_ips = [t("excludedIpsMaxExceeded")];
  } else {
    for (const entry of parsedExcluded) {
      if (ipVersion === 4) {
        const v4 = parseIpv4ToNum(entry);
        if (v4 === null) {
          errors.excluded_ips = [t("excludedIpsInvalidIpv4")];
          break;
        }
        if ((v4 >>> 16) === 0xa9fe) {
          errors.excluded_ips = [IPV4_LINK_LOCAL_ERROR];
          break;
        }
      } else {
        const v6 = parseIpv6ToBigInt(entry);
        if (v6 === null) {
          errors.excluded_ips = [t("excludedIpsInvalidIpv6")];
          break;
        }
        if (isForbiddenIpv6(v6)) {
          errors.excluded_ips = [t("forbiddenIpv6Range")];
          break;
        }
        if (ipv6Range !== null && (v6 < ipv6Range.network || v6 > ipv6Range.last)) {
          errors.excluded_ips = [t("excludedIpsOutsideCidr")];
          break;
        }
      }
    }
  }

  // Validate DNS servers (mixed IPv4/IPv6 families are permitted)
  const parsedDns = parseDnsServers(values.dnsServers);
  for (const entry of parsedDns) {
    if (!isValidIpAddress(entry)) {
      errors.dns_servers = [t("dnsServersInvalidIp")];
      break;
    }
  }

  const cooldown = Number(values.cooldownSeconds);
  if (!Number.isFinite(cooldown) || cooldown < MIN_COOLDOWN_SECONDS) {
    errors.cooldown_seconds = [t("cooldownSecondsInvalid")];
  }

  return errors;
}

/**
 * Build the common subset of API payload fields shared by CreateIpPoolModal and EditIpPoolModal.
 * Modal-exclusive fields (`host_id` and `cidr` on Create; `active` on Edit) are omitted.
 */
export function buildIpPoolPayload(
  values: IpPoolFormValues & { mode?: "create" }
): CreateIpPoolCommonPayload;
export function buildIpPoolPayload(
  values: IpPoolFormValues & { mode: "edit" }
): EditIpPoolCommonPayload;
export function buildIpPoolPayload(values: IpPoolFormValues): IpPoolCommonPayload;
export function buildIpPoolPayload(values: IpPoolFormValues): IpPoolCommonPayload {
  const formMode: IpPoolFormMode = values.mode ?? "create";
  const trimmedParentInterface = values.parentInterface.trim();
  const parsedDns = parseDnsServers(values.dnsServers);
  const parsedExcluded = parseExcludedIps(values.excludedIps);
  const firstUsable = values.firstUsable?.trim() || undefined;
  const lastUsable = values.lastUsable?.trim() || undefined;
  const trimmedGateway = values.gateway.trim();
  const trimmedDescription = values.description?.trim() ?? "";
  // Values below the minimum (or invalid) fall back to the default.
  const rawCooldown = Number(values.cooldownSeconds);
  const cooldownSeconds = Number.isFinite(rawCooldown) && rawCooldown >= MIN_COOLDOWN_SECONDS ? rawCooldown : 300;
  const isPublic = values.isPublic ?? true;

  if (formMode === "edit") {
    const isL2Mode = values.networkMode === "bridged" || values.networkMode === "macvlan";
    const isGatewayLocked =
      values.isGatewayLocked ?? (Boolean(values.hasAllocations) && isL2Mode);

    return {
      name: values.name.trim(),
      description: trimmedDescription || null,
      dns_servers: parsedDns,
      excluded_ips: parsedExcluded,
      cooldown_seconds: cooldownSeconds,
      is_public: isPublic,
      ...(isGatewayLocked ? {} : { gateway: trimmedGateway || null }),
      first_usable: firstUsable,
      last_usable: lastUsable,
      parent_interface: values.networkMode === "manual" ? "" : trimmedParentInterface,
      ...(values.hasAllocations ? {} : { network_mode: values.networkMode }),
    };
  }

  return {
    name: values.name.trim(),
    ...(values.ipVersion !== undefined ? { ip_version: values.ipVersion } : {}),
    first_usable: firstUsable,
    last_usable: lastUsable,
    ...(values.networkMode !== "manual" ? { parent_interface: trimmedParentInterface } : {}),
    network_mode: values.networkMode,
    gateway: trimmedGateway || undefined,
    dns_servers: parsedDns.length > 0 ? parsedDns : undefined,
    excluded_ips: parsedExcluded.length > 0 ? parsedExcluded : undefined,
    cooldown_seconds: cooldownSeconds,
    is_public: isPublic,
    description: trimmedDescription || undefined,
  };
}
