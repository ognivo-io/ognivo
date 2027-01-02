import type { VpsPlanChangeBlockingReason } from "@/lib/api";

export type TranslateFn = (key: string, params?: Record<string, string | number>) => string;

export const PLAN_CHANGE_CODE_KEYS: Record<string, string> = {
  VM_STATE_NOT_SUPPORTED: "vpsPlanChangeCode_VM_STATE_NOT_SUPPORTED",
  ANOTHER_CHANGE_IN_PROGRESS: "vpsPlanChangeCode_ANOTHER_CHANGE_IN_PROGRESS",
  PLAN_NOT_AVAILABLE: "vpsPlanChangeCode_PLAN_NOT_AVAILABLE",
  VERSION_NOT_AVAILABLE: "vpsPlanChangeCode_VERSION_NOT_AVAILABLE",
  NO_CHANGE: "vpsPlanChangeCode_NO_CHANGE",
  INSTANCE_TYPE_MISMATCH: "vpsPlanChangeCode_INSTANCE_TYPE_MISMATCH",
  DISK_SHRINK_NOT_SUPPORTED: "vpsPlanChangeCode_DISK_SHRINK_NOT_SUPPORTED",
  QUOTA_EXCEEDED: "vpsPlanChangeCode_QUOTA_EXCEEDED",
  HOST_UNREACHABLE: "vpsPlanChangeCode_HOST_UNREACHABLE",
  HOST_CAPACITY_EXCEEDED: "vpsPlanChangeCode_HOST_CAPACITY_EXCEEDED",
  NETWORK_LIMIT_NOT_SUPPORTED_MODE: "vpsPlanChangeCode_NETWORK_LIMIT_NOT_SUPPORTED_MODE",
  REQUIRES_SHUTDOWN_NOT_SUPPORTED: "vpsPlanChangeCode_REQUIRES_SHUTDOWN_NOT_SUPPORTED",
  NETWORK_LIMIT_NO_NIC: "vpsPlanChangeCode_NETWORK_LIMIT_NO_NIC",
  DRIVER_OPERATION_UNSUPPORTED: "vpsPlanChangeCode_DRIVER_OPERATION_UNSUPPORTED",
  EXTENSION_AUTHORIZATION_DENIED: "vpsPlanChangeCode_EXTENSION_AUTHORIZATION_DENIED",
  EXTENSION_AUTHORIZATION_UNAVAILABLE: "vpsPlanChangeCode_EXTENSION_AUTHORIZATION_UNAVAILABLE",
  RESOURCE_OVERRIDE_NOT_ALLOWED: "vpsPlanChangeCode_RESOURCE_OVERRIDE_NOT_ALLOWED",
  CUSTOM_TO_PLAN_NOT_ALLOWED: "vpsPlanChangeCode_CUSTOM_TO_PLAN_NOT_ALLOWED",
  PLAN_TO_CUSTOM_NOT_ALLOWED: "vpsPlanChangeCode_PLAN_TO_CUSTOM_NOT_ALLOWED",
  CUSTOM_RESOURCES_NOT_ALLOWED: "vpsPlanChangeCode_CUSTOM_RESOURCES_NOT_ALLOWED",
  PLAN_MODE_MISMATCH: "vpsPlanChangeCode_PLAN_MODE_MISMATCH",
  PLAN_CHANGE_BLOCKED: "vpsPlanChangeCode_PLAN_CHANGE_BLOCKED",
  PLAN_CHANGE_CANNOT_BE_CANCELLED: "vpsPlanChangeCode_PLAN_CHANGE_CANNOT_BE_CANCELLED",
  VM_NOT_FOUND: "vpsPlanChangeCode_VM_NOT_FOUND",
  AUTHORIZATION_TIMEOUT: "vpsPlanChangeCode_AUTHORIZATION_TIMEOUT",
  APPLY_JOB_FAILED: "vpsPlanChangeCode_APPLY_JOB_FAILED",
  APPLY_TIMEOUT: "vpsPlanChangeCode_APPLY_TIMEOUT",
  EMPTY_DRIVER_RESULT: "vpsPlanChangeCode_EMPTY_DRIVER_RESULT",
  DRIVER_UNAVAILABLE: "vpsPlanChangeCode_DRIVER_UNAVAILABLE",
  HYPERVISOR_EXCEPTION: "vpsPlanChangeCode_HYPERVISOR_EXCEPTION",
  HYPERVISOR_OPERATION_FAILED: "vpsPlanChangeCode_HYPERVISOR_OPERATION_FAILED",
  HYPERVISOR_ERROR: "vpsPlanChangeCode_HYPERVISOR_ERROR",
  RESOURCE_UPDATE_REJECTED: "vpsPlanChangeCode_RESOURCE_UPDATE_REJECTED",
  RESOURCE_UPDATE_FAILED: "vpsPlanChangeCode_RESOURCE_UPDATE_FAILED",
  CONCURRENT_MODIFICATION: "vpsPlanChangeCode_CONCURRENT_MODIFICATION",
  PROJECT_LIMIT_EXCEEDED: "vpsPlanChangeCode_PROJECT_LIMIT_EXCEEDED",
  INVALID_RESOURCE_SPEC: "vpsPlanChangeCode_INVALID_RESOURCE_SPEC",
  INSTANCE_FETCH_FAILED: "vpsPlanChangeCode_INSTANCE_FETCH_FAILED",
  CONNECTION_ERROR: "vpsPlanChangeCode_CONNECTION_ERROR",
  INVALID_OPERATION_ID: "vpsPlanChangeCode_INVALID_OPERATION_ID",
  OPERATION_QUERY_ERROR: "vpsPlanChangeCode_OPERATION_QUERY_ERROR",
  OPERATION_NOT_FOUND: "vpsPlanChangeCode_OPERATION_NOT_FOUND",
  PARTIAL_APPLY: "vpsPlanChangeCode_PARTIAL_APPLY",
  STORAGE_QUOTA_UNSUPPORTED: "vpsPlanChangeCode_STORAGE_QUOTA_UNSUPPORTED",
  NIC_TYPE_UNSUPPORTED: "vpsPlanChangeCode_NIC_TYPE_UNSUPPORTED",
  DISK_SHRINK: "vpsPlanChangeCode_DISK_SHRINK",
  VERIFY_HOST_UNREACHABLE: "vpsPlanChangeCode_VERIFY_HOST_UNREACHABLE",
  VERIFY_RESOURCE_MISMATCH: "vpsPlanChangeCode_VERIFY_RESOURCE_MISMATCH",
  RECONCILE_RESOURCE_MISMATCH: "vpsPlanChangeCode_RECONCILE_RESOURCE_MISMATCH",
  NOT_APPLIED: "vpsPlanChangeCode_NOT_APPLIED",
  RECONCILED_FAILED: "vpsPlanChangeCode_RECONCILED_FAILED",
};

