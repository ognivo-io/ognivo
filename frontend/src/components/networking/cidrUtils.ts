export type PoolNetworkMode = "routed" | "bridged" | "macvlan" | "manual";
export type IpFamily = 4 | 6;
type TranslationKey = string;

export const DEFAULT_DNS_SERVERS_V4 = "1.1.1.1, 8.8.8.8";
export const DEFAULT_DNS_SERVERS_V6 = "2606:4700:4700::1111, 2001:4860:4860::8888";
export const IPV4_LINK_LOCAL_ERROR =
  "Link-local addresses (169.254.0.0/16) cannot be used as pool CIDR, gateway, or excluded IPs.";

const BIGINT_ZERO = BigInt(0);
const BIGINT_ONE = BigInt(1);
const BIGINT_SIXTEEN = BigInt(16);
const BIGINT_128 = BigInt(128);
const IPV6_MAX = (BIGINT_ONE << BIGINT_128) - BIGINT_ONE;
const IPV6_HEX_GROUP_RE = /^[0-9a-fA-F]{1,4}$/;

/**
 * Parse a dotted-quad IPv4 string into an unsigned 32-bit integer, or null if invalid.
 */
export function parseIpv4ToNum(ip: string): number | null {
  const trimmed = ip.trim();
  const octets = trimmed.split(".");
  if (octets.length !== 4) return null;
  const nums: number[] = [];
  for (const part of octets) {
    if (!/^\d+$/.test(part)) return null;
    if (part.length > 1 && part.startsWith("0")) return null;
    const n = Number(part);
    if (n < 0 || n > 255) return null;
    nums.push(n);
  }
  return ((nums[0] << 24) | (nums[1] << 16) | (nums[2] << 8) | nums[3]) >>> 0;
}

/**
 * Format an unsigned 32-bit integer as dotted-quad IPv4.
 */
export function formatIpv4FromNum(n: number): string {
  return [(n >>> 24) & 255, (n >>> 16) & 255, (n >>> 8) & 255, n & 255].join(".");
}

/**
 * Expand an array of IPv6 token strings (handling optional trailing embedded IPv4) into 16-bit integer groups.
 */
function parseIpv6TokenList(tokens: string[], allowEmbeddedIpv4: boolean): number[] | null {
  const groups: number[] = [];
  for (let i = 0; i < tokens.length; i++) {
    const token = tokens[i];
    if (allowEmbeddedIpv4 && i === tokens.length - 1 && token.includes(".")) {
      const v4 = parseIpv4ToNum(token);
      if (v4 === null) return null;
      groups.push((v4 >>> 16) & 0xffff, v4 & 0xffff);
      continue;
    }
    if (!IPV6_HEX_GROUP_RE.test(token)) return null;
    groups.push(parseInt(token, 16));
  }
  return groups;
}

/**
 * Parse an IPv6 address string (compressed, expanded, or IPv4-embedded) into an unsigned 128-bit BigInt, or null if invalid.
 */
export function parseIpv6ToBigInt(ip: string): bigint | null {
  const trimmed = ip.trim();
  if (!trimmed || trimmed.includes("/") || trimmed.includes("%") || trimmed.includes("[") || trimmed.includes("]")) {
    return null;
  }

  const dblColonParts = trimmed.split("::");
  if (dblColonParts.length > 2) return null;

  let words: number[];
  if (dblColonParts.length === 2) {
    const [leftRaw, rightRaw] = dblColonParts;
    const leftTokens = leftRaw === "" ? [] : leftRaw.split(":");
    const rightTokens = rightRaw === "" ? [] : rightRaw.split(":");

    // With "::", embedded IPv4 may only appear in the right half (or when right is non-empty).
    const leftGroups = parseIpv6TokenList(leftTokens, false);
    const rightGroups = parseIpv6TokenList(rightTokens, true);
    if (!leftGroups || !rightGroups) return null;

    const totalPresent = leftGroups.length + rightGroups.length;
    if (totalPresent >= 8) return null;

    const zeroFill = new Array<number>(8 - totalPresent).fill(0);
    words = [...leftGroups, ...zeroFill, ...rightGroups];
  } else {
    const tokens = trimmed.split(":");
    const groups = parseIpv6TokenList(tokens, true);
    if (!groups || groups.length !== 8) return null;
    words = groups;
  }

  let result = BIGINT_ZERO;
  for (const w of words) {
    result = (result << BIGINT_SIXTEEN) | BigInt(w);
  }
  return result;
}

