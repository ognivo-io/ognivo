/**
 * Resolve the primary observed IP address for a family from the most specific available source.
 */
export function resolveObservedAddress(sources: {
  entryObserved?: string | null;
  primaryObserved?: string | null;
  topLevelObserved?: string | null;
}): string | null {
  const candidates = [
    sources.entryObserved,
    sources.primaryObserved,
    sources.topLevelObserved,
  ];

  for (const candidate of candidates) {
    if (typeof candidate === "string" && candidate.trim().length > 0) {
      return candidate.trim();
    }
  }

  return null;
}

/**
 * Format an IP mismatch tooltip showing both expected and observed addresses when available.
 */
export function formatMismatchTooltip(
  expectedAddress: string,
  observedAddress: string | null | undefined,
  template: string,
  fallback: string
): string {
  if (typeof observedAddress !== "string" || observedAddress.trim().length === 0) {
    return fallback;
  }

  return template
    .replace("{expected}", expectedAddress)
    .replace("{observed}", observedAddress.trim());
}