export const QUOTA_KIND_KEYS: Record<string, string> = {
  cpu: "vpsPlanChangeCode_QUOTA_EXCEEDED_CPU",
  ram: "vpsPlanChangeCode_QUOTA_EXCEEDED_RAM",
  disk: "vpsPlanChangeCode_QUOTA_EXCEEDED_DISK",
};

export function translatePlanChangeErrorCode(
  code: string | null | undefined,
  t: TranslateFn,
  kind?: string | null
): string {
  if (!code) {
    return t("vpsPlanChangeCodeFallback");
  }
  const normalized = code.trim().toUpperCase();
  if (normalized === "QUOTA_EXCEEDED" && kind) {
    const kindKey = QUOTA_KIND_KEYS[kind.trim().toLowerCase()];
    if (kindKey) {
      return t(kindKey);
    }
  }
  const key = PLAN_CHANGE_CODE_KEYS[normalized];
  return key ? t(key) : t("vpsPlanChangeCodeFallback");
}

export function translatePlanChangeBlockingReason(
  reason: VpsPlanChangeBlockingReason,
  t: TranslateFn
): string {
  return translatePlanChangeErrorCode(reason.code, t, reason.kind);
}

export function translatePlanChangeWarning(code: string, t: TranslateFn): string {
  switch (code.trim().toUpperCase()) {
    case "DISK_GUEST_RESIZE_MAY_BE_REQUIRED":
      return t("vpsPlanChangeWarningDiskGuestResize");
    case "AUTO_SNAPSHOTS_DISABLED":
      return t("snapshotAutoDowngradeNotice");
    case "AUTO_SNAPSHOTS_RETENTION_REDUCED":
      return `${t("vpsPlanAutoSnapshotsLabel")}: ${t("vpsPlanChangeDirDecrease")}`;
    default:
      return t("vpsPlanChangeWarningGeneric");
  }
}

export function translatePlanChangeStatus(status: string, t: TranslateFn): string {
  switch (status.toLowerCase()) {
    case "pending":
      return t("vpsPlanChangeStatusPending");
    case "awaiting_authorization":
      return t("vpsPlanChangeStatusAwaitingAuthorization");
    case "applying":
      return t("vpsPlanChangeStatusApplying");
    case "completed":
      return t("vpsPlanChangeStatusCompleted");
    case "failed":
      return t("vpsPlanChangeStatusFailed");
    case "cancelled":
      return t("vpsPlanChangeStatusCancelled");
    case "reconciliation_required":
      return t("vpsPlanChangeStatusReconciliationRequired");
    default:
      return t("vpsPlanChangeStatusUnknown");
  }
}

export function translatePlanChangeStage(
  stage: string | null | undefined,
  t: TranslateFn
): string {
  if (!stage) {
    return t("vpsPlanChangeStageUnknown");
  }
  switch (stage.toLowerCase()) {
    case "authorization":
      return t("vpsPlanChangeStageAuthorization");
    case "validating":
      return t("vpsPlanChangeStageValidating");
    case "applying":
      return t("vpsPlanChangeStageApplying");
    case "verifying":
      return t("vpsPlanChangeStageVerifying");
    case "committing":
      return t("vpsPlanChangeStageCommitting");
    default:
      return t("vpsPlanChangeStageUnknown");
  }
}

export function translatePlanChangeDirection(
  direction: string | undefined,
  t: TranslateFn
): string {
  switch ((direction ?? "unchanged").toLowerCase()) {
    case "increase":
      return t("vpsPlanChangeDirIncrease");
    case "decrease":
      return t("vpsPlanChangeDirDecrease");
    case "set":
      return t("vpsPlanChangeDirSet");
    case "remove":
      return t("vpsPlanChangeDirRemove");
    case "unchanged":
    default:
      return t("vpsPlanChangeDirUnchanged");
  }
}