/**
 * Format an unsigned 128-bit BigInt as canonical lowercase RFC 5952 IPv6 text.
 */
export function formatIpv6FromBigInt(value: bigint): string {
  if (value < BIGINT_ZERO || value > IPV6_MAX) {
    throw new RangeError("IPv6 BigInt value out of 128-bit unsigned range.");
  }

  const groups = new Array<number>(8);
  let remaining = value;
  const mask16 = BigInt(0xffff);
  for (let i = 7; i >= 0; i--) {
    groups[i] = Number(remaining & mask16);
    remaining = remaining >> BIGINT_SIXTEEN;
  }

  let bestStart = -1;
  let bestLen = 0;
  let curStart = -1;
  let curLen = 0;

  for (let i = 0; i < 8; i++) {
    if (groups[i] === 0) {
      if (curStart === -1) {
        curStart = i;
        curLen = 1;
      } else {
        curLen += 1;
      }
      if (curLen > bestLen) {
        bestStart = curStart;
        bestLen = curLen;
      }
    } else {
      curStart = -1;
      curLen = 0;
    }
  }

  const hex = groups.map((g) => g.toString(16));
  if (bestLen < 2) {
    return hex.join(":");
  }

  const left = hex.slice(0, bestStart).join(":");
  const right = hex.slice(bestStart + bestLen).join(":");
  return `${left}::${right}`;
}

/**
 * Normalize an IPv6 address string to canonical RFC 5952 form, or return null if invalid.
 */
export function canonicalizeIpv6(ip: string): string | null {
  const val = parseIpv6ToBigInt(ip);
  return val === null ? null : formatIpv6FromBigInt(val);
}

/**
 * Return true when an IPv6 address falls in fe80::/10 (link-local unicast).
 */
export function isIpv6LinkLocal(addr: bigint): boolean {
  return (addr >> BigInt(118)) === BigInt(0x3fa);
}

/**
 * Return true when an IPv6 address is :: (unspecified), ::1 (loopback), ff00::/8 (multicast),
 * fe80::/10 (link-local), or ::ffff:0:0/96 (IPv4-mapped). ULA fc00::/7 is allowed.
 */
export function isForbiddenIpv6(addr: bigint): boolean {
  const isUnspecified = addr === BIGINT_ZERO;
  const isLoopback = addr === BIGINT_ONE;
  const isMulticast = (addr >> BigInt(120)) === BigInt(0xff);
  const isMappedIpv4 = (addr >> BigInt(32)) === BigInt(0xffff);
  return isUnspecified || isLoopback || isMulticast || isIpv6LinkLocal(addr) || isMappedIpv4;
}

/**
 * Return true when an IPv6 CIDR range [network, last] overlaps any forbidden IPv6 range.
 */
export function isForbiddenIpv6Cidr(network: bigint, last: bigint): boolean {
  const rangesOverlap = (aStart: bigint, aEnd: bigint, bStart: bigint, bEnd: bigint): boolean =>
    aStart <= bEnd && bStart <= aEnd;

  // ::/128
  if (rangesOverlap(network, last, BIGINT_ZERO, BIGINT_ZERO)) return true;
  // ::1/128
  if (rangesOverlap(network, last, BIGINT_ONE, BIGINT_ONE)) return true;
  // ff00::/8
  const ffStart = BigInt(0xff) << BigInt(120);
  const ffEnd = ffStart | ((BIGINT_ONE << BigInt(120)) - BIGINT_ONE);
  if (rangesOverlap(network, last, ffStart, ffEnd)) return true;
  // fe80::/10
  const fe80Start = BigInt(0x3fa) << BigInt(118);
  const fe80End = fe80Start | ((BIGINT_ONE << BigInt(118)) - BIGINT_ONE);
  if (rangesOverlap(network, last, fe80Start, fe80End)) return true;
  // ::ffff:0:0/96
  const mappedStart = BigInt(0xffff) << BigInt(32);
  const mappedEnd = mappedStart | ((BIGINT_ONE << BigInt(32)) - BIGINT_ONE);
  if (rangesOverlap(network, last, mappedStart, mappedEnd)) return true;

  return false;
}

/**
 * Return true if the input string is a valid IPv4 or IPv6 address (optionally restricted to one family).
 */
