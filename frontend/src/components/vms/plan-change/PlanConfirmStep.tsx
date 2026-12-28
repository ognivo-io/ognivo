"use client";

import React from "react";
import { AlertCircle, AlertTriangle, Info } from "lucide-react";
import type { VpsPlanChangePreview } from "@/lib/api";
import { formatPlanRam } from "@/components/plans/VpsPlanCard";
import { translatePlanChangeWarning, type TranslateFn } from "./planChangeI18n";

interface PlanConfirmStepProps {
  preview: VpsPlanChangePreview;
  submitError: string | null;
  t: TranslateFn;
}

/**
 * Step 3: Final summary and confirmation before submitting the plan change.
 */
export function PlanConfirmStep({ preview, submitError, t }: PlanConfirmStepProps) {
  return (
    <div className="space-y-4">
      <div className="p-4 rounded-2xl bg-blue-500/10 border border-blue-500/20 flex items-start gap-3 text-xs text-blue-800 dark:text-blue-300">
        <Info className="w-4 h-4 text-blue-500 shrink-0 mt-0.5" />
        <span>{t("vpsPlanChangeConfirmSummary")}</span>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
        <div className="p-4 rounded-2xl bg-zinc-50 dark:bg-zinc-800/40 border border-zinc-200 dark:border-zinc-800 space-y-1">
          <div className="text-zinc-500 dark:text-zinc-400">
            {t("vpsPlanChangeConfirmFromLabel")}
          </div>
          <div className="font-bold text-sm text-zinc-900 dark:text-zinc-100">
            {preview.from.plan_name ?? t("vpsPlanChangeCustomResourcesLabel")}
          </div>
          <div className="text-zinc-600 dark:text-zinc-300">
            {t("vpsPlanCpuValue", { count: preview.from.cpu_cores })} &bull;{" "}
            {formatPlanRam(preview.from.ram_mb)} &bull;{" "}
            {t("vpsPlanDiskValue", { gb: preview.from.disk_gb })}
          </div>
        </div>

        <div className="p-4 rounded-2xl bg-blue-500/5 border border-blue-500/30 space-y-1">
          <div className="text-blue-600 dark:text-blue-400 font-medium">
            {t("vpsPlanChangeConfirmToLabel")}
          </div>
          <div className="font-bold text-sm text-zinc-900 dark:text-zinc-100">
            {preview.to?.plan_name
              ? preview.to.plan_name
              : preview.to
              ? t("vpsPlanChangeCustomResourcesLabel")
              : "—"}
            {preview.to?.version !== null && preview.to?.version !== undefined
              ? ` (${t("vpsPlanVersionLabel", { version: preview.to.version })})`
              : ""}
          </div>
          {preview.to && (
            <div className="text-zinc-700 dark:text-zinc-200">
              {t("vpsPlanCpuValue", { count: preview.to.cpu_cores })} &bull;{" "}
              {formatPlanRam(preview.to.ram_mb)} &bull;{" "}
              {t("vpsPlanDiskValue", { gb: preview.to.disk_gb })}
            </div>
          )}
        </div>
      </div>

      {preview.warnings.length > 0 && (
        <div className="space-y-2">
          {preview.warnings.map((warning, idx) => (
            <div
              key={`confirm-warn-${idx}`}
              className="p-3 rounded-2xl bg-amber-500/10 border border-amber-500/20 flex items-start gap-2.5 text-xs text-amber-800 dark:text-amber-300"
            >
              <AlertTriangle className="w-4 h-4 text-amber-500 shrink-0 mt-0.5" />
              <span>{translatePlanChangeWarning(warning, t)}</span>
            </div>
          ))}
        </div>
      )}

      {submitError && (
        <div className="p-3.5 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-start gap-2.5 text-xs text-red-700 dark:text-red-300">
          <AlertCircle className="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
          <span>{submitError}</span>
        </div>
      )}
    </div>
  );
}
