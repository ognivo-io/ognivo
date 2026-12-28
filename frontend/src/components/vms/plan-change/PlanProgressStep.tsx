"use client";

import React from "react";
import {
  AlertTriangle,
  CheckCircle2,
  Info,
  Loader2,
  RefreshCw,
  XCircle,
} from "lucide-react";
import type { VpsPlanChange } from "@/lib/api";
import {
  translatePlanChangeErrorCode,
  translatePlanChangeStage,
  translatePlanChangeStatus,
  type TranslateFn,
} from "./planChangeI18n";
import {
  getPlanChangeStatusBadgeStyle,
  isPlanChangePollingActive,
} from "./planChangeStatus";

interface PlanProgressStepProps {
  activeChange: VpsPlanChange;
  pollingRefreshing: boolean;
  onRefreshStatus: (publicId: string) => void;
  t: TranslateFn;
}

/**
 * Step 4: Live status, stage, and completion/failure feedback for an active plan change.
 */
export function PlanProgressStep({
  activeChange,
  pollingRefreshing,
  onRefreshStatus,
  t,
}: PlanProgressStepProps) {
  return (
    <div className="space-y-4">
      <div className="p-5 rounded-2xl bg-zinc-50 dark:bg-zinc-800/40 border border-zinc-200 dark:border-zinc-800 space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <div className="text-[11px] font-medium text-zinc-500 dark:text-zinc-400">
              {t("vpsPlanChangeReferenceLabel")}
            </div>
            <div className="font-mono text-xs font-bold text-zinc-900 dark:text-zinc-100 mt-0.5">
              {activeChange.public_id}
            </div>
          </div>

          <div className="flex items-center gap-2">
            <span
              className={`inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold ${getPlanChangeStatusBadgeStyle(
                activeChange.status
              )}`}
            >
              {isPlanChangePollingActive(activeChange.status) && (
                <Loader2 className="w-3.5 h-3.5 animate-spin" />
              )}
              {activeChange.status === "completed" && (
                <CheckCircle2 className="w-3.5 h-3.5" />
              )}
              {activeChange.status === "failed" && <XCircle className="w-3.5 h-3.5" />}
              {activeChange.status === "reconciliation_required" && (
                <AlertTriangle className="w-3.5 h-3.5" />
              )}
              <span>{translatePlanChangeStatus(activeChange.status, t)}</span>
            </span>

            <button
              type="button"
              onClick={() => onRefreshStatus(activeChange.public_id)}
              disabled={pollingRefreshing}
              title={t("vpsPlansRefresh")}
              className="p-1.5 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-zinc-600 dark:text-zinc-300 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition disabled:opacity-50"
            >
              <RefreshCw
                className={`w-3.5 h-3.5 ${pollingRefreshing ? "animate-spin" : ""}`}
              />
            </button>
          </div>
        </div>

        {activeChange.stage && (
          <div className="flex items-center justify-between text-xs pt-3 border-t border-zinc-200 dark:border-zinc-700/60">
            <span className="text-zinc-500 dark:text-zinc-400">
              {t("vpsPlanChangeStageLabel")}
            </span>
            <span className="font-semibold text-zinc-900 dark:text-zinc-100">
              {translatePlanChangeStage(activeChange.stage, t)}
            </span>
          </div>
        )}

        <div className="flex items-center justify-between text-xs pt-3 border-t border-zinc-200 dark:border-zinc-700/60">
          <span className="text-zinc-500 dark:text-zinc-400">
            {t("vpsPlanChangeColTransition")}
          </span>
          <span className="font-semibold text-zinc-900 dark:text-zinc-100">
            {activeChange.from?.plan_name ?? t("vpsPlanChangeCustomResourcesLabel")}{" "}
            &rarr;{" "}
            {activeChange.to?.plan_name
              ? `${activeChange.to.plan_name} (${t("vpsPlanVersionLabel", {
                  version: activeChange.to.version ?? 1,
                })})`
              : t("vpsPlanChangeCustomResourcesLabel")}
          </span>
        </div>
      </div>

      {isPlanChangePollingActive(activeChange.status) && (
        <div className="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
          <Loader2 className="w-3.5 h-3.5 animate-spin text-blue-500" />
          <span>{t("vpsPlanChangePollingNotice")}</span>
        </div>
      )}

      {activeChange.status === "completed" && (
        <div className="p-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 flex items-start gap-2.5 text-xs text-emerald-700 dark:text-emerald-300">
          <CheckCircle2 className="w-4 h-4 text-emerald-500 shrink-0 mt-0.5" />
          <span>{t("vpsPlanChangeCompletedNotice")}</span>
        </div>
      )}

      {activeChange.status === "cancelled" && (
        <div className="p-4 rounded-2xl bg-zinc-500/10 border border-zinc-500/20 flex items-start gap-2.5 text-xs text-zinc-700 dark:text-zinc-300">
          <Info className="w-4 h-4 text-zinc-500 shrink-0 mt-0.5" />
          <span>{t("vpsPlanChangeCancelledNotice")}</span>
        </div>
      )}

      {activeChange.status === "failed" && (
        <div className="p-4 rounded-2xl bg-red-500/10 border border-red-500/20 space-y-1.5 text-xs text-red-700 dark:text-red-300">
          <div className="flex items-start gap-2.5 font-semibold">
            <XCircle className="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
            <span>
              {activeChange.error_code
                ? translatePlanChangeErrorCode(activeChange.error_code, t)
                : t("vpsPlanChangeFailedNotice")}
            </span>
          </div>
          {activeChange.error_message && (
            <p className="pl-6 text-[11px] text-red-600/90 dark:text-red-300/90 break-words">
              {activeChange.error_message}
            </p>
          )}
        </div>
      )}

      {activeChange.status === "reconciliation_required" && (
        <div className="p-4 rounded-2xl bg-orange-500/10 border border-orange-500/25 space-y-1.5 text-xs text-orange-800 dark:text-orange-300">
          <div className="flex items-start gap-2.5 font-semibold">
            <AlertTriangle className="w-4 h-4 text-orange-500 shrink-0 mt-0.5" />
            <span>{t("vpsPlanChangeReconciliationNotice")}</span>
          </div>
          <div className="pl-6 font-mono text-[11px] text-orange-700 dark:text-orange-200">
            {t("vpsPlanChangeReferenceLabel")}: {activeChange.public_id}
          </div>
        </div>
      )}
    </div>
  );
}
