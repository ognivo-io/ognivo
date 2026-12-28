"use client";

import React from "react";
import { AlertCircle, Cpu, HardDrive, Layers, Loader2, Network } from "lucide-react";
import type { VirtualMachine, VpsPlanChangeTarget } from "@/lib/api";
import { formatNetworkLimit, formatPlanRam } from "@/components/plans/VpsPlanCard";
import { translatePlanChangeBlockingReason, type TranslateFn } from "./planChangeI18n";

interface PlanSelectStepProps {
  vm: VirtualMachine;
  targets: VpsPlanChangeTarget[];
  targetsLoading: boolean;
  targetsError: string | null;
  selectedPlanId: number | null;
  previewError: string | null;
  onSelectPlan: (planId: number) => void;
  onRetryTargets: () => void;
  t: TranslateFn;
}

/**
 * Step 1: Displays eligible and ineligible target VPS plans for selection.
 */
export function PlanSelectStep({
  vm,
  targets,
  targetsLoading,
  targetsError,
  selectedPlanId,
  previewError,
  onSelectPlan,
  onRetryTargets,
  t,
}: PlanSelectStepProps) {
  const formatMbps = (value: number) => t("vpsPlanMbpsValue", { mbps: value });

  return (
    <div className="space-y-4">
      {targetsLoading ? (
        <div className="py-12 flex flex-col items-center justify-center text-zinc-500 dark:text-zinc-400 gap-2 text-xs">
          <Loader2 className="w-6 h-6 animate-spin text-blue-500" />
          <span>{t("vpsPlanChangeTargetsLoading")}</span>
        </div>
      ) : targetsError ? (
        <div className="p-4 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-start justify-between gap-3 text-xs text-red-700 dark:text-red-300">
          <div className="flex items-start gap-2.5">
            <AlertCircle className="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
            <span>{targetsError}</span>
          </div>
          <button
            type="button"
            onClick={onRetryTargets}
            className="px-3 py-1 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-500 transition shrink-0"
          >
            {t("vpsPlansRetry")}
          </button>
        </div>
      ) : targets.length === 0 ? (
        <div className="py-10 text-center text-xs text-zinc-500 dark:text-zinc-400">
          {t("vpsPlanChangeTargetsEmpty")}
        </div>
      ) : (
        <div className="space-y-3">
          {targets.map((target) => {
            const ver = target.current_version;
            const isSelected = selectedPlanId === target.id;
            const isCurrent =
              vm.vps_plan?.id === target.id && vm.vps_plan?.version_id === ver?.id;

            return (
              <button
                key={target.id}
                type="button"
                disabled={!target.selectable}
                aria-disabled={!target.selectable}
                onClick={() => {
                  if (!target.selectable) return;
                  onSelectPlan(target.id);
                }}
                className={`w-full text-left p-4 rounded-2xl border transition ${
                  !target.selectable
                    ? "opacity-60 cursor-not-allowed bg-zinc-50 dark:bg-zinc-900/60 border-zinc-200 dark:border-zinc-800"
                    : isSelected
                    ? "border-blue-500 bg-blue-500/5 ring-2 ring-blue-500/20"
                    : "border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 hover:border-blue-400 dark:hover:border-blue-500/50"
                }`}
              >
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div className="min-w-0">
                    <div className="flex items-center gap-2 flex-wrap">
                      <span className="text-sm font-bold text-zinc-900 dark:text-zinc-100">
                        {target.name}
                      </span>
                      {ver && (
                        <span className="px-2 py-0.5 rounded-full text-[10px] font-mono font-semibold bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300">
                          {t("vpsPlanVersionLabel", { version: ver.version })}
                        </span>
                      )}
                      {isCurrent && (
                        <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
                          {t("vpsPlanChangeCurrentPlanBadge")}
                        </span>
                      )}
                    </div>
                    {target.description && (
                      <p className="text-xs text-zinc-500 dark:text-zinc-400 mt-1">
                        {target.description}
                      </p>
                    )}
                  </div>

                  <span
                    className={`px-2.5 py-0.5 rounded-full text-[11px] font-semibold ${
                      target.selectable
                        ? "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20"
                        : "bg-zinc-200/70 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-400 border border-zinc-300 dark:border-zinc-700"
                    }`}
                  >
                    {target.selectable
                      ? isSelected
                        ? t("vpsPlanSelectedBadge")
                        : t("vpsPlanChangeEligibleBadge")
                      : t("vpsPlanChangeIneligibleBadge")}
                  </span>
                </div>

                {ver && (
                  <div className="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                    <div className="px-2.5 py-1.5 rounded-xl bg-zinc-50 dark:bg-zinc-800/60 flex items-center gap-1.5">
                      <Cpu className="w-3.5 h-3.5 text-blue-500 shrink-0" />
                      <span className="font-semibold text-zinc-800 dark:text-zinc-200">
                        {t("vpsPlanCpuValue", { count: ver.cpu_cores })}
                      </span>
                    </div>
                    <div className="px-2.5 py-1.5 rounded-xl bg-zinc-50 dark:bg-zinc-800/60 flex items-center gap-1.5">
                      <Layers className="w-3.5 h-3.5 text-purple-500 shrink-0" />
                      <span className="font-semibold text-zinc-800 dark:text-zinc-200">
                        {formatPlanRam(ver.ram_mb)}
                      </span>
                    </div>
                    <div className="px-2.5 py-1.5 rounded-xl bg-zinc-50 dark:bg-zinc-800/60 flex items-center gap-1.5">
                      <HardDrive className="w-3.5 h-3.5 text-emerald-500 shrink-0" />
                      <span className="font-semibold text-zinc-800 dark:text-zinc-200">
                        {t("vpsPlanDiskValue", { gb: ver.disk_gb })}
                      </span>
                    </div>
                    <div className="px-2.5 py-1.5 rounded-xl bg-zinc-50 dark:bg-zinc-800/60 flex items-center gap-1.5">
                      <Network className="w-3.5 h-3.5 text-amber-500 shrink-0" />
                      <span className="font-semibold text-zinc-800 dark:text-zinc-200 truncate">
                        {formatNetworkLimit(
                          ver.net_download_mbps,
                          t("vpsPlanUnlimited"),
                          formatMbps
                        )}{" "}
                        /{" "}
                        {formatNetworkLimit(
                          ver.net_upload_mbps,
                          t("vpsPlanUnlimited"),
                          formatMbps
                        )}
                      </span>
                    </div>
                  </div>
                )}

                {!target.selectable && target.blocking_reasons.length > 0 && (
                  <ul className="mt-3 space-y-1 text-xs text-red-600 dark:text-red-400">
                    {target.blocking_reasons.map((reason, rIdx) => (
                      <li
                        key={`${target.id}-reason-${rIdx}`}
                        className="flex items-start gap-1.5"
                      >
                        <AlertCircle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                        <span>{translatePlanChangeBlockingReason(reason, t)}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </button>
            );
          })}
        </div>
      )}

      {previewError && (
        <div className="p-3.5 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-start gap-2.5 text-xs text-red-700 dark:text-red-300">
          <AlertCircle className="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
          <span>{previewError}</span>
        </div>
      )}
    </div>
  );
}
