"use client";

import React from "react";
import {
  AlertCircle,
  Check,
  Cpu,
  HardDrive,
  Layers,
  Loader2,
  MemoryStick,
  Network,
  Server,
  SlidersHorizontal,
} from "lucide-react";
import type { HostStoragePool, VpsPlanCatalogItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { formatNetworkLimit, formatPlanRam } from "../../plans/VpsPlanCard";
import { planHasNetworkLimits } from "./createVmHelpers";

export interface SizeSectionProps {
  isAdmin: boolean;
  useCustomResources: boolean;
  onSetUseCustomResources: (useCustom: boolean) => void;
  isCustomMode: boolean;
  isSelectedHostManualOnly: boolean;
  plansLoading: boolean;
  plansError: string | null;
  onRetryPlans: () => void;
  visiblePlans: VpsPlanCatalogItem[];
  eligiblePlans: VpsPlanCatalogItem[];
  effectiveSelectedPlanId: number | null;
  onSelectPlan: (planId: number) => void;
  bothEnabled: boolean;
  instanceType: "virtual-machine" | "container";
  onSelectInstanceType: (type: "virtual-machine" | "container") => void;
  cpuCores: number;
  onCpuCoresChange: (val: number) => void;
  ramGb: number;
  onRamGbChange: (val: number) => void;
  diskGb: number;
  onDiskGbChange: (val: number) => void;
  effectiveMaxCpu: number;
  effectiveMaxRamGb: number;
  effectiveMaxDiskGb: number;
  nodeMaxCpu: number | null;
  nodeMaxRamGb: number | null;
  nodeMaxDiskGb: number | null;
  available?: {
    cpu_cores?: number;
    ram_mb?: number;
    disk_gb?: number;
  };
  customStoragePools?: HostStoragePool[];
  selectedStoragePoolId?: number | null;
  onSelectStoragePoolId?: (poolId: number | null) => void;
}

/**
 * Always-open Size section containing admin Plan/Custom toggle, plan selector, and custom resource inputs.
 */
export function SizeSection({
  isAdmin,
  useCustomResources,
  onSetUseCustomResources,
  isCustomMode,
  isSelectedHostManualOnly,
  plansLoading,
  plansError,
  onRetryPlans,
  visiblePlans,
  eligiblePlans,
  effectiveSelectedPlanId,
  onSelectPlan,
  bothEnabled,
  instanceType,
  onSelectInstanceType,
  cpuCores,
  onCpuCoresChange,
  ramGb,
  onRamGbChange,
  diskGb,
  onDiskGbChange,
  effectiveMaxCpu,
  effectiveMaxRamGb,
  effectiveMaxDiskGb,
  nodeMaxCpu,
  nodeMaxRamGb,
  nodeMaxDiskGb,
  available,
  customStoragePools = [],
  selectedStoragePoolId = null,
  onSelectStoragePoolId,
}: SizeSectionProps) {
  const { t } = useI18n();

  return (
    <div className="space-y-4">
      {/* Admin-only Custom Resources Toggle */}
      {isAdmin && (
        <div
          data-testid="create-vm-mode-toggle"
          className="flex items-center justify-between gap-3 p-1.5 bg-gray-100 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-2xl"
        >
          <button
            type="button"
            data-testid="create-vm-mode-plan"
            onClick={() => onSetUseCustomResources(false)}
            className={`flex-1 flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl text-xs font-semibold transition ${
              !useCustomResources
                ? "bg-white dark:bg-gray-800 text-gray-900 dark:text-white shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white"
            }`}
          >
            <Server className="w-3.5 h-3.5" />
            <span>{t("vpsPlanProvisionModePlan")}</span>
          </button>
          <button
            type="button"
            data-testid="create-vm-mode-custom"
            onClick={() => onSetUseCustomResources(true)}
            className={`flex-1 flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl text-xs font-semibold transition ${
              useCustomResources
                ? "bg-white dark:bg-gray-800 text-gray-900 dark:text-white shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white"
            }`}
          >
            <SlidersHorizontal className="w-3.5 h-3.5" />
            <span>{t("vpsPlanProvisionModeCustom")}</span>
          </button>
        </div>
      )}

      {/* Plan Selector (Default) vs Custom Resources (Admin Toggle) */}
      {!isCustomMode ? (
        <div className="space-y-3">
          <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
            {t("vpsPlanSelectLabel")}
          </label>

          {isSelectedHostManualOnly && (
            <div
              data-testid="create-vm-manual-pool-notice"
              className="p-3 bg-amber-500/10 border border-amber-500/30 rounded-xl text-amber-700 dark:text-amber-300 text-xs flex items-start space-x-2"
            >
              <AlertCircle className="w-4 h-4 flex-shrink-0 mt-0.5" />
              <span>{t("vpsPlanManualPoolNotice")}</span>
            </div>
          )}

          {plansLoading ? (
            <div className="flex items-center justify-center py-6 text-xs text-gray-400 space-x-2">
              <Loader2 className="w-4 h-4 animate-spin text-blue-500" />
              <span>{t("vpsPlansLoading")}</span>
            </div>
          ) : plansError ? (
            <div className="p-3 bg-red-500/10 border border-red-500/20 rounded-xl text-xs text-red-600 dark:text-red-400 flex items-center justify-between gap-3">
              <span>{plansError}</span>
              <button
                type="button"
                onClick={onRetryPlans}
                className="px-2.5 py-1 rounded-lg bg-red-500/10 hover:bg-red-500/20 font-semibold transition flex-shrink-0"
              >
                {t("vpsPlansRetry")}
              </button>
            </div>
          ) : visiblePlans.length === 0 ? (
            <div className="p-4 bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-800 rounded-2xl text-center">
              <div className="text-xs font-semibold text-gray-800 dark:text-gray-200">
                {t("vpsPlansEmptyTitle")}
              </div>
              <div className="text-[11px] text-gray-500 dark:text-gray-400 mt-1">
                {t("vpsPlansEmptyDesc")}
              </div>
            </div>
          ) : (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              {visiblePlans.map((plan) => {
                const version = plan.current_version!;
                const hasLimits = planHasNetworkLimits(plan);
                const isDisabled = isSelectedHostManualOnly && hasLimits;
                const isSelected = !isDisabled && effectiveSelectedPlanId === plan.id;
                const isVm = version.instance_type === "virtual-machine";

                return (
                  <button
                    key={plan.id}
                    type="button"
                    data-testid={`create-vm-plan-${plan.slug}`}
                    aria-pressed={isSelected}
                    disabled={isDisabled}
                    onClick={() => {
                      if (!isDisabled) {
                        onSelectPlan(plan.id);
                      }
                    }}
                    className={`p-3.5 rounded-2xl border text-left transition flex flex-col justify-between gap-2.5 ${
                      isDisabled
                        ? "opacity-50 cursor-not-allowed bg-gray-50 dark:bg-gray-950/40 border-gray-200 dark:border-gray-800"
                        : isSelected
                          ? "bg-blue-50/80 dark:bg-blue-600/15 border-blue-500 ring-1 ring-blue-500"
                          : "bg-gray-50 dark:bg-gray-950/60 border-gray-200 dark:border-gray-800 hover:border-gray-300 dark:hover:border-gray-700"
                    }`}
                  >
                    <div className="space-y-1.5 w-full">
                      <div className="flex items-start justify-between gap-2">
                        <div className="min-w-0">
                          <div className="text-sm font-bold text-gray-900 dark:text-white truncate">
                            {plan.name}
                          </div>
                          <div className="text-[10px] font-mono text-gray-400 truncate">
                            {t("vpsPlanVersionLabel", { version: version.version })}
                          </div>
                        </div>
                        <div className="flex items-center gap-1 flex-shrink-0">
                          <span
                            className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                              isVm
                                ? "bg-blue-500/10 text-blue-600 dark:text-blue-400"
                                : "bg-indigo-500/10 text-indigo-600 dark:text-indigo-400"
                            }`}
                          >
                            {isVm ? (
                              <Server className="w-2.5 h-2.5" />
                            ) : (
                              <Layers className="w-2.5 h-2.5" />
                            )}
                            <span>
                              {isVm
                                ? t("vpsPlanInstanceTypeVm")
                                : t("vpsPlanInstanceTypeContainer")}
                            </span>
                          </span>
                          {isSelected && (
                            <span
                              className="inline-flex items-center justify-center w-5 h-5 rounded-full bg-blue-600 text-white"
                              title={t("vpsPlanSelectedBadge")}
                            >
                              <Check className="w-3 h-3" />
                            </span>
                          )}
                        </div>
                      </div>

                      {plan.description && (
                        <p className="text-[11px] text-gray-500 dark:text-gray-400 line-clamp-2">
                          {plan.description}
                        </p>
                      )}
                    </div>

                    <div className="grid grid-cols-2 gap-1.5 text-[11px] pt-1 border-t border-gray-200/70 dark:border-gray-800/70 w-full">
                      <div className="flex items-center gap-1 text-gray-700 dark:text-gray-300">
                        <Cpu className="w-3 h-3 text-blue-500 flex-shrink-0" />
                        <span>{t("vpsPlanCpuValue", { count: version.cpu_cores })}</span>
                      </div>
                      <div className="flex items-center gap-1 text-gray-700 dark:text-gray-300">
                        <MemoryStick className="w-3 h-3 text-emerald-500 flex-shrink-0" />
                        <span className="truncate">{formatPlanRam(version.ram_mb)}</span>
                      </div>
                      <div className="flex items-center gap-1 text-gray-700 dark:text-gray-300">
                        <HardDrive className="w-3 h-3 text-amber-500 flex-shrink-0" />
                        <span>{t("vpsPlanDiskValue", { gb: version.disk_gb })}</span>
                      </div>
                      <div className="flex items-center gap-1 text-gray-700 dark:text-gray-300">
                        <Network className="w-3 h-3 text-purple-500 flex-shrink-0" />
                        <span className="truncate">
                          {formatNetworkLimit(
                            version.net_download_mbps,
                            t("vpsPlanUnlimited"),
                            (mbps) => t("vpsPlanMbpsValue", { mbps })
                          )}
                          {" / "}
                          {formatNetworkLimit(
                            version.net_upload_mbps,
                            t("vpsPlanUnlimited"),
                            (mbps) => t("vpsPlanMbpsValue", { mbps })
                          )}
                        </span>
                      </div>
                    </div>

                    {isDisabled && (
                      <div className="text-[10px] font-medium text-amber-600 dark:text-amber-400">
                        {t("vpsPlanManualPoolDisabledBadge")}
                      </div>
                    )}
                  </button>
                );
              })}
            </div>
          )}

          {!plansLoading &&
            !plansError &&
            visiblePlans.length > 0 &&
            eligiblePlans.length === 0 && (
              <p className="text-[11px] text-amber-600 dark:text-amber-400 font-medium">
                {t("vpsPlanNoCompatiblePlan")}
              </p>
            )}
        </div>
      ) : (
        <>
          {/* Type Selector (VM vs Container) */}
          {bothEnabled && (
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("virtualizationMode")}
              </label>
              <div className="grid grid-cols-2 gap-3">
                <button
                  type="button"
                  onClick={() => onSelectInstanceType("virtual-machine")}
                  className={`p-3 rounded-xl border text-left transition ${
                    instanceType === "virtual-machine"
                      ? "bg-blue-50 dark:bg-blue-600/15 border-blue-500 text-blue-900 dark:text-white"
                      : "bg-gray-50 dark:bg-gray-950/60 border-gray-200 dark:border-gray-800 text-gray-600 dark:text-gray-400 hover:border-gray-300 dark:hover:border-gray-700"
                  }`}
                >
                  <div className="font-semibold text-xs text-gray-900 dark:text-white">
                    {t("fullVm")}
                  </div>
                  <div className="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">
                    {t("fullVmDesc")}
                  </div>
                </button>

                <button
                  type="button"
                  onClick={() => onSelectInstanceType("container")}
                  className={`p-3 rounded-xl border text-left transition ${
                    instanceType === "container"
                      ? "bg-blue-50 dark:bg-blue-600/15 border-blue-500 text-blue-900 dark:text-white"
                      : "bg-gray-50 dark:bg-gray-950/60 border-gray-200 dark:border-gray-800 text-gray-600 dark:text-gray-400 hover:border-gray-300 dark:hover:border-gray-700"
                  }`}
                >
                  <div className="font-semibold text-xs text-gray-900 dark:text-white">
                    {t("lxcContainer")}
                  </div>
                  <div className="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">
                    {t("lxcDesc")}
                  </div>
                </button>
              </div>
            </div>
          )}

          {/* Hardware Specifications */}
          <div className="grid grid-cols-3 gap-3 pt-1">
            <div>
              <label className="text-xs font-medium text-gray-700 dark:text-gray-300 flex items-center justify-between mb-1">
                <span>{t("cpuCores")}</span>
                <span
                  className="text-[10px] text-gray-400"
                  title={
                    nodeMaxCpu !== null
                      ? `${t("nodeMax")}: ${nodeMaxCpu}`
                      : undefined
                  }
                >
                  {t("avail")}:{" "}
                  {nodeMaxCpu !== null &&
                  (available?.cpu_cores === -1 ||
                    available?.cpu_cores === undefined ||
                    nodeMaxCpu < available.cpu_cores)
                    ? effectiveMaxCpu
                    : available?.cpu_cores === -1
                      ? "∞"
                      : (available?.cpu_cores ?? "-")}
                </span>
              </label>
              <div className="relative">
                <input
                  type="number"
                  min={1}
                  max={effectiveMaxCpu}
                  value={cpuCores}
                  onChange={(e) =>
                    onCpuCoresChange(
                      Math.min(
                        effectiveMaxCpu,
                        Math.max(1, parseInt(e.target.value, 10) || 1)
                      )
                    )
                  }
                  className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-xl px-3 py-2 text-sm text-gray-900 dark:text-white focus:outline-none focus:border-blue-500 pl-8"
                />
                <Cpu className="w-4 h-4 text-emerald-500 absolute left-2.5 top-2.5" />
              </div>
            </div>

            <div>
              <label className="text-xs font-medium text-gray-700 dark:text-gray-300 flex items-center justify-between mb-1">
                <span>{t("ramGb")}</span>
                <span
                  className="text-[10px] text-gray-400"
                  title={
                    nodeMaxRamGb !== null
                      ? `${t("nodeMax")}: ${nodeMaxRamGb}`
                      : undefined
                  }
                >
                  {t("avail")}:{" "}
                  {nodeMaxRamGb !== null &&
                  (available?.ram_mb === -1 ||
                    available?.ram_mb === undefined ||
                    nodeMaxRamGb < Math.floor(available.ram_mb / 1024))
                    ? effectiveMaxRamGb
                    : available?.ram_mb === -1
                      ? "∞"
                      : available?.ram_mb !== undefined
                        ? Math.floor(available.ram_mb / 1024)
                        : "-"}
                </span>
              </label>
              <div className="relative">
                <input
                  type="number"
                  min={1}
                  max={effectiveMaxRamGb}
                  value={ramGb}
                  onChange={(e) =>
                    onRamGbChange(
                      Math.min(
                        effectiveMaxRamGb,
                        Math.max(1, parseInt(e.target.value, 10) || 1)
                      )
                    )
                  }
                  className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-xl px-3 py-2 text-sm text-gray-900 dark:text-white focus:outline-none focus:border-blue-500 pl-8"
                />
                <Layers className="w-4 h-4 text-purple-500 absolute left-2.5 top-2.5" />
              </div>
            </div>

            <div>
              <label className="text-xs font-medium text-gray-700 dark:text-gray-300 flex items-center justify-between mb-1">
                <span>{t("diskGb")}</span>
                <span
                  className="text-[10px] text-gray-400"
                  title={
                    nodeMaxDiskGb !== null
                      ? `${t("nodeMax")}: ${nodeMaxDiskGb}`
                      : undefined
                  }
                >
                  {t("avail")}:{" "}
                  {nodeMaxDiskGb !== null &&
                  (available?.disk_gb === -1 ||
                    available?.disk_gb === undefined ||
                    nodeMaxDiskGb < available.disk_gb)
                    ? effectiveMaxDiskGb
                    : available?.disk_gb === -1
                      ? "∞"
                      : (available?.disk_gb ?? "-")}
                </span>
              </label>
              <div className="relative">
                <input
                  type="number"
                  min={5}
                  max={effectiveMaxDiskGb}
                  value={diskGb}
                  onChange={(e) =>
                    onDiskGbChange(
                      Math.min(
                        effectiveMaxDiskGb,
                        Math.max(5, parseInt(e.target.value, 10) || 5)
                      )
                    )
                  }
                  className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-xl px-3 py-2 text-sm text-gray-900 dark:text-white focus:outline-none focus:border-blue-500 pl-8"
                />
                <HardDrive className="w-4 h-4 text-amber-500 absolute left-2.5 top-2.5" />
              </div>
            </div>
          </div>

          {isAdmin && isCustomMode && customStoragePools.length > 0 && onSelectStoragePoolId && (
            <div data-testid="create-vm-storage-pool-field">
              <label className="text-xs font-medium text-gray-700 dark:text-gray-300 flex items-center gap-1.5 mb-1">
                <HardDrive className="w-3.5 h-3.5 text-indigo-500" />
                <span>{t("storage.pools.customDeploy.label")}</span>
              </label>
              <select
                value={selectedStoragePoolId ?? ""}
                onChange={(e) =>
                  onSelectStoragePoolId(e.target.value === "" ? null : Number(e.target.value))
                }
                data-testid="create-vm-storage-pool-select"
                className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-xl px-3 py-2 text-xs text-gray-900 dark:text-white focus:outline-none focus:border-blue-500"
              >
                <option value="">{t("storage.pools.customDeploy.auto")}</option>
                {customStoragePools.map((pool) => (
                  <option key={pool.id} value={pool.id}>
                    {pool.name} ({pool.driver} · {pool.free_gb} GiB free
                    {pool.is_default ? ` · ${t("storage.pools.defaultBadge")}` : ""})
                  </option>
                ))}
              </select>
              <p className="text-[11px] text-gray-500 dark:text-gray-400 mt-1">
                {t("storage.pools.customDeploy.hint")}
              </p>
            </div>
          )}
        </>
      )}
    </div>
  );
}