export function isValidIpAddress(ip: string, family?: IpFamily): boolean {
  if (family === 4) return parseIpv4ToNum(ip) !== null;
  if (family === 6) return parseIpv6ToBigInt(ip) !== null;
  return parseIpv4ToNum(ip) !== null || parseIpv6ToBigInt(ip) !== null;
}

/**
 * Extract the prefix length (0-32 for IPv4, 0-128 for IPv6) from a CIDR string, or null if invalid.
 */
export function parseCidrPrefix(cidr: string, family?: IpFamily): number | null {
  const parts = cidr.trim().split("/");
  if (parts.length !== 2 || !/^\d+$/.test(parts[1])) return null;
  const prefix = parseInt(parts[1], 10);
  const effectiveFamily: IpFamily = family ?? (parts[0].includes(":") ? 6 : 4);
  const maxPrefix = effectiveFamily === 6 ? 128 : 32;
  if (isNaN(prefix) || prefix < 0 || prefix > maxPrefix) return null;
  return prefix;
}

/**
 * Parse a /16-/32 IPv4 CIDR string into network/broadcast bounds and a formatter helper.
 */
export function parseCidrRange(cidr: string): {
  ipStr: string;
  prefix: number;
  network: number;
  broadcast: number;
  numToIp: (n: number) => string;
} | null {
  const parts = cidr.trim().split("/");
  if (parts.length !== 2 || !/^\d+$/.test(parts[1])) return null;
  const ipStr = parts[0].trim();
  const prefix = parseInt(parts[1], 10);
  if (isNaN(prefix) || prefix < 16 || prefix > 32) return null;

  const ipNum = parseIpv4ToNum(ipStr);
  if (ipNum === null) return null;

  const mask = prefix === 32 ? 0xffffffff : (0xffffffff << (32 - prefix)) >>> 0;
  const network = (ipNum & mask) >>> 0;
  const broadcast = (network | (~mask >>> 0)) >>> 0;

  return { ipStr, prefix, network, broadcast, numToIp: formatIpv4FromNum };
}

/**
 * Parse a /48-/128 IPv6 CIDR string into BigInt network/last bounds and a formatter helper.
 */
export function parseIpv6CidrRange(cidr: string): {
  ipStr: string;
  canonicalCidr: string;
  prefix: number;
  network: bigint;
  last: bigint;
  bigIntToIp: (n: bigint) => string;
} | null {
  const parts = cidr.trim().split("/");
  if (parts.length !== 2 || !/^\d+$/.test(parts[1])) return null;
  const prefix = parseInt(parts[1], 10);
  if (isNaN(prefix) || prefix < 48 || prefix > 128) return null;

  const ipVal = parseIpv6ToBigInt(parts[0]);
  if (ipVal === null) return null;

  const hostBits = BigInt(128 - prefix);
  const hostMask = (BIGINT_ONE << hostBits) - BIGINT_ONE;
  const networkMask = IPV6_MAX ^ hostMask;
  const network = ipVal & networkMask;
  const last = network | hostMask;
  const ipStr = formatIpv6FromBigInt(ipVal);
  const canonicalCidr = `${formatIpv6FromBigInt(network)}/${prefix}`;

  return { ipStr, canonicalCidr, prefix, network, last, bigIntToIp: formatIpv6FromBigInt };
}

/**
 * Calculate default first/last usable IPs and gateway for an IPv6 CIDR and network mode.
 * Policy: /128 -> single IP; /127 -> both IPs (RFC 6164); /65-/126 -> network+1..last;
 * /48-/64 -> network+1..last-128 (RFC 2526 reserved anycast IDs).
 */
export function calculateIpv6UsableRange(
  cidr: string,
  networkMode: PoolNetworkMode
): { first: string; last: string; gateway: string } | null {
  const range = parseIpv6CidrRange(cidr);
  if (!range) return null;

  const { prefix, network, last, bigIntToIp } = range;

  if (prefix === 128) {
    const addr = bigIntToIp(network);
    return { gateway: "", first: addr, last: addr };
  }

  if (prefix === 127) {
    return {
      gateway: "",
      first: bigIntToIp(network),
      last: bigIntToIp(last),
    };
  }

  const firstBig = network + BIGINT_ONE;
  const lastBig = prefix <= 64 ? last - BIGINT_128 : last;
  const first = bigIntToIp(firstBig);

  return {
    gateway: networkMode === "routed" ? "" : first,
    first,
    last: bigIntToIp(lastBig),
  };
}

