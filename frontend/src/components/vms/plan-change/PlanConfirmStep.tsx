"use client";

import React from "react";
import { Alert } from "@/components/ui/Alert";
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
      <Alert variant="info" size="md">
        {t("vpsPlanChangeConfirmSummary")}
      </Alert>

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
            <Alert key={`confirm-warn-${idx}`} variant="warning">
              {translatePlanChangeWarning(warning, t)}
            </Alert>
          ))}
        </div>
      )}

      <Alert variant="error" size="md">{submitError}</Alert>
    </div>
  );
}
