"use client";

import React from "react";
import { AlertCircle, AlertTriangle, ArrowRight } from "lucide-react";
import type { VirtualMachine, VpsPlanChangePreview } from "@/lib/api";
import { getSlotComponents } from "@/lib/registry/slotRegistry";
import { formatNetworkLimit, formatPlanRam } from "@/components/plans/VpsPlanCard";
import {
  translatePlanChangeBlockingReason,
  translatePlanChangeDirection,
  translatePlanChangeWarning,
  type TranslateFn,
} from "./planChangeI18n";
import { getDirectionBadgeStyle } from "./planChangeStatus";

interface PlanPreviewStepProps {
  vm: VirtualMachine;
  preview: VpsPlanChangePreview;
  t: TranslateFn;
}

/**
 * Step 2: Displays per-resource diffs, warnings, blocking reasons, and extension slots.
 */
export function PlanPreviewStep({ vm, preview, t }: PlanPreviewStepProps) {
  const formatMbps = (value: number) => t("vpsPlanMbpsValue", { mbps: value });
  const formatAutoSnapshots = (
    frequency?: string | null,
    retention?: number | null
  ): string => {
    if (!frequency || !retention) {
      return t("vpsPlanAutoSnapshotsDisabled");
    }
    const freqLabel =
      frequency === "weekly"
        ? t("vpsPlanAutoSnapshotsFrequencyWeekly")
        : t("vpsPlanAutoSnapshotsFrequencyDaily");
    return t("vpsPlanAutoSnapshotsSummary", {
      frequency: freqLabel,
      count: retention,
    });
  };
  const previewSlots = getSlotComponents<{
    vm: VirtualMachine;
    preview: VpsPlanChangePreview;
  }>("vps.plan.change.preview");

  return (
    <div className="space-y-4">
      {/* Transition Header */}
      <div className="p-4 rounded-2xl bg-zinc-50 dark:bg-zinc-800/40 border border-zinc-200 dark:border-zinc-800 flex flex-wrap items-center justify-between gap-3 text-xs">
        <div>
          <div className="text-zinc-500 dark:text-zinc-400">
            {t("vpsPlanChangeConfirmFromLabel")}
          </div>
          <div className="font-bold text-zinc-900 dark:text-zinc-100 mt-0.5">
            {preview.from.plan_name
              ? `${preview.from.plan_name} (${t("vpsPlanVersionLabel", {
                  version: preview.from.version ?? 1,
                })})`
              : t("vpsPlanChangeCustomResourcesLabel")}
          </div>
        </div>
        <ArrowRight className="w-4 h-4 text-zinc-400 shrink-0" />
        <div className="text-right">
          <div className="text-zinc-500 dark:text-zinc-400">
            {t("vpsPlanChangeConfirmToLabel")}
          </div>
          <div className="font-bold text-blue-600 dark:text-blue-400 mt-0.5">
            {preview.to?.plan_name
              ? `${preview.to.plan_name} (${t("vpsPlanVersionLabel", {
                  version: preview.to.version ?? 1,
                })})`
              : preview.to
              ? t("vpsPlanChangeCustomResourcesLabel")
              : "—"}
          </div>
        </div>
      </div>

      {/* Per-resource Comparison Table */}
      <div className="rounded-2xl border border-zinc-200 dark:border-zinc-800 overflow-hidden">
        <table className="w-full text-left text-xs">
          <thead className="bg-zinc-50 dark:bg-zinc-800/60 border-b border-zinc-200 dark:border-zinc-800 text-[11px] uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
            <tr>
              <th className="px-4 py-2.5 font-semibold">
                {t("vpsPlanChangeResourceCol")}
              </th>
              <th className="px-4 py-2.5 font-semibold">
                {t("vpsPlanChangeCurrentCol")}
              </th>
              <th className="px-4 py-2.5 font-semibold">
                {t("vpsPlanChangeTargetCol")}
              </th>
              <th className="px-4 py-2.5 font-semibold text-right">
                {t("vpsPlanChangeDeltaCol")}
              </th>
            </tr>
          </thead>
          <tbody className="divide-y divide-zinc-200 dark:divide-zinc-800">
            {[
              {
                key: "cpu",
                label: t("vpsPlanCpuLabel"),
                fromVal: t("vpsPlanCpuValue", { count: preview.from.cpu_cores }),
                toVal: preview.to
                  ? t("vpsPlanCpuValue", { count: preview.to.cpu_cores })
                  : "—",
                dir: preview.changes.cpu,
              },
              {
                key: "ram",
                label: t("vpsPlanRamLabel"),
                fromVal: formatPlanRam(preview.from.ram_mb),
                toVal: preview.to ? formatPlanRam(preview.to.ram_mb) : "—",
                dir: preview.changes.ram,
              },
              {
                key: "disk",
                label: t("vpsPlanDiskLabel"),
                fromVal: t("vpsPlanDiskValue", { gb: preview.from.disk_gb }),
                toVal: preview.to
                  ? t("vpsPlanDiskValue", { gb: preview.to.disk_gb })
                  : "—",
                dir: preview.changes.disk,
              },
              {
                key: "net_download",
                label: t("vpsPlanDownloadLabel"),
                fromVal: formatNetworkLimit(
                  preview.from.net_download_mbps,
                  t("vpsPlanUnlimited"),
                  formatMbps
                ),
                toVal: preview.to
                  ? formatNetworkLimit(
                      preview.to.net_download_mbps,
                      t("vpsPlanUnlimited"),
                      formatMbps
                    )
                  : "—",
                dir: preview.changes.net_download,
              },
              {
                key: "net_upload",
                label: t("vpsPlanUploadLabel"),
                fromVal: formatNetworkLimit(
                  preview.from.net_upload_mbps,
                  t("vpsPlanUnlimited"),
                  formatMbps
                ),
                toVal: preview.to
                  ? formatNetworkLimit(
                      preview.to.net_upload_mbps,
                      t("vpsPlanUnlimited"),
                      formatMbps
                    )
                  : "—",
                dir: preview.changes.net_upload,
              },
              {
                key: "auto_snapshots",
                label: t("vpsPlanAutoSnapshotsLabel"),
                fromVal: formatAutoSnapshots(
                  preview.from.auto_snapshot_frequency,
                  preview.from.auto_snapshot_retention
                ),
                toVal: preview.to
                  ? formatAutoSnapshots(
                      preview.to.auto_snapshot_frequency,
                      preview.to.auto_snapshot_retention
                    )
                  : "—",
                dir: preview.changes.auto_snapshots,
              },
            ].map((row) => (
              <tr key={row.key} className="bg-white dark:bg-zinc-900">
                <td className="px-4 py-2.5 font-semibold text-zinc-800 dark:text-zinc-200">
                  {row.label}
                </td>
                <td className="px-4 py-2.5 text-zinc-600 dark:text-zinc-400">
                  {row.fromVal}
                </td>
                <td className="px-4 py-2.5 font-semibold text-zinc-900 dark:text-zinc-100">
                  {row.toVal}
                </td>
                <td className="px-4 py-2.5 text-right">
                  <span
                    className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold ${getDirectionBadgeStyle(
                      row.dir
                    )}`}
                  >
                    {translatePlanChangeDirection(row.dir, t)}
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {/* Warnings */}
      {preview.warnings.length > 0 && (
        <div className="space-y-2">
          {preview.warnings.map((warning, idx) => (
            <div
              key={`warn-${idx}`}
              className="p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/20 flex items-start gap-2.5 text-xs text-amber-800 dark:text-amber-300"
            >
              <AlertTriangle className="w-4 h-4 text-amber-500 shrink-0 mt-0.5" />
              <span>{translatePlanChangeWarning(warning, t)}</span>
            </div>
          ))}
        </div>
      )}

      {/* Blocking Reasons */}
      {preview.blocking_reasons.length > 0 && (
        <div className="p-4 rounded-2xl bg-red-500/10 border border-red-500/20 space-y-2 text-xs text-red-700 dark:text-red-300">
          <div className="font-semibold">{t("vpsPlanChangePreviewBlockedNotice")}</div>
          <ul className="space-y-1">
            {preview.blocking_reasons.map((reason, idx) => (
              <li key={`block-${idx}`} className="flex items-start gap-2">
                <AlertCircle className="w-3.5 h-3.5 text-red-500 shrink-0 mt-0.5" />
                <span>{translatePlanChangeBlockingReason(reason, t)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {/* @experimental vps.plan.change.preview extension slot */}
      {previewSlots.length > 0 && (
        <div
          data-testid="vps-plan-change-preview-slot"
          className="space-y-2 pt-2 border-t border-zinc-200 dark:border-zinc-800"
        >
          {previewSlots.map((item) => (
            <item.component key={item.id} vm={vm} preview={preview} />
          ))}
        </div>
      )}
    </div>
  );
}