/**
 * Calculate default first/last usable IPs and gateway for a CIDR, network mode, and optional IP family.
 */
export function calculateUsableRange(
  cidr: string,
  networkMode: PoolNetworkMode,
  ipVersion?: IpFamily
): { first: string; last: string; gateway: string } | null {
  const family: IpFamily = ipVersion ?? (cidr.includes(":") ? 6 : 4);
  if (family === 6) {
    return calculateIpv6UsableRange(cidr, networkMode);
  }

  const range = parseCidrRange(cidr);
  if (!range) return null;

  const { ipStr, prefix, network, broadcast, numToIp } = range;

  if (prefix === 32) {
    return {
      gateway: "",
      first: ipStr,
      last: ipStr,
    };
  }

  if (prefix === 31) {
    return {
      gateway: "",
      first: numToIp(network),
      last: numToIp(broadcast),
    };
  }

  if (networkMode === "routed") {
    return {
      gateway: "",
      first: numToIp(network + 1),
      last: numToIp(broadcast - 1),
    };
  }

  return {
    gateway: numToIp(network + 1),
    first: numToIp(network + 1),
    last: numToIp(broadcast - 1),
  };
}

/**
 * Return the first validation error message for a field (including nested dotted keys).
 */
export function getFieldError(errors: Record<string, string[]>, field: string): string | null {
  if (errors[field] && errors[field].length > 0) {
    return errors[field][0];
  }
  const nestedKey = Object.keys(errors).find((k) => k.startsWith(`${field}.`));
  if (nestedKey && errors[nestedKey]?.length > 0) {
    return errors[nestedKey][0];
  }
  return null;
}

/**
 * Validate a pool gateway input against the pool CIDR, network mode, and IP family.
 */
export function validateGatewayField(
  gatewayInput: string,
  cidrInput: string,
  mode: string,
  t: (key: TranslationKey) => string,
  ipVersion?: IpFamily
): string | null {
  const trimmedGw = gatewayInput.trim();
  const isL2 = mode === "bridged" || mode === "macvlan";
  const family: IpFamily = ipVersion ?? (cidrInput.includes(":") ? 6 : 4);

  if (family === 6) {
    if (isL2 && !trimmedGw) {
      return t("gatewayRequiredForL2Modes");
    }

    if (trimmedGw === "") {
      return null;
    }

    const gwVal = parseIpv6ToBigInt(trimmedGw);
    if (gwVal === null) {
      return t("gatewayInvalidIpv6");
    }

    const allowLinkLocal = isL2 || mode === "manual";
    if (isIpv6LinkLocal(gwVal)) {
      return allowLinkLocal ? null : t("forbiddenIpv6Range");
    }

    if (isForbiddenIpv6(gwVal)) {
      return t("forbiddenIpv6Range");
    }

    const range = parseIpv6CidrRange(cidrInput);
    if (range !== null) {
      if (gwVal < range.network || gwVal > range.last) {
        return t("gatewayOutsideCidr");
      }
      if (range.prefix < 127 && gwVal === range.network) {
        return t("gatewayNetworkAddress");
      }
    }

    return null;
  }

  const range = parseCidrRange(cidrInput);
  const prefix = range?.prefix ?? parseCidrPrefix(cidrInput, 4);

  if (isL2 && !trimmedGw) {
    return t("gatewayRequiredForL2Modes");
  }

  if (mode === "manual" && prefix !== null && prefix <= 30 && !trimmedGw) {
    return t("gatewayRequiredForManualSubnets");
  }

  if (trimmedGw !== "") {
    const gwNum = parseIpv4ToNum(trimmedGw);
    if (gwNum === null) {
      return t("gatewayInvalidIpv4");
    }

    if ((gwNum >>> 16) === 0xa9fe) {
      return IPV4_LINK_LOCAL_ERROR;
    }

    if (range !== null) {
      if (gwNum < range.network || gwNum > range.broadcast) {
        return t("gatewayOutsideCidr");
      }
      if (
        range.prefix <= 30 &&
        (gwNum === range.network || gwNum === range.broadcast)
      ) {
        return t("gatewayNetworkOrBroadcast");
      }
    }
  }

  return null;
}
