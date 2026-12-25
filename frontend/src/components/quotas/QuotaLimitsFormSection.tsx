"use client";

import React from "react";
import { AlertTriangle, Info } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import {
  type QuotaLimitsFormValue,
  quotaRecordToFormValue,
  quotaFormValueToPayload,
  hasPartialVolumeQuota,
} from "./quotaLimitsForm";

export {
  type QuotaLimitsFormValue,
  quotaRecordToFormValue,
  quotaFormValueToPayload,
};

export interface QuotaLimitsFormSectionProps {
  value: QuotaLimitsFormValue;
  onChange: (next: QuotaLimitsFormValue) => void;
  disabled?: boolean;
  columns?: 2 | 3 | 4;
}

export function QuotaLimitsFormSection({
  value,
  onChange,
  disabled = false,
  columns = 2,
}: QuotaLimitsFormSectionProps) {
  const { t } = useI18n();

  const updateField = <K extends keyof QuotaLimitsFormValue>(
    key: K,
    fieldValue: QuotaLimitsFormValue[K]
  ) => {
    onChange({
      ...value,
      [key]: fieldValue,
    });
  };

  const fields: Array<{
    label: string;
    unlimitedKey: keyof QuotaLimitsFormValue;
    maxKey: keyof QuotaLimitsFormValue;
    min: number;
    zeroHint?: string;
  }> = [
    {
      label: t("instances"),
      unlimitedKey: "unlimitedVms",
      maxKey: "maxVms",
      min: 1,
    },
    {
      label: t("vCpuCores"),
      unlimitedKey: "unlimitedCpu",
      maxKey: "maxCpu",
      min: 1,
    },
    {
      label: `${t("allocatedRam")} (GiB)`,
      unlimitedKey: "unlimitedRam",
      maxKey: "maxRamGb",
      min: 1,
    },
    {
      label: `${t("storage")} (GiB)`,
      unlimitedKey: "unlimitedStorage",
      maxKey: "maxStorageGb",
      min: 1,
    },
    {
      label: t("storageVolumes"),
      unlimitedKey: "unlimitedVolumes",
      maxKey: "maxVolumes",
      min: 0,
      zeroHint: t("quotaZeroDisabledHint"),
    },
    {
      label: `${t("volumeStorage")} (GiB)`,
      unlimitedKey: "unlimitedVolumeStorage",
      maxKey: "maxVolumeStorageGb",
      min: 0,
      zeroHint: t("quotaZeroDisabledHint"),
    },
    {
      label: columns >= 3 ? "Max IPs" : "Max Public IPs",
      unlimitedKey: "unlimitedIps",
      maxKey: "maxIps",
      min: 1,
    },
    {
      label: t("maxSnapshots"),
      unlimitedKey: "unlimitedSnapshots",
      maxKey: "maxSnapshots",
      min: 1,
    },
  ];

  const gridClass =
    columns === 4
      ? "grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3"
      : columns === 3
      ? "grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3"
      : "grid grid-cols-1 sm:grid-cols-2 gap-3.5";

  const showPartialVolumeWarning = !disabled && hasPartialVolumeQuota(value);

  return (
    <div className="space-y-3">
      <div className="p-2.5 rounded-xl bg-blue-500/10 border border-blue-500/20 text-xs text-blue-700 dark:text-blue-300 flex items-center space-x-2">
        <Info className="w-4 h-4 flex-shrink-0" />
        <span>{t("quotaGlobalScopeNotice")}</span>
      </div>

      <div className={gridClass}>
        {fields.map((field) => {
          const isUnlimited = Boolean(value[field.unlimitedKey]);
          const numVal = Number(value[field.maxKey]);

          return (
            <div
              key={field.maxKey}
              className={`p-3 rounded-xl bg-white dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700 flex flex-col justify-between ${
                disabled ? "opacity-75" : ""
              }`}
            >
              <div className="flex items-center justify-between mb-1.5">
                <span className="text-xs font-medium text-gray-700 dark:text-gray-300">
                  {field.label}
                </span>
                <label
                  className={`flex items-center space-x-1 ${
                    disabled ? "cursor-not-allowed opacity-60" : "cursor-pointer"
                  }`}
                >
                  <input
                    type="checkbox"
                    disabled={disabled}
                    checked={isUnlimited}
                    onChange={(e) => updateField(field.unlimitedKey, e.target.checked)}
                    className="rounded border-gray-300 text-blue-600 focus:ring-blue-500 disabled:opacity-50"
                  />
                  <span className="text-[10px] text-gray-500 dark:text-gray-400">
                    {t("infinite")}
                  </span>
                </label>
              </div>
              {isUnlimited ? (
                <div className="py-2 text-center text-xs font-semibold text-blue-600 dark:text-blue-400">
                  ∞ {t("unlimited")}
                </div>
              ) : (
                <>
                  <input
                    type="number"
                    min={field.min}
                    disabled={disabled}
                    value={numVal}
                    onChange={(e) => {
                      const parsed = parseInt(e.target.value, 10);
                      updateField(
                        field.maxKey,
                        Number.isNaN(parsed) ? field.min : Math.max(field.min, parsed)
                      );
                    }}
                    className="w-full px-2.5 py-1.5 rounded-lg bg-gray-50 dark:bg-gray-900 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-white disabled:opacity-60 disabled:cursor-not-allowed"
                  />
                  {field.zeroHint && numVal === 0 && (
                    <p className="mt-1 text-[10px] text-gray-400 dark:text-gray-500">
                      {field.zeroHint}
                    </p>
                  )}
                </>
              )}
            </div>
          );
        })}
      </div>

      {showPartialVolumeWarning && (
        <div className="p-2.5 rounded-xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-700 dark:text-amber-400 flex items-center space-x-2">
          <AlertTriangle className="w-4 h-4 flex-shrink-0" />
          <span>{t("volumeQuotaPartialWarning")}</span>
        </div>
      )}
    </div>
  );
}
