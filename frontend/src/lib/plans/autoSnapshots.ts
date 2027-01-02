export type AutoSnapshotFrequencyValue = "daily" | "weekly";

export const AUTO_SNAPSHOT_RETENTION_MIN = 1;
export const AUTO_SNAPSHOT_RETENTION_MAX = 14;
export const DEFAULT_AUTO_SNAPSHOT_RETENTION = 3;

export interface AutoSnapshotPolicyInput {
  enabled: boolean;
  frequency: AutoSnapshotFrequencyValue | string;
  retention: string | number;
}

export type AutoSnapshotValidationResult =
  | {
      valid: true;
      frequency: AutoSnapshotFrequencyValue | null;
      retention: number | null;
    }
  | {
      valid: false;
      reason: "frequency" | "retention";
    };

export function isAutoSnapshotFrequency(
  value: unknown
): value is AutoSnapshotFrequencyValue {
  return value === "daily" || value === "weekly";
}

export function validateAutoSnapshotPolicy(
  input: AutoSnapshotPolicyInput
): AutoSnapshotValidationResult {
  if (!input.enabled) {
    return {
      valid: true,
      frequency: null,
      retention: null,
    };
  }

  if (!isAutoSnapshotFrequency(input.frequency)) {
    return { valid: false, reason: "frequency" };
  }

  const parsedRetention =
    typeof input.retention === "number"
      ? input.retention
      : Number.parseInt(input.retention, 10);

  if (
    !Number.isInteger(parsedRetention) ||
    parsedRetention < AUTO_SNAPSHOT_RETENTION_MIN ||
    parsedRetention > AUTO_SNAPSHOT_RETENTION_MAX
  ) {
    return { valid: false, reason: "retention" };
  }

  return {
    valid: true,
    frequency: input.frequency,
    retention: parsedRetention,
  };
}

export function buildAutoSnapshotPayload(input: AutoSnapshotPolicyInput): {
  auto_snapshot_frequency: AutoSnapshotFrequencyValue | null;
  auto_snapshot_retention: number | null;
} {
  const result = validateAutoSnapshotPolicy(input);
  if (!result.valid) {
    return {
      auto_snapshot_frequency: null,
      auto_snapshot_retention: null,
    };
  }

  return {
    auto_snapshot_frequency: result.frequency,
    auto_snapshot_retention: result.retention,
  };
}

export function hasActiveAutoSnapshots(
  policy?: {
    auto_snapshot_frequency?: string | null;
    auto_snapshot_retention?: number | null;
  } | null
): boolean {
  if (!policy) return false;
  return (
    isAutoSnapshotFrequency(policy.auto_snapshot_frequency) &&
    typeof policy.auto_snapshot_retention === "number" &&
    policy.auto_snapshot_retention >= AUTO_SNAPSHOT_RETENTION_MIN
  );
}
