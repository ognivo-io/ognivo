import { ApiError } from "@/lib/api";
import {
  PLAN_CHANGE_CODE_KEYS,
  QUOTA_KIND_KEYS,
  translatePlanChangeErrorCode,
  type TranslateFn,
} from "./planChangeI18n";

export type ChangePlanStep = "select" | "preview" | "confirm" | "progress";

export const PLAN_CHANGE_POLL_INTERVAL_MS = 2500;

export function getPlanChangeStatusBadgeStyle(status: string): string {
  switch (status.toLowerCase()) {
    case "completed":
      return "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20";
    case "pending":
    case "awaiting_authorization":
      return "bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20";
    case "applying":
      return "bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20";
    case "reconciliation_required":
      return "bg-orange-500/10 text-orange-600 dark:text-orange-400 border border-orange-500/20";
    case "failed":
      return "bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20";
    case "cancelled":
    default:
      return "bg-gray-500/10 text-gray-600 dark:text-gray-400 border border-gray-500/20";
  }
}

export function getDirectionBadgeStyle(direction: string | undefined): string {
  switch ((direction ?? "unchanged").toLowerCase()) {
    case "increase":
    case "set":
      return "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20";
    case "decrease":
    case "remove":
      return "bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20";
    case "unchanged":
    default:
      return "bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400 border border-gray-200 dark:border-gray-700";
  }
}

export function isPlanChangePollingActive(status: string | undefined): boolean {
  if (!status) return false;
  return ["pending", "awaiting_authorization", "applying"].includes(status.toLowerCase());
}

export function isPlanChangeCancellableStatus(status: string | undefined): boolean {
  if (!status) return false;
  return ["pending", "awaiting_authorization"].includes(status.toLowerCase());
}

export function isPlanChangeActiveStatus(status: string | undefined): boolean {
  if (!status) return false;
  return [
    "pending",
    "awaiting_authorization",
    "applying",
    "reconciliation_required",
  ].includes(status.toLowerCase());
}

export function generatePlanChangeIdempotencyKey(): string {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  return `pc-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export function extractPlanChangeApiErrorMessage(
  err: unknown,
  t: TranslateFn,
  fallback: string
): string {
  if (err instanceof ApiError) {
    if (err.errors && typeof err.errors === "object") {
      for (const [field, messages] of Object.entries(err.errors)) {
        const upperField = field.toUpperCase();
        if (PLAN_CHANGE_CODE_KEYS[upperField]) {
          return translatePlanChangeErrorCode(upperField, t);
        }
        if (QUOTA_KIND_KEYS[field.toLowerCase()]) {
          return translatePlanChangeErrorCode("QUOTA_EXCEEDED", t, field);
        }
        if (field === "authorization") {
          return translatePlanChangeErrorCode("EXTENSION_AUTHORIZATION_DENIED", t);
        }
        if (field === "vps_plan_version_id" && err.status === 422) {
          const joined = Array.isArray(messages) ? messages.join(" ") : "";
          if (joined.toLowerCase().includes("restricted to administrators")) {
            return translatePlanChangeErrorCode("RESOURCE_OVERRIDE_NOT_ALLOWED", t);
          }
        }
      }

      const details = Object.values(err.errors)
        .flat()
        .filter((msg): msg is string => typeof msg === "string" && msg.trim().length > 0);
      if (details.length > 0) {
        return details.join(" ");
      }
    }

    if (err.status === 409) {
      return translatePlanChangeErrorCode("ANOTHER_CHANGE_IN_PROGRESS", t);
    }
    if (err.status === 503) {
      return translatePlanChangeErrorCode("HOST_UNREACHABLE", t);
    }

    return err.message || fallback;
  }

  if (err instanceof Error && err.message) {
    return err.message;
  }

  return fallback;
}
