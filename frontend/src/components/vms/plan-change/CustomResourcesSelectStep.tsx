"use client";

import React from "react";
import { AlertCircle, Cpu, HardDrive, MemoryStick } from "lucide-react";
import type { VirtualMachine } from "@/lib/api";
import type { TranslateFn } from "./planChangeI18n";

interface CustomResourcesSelectStepProps {
  vm: VirtualMachine;
  cpuCores: number;
  ramGb: number;
  diskGb: number;
  previewError: string | null;
  onCpuCoresChange: (val: number) => void;
  onRamGbChange: (val: number) => void;
  onDiskGbChange: (val: number) => void;
  t: TranslateFn;
}

/**
 * Step 1 (custom VM mode): Allows adjusting CPU cores, RAM, and root disk size.
 */
export function CustomResourcesSelectStep({
  vm,
  cpuCores,
  ramGb,
  diskGb,
  previewError,
  onCpuCoresChange,
  onRamGbChange,
  onDiskGbChange,
  t,
}: CustomResourcesSelectStepProps) {
  const minDiskGb = Math.max(5, vm.disk_gb);
  const maxCpu = 64;
  const maxRamGb = 128;
  const maxDiskGb = Math.max(minDiskGb, 2000);

  return (
    <div className="space-y-4" data-testid="custom-resources-select-step">
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        {/* CPU */}
        <div className="p-4 rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-800/30 space-y-2.5">
          <label className="flex items-center justify-between text-xs font-semibold text-zinc-700 dark:text-zinc-300">
            <span className="flex items-center gap-1.5">
              <Cpu className="w-3.5 h-3.5 text-blue-500" />
              <span>{t("vpsPlanCpuLabel")}</span>
            </span>
            <span className="font-mono text-zinc-900 dark:text-zinc-100">
              {t("vpsPlanCpuValue", { count: cpuCores })}
            </span>
          </label>
          <input
            type="range"
            min={1}
            max={maxCpu}
            value={cpuCores}
            onChange={(e) => onCpuCoresChange(Number(e.target.value))}
            className="w-full accent-blue-600"
          />
          <input
            type="number"
            min={1}
            max={maxCpu}
            value={cpuCores}
            onChange={(e) => {
              const v = Math.max(1, Math.min(maxCpu, Number(e.target.value) || 1));
              onCpuCoresChange(v);
            }}
            className="w-full px-3 py-1.5 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-xs font-mono text-zinc-900 dark:text-zinc-100"
          />
        </div>

        {/* RAM (GiB) */}
        <div className="p-4 rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-800/30 space-y-2.5">
          <label className="flex items-center justify-between text-xs font-semibold text-zinc-700 dark:text-zinc-300">
            <span className="flex items-center gap-1.5">
              <MemoryStick className="w-3.5 h-3.5 text-purple-500" />
              <span>{t("vpsPlanRamLabel")}</span>
            </span>
            <span className="font-mono text-zinc-900 dark:text-zinc-100">
              {ramGb} GiB
            </span>
          </label>
          <input
            type="range"
            min={1}
            max={maxRamGb}
            value={ramGb}
            onChange={(e) => onRamGbChange(Number(e.target.value))}
            className="w-full accent-purple-600"
          />
          <input
            type="number"
            min={1}
            max={maxRamGb}
            value={ramGb}
            onChange={(e) => {
              const v = Math.max(1, Math.min(maxRamGb, Number(e.target.value) || 1));
              onRamGbChange(v);
            }}
            className="w-full px-3 py-1.5 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-xs font-mono text-zinc-900 dark:text-zinc-100"
          />
        </div>

        {/* Disk (GB) */}
        <div className="p-4 rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-800/30 space-y-2.5">
          <label className="flex items-center justify-between text-xs font-semibold text-zinc-700 dark:text-zinc-300">
            <span className="flex items-center gap-1.5">
              <HardDrive className="w-3.5 h-3.5 text-emerald-500" />
              <span>{t("vpsPlanDiskLabel")}</span>
            </span>
            <span className="font-mono text-zinc-900 dark:text-zinc-100">
              {t("vpsPlanDiskValue", { gb: diskGb })}
            </span>
          </label>
          <input
            type="range"
            min={minDiskGb}
            max={maxDiskGb}
            value={diskGb}
            onChange={(e) => onDiskGbChange(Number(e.target.value))}
            className="w-full accent-emerald-600"
          />
          <input
            type="number"
            min={minDiskGb}
            max={maxDiskGb}
            value={diskGb}
            onChange={(e) => {
              const v = Math.max(minDiskGb, Math.min(maxDiskGb, Number(e.target.value) || minDiskGb));
              onDiskGbChange(v);
            }}
            className="w-full px-3 py-1.5 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 text-xs font-mono text-zinc-900 dark:text-zinc-100"
          />
          <p className="text-[11px] text-zinc-500 dark:text-zinc-400">
            {t("vpsPlanChangeDiskMinNotice", { gb: vm.disk_gb })}
          </p>
        </div>
      </div>

      {previewError && (
        <div className="p-3.5 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-start gap-2.5 text-xs text-red-700 dark:text-red-300">
          <AlertCircle className="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
          <span>{previewError}</span>
        </div>
      )}
    </div>
  );
}
